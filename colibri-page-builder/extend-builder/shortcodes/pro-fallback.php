<?php
/**
 * Compatibility display for content saved with the PRO gallery, video, newsletter and breadcrumb elements.
 *
 * The photo gallery, video player, newsletter and breadcrumb elements belong to Colibri PRO; this plugin does not
 * include their code. A site running this plugin can still have content saved with them (a PRO demo
 * imported before 1.0.410, a switch from PRO to this plugin, copied content); without a handler,
 * WordPress prints such a shortcode as plain text on the page.
 *
 * This file only gives that content a plain display built from WordPress core functions:
 * - [colibri_gallery]      -> the WordPress gallery ( gallery_shortcode() ) with the same images;
 * - [colibri_video_player] -> the WordPress video player ( wp_video_shortcode() ) for a video file,
 *                             the WordPress embed ( [embed], cached oEmbed ) for a YouTube / Vimeo address;
 * - [colibri_newsletter]   -> nothing ( the form needs Colibri PRO );
 * - [colibri_breadcrumb_element] -> nothing ( the breadcrumb needs Colibri PRO ).
 * None of the PRO element options ( masonry, overlay, lightbox, per-device columns, player options ) and
 * none of their scripts or styles are reproduced here.
 *
 * A tag is registered only when nothing else registered it: Colibri PRO adds its own shortcodes when its
 * files load ( before `init` ), so with Colibri PRO active this file does nothing.
 */

namespace ExtendBuilder;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'init', '\ExtendBuilder\colibri_compat_register_pro_content_fallbacks', PHP_INT_MAX );

/**
 * Registers the compatibility display of each PRO element shortcode that nothing else registered.
 */
function colibri_compat_register_pro_content_fallbacks() {
	$fallbacks = array(
		'colibri_gallery'      => '\ExtendBuilder\colibri_compat_gallery_fallback',
		'colibri_video_player' => '\ExtendBuilder\colibri_compat_video_fallback',
		'colibri_newsletter'   => '\ExtendBuilder\colibri_compat_newsletter_fallback',
		// wp.org closure notice 2026-12-08, #1 Guideline 5; fallback for saved content.
		'colibri_breadcrumb_element' => '\ExtendBuilder\colibri_compat_breadcrumb_fallback',
	);

	foreach ( $fallbacks as $tag => $callback ) {
		if ( ! shortcode_exists( $tag ) ) {
			add_shortcode( $tag, $callback );
		}
	}
}

/**
 * [colibri_gallery] compatibility display: the WordPress gallery with the saved images.
 *
 * Only the image ids, the desktop column count ( 1-9, the range of the WordPress gallery ) and whether the
 * images open ( link to the image file when the element used a lightbox, no link otherwise ) are kept.
 *
 * @param array|string $atts Shortcode attributes.
 *
 * @return string
 */
function colibri_compat_gallery_fallback( $atts ) {
	$atts = is_array( $atts ) ? $atts : array();

	$ids = array();
	if ( isset( $atts['ids'] ) && is_string( $atts['ids'] ) ) {
		foreach ( explode( ',', $atts['ids'] ) as $id ) {
			$id = trim( $id );
			if ( preg_match( '/^[0-9]+$/', $id ) && absint( $id ) > 0 ) {
				$ids[] = absint( $id );
			}
		}
	}
	$ids = array_values( array_unique( $ids ) );
	if ( empty( $ids ) ) {
		return '';
	}

	$columns = 4;
	if ( isset( $atts['columns-desktop'] ) ) {
		$columns = absint( $atts['columns-desktop'] );
	} elseif ( isset( $atts['columns'] ) ) {
		$columns = absint( $atts['columns'] );
	}
	if ( $columns < 1 ) {
		$columns = 4;
	}
	$columns = min( 9, $columns );

	$opens_images = ! isset( $atts['lb'] ) || '1' === (string) $atts['lb'];

	return gallery_shortcode(
		array(
			'ids'     => implode( ',', $ids ),
			'columns' => $columns,
			'size'    => 'medium_large',
			'link'    => $opens_images ? 'file' : 'none',
		)
	);
}

/**
 * [colibri_video_player] compatibility display: the WordPress video player for a video file, the WordPress
 * embed for a YouTube / Vimeo address ( the hosts the element accepted ), nothing for anything else.
 *
 * @param array|string $atts Shortcode attributes.
 *
 * @return string
 */
function colibri_compat_video_fallback( $atts ) {
	$atts = is_array( $atts ) ? $atts : array();
	if ( ! isset( $atts['url'] ) || ! is_string( $atts['url'] ) ) {
		return '';
	}

	// The editor saves the address HTML-encoded ( "&amp;" between query arguments ).
	$url = str_replace( array( '&amp;', '&#038;' ), '&', trim( $atts['url'] ) );
	$url = esc_url_raw( $url, array( 'http', 'https' ) );
	if ( '' === $url ) {
		return '';
	}

	$path      = (string) wp_parse_url( $url, PHP_URL_PATH );
	$extension = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
	if ( '' !== $extension && in_array( $extension, wp_get_video_extensions(), true ) ) {
		$video = array( 'src' => $url );
		$flags = isset( $atts['attributes'] ) && is_string( $atts['attributes'] ) ? preg_split( '/\s+/', trim( $atts['attributes'] ) ) : array();
		foreach ( array( 'loop', 'autoplay', 'muted' ) as $flag ) {
			if ( in_array( $flag, $flags, true ) ) {
				$video[ $flag ] = '1';
			}
		}

		return wp_video_shortcode( $video );
	}

	$embed_url = colibri_compat_video_embed_url( $url );
	if ( '' === $embed_url ) {
		return '';
	}

	global $wp_embed;
	if ( ! ( $wp_embed instanceof \WP_Embed ) ) {
		return '';
	}

	return (string) $wp_embed->shortcode( array(), $embed_url );
}

/**
 * The address WordPress embeds for a YouTube / Vimeo video address saved by the element ( the element saves
 * player addresses such as youtube.com/embed/<id> and player.vimeo.com/video/<id>, which the WordPress
 * oEmbed providers do not match ). Empty for any other address.
 *
 * @param string $url Video address.
 *
 * @return string
 */
function colibri_compat_video_embed_url( $url ) {
	$parts = wp_parse_url( $url );
	if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
		return '';
	}

	$host  = strtolower( $parts['host'] );
	$path  = isset( $parts['path'] ) ? $parts['path'] : '';
	$query = array();
	if ( isset( $parts['query'] ) ) {
		parse_str( $parts['query'], $query );
	}

	$youtube_hosts = array( 'youtube.com', 'www.youtube.com', 'youtube-nocookie.com', 'www.youtube-nocookie.com' );
	$vimeo_hosts   = array( 'vimeo.com', 'www.vimeo.com', 'player.vimeo.com' );
	$youtube_id    = '/^[A-Za-z0-9_-]{11}$/';

	$id = '';
	if ( in_array( $host, $youtube_hosts, true ) ) {
		if ( preg_match( '#^/embed/([^/]+)/?$#', $path, $matches ) ) {
			$id = $matches[1];
		} elseif ( '/watch' === $path && isset( $query['v'] ) && is_string( $query['v'] ) ) {
			$id = $query['v'];
		}
	} elseif ( 'youtu.be' === $host && preg_match( '#^/([^/]+)/?$#', $path, $matches ) ) {
		$id = $matches[1];
	} elseif ( in_array( $host, $vimeo_hosts, true ) ) {
		if ( preg_match( '#^/(?:video/)?([0-9]+)/?$#', $path, $matches ) ) {
			return 'https://vimeo.com/' . $matches[1];
		}
		return '';
	}

	if ( '' !== $id && preg_match( $youtube_id, $id ) ) {
		return 'https://www.youtube.com/watch?v=' . $id;
	}

	return '';
}

/**
 * [colibri_newsletter] compatibility display: nothing ( the newsletter form needs Colibri PRO ).
 *
 * @return string
 */
function colibri_compat_newsletter_fallback() {
	return '';
}

/**
 * [colibri_breadcrumb_element] compatibility display: nothing ( the breadcrumb needs Colibri PRO ).
 *
 * wp.org closure notice 2026-12-08, #1 Guideline 5; fallback for saved content.
 *
 * @return string
 */
function colibri_compat_breadcrumb_fallback() {
	return '';
}
