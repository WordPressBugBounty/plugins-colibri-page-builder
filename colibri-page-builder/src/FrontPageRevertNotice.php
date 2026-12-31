<?php

namespace ColibriWP\PageBuilder;

if (!defined('ABSPATH')) {
	exit;
}

/**
 * When the builder sets its front page ( PageBuilder::__createFrontPage: on activation, from the theme's onboarding /
 * predesign import, ?colibri_create_pages ) or a demo import changes the homepage ( DemoImport ), the previous Reading
 * settings ( show_on_front, page_on_front, page_for_posts ) are saved first. An admin notice then tells the admin what
 * changed and lets them restore the previous settings or keep the new front page. Same model as Kubio
 * ( KubioFrontPageRevertNotice ). wp.org closure notice 2026-12-08, #19.
 *
 * As in Kubio, a change the admin saves means the new homepage is kept: publishing in the Colibri editor /
 * Customizer ( customize_save_after ) or changing the Reading settings discards the backup, so the notice goes
 * away by itself. The plugin's own writes ( the front page creation that made the backup, the restore ) do not count.
 * The notice is shown only on the Dashboard, Plugins, Settings > Reading, the Pages list and the Colibri pages.
 */
class FrontPageRevertNotice
{
	const BACKUP_OPTION  = 'colibri_page_builder_front_page_backup';
	const RESTORE_ACTION = 'colibri_page_builder_restore_front_page';
	const KEEP_ACTION    = 'colibri_page_builder_keep_front_page';

	/** Reading settings that, changed by the admin, mean the new homepage is kept. */
	const READING_OPTIONS = array('show_on_front', 'page_on_front', 'page_for_posts');

	private static $loaded = false;

	/** Depth of the plugin's own Reading settings writes ( beginOwnChange / endOwnChange ). */
	private static $own_change = 0;

	public static function load()
	{
		if (self::$loaded) {
			return;
		}
		self::$loaded = true;

		add_action('admin_notices', array(__CLASS__, 'printNotice'));
		add_action('admin_enqueue_scripts', array(__CLASS__, 'enqueueDismissScript'));
		add_action('admin_post_' . self::RESTORE_ACTION, array(__CLASS__, 'onRestore'));
		add_action('admin_post_' . self::KEEP_ACTION, array(__CLASS__, 'onKeep'));

		// A change saved by the admin keeps the new homepage ( as Kubio's editor does on save ).
		add_action('customize_save_after', array(__CLASS__, 'keepOnUserChange'));
		foreach (self::READING_OPTIONS as $option) {
			add_action('update_option_' . $option, array(__CLASS__, 'keepOnUserChange'));
		}
	}

	/**
	 * The plugin changes the Reading settings itself ( front page creation, restore ): these writes
	 * do not mean that the admin kept the new homepage.
	 */
	public static function beginOwnChange()
	{
		self::$own_change++;
	}

	public static function endOwnChange()
	{
		self::$own_change = max(0, self::$own_change - 1);
	}

	/**
	 * customize_save_after ( Publish in the Colibri editor / Customizer ) and update_option_{show_on_front,
	 * page_on_front, page_for_posts } ( fired only when the value changes ): the admin saved a change, so the new
	 * homepage is kept and the backup is discarded. Not for the plugin's own writes, nor for users who cannot
	 * change these settings.
	 */
	public static function keepOnUserChange()
	{
		if (self::$own_change > 0 || self::getBackup() === null) {
			return;
		}

		if (!current_user_can('manage_options') && !current_user_can('edit_theme_options')) {
			return;
		}

		self::discardBackup();
	}

	/**
	 * Saves the current Reading settings. A backup the admin has not answered yet is kept as it is: it holds the
	 * settings from before the first change.
	 */
	public static function backupReadingSettings()
	{
		if (self::getBackup()) {
			return;
		}

		update_option(self::BACKUP_OPTION, array(
			'show_on_front'  => get_option('show_on_front'),
			'page_on_front'  => intval(get_option('page_on_front')),
			'page_for_posts' => intval(get_option('page_for_posts')),
			'time'           => time(),
		), false);
	}

	/**
	 * @return array|null
	 */
	public static function getBackup()
	{
		$backup = get_option(self::BACKUP_OPTION, null);

		if (!is_array($backup) || !isset($backup['show_on_front'])) {
			return null;
		}

		return $backup;
	}

	/**
	 * Puts back the saved Reading settings and removes the backup. The pages created by the builder are not deleted.
	 * A saved homepage / posts page that a demo import moved to the trash is taken out of the trash first, with
	 * the status it had, so the restored homepage can be shown.
	 *
	 * @return bool
	 */
	public static function restoreReadingSettings()
	{
		$backup = self::getBackup();
		if (!$backup) {
			return false;
		}

		$show_on_front = $backup['show_on_front'] === 'page' ? 'page' : 'posts';

		self::beginOwnChange();
		foreach (array(intval($backup['page_on_front']), intval($backup['page_for_posts'])) as $page_id) {
			if ($page_id && get_post_status($page_id) === 'trash') {
				add_filter('wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10, 3);
				wp_untrash_post($page_id);
				remove_filter('wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10);
			}
		}
		update_option('show_on_front', $show_on_front);
		update_option('page_on_front', intval($backup['page_on_front']));
		update_option('page_for_posts', intval($backup['page_for_posts']));
		self::endOwnChange();

		delete_option(self::BACKUP_OPTION);

		return true;
	}

	public static function discardBackup()
	{
		delete_option(self::BACKUP_OPTION);
	}

	/**
	 * The saved Reading settings are the current ones: nothing to restore ( e.g. a demo import whose files do not
	 * set a homepage, or an import stopped before its Reading step ).
	 *
	 * @return bool
	 */
	public static function backupMatchesReadingSettings()
	{
		$backup = self::getBackup();
		if (!$backup) {
			return false;
		}

		return ($backup['show_on_front'] === 'page' ? 'page' : 'posts') === (get_option('show_on_front') === 'page' ? 'page' : 'posts')
			&& intval($backup['page_on_front']) === intval(get_option('page_on_front'))
			&& intval($backup['page_for_posts']) === intval(get_option('page_for_posts'));
	}

	/**
	 * End of a demo import: no notice when the import left the Reading settings as they were.
	 */
	public static function discardBackupIfUnchanged()
	{
		if (self::backupMatchesReadingSettings()) {
			self::discardBackup();
		}
	}

	public static function shouldShowNotice()
	{
		return current_user_can('manage_options') && self::getBackup() !== null && !self::backupMatchesReadingSettings() && self::isNoticeScreen();
	}

	/**
	 * The screens where the notice is shown: Dashboard, Plugins, Settings > Reading, the Pages list and the Colibri
	 * pages ( the theme's "Colibri Settings" page appearance_page_<theme>-page-info, any screen of the builder ).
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
		$screens = (array) apply_filters('colibri_page_builder/front_page_notice/screens', array('dashboard', 'plugins', 'options-reading', 'edit-page'));

		return in_array($id, $screens, true)
			|| preg_match('/^appearance_page_[a-z0-9_-]+-page-info$/', $id)
			|| strpos($id, 'colibri') !== false;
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
		if (!self::shouldShowNotice()) {
			return;
		}

		// The page that is the homepage now ( the builder's "Front Page", or the one a demo import set ); none when the
		// homepage shows the latest posts.
		$front_page_id = get_option('show_on_front') === 'page' ? intval(get_option('page_on_front')) : 0;
		$front_page    = $front_page_id ? get_the_title($front_page_id) : '';
		?>
		<div class="notice notice-info is-dismissible colibri-page-builder-front-page-notice"
			 data-dismiss-url="<?php echo esc_url(self::getActionUrl(self::KEEP_ACTION)); ?>">
			<p>
				<?php
				if ($front_page) {
					echo esc_html(sprintf(
						/* translators: %s: title of the page set as homepage */
						__('Colibri Page Builder set the page "%s" as your homepage (Settings > Reading). Your previous homepage settings were saved.', 'colibri-page-builder'),
						$front_page
					));
				} else {
					echo esc_html__('Colibri Page Builder changed your homepage (Settings > Reading). Your previous homepage settings were saved.', 'colibri-page-builder');
				}
				?>
			</p>
			<p>
				<a class="button button-primary" href="<?php echo esc_url(self::getActionUrl(self::RESTORE_ACTION)); ?>">
					<?php echo esc_html__('Restore previous homepage settings', 'colibri-page-builder'); ?>
				</a>
				<a class="button" href="<?php echo esc_url(self::getActionUrl(self::KEEP_ACTION)); ?>">
					<?php echo esc_html__('Keep the new homepage', 'colibri-page-builder'); ?>
				</a>
			</p>
		</div>
		<?php
	}

	/**
	 * The notice's X button also answers "keep", so the notice does not come back on the next page.
	 */
	public static function enqueueDismissScript()
	{
		if (!self::shouldShowNotice()) {
			return;
		}

		$script = "document.addEventListener('click', function (event) {"
			. "var button = event.target && event.target.closest ? event.target.closest('.colibri-page-builder-front-page-notice .notice-dismiss') : null;"
			. "if (!button || !window.fetch) { return; }"
			. "var url = button.closest('.colibri-page-builder-front-page-notice').getAttribute('data-dismiss-url');"
			. "if (url) { window.fetch(url, { credentials: 'same-origin' }); }"
			. "});";

		wp_add_inline_script('common', $script);
	}

	public static function onRestore()
	{
		self::checkRequest(self::RESTORE_ACTION);

		self::restoreReadingSettings();

		wp_safe_redirect(admin_url('options-reading.php'));
		exit;
	}

	public static function onKeep()
	{
		self::checkRequest(self::KEEP_ACTION);

		self::discardBackup();

		$redirect = wp_get_referer();
		wp_safe_redirect($redirect ? $redirect : admin_url());
		exit;
	}

	private static function checkRequest($action)
	{
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('Sorry, you are not allowed to change the homepage settings.', 'colibri-page-builder'), '', array('response' => 403));
		}

		check_admin_referer($action);
	}
}
