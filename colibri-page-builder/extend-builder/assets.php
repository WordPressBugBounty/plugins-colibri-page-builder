<?php

namespace ExtendBuilder;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function isDev()
{
    return defined('EXTEND_BUILDER_DEBUG');
}

function rootURL()
{
    if (defined('COLIBRI_URL')) {
        $url = COLIBRI_URL;
    } else {
        $url = \ColibriWP\PageBuilder\PageBuilder::instance()->rootURL();
    }
    return apply_filters('colibri_page_builder/assets_url', $url);
}

function assetUrl($url)
{
    $url = "static/" . $url;

    if (isDev()) {
        $dev_map = array(
            "static/js/theme.js" => "theme.js",
            "static/css/theme.css" => "theme.css"
        );

        if (isset($dev_map[$url])) {
            $url = $dev_map[$url];
        }


        return devUrl($url);
    } else {
        return rootURL() . "/extend-builder/assets/" . $url;
    }
}

function assetsUrl()
{
    return rootURL() . "/extend-builder/assets";
}

function devUrl($file, $path = "")
{
    if (defined('EXTEND_BUILDER_DEV_URL')) {
        $base = rtrim(EXTEND_BUILDER_DEV_URL, "/");
    } else {
        if (defined('COLIBRI_LOCALHOST')) {
            $ip = COLIBRI_LOCALHOST;
        } else {
            $ip = "localhost";
        }

        $base = "http://$ip:8080";
    }

    return $base . ($path ? "/" . $path : "") . "/" . $file;
}

function builderAssetPath($file, $path = "")
{
    $static_path = __DIR__ . "/assets/static/";
    return $static_path . ($path ? "/" . $path : "") . "/" . $file;
}

function builderUrl($file, $path = "")
{
    $static_url = rootURL() . "/extend-builder/assets/static/";
    return $static_url . ($path ? "/" . $path : "") . "/" . $file;
}

function version()
{
    $companion = \ColibriWP\PageBuilder\PageBuilder::instance();

    return $companion->getVersion();
}

function registerBuilderAssets()
{
    $ver = version();

    if (!isDev()) {
        wp_enqueue_script('h-vendor', builderUrl("vendor.js", "js"), array(), $ver, false);
    }
}

function init_data() {
	$init         = \ExtendBuilder\get_current_data();
	// Copyright texts kept only in the saved HTML ( data/copyright-template.php ).
	if ( isset( $init['partials'] ) && is_array( $init['partials'] ) ) {
		$init['partials'] = array_map( '\ExtendBuilder\copyright_fill_partial_templates', $init['partials'] );
	}
    //phpcs:ignore 		WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound
	$init_data    = apply_filters( prefix( 'init' ), array() );
	$init['data'] = $init_data;


	return $init;
}


add_filter(prefix('init'), function ($data) {
    $data["defaultTypes"] = get_page_default_types();

    return $data;
});


function enqueue_assets($assets, $ver)
{
    foreach ($assets as $asset) {
        $handle = $asset['handle'];
        $type = isset($asset['type']) ? $asset['type'] : "js";
        $deps = isset($asset['deps']) ? $asset['deps']
            : ($type == "js" ? array("colibri") : array());
        $src = assetUrl($asset['src']);

        if ($type == "js") {
            wp_enqueue_script($handle, $src, $deps, $ver, false);
        } else {
            wp_enqueue_style($handle, $src, $deps, $ver);
        }
    }
}

// register at runtime//
add_action('colibri_page_builder/template/load_assets',
    function ($companion) {
        $ver = $companion->getVersion();

        $assets = array(
            array(
                'handle' => 'extend-builder-css',
                'type' => 'css',
                'src' => "css/theme.css"
            ),

            array(
                'handle' => 'colibri',
                'src' => "colibri.js",
                'deps' => array('jquery', "masonry")
            ),

            array(
                'handle' => 'fancybox',
                'src' => "fancybox/jquery.fancybox.min.js"
            ),

            array(
                'handle' => 'fancybox',
                'type' => 'css',
                'src' => "fancybox/jquery.fancybox.min.css"
            )
        );

        // typed.js runs only the Heading "Type" animation, a PRO value: the free build does not start it
        // ( colibri-editor 538c6df ) and its zip does not contain the file ( build.xml ).
        if ($companion->isPRO()) {
            array_splice($assets, 2, 0, array(array(
                'handle' => 'typed',
                'src' => "typed.js"
            )));
        }

        if (!is_customize_preview()) {
            array_push($assets,  array(
                'handle' => 'extend-builder-js',
                'src' => "js/theme.js"
            ));
        }

        $assets = \apply_filters('colibri_page_builder/assets/list', $assets);
        enqueue_assets($assets, $ver);

    });

global $colibri_current_css;
$colibri_current_css = array();

/**
 * Adds CSS to the inline style printed by all_css(). The CSS goes through the allowlist filter
 * ( colibri_css_filter(), css-filter.php ) here, when it is printed, so the theme CSS and the page CSS saved
 * by older versions are rebuilt the same way as at save time.
 */
function register_css($handler, $css, $priority = 10)
{
    global $colibri_current_css;

    if (!isset($colibri_current_css[$priority])) {
        $colibri_current_css[$priority] = array();
    }

    array_push(
        $colibri_current_css[$priority],
        array('handler' => preg_replace('/[^A-Za-z0-9_-]/', '', (string) $handler), 'css' => colibri_css_filter_cached($css))
    );
}

function all_css()
{
    global $colibri_current_css;

    $css = "/* page css */\r\n";

    foreach ((array)$colibri_current_css as $index => $value) {
        foreach ($value as $index => $part_css) {
            $css .= "/* part css : " . $part_css['handler'] . " */\r\n";
            $css .= $part_css['css'];
        }
    }

    // Printed inside a <style> element. The filtered CSS has no "<"; kept as a second guard: any "<" is
    // written as the CSS escape \3C, so nothing can close the element.
    return str_replace('<', '\\3C ', $css);
}


function get_current_partials($data)
{
    $partials = [];

    foreach ($data['partials'] as $key => $value) {
        if ($value) {
            array_push($partials, $value);
        }
    }

    return $partials;
}

function collect_device_rules($rules, $byDevice)
{
    if ($rules) {
        foreach ($rules as $index => $rule) {
            foreach ($rule as $device => $css) {
                // Each stored rule through the CSS allowlist filter on its own, so that a broken one cannot
                // reach into the @media block it is placed in ( css-filter.php ).
                $css = is_string($css) ? trim(colibri_css_filter_cached($css)) : '';
                if (isset($byDevice[$device]) && $css !== '') {
                    array_push($byDevice[$device], $css);
                }
            }
        }
    }

    return $byDevice;
}

function render_page_css()
{
    $data = get_current_data();
    $options = array_get_value($data, 'options');
    $theme = array_get_value($options, 'theme');
    $local_rules = array_get_value($options, ColibriOptionsIds::CSS_BY_PARTIAL_ID);
    $shared_rules = array_get_value($options, ColibriOptionsIds::CSS_BY_RULE_ID);
    $medias = get_key_value($theme, 'medias', array());

    $byDevice = array(
        "mobile" => array(),
        "tablet" => array(),
        "desktop" => array()
    );

    $partials = get_current_partials($data);
    $can_filter_rules = true;

    foreach ($partials as $partial) {
        if (get_key_value($partial, 'meta.styleRefs', false) === false) {
            $can_filter_rules = false;
        }
    }

    if (!$can_filter_rules) {
        $byDevice = collect_device_rules($shared_rules, $byDevice);
    }

    foreach ($partials as $partial) {
        $partial_id = $partial['id'];
        if ( !isset( $local_rules[ $partial_id ] ) ) {
            $partial_id =  get_post_in_language( $partial_id, get_default_language() );
        }
        if ($can_filter_rules) {
            $partial_style_refs = get_key_value($partial, 'meta.styleRefs', array());
            $partial_shared_rules = array_intersect_key($shared_rules, array_flip($partial_style_refs));
            $byDevice = collect_device_rules($partial_shared_rules, $byDevice);
        }

        if (isset($local_rules[$partial_id])) {
            $byDevice = collect_device_rules(
                $local_rules[$partial_id], $byDevice
            );
        }
    }

    $css = "";

    if ($medias) {
        $css = implode( "\r\n", $byDevice["desktop"] ) . "\r\n";
        foreach ($byDevice as $device => $rules) {
            if (isset($medias[$device])) {
                $media = $medias[$device];
                // Only a media query of the builder's form ( css-filter.php ); the rules of a device with any
                // other query are left out.
                if (isset($media['query']) && colibri_css_media_query_is_valid($media['query'])) {
                    $css .= $media['query'] . "{\r\n";
                    $css .= implode( "\r\n", $rules );
                    $css .= "}\r\n";
                }
            }
        }
    }

    return $css;
}

function get_shapes_css() {
    $shapes = array(
        "circles",
        "10degree-stripes",
        "rounded-squares-blue",
        "many-rounded-squares-blue",
        "two-circles",
        "circles-2",
        "circles-3",
        "circles-gradient",
        "circles-white-gradient",
        "waves",
        "waves-inverted",
        "dots",
        "left-tilted-lines",
        "right-tilted-lines",
        "right-tilted-strips"
    );
    $css = '';
    $url = get_template_directory_uri();
    foreach ($shapes as $shape) {
        $css .= ".colibri-shape-{$shape} {\nbackground-image:url('{$url}/resources/images/header-shapes/{$shape}.png')\n}\n";
    }
    return $css;
}

function add_builder_css() {
    $data = get_current_data();

    register_css("theme-shapes", get_shapes_css());

    if (!is_customize_preview()) {
        $options = array_get_value($data, 'options');
        $theme_css = array_get_value($options, ColibriOptionsIds::GLOBAL_CSS, '');
        register_css("theme", $theme_css, 0);
        register_css("page", render_page_css(), 0);
    }

    $options = array();

    $pagePartialsIds = array_get_value($data, 'pages.0.partials', array());
    $partialsById = array_get_value($data, 'partials', array());
    foreach ($pagePartialsIds as $partial_type => $partial_id) {
        if (isset($partialsById[$partial_id])) {
            $part = $partialsById[$partial_id];
            if (isset($part['meta']) && $part['meta']) {
                $meta = $part['meta'];
                unset($meta['styleRefs']);
                $options = array_merge($options, $meta);
            }
        }
    }

    wp_localize_script("colibri", 'colibriData', $options);
}

add_action(
    'wp_enqueue_scripts', function () {
    add_builder_css();
    wp_add_inline_style('extend-builder-css', all_css());
}, PHP_INT_MAX
);

/**
 * adminpages.css only styles Colibri's own admin markup: .colibri-notice notices, the theme's .colibri-admin-page
 * and the "Edit in Colibri" button ( .edit-in-customizer-colibri ). It is loaded on the screens that show them:
 * the theme page ( Demo Sites and the other tabs, with the demo import notices ), the post editor ( the button )
 * and any screen that shows the notice printed after a demo import.
 *
 * @param string $hook_suffix The current admin page.
 *
 * @return bool
 */
function admin_pages_css_needed($hook_suffix)
{
    $needed = in_array($hook_suffix, array('post.php', 'post-new.php'), true)
        || 'appearance_page_' . get_template() . '-page-info' === $hook_suffix
        || 'site_imported_notice' === Regenerate::getGeneratorCallback();

    return (bool) apply_filters('colibri_page_builder/admin_pages_css', $needed, $hook_suffix);
}

add_action('admin_enqueue_scripts', function ($hook_suffix) {
    if (admin_pages_css_needed($hook_suffix)) {
        wp_enqueue_style( 'colibri_admin_pages_css', assetUrl('css/adminpages.css'), array(), version() );
    }
});
