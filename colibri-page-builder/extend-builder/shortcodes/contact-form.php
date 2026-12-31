<?php

namespace ExtendBuilder;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_shortcode( 'colibri_contact_form', '\ExtendBuilder\colibri_contact_form_shortcode' );

/*
 * The contact form element saves [colibri_contact_form shortcode="<base64>"], which holds a form plugin's shortcode
 * ( [contact-form-7 id="5"], [wpforms id="3"]... ). Before the content's shortcodes run, it is replaced by that
 * shortcode ( colibri_unwrap_contact_form_shortcodes() ), so WordPress renders the form plugin's shortcode itself, as
 * it does for core's Shortcode block: the form's output is the form plugin's, it is not returned by a Colibri callback.
 * Pages: the_content, before do_shortcode() ( priority 11 ). Header / footer / sidebar partials: their output
 * ( partials/output.php ), before do_shortcode(). The [colibri_contact_form] callback stays for any other place, with
 * its result escaped.
 * wp.org review 2026-12-21, Callback calls to a function/method whose return values are output must be escaped.
 */
add_filter( 'the_content', '\ExtendBuilder\colibri_unwrap_contact_form_shortcodes', 9 );

/**
 * Replaces each [colibri_contact_form shortcode="..."] in $content by the form shortcode it holds
 * ( colibri_contact_form_inner_shortcode() ). One that does not hold a single valid shortcode is left as it is, so the
 * [colibri_contact_form] callback renders it ( escaped ) as before: an element never disappears. An escaped
 * [[colibri_contact_form ...]] is left as it is.
 *
 * @param string $content
 * @return string
 */
function colibri_unwrap_contact_form_shortcodes( $content ) {
	if ( ! is_string( $content ) || strpos( $content, '[colibri_contact_form' ) === false ) {
		return $content;
	}

	$pattern = get_shortcode_regex( array( 'colibri_contact_form' ) );

	return preg_replace_callback( "/$pattern/", function ( $m ) {
		if ( $m[1] === '[' && $m[6] === ']' ) {
			return $m[0];
		}

		$atts = shortcode_parse_atts( $m[3] );
		$atts = is_array( $atts ) ? $atts : array();

		$inner = colibri_contact_form_inner_shortcode( isset( $atts['shortcode'] ) ? $atts['shortcode'] : '' );

		return $inner !== '' ? $inner : $m[0];
	}, $content );
}

/**
 * The form shortcode an encoded [colibri_contact_form] attribute holds, rebuilt from what passes: exactly one
 * shortcode that is registered, is not [colibri_contact_form] and has no enclosed content, with attribute names of
 * letters, digits, "-" and "_" and values without double quotes, brackets, markup or backslashes ( an apostrophe, as in
 * title="Let's talk", is kept: the value is written between double quotes ). Anything else gives ''. In the
 * Customizer preview, Forminator's login and register forms give the editor's placeholder instead.
 *
 * @param string $encoded The base64 attribute value.
 * @return string
 */
function colibri_contact_form_inner_shortcode( $encoded ) {
	$shortcode = trim( colibri_shortcode_decode( $encoded ) );

	if ( $shortcode === '' || ! preg_match_all( '/' . get_shortcode_regex() . '/', $shortcode, $all, PREG_SET_ORDER ) || count( $all ) !== 1 ) {
		return '';
	}

	$m   = $all[0];
	$tag = $m[2];
	if ( $m[0] !== $shortcode || $m[1] !== '' || $m[6] !== '' || $m[5] !== '' || $tag === 'colibri_contact_form' || ! shortcode_exists( $tag ) ) {
		return '';
	}

	if ( shortcode_render_can_apply_forminator_filters( $shortcode ) && is_customize_preview() && colibri_forminator_is_auth_form( $shortcode ) ) {
		return colibri_forminator_get_auth_placeholder();
	}

	$atts  = shortcode_parse_atts( $m[3] );
	$parts = array( $tag );
	foreach ( ( is_array( $atts ) ? $atts : array() ) as $name => $value ) {
		if ( ! is_scalar( $value ) || preg_match( '/["\[\]<>\\\\]/', (string) $value ) ) {
			return '';
		}
		if ( is_int( $name ) ) {
			if ( ! preg_match( '/^[A-Za-z0-9_.-]+$/D', (string) $value ) ) {
				return '';
			}
			$parts[] = $value;
		} elseif ( preg_match( '/^[A-Za-z0-9_-]+$/D', $name ) ) {
			$parts[] = strtolower( $name ) . '="' . $value . '"';
		} else {
			return '';
		}
	}

	return '[' . implode( ' ', $parts ) . ']';
}

function colibri_shortcode_is_colibri_contact_form( $shortcode ) {
	return strpos( $shortcode, 'colibri_contact_form' ) !== false;
}

function colibri_get_colibri_contact_form_shortcode( $shortcode ) {

	$matches_found = preg_match( "/shortcode=\"(.+)\"/", $shortcode, $matches );
	if ( ! $matches_found ) {
		return null;
	}
	$inner_shortcode = $matches[1];

	return colibri_shortcode_decode( $inner_shortcode );

}
/**
 * Colibri Contact Form Shortcode Handler
 *
 * This shortcode is a safe wrapper that only processes other registered WordPress shortcodes.
 *
 * Security measures:
 * - Only processes content through WordPress's built-in shortcode system
 * - Uses colibri_parse_and_render_shortcodes() which only finds and renders registered shortcodes
 * - Any content outside of shortcodes is completely ignored and skipped
 *
 * This function acts as a container that allows other shortcodes to be nested within
 * the newsletter functionality, providing a controlled way to render only legitimate
 * WordPress shortcodes while ignoring any other content.
 *
 * @param array $atts Shortcode attributes
 * @return string Rendered shortcode content (only the content from legitimate shortcodes)
 */
function colibri_contact_form_shortcode( $atts ) {

	$atts = shortcode_atts(
		array(
			'shortcode'           => '',
			'use_shortcode_style' => '0'
		),
		$atts
	);

	$atts['shortcode'] = colibri_shortcode_decode( $atts['shortcode'] );
	$shortcode         = $atts['shortcode'];
	if ( shortcode_render_can_apply_forminator_filters( $shortcode ) ) {
		if ( is_customize_preview() && colibri_forminator_is_auth_form( $shortcode ) ) {
			return colibri_forminator_get_auth_placeholder();
		}
	}
    // SECURITY NOTE: This function only processes registered WordPress shortcodes
    // No arbitrary content outside of shortcodes is processed or executed
    $parsed_shortcodes = colibri_parse_and_render_shortcodes($shortcode);

    if (empty($parsed_shortcodes)) {
        return '';
    }

    // Only concatenate the rendered output from legitimate shortcodes
    // Any content outside shortcodes is completely ignored
    $content = '';
    foreach ($parsed_shortcodes as $s) {
        $content .=  $s['rendered'];
    }

    // The form plugin's output is escaped with the builder's list ( form fields and their attributes included, see
    // colibri_kses_builder_allowed_html() ); inline <script>, <style> and <noscript> are removed with their content.
    return colibri_kses_builder_html( $content );
}

function colibri_forminator_get_auth_placeholder() {
	return '<p class="shortcode-placeholder-preview">Forminator\'s login and register forms are not visible if you are logged in</p>';
}

function colibri_forminator_is_auth_form( $shortcode ) {
	$id_found = preg_match( '/id="(\d+)"/', $shortcode, $matches );
	if ( ! $id_found ) {
		return false;
	}
	$form_id    = $matches[1];
	$form_class = null;

	//free
	if ( class_exists( '\Forminator_Custom_Form_Model' ) ) {
		$form_class = '\Forminator_Custom_Form_Model';
	}
	//pro
	if ( class_exists( '\Forminator_Form_Model' ) ) {
		$form_class = '\Forminator_Form_Model';
	}

	if ( ! $form_class ) {
		return false;
	}
	try {
		$model = $form_class::model()->load( $form_id );
		if ( ! $model ) {
			return false;
		}

		return in_array( $model->settings['form-type'], array( 'login', 'registration' ) );
	} catch ( \Exception $e ) {
		return false;
	}
}

function colibri_forminator_form_shortcode( $shortcode ) {

	$html             = do_shortcode( $shortcode );
	return $html;

}
