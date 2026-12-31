<?php


namespace ColibriWP\PageBuilder\DemoImport;

class DataApi {

	private $api_endpoint = "https://app.colibriwp.com/api/project/demo-sites";

	public function __construct() {

		$this->api_endpoint = apply_filters( 'colibri_page_builder/demo_api_endpoint', $this->api_endpoint );

		add_filter( 'extendthemes-ocdi/import_files', array( $this, 'registerImportFiles' ) );
	}

	/**
	 * The demo list is requested from the service only when the user works with demo sites: the Demo Sites tab,
	 * the importer page or the import requests. Any other request uses the stored list, without contacting the service.
	 *
	 * @return bool
	 */
	private function isDemoSitesRequest() {
		if ( ! is_admin() ) {
			return false;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only routing, nothing is changed here.
		$tab    = isset( $_GET['current_tab'] ) ? sanitize_key( wp_unslash( $_GET['current_tab'] ) ) : '';
		$page   = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$import = isset( $_GET['import'] ) ? sanitize_key( wp_unslash( $_GET['import'] ) ) : '';
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( 'demo-import' === $tab || 'pt-one-click-demo-import' === $page || 'pt-one-click-demo-import' === $import ) {
			return true;
		}

		return wp_doing_ajax() && 0 === strpos( $action, 'extendthemes_ocdi_' );
	}

	/**
	 * The demo list asked from the service: the plugin's own ( "free" ). Colibri Page Builder PRO asks for its list
	 * through the filter ( pro/filters.php, not part of this plugin ).
	 *
	 * @return string
	 */
	private function getEdition() {
		return 'pro' === apply_filters( 'colibri_page_builder/demo_edition', 'free' ) ? 'pro' : 'free';
	}

	/**
	 * The list, once read in a request (the filter runs several times per request).
	 *
	 * @var array|null
	 */
	private $demo_sites = null;

	public function registerImportFiles() {
		if ( null !== $this->demo_sites ) {
			return $this->demo_sites;
		}

		$remote_files = get_option( 'colibri_page_builder_demo_sites', array(
			'timestamp' => time() - 2 * DAY_IN_SECONDS,
			'data'      => array()
		) );

		$is_debug = defined( 'COLIBRI_DEBUG' ) && COLIBRI_DEBUG;
		// The option is shared by the free and the PRO plugin: a list stored for the other edition, or by a version
		// that did not record the edition, is not shown and is asked for again.
		$other_edition = ! isset( $remote_files['edition'] ) || $remote_files['edition'] !== $this->getEdition();
		if ( $other_edition ) {
			$remote_files['data'] = array();
		}
		$is_stale = ( $remote_files['timestamp'] + DAY_IN_SECONDS <= time() ) || $is_debug || $other_edition;
		if ( $is_stale && $this->isDemoSitesRequest() ) {
			$fetched = $this->fetchRemoteData();
			// When the service does not answer, keep showing the stored list.
			if ( ! empty( $fetched ) ) {
				$remote_files = $fetched;
			}
		}

		$this->demo_sites = array();
		if ( isset( $remote_files['data'] ) && is_array( $remote_files['data'] ) ) {
			$this->demo_sites = $remote_files['data'];
		}

		return $this->demo_sites;
	}

	public function fetchRemoteData() {
		$edition = $this->getEdition();
		$data    = wp_safe_remote_get( add_query_arg( 'edition', $edition, $this->api_endpoint ), array(
			'body'      => array(),
		) );

		$remote_files = [];

		if ( $data instanceof \WP_Error || 200 !== (int) wp_remote_retrieve_response_code( $data ) ) {
			return $remote_files;
		}

		$body = wp_remote_retrieve_body( $data );
		$body = json_decode( $body, true );

		// Keep the stored list when the service answers with something else than the expected list.
		if ( ! is_array( $body ) || ! isset( $body['body'] ) || ! is_array( $body['body'] ) ) {
			return $remote_files;
		}

		// The service answers with the list of this edition ( the edition parameter ). Each kept field is sanitized.
		$remote_files = array(
			'timestamp' => time(),
			'edition'   => $edition,
			'data'      => static::sanitizeDemoSites( $body['body'] ),
		);

		update_option( 'colibri_page_builder_demo_sites', $remote_files );

		return $remote_files;
	}

	/**
	 * The demo list from the service, sanitized field by field before it is stored: only the fields the demo list
	 * and the importer read are kept ( names and categories as text, the slug as a key, the preview / screenshot /
	 * import file addresses as http(s) URLs, the plugins as "folder/file.php" => name, is_pro as 0 / 1 ). Any other
	 * field ( a local file path, a notice ) is dropped, and so is an entry that is not a demo with a name.
	 *
	 * @param array $demos
	 *
	 * @return array
	 */
	public static function sanitizeDemoSites( $demos ) {
		$text_fields = array( 'import_file_name' );
		$url_fields  = array(
			'import_file_url',
			'import_widget_file_url',
			'import_customizer_file_url',
			'import_preview_image_url',
			'preview_url',
		);

		$sanitized = array();
		foreach ( (array) $demos as $index => $demo ) {
			if ( ! is_int( $index ) || ! is_array( $demo ) || empty( $demo['import_file_name'] ) || ! is_string( $demo['import_file_name'] ) ) {
				continue;
			}

			$clean = array();
			foreach ( $text_fields as $field ) {
				$clean[ $field ] = sanitize_text_field( $demo[ $field ] );
			}
			if ( isset( $demo['slug'] ) && is_string( $demo['slug'] ) ) {
				$clean['slug'] = sanitize_key( $demo['slug'] );
			}
			if ( isset( $demo['categories'] ) && is_array( $demo['categories'] ) ) {
				$clean['categories'] = array_values( array_map( 'sanitize_text_field', array_filter( $demo['categories'], 'is_string' ) ) );
			}
			foreach ( $url_fields as $field ) {
				if ( isset( $demo[ $field ] ) && is_string( $demo[ $field ] ) ) {
					$clean[ $field ] = esc_url_raw( $demo[ $field ], array( 'http', 'https' ) );
				}
			}
			if ( isset( $demo['plugins'] ) && is_array( $demo['plugins'] ) ) {
				$clean['plugins'] = array();
				foreach ( $demo['plugins'] as $path => $name ) {
					// The same form as the plugins the import popup sends ( OneClickDemoImport::selected_plugins_from_request() ).
					if ( is_string( $path ) && preg_match( '#^[A-Za-z0-9_-]+/[A-Za-z0-9_.-]+\.php$#D', $path ) ) {
						// A plugin without a name comes as null ( the import popup then shows its folder ).
						$clean['plugins'][ $path ] = null === $name ? null : ( is_scalar( $name ) ? sanitize_text_field( (string) $name ) : '' );
					}
				}
			}
			if ( isset( $demo['updated_at'] ) && is_array( $demo['updated_at'] ) ) {
				$clean['updated_at'] = array();
				foreach ( array( 'date', 'timezone_type', 'timezone' ) as $field ) {
					if ( ! isset( $demo['updated_at'][ $field ] ) || ! is_scalar( $demo['updated_at'][ $field ] ) ) {
						continue;
					}
					$value                         = $demo['updated_at'][ $field ];
					$clean['updated_at'][ $field ] = 'timezone_type' === $field ? absint( $value ) : sanitize_text_field( (string) $value );
				}
			}
			if ( isset( $demo['is_pro'] ) ) {
				$clean['is_pro'] = empty( $demo['is_pro'] ) ? 0 : 1;
			}

			$sanitized[ $index ] = $clean;
		}

		return $sanitized;
	}
}
