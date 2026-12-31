<?php

namespace ExtendBuilder;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Swaps the file behind an existing media library attachment while keeping
 * its attachment ID, URL and filename untouched, then regenerates the
 * registered image sizes so cropped/resized copies match the new file.
 *
 * Runs only when an admin asks for it from the notice ( WritingHandImageFix ),
 * never automatically. wp.org closure notice 2026-12-08, #14.
 */
class MediaFileReplace
{
    /** Folder under wp_upload_dir() where the new file is staged before it is moved over the attachment. */
    const STAGING_DIR = 'colibri-page-builder';

    public static function findAttachmentIdByFilename($filename)
    {
        global $wpdb;

        // A bare "LIKE '%filename'" also matches anything that merely ends
        // with this filename - e.g. a "cropped-<filename>" derivative from
        // this plugin's own image cropper. Requiring a real path boundary
        // (the whole value, or right after a "/") excludes that.
        // No WP API looks an attachment up by file path with a path boundary
        // (attachment_url_to_postid() runs the same kind of direct query).
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $attachment_id = $wpdb->get_var($wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND (meta_value = %s OR meta_value LIKE %s) ORDER BY post_id ASC LIMIT 1",
            $filename,
            '%/' . $wpdb->esc_like($filename)
        ));

        return $attachment_id ? (int) $attachment_id : 0;
    }

    /**
     * The WP_Filesystem API in direct mode, for the uploads folder. Core writes media files with PHP directly
     * ( wp_handle_upload(), the image editors ) whatever get_filesystem_method() says, because that method checks
     * the owner of the plugin files, not whether PHP can write in the uploads folder: on hosts where the plugin
     * files belong to another user it asks for FTP credentials, while media uploads keep working. replace() checks
     * that the uploads folder is writable first.
     *
     * @return \WP_Filesystem_Direct
     */
    public static function filesystem()
    {
        if (!class_exists('WP_Filesystem_Direct')) {
            require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
            require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
        }

        return new \WP_Filesystem_Direct(null);
    }

    /**
     * @return true|\WP_Error
     */
    public static function replace($attachment_id, $replacement_path)
    {
        if (!file_exists($replacement_path)) {
            return new \WP_Error('missing_replacement', __('the new image is missing from the plugin files.', 'colibri-page-builder'));
        }

        $target_path = get_attached_file($attachment_id);

        if (!$target_path || !wp_is_writable(dirname($target_path))) {
            return new \WP_Error('not_writable', __('the folder of the image in the Media Library is not writable.', 'colibri-page-builder'));
        }

        $filesystem = self::filesystem();

        // Stage the new file before touching anything old - if this copy
        // fails, the attachment is left completely untouched. The staging
        // folder is the plugin's own folder in the uploads directory.
        $uploads     = wp_upload_dir();
        $staging_dir = trailingslashit($uploads['basedir']) . self::STAGING_DIR;
        if (!wp_mkdir_p($staging_dir)) {
            return new \WP_Error('not_writable', __('the uploads folder is not writable.', 'colibri-page-builder'));
        }
        $staged_path = trailingslashit($staging_dir) . 'replace-' . wp_generate_password(20, false) . '.tmp';

        // The file permissions WP_Filesystem() would use ( FS_CHMOD_FILE ).
        $mode = defined('FS_CHMOD_FILE') ? FS_CHMOD_FILE : ((is_file(ABSPATH . 'index.php') ? fileperms(ABSPATH . 'index.php') & 0777 : 0) | 0644);

        if (!$filesystem->copy($replacement_path, $staged_path, true, $mode)) {
            $filesystem->delete($staged_path);
            return new \WP_Error('copy_failed', __('the new image could not be copied into the uploads folder.', 'colibri-page-builder'));
        }

        // What core itself uses when trashing an attachment: removes every
        // generated size, backup size and the original file via
        // wp_delete_file_from_directory() (directory-scoped, filterable).
        // The old generated sizes show the original image, so they go too
        // (no backup is kept: the original image is the one being removed).
        // Skipped if metadata hasn't been written yet - there's nothing to
        // clean up in that case. Also wrapped: core's own loop over
        // $meta['sizes'] throws a fatal TypeError on real sites where a
        // size entry isn't shaped as expected (e.g. written by another
        // plugin) - leaving old size files as clutter beats a fatal error.
        $old_metadata = wp_get_attachment_metadata($attachment_id);
        $backup_sizes = get_post_meta($attachment_id, '_wp_attachment_backup_sizes', true);

        if ($old_metadata) {
            try {
                wp_delete_attachment_files($attachment_id, (array) $old_metadata, (array) $backup_sizes, $target_path);
            } catch (\Throwable $e) {
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                    error_log('WritingHandImageFix: wp_delete_attachment_files failed for attachment ' . $attachment_id . ': ' . $e->getMessage());
                }
            }
        }

        // WP_Filesystem_Direct::move() renames ( atomic on the same file
        // system ) and falls back to copy + delete; overwrite = true covers
        // the case where the delete above did not remove the old file.
        if (!$filesystem->move($staged_path, $target_path, true)) {
            $filesystem->delete($staged_path);
            return new \WP_Error('move_failed', __('the new image could not be written over the old one.', 'colibri-page-builder'));
        }

        if (!function_exists('wp_generate_attachment_metadata')) {
            require_once ABSPATH . 'wp-admin/includes/image.php';
        }

        // Without this, a replacement image above the "big image" threshold
        // gets scaled into a "-scaled" copy and _wp_attached_file repointed
        // to it - silently changing the filename/URL we need to keep.
        add_filter('big_image_size_threshold', '__return_false');
        $metadata = wp_generate_attachment_metadata($attachment_id, $target_path);
        remove_filter('big_image_size_threshold', '__return_false');

        if (!$metadata) {
            return new \WP_Error('metadata_failed', __('the image sizes could not be generated.', 'colibri-page-builder'));
        }

        wp_update_attachment_metadata($attachment_id, $metadata);
        delete_post_meta($attachment_id, '_wp_attachment_backup_sizes');

        self::replaceCroppedChildren($attachment_id, $replacement_path);

        return true;
    }

    // Attachments created by this plugin's image cropper are separate
    // media library entries with post_parent set to the source image
    // (this is the relationship the Media Library's "Uploaded to" column
    // reflects). There's no way to derive a matching crop of the new
    // photo from the old crop coordinates, so each child just gets the
    // same in-place swap as the parent - same call, reused as-is - which
    // keeps its own ID/filename/URL but means it's no longer necessarily
    // cropped to whatever aspect ratio it originally was.
    private static function replaceCroppedChildren($parent_id, $replacement_path)
    {
        $children = get_posts(array(
            'post_type'      => 'attachment',
            'post_parent'    => $parent_id,
            'posts_per_page' => -1,
            'post_status'    => 'any',
            'fields'         => 'ids',
        ));

        foreach ($children as $child_id) {
            self::replace($child_id, $replacement_path);
        }
    }
}
