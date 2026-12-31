<?php

namespace ExtendBuilder;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A demo image ( writing-hand-glass-adventure-travel-spring-931328-pxhere-com.jpg, imported with a Colibri demo
 * site ) shows a map that may raise copyright issues in some countries. The plugin ships a new image with the
 * same file name.
 *
 * Nothing runs automatically: when the Media Library still has the original image ( same file name and the
 * sha256 of the original file ), an admin notice offers to replace it. The replacement keeps the attachment ID,
 * file name and URL, so pages that use it show the new image. No backup of the original is kept, so it cannot
 * be undone. wp.org closure notice 2026-12-08, #14.
 *
 * Detection only reads ( a database lookup and a hash of one file ), only on the screens where the notice is
 * shown, and its result is cached for a day.
 */
class WritingHandImageFix
{
    const FILENAME = 'writing-hand-glass-adventure-travel-spring-931328-pxhere-com.jpg';

    /** Set by the automatic fix of versions 1.0.409 - 1.0.415: the image is treated as handled. */
    const OPTION_NAME = 'colibri_media_fix_writing_hand_image_done';

    /** The admin closed the notice ( Dismiss / X ). */
    const DISMISSED_OPTION = 'colibri_media_fix_writing_hand_image_dismissed';

    /** The single cron event scheduled by versions 1.0.409 - 1.0.415; cleared, no longer used. */
    const CRON_HOOK = 'colibri_media_fix_writing_hand_image_cron';

    const STATE_TRANSIENT = 'colibri_media_fix_writing_hand_image_state';
    const RESULT_TRANSIENT_PREFIX = 'colibri_media_fix_writing_hand_result_';

    const REPLACE_ACTION = 'colibri_page_builder_replace_demo_image';
    const DISMISS_ACTION = 'colibri_page_builder_dismiss_demo_image';

    /**
     * sha256 of the original demo image ( the one with the map ). Only a file with one of these hashes is
     * offered for replacement: an image the user changed, or one already replaced, is left alone.
     */
    private static $originalHashes = array(
        // colibri-resources templates/calliope-default-1587047965 and -1587048921, uploads/2020/04/, 1307x900
        'c2c639b18958bba1186adfc0e44547f5cbbff6e8d75223cbcebb47cc08771a21',
    );

    private static $loaded = false;

    public static function init()
    {
        if (self::$loaded) {
            return;
        }
        self::$loaded = true;

        add_action('admin_init', array(__CLASS__, 'clearLegacyCron'));
        add_action('admin_notices', array(__CLASS__, 'printNotice'));
        add_action('admin_notices', array(__CLASS__, 'printResult'));
        add_action('admin_enqueue_scripts', array(__CLASS__, 'enqueueDismissScript'));
        add_action('admin_post_' . self::REPLACE_ACTION, array(__CLASS__, 'onReplace'));
        add_action('admin_post_' . self::DISMISS_ACTION, array(__CLASS__, 'onDismiss'));

        // A new upload / import with this file name: detect again on the next notice screen.
        add_action('add_attachment', array(__CLASS__, 'onAddAttachment'));
    }

    /**
     * Versions 1.0.409 - 1.0.415 scheduled a single cron event that replaced the image without asking. It is
     * removed once; wp_next_scheduled() only reads the cron option, so nothing is written when it is not there.
     */
    public static function clearLegacyCron()
    {
        if (function_exists('wp_next_scheduled') && wp_next_scheduled(self::CRON_HOOK)) {
            wp_clear_scheduled_hook(self::CRON_HOOK);
        }
    }

    public static function onAddAttachment($attachment_id)
    {
        $file = get_post_meta($attachment_id, '_wp_attached_file', true);
        if (is_string($file) && wp_basename($file) === self::FILENAME) {
            delete_transient(self::STATE_TRANSIENT);
        }
    }

    public static function replacementPath()
    {
        return extend_builder_path() . '/assets/media-fixes/' . self::FILENAME;
    }

    /**
     * Whether this file is the original demo image ( by its sha256 ).
     *
     * @param string $path
     * @return bool
     */
    public static function isOriginalFile($path)
    {
        if (!$path || !is_file($path) || !is_readable($path)) {
            return false;
        }

        $hash = hash_file('sha256', $path);

        return $hash !== false && in_array($hash, self::$originalHashes, true);
    }

    /**
     * The attachment that still has the original image, or 0. Reads only.
     *
     * @param bool $use_cache
     * @return int
     */
    public static function findOriginalAttachment($use_cache = true)
    {
        if ($use_cache) {
            $state = get_transient(self::STATE_TRANSIENT);
            if (is_array($state) && isset($state['attachment_id'])) {
                return (int) $state['attachment_id'];
            }
        }

        $attachment_id = 0;
        $found         = MediaFileReplace::findAttachmentIdByFilename(self::FILENAME);
        if ($found && self::isOriginalFile(get_attached_file($found))) {
            $attachment_id = $found;
        }

        set_transient(self::STATE_TRANSIENT, array('attachment_id' => $attachment_id), DAY_IN_SECONDS);

        return $attachment_id;
    }

    public static function isHandled()
    {
        return (bool) get_option(self::OPTION_NAME) || (bool) get_option(self::DISMISSED_OPTION);
    }

    /**
     * The screens where the notice is shown: Dashboard, Media and the Colibri pages ( the theme's
     * "Colibri Settings" page appearance_page_<theme>-page-info, any screen of the builder ).
     *
     * @return bool
     */
    public static function isNoticeScreen()
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || !isset($screen->id)) {
            return false;
        }

        $id      = (string) $screen->id;
        $screens = (array) apply_filters('colibri_page_builder/media_fix_notice/screens', array('dashboard', 'upload'));

        return in_array($id, $screens, true)
            || preg_match('/^appearance_page_[a-z0-9_-]+-page-info$/', $id)
            || strpos($id, 'colibri') !== false;
    }

    /**
     * The attachment to offer for replacement on this request, or 0. The cheap checks come first; the
     * lookup and the hash run only on the notice screens, for users who can replace the image.
     *
     * @return int
     */
    public static function noticeAttachment()
    {
        if (!current_user_can('upload_files') || !self::isNoticeScreen() || self::isHandled()) {
            return 0;
        }

        $attachment_id = self::findOriginalAttachment();
        if (!$attachment_id || !current_user_can('edit_post', $attachment_id)) {
            return 0;
        }

        return $attachment_id;
    }

    public static function getActionUrl($action)
    {
        return wp_nonce_url(
            add_query_arg('action', $action, admin_url('admin-post.php')),
            $action
        );
    }

    public static function printNotice()
    {
        if (!self::noticeAttachment()) {
            return;
        }
        ?>
        <div class="notice notice-warning is-dismissible colibri-page-builder-demo-image-notice"
             data-dismiss-url="<?php echo esc_url(self::getActionUrl(self::DISMISS_ACTION)); ?>">
            <p><strong><?php echo esc_html__('Colibri Page Builder: please replace a demo image', 'colibri-page-builder'); ?></strong></p>
            <p>
                <?php
                printf(
                    /* translators: %s: file name of the image */
                    esc_html__('The image %s, added to your Media Library by a Colibri demo site, shows a map that may raise copyright issues in some countries. You can replace it with a new image. The file name and URL stay the same, so your pages keep working and simply show the new image. This cannot be undone.', 'colibri-page-builder'),
                    '<code>' . esc_html(self::FILENAME) . '</code>'
                );
                ?>
            </p>
            <p>
                <a class="button button-primary" href="<?php echo esc_url(self::getActionUrl(self::REPLACE_ACTION)); ?>">
                    <?php echo esc_html__('Replace image', 'colibri-page-builder'); ?>
                </a>
                <a class="button" href="<?php echo esc_url(self::getActionUrl(self::DISMISS_ACTION)); ?>">
                    <?php echo esc_html__('Dismiss', 'colibri-page-builder'); ?>
                </a>
            </p>
        </div>
        <?php
    }

    /**
     * The notice's X button also dismisses it for good.
     */
    public static function enqueueDismissScript()
    {
        if (!self::noticeAttachment()) {
            return;
        }

        $script = "document.addEventListener('click', function (event) {"
            . "var button = event.target && event.target.closest ? event.target.closest('.colibri-page-builder-demo-image-notice .notice-dismiss') : null;"
            . "if (!button || !window.fetch) { return; }"
            . "var url = button.closest('.colibri-page-builder-demo-image-notice').getAttribute('data-dismiss-url');"
            . "if (url) { window.fetch(url, { credentials: 'same-origin' }); }"
            . "});";

        wp_add_inline_script('common', $script);
    }

    /**
     * The result of "Replace image", once, for the user who clicked it.
     */
    public static function printResult()
    {
        // "Replace image" redirects back to the screen of the notice.
        if (!current_user_can('upload_files') || !self::isNoticeScreen()) {
            return;
        }

        $key    = self::RESULT_TRANSIENT_PREFIX . get_current_user_id();
        $result = get_transient($key);
        if (!is_array($result) || !isset($result['status'])) {
            return;
        }
        delete_transient($key);

        if ($result['status'] === 'replaced') {
            echo '<div class="notice notice-success is-dismissible"><p>'
                . esc_html__('The image was replaced. Pages that use it now show the new image. If your site uses a CDN or a caching plugin, clear its cache to see the new image everywhere.', 'colibri-page-builder')
                . '</p></div>';
            return;
        }

        $reason = isset($result['reason']) ? (string) $result['reason'] : '';
        echo '<div class="notice notice-error is-dismissible"><p>'
            . esc_html(sprintf(
                /* translators: %s: why the image could not be replaced */
                __('The image could not be replaced: %s', 'colibri-page-builder'),
                $reason
            ))
            . '</p></div>';
    }

    public static function onReplace()
    {
        self::checkRequest(self::REPLACE_ACTION);

        $result = self::replace();
        set_transient(self::RESULT_TRANSIENT_PREFIX . get_current_user_id(), is_wp_error($result)
            ? array('status' => 'error', 'reason' => $result->get_error_message())
            : array('status' => 'replaced'), 5 * MINUTE_IN_SECONDS);

        self::redirectBack();
    }

    /**
     * Checks the file again ( not the cached state ) and replaces it.
     *
     * @param string|null $replacement_path The new image; the one shipped with the plugin by default.
     * @return true|\WP_Error
     */
    public static function replace($replacement_path = null)
    {
        delete_transient(self::STATE_TRANSIENT);

        $attachment_id = MediaFileReplace::findAttachmentIdByFilename(self::FILENAME);
        if (!$attachment_id) {
            return new \WP_Error('not_found', __('the image is no longer in the Media Library.', 'colibri-page-builder'));
        }

        if (!current_user_can('edit_post', $attachment_id)) {
            return new \WP_Error('forbidden', __('you are not allowed to edit this image.', 'colibri-page-builder'));
        }

        if (!self::isOriginalFile(get_attached_file($attachment_id))) {
            return new \WP_Error('not_original', __('the file is no longer the original demo image.', 'colibri-page-builder'));
        }

        try {
            $result = MediaFileReplace::replace($attachment_id, $replacement_path ? $replacement_path : self::replacementPath());
        } catch (\Throwable $e) {
            $result = new \WP_Error('exception', __('an unexpected error occurred.', 'colibri-page-builder'));
        }

        delete_transient(self::STATE_TRANSIENT);

        return $result;
    }

    public static function onDismiss()
    {
        self::checkRequest(self::DISMISS_ACTION);

        update_option(self::DISMISSED_OPTION, true, false);
        delete_transient(self::STATE_TRANSIENT);

        self::redirectBack();
    }

    private static function checkRequest($action)
    {
        if (!current_user_can('upload_files')) {
            wp_die(esc_html__('Sorry, you are not allowed to change images in the Media Library.', 'colibri-page-builder'), '', array('response' => 403));
        }

        check_admin_referer($action);
    }

    private static function redirectBack()
    {
        $redirect = wp_get_referer();
        wp_safe_redirect($redirect ? $redirect : admin_url('upload.php'));
        exit;
    }
}

WritingHandImageFix::init();
