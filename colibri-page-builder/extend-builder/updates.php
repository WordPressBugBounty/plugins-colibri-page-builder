<?php

namespace ExtendBuilder;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function colibri_get_available_updates()
{

    $needs_update = array();

    $themes = get_theme_updates();

    $current_theme = get_template();
    $our_theme = 'colibri-wp';
    if ($themes && isset($themes[$our_theme]) && $our_theme === $current_theme) {
        $theme = $themes[$our_theme];

        $current_version = $theme->get('Version');
        if (version_compare($current_version, $theme->update['new_version'], "<")) {
            if (strtolower($current_version) !== "@@buildnumber@@") {
                $needs_update['themes'] = array(
                    array(
                        "version" => $theme->update['new_version'],
                        "name" => $theme->get("Name"),
                    ),
                );
            }
        }
    }

    $our_plugins = ['colibri-page-builder-pro', 'colibri-page-builder'];
    $plugins = get_plugin_updates();
    if ($plugins) {
        foreach ($plugins as $file => $plugin) {
            $current_version = $plugin->Version;
            if (version_compare($current_version, $plugin->update->new_version, "<")) {
                if (strtolower($current_version) !== "@@buildnumber@@") {
                    if (in_array($plugin->TextDomain, $our_plugins)) {
                        $needs_update['plugins'] = array(
                            array(
                                "version" => $plugin->update->new_version,
                                "name" => $plugin->Name,
                            ),
                        );
                    }
                }
            }
        }
    }


    return $needs_update;
}

function colibri_get_updates_msg()
{
    $updates = colibri_get_available_updates();

    $msg = "";

    if (isset($updates['themes'])) {
        for ($i = 0; $i < count($updates['themes']); $i++) {
            $update = $updates['themes'][$i];
            $msg .= "<h1>New version (" . esc_html($update['version']) . ") available for " . esc_html($update['name']) . "</h1>";
        }
    }

    if (isset($updates['plugins'])) {
        for ($i = 0; $i < count($updates['plugins']); $i++) {
            $update = $updates['plugins'][$i];
            $msg .= "<h1>New version (" . esc_html($update['version']) . ") available for " . esc_html($update['name']) . "</h1>";
        }
    }

    if ($msg) {
        $msg .= '<h2>Please update to the latest versions before editing in Customizer.</h2>';
        $msg .= '<br/>';
        $msg .= '<a href="' . esc_url(get_admin_url(null,
                "update-core.php")) . '" class="button button-orange">Go to updates</a> ';
    }

    return $msg;
}

function colibri_get_dashboard_updates_msg()
{
    $updates = colibri_get_available_updates();

    $msg = "";

    if (isset($updates['themes'])) {
        for ($i = 0; $i < count($updates['themes']); $i++) {
            $update = $updates['themes'][$i];
            $msg .= "<p>New version (" . esc_html($update['version']) . ") available for " . esc_html($update['name']) . "</p>";
        }
    }

    if (isset($updates['plugins'])) {
        for ($i = 0; $i < count($updates['plugins']); $i++) {
            $update = $updates['plugins'][$i];
            $msg .= "<p>New version (" . esc_html($update['version']) . ") available for " . esc_html($update['name']) . "</p>";
        }
    }

    if ($msg) {
        $msg .= '<p>Please update to the latest versions before editing in Customizer.</p>';
        $msg .= '<br/>';
        $msg .= '<a href="' . esc_url(get_admin_url(null,
                "update-core.php")) . '" class="button button-primary">Go to updates</a> ';
    }

    return $msg;
}

$colibri_page_builder_current_theme = wp_get_theme();
$colibri_page_builder_is_colibri_wp = ($colibri_page_builder_current_theme->template == "colibri-wp");

if ($colibri_page_builder_current_theme && $colibri_page_builder_is_colibri_wp) {
    add_action('customize_controls_print_footer_scripts', function () {
        ?>
        <script type="text/javascript">
            CP_Customizer.addModule(function () {
                CP_Customizer.bind(CP_Customizer.events.PREVIEW_LOADED, function () {
                    var updates_msg = <?php echo wp_json_encode(colibri_get_updates_msg()); ?>;
                    if (updates_msg) {
                        CP_Customizer.popUpInfo('Updates available',
                            '<div class="pro-popup-preview-container">' +
                            updates_msg +
                            '</div>'
                        );
                    }
                    ;
                });
            });
        </script>
        <?php
    }, 11);
}


add_action('wp_dashboard_setup', 'ExtendBuilder\my_custom_dashboard_widgets');

function my_custom_dashboard_widgets()
{
    global $wp_meta_boxes;
    $dashboard_updates_msg = colibri_get_dashboard_updates_msg();
    if ($dashboard_updates_msg) {
        wp_add_dashboard_widget('colibri_updates_notice', 'Colibri Updates', 'ExtendBuilder\colibri_updates_notice');
    }
}


function colibri_updates_notice()
{
    //phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML built in colibri_get_dashboard_updates_msg(), its values escaped there.
    echo colibri_get_dashboard_updates_msg();
}
