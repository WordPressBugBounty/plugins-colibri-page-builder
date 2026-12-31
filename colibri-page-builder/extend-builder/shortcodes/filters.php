<?php


namespace ExtendBuilder;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'admin_init', function () {
	require_once __DIR__ . '/wpforms-colibri-template.php';
} );

/**
 * The hooks that print the assets of the whole page. While the Customizer's shortcode refresh renders a WPForms or
 * Forminator form, only the form's own styles and scripts must be printed: the callbacks of these hooks are taken off
 * ( colibri_shortcode_preview_detach_asset_hooks() ) and put back as they were when the refresh is done
 * ( colibri_shortcode_preview_restore_asset_hooks(), last on colibri_page_builder/customizer/after_render_shortcode ).
 *
 * @param array|null|false $set The saved hooks ( hook => WP_Hook clone or null ), false to clear, null to read.
 * @return array|null The saved hooks, null when nothing is detached.
 */
function colibri_shortcode_preview_saved_asset_hooks( $set = null ) {
	static $saved = null;

	if ( false === $set ) {
		$saved = null;
	} elseif ( null !== $set ) {
		$saved = $set;
	}

	return $saved;
}

function colibri_shortcode_preview_detach_asset_hooks() {
	global $wp_filter;

	// Both form plugins' filters may run for one refresh: the callbacks saved first are the page's.
	$keep  = null === colibri_shortcode_preview_saved_asset_hooks();
	$saved = array();
	foreach ( array( 'wp_enqueue_scripts', 'wp_print_footer_scripts', 'wp_print_styles' ) as $hook ) {
		$saved[ $hook ] = isset( $wp_filter[ $hook ] ) ? clone $wp_filter[ $hook ] : null;
		remove_all_actions( $hook );
	}

	if ( $keep ) {
		colibri_shortcode_preview_saved_asset_hooks( $saved );
	}
}

function colibri_shortcode_preview_restore_asset_hooks() {
	global $wp_filter;

	$saved = colibri_shortcode_preview_saved_asset_hooks();
	if ( null === $saved ) {
		return;
	}

	// What the form added for its own preview has been printed by now: the hooks go back to what they were.
	foreach ( $saved as $hook => $callbacks ) {
		if ( null === $callbacks ) {
			unset( $wp_filter[ $hook ] );
		} else {
			$wp_filter[ $hook ] = $callbacks;
		}
	}

	colibri_shortcode_preview_saved_asset_hooks( false );
}

add_action( 'colibri_page_builder/customizer/after_render_shortcode', '\ExtendBuilder\colibri_shortcode_preview_restore_asset_hooks', PHP_INT_MAX );


require_once __DIR__ . '/wpforms-filters.php';
require_once __DIR__ . '/forminator-filters.php';
