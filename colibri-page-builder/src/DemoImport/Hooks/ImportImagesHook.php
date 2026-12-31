<?php


namespace ColibriWP\PageBuilder\DemoImport\Hooks;

use ColibriWP\PageBuilder\DemoImport\DemoImport;
use ColibriWP\PageBuilder\DemoImport\RemoteImages;
use ColibriWP\PageBuilder\OCDI\Helpers;
use ColibriWP\PageBuilder\OCDI\OneClickDemoImport;

/**
 * Copies the images that a demo references on remote hosts (see RemoteImages) into the Media Library while the
 * demo is imported, and writes their local address in the imported data:
 * - content step: post content and excerpt of every imported post, page and Colibri partial / JSON post,
 *   before the post is inserted;
 * - Customizer step: the builder data (extend_builder_theme: styles, generated CSS), before it is saved.
 *
 * colibriwp-work.colibriwp.com: the images that are attachments of the demo are imported by the content
 * importer and only mapped here; its other images ( resized copies, theme images ) are copied like the rest.
 *
 * The downloads follow the import's own requests: when the time of one request is used up, the import asks
 * for a new request (newAJAX / customizerAJAX) and continues; what was copied is kept in the import data
 * (one attachment per URL). An image that cannot be copied keeps its URL and is noted in the import log.
 */
class ImportImagesHook extends ImportHook {

	/** The demo's own site: its images that are attachments of the demo are imported by the content importer. */
	const DEMO_SITE_HOST = 'colibriwp-work.colibriwp.com';

	/** @var array|null attachment URLs of the demo content file ( URL => true ), read once per request. */
	private $demo_attachments = null;

	function transientKey() {
		return 'remote_images';
	}

	public function run() {
		// After OneClickDemoImport's time check (10) and the mapping of ImportContentHook (10).
		add_filter( 'wxr_importer.pre_process.post', array( $this, 'processPost' ), 20 );
		add_action( 'wxr_importer.processed.post', array( $this, 'rememberAttachment' ), 10, 2 );
		add_filter( 'extendthemes-ocdi/customizer_import_data', array( $this, 'processCustomizerData' ) );
		// A new import starts with an empty map ( the import data is emptied at the end of an import ).
		add_action( 'extendthemes-ocdi/before_content_import_execution', array( $this, 'clearMap' ), 1 );
	}

	public function clearMap() {
		$this->setMap( array() );
	}

	/**
	 * URL => local URL of the images copied in this import ('' for an image that could not be copied).
	 *
	 * @return array
	 */
	private function getMap() {
		$map = $this->getTransient( 'map', array() );

		return is_array( $map ) ? $map : array();
	}

	private function setMap( $map ) {
		$this->setTransient( 'map', $map );
	}

	/**
	 * The attachments of the demo (imported from colibriwp-work.colibriwp.com): their remote URL is mapped to
	 * the local one, so the styles that use them get the local copy without a second download.
	 *
	 * @param int   $post_id
	 * @param array $data raw post data of the import file.
	 */
	public function rememberAttachment( $post_id, $data ) {
		if ( ! is_array( $data ) || ! isset( $data['post_type'] ) || $data['post_type'] !== 'attachment' || empty( $data['attachment_url'] ) ) {
			return;
		}

		$url = RemoteImages::canonical( (string) $data['attachment_url'] );
		if ( ! RemoteImages::isAllowedUrl( $url ) ) {
			return;
		}

		$local = wp_get_attachment_url( $post_id );
		if ( $local ) {
			$map         = $this->getMap();
			$map[ $url ] = $local;
			$this->setMap( $map );
		}
	}

	/**
	 * Content step: copies the images of one post and writes their local address in its content.
	 *
	 * @param array|false $data post data of the import file.
	 *
	 * @return array|false
	 */
	public function processPost( $data ) {
		if ( ! is_array( $data ) || ! isset( $data['post_type'] ) || in_array( $data['post_type'], array( 'attachment', 'nav_menu_item' ), true ) ) {
			return $data;
		}

		$fields = array_intersect_key( $data, array( 'post_content' => true, 'post_excerpt' => true ) );
		$urls   = RemoteImages::findUrls( $fields );
		if ( empty( $urls ) ) {
			return $data;
		}

		$map = $this->getMap();
		foreach ( $urls as $url ) {
			// An image of the demo's own site that is an attachment of the demo is imported by the content importer
			// ( maybe later in the file ): it is not copied a second time; rememberAttachment() maps it.
			if ( array_key_exists( $url, $map ) || $this->isDemoAttachment( $url ) ) {
				continue;
			}

			$map[ $url ] = $this->copy( $url );
			$this->setMap( $map );

			// Asks for a new request (and stops this one) when the time of this request is used up. The post is
			// not inserted yet: the next request starts again with it and uses the images copied until now.
			$importer = OneClickDemoImport::get_instance()->importer;
			if ( $importer && method_exists( $importer, 'new_ajax_request_maybe' ) ) {
				$importer->new_ajax_request_maybe( $data );
			}
		}

		foreach ( RemoteImages::replace( $fields, $this->localUrls( $map ) ) as $key => $value ) {
			$data[ $key ] = $value;
		}

		return $data;
	}

	/**
	 * Customizer step: copies the images of the builder data (extend_builder_theme: styles, generated CSS).
	 * The image theme mods (background_image) are already copied into the Media Library by CustomizerImporter.
	 * When the time of the request is used up, the Customizer step is asked again ( customizerAJAX ): nothing
	 * is saved before all the images were tried.
	 *
	 * @param array $data the customizer import data ( template, mods, options ).
	 *
	 * @return array
	 */
	public function processCustomizerData( $data ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}

		if ( ! isset( $data['options']['extend_builder_theme'] ) ) {
			return $data;
		}

		$urls = RemoteImages::findUrls( $data['options']['extend_builder_theme'] );
		if ( empty( $urls ) ) {
			return $data;
		}

		$start  = microtime( true );
		$budget = (float) apply_filters( 'extendthemes-ocdi/time_for_one_ajax_call', 25 );
		//phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
		set_time_limit( apply_filters( 'extendthemes-ocdi/set_time_limit_for_demo_data_import', 300 ) );

		$map = $this->getMap();
		foreach ( $urls as $index => $url ) {
			if ( array_key_exists( $url, $map ) ) {
				continue;
			}

			$map[ $url ] = $this->copy( $url );
			$this->setMap( $map );

			if ( microtime( true ) - $start > $budget && $index < count( $urls ) - 1 ) {
				// Continue in a new request: the import data is kept for it, the copied images are in the map.
				$ocdi = OneClickDemoImport::get_instance();
				Helpers::set_ocdi_import_data_transient( $ocdi->get_current_importer_data() );
				DemoImport::log_info( 'Demo images: the Customizer step continues in a new request' );
				wp_send_json( array( 'status' => 'customizerAJAX' ) );
			}
		}

		$data['options']['extend_builder_theme'] = RemoteImages::replace( $data['options']['extend_builder_theme'], $this->localUrls( $map ) );

		return $data;
	}

	/**
	 * Whether a URL of the demo's own site is one of the attachments in the demo content file.
	 *
	 * @param string $url canonical URL.
	 *
	 * @return bool
	 */
	private function isDemoAttachment( $url ) {
		if ( strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) !== self::DEMO_SITE_HOST ) {
			return false;
		}

		if ( $this->demo_attachments === null ) {
			$this->demo_attachments = array();
			$importer_data          = OneClickDemoImport::get_instance()->get_current_importer_data();
			$file                   = isset( $importer_data['selected_import_files']['content'] ) ? $importer_data['selected_import_files']['content'] : '';
			$content                = $file ? Helpers::data_from_file( $file ) : '';
			if ( is_string( $content ) && preg_match_all( '~<wp:attachment_url><!\[CDATA\[(.*?)\]\]></wp:attachment_url>~', $content, $matches ) ) {
				foreach ( $matches[1] as $attachment_url ) {
					$this->demo_attachments[ RemoteImages::canonical( trim( $attachment_url ) ) ] = true;
				}
			}
		}

		return isset( $this->demo_attachments[ $url ] );
	}

	/**
	 * Copies one image; logs it when it fails.
	 *
	 * @param string $url
	 *
	 * @return string the local URL, or '' when the image keeps its remote URL.
	 */
	private function copy( $url ) {
		$result = RemoteImages::sideload( $url );
		if ( is_wp_error( $result ) ) {
			// The query is left out of the log.
			$parts = wp_parse_url( $url );
			DemoImport::log_warning( sprintf(
				'Demo image left on its remote address (%s): https://%s%s',
				$result->get_error_message(),
				isset( $parts['host'] ) ? $parts['host'] : '',
				isset( $parts['path'] ) ? $parts['path'] : ''
			) );

			return '';
		}

		return $result['url'];
	}

	/**
	 * @param array $map
	 *
	 * @return array the entries of the map that have a local URL.
	 */
	private function localUrls( $map ) {
		return array_filter( $map, function ( $local ) {
			return is_string( $local ) && $local !== '';
		} );
	}
}
