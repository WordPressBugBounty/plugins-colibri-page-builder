<?php

namespace ExtendBuilder;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function wp_colibri_v1_duplicate_page($req)
{
    if (!colibri_user_can_customize()) {
        return new \WP_REST_Response(null, 401);
    }
    $post_id = is_numeric($req['postId']) ? intval($req['postId']) : null;
    $source  = $post_id ? get_post($post_id) : null;

    if (!$source) {
        return wp_json_encode(array(
            'error' => 'invalid_post_id'
        ));
    }

    // The copy includes the content, the password and all the meta of the source, and creates a post of the same type.
    $post_type = get_post_type_object($source->post_type);
    if (!$post_type || !current_user_can('edit_post', $post_id) || !current_user_can($post_type->cap->create_posts)) {
        return new \WP_REST_Response(null, 403);
    }

    $title = sanitize_post_field('post_title', $req['title'], 0, 'db');

    $new_post_id = colibri_duplicate_post_as_draft($post_id, $title);
    $post = get_post($new_post_id);
    $data = (new PageData($post->post_title, get_permalink($post), null, $post->ID))->toArray();
    return wp_json_encode($data);
}


add_action('rest_api_init', function () {
    register_rest_route('colibri/v1', '/pages/duplicate', array(
        'methods' => 'POST',
        'callback' => '\ExtendBuilder\wp_colibri_v1_duplicate_page',
        'permission_callback' => function () {
            return current_user_can('edit_theme_options');
        }
    ));
});
