<?php

namespace ExtendBuilder;

use ColibriWP\PageBuilder\GoogleFontsLocalLoader;
use ColibriWP\PageBuilder\LocalGoogleFonts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_filter('extend_builder/google_fonts', function ($fonts) {
	$page_fonts = array();
	$data = get_current_data();

	foreach ($data['partials'] as $partial_type => $partial) {
		$partial_fonts = array_get_value($partial, 'meta.fonts.google');
		if ($partial_fonts) {
			$page_fonts = array_merge_recursive($page_fonts, $partial_fonts);
		}
	}

	//global fonts//
	$theme_fonts = array_get_value($data, 'options.theme.fonts.google');
    $fonts = array_merge_recursive($page_fonts, $theme_fonts);

    return $fonts;
});


function enqueue_google_fonts()
{
    
    $fonts = array();
    //phpcs:ignore 	WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
    $fonts = apply_filters("extend_builder/google_fonts", $fonts);

    if (!count($fonts)) {
        return;
    }

    $fontQuery = array();
    foreach ($fonts as $family => $font) {
        $fontQuery[] = $family . ":" . implode(',', $font['weights']);
    }


	$data = get_current_data();
	$local_fonts = LocalGoogleFonts::getInstance();
	// "Load fonts from Google" ( opt-in, off by default ): only then do visitors' browsers request Google Fonts.
	// The older "Serve Google Fonts locally" value is not read: local is the default for every site.
	$from_google = $local_fonts->loadsFromGoogle($data);

	if (is_customize_preview()) {
		// The Customizer preview follows the same choice: the loader serves the fonts from the site.
		$mode = $from_google ? 'google' : 'legacy';
	} else {
		$mode = $local_fonts->frontendMode($fonts, $from_google);
	}

	if ($mode === 'core' || $mode === 'none') {
		// 'core': LocalGoogleFonts prints the @font-face rules of the local files with wp_print_font_faces().
		// 'none': the fonts could not be copied; the page uses the fallback fonts of its font-family ( never Google ).
		return;
	}

	if ($mode === 'google') {

		$query_args = array(
			'family' => urlencode(implode('|', $fontQuery)),
			'subset' => urlencode('latin,latin-ext'),
			'display'=> 'swap'
		);


		$fontsURL = add_query_arg($query_args, 'https://fonts.googleapis.com/css');
		// phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- remote Google Fonts URL, a ?ver= has no effect on it.
		wp_enqueue_style(prefix() . '-fonts', $fontsURL, array(), null);
	} else {
		$fontsQueryString = implode('|', $fontQuery);
		GoogleFontsLocalLoader::enqueuLocalGoogleFonts( $fontsQueryString );
	}

}

add_action('wp_enqueue_scripts', '\ExtendBuilder\enqueue_google_fonts');
