<?php

namespace ExtendBuilder;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Field by field sanitization of the builder data sent when the builder saves: the partials/update action
 * ( api/partials.php ) and the page_content Customizer setting ( src/Customizer/Settings/ContentSetting.php ),
 * and of the builder data of an imported demo ( src/OCDI/CustomizerImporter.php ).
 *
 * The payload is walked recursively; every key must be a plain name ( colibri_sanitize_builder_key() ),
 * numbers, booleans and null are kept with their type, objects are dropped, and every string is sanitized by
 * what it is, from its place in the data ( colibri_sanitize_builder_string() ):
 * - the generated CSS ( options.theme.css / global_css, the CSS by rule id and by partial id ): the CSS
 *   allowlist filter, colibri_css_filter() ( css-filter.php );
 * - the media queries ( options.theme.medias.*.query ): colibri_css_media_query_is_valid(), dropped otherwise;
 * - the palette ( options.theme.colors, options.theme.colorVariants ): one color each,
 *   colibri_css_color_is_valid(), emptied otherwise;
 * - the partials' HTML ( partials.*.html ): colibri_kses_builder_html(), the same filter as when it is printed;
 * - JSON kept as text ( the style rules, the partials' node trees ): decoded, sanitized the same way and
 *   encoded again;
 * - URLs ( url, href, src... keys ): esc_url_raw(), with the builder's [colibri_uploads_url] placeholders kept;
 * - any other text: markup through colibri_kses_builder_html(), text without markup kept as text
 *   ( colibri_sanitize_builder_text() ).
 */

/**
 * @param mixed $data The decoded payload.
 * @return array
 */
function colibri_sanitize_builder_data($data)
{
    if (!is_array($data)) {
        return array();
    }

    return colibri_sanitize_builder_value($data, array());
}

/**
 * The builder data a theme's default design brings from the remote import service ( colibriwp.com/defaults,
 * import.php, filter colibri_page_builder/import_file_value ), sanitized like a builder save before it is stored:
 * - theme_default_data ( the theme data: fonts, icons, CSS, media queries, global... ) as options.theme;
 * - partial_data: the partial's data ( json, html, meta... ) as a partial, its style rules and CSS map as the theme
 *   data's, partialCss through the CSS allowlist filter;
 * - anything else as a generic builder payload.
 * wp.org review 2026-12-21, Sanitize data from external services before storing it.
 *
 * @param mixed  $value     The decoded remote value.
 * @param string $value_key The import value it is used as.
 * @return array
 */
/**
 * Imported theme data ( a demo's, a theme's design ) without "Load fonts from Google": it is an administrator's choice
 * for this site ( LocalGoogleFonts::loadsFromGoogle() ), so an imported site keeps serving its fonts from its server.
 *
 * @param array $theme The theme data ( options.theme ).
 * @return array
 */
function colibri_theme_data_without_google_loading($theme)
{
    if (isset($theme['global']['googleFonts']) && is_array($theme['global']['googleFonts'])) {
        unset($theme['global']['googleFonts']['loadFromGoogle']);
    }

    return $theme;
}

function colibri_sanitize_builder_import_value($value, $value_key)
{
    if (!is_array($value)) {
        return array();
    }

    if ($value_key === 'theme_default_data') {
        $clean = colibri_sanitize_builder_data(array('options' => array('theme' => $value)));
        return isset($clean['options']['theme']) ? colibri_theme_data_without_google_loading($clean['options']['theme']) : array();
    }

    if ($value_key !== 'partial_data') {
        return colibri_sanitize_builder_data($value);
    }

    $theme = array();
    foreach (array('rules', 'cssById') as $key) {
        if (isset($value[$key])) {
            $theme[$key] = $value[$key];
        }
    }
    $data  = (isset($value['partial']['data']) && is_array($value['partial']['data'])) ? $value['partial']['data'] : array();
    $clean = colibri_sanitize_builder_data(array('options' => array('theme' => $theme), 'partials' => array($data)));

    $rest = colibri_sanitize_builder_data(array_diff_key($value, array_flip(array('partial', 'rules', 'cssById', 'partialCss'))));

    // Same keys, in the same order, as received.
    $result = array();
    foreach (array_keys($value) as $key) {
        if (isset($theme[$key])) {
            if (isset($clean['options']['theme'][$key])) {
                $result[$key] = $clean['options']['theme'][$key];
            }
        } elseif ($key === 'partial' && is_array($value['partial'])) {
            $partial = array();
            $other   = colibri_sanitize_builder_data(array_diff_key($value['partial'], array('data' => true)));
            foreach (array_keys($value['partial']) as $partial_key) {
                if ($partial_key === 'data') {
                    $partial['data'] = isset($clean['partials'][0]) ? $clean['partials'][0] : array();
                } elseif (array_key_exists($partial_key, $other)) {
                    $partial[$partial_key] = $other[$partial_key];
                }
            }
            $result['partial'] = $partial;
        } elseif ($key === 'partialCss') {
            $result['partialCss'] = is_string($value['partialCss']) ? colibri_css_filter($value['partialCss']) : colibri_sanitize_builder_data((array) $value['partialCss']);
        } elseif (array_key_exists($key, $rest)) {
            $result[$key] = $rest[$key];
        }
    }

    return $result;
}

/**
 * A key of the builder data: names such as "cssByPartialId", "local-5-c65", "font-awesome/star" or
 * "Open Sans", or a number ( the characters of every key in the 99 demo sites' data ). Anything else is
 * dropped with its value.
 *
 * @param mixed $key
 * @return bool
 */
function colibri_sanitize_builder_key($key)
{
    if (is_int($key)) {
        return true;
    }

    // An empty key occurs in the saved theme data ( an empty list kept by older versions ).
    return strlen($key) <= 200 && (bool) preg_match('/^[A-Za-z0-9 _.:\/-]*$/D', $key);
}

/**
 * Whether $path ( list of keys from the payload root ) matches $pattern ( "*" matches any key ).
 *
 * @param array $path
 * @param array $pattern
 * @return bool
 */
function colibri_sanitize_builder_path_is($path, $pattern)
{
    if (count($path) !== count($pattern)) {
        return false;
    }

    foreach ($pattern as $i => $segment) {
        if ($segment !== '*' && (string) $path[$i] !== $segment) {
            return false;
        }
    }

    return true;
}

/**
 * Which kind of value the builder keeps at $path.
 *
 * @param array $path
 * @return string css | media | color | html | json | other
 */
function colibri_sanitize_builder_kind($path)
{
    $kinds = array(
        'css'   => array(
            array('options', 'theme', 'css'),
            array('options', ColibriOptionsIds::GLOBAL_CSS),
            array('options', 'theme', 'cssById', '*', '*'),
            array('options', ColibriOptionsIds::CSS_BY_RULE_ID, '*', '*'),
            array('options', 'theme', 'cssByPartialId', '*', '*', '*'),
            array('options', ColibriOptionsIds::CSS_BY_PARTIAL_ID, '*', '*', '*'),
        ),
        'media' => array(
            array('options', 'theme', 'medias', '*', 'query'),
        ),
        'color' => array(
            array('options', 'theme', 'colors', '*'),
            array('options', 'theme', 'colorVariants', '*'),
            array('options', 'theme', 'colorVariants', '*', '*'),
        ),
        'html'  => array(
            array('partials', '*', 'html'),
        ),
        // JSON sent as text: the style rules, the CSS maps when they come as text, the partials' node trees.
        'json'  => array(
            array('options', ColibriOptionsIds::RULES),
            array('options', 'theme', 'rules'),
            array('options', ColibriOptionsIds::CSS_BY_RULE_ID),
            array('options', ColibriOptionsIds::CSS_BY_PARTIAL_ID),
            array('options', 'theme', 'cssById'),
            array('options', 'theme', 'cssByPartialId'),
            array('partials', '*', 'json'),
        ),
    );

    foreach ($kinds as $kind => $patterns) {
        foreach ($patterns as $pattern) {
            if (colibri_sanitize_builder_path_is($path, $pattern)) {
                return $kind;
            }
        }
    }

    // The CSS a node of a partial's tree keeps for its style rules ( ...context.rules.<n>.css.<device> ).
    if ($path[0] === 'partials' && count($path) > 5 && colibri_sanitize_builder_path_is(array_slice($path, -5), array('context', 'rules', '*', 'css', '*'))) {
        return 'css';
    }

    return 'other';
}

/**
 * @param mixed $value
 * @param array $path
 * @return mixed The sanitized value, or null when it is dropped ( see colibri_sanitize_builder_array() ).
 */
function colibri_sanitize_builder_value($value, $path)
{
    if (is_array($value)) {
        return colibri_sanitize_builder_array($value, $path);
    }

    if (is_string($value)) {
        // A value the editor sent compressed ( "base64colibri" + archive, json_archive() ) is read back compressed
        // ( maybe_inflate() in theme-data.php ): it is decompressed here and sanitized like the same data sent as is;
        // what is stored is the decompressed, sanitized data. A value that does not decompress to data is dropped.
        if (strpos($value, colibri_data_json_uri()) !== false) {
            $parts = explode(colibri_data_json_uri(), $value);
            // Only a gzip archive is decompressed ( anything else would make gzdecode() raise a warning ).
            if (count($parts) !== 2 || strncmp((string) \ColibriWP\PageBuilder\Utils\Utils::base64ColibriDecode($parts[1]), "\x1f\x8b", 2) !== 0) {
                return null;
            }
            $inflated = maybe_inflate($value);
            return is_array($inflated) ? colibri_sanitize_builder_array($inflated, $path) : null;
        }

        return colibri_sanitize_builder_string($value, $path);
    }

    if (is_int($value) || is_float($value) || is_bool($value)) {
        return $value;
    }

    return null;
}

/**
 * @param array $value
 * @param array $path
 * @return array
 */
function colibri_sanitize_builder_array($value, $path)
{
    $result = array();

    // The builder data is a few levels deep ( node trees ~ 30 ); anything deeper is not builder data.
    if (count($path) > 64) {
        return $result;
    }

    foreach ($value as $key => $item) {
        if (!colibri_sanitize_builder_key($key)) {
            continue;
        }

        $item_path   = $path;
        $item_path[] = $key;

        if ($item === null) {
            $result[$key] = null;
            continue;
        }

        $sanitized = colibri_sanitize_builder_value($item, $item_path);
        if ($sanitized !== null) {
            $result[$key] = $sanitized;
        }
    }

    return $result;
}

/**
 * @param string $value
 * @param array $path
 * @return string|null Null when the value is dropped ( an invalid media query ).
 */
function colibri_sanitize_builder_string($value, $path)
{
    if (function_exists('wp_check_invalid_utf8')) {
        $value = wp_check_invalid_utf8($value);
    }

    switch (colibri_sanitize_builder_kind($path)) {
        case 'css':
            return colibri_css_filter($value);

        case 'media':
            return colibri_css_media_query_is_valid($value) ? $value : null;

        case 'color':
            return colibri_css_color_is_valid($value) ? $value : '';

        case 'html':
            return colibri_kses_builder_html($value);

        case 'json':
            return colibri_sanitize_builder_json($value, $path);
    }

    if (colibri_sanitize_builder_is_url_path($path) && colibri_sanitize_builder_looks_like_url($value)) {
        return colibri_sanitize_builder_url($value);
    }

    return colibri_sanitize_builder_text($value);
}

/**
 * JSON kept as text: decoded, sanitized at the same path and encoded again. The text is kept as it was when
 * nothing in it changed ( the same JSON value ), so the stored data stays byte for byte the same.
 *
 * @param string $value
 * @param array $path
 * @return string|null
 */
function colibri_sanitize_builder_json($value, $path)
{
    $decoded = json_decode($value, true);

    if (!is_array($decoded)) {
        // Not JSON: a string where the builder keeps JSON is dropped ( an empty value is kept ).
        return trim($value) === '' ? $value : null;
    }

    $sanitized = colibri_sanitize_builder_array($decoded, $path);

    if ($sanitized === $decoded) {
        return $value;
    }

    // In the editor's own format ( JSON.stringify(): slashes and non-ASCII characters as they are ).
    return wp_json_encode($sanitized, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

/**
 * Places where the builder keeps a URL ( links, images, videos, the logo ): the keys that hold URLs in the
 * 99 demo sites' data ( url, link.value, alternateImage, externalUrlYoutube... ) and the usual URL key names.
 *
 * @param array $path
 * @return bool
 */
function colibri_sanitize_builder_is_url_path($path)
{
    $key    = (string) end($path);
    $parent = count($path) > 1 ? (string) $path[count($path) - 2] : '';

    if ($parent === 'link' && $key === 'value') {
        return true;
    }

    return (bool) preg_match('/^(?:url|href|src|link|poster|alternateImage|image|externalUrl[A-Za-z]*|internalUrl|.*(?:Url|URL|Link|Href|Src))$/D', $key);
}

/**
 * @param string $value
 * @return bool
 */
function colibri_sanitize_builder_looks_like_url($value)
{
    $value = trim($value);

    return $value !== '' && (preg_match('#^[A-Za-z][A-Za-z0-9+.\-]*:#', $value) || preg_match('#^(?://|/|\#|\?|\[colibri_(?:uploads|home)_url\])#', $value));
}

/**
 * esc_url_raw() for the URLs of the builder data, keeping the [colibri_uploads_url] / [colibri_home_url]
 * placeholders the builder writes in front of the site's own URLs ( save.php save_url_placeholders() ).
 *
 * @param string $value
 * @return string
 */
function colibri_sanitize_builder_url($value)
{
    if (preg_match('#^(\[colibri_(?:uploads|home)_url\])(.*)$#sD', trim($value), $m)) {
        $rest = esc_url_raw('http://placeholder.invalid' . $m[2]);

        return $rest === '' ? '' : $m[1] . substr($rest, strlen('http://placeholder.invalid'));
    }

    // "tel: 0123" as kses prints it in the link ( "tel:0123" ), instead of esc_url_raw()'s "tel:%200123".
    $value = preg_replace('/^\s*(tel|mailto|sms|callto|fax):\s+/i', '$1:', $value);

    return esc_url_raw($value);
}

/**
 * Text of the builder data: titles, labels, font names, the style values of the node trees, the SVG icons,
 * the HTML of text components.
 *
 * Text with markup goes through the builder's HTML allowlist, colibri_kses_builder_html() ( the 'post' list of
 * wp_kses_post() plus the markup the builder writes: SVG, builder attributes, the inline styles of its text
 * components ), the same filter as when the saved HTML is printed. Text without any "<" cannot hold markup; it
 * is kept as text ( null bytes removed, invalid UTF-8 already refused by wp_check_invalid_utf8() ) and escaped
 * where it is printed. wp_kses_post() is not used on it: it would turn "Tax & Legal" into "Tax &amp; Legal",
 * which the editor's fields and esc_html() on the front end then show as "&amp;".
 *
 * @param string $value
 * @return string
 */
function colibri_sanitize_builder_text($value)
{
    if (strpos($value, '<') !== false) {
        return colibri_kses_builder_html($value);
    }

    return wp_kses_no_null($value);
}
