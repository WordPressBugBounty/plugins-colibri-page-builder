<?php

namespace ExtendBuilder;

use ColibriWP\PageBuilder\Utils\Utils;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The builder's partials actions used by the free editor: the list of headers / footers, saving, the
 * images of inserted sections and the export of the internal build. Creating and deleting headers /
 * footers and setting their defaults from the editor are part of the separate Colibri PRO plugin. The
 * assignment and the defaults chosen in the free editor are saved with the page ( save.php:
 * assign_partials(), save_theme_data() ).
 */
class PartialsApi
{
    /**
     * Reads one field of the decoded request data.
     */
    protected static function field($data, $key, $default = null)
    {
        return (is_array($data) && isset($data[$key])) ? $data[$key] : $default;
    }

    // TODO: move from partials//
    public function import_images($data)
    {
        // The images become Media Library attachments: the right to upload files, besides the builder's
        // edit_theme_options checked by the API ( api.php ).
        if (!current_user_can('upload_files')) {
            wp_send_json_error('upload_files', 403);
        }

        $urls = self::field($data, 'urls', array());
        $result = array();
        foreach ((array) $urls as $url) {
            $url = is_string($url) ? esc_url_raw($url, array('http', 'https')) : '';
            if ($url) {
                $result[] = import_colibri_image($url);
            }
        }

        // A JSON response ( application/json ); wp_send_json() ends the request.
        wp_send_json($result);
    }

    public function index($data)
    {
        \ExtendBuilder\log("Api::list_templates -> data = " . json_encode($data));

        $type = self::field($data, 'type', array());
        $type = is_array($type) ? array_map('sanitize_key', array_filter($type, 'is_string')) : sanitize_key((string) $type);
        $templates = get_partials_of_type($type);
        // Copyright texts kept only in the saved HTML ( data/copyright-template.php ).
        foreach ($templates as $index => $template) {
            if (isset($template['data'])) {
                $templates[$index]['data'] = copyright_fill_partial_templates($template['data']);
            }
        }

        // A JSON response ( application/json ); wp_send_json() ends the request.
        wp_send_json($templates);
    }

    public function all($options = array())
    {
        $options = array(
            'exclude_generated' => (bool) self::field($options, 'exclude_generated', false),
        );
        // The export is a "base64colibri" + base64 string ( json_archive(): only A-Z a-z 0-9 + = - ), which
        // esc_html() leaves unchanged; the editor reads the response as text.
        echo esc_html(export_colibri_data($options, true));
    }

    public function update($data)
    {
        if (!is_string($data)) {
            wp_send_json_error('invalid_data', 400);
        }

        $data = json_decode(Utils::inflate($data), true);
        if (!is_array($data)) {
            wp_send_json_error('invalid_data', 400);
        }

        // Every field is sanitized by type before anything is saved; the CSS is rebuilt by the allowlist filter
        // ( data-sanitize.php, css-filter.php ).
        $data = colibri_sanitize_builder_data($data);

        save_options_and_partials_html($data);
        Regenerate::end();
        return;
    }

}


Api::addEndPoint("partials", new PartialsApi());
