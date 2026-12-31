<?php

namespace ColibriWP\PageBuilder;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Serves the Google Fonts chosen in the builder from the site's own server.
 *
 * Public site and Customizer preview. The editor's font picker ( admin only ) still previews the fonts it lists from
 * Google while fonts are chosen.
 *
 * - Local by default, on new and existing sites: visitors' browsers never request fonts.googleapis.com or
 *   fonts.gstatic.com unless an administrator turns on "Load fonts from Google"
 *   ( options.theme.global.googleFonts.loadFromGoogle, saved true only; see loadsFromGoogle() ). The older
 *   "Serve Google Fonts locally" value ( serveLocally ) is not read any more: imported demos may contain false, so it
 *   is not a choice made for the site's visitors.
 * - An administrator's save in the builder, a demo import or the theme's design downloaded at the administrator's
 *   request ( startCopy() ), otherwise the first page view, starts a WP-Cron single event that downloads and checks
 *   every font the site uses; then the
 *   copied files are used and the page caches are purged. Meanwhile, fonts not copied yet are served by
 *   GoogleFontsLocalLoader ( the server downloads them, not the visitor ).
 * - No fallback to Google: when the copy failed ( 3 attempts with backoff ) or a font cannot be served locally
 *   ( uploads not writable ), the page uses the fallback fonts of its font-family ( mode 'none' ) and administrators
 *   get a dismissible notice with "Try again".
 * - "Load fonts from Google" turned on: the state is 'disabled' and no background copy is scheduled; turning it off
 *   again starts the copy over.
 * - Where the WordPress font API exists ( wp_font_dir() 6.5+, wp_print_font_faces() 6.4+ ) the files go to
 *   wp_font_dir() and the @font-face rules are printed with wp_print_font_faces(). The wp_font_family / wp_font_face
 *   posts of the Font Library are not created: they are managed through the Font Library REST API and the Site Editor,
 *   and a classic theme like ColibriWP does not use them.
 * - Elsewhere ( or for fonts not copied yet ) GoogleFontsLocalLoader serves the fonts from
 *   uploads/colibri-google-fonts-cache, as the "serve locally" option always did.
 * - Every subset Google returns is copied ( latin, latin-ext, cyrillic, greek, vietnamese... ), as Google serves
 *   them: the unicode-range of each @font-face makes the browser download only the files the page's text needs.
 * - The URLs printed with wp_print_font_faces() follow wp_font_dir() as it is at print time, so the copied files must
 *   still be there ( a font_dir filter added later, uploads moved, a migration, deleted files ). The manifest keeps the
 *   folder of the copy; see checkCoreFiles(). Weights whose files are missing are treated as not copied: the page
 *   falls back to GoogleFontsLocalLoader ( or the fallback fonts ), as before the copy, and the background copy runs
 *   again.
 */
class LocalGoogleFonts {

	const STATE_OPTION    = 'colibri_page_builder_local_google_fonts';
	const MANIFEST_OPTION = 'colibri_page_builder_local_google_fonts_files';
	const CRON_HOOK       = 'colibri_page_builder_local_google_fonts_sync';
	const LOCK            = 'colibri_page_builder_local_google_fonts_lock';
	const ADMIN_ACTION    = 'colibri_page_builder_local_google_fonts';

	const MAX_ATTEMPTS  = 3;
	const TIME_BUDGET   = 20;
	const MAX_FILE_SIZE = 5242880;

	// How often the front end checks every copied file ( seconds ); between checks, one file is checked per request.
	const CHECK_INTERVAL = 43200;

	const CORE_SUBDIR = 'colibri-page-builder';

	/**
	 * Format of the copied-files manifest. 1: only the subsets of the site's locale were copied ( development
	 * builds before this one ); 2: every subset. A copy in an older format is copied again once ( see sync() ).
	 */
	const MANIFEST_FORMAT = 2;

	private static $instance = null;

	private $google_css_url = 'https://fonts.googleapis.com/css';
	private $user_agent     = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:97.0) Gecko/20100101 Firefox/97.0';

	private $faces_to_print = array();

	/**
	 * @return LocalGoogleFonts
	 */
	public static function getInstance() {
		if ( ! static::$instance ) {
			static::$instance = new static();
		}

		return static::$instance;
	}

	public static function register() {
		$self = static::getInstance();

		// Nothing runs on init or activation: the copy starts with an administrator's action ( startCopy() ) or the
		// first page view ( frontendMode() ).
		add_action( 'colibri_page_builder/deactivated', array( $self, 'clearSchedule' ) );
		add_action( static::CRON_HOOK, array( $self, 'sync' ) );

		// The administrator published the builder's changes in the Customizer ( ContentSetting::update(), after the data
		// is saved at priority 1 ): the copy starts. Not partials/update: the plugin also saves through it by itself, when
		// it regenerates the styles after the activation imported the default design.
		add_action( 'colibri_page_builder/content_setting_update', array( $self, 'startCopy' ), 20, 0 );

		// The builder saved new fonts: copy them in the background.
		add_action( 'update_option_extend_builder_theme', array( $self, 'onThemeDataSaved' ) );
		add_action( 'added_post_meta', array( $self, 'onPostMetaSaved' ), 10, 3 );
		add_action( 'updated_post_meta', array( $self, 'onPostMetaSaved' ), 10, 3 );

		// Content with new fonts brought by an administrator without the builder: a demo import, and the theme's design
		// downloaded at the administrator's request from the theme's start screen ( not the default design the plugin
		// imports when it is activated from the Plugins screen: the activation contacts no server ).
		add_action( 'extendthemes-ocdi/after_all_import_execution', array( $self, 'startCopy' ), 100, 0 );
		add_action(
			'colibri_page_builder/default_theme_data',
			function () use ( $self ) {
				if ( function_exists( '\ExtendBuilder\colibri_remote_default_import_requested' ) && \ExtendBuilder\colibri_remote_default_import_requested() ) {
					$self->startCopy();
				}
			},
			20
		);

		add_action( 'admin_notices', array( $self, 'adminNotice' ) );
		add_action( 'admin_post_' . static::ADMIN_ACTION, array( $self, 'handleAdminAction' ) );
	}

	/**
	 * An administrator's action brought fonts to the site ( the builder's save, a demo import, the theme's design
	 * downloaded at the administrator's request ): the copy of the fonts the site uses starts in the background,
	 * without waiting for a page view. Nothing with "Load fonts from Google" on; a failed copy waits for "Try again".
	 */
	public function startCopy() {
		if ( $this->loadsFromGoogle() ) {
			return;
		}

		$state = $this->getState();
		if ( $state === null ) {
			$this->saveState( $this->defaultState() );
			$this->scheduleSync( 0 );

			return;
		}

		if ( $state['status'] === 'disabled' ) {
			$this->restart( $state );

			return;
		}

		if ( $state['status'] !== 'failed' ) {
			$this->scheduleSync( 0 );
		}
	}

	/* ------------------------------------------------------------------ state */

	public function coreAvailable() {
		return function_exists( 'wp_font_dir' ) && function_exists( 'wp_print_font_faces' );
	}

	private function defaultState() {
		return array(
			'status'      => 'pending',
			'attempts'    => 0,
			'error'       => '',
			'failed_keys' => array(),
			'wanted'      => array(),
			'dismissed'   => false,
		);
	}

	public function getState() {
		$state = get_option( static::STATE_OPTION, null );
		if ( ! is_array( $state ) ) {
			return null;
		}

		// A state saved incomplete ( only some keys, or a list saved as something else ) is read complete.
		$state = array_merge( $this->defaultState(), $state );
		foreach ( array( 'failed_keys', 'wanted' ) as $key ) {
			if ( ! is_array( $state[ $key ] ) ) {
				$state[ $key ] = array();
			}
		}

		return $state;
	}

	private function saveState( $state ) {
		update_option( static::STATE_OPTION, $state, true );
	}

	public function getManifest() {
		$manifest = get_option( static::MANIFEST_OPTION, array() );
		if ( ! is_array( $manifest ) || ! isset( $manifest['backend'], $manifest['fonts'] ) || ! is_array( $manifest['fonts'] ) ) {
			$manifest = array(
				'backend' => '',
				'format'  => static::MANIFEST_FORMAT,
				'fonts'   => array(),
			);
		}

		// A manifest saved without a format comes from the copies that kept only the locale's subsets.
		$manifest['format'] = isset( $manifest['format'] ) ? (int) $manifest['format'] : 1;

		return $manifest;
	}

	/**
	 * The family / weight keys of the copied files.
	 */
	private function manifestKeys( $manifest ) {
		$keys = array();
		foreach ( $manifest['fonts'] as $family => $weights ) {
			if ( is_array( $weights ) && $weights ) {
				$keys[ $family ] = array_map( 'strval', array_keys( $weights ) );
			}
		}

		return $keys;
	}

	/**
	 * Whether the copied files must be copied again once, with every subset ( a manifest of an older format ).
	 */
	public function manifestOutdated( $manifest = null ) {
		$manifest = is_array( $manifest ) ? $manifest : $this->getManifest();

		return $manifest['format'] < static::MANIFEST_FORMAT && (bool) $this->manifestKeys( $manifest );
	}

	private function saveManifest( $manifest ) {
		update_option( static::MANIFEST_OPTION, $manifest, true );
	}

	/**
	 * Fonts are served locally ( "Load fonts from Google" is off; the callers check it ): the first time, the
	 * background copy is scheduled.
	 */
	public function maybeInitState() {
		$state = $this->getState();

		if ( $state === null ) {
			$this->saveState( $this->defaultState() );
			$this->scheduleSync( 0 );

			return;
		}

		// "Load fonts from Google" turned off again ( or a state left by the old "Serve Google Fonts locally"
		// switch turned off ): the copy starts over.
		if ( $state['status'] === 'disabled' ) {
			$this->restart( $state );

			return;
		}

		// A lost event ( e.g. the cron option was reset ) must not leave the copy waiting forever.
		if ( $state['status'] === 'pending' && ! wp_next_scheduled( static::CRON_HOOK ) ) {
			$this->scheduleSync( 0 );

			return;
		}

		// Files copied by an older version with only some subsets: copied again once in the background. The site
		// keeps serving the files it has meanwhile ( never Google ).
		if ( $state['status'] === 'local' && ! wp_next_scheduled( static::CRON_HOOK ) && $this->manifestOutdated() ) {
			$this->scheduleSync( 0 );
		}
	}

	/**
	 * "Load fonts from Google" turned on: final state, no background copy is scheduled.
	 */
	private function disable( $state ) {
		if ( $state['status'] !== 'disabled' ) {
			$state['status']   = 'disabled';
			$state['attempts'] = 0;
			$state['error']    = '';
			$this->saveState( $state );
		}

		if ( wp_next_scheduled( static::CRON_HOOK ) ) {
			$this->clearSchedule();
		}
	}

	/**
	 * Back to local fonts: the copy starts over, as after the update.
	 */
	private function restart( $state ) {
		$state['status']      = 'pending';
		$state['wanted']      = $this->mergeKeys( $state['wanted'], $state['failed_keys'] );
		$state['failed_keys'] = array();
		$state['attempts']    = 0;
		$state['error']       = '';
		$state['dismissed']   = false;
		$this->saveState( $state );
		$this->scheduleSync( 0 );
	}

	public function scheduleSync( $delay = 0 ) {
		if ( wp_next_scheduled( static::CRON_HOOK ) ) {
			return;
		}
		wp_schedule_single_event( time() + max( 0, (int) $delay ), static::CRON_HOOK );
	}

	public function clearSchedule() {
		wp_clear_scheduled_hook( static::CRON_HOOK );
	}

	public function scheduleTopUp() {
		$state = $this->getState();
		if ( $state && $state['status'] === 'local' && ! $this->loadsFromGoogle() ) {
			$this->scheduleSync( 60 );
		}
	}

	/**
	 * The builder's theme data was saved: the "Load fonts from Google" switch may have changed.
	 */
	public function onThemeDataSaved() {
		if ( $this->loadsFromGoogle() ) {
			// Turned on: no copy.
			$state = $this->getState();
			if ( $state ) {
				$this->disable( $state );
			}
			return;
		}

		// Not started yet: the theme data is also written without an administrator's save ( the plugin's activation and
		// its styles regeneration, the theme's default data, a step of a demo import ), and nothing is started here. The
		// copy starts with an administrator's action ( startCopy(): the Customizer's publish, the end of a demo import,
		// the theme's design downloaded on request ) or the first page that uses the fonts ( frontendMode() ).
		// wp.org review 2026-12-21: the activation does not contact external servers.
		if ( $this->getState() === null ) {
			return;
		}

		// Local ( default ): the copy starts over if it was turned off, and new fonts are copied in the background.
		$this->maybeInitState();
		$this->scheduleTopUp();
	}

	public function onPostMetaSaved( $meta_id, $object_id, $meta_key ) {
		if ( $meta_key === 'extend_builder' ) {
			$this->scheduleTopUp();
		}
	}

	/**
	 * The "Load fonts from Google" opt-in ( off by default ): true only when an administrator saved it on. Then the
	 * visitors' browsers load the fonts from fonts.googleapis.com / fonts.gstatic.com.
	 *
	 * @param array|null $data the current builder data ( Customizer preview: with the unsaved changes ), or null for
	 *                         the saved theme data.
	 */
	public function loadsFromGoogle( $data = null ) {
		if ( is_array( $data ) ) {
			$value = \ExtendBuilder\array_get_value( $data, 'options.theme.global.googleFonts.loadFromGoogle', null );
		} else {
			//phpcs:ignore WordPress.WP.DeprecatedFunctions.get_theme_dataFound -- ExtendBuilder\get_theme_data(), not the core function.
			$value = \ExtendBuilder\get_theme_data( 'global.googleFonts.loadFromGoogle', false, null );
		}

		return in_array( $value, array( true, 1, '1', 'true' ), true );
	}

	/* ------------------------------------------------------------------ keys */

	private function normalizeFamily( $family ) {
		$family = trim( (string) $family );
		if ( $family === '' || strlen( $family ) > 100 || ! preg_match( '/^[A-Za-z0-9 _\-]+$/', $family ) ) {
			return null;
		}

		return $family;
	}

	private function normalizeWeight( $weight ) {
		$weight = strtolower( trim( (string) $weight ) );
		if ( $weight === 'regular' ) {
			return '400';
		}
		if ( $weight === 'italic' ) {
			return '400italic';
		}
		if ( ! preg_match( '/^[1-9][0-9]{0,2}(italic)?$/', $weight ) ) {
			return null;
		}

		return $weight;
	}

	/**
	 * @param array $fonts family => array( 'weights' => array( ... ) ), as built by the builder.
	 *
	 * @return array family => list of weight keys ( '400', '700italic' ).
	 */
	public function fontKeys( $fonts ) {
		$keys = array();
		if ( ! is_array( $fonts ) ) {
			return $keys;
		}

		foreach ( $fonts as $family => $font ) {
			$family = $this->normalizeFamily( $family );
			if ( ! $family || ! is_array( $font ) || ! isset( $font['weights'] ) ) {
				continue;
			}
			foreach ( (array) $font['weights'] as $weight ) {
				if ( is_array( $weight ) ) {
					continue;
				}
				$weight = $this->normalizeWeight( $weight );
				if ( $weight ) {
					$keys[ $family ][ $weight ] = true;
				}
			}
		}

		foreach ( $keys as $family => $weights ) {
			$keys[ $family ] = array_keys( $weights );
		}

		return $keys;
	}

	private function mergeKeys( $a, $b ) {
		foreach ( $b as $family => $weights ) {
			$current      = isset( $a[ $family ] ) ? $a[ $family ] : array();
			$a[ $family ] = array_values( array_unique( array_merge( $current, (array) $weights ) ) );
		}

		return $a;
	}

	private function missingKeys( $keys, $manifest, $backend ) {
		if ( $manifest['backend'] !== $backend ) {
			return $keys;
		}

		$missing = array();
		foreach ( $keys as $family => $weights ) {
			foreach ( $weights as $weight ) {
				if ( ! isset( $manifest['fonts'][ $family ][ $weight ] ) ) {
					$missing[ $family ][] = $weight;
				}
			}
		}

		return $missing;
	}

	private function intersectKeys( $keys, $other ) {
		$found = array();
		foreach ( $keys as $family => $weights ) {
			if ( ! isset( $other[ $family ] ) ) {
				continue;
			}
			$common = array_values( array_intersect( $weights, (array) $other[ $family ] ) );
			if ( $common ) {
				$found[ $family ] = $common;
			}
		}

		return $found;
	}

	private function removeKeys( $keys, $remove ) {
		foreach ( (array) $remove as $family => $weights ) {
			if ( ! isset( $keys[ $family ] ) ) {
				continue;
			}
			$keys[ $family ] = array_values( array_diff( $keys[ $family ], (array) $weights ) );
			if ( ! $keys[ $family ] ) {
				unset( $keys[ $family ] );
			}
		}

		return $keys;
	}

	/* ------------------------------------------------------------------ front end */

	/**
	 * Decides how the page's Google Fonts are loaded.
	 *
	 * @param array $fonts        the page's fonts ( extend_builder/google_fonts ).
	 * @param bool  $from_google  the "Load fonts from Google" opt-in ( loadsFromGoogle() ).
	 *
	 * @return string 'google' ( fonts.googleapis.com, only with the opt-in ), 'core' ( local files printed with
	 *                wp_print_font_faces() ), 'legacy' ( GoogleFontsLocalLoader: the server downloads the fonts not
	 *                copied yet ) or 'none' ( no web font: the copy failed or the fonts cannot be served locally;
	 *                the page uses the fallback fonts of its font-family, never Google ).
	 */
	public function frontendMode( $fonts, $from_google ) {
		if ( $from_google ) {
			// A pending copy ( and its queued event ) left from before the opt-in was turned on ends here.
			$state = $this->getState();
			if ( $state !== null ) {
				$this->disable( $state );
			}

			return 'google';
		}

		$this->maybeInitState();
		$state = $this->getState();
		if ( $state === null ) {
			// Several first page views at the same time: the option another request is adding can be missing from
			// this request's cache. Work with a complete default state ( want() saves it whole ).
			$state = $this->defaultState();
		}
		$keys  = $this->fontKeys( $fonts );

		$backend  = $this->coreAvailable() ? 'core' : 'legacy';
		$manifest = $this->getManifest();
		$dir      = null;

		// Files that are no longer where wp_font_dir() points now are dropped from the manifest: their weights are
		// missing, so the page falls back below and the background copy runs again ( want() ).
		if ( $backend === 'core' && $manifest['backend'] === 'core' ) {
			$dir      = $this->coreFontsDir();
			$manifest = $this->checkCoreFiles( $manifest, $dir['path'], false );
		}

		$missing = $this->missingKeys( $keys, $manifest, $backend );

		if ( $missing ) {
			$this->want( $missing, $state );
		}

		if ( ! $missing && $backend === 'core' ) {
			$this->queueFaces( $keys, $manifest, $dir );

			return 'core';
		}

		// The copy failed ( after MAX_ATTEMPTS ), or fonts not copied yet cannot be served through the loader ( it
		// needs a writable cache folder ): no request to Google. The fonts already copied are used, the others
		// show the fallback fonts until "Try again" ( admin notice ) copies them.
		$failed = $state['status'] === 'failed' || $this->intersectKeys( $keys, $state['failed_keys'] );
		if ( $missing && ( $failed || ! $this->legacyCanWrite() ) ) {
			if ( $backend === 'core' ) {
				$this->queueFaces( $this->removeKeys( $keys, $missing ), $manifest, $dir );
			}

			return 'none';
		}

		return 'legacy';
	}

	private function want( $missing, $state ) {
		$new = $this->removeKeys( $missing, $state['wanted'] );
		$new = $this->removeKeys( $new, $state['failed_keys'] );

		if ( $new ) {
			$state['wanted'] = $this->mergeKeys( $state['wanted'], $new );
			$this->saveState( $state );
		}

		// Keys that already failed wait for "Try again"; scheduleSync() does nothing while an event is queued.
		if ( $state['status'] !== 'failed' && $this->removeKeys( $missing, $state['failed_keys'] ) ) {
			$this->scheduleSync( 0 );
		}
	}

	private function legacyCanWrite() {
		$upload_dir = wp_upload_dir( null, false );
		$dir        = untrailingslashit( $upload_dir['basedir'] ) . '/colibri-google-fonts-cache';

		return wp_is_writable( is_dir( $dir ) ? $dir : $upload_dir['basedir'] );
	}

	private function coreFontsDir() {
		$font_dir = wp_font_dir( false );

		return array(
			'path' => untrailingslashit( $font_dir['path'] ) . '/' . static::CORE_SUBDIR,
			'url'  => untrailingslashit( $font_dir['url'] ) . '/' . static::CORE_SUBDIR,
		);
	}

	/**
	 * Checks that the copied files are still in $path, the folder wp_font_dir() points to now. Front end: one
	 * is_file() per request ( the first file of the manifest ); every file when the folder changed, when that file
	 * is missing, or every CHECK_INTERVAL. The background copy ( $in_sync ) always checks every file.
	 *
	 * @return array the manifest without the weights that have a missing file ( saved when it changed ).
	 */
	private function checkCoreFiles( $manifest, $path, $in_sync ) {
		$witness = null;
		foreach ( $manifest['fonts'] as $weights ) {
			foreach ( (array) $weights as $faces ) {
				if ( is_array( $faces ) && isset( $faces[0]['file'] ) ) {
					$witness = $faces[0]['file'];
					break 2;
				}
			}
		}

		if ( ! $in_sync ) {
			if ( $witness === null ) {
				return $manifest;
			}

			$moved = ! isset( $manifest['dir'] ) || $manifest['dir'] !== $path;
			$due   = empty( $manifest['checked'] ) || (int) $manifest['checked'] + static::CHECK_INTERVAL < time();
			if ( ! $moved && ! $due && is_file( $path . '/' . $witness ) ) {
				return $manifest;
			}
		}

		$dropped = false;
		foreach ( $manifest['fonts'] as $family => $weights ) {
			foreach ( (array) $weights as $weight => $faces ) {
				foreach ( (array) $faces as $face ) {
					if ( ! isset( $face['file'] ) || ! is_file( $path . '/' . $face['file'] ) ) {
						unset( $manifest['fonts'][ $family ][ $weight ] );
						$dropped = true;
						break;
					}
				}
			}
			if ( empty( $manifest['fonts'][ $family ] ) ) {
				unset( $manifest['fonts'][ $family ] );
			}
		}

		$manifest['dir']     = $path;
		$manifest['checked'] = time();
		if ( $dropped ) {
			// Cached pages may link to the missing files: purged once the files are copied again ( sync() ).
			$manifest['repaired'] = 1;
		}

		// While the background copy runs it saves the manifest itself; this request only uses the checked copy.
		if ( ! $in_sync && ! get_transient( static::LOCK ) ) {
			$this->saveManifest( $manifest );
		}

		return $manifest;
	}

	private function queueFaces( $keys, $manifest, $dir = null ) {
		if ( ! $keys ) {
			return;
		}

		$dir   = $dir ? $dir : $this->coreFontsDir();
		$fonts = array();
		foreach ( $keys as $family => $weights ) {
			foreach ( $weights as $weight ) {
				foreach ( $manifest['fonts'][ $family ][ $weight ] as $face ) {
					$fonts[ $family ][] = array(
						'font-family'   => $family,
						'font-style'    => $face['style'],
						'font-weight'   => $face['weight'],
						'font-display'  => 'swap',
						'src'           => array( $dir['url'] . '/' . $face['file'] ),
						'unicode-range' => $face['range'],
					);
				}
			}
		}

		if ( ! $fonts ) {
			return;
		}

		$this->faces_to_print = $fonts;
		if ( ! has_action( 'wp_head', array( $this, 'printFaces' ) ) ) {
			add_action( 'wp_head', array( $this, 'printFaces' ), 9 );
		}
	}

	public function printFaces() {
		// Never call it with an empty list: it would print the theme.json fonts a second time.
		if ( $this->faces_to_print ) {
			wp_print_font_faces( $this->faces_to_print );
		}
	}

	/* ------------------------------------------------------------------ background copy */

	/**
	 * Every Google font the site uses: theme fonts, the fonts of every page and partial, and the fonts
	 * that the front end found without a local copy.
	 */
	private function siteFontKeys( $state ) {
		//phpcs:ignore WordPress.WP.DeprecatedFunctions.get_theme_dataFound -- ExtendBuilder\get_theme_data(), not the core function.
		$keys = $this->fontKeys( \ExtendBuilder\get_theme_data( 'fonts.google', false, array() ) );

		$post_types = array_values( array_diff( get_post_types(), array( 'revision', 'attachment', 'nav_menu_item' ) ) );
		$paged      = 1;
		do {
			$query = new \WP_Query(
				array(
					'post_type'        => $post_types,
					'post_status'      => array( 'publish', 'private', 'future', 'draft', 'pending' ),
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- background job; builder data lives only in this meta.
					'meta_key'         => 'extend_builder',
					'fields'           => 'ids',
					'posts_per_page'   => 200,
					'paged'            => $paged,
					'orderby'          => 'ID',
					'order'            => 'ASC',
					'no_found_rows'    => true,
					'suppress_filters' => true,
					'lang'             => '',
				)
			);

			update_meta_cache( 'post', $query->posts );
			foreach ( $query->posts as $post_id ) {
				$meta  = get_post_meta( $post_id, 'extend_builder', true );
				$fonts = is_array( $meta ) ? \ExtendBuilder\array_get_value( $meta, 'meta.fonts.google', array() ) : array();
				$keys  = $this->mergeKeys( $keys, $this->fontKeys( $fonts ) );
			}
			$paged++;
		} while ( count( $query->posts ) === 200 );

		return $this->mergeKeys( $keys, $state['wanted'] );
	}

	public function sync() {
		$state = $this->getState();
		if ( $state === null ) {
			return;
		}

		// "Load fonts from Google" turned on: nothing to do, and nothing to schedule again.
		if ( $this->loadsFromGoogle() ) {
			$this->disable( $state );
			return;
		}

		if ( $state['status'] === 'failed' ) {
			return;
		}

		if ( get_transient( static::LOCK ) ) {
			$this->scheduleSync( 60 );
			return;
		}
		set_transient( static::LOCK, 1, 5 * MINUTE_IN_SECONDS );

		$started  = microtime( true );
		$backend  = $this->coreAvailable() ? 'core' : 'legacy';
		$manifest = $this->getManifest();
		if ( $manifest['backend'] !== $backend ) {
			$manifest = array(
				'backend' => $backend,
				'format'  => static::MANIFEST_FORMAT,
				'fonts'   => array(),
			);
		}

		// Only the files still in the current font folder count as copied; the others are copied again here.
		if ( $backend === 'core' ) {
			$dir      = $this->coreFontsDir();
			$manifest = $this->checkCoreFiles( $manifest, $dir['path'], true );
		}

		$keys    = $this->siteFontKeys( $state );
		$missing = $this->missingKeys( $keys, $manifest, $backend );
		$error   = '';

		// A copy of an older format ( only the locale's subsets ) is copied again once, family by family. Its
		// entries stay in the manifest, and in use on the front end, until the new files replace them; files
		// already on disk are not downloaded again. The families done are recorded ( 'resynced' ), so a run cut by
		// the time budget continues where it stopped.
		$resync    = $manifest['format'] < static::MANIFEST_FORMAT;
		$done      = $resync && isset( $manifest['resynced'] ) && is_array( $manifest['resynced'] ) ? $manifest['resynced'] : array();
		$outdated  = $resync ? $this->removeKeys( $this->manifestKeys( $manifest ), $done ) : array();
		$to_copy   = $this->mergeKeys( $missing, $outdated );
		$refreshed = array();

		if ( $to_copy ) {
			$dir = $this->targetDir( $backend );
			if ( ! $dir ) {
				$error = 'not_writable';
			} else {
				foreach ( $to_copy as $family => $weights ) {
					$result = microtime( true ) - $started > static::TIME_BUDGET
						? new \WP_Error( 'time_budget' )
						: $this->copyFamily( $family, $weights, $backend, $dir, $started );

					if ( is_wp_error( $result ) && $result->get_error_code() === 'time_budget' ) {
						// Continue in a new request; this is not a failed attempt. Checked files are kept and skipped.
						if ( $resync ) {
							$manifest['resynced'] = $this->mergeKeys( $done, $this->intersectKeys( $refreshed, $outdated ) );
						}
						$this->saveManifest( $manifest );
						delete_transient( static::LOCK );
						$this->clearSchedule();
						wp_schedule_single_event( time() + 10, static::CRON_HOOK );

						return;
					}

					if ( is_wp_error( $result ) ) {
						$error = $result->get_error_code();
						continue;
					}
					foreach ( $result as $weight => $faces ) {
						$refreshed[ $family ][] = (string) $weight;
						// A family Google no longer knows keeps the files copied before.
						if ( ! $faces && ! empty( $manifest['fonts'][ $family ][ $weight ] ) ) {
							continue;
						}
						$manifest['fonts'][ $family ][ $weight ] = $faces;
					}
				}
			}
		}

		$resynced = false;
		if ( $resync ) {
			$not_refreshed = $this->removeKeys( $outdated, $refreshed );
			$all_done      = $this->mergeKeys( $done, $this->intersectKeys( $refreshed, $outdated ) );
			$attempts      = isset( $manifest['resync_attempts'] ) ? (int) $manifest['resync_attempts'] + 1 : 1;

			// Done, or out of attempts ( the families that could not be copied again keep their older files ).
			if ( ! $not_refreshed || $attempts >= static::MAX_ATTEMPTS ) {
				$resynced           = (bool) $all_done;
				$manifest['format'] = static::MANIFEST_FORMAT;
				unset( $manifest['resync_attempts'], $manifest['resynced'] );
			} else {
				$manifest['resync_attempts'] = $attempts;
				$manifest['resynced']        = $all_done;
			}
		}

		$this->saveManifest( $manifest );
		$missing = $this->missingKeys( $keys, $manifest, $backend );
		$state   = $this->getState();

		if ( ! $missing ) {
			$recovered = $this->intersectKeys( $state['failed_keys'], $keys );
			$purge     = $state['status'] === 'pending' || $recovered;

			$state['status']      = 'local';
			$state['attempts']    = 0;
			$state['error']       = '';
			$state['failed_keys'] = $this->removeKeys( $state['failed_keys'], $keys );
			$state['wanted']      = $this->removeKeys( $state['wanted'], $keys );
			$this->saveState( $state );
			delete_transient( static::LOCK );

			// Cached pages print the @font-face rules: purged after the switch to local files and after the files
			// were copied again with every subset or after missing files were copied again ( checkCoreFiles() ).
			$repaired = ! empty( $manifest['repaired'] );
			if ( $repaired ) {
				unset( $manifest['repaired'] );
				$this->saveManifest( $manifest );
			}

			if ( $purge || $resynced || $repaired ) {
				$this->purgePageCaches();
			}

			// The new copy of an older manifest is not complete yet: tried again later ( MAX_ATTEMPTS times ).
			if ( $this->manifestOutdated( $manifest ) ) {
				$this->clearSchedule();
				wp_schedule_single_event( time() + 30 * MINUTE_IN_SECONDS, static::CRON_HOOK );
			}

			return;
		}

		$state['attempts']++;
		$state['error'] = $error ? $error : 'download_failed';

		if ( $state['attempts'] < static::MAX_ATTEMPTS ) {
			$this->saveState( $state );
			delete_transient( static::LOCK );
			$backoff = $state['attempts'] === 1 ? 5 * MINUTE_IN_SECONDS : 30 * MINUTE_IN_SECONDS;
			// Replaces an event queued meanwhile by a page view, so the backoff holds.
			$this->clearSchedule();
			wp_schedule_single_event( time() + $backoff, static::CRON_HOOK );

			return;
		}

		// Out of attempts: the pages using these fonts show their fallback fonts ( never Google ); the notice says why.
		$state['attempts'] = 0;
		if ( $state['status'] === 'pending' ) {
			$state['status']    = 'failed';
			$state['dismissed'] = false;
		} else {
			// Show the notice again only for fonts that had not failed before.
			if ( $this->removeKeys( $missing, $state['failed_keys'] ) ) {
				$state['dismissed'] = false;
			}
			$state['failed_keys'] = $this->mergeKeys( $state['failed_keys'], $missing );
			$state['wanted']      = $this->removeKeys( $state['wanted'], $missing );
		}
		$this->saveState( $state );
		delete_transient( static::LOCK );
	}

	/**
	 * The folder the files go to, created and writable, or null.
	 */
	private function targetDir( $backend ) {
		if ( $backend === 'core' ) {
			$dir = $this->coreFontsDir();
			$dir = $dir['path'];
		} else {
			$dir = GoogleFontsLocalLoader::getInstance()->getLocalFontsDir();
		}

		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return null;
		}

		if ( ! wp_is_writable( $dir ) ) {
			return null;
		}

		$real = realpath( $dir );

		return $real ? $real : null;
	}

	/**
	 * Downloads one family's files and checks them.
	 *
	 * @return array|\WP_Error weight key => list of faces.
	 */
	private function copyFamily( $family, $weights, $backend, $dir, $started ) {
		// No subset parameter: Google returns every subset of the family, each with its unicode-range.
		$css_url = add_query_arg(
			array(
				'family'  => urlencode( $family . ':' . implode( ',', $weights ) ),
				'display' => 'swap',
			),
			$this->google_css_url
		);

		$response = wp_safe_remote_get(
			$css_url,
			array(
				'timeout'    => 15,
				'user-agent' => $this->user_agent,
			)
		);

		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'download_failed' );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		// Google does not know the family ( renamed or removed ): visitors would get nothing from Google either.
		if ( $code === 400 || $code === 404 ) {
			return array_fill_keys( $weights, array() );
		}

		if ( $code !== 200 ) {
			return new \WP_Error( 'download_failed' );
		}

		// Every subset is kept, as Google serves them ( a site in English may have Cyrillic or Greek text ).
		$faces = $this->parseCSS( wp_remote_retrieve_body( $response ) );

		$result = array_fill_keys( $weights, array() );
		foreach ( $faces as $face ) {
			$key = $face['weight'] . ( $face['style'] === 'italic' ? 'italic' : '' );
			if ( ! isset( $result[ $key ] ) ) {
				continue;
			}

			if ( microtime( true ) - $started > static::TIME_BUDGET ) {
				return new \WP_Error( 'time_budget' );
			}

			$file = $this->copyFile( $face, $family, $key, $backend, $dir );
			if ( is_wp_error( $file ) ) {
				return $file;
			}

			$result[ $key ][] = array(
				'file'   => $file,
				'style'  => $face['style'],
				'weight' => $face['weight'],
				'range'  => $face['range'],
			);
		}

		return $result;
	}

	public function parseCSS( $css ) {
		$faces = array();
		if ( ! is_string( $css ) || ! preg_match_all( '#(?:/\*\s*([^*]*?)\s*\*/\s*)?@font-face\s*\{([^}]*)\}#', $css, $matches, PREG_SET_ORDER ) ) {
			return $faces;
		}

		foreach ( $matches as $match ) {
			$props = array();
			foreach ( explode( ';', $match[2] ) as $declaration ) {
				$pair = explode( ':', $declaration, 2 );
				if ( count( $pair ) === 2 ) {
					$props[ strtolower( trim( $pair[0] ) ) ] = trim( $pair[1] );
				}
			}

			if ( ! isset( $props['src'] ) || ! preg_match( '#url\(\s*[\'"]?([^\'")\s]+)[\'"]?\s*\)#', $props['src'], $src ) ) {
				continue;
			}

			$weight = isset( $props['font-weight'] ) ? $props['font-weight'] : '400';
			$style  = isset( $props['font-style'] ) ? strtolower( $props['font-style'] ) : 'normal';
			$range  = isset( $props['unicode-range'] ) ? $props['unicode-range'] : '';

			if ( ! preg_match( '/^[1-9][0-9]{0,2}$/', $weight ) || ! in_array( $style, array( 'normal', 'italic' ), true ) ) {
				continue;
			}
			if ( $range !== '' && ! preg_match( '/^[uU]\+[0-9A-Fa-f?\-, uU+]+$/', $range ) ) {
				continue;
			}

			$faces[] = array(
				'subset' => strtolower( trim( $match[1] ) ),
				'url'    => $src[1],
				'weight' => $weight,
				'style'  => $style,
				'range'  => $range,
			);
		}

		return $faces;
	}

	private function isAllowedFontURL( $url ) {
		return strpos( $url, '..' ) === false
			&& (bool) preg_match( '#^https://fonts\.gstatic\.com/s/[A-Za-z0-9_\-/.]+\.(woff2|woff)$#', $url );
	}

	/**
	 * Downloads one font file into $dir and checks it. Returns the file name ( relative to $dir ).
	 */
	private function copyFile( $face, $family, $weight_key, $backend, $dir ) {
		$url = $face['url'];
		if ( ! $this->isAllowedFontURL( $url ) ) {
			return new \WP_Error( 'invalid_file' );
		}

		$extension = pathinfo( $url, PATHINFO_EXTENSION );

		if ( $backend === 'core' ) {
			$name = sanitize_file_name( sanitize_title( $family ) . '-' . $weight_key . '-' . substr( md5( $url ), 0, 12 ) . '.' . $extension );
		} else {
			// Same name the loader looks for: md5 of the path after https://fonts.gstatic.com/s .
			$name = basename( GoogleFontsLocalLoader::getInstance()->getLocalFontFilePath( substr( $url, strlen( 'https://fonts.gstatic.com/s' ) ) ) );
		}

		$path = $dir . '/' . $name;

		if ( $this->isValidFontFile( $path, $dir ) ) {
			return $name;
		}

		$part     = $path . '.part';
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 15,
				'stream'              => true,
				'filename'            => $part,
				'limit_response_size' => static::MAX_FILE_SIZE,
				// the same user agent as the stylesheet request: WordPress's default one holds the site URL
				'user-agent'          => $this->user_agent,
			)
		);

		if ( is_wp_error( $response ) || (int) wp_remote_retrieve_response_code( $response ) !== 200 ) {
			$this->deleteFile( $part, $dir );

			return new \WP_Error( 'download_failed' );
		}

		if ( ! $this->isValidFontFile( $part, $dir ) ) {
			$this->deleteFile( $part, $dir );

			return new \WP_Error( 'invalid_file' );
		}

		// An invalid file with the same name ( e.g. an error page cached by an older loader ) is replaced.
		$this->deleteFile( $path, $dir );

		// The checked file is copied into place ( copy() overwrites on every platform ), then removed.
		$copied = copy( $part, $path );
		$this->deleteFile( $part, $dir );

		if ( ! $copied || ! $this->isValidFontFile( $path, $dir ) ) {
			$this->deleteFile( $path, $dir );

			return new \WP_Error( 'not_writable' );
		}

		return $name;
	}

	/**
	 * The file exists, is not empty, is a WOFF2 / WOFF file and sits directly in $dir.
	 */
	public function isValidFontFile( $path, $dir ) {
		if ( ! is_file( $path ) ) {
			return false;
		}

		$real_path = realpath( $path );
		$real_dir  = realpath( $dir );
		if ( ! $real_path || ! $real_dir || dirname( $real_path ) !== $real_dir ) {
			return false;
		}

		$size = filesize( $real_path );
		if ( ! $size || $size > static::MAX_FILE_SIZE ) {
			return false;
		}

		//phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- 4 bytes of a local file.
		$signature = file_get_contents( $real_path, false, null, 0, 4 );

		return $signature === 'wOF2' || $signature === 'wOFF';
	}

	private function deleteFile( $path, $dir ) {
		$real_dir = realpath( $dir );
		if ( is_file( $path ) && $real_dir && dirname( realpath( $path ) ) === $real_dir ) {
			wp_delete_file( $path );
		}
	}

	/**
	 * After the switch to the copied files, cached pages still link to Google ( earlier versions ) or to the loader:
	 * purge them, for the page cache plugins that are active.
	 */
	public function purgePageCaches() {
		$purges = array();
		if ( function_exists( 'rocket_clean_domain' ) ) {
			$purges[] = 'rocket_clean_domain';
		}
		if ( function_exists( 'w3tc_flush_all' ) ) {
			$purges[] = 'w3tc_flush_all';
		}
		if ( has_action( 'litespeed_purge_all' ) ) {
			$purges[] = function () {
				//phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own purge hook.
				do_action( 'litespeed_purge_all' );
			};
		}
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			$purges[] = 'wp_cache_clear_cache';
		}
		if ( class_exists( 'autoptimizeCache' ) && method_exists( 'autoptimizeCache', 'clearall' ) ) {
			$purges[] = array( 'autoptimizeCache', 'clearall' );
		}
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			$purges[] = 'sg_cachepress_purge_cache';
		}

		// An error inside one cache plugin must not stop the other purges or the rest of the font sync.
		foreach ( $purges as $purge ) {
			try {
				call_user_func( $purge );
			} catch ( \Throwable $e ) {
				continue;
			}
		}
	}

	/* ------------------------------------------------------------------ admin */

	public function adminNotice() {
		if ( ! current_user_can( 'edit_theme_options' ) ) {
			return;
		}

		$state = $this->getState();
		if ( ! $state || $state['dismissed'] ) {
			return;
		}
		if ( $state['status'] !== 'failed' && empty( $state['failed_keys'] ) ) {
			return;
		}
		if ( $this->loadsFromGoogle() ) {
			return;
		}

		switch ( $state['error'] ) {
			case 'not_writable':
				$reason = __( 'the uploads folder is not writable', 'colibri-page-builder' );
				break;
			case 'invalid_file':
				$reason = __( 'the downloaded files were not valid font files', 'colibri-page-builder' );
				break;
			default:
				$reason = __( 'the font files could not be downloaded from Google Fonts', 'colibri-page-builder' );
		}

		$retry_url   = wp_nonce_url( admin_url( 'admin-post.php?action=' . static::ADMIN_ACTION . '&do=retry' ), static::ADMIN_ACTION );
		$dismiss_url = wp_nonce_url( admin_url( 'admin-post.php?action=' . static::ADMIN_ACTION . '&do=dismiss' ), static::ADMIN_ACTION );
		?>
		<div class="notice notice-warning">
			<p>
				<?php
				printf(
					/* translators: %s: the reason, e.g. "the uploads folder is not writable" */
					esc_html__( 'Colibri Page Builder could not copy the Google Fonts used by your site to your server (%s). Until the copy succeeds, the pages that use these fonts show the fallback fonts of your design; nothing is loaded from Google.', 'colibri-page-builder' ),
					esc_html( $reason )
				);
				?>
			</p>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( $retry_url ); ?>"><?php esc_html_e( 'Try again', 'colibri-page-builder' ); ?></a>
				<a class="button" href="<?php echo esc_url( $dismiss_url ); ?>"><?php esc_html_e( 'Dismiss', 'colibri-page-builder' ); ?></a>
			</p>
		</div>
		<?php
	}

	public function handleAdminAction() {
		if ( ! current_user_can( 'edit_theme_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'colibri-page-builder' ), 403 );
		}
		check_admin_referer( static::ADMIN_ACTION );

		$do    = isset( $_GET['do'] ) ? sanitize_key( wp_unslash( $_GET['do'] ) ) : '';
		$state = $this->getState();

		if ( $state ) {
			if ( $do === 'retry' ) {
				if ( $state['status'] === 'failed' ) {
					$state['status'] = 'pending';
				}
				$state['wanted']      = $this->mergeKeys( $state['wanted'], $state['failed_keys'] );
				$state['failed_keys'] = array();
				$state['attempts']    = 0;
				$state['error']       = '';
				$state['dismissed']   = false;
				$this->saveState( $state );
				$this->clearSchedule();
				$this->scheduleSync( 0 );
			} elseif ( $do === 'dismiss' ) {
				$state['dismissed'] = true;
				$this->saveState( $state );
			}
		}

		$referer = wp_get_referer();
		wp_safe_redirect( $referer ? $referer : admin_url() );
		exit;
	}
}
