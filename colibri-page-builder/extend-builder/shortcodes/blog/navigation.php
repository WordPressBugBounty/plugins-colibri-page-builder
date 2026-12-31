<?php

namespace ExtendBuilder;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function catch_action_output($name, $validator){
    add_action("colibri_layout_wrapper_output_$name", function($content) use ($validator){
        if ($validator($content)) {
          return $content;
        }
        return "";
    });
}

catch_action_output('navigation_container', function($content) {
    $outputs = get_shortcodes_output();
    $shortcodes = ['colibri_archive_pagination', 'colibri_archive_nav_button', 'colibri_post_nav_button'];
    $should_output = false;
    foreach ($shortcodes as $shortcode) {
        if (!$should_output && is_array($outputs) && array_get_value($outputs, $shortcode, false)) {
            $should_output = true;
        }
    }
    return $should_output;
});

function get_nav_direction_wp_name( $type ) {
	return $type == "next" ? $type : "previous";
}

add_shortcode( 'colibri_post_nav_button',
	'\ExtendBuilder\colibri_post_nav_button' );


function colibri_post_nav_button( $attrs = array() ) {
	ob_start();
	$atts = shortcode_atts(
		array(
			'type'      => 'next',
			'next_post' => __('Next post:','colibri-page-builder'),
			'prev_post' => __('Previous post:','colibri-page-builder'),
		),
		$attrs
	);
	single_post_nav_button( $atts );

	return ob_get_clean();
}

/**
 * Prints the link to the previous / next post. The link is built here, not with get_{previous|next}_post_link(), so
 * that the post title is escaped for each place it goes: esc_attr() in the title attribute, wp_kses_post() in the
 * text, esc_url() for the permalink. $meta is the label, already escaped ( colibri_esc_html_preserve_spaces() ).
 * The core {previous|next}_post_link filter still runs on the link, and the whole markup goes through
 * wp_kses_post() when it is printed.
 * wp.org review 2026-12-21, Proper escaping of outputs ( navigation.php ).
 */
function print_navigation_button( $type, $meta ) {
	$direction_wp_name = get_nav_direction_wp_name( $type );
	$is_previous       = 'previous' === $direction_wp_name;
	$post              = get_adjacent_post( false, '', $is_previous, 'category' );

	// Only add markup if there's somewhere to navigate to.
	if ( ! $post ) {
		return;
	}

	$title = $post->post_title;
	if ( '' === $title ) {
		$title = $is_previous ? __( 'Previous Post', 'colibri-page-builder' ) : __( 'Next Post', 'colibri-page-builder' );
	}
	/** This filter is documented in wp-includes/post-template.php */
	$title = apply_filters( 'the_title', $title, $post->ID );

	$link = '<a href="' . esc_url( get_permalink( $post ) ) . '" rel="' . ( $is_previous ? 'prev' : 'next' ) . '">'
	        . '<span class="meta-nav" aria-hidden="true">' . $meta . '</span> '
	        . '<span class="post-title" title="' . esc_attr( wp_strip_all_tags( $title ) ) . '">' . wp_kses_post( $title ) . '</span>'
	        . '</a>';

	$format = '<div class="nav-' . $direction_wp_name . '">%link</div>';
	$output = str_replace( '%link', $link, $format );

	/** This filter is documented in wp-includes/link-template.php */
	$output = apply_filters( "{$direction_wp_name}_post_link", $output, $format, $link, $post, $direction_wp_name );

	$navigation = _navigation_markup( $output, 'post-navigation', __( 'Post navigation', 'colibri-page-builder' ) );

	echo wp_kses_post( $navigation );
}

function single_post_nav_button( $atts = array() ) {
	$type = $atts['type'];
	$meta = colibri_esc_html_preserve_spaces( $atts["{$type}_post"] );
	if ( is_customize_preview() ) {
		$nav_class = $type == "next" ? "nav-next" : "nav-previous";
		$nav_rel   = "{$type}";
		?>
        <nav class="navigation post-navigation" role="navigation">
            <div class="<?php echo esc_attr( $nav_class); ?>">
                <a href="" rel="<?php echo esc_attr($nav_rel); ?>">
                    <span class="meta-nav" aria-hidden="true"><?php
                        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                        echo $meta
                        ?></span>
                    <span class="post-title" title="Test post">Test post</span>
                </a>
            </div>
        </nav>
		<?php
	} else {
		print_navigation_button( $type, $meta );
	}
}

add_shortcode( 'colibri_archive_pagination',
	'\ExtendBuilder\colibri_archive_pagination' );


function colibri_archive_pagination() {
  	$content = render_pagination( '\ExtendBuilder\numbers_pagination' );
	return $content;
}

add_shortcode( 'colibri_archive_nav_button',
	'\ExtendBuilder\colibri_archive_nav_button' );


function colibri_archive_nav_button( $attrs = array() ) {
	$atts = shortcode_atts(
		array(
			'type'       => 'next',
			'next_label' => '',
			'prev_label' => ''
		),
		$attrs
	);
  $content = render_pagination( '\ExtendBuilder\button_pagination', $atts );
	return $content;
}

function numbers_pagination( $args, $atts ) {
	$links = paginate_links( $args );
	$empty
	       = '<span class="page-numbers current">1</span> <a class="page-numbers">2</a>';
	$nav_links = ( is_customize_preview() ? $empty : $links );

	if ($nav_links) {
      $template
          = '<div class="navigation" role="navigation">
            <h2 class="screen-reader-text">' . esc_html($args["screen_reader_text"]) . '</h2>
            <div class="nav-links"><div class="numbers-navigation">'
          . $nav_links . '</div></div>
            </div>';

      // The links are the HTML of paginate_links(), escaped here as the rest of the template.
      echo wp_kses_post( $template );
  }
}

function button_pagination( $args, $atts )
{
    $type = $atts['type'];
    $nav_direction = get_nav_direction_wp_name($type);
    $label = $atts["{$type}_label"];
    $fct_name = "get_{$nav_direction}_posts_link";
    $link = is_customize_preview()
        ? '<a>' . esc_html( $label ) . '</a>'
        : call_user_func($fct_name, '<span>' . esc_html( $label ). '</span>' );
    if ($link) {
        ?>
      <div class="navigation" role="navigation">
        <h2 class="screen-reader-text"><?php echo esc_html($args['screen_reader_text']); ?></h2>
        <div class="nav-links">
          <div class="<?php echo esc_attr($type) ?>-navigation"><?php echo wp_kses_post( $link ); ?></div>
        </div>
      </div>
        <?php
    }
}


function render_pagination(
	$pagination_type,
	$atts = array(),
	$args = array()
) {
	$args = wp_parse_args( $args, array(
		'before_page_number' => '<span class="meta-nav screen-reader-text">'
		                        . esc_html__( 'Page', 'colibri-page-builder' )
		                        . ' </span>',
		'prev_text'          => '',
		'next_text'          => '',
		'prev_next'          => false,
		'screen_reader_text' => __( 'Posts navigation',
			'colibri-page-builder' ),
	) );

	if ( is_customize_preview() ) {
		global $wp_query, $paged;

		if ( isset($wp_query->query['paged']) && $wp_query->query['paged'] ) {
			$paged = $wp_query->query['paged'];
		}
	}


  	ob_start();
	call_user_func( $pagination_type, $args, $atts );
  	return ob_get_clean();
}


