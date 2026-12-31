<?php
namespace ExtendBuilder;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Api
{

    public static $name       = "extend_builder";
    public static $end_points = array();

    /**
     * The only actions the builder may call through this endpoint ("endpoint/method"). The separate
     * Colibri PRO plugin adds the actions of its header / footer management.
     */
    public static $allowed_actions = array(
        'partials/import_images',
        'partials/index',
        'partials/all',
        'partials/update',
        'post/autoDraftDelete',
    );
    public static function addEndPoint($name, $api)
    {
        Api::$end_points[$name] = $api;
    }

    public function __construct()
    {
        $this->extendBuilderApi();
    }

    public function apiCall()
    {


        if (!colibri_user_can_customize()) {
            wp_send_json_error('unauthenticated');
            wp_die();
        }

	    check_ajax_referer( 'extend_builder_api_nonce' );

        // The builder's partials / data calls: more memory for this request only ( see PageBuilder::raiseMemoryLimit() ).
        wp_raise_memory_limit( 'colibri_page_builder' );
        //phpcs:ignore  	WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON envelope; decoded and validated below, each field is sanitized by the endpoint method.
        $options = isset($_REQUEST['api']) && is_string($_REQUEST['api']) ? wp_unslash($_REQUEST['api']) : "{}";

        $options = json_decode($options, true);
        if (!is_array($options)) {
            wp_send_json_error('invalid_request', 400);
        }

        $data    = isset($options['data']) ? $options['data'] : false;
        $slug    = isset($options['action']) && is_string($options['action']) ? $options['action'] : '';

        // Dispatch only to the known endpoint methods.
        if (!in_array($slug, self::$allowed_actions, true)) {
            wp_send_json_error('unknown_action', 400);
        }

        list($endpoint, $method) = explode("/", $slug);
        if (isset(Api::$end_points[$endpoint]) && method_exists(Api::$end_points[$endpoint], $method)) {
            call_user_func_array(array(Api::$end_points[$endpoint], $method), array($data));
        }

        wp_die();
    }

    public function extendBuilderApi()
    {
        add_action('wp_ajax_' . self::$name, function () {
            $this->apiCall();
        });
    }

}

new Api();
