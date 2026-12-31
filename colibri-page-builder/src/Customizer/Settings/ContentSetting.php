<?php

namespace ColibriWP\PageBuilder\Customizer\Settings;

use ColibriWP\PageBuilder\Utils\Utils;
use function ExtendBuilder\maybe_inflate_values;
use function ExtendBuilder\maybe_normalize_old_format;

class ContentSetting extends \ColibriWP\PageBuilder\Customizer\BaseSetting
{

    private function decodeValue($value)
    {
        if (is_string($value)) {
            $to_decode     = Utils::inflate($value);
            $data = json_decode($to_decode, true);
        } else {
            $data = $value;
        }

        return maybe_inflate_values($data);
    }

    public function update($value)
    {
        // Every field is sanitized by type before it is saved, as for partials/update ( extend-builder/data-sanitize.php:
        // the CSS rebuilt by the allowlist filter of css-filter.php, the HTML through the builder's kses list... ).
        $data = \ExtendBuilder\colibri_sanitize_builder_data($this->decodeValue($value));

        do_action('colibri_page_builder/content_setting_update', $data);

        parent::update(array());
    }

    public function value()
    {
        if ($this->is_previewed) {
            $value = $this->post_value(null);
            $new_format_value = maybe_normalize_old_format($value);
            if ($new_format_value) {
                return $new_format_value;
            } else {
                return $value;
            }
        } else {
            return "[]";
        }
    }
}
