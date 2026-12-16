<?php
/**
 * Temporary public preview links for drafts, so a client can read a post before it goes live
 * without logging in. No extra plugin needed.
 *
 *   POST /wp-json/weavit/v1/public-preview/<post id>
 *   (also answers on /wp-json/abb/v1/public-preview/<post id>, the address the client task tracker uses)
 *   Signed-in REST request (application password); the caller must be allowed to edit the post.
 *   Returns { link, valid_days: 1 } for drafts, or { link, published: true } once the post is live.
 *
 * A link looks like /?p=123&preview=1&_wvp=<expiry>.<signature> and works for 24 hours. The tracker asks for
 * a fresh link on every "Read draft" click, so the short life never bothers reviewers. Preview pages are
 * never cached or indexed, comments are closed, and a link for a post that has since gone live sends the
 * reader to the real page. Changing the site's salts (wp-config.php) cancels every link at once.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Weavit > Modules > Draft Preview Links. Off: no links are made, and old links stop working.
if ( ! bootg_module_enabled( 'public-preview' ) ) {
	return;
}

const WEAVIT_PREVIEW_LIFE = DAY_IN_SECONDS;

function weavit_preview_signature( $post_id, $expires ) {
	return substr( hash_hmac( 'sha256', 'weavit-preview|' . (int) $post_id . '|' . (int) $expires, wp_salt( 'nonce' ) ), 0, 20 );
}

/** A fresh 24-hour preview link for a post that isn't live yet. */
function weavit_preview_link( $post ) {
	$post    = get_post( $post );
	$expires = time() + WEAVIT_PREVIEW_LIFE;
	$args    = 'page' === $post->post_type ? array( 'page_id' => $post->ID ) : array( 'p' => $post->ID );
	if ( ! in_array( $post->post_type, array( 'post', 'page' ), true ) ) {
		$args['post_type'] = $post->post_type;
	}
	$args['preview'] = 1;
	$args['_wvp']    = $expires . '.' . weavit_preview_signature( $post->ID, $expires );
	return add_query_arg( $args, home_url( '/' ) );
}

/** The post id a valid preview token is for, 0 for no token, or -1 for an expired or broken one. */
function weavit_preview_request_post_id() {
	static $result = null;
	if ( null !== $result ) {
		return $result;
	}
	// phpcs:disable WordPress.Security.NonceVerification -- the signed token is the check.
	if ( is_admin() || wp_doing_ajax() || empty( $_GET['_wvp'] ) ) {
		return $result = 0;
	}
	$post_id = absint( $_GET['p'] ?? ( $_GET['page_id'] ?? 0 ) );
	$parts   = explode( '.', sanitize_text_field( wp_unslash( $_GET['_wvp'] ) ), 2 );
	// phpcs:enable
	if ( ! $post_id || 2 !== count( $parts ) ) {
		return $result = -1;
	}
	$expires = (int) $parts[0];
	if ( $expires < time() || $expires > time() + WEAVIT_PREVIEW_LIFE + 300
		|| ! hash_equals( weavit_preview_signature( $post_id, $expires ), $parts[1] ) ) {
		return $result = -1;
	}
	return $result = $post_id;
}

function weavit_is_public_preview() {
	return 0 !== weavit_preview_request_post_id();
}

// The draft is only shown to the main query of a preview request with a valid token.
add_filter( 'posts_results', function ( $posts, $query ) {
	if ( ! $query->is_main_query() || ! weavit_is_public_preview() ) {
		return $posts;
	}
	$id = weavit_preview_request_post_id();
	if ( -1 === $id ) {
		weavit_preview_stop( 'This preview link has expired. Please open the post again from your task tracker to get a new link.' );
	}
	if ( empty( $posts ) || (int) $posts[0]->ID !== $id ) {
		return $posts;
	}
	$post = $posts[0];
	if ( 'publish' === $post->post_status ) {
		wp_safe_redirect( get_permalink( $post ), 301 );
		exit;
	}
	if ( in_array( $post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
		weavit_preview_stop( 'This post is no longer available.' );
	}
	$post->post_status = 'publish'; // in memory only, for this page view
	add_filter( 'comments_open', '__return_false' );
	add_filter( 'pings_open', '__return_false' );
	add_filter( 'map_meta_cap', function ( $caps, $cap, $user_id, $args ) use ( $id ) {
		return ( 'read_post' === $cap && isset( $args[0] ) && (int) $args[0] === $id ) ? array( 'exist' ) : $caps;
	}, 10, 4 );
	return $posts;
}, 10, 2 );

function weavit_preview_stop( $message ) {
	nocache_headers();
	header( 'X-Robots-Tag: noindex, nofollow' );
	wp_die( esc_html( $message ), 'Preview link', array( 'response' => 410 ) );
}

// Never cached, never indexed, never "tidied" into the pretty permalink (that would drop the token).
add_action( 'send_headers', function () {
	if ( weavit_is_public_preview() ) {
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
	}
} );
add_filter( 'wp_robots', function ( $robots ) {
	return weavit_is_public_preview() ? array( 'noindex' => true, 'nofollow' => true ) : $robots;
}, 99 );
add_filter( 'redirect_canonical', function ( $url ) {
	return weavit_is_public_preview() ? false : $url;
}, 1 );

// Rank Math prints its own robots tag, so make it agree with the header.
add_filter( 'rank_math/frontend/robots', function ( $robots ) {
	return weavit_is_public_preview() ? array( 'index' => 'noindex', 'follow' => 'nofollow' ) : $robots;
}, 99 );

/**
 * Show the draft under the name it will have once live. Automation drafts are written by a robot login, but the
 * public byline is a real person. Set the pairs in the option weavit_preview_author_map (robot user id => shown
 * user id), or with the filter of the same name. In memory only: the saved draft keeps its real author.
 */
add_filter( 'the_posts', function ( $posts, $query ) {
	if ( ! $query->is_main_query() || ! weavit_is_public_preview() ) {
		return $posts;
	}
	$map = apply_filters( 'weavit_preview_author_map', (array) get_option( 'weavit_preview_author_map', array() ) );
	foreach ( $posts as $p ) {
		$to = isset( $map[ (int) $p->post_author ] ) ? (int) $map[ (int) $p->post_author ] : 0;
		if ( $to && get_userdata( $to ) ) {
			$p->post_author = (string) $to;
			wp_cache_set( $p->ID, $p, 'posts' );
		}
	}
	return $posts;
}, 99, 2 );

// REST: the tracker asks for a fresh link on every click.
add_action( 'rest_api_init', function () {
	$route = array(
		'methods'             => 'POST',
		'permission_callback' => function ( $request ) {
			$id = (int) $request['id'];
			// Published posts are public anyway, so any signed-in user may ask for their link.
			return 'publish' === get_post_status( $id ) ? is_user_logged_in() : current_user_can( 'edit_post', $id );
		},
		'callback'            => 'weavit_rest_public_preview',
	);
	register_rest_route( 'weavit/v1', '/public-preview/(?P<id>\d+)', $route );
	// The address the client task tracker uses. Skipped when something else already serves it.
	if ( ! isset( rest_get_server()->get_routes()['/abb/v1/public-preview/(?P<id>\d+)'] ) ) {
		register_rest_route( 'abb/v1', '/public-preview/(?P<id>\d+)', $route );
	}
}, 20 );

function weavit_rest_public_preview( WP_REST_Request $request ) {
	$post = get_post( (int) $request['id'] );
	if ( ! $post || ! is_post_type_viewable( $post->post_type ) || in_array( $post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
		return new WP_Error( 'weavit_not_found', 'Post not found.', array( 'status' => 404 ) );
	}
	if ( 'publish' === $post->post_status ) {
		return array( 'link' => get_permalink( $post ), 'valid_days' => null, 'published' => true );
	}
	return array( 'link' => weavit_preview_link( $post ), 'valid_days' => 1 );
}

// wp-admin: a "Share preview (24h)" link on drafts in the Posts and Pages lists.
function weavit_preview_row_action( $actions, $post ) {
	if ( 'publish' !== $post->post_status && ! in_array( $post->post_status, array( 'trash', 'auto-draft' ), true )
		&& is_post_type_viewable( $post->post_type ) && current_user_can( 'edit_post', $post->ID ) ) {
		$actions['weavit_preview'] = sprintf(
			'<a href="%s" target="_blank" rel="noopener" title="%s">Share preview (24h)</a>',
			esc_url( weavit_preview_link( $post ) ),
			esc_attr__( 'A link anyone can open without logging in. It stops working after 24 hours.', 'weavit-engine' )
		);
	}
	return $actions;
}
add_filter( 'post_row_actions', 'weavit_preview_row_action', 10, 2 );
add_filter( 'page_row_actions', 'weavit_preview_row_action', 10, 2 );
