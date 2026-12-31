<?php


namespace ColibriWP\PageBuilder\DemoImport;

use ColibriWP\PageBuilder\DemoImport\Hooks\ImportContentHook;
use ColibriWP\PageBuilder\DemoImport\Hooks\ImportCustomizerHook;
use ColibriWP\PageBuilder\DemoImport\Hooks\ImportImagesHook;
use ColibriWP\PageBuilder\DemoImport\Hooks\PreparationHook;
use ColibriWP\PageBuilder\DemoImport\Views\PageView;
use ColibriWP\PageBuilder\FrontPageRevertNotice;
use ColibriWP\PageBuilder\OCDI\Helpers;
use ColibriWP\PageBuilder\OCDI\OneClickDemoImport;
use ColibriWP\PageBuilder\PageBuilder;
use function ExtendBuilder\export_colibri_data;

class DemoImport {

    private static $instance;

    private $data_api = false;

    public function __construct() {
        PreparationHook::init();
        ImportContentHook::init();
        ImportCustomizerHook::init();
        ImportImagesHook::init();

        $this->data_api = new DataApi();

        $this->addAdminFilters();
        $this->addHomepageNoticeHooks();


        new PageView( $this );

    }

    public function addAdminFilters() {
        add_filter( 'extendthemes-ocdi/plugin_page_setup', '__return_false' );
        add_filter( 'extendthemes-ocdi/disable_pt_branding', '__return_true' );

        add_filter( 'extendthemes-ocdi/upload_file_path', function ( $path ) {
            $template = get_template();

            $newPath = "{$path}/{$template}-ocdi/";

            $newPath = wp_normalize_path( $newPath );
            $newPath = trailingslashit( $newPath );

            if ( ! is_dir( $newPath ) ) {
                if ( ! wp_mkdir_p( $newPath ) ) {
                    $newPath = $path;
                }
            }

            return $newPath;
        } );


        $after_import_builder_data = function () {
	        check_ajax_referer('extendthemes-ocdi-ajax-verification');
            if ( ! current_user_can( 'edit_theme_options' ) ) {
                wp_send_json_error( 'forbidden', 403 );
            }
            PageBuilder::raiseMemoryLimit();
            $debug  = defined( 'COLIBRI_SCRIPT_DEBUG' ) && COLIBRI_SCRIPT_DEBUG;
            $result = array(
                'data'    => array(
                    '_extendBuilderWPData'      => (object) apply_filters( 'extendbuilder_wp_data',
                        array(
                            'defaults' => array(
                                'debug'       => $debug,
                                'upgrade_url' => colibri_upgrade_url(),
                                'try_url'     => colibri_try_url(),
                                'rest_url'    => rest_url(),
                                'plugin_url'  => PageBuilder::instance()->rootURL(),
                                "shapes_url"  => get_template_directory_uri() . '/resources/images/header-shapes/',
                                'defaults'    => array()
                            )
                        ) ),
                    '_colibriAllPartialsExport' => export_colibri_data( array( "exclude_generated" => true ), true )
                ),
                'success' => true
            );

            wp_send_json( $result );
        };

        add_action( 'wp_ajax_colibri_page_builder_get_after_import_builder_data', $after_import_builder_data );
    }

    /**
     * The demo import changes Settings > Reading: the content step moves the current pages to the trash
     * ( ImportContentHook::beforeImport ), and WordPress resets the homepage settings when the homepage is trashed
     * ( _reset_front_page_settings_for_post ); the customizer step imports show_on_front / page_on_front /
     * page_for_posts from customizer.dat ( CustomizerImporter ); the after import step maps the page IDs to the
     * imported pages ( ImportContentHook::postProcessContent ). As for the builder's front page
     * ( PageBuilder::__createFrontPage ): the settings from before the import are saved, the admin gets the homepage
     * notice with Restore ( FrontPageRevertNotice ), and the import's own writes do not answer ( discard ) a notice
     * the admin has not answered yet. wp.org closure notice 2026-12-08, #19.
     */
    private function addHomepageNoticeHooks() {
        // Start of the import, before anything is imported or trashed ( ImportActions hooks the trashing on the same
        // action, at priority 10 ): runs once per import ( OCDI before_import_executed ). An unanswered backup is
        // kept as it is ( it holds the settings from before the first change ).
        add_action( 'extendthemes-ocdi/before_content_import_execution', array( FrontPageRevertNotice::class, 'backupReadingSettings' ), 0, 0 );

        // Each step of the import is an AJAX request ( content, possibly in several requests, customizer, after
        // import ): its Reading writes are the import's own. The flag is set before the OCDI handler ( priority 10 )
        // and is a static of this request only, so a step that fails cannot leave it set for later requests
        // ( nothing is stored ); endOwnChange runs when a handler returns instead of ending the request.
        foreach ( array( 'extendthemes_ocdi_import_demo_data', 'extendthemes_ocdi_import_customizer_data', 'extendthemes_ocdi_after_import_data' ) as $ajax_action ) {
            add_action( 'wp_ajax_' . $ajax_action, array( FrontPageRevertNotice::class, 'beginOwnChange' ), 0, 0 );
            add_action( 'wp_ajax_' . $ajax_action, array( FrontPageRevertNotice::class, 'endOwnChange' ), PHP_INT_MAX, 0 );
        }

        // End of the import: no notice when the Reading settings are the ones from before it.
        add_action( 'extendthemes-ocdi/after_all_import_execution', array( FrontPageRevertNotice::class, 'discardBackupIfUnchanged' ), PHP_INT_MAX, 0 );
    }

    public static function load() {
        static::$instance = new static();
    }

    public static function log_info( $message = '', $context = array() ) {
        static::log( 'info', $message, $context );
    }

    public static function log( $level = 'info', $message = '', $context = array() ) {
        $data = OneClickDemoImport::get_instance()->get_current_importer_data();

        $log_file = $data['log_file_path'];

        Helpers::append_to_file(
            sprintf( "[%s] - %s", strtoupper( $level ), $message ),
            $log_file,
            " Colibri Importer "
        );


    }

    public static function log_debug( $message = '', $context = array() ) {
        static::log( 'debug', $message, $context );
    }

    public static function log_error( $message = '', $context = array() ) {
        static::log( 'error', $message, $context );
    }

    public static function log_notice( $message = '', $context = array() ) {
        static::log( 'notice', $message, $context );
    }

    public static function log_warning( $message = '', $context = array() ) {
        static::log( 'warning', $message, $context );
    }

    public function getImporterFiles() {
        return $this->data_api->registerImportFiles();
    }


}
