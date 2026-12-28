<?php
/**
 * Weavit Fields, built in: custom fields with repeaters, flexible content, galleries, options pages and blocks.
 * The code in inc/fields/ is the Weavit Fields plugin (a modified GPL copy of ACF PRO, see inc/fields/LICENSE.txt).
 *
 * Only one copy of this code can run on a site. If ACF, Secure Custom Fields or the standalone Weavit Fields plugin
 * is active, the built-in copy stays off. All of them store content the same way, so switching loses nothing.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** The separate plugin that already provides the fields, or '' when there is none. */
function weavit_fields_other_plugin() {
	$others = array(
		'advanced-custom-fields-pro/acf.php'              => 'Advanced Custom Fields PRO',
		'advanced-custom-fields/acf.php'                  => 'Advanced Custom Fields',
		'secure-custom-fields/secure-custom-fields.php'   => 'Secure Custom Fields',
		'weavit-fields/weavit-fields.php'                 => 'Weavit Fields (standalone plugin)',
	);
	$active = array_merge( (array) get_option( 'active_plugins', array() ), array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
	foreach ( $others as $file => $name ) {
		if ( in_array( $file, $active, true ) && file_exists( WP_PLUGIN_DIR . '/' . $file ) ) {
			return $name;
		}
	}
	return '';
}

/** True when this request is switching on a plugin that brings its own copy, so the two never load together. */
function weavit_fields_is_activating_other() {
	// phpcs:disable WordPress.Security.NonceVerification -- read only, used to stand aside.
	if ( ! is_admin() || ! in_array( $_REQUEST['action'] ?? '', array( 'activate', 'activate-selected' ), true ) ) {
		return false;
	}
	$plugins = array_merge( (array) ( $_REQUEST['plugin'] ?? array() ), (array) ( $_REQUEST['checked'] ?? array() ) );
	// phpcs:enable
	return (bool) preg_grep( '#^(advanced-custom-fields|secure-custom-fields|weavit-fields)#', array_filter( $plugins, 'is_string' ) );
}

if ( bootg_module_enabled( 'fields' ) && ! class_exists( 'ACF' ) && '' === weavit_fields_other_plugin() && ! weavit_fields_is_activating_other() ) {
	define( 'WEAVIT_FIELDS_BUNDLED', true );
	require_once WEAVIT_ENGINE_DIR . 'inc/fields/weavit-fields.php';

	// The built-in copy never gets an activation hook of its own, so record the first version here.
	if ( null === get_option( 'acf_first_activated_version', null ) && null === get_option( 'acf_version', null ) ) {
		update_option( 'acf_first_activated_version', ACF_VERSION, true );
	}
}

/** The module is on, but a separate plugin is doing the work: say so on the Modules page. */
add_action( 'admin_notices', function () {
	$screen = get_current_screen();
	if ( ! $screen || false === strpos( $screen->id, 'weavit-modules' ) || ! bootg_module_enabled( 'fields' ) || defined( 'WEAVIT_FIELDS_BUNDLED' ) ) {
		return;
	}
	$other = weavit_fields_other_plugin();
	if ( $other ) {
		echo '<div class="notice notice-info"><p>' . esc_html( $other . ' is active, so the built-in Weavit Fields is standing aside. Deactivate that plugin to use the built-in one. Your fields and content stay as they are.' ) . '</p></div>';
	}
} );
