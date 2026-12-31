<?php


namespace ColibriWP\PageBuilder\DemoImport\Hooks;

use ColibriWP\PageBuilder\DemoImport\DemoImport;
use ExtendBuilder\ThemeDataAccess;
use function ExtendBuilder\set_theme_path;

class ImportCustomizerHook extends ImportHook {

	function transientKey() {
		return 'customizer';
	}

	public function run() {
		// active_plugins is not imported from customizer.dat (see CustomizerImporter): the demo plugins are
		// installed and activated by PreparationHook, so nothing is hooked on the active_plugins update here.
	}

	public function afterImport( $data ) {
        ThemeDataAccess::getInstance()->moveFromOptionToFile();

       	$default_partials = \ExtendBuilder\get_theme_data( 'defaults.partials', false, array() );
		$colibri_posts_map    = $this->getGlobalTransient( 'colibri_posts_map', array() );

		foreach ( $default_partials as $area => $data ) {
			foreach ( $data as $partial => $id ) {
				if ( isset( $colibri_posts_map[ $id ] ) ) {
					$default_partials[ $area ][ $partial ] = $colibri_posts_map[ $id ];
				}
			}
		}
		set_theme_path( 'defaults.partials', $default_partials );
	}

}
