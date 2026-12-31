<?php
namespace ExtendBuilder;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'after_setup_theme', function () {

	$colors_list = get_current_theme_data('colors', array());
	$colors      = array();

	foreach ( (array) $colors_list as $index => $item ) {
		// Core prints the palette as CSS: one valid color each, as at save time ( data-sanitize.php ).
		if ( ! is_string( $item ) || ! colibri_css_color_is_valid( $item ) ) {
			continue;
		}
		$colors[] = array(
            //phpcs:ignore 	WordPress.WP.I18n.MissingTranslatorsComment
			'name'  => sprintf( __( 'Color %d', 'colibri-page-builder' ), $index + 1 ),
			'slug'  => 'colibri-color-' . ( $index + 1 ),
			'color' => $item
		);
	}

	add_theme_support(
		'editor-color-palette',
		$colors
	);

}, 40 );

add_action( 'enqueue_block_editor_assets', function(){

	// The theme CSS through the same allowlist filter as on the front end ( css-filter.php ).
	$css = colibri_css_filter_cached( get_current_theme_data( 'css', '' ) );

	// move css from body to editor
	$css = str_replace('body ','.editor-block-list__layout ',$css);

	// Printed inside a <style> element: any "<" ( none is left by the filter ) as the CSS escape \3C.
	wp_add_inline_style( 'wp-block-library', str_replace( '<', '\\3C ', $css ) );
});
