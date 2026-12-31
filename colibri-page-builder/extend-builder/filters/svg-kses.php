<?php
namespace ExtendBuilder;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Widens the 'post' kses list with the SVG markup the builder renders through wp_kses_post().
 *
 * Besides the geometry, the SVG presentation attributes ( fill, stroke... ) and the accessibility
 * attributes ( aria-hidden, role, focusable ) of the plugin's own icons are kept: without fill="currentColor"
 * an icon is drawn black instead of in the text colour. None of them can hold script; event handlers
 * ( on* ), href / xlink:href and style stay out.
 *
 * wp_kses_allowed_html runs for every context, not only 'post': comments, user bios and explicit
 * lists pass through here too. Those must keep WordPress' own list, otherwise an anonymous
 * commenter can store these elements with arbitrary data-* attributes, which colibri.js reads.
 *
 * @param array  $allowed_html Elements, and the attributes allowed on them.
 * @param string $context      Context the sanitisation is running in.
 * @return array
 */

function colibri_get_svg_kses_allowed_elements( $allowed_html = array(), $context = '' ) {

	if ( 'post' !== $context ) {
		return $allowed_html;
	}

	$svg_elements = array(
		'svg'     =>
		array(
			'xmlns',
			'viewbox',
			'id',
			'data-name',
			'width',
			'height',
			'version',
			'xmlns:xlink',
			'x',
			'y',
			'enable-background',
			'xml:space',
			'aria-hidden',
			'aria-label',
			'role',
			'focusable',
			'fill',
			'preserveaspectratio',
		),
		'path'    =>
		array(
			'd',
			'id',
			'class',
			'data-name',
			'fill',
			'fill-rule',
			'clip-rule',
			'fill-opacity',
			'stroke',
			'stroke-width',
			'stroke-linecap',
			'stroke-linejoin',
			'opacity',
			'transform',
		),
		'g'       =>
		array(
			'id',
			'stroke',
			'stroke-width',
			'fill',
			'fill-rule',
			'transform',
		),
		'title'   =>
		array(),
		'polygon' =>
		array(
			'id',
			'points',
			'fill',
			'stroke',
			'stroke-width',
			'transform',
		),
		'rect'    =>
		array(
			'x',
			'y',
			'width',
			'height',
			'transform',
			'rx',
			'ry',
			'fill',
			'stroke',
			'stroke-width',
		),
		'circle'  =>
		array(
			'cx',
			'cy',
			'r',
			'fill',
			'stroke',
			'stroke-width',
		),
		'ellipse' =>
		array(
			'cx',
			'cy',
			'rx',
			'ry',
			'fill',
			'stroke',
			'stroke-width',
		),
	);

	$shared_attrs = array( 'data-*', 'id', 'class' );

	foreach ( $svg_elements as $element => $attrs ) {
		if ( ! isset( $allowed_html[ $element ] ) ) {
			$allowed_html[ $element ] = array();
		}

		$allowed_html[ $element ] = array_merge( $allowed_html[ $element ], array_fill_keys( array_merge( $attrs, $shared_attrs ), true ) );
	}

	return $allowed_html;

}

add_filter( 'wp_kses_allowed_html', '\ExtendBuilder\colibri_get_svg_kses_allowed_elements', 10, 2 );
