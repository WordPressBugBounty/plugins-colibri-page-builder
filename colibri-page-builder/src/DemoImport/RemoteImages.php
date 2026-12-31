<?php

namespace ColibriWP\PageBuilder\DemoImport;

/**
 * Images that a demo site references on ColibriWP's hosts (the demo's own site on colibriwp-work.colibriwp.com,
 * content.colibriwp.com, static.colibriwp.com): found in the imported data, copied into the Media
 * Library and replaced with their local address, so that the visitors of the imported site do not load them
 * from those hosts.
 *
 * Only https URLs of the hosts below, with an image file name, are copied; the download is checked (real
 * image type, size, time). The data is walked, not edited as text: serialized values are unserialized and
 * JSON is decoded, the URLs are replaced in the strings and the value is encoded again, and only when it
 * changed. An image that cannot be copied keeps its original URL.
 */
class RemoteImages {

	/** Hosts whose images are copied (exact host names). */
	const HOSTS = array(
		'content.colibriwp.com',
		'colibriwp-work.colibriwp.com',
		'static.colibriwp.com',
	);

	/** Image types that are kept (detected from the file content, not from the URL). */
	const MIME_TYPES = array(
		'image/jpeg' => 'jpg',
		'image/png'  => 'png',
		'image/gif'  => 'gif',
		'image/webp' => 'webp',
		'image/avif' => 'avif',
	);

	/** Largest image that is copied, in bytes. */
	const MAX_SIZE = 10485760;

	/** Timeout of one download, in seconds. */
	const TIMEOUT = 15;

	/** Attachment meta with the address an image was copied from (the same image is not copied twice). */
	const SOURCE_META = '_colibri_page_builder_demo_image_source';

	/**
	 * An image URL: http(s), the slashes may be JSON-escaped (\/), it ends before a quote, a space, a bracket,
	 * a backslash that does not escape a slash, or an HTML-encoded quote.
	 */
	const URL_PATTERN = '~https?:(?:\\\\?/){2}[A-Za-z0-9.-]+(?::\d+)?(?:\\\\/|(?!&quot;|&#0*39;|&#x0*27;|&apos;)[^\s"\'<>()\\\\])*~';

	/**
	 * @return string[] the hosts whose images are copied.
	 */
	public static function hosts() {
		$hosts = apply_filters( 'colibri_page_builder/demo_import/remote_image_hosts', self::HOSTS );

		return array_values( array_filter( array_map( 'strtolower', (array) $hosts ), 'is_string' ) );
	}

	/**
	 * Whether a URL is an image this import copies: https, one of the hosts, no user / password or other
	 * port, a path that ends with an image file name.
	 *
	 * @param string $url canonical URL (no JSON or HTML escaping).
	 *
	 * @return bool
	 */
	public static function isAllowedUrl( $url ) {
		if ( ! is_string( $url ) || $url === '' || strlen( $url ) > 2048 || preg_match( '/[\s\x00-\x1f\x7f"\'<>\\\\]/', $url ) ) {
			return false;
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) || strtolower( $parts['scheme'] ) !== 'https' ) {
			return false;
		}

		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || ( isset( $parts['port'] ) && intval( $parts['port'] ) !== 443 ) ) {
			return false;
		}

		if ( ! self::isAllowedHost( $parts['host'] ) ) {
			return false;
		}

		return self::fileName( $url ) !== '';
	}

	/**
	 * @param string $host
	 *
	 * @return bool
	 */
	public static function isAllowedHost( $host ) {
		return in_array( strtolower( (string) $host ), self::hosts(), true );
	}

	/**
	 * Image file name of a URL ( the path may be URL-encoded: images%2Fteam%2F0-1.jpg ).
	 *
	 * @param string $url
	 *
	 * @return string the file name, or '' when the URL does not name an image file.
	 */
	public static function fileName( $url ) {
		$path = wp_parse_url( $url, PHP_URL_PATH );
		if ( ! is_string( $path ) || $path === '' ) {
			return '';
		}

		$name = basename( str_replace( '\\', '/', rawurldecode( $path ) ) );
		if ( ! preg_match( '/^[^\/]+\.(jpe?g|png|gif|webp|avif)$/i', $name ) ) {
			return '';
		}

		return $name;
	}

	/**
	 * The URL as it is requested and kept in the map: JSON slashes and HTML-encoded ampersands decoded.
	 *
	 * @param string $raw URL as found in the data.
	 *
	 * @return string
	 */
	public static function canonical( $raw ) {
		$url = str_replace( '\\/', '/', $raw );

		return str_replace( array( '&amp;', '&#038;', '&#38;' ), '&', $url );
	}

	/**
	 * The copyable image URLs found in a value (strings, arrays, serialized values, JSON).
	 *
	 * @param mixed $value
	 *
	 * @return string[] canonical URLs, each once.
	 */
	public static function findUrls( $value ) {
		$found = array();
		self::walk( $value, function ( $text ) use ( &$found ) {
			foreach ( RemoteImages::urlsInText( $text ) as $url ) {
				$found[ $url ] = true;
			}

			return $text;
		} );

		return array_keys( $found );
	}

	/**
	 * Copyable image URLs of one plain string.
	 *
	 * @param string $text
	 *
	 * @return string[] canonical URLs.
	 */
	public static function urlsInText( $text ) {
		$urls = array();
		if ( ! self::mentionsHost( $text ) || ! preg_match_all( self::URL_PATTERN, $text, $matches ) ) {
			return $urls;
		}

		foreach ( $matches[0] as $raw ) {
			$url = self::canonical( $raw );
			if ( self::isAllowedUrl( $url ) ) {
				$urls[] = $url;
			}
		}

		return $urls;
	}

	/**
	 * Replaces the URLs of the map in a value. Strings are only rewritten when one of the hosts is in them;
	 * serialized and JSON values are decoded, changed and encoded again only when something was replaced.
	 *
	 * @param mixed $value
	 * @param array $map canonical URL => local URL (a URL without a local address is not in the map).
	 *
	 * @return mixed
	 */
	public static function replace( $value, $map ) {
		if ( empty( $map ) ) {
			return $value;
		}

		return self::walk( $value, function ( $text ) use ( $map ) {
			return RemoteImages::replaceInText( $text, $map );
		} );
	}

	/**
	 * Replaces the URLs of the map in one plain string, keeping the escaping of each occurrence
	 * ( \/ in JSON text, &amp; in HTML ).
	 *
	 * @param string $text
	 * @param array  $map
	 *
	 * @return string
	 */
	public static function replaceInText( $text, $map ) {
		if ( ! self::mentionsHost( $text ) ) {
			return $text;
		}

		$replaced = preg_replace_callback( self::URL_PATTERN, function ( $match ) use ( $map ) {
			$raw = $match[0];
			$url = RemoteImages::canonical( $raw );
			if ( ! isset( $map[ $url ] ) || ! is_string( $map[ $url ] ) || $map[ $url ] === '' || ! RemoteImages::isAllowedUrl( $url ) ) {
				return $raw;
			}

			$local = $map[ $url ];
			if ( strpos( $raw, '&amp;' ) !== false ) {
				$local = str_replace( '&', '&amp;', $local );
			}
			if ( strpos( $raw, '\\/' ) !== false ) {
				$local = str_replace( '/', '\\/', $local );
			}

			return $local;
		}, $text );

		return is_string( $replaced ) ? $replaced : $text;
	}

	/**
	 * Whether a string names one of the hosts (a quick test before any decoding).
	 *
	 * @param string $text
	 *
	 * @return bool
	 */
	public static function mentionsHost( $text ) {
		if ( ! is_string( $text ) || $text === '' ) {
			return false;
		}

		foreach ( self::hosts() as $host ) {
			if ( stripos( $text, $host ) !== false ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Calls $callback on every plain string of a value and returns the value with the strings it returned.
	 * Arrays (and the objects of decoded JSON) are walked; a serialized string is unserialized (no objects
	 * allowed) and serialized again, a JSON object / array string is decoded and encoded again; both only
	 * when something changed, so the other values stay byte for byte the same.
	 *
	 * @param mixed    $value
	 * @param callable $callback function ( string $text ): string
	 *
	 * @return mixed
	 */
	public static function walk( $value, $callback ) {
		$changed = false;

		return self::walkValue( $value, $callback, $changed );
	}

	/**
	 * @param mixed    $value
	 * @param callable $callback
	 * @param bool     $changed set to true when a string of the value was changed.
	 *
	 * @return mixed the value; the same value when nothing changed.
	 */
	private static function walkValue( $value, $callback, &$changed ) {
		if ( is_array( $value ) || $value instanceof \stdClass ) {
			$inner = false;
			$copy  = is_array( $value ) ? $value : clone $value;
			foreach ( $value as $key => $item ) {
				$new = self::walkValue( $item, $callback, $inner );
				if ( is_array( $copy ) ) {
					$copy[ $key ] = $new;
				} else {
					$copy->$key = $new;
				}
			}
			if ( ! $inner ) {
				return $value;
			}
			$changed = true;

			return $copy;
		}

		if ( ! is_string( $value ) || ! self::mentionsHost( $value ) ) {
			return $value;
		}

		$inner = false;

		if ( is_serialized( $value ) ) {
			// No objects: an object would come back as __PHP_Incomplete_Class.
			$data = unserialize( trim( $value ), array( 'allowed_classes' => false ) ); //phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
			if ( ( $data === false && trim( $value ) !== 'b:0;' ) || self::holdsObject( $data ) ) {
				return $value;
			}

			$new = self::walkValue( $data, $callback, $inner );
			if ( ! $inner ) {
				return $value;
			}
			$changed = true;

			return serialize( $new ); //phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		}

		$trimmed = ltrim( $value );
		if ( $trimmed !== '' && ( $trimmed[0] === '{' || $trimmed[0] === '[' ) ) {
			$data = json_decode( $value );
			if ( json_last_error() === JSON_ERROR_NONE && ( is_array( $data ) || is_object( $data ) ) ) {
				$new = self::walkValue( $data, $callback, $inner );
				if ( ! $inner ) {
					return $value;
				}

				$encoded = wp_json_encode( $new, self::jsonFlags( $value ) );
				if ( ! is_string( $encoded ) ) {
					return $value;
				}
				$changed = true;

				return $encoded;
			}
		}

		$new = call_user_func( $callback, $value );
		if ( ! is_string( $new ) || $new === $value ) {
			return $value;
		}
		$changed = true;

		return $new;
	}

	/**
	 * json_encode() flags that write the JSON as the original was written (escaped slashes / unicode or not).
	 *
	 * @param string $json
	 *
	 * @return int
	 */
	private static function jsonFlags( $json ) {
		$flags = 0;
		if ( strpos( $json, '\\/' ) === false && strpos( $json, '/' ) !== false ) {
			$flags |= JSON_UNESCAPED_SLASHES;
		}
		if ( strpos( $json, '\\u' ) === false && preg_match( '/[\x80-\xff]/', $json ) ) {
			$flags |= JSON_UNESCAPED_UNICODE;
		}

		return $flags;
	}

	/**
	 * @param mixed $data
	 *
	 * @return bool
	 */
	private static function holdsObject( $data ) {
		if ( is_object( $data ) ) {
			return true;
		}
		if ( is_array( $data ) ) {
			foreach ( $data as $item ) {
				if ( self::holdsObject( $item ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Copies one image into the Media Library.
	 *
	 * @param string $url canonical URL (see isAllowedUrl()).
	 *
	 * @return array|\WP_Error array( 'id' => attachment id, 'url' => local URL ).
	 */
	public static function sideload( $url ) {
		if ( ! self::isAllowedUrl( $url ) ) {
			return new \WP_Error( 'colibri_remote_image_url', 'not an allowed image URL' );
		}

		$existing = self::existingCopy( $url );
		if ( $existing ) {
			return $existing;
		}

		$max_size = (int) apply_filters( 'colibri_page_builder/demo_import/remote_image_max_size', self::MAX_SIZE );
		$response = wp_safe_remote_get( $url, array(
			'timeout'             => (int) apply_filters( 'colibri_page_builder/demo_import/remote_image_timeout', self::TIMEOUT ),
			// The hosts above serve the file directly: a redirect would lead to a host that is not checked.
			'redirection'         => 0,
			'limit_response_size' => $max_size + 1,
		) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code !== 200 ) {
			return new \WP_Error( 'colibri_remote_image_http', 'HTTP ' . $code );
		}

		$body = wp_remote_retrieve_body( $response );
		if ( ! is_string( $body ) || $body === '' ) {
			return new \WP_Error( 'colibri_remote_image_empty', 'empty response' );
		}
		if ( strlen( $body ) > $max_size ) {
			return new \WP_Error( 'colibri_remote_image_size', 'larger than ' . $max_size . ' bytes' );
		}

		if ( ! function_exists( 'media_handle_sideload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}

		$tmp = wp_tempnam( self::fileName( $url ) );
		if ( ! $tmp || file_put_contents( $tmp, $body ) === false ) { //phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			return new \WP_Error( 'colibri_remote_image_tmp', 'could not write the temporary file' );
		}
		unset( $body );

		// The type comes from the file content; the URL's extension is not trusted (a .jpg may be a PNG).
		$mime  = wp_get_image_mime( $tmp );
		$types = self::MIME_TYPES;
		if ( ! $mime || ! isset( $types[ $mime ] ) ) {
			wp_delete_file( $tmp );

			return new \WP_Error( 'colibri_remote_image_type', 'not an image (' . ( $mime ? $mime : 'unknown type' ) . ')' );
		}

		$name = pathinfo( self::fileName( $url ), PATHINFO_FILENAME );
		$name = sanitize_file_name( ( $name !== '' ? $name : 'demo-image' ) . '.' . $types[ $mime ] );

		$id = media_handle_sideload( array(
			'name'     => $name,
			'tmp_name' => $tmp,
		), 0 );

		if ( is_wp_error( $id ) ) {
			wp_delete_file( $tmp );

			return $id;
		}

		add_post_meta( $id, self::SOURCE_META, $url, true );

		return array(
			'id'  => (int) $id,
			'url' => wp_get_attachment_url( $id ),
		);
	}

	/**
	 * The attachment copied from this URL by an earlier import, if it is still there.
	 *
	 * @param string $url
	 *
	 * @return array|false
	 */
	private static function existingCopy( $url ) {
		$ids = get_posts( array(
			'post_type'        => 'attachment',
			'post_status'      => 'inherit',
			'fields'           => 'ids',
			'posts_per_page'   => 1,
			'no_found_rows'    => true,
			'suppress_filters' => true,
			'meta_key'         => self::SOURCE_META, //phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value'       => $url, //phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		) );

		if ( empty( $ids ) ) {
			return false;
		}

		$local = wp_get_attachment_url( $ids[0] );

		return $local ? array( 'id' => (int) $ids[0], 'url' => $local ) : false;
	}
}
