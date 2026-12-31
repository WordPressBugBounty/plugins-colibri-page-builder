<?php
/* 
 *	Plugin Name: Colibri Page Builder 
 *  Plugin URI: https://colibriwp.com/
 *  Author: ExtendThemes
 *  Description: Colibri Page Builder adds drag and drop page builder functionality to the ColibriWP theme.
 *
 * License: GPLv3 or later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.en.html
 * Version: 1.0.432
 * Requires PHP: 7.0
 * Text Domain: colibri-page-builder
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$colibri_page_builder_supported_themes = array('colibri-wp', 'colibri', 'teluro', 'one-page-express', 'brite', 'althea-wp', 'hugo-wp', 'hillstar', "linnet", "peregrine", 'digitala', "skylink", "silverstorm", "synclet", "ecliptica");

if (!in_array(get_option('template'), $colibri_page_builder_supported_themes)) {
	return;
} else {
	$colibri_page_builder_is_customize_page = (is_admin() && isset($GLOBALS['pagenow']) && 'customize.php' === $GLOBALS['pagenow']);
	$colibri_page_builder_theme = get_template();
    //phpcs:ignore 	WordPress.Security.NonceVerification.Recommended
	if (isset($_GET['theme']) && $_GET['theme'] != get_stylesheet()) {
        //phpcs:ignore  	WordPress.Security.ValidatedSanitizedInput.MissingUnslash, 	WordPress.Security.NonceVerification.Recommended
		$colibri_page_builder_theme = sanitize_text_field($_GET['theme']);
	}

	//if is theme preview
	if ($colibri_page_builder_is_customize_page && !in_array($colibri_page_builder_theme, $colibri_page_builder_supported_themes)) {
		return;
	}
}
$colibri_page_builder_current_file = basename(__FILE__);
//is free
$colibri_page_builder_is_free = $colibri_page_builder_current_file === 'colibri-page-builder.php';
if ($colibri_page_builder_is_free) {
	$colibri_page_builder_pro_is_active = false;

    add_action('shutdown', function () {
        if (!is_admin() || get_option('colibri_page_builder_activation_time')) {
            return;
        }
        $time = get_option(\ColibriWP\PageBuilder\Notify\NotificationsManager::INITIALIZATION_NOTIFICATIONS_OPTION, time());
        update_option('colibri_page_builder_activation_time', $time);
    });

	$colibri_page_builder_active_plugins = get_option('active_plugins');
	foreach ($colibri_page_builder_active_plugins as $colibri_page_builder_active_plugin) {
		if (strpos($colibri_page_builder_active_plugin, 'colibri-page-builder-pro') !== false) {
			$colibri_page_builder_pro_is_active = true;
		}
	}
}

//checks on free if the pro plugin is active
if (class_exists('\ColibriWP\PageBuilder\PageBuilder') || $colibri_page_builder_is_free && $colibri_page_builder_pro_is_active) {
	return;
}

// Make sure that the companion is not already active from another theme
if (!defined("COLIBRI_PAGE_BUILDER_AUTOLOAD")) {
	require_once __DIR__ . "/vendor/autoload.php";
	define("COLIBRI_PAGE_BUILDER_AUTOLOAD", true);
}

if (!defined("COLIBRI_PAGE_BUILDER_VERSION")) {
	define("COLIBRI_PAGE_BUILDER_VERSION", "1.0.432");
}

\ColibriWP\PageBuilder\PageBuilder::load(__FILE__);
\ColibriWP\PageBuilder\GoogleFontsLocalLoader::registerFontResolver();
\ColibriWP\PageBuilder\LocalGoogleFonts::register();
add_filter('colibri_page_builder/installed', '__return_true');


require_once 'extend-builder/extend-builder.php';
require_once 'recommendations/wpmu.php';

if (!function_exists('colibriwp_check_builder_activation_source')) {
    function colibriwp_check_builder_activation_source()
    {
        // How the builder was first activated, per theme: the plugin's option, an array theme => source.
        // Older versions stored it as "{$theme}_start-source" ( where the Colibri themes still write it when they
        // activate the builder ): read once from there, so the existing value is kept.
        $theme   = get_template();
        $sources = get_option('colibri_page_builder_start_source', array());
        $sources = is_array($sources) ? $sources : array();

        if (empty($sources[$theme])) {
            $legacy_source   = get_option("{$theme}_start-source");
            $sources[$theme] = $legacy_source ? $legacy_source : 'manual';
            update_option('colibri_page_builder_start_source', $sources);
        }
    }

    add_action('colibri_page_builder/activated', 'colibriwp_check_builder_activation_source');
}
