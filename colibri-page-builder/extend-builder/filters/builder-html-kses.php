<?php
namespace ExtendBuilder;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Escaping of the HTML saved by the builder ( pages, header / footer / sidebar / main partials ) when it is output:
 * on the public site ( colibri_output_dynamic_template() ), in a changeset preview ( the saved partial HTML that
 * replaces the page content ) and inside [colibri_layout_wrapper].
 *
 * wp_kses() with the 'post' list plus exactly the markup the builder writes: SVG icons and separators with their
 * presentation attributes and inline styles, the builder's own attributes ( h-use-smooth-scroll, light-box... ),
 * the map iframe, the counter canvas, responsive images and the unrendered editor tags ( <hop-...> ). Inline styles go
 * through safecss_filter_attr() with the properties and the CSS functions the builder writes ( rgb(), invert(),
 * rotateX(), linear-gradient(), calc()... ). on* attributes and javascript: URLs are removed as by wp_kses_post();
 * script, style and noscript elements are removed together with their content, so that no code is left as visible
 * text.
 *
 * Runs on the raw HTML, before the shortcodes: nested shortcodes ( forms, embeds ) keep their own output, as with
 * [colibri_loop]. [colibri_wrapper], [colibri_wrapper_state], [colibri_layout_wrapper] and [colibri_wp_action] also
 * run it on what they return, and [colibri_contact_form] on the form it renders when it is not replaced by the form
 * plugin's shortcode beforehand ( colibri_unwrap_contact_form_shortcodes() ).
 *
 * Filters:
 * - colibri_page_builder/builder_html/allowed_html       the allowed elements and attributes ( wp_kses() format );
 * - colibri_page_builder/builder_html/allowed_protocols  the URL protocols allowed in links ( only for this call,
 *                                                         the global kses_allowed_protocols list is not changed );
 * - colibri_page_builder/builder_html/strip_with_content elements removed together with their content;
 * - colibri_page_builder/builder_html/keep_with_content  elements an integration keeps as they were saved ( tag and
 *                                                         content ), empty by default.
 *
 * @param string $html Builder HTML.
 * @return string
 */
function colibri_kses_builder_html( $html ) {
	$html = (string) $html;

	if ( '' === $html ) {
		return $html;
	}

	$allowed_html = colibri_kses_builder_allowed_html();

	// Unrendered editor tags ( <hop-wc-breadcrumb ...> ): inert custom elements, kept so the layout does not change.
	if ( preg_match_all( '/<(hop-[a-z0-9-]+)[\s>\/]/i', $html, $matches ) ) {
		foreach ( array_unique( array_map( 'strtolower', $matches[1] ) ) as $tag ) {
			$allowed_html[ $tag ] = colibri_kses_builder_editor_tag_attributes();
		}
	}

	list( $html, $kept_elements ) = colibri_kses_builder_elements_with_content( $html );

	// The empty comments the editor leaves ( <!----> ) carry nothing; removed here the same way on every WordPress version.
	$html = str_replace( '<!---->', '', $html );

	list( $html, $protected_urls ) = colibri_kses_builder_protect_css_urls( $html );
	list( $html, $protected_srcs ) = colibri_kses_builder_protect_image_data_uris( $html );
	$html                          = colibri_kses_builder_style_quotes( $html );

	add_filter( 'safe_style_css', '\ExtendBuilder\colibri_kses_builder_safe_style_css', 10, 1 );
	add_filter( 'safecss_filter_attr_allow_css', '\ExtendBuilder\colibri_kses_builder_allow_css', 10, 2 );
	add_filter( 'wp_kses_uri_attributes', '\ExtendBuilder\colibri_kses_builder_uri_attributes', 10, 1 );

	$html = wp_kses( $html, $allowed_html, colibri_kses_builder_allowed_protocols() );

	remove_filter( 'wp_kses_uri_attributes', '\ExtendBuilder\colibri_kses_builder_uri_attributes', 10 );
	remove_filter( 'safecss_filter_attr_allow_css', '\ExtendBuilder\colibri_kses_builder_allow_css', 10 );
	remove_filter( 'safe_style_css', '\ExtendBuilder\colibri_kses_builder_safe_style_css', 10 );

	$protected = array_merge( $protected_urls, $protected_srcs );
	if ( $protected ) {
		$html = strtr( $html, $protected );
	}

	if ( $kept_elements ) {
		$html = colibri_kses_builder_restore_elements( $html, $kept_elements );
	}

	return $html;
}

/**
 * URL protocols allowed in the builder HTML: the WordPress list plus the messaging / maps / app links the builder's
 * buttons and links can point to ( whatsapp://send?phone=..., skype:name?chat, tg://, geo:... ). None of them runs
 * script in the page. Passed to this wp_kses() call only.
 *
 * @return string[]
 */
function colibri_kses_builder_allowed_protocols() {
	$protocols = array_merge(
		wp_allowed_protocols(),
		array( 'whatsapp', 'skype', 'viber', 'tg', 'fb-messenger', 'geo', 'intent', 'sms', 'callto' )
	);

	$protocols = (array) apply_filters( 'colibri_page_builder/builder_html/allowed_protocols', $protocols );

	return array_values( array_unique( array_map( 'strtolower', $protocols ) ) );
}

/**
 * wp_kses_uri_attributes, added only around colibri_kses_builder_html(): xlink:href ( SVG <use> ) is checked for
 * its protocol like href.
 *
 * @param string[] $attributes Attributes whose value is a URL.
 * @return string[]
 */
function colibri_kses_builder_uri_attributes( $attributes ) {
	$attributes   = (array) $attributes;
	$attributes[] = 'xlink:href';

	return array_values( array_unique( $attributes ) );
}

/**
 * Elements whose content is not HTML text ( script, style ) or is not shown ( noscript ): kses would only remove
 * their tags and leave the code as visible text, so they are taken out whole before kses.
 * - the elements of the strip_with_content list ( script, style, noscript by default ) are removed with their content;
 * - the elements of the keep_with_content list ( empty by default ) are replaced by a placeholder and put back after
 *   kses exactly as they were saved; a placeholder that ends up inside a tag is dropped, not put back.
 * An element without its closing tag runs to the end of the HTML, as a browser reads it.
 *
 * @param string $html Builder HTML.
 * @return array The HTML, and the map placeholder => kept element.
 */
function colibri_kses_builder_elements_with_content( $html ) {
	$strip = colibri_kses_builder_tag_list(
		apply_filters( 'colibri_page_builder/builder_html/strip_with_content', array( 'script', 'style', 'noscript' ) )
	);
	$keep  = array_diff(
		colibri_kses_builder_tag_list( apply_filters( 'colibri_page_builder/builder_html/keep_with_content', array() ) ),
		$strip
	);

	if ( ! $strip && ! $keep ) {
		return array( $html, array() );
	}

	if ( $strip && false !== stripos( $html, '<' ) ) {
		$stripped = preg_replace( colibri_kses_builder_element_pattern( $strip ), '', $html );
		// PCRE error: the tags are still removed by kses.
		if ( null !== $stripped ) {
			$html = $stripped;
		}
	}

	$kept = array();
	if ( $keep && false !== stripos( $html, '<' ) ) {
		$token  = substr( md5( uniqid( (string) wp_rand(), true ) ), 0, 16 );
		$result = preg_replace_callback(
			colibri_kses_builder_element_pattern( $keep ),
			function ( $match ) use ( $token, &$kept ) {
				$placeholder          = 'colibri-kses-element-' . $token . '-' . count( $kept );
				$kept[ $placeholder ] = $match[0];

				return $placeholder;
			},
			$html
		);

		if ( null === $result ) {
			return array( $html, array() );
		}
		$html = $result;
	}

	return array( $html, $kept );
}

/**
 * The tag names of a filtered list, lower case, letters / digits / "-" only.
 *
 * @param mixed $tags List of tag names.
 * @return string[]
 */
function colibri_kses_builder_tag_list( $tags ) {
	$list = array();
	foreach ( (array) $tags as $tag ) {
		$tag = strtolower( (string) $tag );
		if ( preg_match( '/^[a-z][a-z0-9-]*$/', $tag ) ) {
			$list[] = $tag;
		}
	}

	return array_values( array_unique( $list ) );
}

/**
 * Pattern of a whole element ( opening tag, content, closing tag or the end of the HTML ) for these tag names.
 *
 * @param string[] $tags Tag names.
 * @return string
 */
function colibri_kses_builder_element_pattern( $tags ) {
	return '#<(' . implode( '|', $tags ) . ')(?=[\s/>])[^>]*+>.*?(?:</\1\s*>|\z)#is';
}

/**
 * Puts the kept elements back in the HTML after kses, only where the placeholder is text ( outside a tag ).
 *
 * @param string $html Escaped HTML.
 * @param array  $kept Map placeholder => element.
 * @return string
 */
function colibri_kses_builder_restore_elements( $html, $kept ) {
	$placeholders = array_keys( $kept );
	$result       = preg_replace_callback(
		'/<[^>]*>/',
		function ( $match ) use ( $placeholders ) {
			return str_replace( $placeholders, '', $match[0] );
		},
		$html
	);

	if ( null === $result ) {
		return str_replace( $placeholders, '', $html );
	}

	return strtr( $result, $kept );
}

/**
 * The 'post' list ( with the plugin's own wp_kses_allowed_html filters ) plus the markup the builder writes.
 *
 * @return array
 */
function colibri_kses_builder_allowed_html() {
	$allowed_html = wp_kses_allowed_html( 'post' );

	// Attributes the builder writes on any element. None of them can hold script; on* stays out.
	$global_attributes = array(
		'class',
		'id',
		'style',
		'title',
		'role',
		'aria-hidden',
		'aria-label',
		// State of menus, tabs and toggles for assistive technology; tabindex makes them reachable by keyboard.
		'aria-selected',
		'aria-pressed',
		'aria-haspopup',
		'aria-expanded',
		'aria-controls',
		'tabindex',
		'data-*',
		'h-use-smooth-scroll',
		'h-use-smooth-scroll-all',
		'light-box',
		'disabled-ui',
		'fancy-id',
		'model-id',
		'media',
		'is-preview',
	);

	$svg_presentation = array(
		'fill',
		'fill-opacity',
		'fill-rule',
		'clip-rule',
		'clip-path',
		'stroke',
		'stroke-width',
		'stroke-linecap',
		'stroke-linejoin',
		'stroke-opacity',
		'stroke-dasharray',
		'opacity',
		'transform',
	);

	$elements = array(
		'div'            => array( 'href', 'aria-valuenow', 'aria-valuemin', 'aria-valuemax' ),
		'img'            => array( 'src', 'alt', 'width', 'height', 'loading', 'decoding', 'srcset', 'sizes', 'fetchpriority' ),
		// sandbox only takes rights away from the framed page.
		'iframe'         => array( 'src', 'width', 'height', 'frameborder', 'allow', 'allowfullscreen', 'loading', 'name', 'referrerpolicy', 'scrolling', 'sandbox' ),
		'picture'        => array(),
		// Form fields: value / state attributes only ( no formaction ); the form element comes from the 'post' list.
		// The validation and accessibility attributes are those Contact Form 7, WPForms and Forminator print in the
		// forms of [colibri_contact_form] ( size / length / range limits, accept, inputmode, aria-required...): none
		// of them holds a URL or script.
		'form'           => array( 'novalidate', 'autocomplete' ),
		'input'          => array( 'placeholder', 'required', 'checked', 'disabled', 'autocomplete', 'size', 'maxlength', 'minlength', 'min', 'max', 'step', 'pattern', 'accept', 'inputmode', 'multiple', 'readonly', 'spellcheck', 'aria-required', 'aria-invalid', 'aria-errormessage', 'aria-describedby', 'aria-labelledby' ),
		'textarea'       => array( 'placeholder', 'required', 'maxlength', 'minlength', 'readonly', 'spellcheck', 'aria-required', 'aria-invalid', 'aria-errormessage', 'aria-describedby', 'aria-labelledby' ),
		'select'         => array( 'name', 'multiple', 'required', 'disabled', 'size', 'autocomplete', 'aria-required', 'aria-invalid', 'aria-errormessage', 'aria-describedby', 'aria-labelledby' ),
		'option'         => array( 'value', 'selected', 'disabled', 'label' ),
		'optgroup'       => array( 'label', 'disabled' ),
		'video'          => array( 'src', 'poster', 'autoplay', 'controls', 'loop', 'muted', 'playsinline', 'preload', 'width', 'height' ),
		'source'         => array( 'src', 'srcset', 'sizes', 'type', 'media' ),
		'canvas'         => array( 'width', 'height' ),
		'svg'            => array_merge( array( 'xmlns', 'xmlns:xlink', 'version', 'viewbox', 'preserveaspectratio', 'width', 'height', 'x', 'y', 'enable-background', 'xml:space', 'focusable' ), $svg_presentation ),
		'g'              => $svg_presentation,
		'path'           => array_merge( array( 'd' ), $svg_presentation ),
		'polygon'        => array_merge( array( 'points' ), $svg_presentation ),
		'polyline'       => array_merge( array( 'points' ), $svg_presentation ),
		'line'           => array_merge( array( 'x1', 'y1', 'x2', 'y2' ), $svg_presentation ),
		'rect'           => array_merge( array( 'x', 'y', 'width', 'height', 'rx', 'ry' ), $svg_presentation ),
		'circle'         => array_merge( array( 'cx', 'cy', 'r' ), $svg_presentation ),
		'ellipse'        => array_merge( array( 'cx', 'cy', 'rx', 'ry' ), $svg_presentation ),
		'defs'           => array(),
		'symbol'         => array( 'viewbox', 'preserveaspectratio' ),
		'title'          => array(),
		// kses checks the protocol of both ( xlink:href is added to the URL attributes during the call ).
		'use'            => array( 'href', 'xlink:href', 'x', 'y', 'width', 'height' ),
		'clippath'       => array( 'clippathunits' ),
		'lineargradient' => array( 'x1', 'y1', 'x2', 'y2', 'gradientunits', 'gradienttransform' ),
		'radialgradient' => array( 'cx', 'cy', 'r', 'fx', 'fy', 'gradientunits', 'gradienttransform' ),
		'stop'           => array( 'offset', 'stop-color', 'stop-opacity' ),
	);

	foreach ( $elements as $element => $attributes ) {
		if ( ! isset( $allowed_html[ $element ] ) || ! is_array( $allowed_html[ $element ] ) ) {
			$allowed_html[ $element ] = array();
		}
		$allowed_html[ $element ] = array_merge( $allowed_html[ $element ], array_fill_keys( $attributes, true ) );
	}

	foreach ( $allowed_html as $element => $attributes ) {
		if ( ! is_array( $attributes ) ) {
			$attributes = array();
		}
		$allowed_html[ $element ] = array_merge( $attributes, array_fill_keys( $global_attributes, true ) );
	}

	$filtered = apply_filters( 'colibri_page_builder/builder_html/allowed_html', $allowed_html );

	return is_array( $filtered ) ? $filtered : $allowed_html;
}

/**
 * Attributes of the unrendered editor tags left in the saved HTML ( <hop-wc-breadcrumb previewid="27-m2"
 * hmodel="[object Object]" ispreview="true" class="h-element"> ).
 *
 * @return array
 */
function colibri_kses_builder_editor_tag_attributes() {
	return array_fill_keys(
		array( 'class', 'id', 'style', 'data-*', 'previewid', 'hmodel', 'parentmodelobj', 'rootmodel', 'ispreview' ),
		true
	);
}

/**
 * safe_style_css, added only around colibri_kses_builder_html(): the properties the builder writes in style
 * attributes. Most are already in the WordPress list; the rest are layout / animation properties.
 *
 * @param array $properties Allowed CSS properties.
 * @return array
 */
function colibri_kses_builder_safe_style_css( $properties ) {
	$builder_properties = array(
		'display',
		'position',
		'top',
		'right',
		'bottom',
		'left',
		'z-index',
		'width',
		'height',
		'max-width',
		'overflow',
		'visibility',
		'opacity',
		'isolation',
		'color',
		'fill',
		'filter',
		'transform',
		'transition',
		'animation-duration',
		'background-color',
		'background-image',
		'background-position',
		'background-repeat',
		'background-size',
		'background-attachment',
		'font-family',
		'font-size',
		'font-style',
		'font-weight',
		'font-variant-ligatures',
		'font-variant-caps',
		'justify-content',
		// Written by the text editor or kept from older WordPress lists; layout / appearance only.
		'text-shadow',
		'white-space',
		'pointer-events',
	);

	return array_values( array_unique( array_merge( (array) $properties, $builder_properties ) ) );
}

/**
 * safecss_filter_attr_allow_css, added only around colibri_kses_builder_html(): a declaration refused only because
 * of the parentheses of the CSS functions the builder writes ( colours, filters, transforms, gradients, calc() ) is
 * kept. Every such function must hold only numbers, units, keywords, colours and separators; nested ones are removed
 * from the inside out. url(), expression() or any other function, a backslash, "=", "}" or a comment still refuse
 * the declaration. Quote entities ( font-family: &quot;Open Sans&quot; ) are accepted: some WordPress versions test
 * the value before decoding them.
 *
 * @param bool   $allow_css       Whether WordPress accepted the declaration.
 * @param string $css_test_string The declaration, with the url() values already checked and removed.
 * @return bool
 */
function colibri_kses_builder_allow_css( $allow_css, $css_test_string ) {
	if ( $allow_css ) {
		return $allow_css;
	}

	$parts = explode( ':', (string) $css_test_string, 2 );
	if ( count( $parts ) !== 2 ) {
		return $allow_css;
	}

	$value = preg_replace( '/&(?:quot|apos|#0*34|#0*39|#x0*22|#x0*27);/i', '', $parts[1] );

	$functions = 'rgba?|hsla?|calc|var|min|max|clamp'
		. '|invert|blur|brightness|contrast|grayscale|hue-rotate|saturate|sepia|opacity|drop-shadow'
		. '|rotate(?:x|y|z|3d)?|translate(?:x|y|z|3d)?|scale(?:x|y|z|3d)?|skew(?:x|y)?|matrix(?:3d)?|perspective'
		. '|cubic-bezier|steps'
		. '|(?:repeating-)?(?:linear|radial|conic)-gradient';
	$pattern   = '/(?<![a-z0-9_-])(?:' . $functions . ')\(\s*[a-z0-9\s.,%#+\/-]*\)/i';

	for ( $depth = 0; $depth < 5; $depth++ ) {
		$reduced = preg_replace( $pattern, '', $value );
		if ( null === $reduced || $reduced === $value ) {
			break;
		}
		$value = $reduced;
	}

	return 0 === preg_match( '%[\\\\(&=}]|/\*%', $value );
}

/**
 * The builder writes the CSS strings of its inline styles with &quot; ( font-family: &quot;Open Sans&quot;,
 * background-image: url(&quot;https://...&quot;) ). Before WordPress 7.0 kses reads the style attribute without
 * decoding it and splits the declarations on ";", so the entity cuts them in two and both are removed. In the style
 * attributes, each &quot;...&quot; pair without a quote or "&" inside is written with single quotes, which CSS reads
 * the same way.
 *
 * @param string $html Builder HTML.
 * @return string
 */
function colibri_kses_builder_style_quotes( $html ) {
	if ( false === strpos( $html, '&quot;' ) ) {
		return $html;
	}

	$result = preg_replace_callback(
		'/(<[a-z][a-z0-9-]*\s[^>]*?(?<=\s)style\s*=\s*")([^"]*)"/i',
		function ( $match ) {
			return $match[1] . preg_replace( '/&quot;([^\'"&]*)&quot;/', "'\$1'", $match[2] ) . '"';
		},
		$html
	);

	return null === $result ? $html : $result;
}

/**
 * Two url() values the builder writes that safecss_filter_attr() refuses before any filter can keep them:
 * the empty url( &quot;&quot; ) of a shape layer without a shape ( it still overrides a shape from the stylesheet )
 * and the base64 PNG / JPEG / GIF / WebP / SVG image of a pattern shape ( a ";" splits it and data: is not an allowed
 * protocol ). An image loaded from CSS does not run script, an SVG one neither.
 * Each one is replaced by a placeholder https URL for the kses pass and put back after it; nothing else can come back
 * this way: only these exact forms ( quoted with &quot; or single quotes, never a raw double quote ) and only the
 * placeholders issued here, with a random token.
 *
 * @param string $html Builder HTML.
 * @return array The HTML with placeholders, and the map placeholder => original url().
 */
function colibri_kses_builder_protect_css_urls( $html ) {
	if ( false === stripos( $html, 'url(' ) ) {
		return array( $html, array() );
	}

	$token     = substr( md5( uniqid( (string) wp_rand(), true ) ), 0, 16 );
	$protected = array();
	$data      = 'data:image\/(?:png|gif|jpe?g|webp|svg\+xml);base64,[A-Za-z0-9+\/]++={0,2}';
	$pattern   = '/url\(\s*+(?:(&quot;|&#0*39;|\')(?:' . $data . ')?\1|(?:' . $data . ')?)\s*+\)/i';

	$original = $html;
	$html     = preg_replace_callback(
		$pattern,
		function ( $match ) use ( $token, &$protected ) {
			$placeholder               = 'url(https://colibri-kses.invalid/' . $token . '-' . count( $protected ) . ')';
			$protected[ $placeholder ] = $match[0];

			return $placeholder;
		},
		$html
	);

	// PCRE error: nothing protected, kses then removes these url() values.
	if ( null === $html ) {
		return array( $original, array() );
	}

	return array( $html, $protected );
}

/**
 * The base64 PNG / JPEG / GIF / WebP / SVG image of an <img src="data:..."> ( an inline icon or placeholder ): data: is
 * not an allowed protocol, so kses would cut the src. In <img> tags only ( an image there does not run script, an SVG
 * one neither ), each such src is replaced by a placeholder https URL for the kses pass and put back after it. Any
 * other data: URL ( text/html, in an iframe, a link... ) is still cut by kses.
 *
 * @param string $html Builder HTML.
 * @return array The HTML with placeholders, and the map placeholder => original data: URL.
 */
function colibri_kses_builder_protect_image_data_uris( $html ) {
	if ( false === stripos( $html, 'data:image/' ) ) {
		return array( $html, array() );
	}

	$token     = substr( md5( uniqid( (string) wp_rand(), true ) ), 0, 16 );
	$protected = array();

	$original = $html;
	$html     = preg_replace_callback(
		'/<img\s[^>]*+>/i',
		function ( $tag ) use ( $token, &$protected ) {
			$result = preg_replace_callback(
				'/(\ssrc\s*=\s*)(["\'])(data:image\/(?:png|gif|jpe?g|webp|svg\+xml);base64,[A-Za-z0-9+\/]++={0,2})\2/i',
				function ( $match ) use ( $token, &$protected ) {
					$placeholder               = 'https://colibri-kses.invalid/src-' . $token . '-' . count( $protected );
					$protected[ $placeholder ] = $match[3];

					return $match[1] . $match[2] . $placeholder . $match[2];
				},
				$tag[0]
			);

			return null === $result ? $tag[0] : $result;
		},
		$html
	);

	// PCRE error: nothing protected, kses then cuts these src values.
	if ( null === $html ) {
		return array( $original, array() );
	}

	return array( $html, $protected );
}
