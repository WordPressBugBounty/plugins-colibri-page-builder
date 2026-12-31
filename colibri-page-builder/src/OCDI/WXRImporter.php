<?php
/**
 * WXR importer class used in the One Click Demo Import plugin.
 * Needed to extend the WXR_Importer class to get/set the importer protected variables,
 * for use in the multiple AJAX calls.
 *
 * @package ocdi
 */

namespace ColibriWP\PageBuilder\OCDI;

class WXRImporter extends \ProteusThemes\WPContentImporter2\WXRImporter {
    /**
     * Constructor method.
     *
     * @param array $options Importer options.
     */
    public function __construct( $options = array() ) {
        parent::__construct( $options );

        // Set current user to $mapping variable.
        // Fixes the [WARNING] Could not find the author for ... log warning messages.
        $current_user_obj                                            = wp_get_current_user();
        $this->mapping['user_slug'][ $current_user_obj->user_login ] = $current_user_obj->ID;

        // WooCommerce product attributes registration.
        if ( class_exists( 'WooCommerce' ) ) {
            add_filter( 'wxr_importer.pre_process.term', array(
                $this,
                'woocommerce_product_attributes_registration'
            ), 10, 1 );
        }

        // Meta values that would be unserialized into objects are not imported (see meta_value_has_object()).
        add_filter( 'wxr_importer.pre_process.post_meta', array( $this, 'skip_meta_with_object' ), 10, 1 );
        add_filter( 'wxr_importer.pre_process.term_meta', array( $this, 'skip_meta_with_object' ), 10, 1 );
        add_filter( 'wxr_importer.pre_process.comment', array( $this, 'skip_comment_meta_with_object' ), 10, 1 );
    }

    /**
     * Whether a meta value of the import file is a serialized value that holds an object.
     *
     * The importer library passes every post, term and comment meta value through maybe_unserialize(),
     * which instantiates any class (PHP object injection through a crafted import file). Unserializing
     * with allowed_classes => false is not enough either: the resulting __PHP_Incomplete_Class is
     * serialized back under the original class name when the meta is stored, and instantiated on the
     * next read. So such values are not imported at all.
     *
     * In serialized data an object ("O:", "C:", or an enum "E:") can only start a value: at the start
     * of the data or right after the ";" that ends an array key or a property name. A string that
     * merely contains such text is also matched, which only makes the check stricter.
     *
     * @param mixed $value Meta value as read from the import file.
     *
     * @return bool
     */
    public static function meta_value_has_object( $value ) {
        return is_string( $value ) && is_serialized( $value )
               && (bool) preg_match( '/(?:^|;)\s*[OCE]:\+?\d+:"/i', trim( $value ) );
    }

    /**
     * Pre-process filter for post and term meta: an item whose value holds an object is skipped.
     * The key is emptied instead of returning an empty item, because for post meta the library stops
     * processing the remaining meta of the post on an empty item; both loops skip an empty key.
     *
     * @param array $meta_item Meta item (key, value).
     *
     * @return array
     */
    public function skip_meta_with_object( $meta_item ) {
        if ( is_array( $meta_item ) && isset( $meta_item['value'] ) && self::meta_value_has_object( $meta_item['value'] ) ) {
            $meta_item['key'] = '';
        }

        return $meta_item;
    }

    /**
     * Pre-process filter for comments: drops the comment meta items whose value holds an object.
     *
     * @param array $comment Comment data, including its "commentmeta" items.
     *
     * @return array
     */
    public function skip_comment_meta_with_object( $comment ) {
        if ( is_array( $comment ) && ! empty( $comment['commentmeta'] ) && is_array( $comment['commentmeta'] ) ) {
            foreach ( $comment['commentmeta'] as $index => $meta_item ) {
                if ( is_array( $meta_item ) && isset( $meta_item['value'] ) && self::meta_value_has_object( $meta_item['value'] ) ) {
                    unset( $comment['commentmeta'][ $index ] );
                }
            }
        }

        return $comment;
    }

    /**
     * Get all protected variables from the WXR_Importer needed for continuing the import.
     */
    public function get_importer_data() {
        return array(
            'mapping'            => $this->mapping,
            'requires_remapping' => $this->requires_remapping,
            'exists'             => $this->exists,
            'user_slug_override' => $this->user_slug_override,
            'url_remap'          => $this->url_remap,
            'featured_images'    => $this->featured_images,
        );
    }

    /**
     * Sets all protected variables from the WXR_Importer needed for continuing the import.
     *
     * @param array $data with set variables.
     */
    public function set_importer_data( $data ) {
        $this->mapping            = empty( $data['mapping'] ) ? array() : $data['mapping'];
        $this->requires_remapping = empty( $data['requires_remapping'] ) ? array() : $data['requires_remapping'];
        $this->exists             = empty( $data['exists'] ) ? array() : $data['exists'];
        $this->user_slug_override = empty( $data['user_slug_override'] ) ? array() : $data['user_slug_override'];
        $this->url_remap          = empty( $data['url_remap'] ) ? array() : $data['url_remap'];
        $this->featured_images    = empty( $data['featured_images'] ) ? array() : $data['featured_images'];
    }

    /**
     * Hook into the pre-process term filter of the content import and register the
     * custom WooCommerce product attributes, so that the terms can then be imported normally.
     *
     * This should probably be removed once the WP importer 2.0 support is added in WooCommerce.
     *
     * Fixes: [WARNING] Failed to import pa_size L warnings in content import.
     * Code from: woocommerce/includes/admin/class-wc-admin-importers.php (ver 2.6.9).
     *
     * Github issue: https://github.com/proteusthemes/one-click-demo-import/issues/71
     *
     * @param array $date The term data to import.
     *
     * @return array       The unchanged term data.
     */
    public function woocommerce_product_attributes_registration( $data ) {
        global $wpdb;

        if ( strstr( $data['taxonomy'], 'pa_' ) ) {
            if ( ! taxonomy_exists( $data['taxonomy'] ) ) {
                $attribute_name = wc_sanitize_taxonomy_name( str_replace( 'pa_', '', $data['taxonomy'] ) );

                // Create the taxonomy
                if ( ! in_array( $attribute_name, wc_get_attribute_taxonomies() ) ) {
                    $attribute = array(
                        'attribute_label'   => $attribute_name,
                        'attribute_name'    => $attribute_name,
                        'attribute_type'    => 'select',
                        'attribute_orderby' => 'menu_order',
                        'attribute_public'  => 0
                    );
                    //phpcs:ignore 	WordPress.DB.DirectDatabaseQuery.DirectQuery
                    $wpdb->insert( $wpdb->prefix . 'woocommerce_attribute_taxonomies', $attribute );
                    delete_transient( 'wc_attribute_taxonomies' );
                }

                // Register the taxonomy now so that the import works!
                register_taxonomy(
                    $data['taxonomy'],
                    //phpcs:ignore 	WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
                    apply_filters( 'woocommerce_taxonomy_objects_' . $data['taxonomy'], array( 'product' ) ),
                    //phpcs:ignore 	WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
                    apply_filters( 'woocommerce_taxonomy_args_' . $data['taxonomy'], array(
                        'hierarchical' => true,
                        'show_ui'      => false,
                        'query_var'    => true,
                        'rewrite'      => false,
                    ) )
                );
            }
        }

        return $data;
    }
}
