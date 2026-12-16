<?php
/**
 * Per-page/post SEO fields — Meta Title, Meta Description, Keywords.
 * Core Meta Boxes API only, no SEO plugin. Gated behind the "SEO Meta
 * Fields" module (Weavit → Modules) — a site switching to Yoast, RankMath,
 * or another SEO plugin should turn this off rather than have two plugins
 * fighting over the same <title>/meta tags. register_post_meta() stays
 * registered either way so no data is lost if it's re-enabled later; only
 * the editor tab and the <head> output are gated.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function bootg_seo_post_types() {
	return array( 'page', 'post', 'service', 'integration', 'guide', 'testimonial', 'team_member' );
}

add_action( 'init', function () {
	foreach ( bootg_seo_post_types() as $post_type ) {
		foreach ( array( 'meta_title', 'meta_description', 'meta_keywords' ) as $key ) {
			register_post_meta( $post_type, $key, array(
				'single'            => true,
				'type'              => 'string',
				'show_in_rest'      => true,
				'sanitize_callback' => 'sanitize_text_field',
				'auth_callback'     => function () {
					return current_user_can( 'edit_posts' );
				},
			) );
		}
	}
} );

add_action( 'init', function () {
	foreach ( bootg_seo_post_types() as $post_type ) {
		register_post_meta( $post_type, 'seo_noindex', array(
			'single'            => true,
			'type'              => 'boolean',
			'show_in_rest'      => true,
			'sanitize_callback' => 'rest_sanitize_boolean',
			'auth_callback'     => function () {
				return current_user_can( 'edit_posts' );
			},
		) );
	}
} );

// Contributes an "SEO" tab to the Weavit sidebar panel (inc/editor-panel.php)
// instead of its own classic meta box — same register_post_meta() fields above.
add_filter( 'weavit_editor_panel_tabs', function ( $tabs, $post_type ) {
	if ( ! bootg_module_enabled( 'seo-meta' ) || ! in_array( $post_type, bootg_seo_post_types(), true ) ) {
		return $tabs;
	}

	$tabs['seo'] = array(
		'label'  => 'SEO',
		'fields' => array(
			'meta_title'       => array(
				'label' => 'Meta Title',
				'type'  => 'text',
				'help'  => 'Leave blank to use the page title. Shown in the browser tab and search results.',
			),
			'meta_description' => array(
				'label' => 'Meta Description',
				'type'  => 'textarea',
				'help'  => 'Shown under the title in search results. Aim for ~150–160 characters.',
			),
			'meta_keywords'    => array(
				'label' => 'Keywords',
				'type'  => 'text',
				'help'  => 'Comma-separated. Largely ignored by modern search engines, kept for completeness.',
			),
			'seo_noindex'      => array(
				'label' => 'Hide from search engines',
				'type'  => 'checkbox',
				'help'  => 'Tells Google not to list this page and leaves it out of the sitemap. Needs the SEO Suite switched on.',
			),
		),
	);
	return $tabs;
}, 10, 2 );

/** Output: <title> override */
add_filter( 'pre_get_document_title', function ( $title ) {
	if ( ! bootg_module_enabled( 'seo-meta' ) || ! is_singular() ) {
		return $title;
	}
	$custom = get_post_meta( get_queried_object_id(), 'meta_title', true );
	return $custom ?: $title;
} );

/** Output: meta description + keywords tags */
add_action( 'wp_head', function () {
	if ( ! bootg_module_enabled( 'seo-meta' ) || ! is_singular() ) {
		return;
	}
	$id          = get_queried_object_id();
	$description = get_post_meta( $id, 'meta_description', true );
	$keywords    = get_post_meta( $id, 'meta_keywords', true );

	if ( $description ) {
		echo '<meta name="description" content="' . esc_attr( $description ) . '">' . "\n";
	}
	if ( $keywords ) {
		echo '<meta name="keywords" content="' . esc_attr( $keywords ) . '">' . "\n";
	}
}, 1 );

/**
 * Default author and publisher for blog posts and guides.
 *
 * Natalie is the author of everything and Bookkeeping On The Go is the publisher, so a post or guide with no
 * `byline` meta falls back to Natalie. The fallback is applied inside get_post_meta(), so the theme byline, the
 * schema and the head tags all agree and nothing has to be set per post. Override per post with the `byline`
 * meta, or site-wide with the `weavit_default_author` / `weavit_default_publisher` filters.
 */
function weavit_author_post_types() {
	return (array) apply_filters( 'weavit_author_post_types', array( 'post', 'guide' ) );
}

function weavit_default_author( $post_id = 0 ) {
	return (string) apply_filters( 'weavit_default_author', 'Natalie', $post_id );
}

function weavit_default_publisher() {
	return (string) apply_filters( 'weavit_default_publisher', get_bloginfo( 'name' ) );
}

add_filter( 'get_post_metadata', function ( $value, $post_id, $key, $single ) {
	static $busy = false;
	if ( 'byline' !== $key || null !== $value || $busy ) {
		return $value;
	}
	if ( ! in_array( get_post_type( $post_id ), weavit_author_post_types(), true ) ) {
		return $value;
	}
	$busy   = true;
	$stored = get_post_meta( $post_id, 'byline', true );
	$busy   = false;
	if ( '' !== trim( (string) $stored ) ) {
		return $value;
	}
	$name = weavit_default_author( $post_id );
	return $single ? $name : array( $name );
}, 10, 4 );

/** Output: author and publisher meta tags on single posts and guides. */
add_action( 'wp_head', function () {
	if ( ! is_singular( weavit_author_post_types() ) ) {
		return;
	}
	$author = get_post_meta( get_queried_object_id(), 'byline', true );
	if ( $author ) {
		echo '<meta name="author" content="' . esc_attr( $author ) . '">' . "\n";
	}
	$publisher = weavit_default_publisher();
	if ( $publisher ) {
		echo '<meta name="publisher" content="' . esc_attr( $publisher ) . '">' . "\n";
	}
}, 1 );
