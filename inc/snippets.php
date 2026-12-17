<?php
/**
 * Snippets — small pieces of code managed from Weavit > Snippets, so a site no longer needs a separate
 * snippets plugin.
 *
 * Types: PHP (runs on the server), HTML, CSS and JS (printed into the page), plus Conditions. Output types (phase 2) are printed
 * at the head, after <body> opens, in the footer, around the post content or by shortcode, and are judged at print time, so
 * Conditions never delay them.
 *
 * Rules that keep a site safe:
 * - The module is off by default. Each TYPE (PHP, HTML, CSS, JS, Conditions) has its own switch under
 *   Weavit > Snippets > Settings, all off until ticked. A snippet of a type that is switched off never runs.
 * - Every new snippet starts INACTIVE. It only runs after an administrator switches it on.
 * - The code is syntax-checked before it is saved and again before it is switched on or run. A snippet with a
 *   syntax error cannot be switched on.
 * - A snippet that throws an error is switched off by itself and the error is shown on the list.
 * - A fatal error that PHP cannot catch pauses ALL snippets (a "pause" the administrator lifts from the notice)
 *   instead of leaving the site broken.
 * - Only users who can manage_options can see or change snippets.
 * - Emergency off switches: define( 'WEAVIT_SNIPPETS_SAFE_MODE', true ); in wp-config.php stops every snippet, or
 *   add ?weavit-snippets=off to any address while signed in as an administrator.
 * - Snippets with Conditions that need the visitor or page (login state, role, post type) run later in the page load,
 *   automatically, so those facts are known when the condition is checked.
 *
 * Data: one option, weavit_snippets (not autoloaded) = id => snippet array. Settings: weavit_snippets_types.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const WEAVIT_SNIPPETS_OPTION = 'weavit_snippets';
const WEAVIT_SNIPPETS_TYPES  = 'weavit_snippets_types';
const WEAVIT_SNIPPETS_PAUSE  = 'weavit_snippets_paused';

if ( ! bootg_module_enabled( 'snippets' ) ) {
	return;
}

// ---- Data helpers --------------------------------------------------------------------------------------------

function weavit_snippet_types_catalog() {
	return array(
		'php'        => array( 'label' => 'PHP', 'ready' => true, 'note' => 'Code that runs on the server. The most powerful type: only switch it on if you need it.' ),
		'html'       => array( 'label' => 'HTML', 'ready' => true, 'note' => 'Markup printed in the page: tracking tags, external scripts, banners. Choose where it prints (head, after the body opens, footer, around the post content) or use a shortcode.' ),
		'css'        => array( 'label' => 'CSS', 'ready' => true, 'note' => 'Styles printed in a style tag in the head.' ),
		'js'         => array( 'label' => 'JS', 'ready' => true, 'note' => 'JavaScript printed in a script tag in the footer or the head. For a script that loads from another address, use an HTML snippet instead.' ),
		'conditions' => array( 'label' => 'Conditions', 'ready' => true, 'note' => 'Lets a snippet run only for certain visitors, roles, pages or post types. With this off, a snippet that has conditions is skipped (never run everywhere by mistake).' ),
	);
}

/** Which types are switched on. All off until an administrator ticks them. */
function weavit_snippets_types() {
	$on = array();
	foreach ( weavit_snippet_types_catalog() as $id => $t ) {
		$on[ $id ] = false;
	}
	$saved = get_option( WEAVIT_SNIPPETS_TYPES, array() );
	foreach ( (array) $saved as $id => $val ) {
		if ( isset( $on[ $id ] ) ) {
			$on[ $id ] = (bool) $val;
		}
	}
	return $on;
}

function weavit_snippets_type_on( $type ) {
	$on    = weavit_snippets_types();
	$cat   = weavit_snippet_types_catalog();
	return ! empty( $on[ $type ] ) && ! empty( $cat[ $type ]['ready'] );
}

function weavit_snippets_all() {
	$all = get_option( WEAVIT_SNIPPETS_OPTION, array() );
	return is_array( $all ) ? $all : array();
}

function weavit_snippets_store( array $all ) {
	update_option( WEAVIT_SNIPPETS_OPTION, $all, false );
}

function weavit_snippet_defaults() {
	return array(
		'id'       => '',
		'name'     => '',
		'desc'     => '',
		'type'     => 'php',
		'code'     => '',
		'active'   => false,
		'scope'    => 'everywhere', // everywhere | admin | front
		'place'    => '', // Output types only: where it prints. See weavit_snippet_places().
		'source'   => '', // Set by the importer: 'code-snippets:<original id>'.
		'was_active' => false, // Importer: whether the original was switched on.
		'cond'     => array( 'login' => 'any', 'roles' => array(), 'urls_in' => '', 'urls_out' => '', 'post_types' => array() ),
		'modified' => 0,
		'error'    => '',
	);
}

function weavit_snippet_normalise( $s ) {
	$s         = wp_parse_args( (array) $s, weavit_snippet_defaults() );
	$s['cond'] = wp_parse_args( (array) $s['cond'], weavit_snippet_defaults()['cond'] );
	$cat       = weavit_snippet_types_catalog();
	if ( ! isset( $cat[ $s['type'] ] ) || 'conditions' === $s['type'] ) {
		$s['type'] = 'php';
	}
	$places     = weavit_snippet_places( $s['type'] );
	$s['place'] = $places ? ( isset( $places[ $s['place'] ] ) ? $s['place'] : array_key_first( $places ) ) : '';
	return $s;
}

/** Where an output type can print. The first entry is the default. PHP has no place. */
function weavit_snippet_places( $type ) {
	$p = array(
		'html' => array(
			'head'           => 'Head (inside the head tag)',
			'body_open'      => 'Right after the body tag opens',
			'footer'         => 'Footer (before the body tag closes)',
			'before_content' => 'Before the post content (single posts and pages)',
			'after_content'  => 'After the post content (single posts and pages)',
			'shortcode'      => 'Only where you place the shortcode [weavit_snippet id="..."]',
		),
		'css'  => array( 'head' => 'Head (a style tag)' ),
		'js'   => array( 'footer' => 'Footer (before the body tag closes)', 'head' => 'Head (inside the head tag)' ),
	);
	return $p[ $type ] ?? array();
}

/** Pasted code often includes its own wrapper tags; take them off so the snippet is stored clean. */
function weavit_snippet_clean_code_for( $type, $code ) {
	if ( 'php' === $type ) {
		return weavit_snippet_clean_code( $code );
	}
	$code = trim( (string) $code, "\r\n" );
	if ( 'css' === $type ) {
		$code = preg_replace( '#^\s*<style[^>]*>\s*|\s*</style>\s*$#i', '', $code );
	} elseif ( 'js' === $type ) {
		$code = preg_replace( '#^\s*<script[^>]*>\s*|\s*</script>\s*$#i', '', $code );
	}
	return trim( (string) $code, "\r\n" ) . "\n";
}

function weavit_snippet_has_conditions( $s ) {
	$c = $s['cond'];
	return 'any' !== $c['login'] || ! empty( $c['roles'] ) || '' !== trim( (string) $c['urls_in'] ) || '' !== trim( (string) $c['urls_out'] ) || ! empty( $c['post_types'] );
}

/** Remove an opening <?php and a closing ?> so pasted code works either way. */
function weavit_snippet_clean_code( $code ) {
	$code = (string) $code;
	$code = preg_replace( '/^\s*<\?(php)?\s*/i', '', $code );
	$code = preg_replace( '/\s*\?>\s*$/', '', $code );
	return trim( $code, "\r\n" ) . "\n";
}

/** '' when the code is fine, otherwise a short message. PHP is parsed (never run); other types only need to be non-empty. */
function weavit_snippet_lint( $code, $type = 'php' ) {
	if ( '' === trim( (string) $code ) ) {
		return 'The code is empty.';
	}
	if ( 'php' !== $type ) {
		return '';
	}
	try {
		token_get_all( "<?php\n" . $code, TOKEN_PARSE );
	} catch ( \ParseError $e ) {
		return sprintf( 'Syntax error on line %d: %s', max( 1, $e->getLine() - 1 ), $e->getMessage() );
	}
	return '';
}

/** The earliest WordPress hook at which this snippet's conditions can be judged. */
function weavit_snippet_hook( $s ) {
	if ( 'php' !== $s['type'] ) {
		return 'print'; // Output types are judged when the page prints.
	}
	if ( 'front' === $s['scope'] || ! empty( $s['cond']['post_types'] ) ) {
		return ! empty( $s['cond']['post_types'] ) ? 'wp' : 'plugins_loaded';
	}
	if ( 'any' !== $s['cond']['login'] || ! empty( $s['cond']['roles'] ) ) {
		return 'init';
	}
	return 'plugins_loaded';
}

function weavit_snippet_hook_label( $hook ) {
	return array(
		'plugins_loaded' => 'Early (as plugins load)',
		'init'           => 'After login is known',
		'wp'             => 'When the page is known',
		'print'          => 'When the page prints',
	)[ $hook ] ?? $hook;
}

/** One pattern per line; * matches anything. Compared with the request path. */
function weavit_snippet_url_match( $patterns, $path ) {
	foreach ( preg_split( '/\R/', (string) $patterns ) as $line ) {
		$line = trim( $line );
		if ( '' === $line ) {
			continue;
		}
		$re = '#^' . str_replace( '\*', '.*', preg_quote( $line, '#' ) ) . '$#i';
		if ( preg_match( $re, $path ) || preg_match( $re, rtrim( $path, '/' ) ) ) {
			return true;
		}
	}
	return false;
}

function weavit_snippet_conditions_pass( $s ) {
	$scope = $s['scope'];
	if ( 'admin' === $scope && ! is_admin() ) {
		return false;
	}
	if ( 'front' === $scope && is_admin() ) {
		return false;
	}
	if ( ! weavit_snippet_has_conditions( $s ) ) {
		return true;
	}
	$c = $s['cond'];
	if ( 'any' !== $c['login'] ) {
		if ( ( 'in' === $c['login'] ) !== is_user_logged_in() ) {
			return false;
		}
	}
	if ( ! empty( $c['roles'] ) ) {
		$user = wp_get_current_user();
		if ( ! $user || ! array_intersect( (array) $c['roles'], (array) $user->roles ) ) {
			return false;
		}
	}
	$path = (string) wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/', PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	if ( '' !== trim( (string) $c['urls_in'] ) && ! weavit_snippet_url_match( $c['urls_in'], $path ) ) {
		return false;
	}
	if ( '' !== trim( (string) $c['urls_out'] ) && weavit_snippet_url_match( $c['urls_out'], $path ) ) {
		return false;
	}
	if ( ! empty( $c['post_types'] ) ) {
		$pt = '';
		if ( is_singular() ) {
			$pt = (string) get_post_type();
		} elseif ( is_post_type_archive() ) {
			$pt = (string) get_query_var( 'post_type' );
		} elseif ( is_home() ) {
			$pt = 'post';
		}
		if ( '' === $pt || ! in_array( $pt, (array) $c['post_types'], true ) ) {
			return false;
		}
	}
	return true;
}

// ---- Running snippets ----------------------------------------------------------------------------------------

/**
 * ?weavit-snippets=off, honoured only for a signed-in administrator. Early snippets run before WordPress knows who the
 * visitor is, so the sign-in cookie is checked directly; a visitor without a valid administrator cookie is ignored, so the
 * address can never be used to switch a security snippet off.
 */
function weavit_snippets_off_switch() {
	if ( ! isset( $_GET['weavit-snippets'] ) || 'off' !== $_GET['weavit-snippets'] ) { // phpcs:ignore WordPress.Security.NonceVerification
		return false;
	}
	if ( did_action( 'init' ) ) {
		return current_user_can( 'manage_options' );
	}
	if ( function_exists( 'wp_validate_auth_cookie' ) ) {
		$uid = wp_validate_auth_cookie( '', 'logged_in' );
		return $uid && user_can( $uid, 'manage_options' );
	}
	return false;
}

/** Why snippets are not running on this request, or '' when they may. */
function weavit_snippets_hold_reason() {
	if ( defined( 'WEAVIT_SNIPPETS_SAFE_MODE' ) && WEAVIT_SNIPPETS_SAFE_MODE ) {
		return 'Safe mode is on (WEAVIT_SNIPPETS_SAFE_MODE in wp-config.php).';
	}
	if ( get_option( WEAVIT_SNIPPETS_PAUSE ) ) {
		return 'Snippets are paused after a fatal error.';
	}
	if ( weavit_snippets_off_switch() ) {
		return 'Switched off for this page view (?weavit-snippets=off).';
	}
	return '';
}

/** Isolated so a snippet's variables never leak into the plugin's own scope. */
function weavit_snippet_eval( $code ) {
	return eval( $code ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- the whole point of this module; administrators only, see the header.
}

function weavit_snippet_disable( $id, $message ) {
	$all = weavit_snippets_all();
	if ( isset( $all[ $id ] ) ) {
		$all[ $id ]['active'] = false;
		$all[ $id ]['error']  = $message;
		weavit_snippets_store( $all );
	}
}

function weavit_snippets_run_for_hook( $hook ) {
	// Before init, the user is unknown, so the emergency query switch is checked at init and later only.
	if ( '' !== weavit_snippets_hold_reason() ) {
		return;
	}
	foreach ( weavit_snippets_all() as $id => $raw ) {
		$s = weavit_snippet_normalise( $raw );
		if ( ! $s['active'] || 'php' !== $s['type'] || ! weavit_snippets_type_on( 'php' ) ) {
			continue;
		}
		$has_cond = weavit_snippet_has_conditions( $s );
		if ( $has_cond && ! weavit_snippets_type_on( 'conditions' ) ) {
			continue; // Fail safe: never run everywhere a snippet that was meant to be limited.
		}
		if ( weavit_snippet_hook( $s ) !== $hook ) {
			continue;
		}
		if ( '' !== weavit_snippet_lint( $s['code'] ) ) {
			weavit_snippet_disable( $id, weavit_snippet_lint( $s['code'] ) );
			continue;
		}
		if ( ! weavit_snippet_conditions_pass( $s ) ) {
			continue;
		}
		$GLOBALS['weavit_snippet_running'] = $id;
		try {
			weavit_snippet_eval( $s['code'] );
		} catch ( \Throwable $e ) {
			weavit_snippet_disable( $id, sprintf( '%s (line %d): %s', get_class( $e ), $e->getLine(), $e->getMessage() ) );
		}
		$GLOBALS['weavit_snippet_running'] = '';
	}
}

foreach ( array( 'plugins_loaded', 'init', 'wp' ) as $weavit_snippet_hook ) {
	add_action( $weavit_snippet_hook, function () use ( $weavit_snippet_hook ) {
		weavit_snippets_run_for_hook( $weavit_snippet_hook );
	}, 1 ); // Priority 1: a snippet that adds its own hook at the default priority 10 still gets to run.
}
unset( $weavit_snippet_hook );

/**
 * PHP cannot catch a real fatal (for example declaring a function twice). When one happens inside code that came from a
 * snippet, switch that snippet off if we know which one was running, otherwise pause every snippet, so the next page
 * load works again. The administrator sees why on the next visit to wp-admin.
 */
register_shutdown_function( function () {
	$e = error_get_last();
	if ( ! $e || ! in_array( $e['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR ), true ) ) {
		return;
	}
	if ( false === strpos( (string) $e['file'], "eval()'d code" ) ) {
		return;
	}
	$msg     = sprintf( 'Fatal error: %s (line %d)', $e['message'], $e['line'] );
	$running = isset( $GLOBALS['weavit_snippet_running'] ) ? (string) $GLOBALS['weavit_snippet_running'] : '';
	if ( '' !== $running && function_exists( 'get_option' ) ) {
		weavit_snippet_disable( $running, $msg );
	} elseif ( function_exists( 'update_option' ) ) {
		update_option( WEAVIT_SNIPPETS_PAUSE, array( 'time' => time(), 'message' => $msg ), false );
	}
} );

// ---- Printing HTML, CSS and JS -------------------------------------------------------------------------------

/** An output snippet that is on, whose type is on, and that is not held back by the Conditions fail-safe. */
function weavit_snippet_output_active( $s ) {
	if ( ! $s['active'] || ! in_array( $s['type'], array( 'html', 'css', 'js' ), true ) || ! weavit_snippets_type_on( $s['type'] ) ) {
		return false;
	}
	return ! weavit_snippet_has_conditions( $s ) || weavit_snippets_type_on( 'conditions' );
}

/** The markup for one output snippet. CSS and JS cannot close their own tag early. */
function weavit_snippet_render( $s ) {
	$code = (string) $s['code'];
	$id   = esc_attr( 'weavit-snippet-' . $s['id'] );
	if ( 'css' === $s['type'] ) {
		return '<style id="' . $id . '">' . str_ireplace( '</style', '<\/style', $code ) . "</style>\n";
	}
	if ( 'js' === $s['type'] ) {
		return '<script id="' . $id . '">' . str_ireplace( '</script', '<\/script', $code ) . "</script>\n";
	}
	return $code . "\n"; // HTML is printed as written, by design: administrators only.
}

/** Everything that should print at one place right now. */
function weavit_snippets_html_for( $place ) {
	if ( '' !== weavit_snippets_hold_reason() ) {
		return '';
	}
	$out = '';
	foreach ( weavit_snippets_all() as $raw ) {
		$s = weavit_snippet_normalise( $raw );
		if ( $s['place'] !== $place || ! weavit_snippet_output_active( $s ) || 'shortcode' === $place ) {
			continue;
		}
		if ( weavit_snippet_conditions_pass( $s ) ) {
			$out .= weavit_snippet_render( $s );
		}
	}
	return $out;
}

foreach ( array( 'head' => array( 'wp_head', 'admin_head' ), 'footer' => array( 'wp_footer', 'admin_footer' ), 'body_open' => array( 'wp_body_open' ) ) as $weavit_place => $weavit_hooks ) {
	foreach ( $weavit_hooks as $weavit_hook ) {
		add_action( $weavit_hook, function () use ( $weavit_place ) {
			echo weavit_snippets_html_for( $weavit_place ); // phpcs:ignore WordPress.Security.EscapeOutput -- printed as written, administrators only.
		}, 99 );
	}
}
unset( $weavit_place, $weavit_hooks, $weavit_hook );

add_filter( 'the_content', function ( $content ) {
	if ( is_admin() || is_feed() || ! is_singular() || ! in_the_loop() || ! is_main_query() ) {
		return $content;
	}
	return weavit_snippets_html_for( 'before_content' ) . $content . weavit_snippets_html_for( 'after_content' );
}, 20 );

/** [weavit_snippet id="abc123"] prints an HTML snippet whose place is "shortcode". */
add_shortcode( 'weavit_snippet', function ( $atts ) {
	$a   = shortcode_atts( array( 'id' => '' ), $atts, 'weavit_snippet' );
	$all = weavit_snippets_all();
	$id  = sanitize_key( $a['id'] );
	if ( '' === $id || ! isset( $all[ $id ] ) || '' !== weavit_snippets_hold_reason() ) {
		return '';
	}
	$s = weavit_snippet_normalise( $all[ $id ] );
	if ( 'html' !== $s['type'] || 'shortcode' !== $s['place'] || ! weavit_snippet_output_active( $s ) || ! weavit_snippet_conditions_pass( $s ) ) {
		return '';
	}
	return weavit_snippet_render( $s );
} );

// ---- Importer: the Code Snippets plugin ----------------------------------------------------------------------

/** The Code Snippets table, or '' when that plugin has never been installed here. */
function weavit_cs_table() {
	global $wpdb;
	$t = $wpdb->prefix . 'snippets';
	return ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ) === $t ) ? $t : '';
}

function weavit_cs_rows() {
	global $wpdb;
	$t = weavit_cs_table();
	if ( '' === $t ) {
		return array();
	}
	return (array) $wpdb->get_results( "SELECT * FROM `{$t}` ORDER BY priority ASC, id ASC", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL -- the table name is built from the site's own prefix.
}

/** True while the Code Snippets plugin itself is running on this site. */
function weavit_cs_running() {
	return (bool) apply_filters( 'weavit_snippets_cs_running', defined( 'CODE_SNIPPETS_VERSION' ) || function_exists( 'code_snippets' ) );
}

/** Original id => active flag (1 on, 0 off, -1 trashed). */
function weavit_cs_status_map() {
	$out = array();
	foreach ( weavit_cs_rows() as $row ) {
		$out[ (int) $row['id'] ] = (int) ( $row['active'] ?? 0 );
	}
	return $out;
}

/**
 * Where a Code Snippets scope lands here. skip is a reason string, or '' when it can be imported.
 * Scopes: global/admin/front-end are PHP; content/head-content/footer-content are HTML; admin-css/site-css are CSS;
 * site-head-js/site-footer-js are JS. single-use (runs once) has no equivalent here and is not imported.
 */
function weavit_cs_map( $row ) {
	$scope = (string) ( $row['scope'] ?? 'global' );
	$map   = array(
		'global'         => array( 'php', '', 'everywhere' ),
		'admin'          => array( 'php', '', 'admin' ),
		'front-end'      => array( 'php', '', 'front' ),
		'content'        => array( 'html', 'shortcode', 'everywhere' ),
		'head-content'   => array( 'html', 'head', 'front' ),
		'footer-content' => array( 'html', 'footer', 'front' ),
		'admin-css'      => array( 'css', 'head', 'admin' ),
		'site-css'       => array( 'css', 'head', 'front' ),
		'site-head-js'   => array( 'js', 'head', 'front' ),
		'site-footer-js' => array( 'js', 'footer', 'front' ),
	);
	$res = array( 'type' => '', 'place' => '', 'scope' => 'everywhere', 'skip' => '', 'notes' => array() );
	if ( (int) ( $row['active'] ?? 0 ) < 0 ) {
		$res['skip'] = 'In the trash';
		return $res;
	}
	if ( 'single-use' === $scope ) {
		$res['skip'] = 'Single-use snippets have no equivalent here';
		return $res;
	}
	if ( ! isset( $map[ $scope ] ) ) {
		$res['skip'] = 'Unknown scope "' . $scope . '"';
		return $res;
	}
	list( $res['type'], $res['place'], $res['scope'] ) = $map[ $scope ];
	$code = (string) ( $row['code'] ?? '' );
	if ( 'php' === $res['type'] ) {
		if ( preg_match( '/^\s*namespace\s/mi', $code ) || preg_match( '/\bdeclare\s*\(/i', $code ) || false !== stripos( $code, '__halt_compiler' ) ) {
			$res['notes'][] = 'Uses namespace, declare or __halt_compiler, which cannot run inside a snippet: review it';
		}
		$lint = weavit_snippet_lint( weavit_snippet_clean_code( $code ), 'php' );
		if ( '' !== $lint ) {
			$res['notes'][] = $lint;
		}
	}
	if ( 'html' === $res['type'] && 'shortcode' === $res['place'] ) {
		$res['notes'][] = 'Was a content snippet: pages using [code_snippet id=' . (int) $row['id'] . '] must change to the new shortcode';
	}
	return $res;
}

/** Already-imported originals: 'code-snippets:12' => weavit id. */
function weavit_cs_imported() {
	$out = array();
	foreach ( weavit_snippets_all() as $id => $s ) {
		if ( ! empty( $s['source'] ) ) {
			$out[ $s['source'] ] = $id;
		}
	}
	return $out;
}

/**
 * Copies the chosen Code Snippets rows in. Every imported snippet starts INACTIVE, whatever it was before, and
 * nothing is changed or removed in Code Snippets. Returns counts.
 */
function weavit_cs_import( array $ids ) {
	$all   = weavit_snippets_all();
	$have  = weavit_cs_imported();
	$count = array( 'imported' => 0, 'skipped' => 0, 'flagged' => 0 );
	$ids   = array_map( 'intval', $ids );
	foreach ( weavit_cs_rows() as $row ) {
		$rid = (int) $row['id'];
		if ( ! in_array( $rid, $ids, true ) ) {
			continue;
		}
		$src = 'code-snippets:' . $rid;
		$m   = weavit_cs_map( $row );
		if ( isset( $have[ $src ] ) || '' !== $m['skip'] ) {
			$count['skipped']++;
			continue;
		}
		$code = weavit_snippet_clean_code_for( $m['type'], (string) ( $row['code'] ?? '' ) );
		$lint = weavit_snippet_lint( $code, $m['type'] );
		$new  = strtolower( wp_generate_password( 8, false ) );
		while ( isset( $all[ $new ] ) ) {
			$new = strtolower( wp_generate_password( 8, false ) );
		}
		$all[ $new ]  = array_merge( weavit_snippet_defaults(), array(
			'id'         => $new,
			'name'       => sanitize_text_field( (string) ( $row['name'] ?? '' ) ) ?: 'Imported snippet ' . $rid,
			'desc'       => sanitize_textarea_field( (string) ( $row['description'] ?? '' ) ),
			'type'       => $m['type'],
			'code'       => $code,
			'active'     => false,
			'scope'      => $m['scope'],
			'place'      => $m['place'],
			'modified'   => time(),
			'error'      => $lint,
			'source'     => $src,
			'was_active' => 1 === (int) ( $row['active'] ?? 0 ),
		) );
		$have[ $src ] = $new;
		$count['imported']++;
		if ( '' !== $lint || $m['notes'] ) {
			$count['flagged']++;
		}
	}
	weavit_snippets_store( $all );
	return $count;
}

/** True when this snippet was imported and its original is still running in the Code Snippets plugin. */
function weavit_snippet_original_running( $s, $status = null ) {
	if ( empty( $s['source'] ) || 0 !== strpos( $s['source'], 'code-snippets:' ) || ! weavit_cs_running() ) {
		return false;
	}
	$status = null === $status ? weavit_cs_status_map() : $status;
	return 1 === ( $status[ (int) substr( $s['source'], 14 ) ] ?? 0 );
}

add_action( 'admin_post_weavit_snippets_import', function () {
	weavit_snippets_guard( 'weavit_snippets_import' );
	$ids   = array_map( 'intval', (array) wp_unslash( $_POST['cs_ids'] ?? array() ) );
	$count = $ids ? weavit_cs_import( $ids ) : array( 'imported' => 0, 'skipped' => 0, 'flagged' => 0 );
	wp_safe_redirect( weavit_snippets_url( array( 'msg' => 'imported', 'imp' => $count['imported'], 'skp' => $count['skipped'], 'flg' => $count['flagged'] ) ) );
	exit;
} );

function weavit_snippets_render_import() {
	$rows = weavit_cs_rows();
	if ( ! $rows ) {
		echo '<p>No Code Snippets data was found on this site, so there is nothing to import.</p>';
		return;
	}
	$have   = weavit_cs_imported();
	$types  = array();
	$ready  = 0;
	$cat    = weavit_snippet_types_catalog();
	?>
	<p class="description" style="max-width:860px">Copies your Code Snippets into this module. <strong>Nothing is changed or removed in Code Snippets</strong>, and <strong>every imported snippet starts switched off</strong>, even if it was on before. You then switch them on one at a time.</p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<?php wp_nonce_field( 'weavit_snippets_import' ); ?>
		<input type="hidden" name="action" value="weavit_snippets_import">
		<table class="wp-list-table widefat fixed striped" style="margin-top:12px">
			<thead><tr><td class="check-column"><input type="checkbox" id="weavit-cs-all" checked></td><th>Name</th><th style="width:150px">Code Snippets scope</th><th style="width:220px">Becomes</th><th style="width:70px">Was</th><th style="width:300px">Notes</th></tr></thead>
			<tbody>
			<?php foreach ( $rows as $row ) :
				$rid  = (int) $row['id'];
				$m    = weavit_cs_map( $row );
				$done = isset( $have[ 'code-snippets:' . $rid ] );
				$can  = '' === $m['skip'] && ! $done;
				$st   = (int) ( $row['active'] ?? 0 );
				if ( $can ) {
					$ready++;
					$types[ $m['type'] ] = true;
				}
				$pl = weavit_snippet_places( $m['type'] );
				?>
				<tr>
					<th class="check-column"><?php if ( $can ) : ?><input type="checkbox" name="cs_ids[]" value="<?php echo (int) $rid; ?>" class="weavit-cs-row" <?php checked( $st >= 0 ); ?>><?php endif; ?></th>
					<td><strong><?php echo esc_html( (string) $row['name'] ); ?></strong> <span class="description">#<?php echo (int) $rid; ?></span></td>
					<td><?php echo esc_html( (string) $row['scope'] ); ?></td>
					<td><?php echo '' === $m['skip'] ? esc_html( strtoupper( $m['type'] ) . ' · ' . ucfirst( $m['scope'] ) . ( $m['place'] ? ' · ' . ( $pl[ $m['place'] ] ?? '' ) : '' ) ) : '—'; ?></td>
					<td><?php echo $st > 0 ? 'On' : ( 0 === $st ? 'Off' : 'Trash' ); ?></td>
					<td>
						<?php if ( $done ) : ?><span class="description">Already imported</span><?php endif; ?>
						<?php if ( '' !== $m['skip'] ) : ?><span class="description">Not imported: <?php echo esc_html( $m['skip'] ); ?></span><?php endif; ?>
						<?php foreach ( $m['notes'] as $n ) : ?><span style="color:#b32d2e;display:block"><?php echo esc_html( $n ); ?></span><?php endforeach; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php if ( $ready ) : ?>
			<?php
			$off = array();
			foreach ( array_keys( $types ) as $t ) {
				if ( ! weavit_snippets_type_on( $t ) ) {
					$off[] = $cat[ $t ]['label'];
				}
			}
			if ( $off ) :
				?>
				<p class="description">These types are switched off in Settings, so those snippets cannot be switched on yet: <strong><?php echo esc_html( implode( ', ', $off ) ); ?></strong>.</p>
			<?php endif; ?>
			<?php submit_button( 'Import selected (they stay switched off)' ); ?>
		<?php else : ?>
			<p>Everything importable has already been imported.</p>
		<?php endif; ?>
	</form>
	<script>document.getElementById('weavit-cs-all').addEventListener('change',function(e){document.querySelectorAll('.weavit-cs-row').forEach(function(c){c.checked=e.target.checked;});});</script>
	<h2>Moving over safely</h2>
	<ol style="max-width:860px">
		<li>Import, then switch on the types you need under Settings (PHP, HTML, CSS, JS, Conditions).</li>
		<li>For each snippet: switch the <strong>original off in Code Snippets</strong>, then switch the imported one on here, then check the site. A snippet cannot be switched on here while its original is still running, so nothing runs twice.</li>
		<li>Keep the Code Snippets plugin installed until every snippet you use is working here. Deactivate it last.</li>
	</ol>
	<?php
}

// ---- Admin: actions ------------------------------------------------------------------------------------------

function weavit_snippets_url( $args = array() ) {
	return add_query_arg( array_merge( array( 'page' => 'weavit-snippets' ), $args ), admin_url( 'admin.php' ) );
}

function weavit_snippets_guard( $nonce_action ) {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Not allowed.' );
	}
	check_admin_referer( $nonce_action );
}

add_action( 'admin_post_weavit_snippets_settings', function () {
	weavit_snippets_guard( 'weavit_snippets_settings' );
	$on = array();
	foreach ( weavit_snippet_types_catalog() as $id => $t ) {
		$on[ $id ] = $t['ready'] && ! empty( $_POST[ 'type_' . $id ] );
	}
	update_option( WEAVIT_SNIPPETS_TYPES, $on, false );
	wp_safe_redirect( weavit_snippets_url( array( 'tab' => 'settings', 'msg' => 'saved' ) ) );
	exit;
} );

add_action( 'admin_post_weavit_snippet_save', function () {
	weavit_snippets_guard( 'weavit_snippet_save' );
	$all  = weavit_snippets_all();
	$id   = sanitize_key( wp_unslash( $_POST['id'] ?? '' ) );
	$old  = isset( $all[ $id ] ) ? weavit_snippet_normalise( $all[ $id ] ) : weavit_snippet_defaults();
	$new  = ( '' === $id ) ? strtolower( wp_generate_password( 8, false ) ) : $id;
	$cat    = weavit_snippet_types_catalog();
	$type   = sanitize_key( wp_unslash( $_POST['type'] ?? 'php' ) );
	if ( ! isset( $cat[ $type ] ) || ! $cat[ $type ]['ready'] || 'conditions' === $type ) {
		$type = 'php';
	}
	$code   = weavit_snippet_clean_code_for( $type, wp_unslash( $_POST['code'] ?? '' ) );
	$places = weavit_snippet_places( $type );
	$place  = sanitize_key( wp_unslash( $_POST['place'] ?? '' ) );
	$place  = $places ? ( isset( $places[ $place ] ) ? $place : array_key_first( $places ) ) : '';
	$cond = array(
		'login'      => in_array( $_POST['cond_login'] ?? 'any', array( 'any', 'in', 'out' ), true ) ? sanitize_key( wp_unslash( $_POST['cond_login'] ) ) : 'any',
		'roles'      => array_values( array_filter( array_map( 'sanitize_key', (array) wp_unslash( $_POST['cond_roles'] ?? array() ) ) ) ),
		'urls_in'    => sanitize_textarea_field( wp_unslash( $_POST['cond_urls_in'] ?? '' ) ),
		'urls_out'   => sanitize_textarea_field( wp_unslash( $_POST['cond_urls_out'] ?? '' ) ),
		'post_types' => array_values( array_filter( array_map( 'sanitize_key', (array) wp_unslash( $_POST['cond_post_types'] ?? array() ) ) ) ),
	);
	if ( ! weavit_snippets_type_on( 'conditions' ) ) {
		$cond = $old['cond']; // The fields were not shown, so keep what was saved.
	}
	$lint = weavit_snippet_lint( $code, $type );
	$s    = array_merge( $old, array(
		'id'       => $new,
		'name'     => sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ) ?: 'Untitled snippet',
		'desc'     => sanitize_textarea_field( wp_unslash( $_POST['desc'] ?? '' ) ),
		'type'     => $type,
		'place'    => $place,
		'code'     => $code,
		'scope'    => in_array( $_POST['scope'] ?? 'everywhere', array( 'everywhere', 'admin', 'front' ), true ) ? sanitize_key( wp_unslash( $_POST['scope'] ) ) : 'everywhere',
		'cond'     => $cond,
		'modified' => time(),
		'error'    => $lint,
	) );
	if ( '' !== $lint ) {
		$s['active'] = false; // A snippet that fails its check can never stay on.
	} elseif ( $old['code'] !== $code || $old['type'] !== $type ) {
		$s['active'] = false; // New code, or a new type, must be switched on again on purpose.
	}
	$all[ $new ] = $s;
	weavit_snippets_store( $all );
	wp_safe_redirect( weavit_snippets_url( array( 'tab' => 'edit', 'id' => $new, 'msg' => '' === $lint ? 'saved' : 'lint' ) ) );
	exit;
} );

add_action( 'admin_post_weavit_snippet_toggle', function () {
	$id = sanitize_key( wp_unslash( $_GET['id'] ?? '' ) );
	weavit_snippets_guard( 'weavit_snippet_toggle_' . $id );
	$all = weavit_snippets_all();
	$msg = 'missing';
	if ( isset( $all[ $id ] ) ) {
		$s = weavit_snippet_normalise( $all[ $id ] );
		if ( $s['active'] ) {
			$all[ $id ]['active'] = false;
			$msg                  = 'off';
		} else {
			$lint = weavit_snippet_lint( $s['code'], $s['type'] );
			if ( '' !== $lint ) {
				$all[ $id ]['error'] = $lint;
				$msg                 = 'lint';
			} elseif ( ! weavit_snippets_type_on( $s['type'] ) ) {
				$msg = 'typeoff';
			} elseif ( weavit_snippet_original_running( $s ) && ! apply_filters( 'weavit_snippets_allow_duplicate', false, $s ) ) {
				$msg = 'dup';
			} else {
				$all[ $id ]['active'] = true;
				$all[ $id ]['error']  = '';
				$msg                  = 'on';
			}
		}
		weavit_snippets_store( $all );
	}
	wp_safe_redirect( weavit_snippets_url( array( 'msg' => $msg ) ) );
	exit;
} );

add_action( 'admin_post_weavit_snippet_delete', function () {
	$id = sanitize_key( wp_unslash( $_GET['id'] ?? '' ) );
	weavit_snippets_guard( 'weavit_snippet_delete_' . $id );
	$all = weavit_snippets_all();
	unset( $all[ $id ] );
	weavit_snippets_store( $all );
	wp_safe_redirect( weavit_snippets_url( array( 'msg' => 'deleted' ) ) );
	exit;
} );

add_action( 'admin_post_weavit_snippets_resume', function () {
	weavit_snippets_guard( 'weavit_snippets_resume' );
	delete_option( WEAVIT_SNIPPETS_PAUSE );
	wp_safe_redirect( weavit_snippets_url( array( 'msg' => 'resumed' ) ) );
	exit;
} );

// ---- Admin: screens ------------------------------------------------------------------------------------------

add_action( 'admin_menu', function () {
	add_submenu_page( 'weavit', 'Snippets', 'Snippets', 'manage_options', 'weavit-snippets', 'weavit_snippets_page' );
} );

add_action( 'admin_notices', function () {
	$pause = get_option( WEAVIT_SNIPPETS_PAUSE );
	if ( ! $pause || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$url = wp_nonce_url( admin_url( 'admin-post.php?action=weavit_snippets_resume' ), 'weavit_snippets_resume' );
	echo '<div class="notice notice-error"><p><strong>Snippets are paused.</strong> A snippet caused a fatal error and was stopped so the site keeps working: <code>' . esc_html( (string) ( $pause['message'] ?? '' ) ) . '</code> Fix or switch off the snippet that caused it, then <a href="' . esc_url( $url ) . '">resume snippets</a>.</p></div>';
} );

function weavit_snippets_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$tab = sanitize_key( $_GET['tab'] ?? 'list' ); // phpcs:ignore WordPress.Security.NonceVerification
	$msgs = array(
		'saved'   => array( 'success', 'Saved.' ),
		'on'      => array( 'success', 'Snippet switched on.' ),
		'off'     => array( 'success', 'Snippet switched off.' ),
		'deleted' => array( 'success', 'Snippet deleted.' ),
		'resumed' => array( 'success', 'Snippets resumed.' ),
		'lint'    => array( 'error', 'The code did not pass its check, so it was saved but cannot be switched on. See the message on the snippet.' ),
		'typeoff' => array( 'warning', 'That snippet\'s type is switched off. Turn it on under Settings first.' ),
		'missing' => array( 'error', 'That snippet no longer exists.' ),
		'dup'     => array( 'warning', 'The original is still switched on in Code Snippets. Switch it off there first, then switch this one on, so the code does not run twice.' ),
	);
	$msg = sanitize_key( $_GET['msg'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification
	if ( 'imported' === $msg ) { // phpcs:ignore WordPress.Security.NonceVerification
		$msgs['imported'] = array( 'success', sprintf( 'Imported %d snippet(s), all switched off. Skipped %d. %d need a look (see the notes on the list).', (int) ( $_GET['imp'] ?? 0 ), (int) ( $_GET['skp'] ?? 0 ), (int) ( $_GET['flg'] ?? 0 ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
	}
	?>
	<div class="wrap">
		<h1 class="wp-heading-inline">Snippets</h1>
		<a href="<?php echo esc_url( weavit_snippets_url( array( 'tab' => 'edit' ) ) ); ?>" class="page-title-action">Add snippet</a>
		<hr class="wp-header-end">
		<h2 class="nav-tab-wrapper">
			<a class="nav-tab <?php echo 'list' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( weavit_snippets_url() ); ?>">All snippets</a>
			<a class="nav-tab <?php echo 'settings' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( weavit_snippets_url( array( 'tab' => 'settings' ) ) ); ?>">Settings</a>
			<?php if ( '' !== weavit_cs_table() ) : ?>
				<a class="nav-tab <?php echo 'import' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( weavit_snippets_url( array( 'tab' => 'import' ) ) ); ?>">Import from Code Snippets</a>
			<?php endif; ?>
		</h2>
		<?php if ( isset( $msgs[ $msg ] ) ) : ?>
			<div class="notice notice-<?php echo esc_attr( $msgs[ $msg ][0] ); ?> is-dismissible"><p><?php echo esc_html( $msgs[ $msg ][1] ); ?></p></div>
		<?php endif; ?>
		<?php
		$hold = weavit_snippets_hold_reason();
		if ( '' !== $hold ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $hold ) . ' No snippet is running.</p></div>';
		}
		if ( 'settings' === $tab ) {
			weavit_snippets_render_settings();
		} elseif ( 'import' === $tab ) {
			weavit_snippets_render_import();
		} elseif ( 'edit' === $tab ) {
			weavit_snippets_render_edit();
		} else {
			weavit_snippets_render_list();
		}
		?>
	</div>
	<?php
}

function weavit_snippets_render_list() {
	$all    = weavit_snippets_all();
	$status = weavit_cs_status_map();
	if ( ! weavit_snippets_type_on( 'php' ) && ! weavit_snippets_type_on( 'html' ) && ! weavit_snippets_type_on( 'css' ) && ! weavit_snippets_type_on( 'js' ) ) {
		echo '<div class="notice notice-info inline"><p>No snippet type is switched on, so no snippet runs. Turn the types you need on under <a href="' . esc_url( weavit_snippets_url( array( 'tab' => 'settings' ) ) ) . '">Settings</a>.</p></div>';
	}
	?>
	<table class="wp-list-table widefat fixed striped" style="margin-top:12px">
		<thead><tr><th style="width:90px">Status</th><th>Name</th><th style="width:60px">Type</th><th style="width:200px">Runs</th><th style="width:150px">Modified</th><th style="width:140px"></th></tr></thead>
		<tbody>
		<?php if ( ! $all ) : ?>
			<tr><td colspan="6">No snippets yet. Use <strong>Add snippet</strong>.</td></tr>
		<?php endif; ?>
		<?php foreach ( $all as $id => $raw ) :
			$s    = weavit_snippet_normalise( $raw );
			$tog  = wp_nonce_url( admin_url( 'admin-post.php?action=weavit_snippet_toggle&id=' . rawurlencode( $id ) ), 'weavit_snippet_toggle_' . $id );
			$del  = wp_nonce_url( admin_url( 'admin-post.php?action=weavit_snippet_delete&id=' . rawurlencode( $id ) ), 'weavit_snippet_delete_' . $id );
			$edit = weavit_snippets_url( array( 'tab' => 'edit', 'id' => $id ) );
			$skip = $s['active'] && weavit_snippet_has_conditions( $s ) && ! weavit_snippets_type_on( 'conditions' );
			$off  = $s['active'] && ! weavit_snippets_type_on( $s['type'] );
			?>
			<tr>
				<td><a href="<?php echo esc_url( $tog ); ?>" class="button button-small"><?php echo $s['active'] ? '● On' : '○ Off'; ?></a></td>
				<td>
					<strong><a href="<?php echo esc_url( $edit ); ?>"><?php echo esc_html( $s['name'] ); ?></a></strong>
					<?php if ( '' !== $s['desc'] ) : ?><br><span class="description"><?php echo esc_html( wp_trim_words( $s['desc'], 18 ) ); ?></span><?php endif; ?>
					<?php if ( '' !== $s['error'] ) : ?><br><span style="color:#b32d2e"><?php echo esc_html( $s['error'] ); ?></span><?php endif; ?>
					<?php if ( ! empty( $s['source'] ) ) : ?><br><span class="description">Imported from Code Snippets #<?php echo (int) substr( $s['source'], 14 ); ?><?php echo $s['was_active'] ? ' (it was on there)' : ''; ?></span><?php endif; ?>
					<?php if ( weavit_snippet_original_running( $s, $status ) ) : ?><br><span style="color:#b32d2e"><?php echo $s['active'] ? 'The original is also still on in Code Snippets, so this runs twice. Switch the original off.' : 'The original is still on in Code Snippets. Switch it off there before switching this one on.'; ?></span><?php endif; ?>
					<?php if ( $skip ) : ?><br><span style="color:#b32d2e">Skipped: it has Conditions and the Conditions type is off.</span><?php endif; ?>
					<?php if ( $off ) : ?><br><span style="color:#b32d2e">Not running: the <?php echo esc_html( strtoupper( $s['type'] ) ); ?> type is switched off in Settings.</span><?php endif; ?>
				</td>
				<td><?php echo esc_html( strtoupper( $s['type'] ) ); ?></td>
				<td><?php
				if ( 'php' === $s['type'] ) {
					echo esc_html( ucfirst( $s['scope'] ) . ' · ' . weavit_snippet_hook_label( weavit_snippet_hook( $s ) ) );
				} else {
					$pl = weavit_snippet_places( $s['type'] );
					echo esc_html( ucfirst( $s['scope'] ) . ' · ' . ( $pl[ $s['place'] ] ?? '' ) );
					if ( 'html' === $s['type'] && 'shortcode' === $s['place'] ) {
						echo '<br><code>[weavit_snippet id="' . esc_html( $id ) . '"]</code>';
					}
				}
				?></td>
				<td><?php echo $s['modified'] ? esc_html( human_time_diff( $s['modified'] ) . ' ago' ) : '—'; ?></td>
				<td><a href="<?php echo esc_url( $edit ); ?>">Edit</a> · <a href="<?php echo esc_url( $del ); ?>" onclick="return confirm('Delete this snippet for good?');">Delete</a></td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
	<?php
}

function weavit_snippets_render_settings() {
	$on = weavit_snippets_types();
	?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<?php wp_nonce_field( 'weavit_snippets_settings' ); ?>
		<input type="hidden" name="action" value="weavit_snippets_settings">
		<p class="description" style="max-width:760px">Each type must be switched on before snippets of that type can be added or run. They are all off until you tick them.</p>
		<table class="form-table" role="presentation">
			<?php foreach ( weavit_snippet_types_catalog() as $id => $t ) : ?>
				<tr>
					<th><?php echo esc_html( $t['label'] ); ?></th>
					<td>
						<label><input type="checkbox" name="type_<?php echo esc_attr( $id ); ?>" value="1" <?php checked( ! empty( $on[ $id ] ) && $t['ready'] ); ?> <?php disabled( ! $t['ready'] ); ?>> Enabled</label>
						<p class="description"><?php echo esc_html( $t['note'] ); ?></p>
					</td>
				</tr>
			<?php endforeach; ?>
		</table>
		<?php submit_button( 'Save settings' ); ?>
	</form>
	<h2>Emergency off switches</h2>
	<ul style="list-style:disc;margin-left:20px">
		<li>Add <code>define( 'WEAVIT_SNIPPETS_SAFE_MODE', true );</code> to wp-config.php to stop every snippet.</li>
		<li>While signed in as an administrator, add <code>?weavit-snippets=off</code> to any address to view that page with snippets off.</li>
	</ul>
	<?php
}

function weavit_snippets_render_edit() {
	$id  = sanitize_key( $_GET['id'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification
	$all = weavit_snippets_all();
	$s   = isset( $all[ $id ] ) ? weavit_snippet_normalise( $all[ $id ] ) : weavit_snippet_defaults();
	if ( '' !== $id && ! isset( $all[ $id ] ) ) {
		echo '<div class="notice notice-error inline"><p>That snippet no longer exists.</p></div>';
		return;
	}
	if ( ! weavit_snippets_type_on( $s['type'] ) ) {
		echo '<div class="notice notice-warning inline"><p>The ' . esc_html( strtoupper( $s['type'] ) ) . ' type is switched off. You can write and save a snippet, but it cannot run until its type is turned on under <a href="' . esc_url( weavit_snippets_url( array( 'tab' => 'settings' ) ) ) . '">Settings</a>.</p></div>';
	}
	$cond_on = weavit_snippets_type_on( 'conditions' );
	if ( function_exists( 'wp_enqueue_code_editor' ) ) {
		$modes    = array( 'php' => 'application/x-httpd-php', 'html' => 'text/html', 'css' => 'text/css', 'js' => 'application/javascript' );
		$settings = wp_enqueue_code_editor( array( 'type' => $modes[ $s['type'] ] ?? $modes['php'] ) );
		if ( $settings ) {
			wp_add_inline_script( 'code-editor', 'jQuery(function(){wp.codeEditor.initialize(jQuery("#weavit-snippet-code"),' . wp_json_encode( $settings ) . ');});' );
		}
	}
	$roles = wp_roles()->get_names();
	$cpts  = get_post_types( array( 'public' => true ), 'objects' );
	?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="max-width:980px">
		<?php wp_nonce_field( 'weavit_snippet_save' ); ?>
		<input type="hidden" name="action" value="weavit_snippet_save">
		<input type="hidden" name="id" value="<?php echo esc_attr( $s['id'] ); ?>">
		<?php if ( '' !== $s['error'] ) : ?><div class="notice notice-error inline"><p><?php echo esc_html( $s['error'] ); ?></p></div><?php endif; ?>
		<table class="form-table" role="presentation">
			<tr><th><label for="name">Name</label></th><td><input id="name" name="name" class="regular-text" value="<?php echo esc_attr( $s['name'] ); ?>"></td></tr>
			<tr><th><label for="desc">Description</label></th><td><textarea id="desc" name="desc" rows="2" class="large-text"><?php echo esc_textarea( $s['desc'] ); ?></textarea></td></tr>
			<tr><th><label for="weavit-snippet-type">Type</label></th><td>
				<select id="weavit-snippet-type" name="type">
					<?php foreach ( weavit_snippet_types_catalog() as $tid => $t ) : if ( 'conditions' === $tid || ! $t['ready'] ) { continue; } ?>
						<option value="<?php echo esc_attr( $tid ); ?>" <?php selected( $s['type'], $tid ); ?>><?php echo esc_html( $t['label'] . ( weavit_snippets_type_on( $tid ) ? '' : ' (switched off in Settings)' ) ); ?></option>
					<?php endforeach; ?>
				</select>
			</td></tr>
			<tr id="weavit-place-row"><th><label for="weavit-snippet-place">Print</label></th><td>
				<select id="weavit-snippet-place" name="place">
					<?php foreach ( array( 'html', 'css', 'js' ) as $ptype ) : foreach ( weavit_snippet_places( $ptype ) as $pid => $plabel ) : ?>
						<option value="<?php echo esc_attr( $pid ); ?>" data-type="<?php echo esc_attr( $ptype ); ?>" <?php selected( $s['type'] === $ptype && $s['place'] === $pid ); ?>><?php echo esc_html( $plabel ); ?></option>
					<?php endforeach; endforeach; ?>
				</select>
				<?php if ( '' !== $s['id'] && 'html' === $s['type'] && 'shortcode' === $s['place'] ) : ?>
					<p class="description">Shortcode for this snippet: <code>[weavit_snippet id="<?php echo esc_html( $s['id'] ); ?>"]</code></p>
				<?php endif; ?>
			</td></tr>
			<tr><th><label for="weavit-snippet-code">Code</label></th><td>
				<textarea id="weavit-snippet-code" name="code" rows="16" class="large-text code" spellcheck="false"><?php echo esc_textarea( $s['code'] ); ?></textarea>
				<p class="description">PHP: leave out the opening <code>&lt;?php</code>; saving checks the syntax. CSS and JS: leave out the style and script tags. For a script that loads from another address, use an HTML snippet. Changing the code or the type switches the snippet off until you turn it on again.</p>
			</td></tr>
			<tr><th><label for="scope">Run on</label></th><td>
				<select id="scope" name="scope">
					<?php foreach ( array( 'everywhere' => 'Everywhere', 'front' => 'Public site only', 'admin' => 'Admin only' ) as $v => $l ) : ?>
						<option value="<?php echo esc_attr( $v ); ?>" <?php selected( $s['scope'], $v ); ?>><?php echo esc_html( $l ); ?></option>
					<?php endforeach; ?>
				</select>
			</td></tr>
		</table>
		<h2>Conditions</h2>
		<?php if ( ! $cond_on ) : ?>
			<p class="description">The Conditions type is switched off (Settings). Turn it on to limit a snippet to certain visitors, roles or pages.</p>
		<?php else : ?>
		<table class="form-table" role="presentation">
			<tr><th>Visitor</th><td>
				<select name="cond_login">
					<?php foreach ( array( 'any' => 'Anyone', 'in' => 'Signed-in users only', 'out' => 'Signed-out visitors only' ) as $v => $l ) : ?>
						<option value="<?php echo esc_attr( $v ); ?>" <?php selected( $s['cond']['login'], $v ); ?>><?php echo esc_html( $l ); ?></option>
					<?php endforeach; ?>
				</select>
			</td></tr>
			<tr><th>Roles</th><td>
				<?php foreach ( $roles as $slug => $label ) : ?>
					<label style="margin-right:14px"><input type="checkbox" name="cond_roles[]" value="<?php echo esc_attr( $slug ); ?>" <?php checked( in_array( $slug, (array) $s['cond']['roles'], true ) ); ?>> <?php echo esc_html( translate_user_role( $label ) ); ?></label>
				<?php endforeach; ?>
				<p class="description">Tick none for any role.</p>
			</td></tr>
			<tr><th>Post types</th><td>
				<?php foreach ( $cpts as $slug => $obj ) : ?>
					<label style="margin-right:14px"><input type="checkbox" name="cond_post_types[]" value="<?php echo esc_attr( $slug ); ?>" <?php checked( in_array( $slug, (array) $s['cond']['post_types'], true ) ); ?>> <?php echo esc_html( $obj->labels->singular_name ); ?></label>
				<?php endforeach; ?>
				<p class="description">Tick none for any page. A snippet limited by post type runs when the page is known, on the public site only.</p>
			</td></tr>
			<tr><th><label for="cond_urls_in">Only on these addresses</label></th><td><textarea id="cond_urls_in" name="cond_urls_in" rows="3" class="large-text code" placeholder="/contact/&#10;/blog/*"><?php echo esc_textarea( $s['cond']['urls_in'] ); ?></textarea><p class="description">One per line, * matches anything. Blank means everywhere.</p></td></tr>
			<tr><th><label for="cond_urls_out">Never on these addresses</label></th><td><textarea id="cond_urls_out" name="cond_urls_out" rows="3" class="large-text code"><?php echo esc_textarea( $s['cond']['urls_out'] ); ?></textarea></td></tr>
		</table>
		<?php endif; ?>
		<?php submit_button( '' === $s['id'] ? 'Save (stays off until you switch it on)' : 'Save changes' ); ?>
	</form>
	<script>
	(function () {
		var type = document.getElementById('weavit-snippet-type'), place = document.getElementById('weavit-snippet-place'), row = document.getElementById('weavit-place-row');
		var modes = { php: 'application/x-httpd-php', html: 'htmlmixed', css: 'text/css', js: 'text/javascript' };
		function sync() {
			var t = type.value, i, first = -1;
			for (i = 0; i < place.options.length; i++) {
				var ok = place.options[i].getAttribute('data-type') === t;
				place.options[i].hidden = !ok; place.options[i].disabled = !ok;
				if (ok && first < 0) { first = i; }
			}
			row.style.display = ( 'php' === t ) ? 'none' : '';
			if (place.selectedIndex < 0 || place.options[place.selectedIndex].disabled) { place.selectedIndex = first; }
			var cm = document.querySelector('.CodeMirror');
			if (cm && cm.CodeMirror) { cm.CodeMirror.setOption('mode', modes[t]); cm.CodeMirror.setOption('lint', false); }
		}
		type.addEventListener('change', sync);
		sync();
		window.addEventListener('load', sync);
	})();
	</script>
	<?php
}
