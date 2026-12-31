<?php

namespace ExtendBuilder;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Copyright elements saved by older versions keep their text only in the saved HTML of the partial
 * ( [colibri_copyright]...[/colibri_copyright] ); their node in the builder JSON has no "template" prop.
 * The editor rebuilds the HTML from the JSON, so without the prop the next save would write the element
 * without its text.
 *
 * When the data is loaded for the editor, the text found in the saved HTML is copied into the node's
 * "template" prop, so the editor shows it and saves it back unchanged. Only the data sent to the editor
 * changes; nothing is stored here.
 *
 * - A node that has a "template" prop, even an empty one, is left as it is.
 * - The node and the shortcode are matched by the node id ( data-colibri-id of the element wrapper ).
 *   When the match is not certain, nothing is copied.
 * - The copied text goes through wp_kses_post(), as the shortcode output does.
 */

/**
 * The texts of the [colibri_copyright] shortcodes in a saved HTML, by the id of the element that holds them.
 *
 * @param string $html
 *
 * @return array node id => sanitized text ( only non-empty texts with a certain match )
 */
function copyright_texts_by_node_id( $html ) {
	$texts = array();
	if ( ! is_string( $html ) || strpos( $html, '[colibri_copyright]' ) === false ) {
		return $texts;
	}

	if ( ! preg_match_all( '#\[colibri_copyright\](.*?)\[/colibri_copyright\]#s', $html, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
		return $texts;
	}

	$skipped = array();
	foreach ( $matches as $match ) {
		$before = substr( $html, 0, $match[0][1] );
		// The element wrapper written by the editor is the closest element with an id before the shortcode.
		if ( ! preg_match_all( '#\sdata-colibri-id="([^"]+)"#', $before, $ids ) ) {
			continue;
		}
		$id = end( $ids[1] );

		// The same id twice in the HTML, or two shortcodes for one id: not a certain match.
		if ( isset( $skipped[ $id ] ) || array_key_exists( $id, $texts ) || substr_count( $html, 'data-colibri-id="' . $id . '"' ) !== 1 ) {
			unset( $texts[ $id ] );
			$skipped[ $id ] = true;
			continue;
		}

		$text = trim( wp_kses_post( $match[1][0] ) );
		$texts[ $id ] = $text;
	}

	return array_filter( $texts, 'strlen' );
}

/**
 * Sets the "template" prop of the copyright nodes that have none, walking the whole node tree.
 *
 * @param mixed $value decoded JSON ( objects as stdClass )
 * @param array $texts node id => text
 *
 * @return bool whether a node was changed
 */
function copyright_fill_nodes( $value, $texts ) {
	$changed = false;

	if ( is_object( $value ) ) {
		if ( isset( $value->name, $value->id ) && $value->name === 'hop-copyright' && is_scalar( $value->id ) && ! isset( $value->data ) ) {
			$id = (string) $value->id;
			if ( isset( $texts[ $id ] ) ) {
				if ( ! isset( $value->props ) || $value->props === array() ) {
					$value->props = new \stdClass();
				}
				if ( is_object( $value->props ) && ! property_exists( $value->props, 'template' ) ) {
					$value->props->template = $texts[ $id ];
					$changed = true;
				}
			}
		}
		foreach ( get_object_vars( $value ) as $child ) {
			if ( is_object( $child ) || is_array( $child ) ) {
				$changed = copyright_fill_nodes( $child, $texts ) || $changed;
			}
		}
	} elseif ( is_array( $value ) ) {
		foreach ( $value as $child ) {
			if ( is_object( $child ) || is_array( $child ) ) {
				$changed = copyright_fill_nodes( $child, $texts ) || $changed;
			}
		}
	}

	return $changed;
}

/**
 * The builder JSON of a partial with the copyright texts of its saved HTML copied into the copyright nodes
 * that have no "template" prop. Returns the JSON unchanged when there is nothing to copy.
 *
 * @param string $json
 * @param string $html
 *
 * @return string
 */
function copyright_fill_templates( $json, $html ) {
	if ( ! is_string( $json ) || strpos( $json, 'hop-copyright' ) === false ) {
		return $json;
	}

	$texts = copyright_texts_by_node_id( $html );
	if ( empty( $texts ) ) {
		return $json;
	}

	$tree = json_decode( $json );
	if ( ! is_object( $tree ) || ! copyright_fill_nodes( $tree, $texts ) ) {
		return $json;
	}

	$encoded = wp_json_encode( $tree, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

	return is_string( $encoded ) ? $encoded : $json;
}

/**
 * copyright_fill_templates() on a partial data array ( 'json' + 'html', as returned by get_partial_data() ).
 *
 * @param mixed $partial
 *
 * @return mixed
 */
function copyright_fill_partial_templates( $partial ) {
	if ( is_array( $partial ) && isset( $partial['json'], $partial['html'] ) ) {
		$partial['json'] = copyright_fill_templates( $partial['json'], $partial['html'] );
	}

	return $partial;
}
