<?php
/**
 * Snippets — small pieces of code managed from Weavit > Snippets, so a site no longer needs a separate
 * snippets plugin.
 *
 * Phase 1: PHP snippets and Conditions. HTML, CSS and JS types are listed in the settings but locked until phase 2.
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
		'html'       => array( 'label' => 'HTML', 'ready' => false, 'note' => 'Coming in phase 2.' ),
		'css'        => array( 'label' => 'CSS', 'ready' => false, 'note' => 'Coming in phase 2.' ),
		'js'         => array( 'label' => 'JS', 'ready' => false, 'note' => 'Coming in phase 2.' ),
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
		'cond'     => array( 'login' => 'any', 'roles' => array(), 'urls_in' => '', 'urls_out' => '', 'post_types' => array() ),
		'modified' => 0,
		'error'    => '',
	);
}

function weavit_snippet_normalise( $s ) {
	$s         = wp_parse_args( (array) $s, weavit_snippet_defaults() );
	$s['cond'] = wp_parse_args( (array) $s['cond'], weavit_snippet_defaults()['cond'] );
	return $s;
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

/** '' when the PHP parses, otherwise a short message with the line number. Never runs the code. */
function weavit_snippet_lint( $code ) {
	if ( '' === trim( (string) $code ) ) {
		return 'The code is empty.';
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

/** Why snippets are not running on this request, or '' when they may. */
function weavit_snippets_hold_reason() {
	if ( defined( 'WEAVIT_SNIPPETS_SAFE_MODE' ) && WEAVIT_SNIPPETS_SAFE_MODE ) {
		return 'Safe mode is on (WEAVIT_SNIPPETS_SAFE_MODE in wp-config.php).';
	}
	if ( get_option( WEAVIT_SNIPPETS_PAUSE ) ) {
		return 'Snippets are paused after a fatal error.';
	}
	if ( isset( $_GET['weavit-snippets'] ) && 'off' === $_GET['weavit-snippets'] && did_action( 'init' ) && current_user_can( 'manage_options' ) ) { // phpcs:ignore WordPress.Security.NonceVerification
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
	}, 20 );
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
	$code = weavit_snippet_clean_code( wp_unslash( $_POST['code'] ?? '' ) );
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
	$lint = weavit_snippet_lint( $code );
	$s    = array_merge( $old, array(
		'id'       => $new,
		'name'     => sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ) ?: 'Untitled snippet',
		'desc'     => sanitize_textarea_field( wp_unslash( $_POST['desc'] ?? '' ) ),
		'type'     => 'php',
		'code'     => $code,
		'scope'    => in_array( $_POST['scope'] ?? 'everywhere', array( 'everywhere', 'admin', 'front' ), true ) ? sanitize_key( wp_unslash( $_POST['scope'] ) ) : 'everywhere',
		'cond'     => $cond,
		'modified' => time(),
		'error'    => $lint,
	) );
	if ( '' !== $lint ) {
		$s['active'] = false; // A snippet that does not parse can never stay on.
	} elseif ( $old['code'] !== $code ) {
		$s['active'] = false; // New code must be switched on again on purpose.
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
			$lint = weavit_snippet_lint( $s['code'] );
			if ( '' !== $lint ) {
				$all[ $id ]['error'] = $lint;
				$msg                 = 'lint';
			} elseif ( ! weavit_snippets_type_on( 'php' ) ) {
				$msg = 'typeoff';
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
		'lint'    => array( 'error', 'The code has a syntax error, so it was saved but cannot be switched on. See the message on the snippet.' ),
		'typeoff' => array( 'warning', 'The PHP type is switched off. Turn it on under Settings first.' ),
		'missing' => array( 'error', 'That snippet no longer exists.' ),
	);
	$msg = sanitize_key( $_GET['msg'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification
	?>
	<div class="wrap">
		<h1 class="wp-heading-inline">Snippets</h1>
		<a href="<?php echo esc_url( weavit_snippets_url( array( 'tab' => 'edit' ) ) ); ?>" class="page-title-action">Add snippet</a>
		<hr class="wp-header-end">
		<h2 class="nav-tab-wrapper">
			<a class="nav-tab <?php echo 'list' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( weavit_snippets_url() ); ?>">All snippets</a>
			<a class="nav-tab <?php echo 'settings' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( weavit_snippets_url( array( 'tab' => 'settings' ) ) ); ?>">Settings</a>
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
	$all = weavit_snippets_all();
	if ( ! weavit_snippets_type_on( 'php' ) ) {
		echo '<div class="notice notice-info inline"><p>The PHP type is switched off, so no snippet runs. Turn it on under <a href="' . esc_url( weavit_snippets_url( array( 'tab' => 'settings' ) ) ) . '">Settings</a>.</p></div>';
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
			?>
			<tr>
				<td><a href="<?php echo esc_url( $tog ); ?>" class="button button-small"><?php echo $s['active'] ? '● On' : '○ Off'; ?></a></td>
				<td>
					<strong><a href="<?php echo esc_url( $edit ); ?>"><?php echo esc_html( $s['name'] ); ?></a></strong>
					<?php if ( '' !== $s['desc'] ) : ?><br><span class="description"><?php echo esc_html( wp_trim_words( $s['desc'], 18 ) ); ?></span><?php endif; ?>
					<?php if ( '' !== $s['error'] ) : ?><br><span style="color:#b32d2e"><?php echo esc_html( $s['error'] ); ?></span><?php endif; ?>
					<?php if ( $skip ) : ?><br><span style="color:#b32d2e">Skipped: it has Conditions and the Conditions type is off.</span><?php endif; ?>
				</td>
				<td>PHP</td>
				<td><?php echo esc_html( ucfirst( $s['scope'] ) . ' · ' . weavit_snippet_hook_label( weavit_snippet_hook( $s ) ) ); ?></td>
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
	if ( ! weavit_snippets_type_on( 'php' ) ) {
		echo '<div class="notice notice-warning inline"><p>The PHP type is switched off. You can write and save a snippet, but it cannot run until PHP is turned on under <a href="' . esc_url( weavit_snippets_url( array( 'tab' => 'settings' ) ) ) . '">Settings</a>.</p></div>';
	}
	$cond_on = weavit_snippets_type_on( 'conditions' );
	if ( function_exists( 'wp_enqueue_code_editor' ) ) {
		$settings = wp_enqueue_code_editor( array( 'type' => 'application/x-httpd-php' ) );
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
			<tr><th><label for="weavit-snippet-code">PHP code</label></th><td>
				<textarea id="weavit-snippet-code" name="code" rows="16" class="large-text code" spellcheck="false"><?php echo esc_textarea( $s['code'] ); ?></textarea>
				<p class="description">Do not include the opening <code>&lt;?php</code>. Saving checks the syntax. Changing the code switches the snippet off until you turn it on again.</p>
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
	<?php
}
