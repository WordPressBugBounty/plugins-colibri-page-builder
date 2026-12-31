<?php

namespace ExtendBuilder;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function wp_colibri_v1_add_preset($req)
{
    if(!isset($req['value']) || empty($req['value']) || !$req['value']) {
       return new \WP_REST_Response(null, 400);
    }
    if(!colibri_user_can_customize()) {
        return new \WP_REST_Response(null, 401);
    }
    // The preset ( a reusable section ) is JSON data, read back only with json_decode(): it must decode to an
    // object / array and is stored re-encoded. <, >, & and \ are written as \u escapes ( the same JSON value ),
    // so the post content filters ( kses ) apply as for any post and leave the stored JSON unchanged.
    $value = is_string($req['value']) ? json_decode($req['value']) : null;
    if (!is_object($value) && !is_array($value)) {
        return new \WP_REST_Response(null, 400);
    }
    $value = wp_json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP);
    if (!is_string($value)) {
        return new \WP_REST_Response(null, 400);
    }
    $value = str_replace('\\\\', '\\u005c', $value);
    $args = array(
        //wp_slash is needed for keeping the double qoutes slashes
        //https://wordpress.stackexchange.com/questions/53336/wordpress-is-stripping-escape-backslashes-from-json-strings-in-post-meta
        'post_content' => wp_slash($value),
        'post_type' => 'preset',
    );

    $post_id = wp_insert_post($args);

    $post = get_post($post_id);

    $preset = json_decode($post->post_content, true);
    $preset['id'] = $post->ID;
    return wp_json_encode($preset);
}

function wp_colibri_v1_delete_preset($req) {
    if(!isset($req['postId']) || empty($req['postId']) || !$req['postId']) {
        return new \WP_REST_Response(null, 400);
    }
    if(!colibri_user_can_customize()) {
        return new \WP_REST_Response(null, 401);
    }
    $post_id = absint($req['postId']);

    // Only the builder's presets can be deleted here.
    $post_type = \get_post_type($post_id);
    if (!in_array($post_type, array('preset', custom_post_type_wp_name('preset')), true)) {
        return new \WP_REST_Response(null, 404);
    }
    // 'preset' is not a registered post type and delete_post is mapped only for registered ones: the presets are
    // the builder's ( Customizer ) data, deleted by users who can edit the theme options.
    $can_delete = post_type_exists($post_type) ? current_user_can('delete_post', $post_id) : current_user_can('edit_theme_options');
    if (!$can_delete) {
        return new \WP_REST_Response(null, 403);
    }

    $result = wp_delete_post($post_id);
    if($result) {
	    return  new \WP_REST_Response(null, 204);
    } else {
        return array(
            'success' => false,
        );
    }
}


add_action('rest_api_init', function () {
    register_rest_route('colibri/v1', '/presets', array(
        'methods' => 'POST',
        'callback' => '\ExtendBuilder\wp_colibri_v1_add_preset',
        'permission_callback' => function () {
            return current_user_can( 'edit_theme_options' );
        }
    ));
    register_rest_route('colibri/v1', '/presets/delete', array(
        'methods' => 'POST',
        'callback' => '\ExtendBuilder\wp_colibri_v1_delete_preset',
        'permission_callback' => function () {
            return current_user_can( 'edit_theme_options' );
        }
    ));
});


