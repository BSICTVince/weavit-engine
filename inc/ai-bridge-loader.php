<?php
/**
 * AI Bridge, built in: lets AI tools (Claude Code, Claude Desktop, ...) read and edit this site through an MCP
 * endpoint (/wp-json/ai-bridge/v1/mcp) with revocable bearer tokens made under Weavit > AI Bridge.
 * Nothing is reachable until an administrator creates a token or approves an app.
 *
 * Skipped when the standalone AI Bridge plugin is installed and active, so the two never clash; both use the
 * same options, so switching between them keeps every token and connection.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'plugins_loaded', function () {
	if ( defined( 'AIB_VERSION' ) || class_exists( 'AIB_MCP' ) ) {
		return; // the standalone plugin is running
	}
	if ( ! bootg_module_enabled( 'ai-bridge' ) ) {
		return; // Weavit > Modules > AI Bridge is off: no endpoint, no AI access
	}
	define( 'WEAVIT_AIB_BUNDLED', true );
	require_once WEAVIT_ENGINE_DIR . 'inc/ai-bridge/ai-bridge.php';

	// Weavit > AI Bridge ▸ Tokens and apps / Pending changes / Context and skills / Troubleshoot
	add_filter( 'weavit_menu_groups', function ( $groups ) {
		$groups['ai-bridge'] = array(
			'hub'      => 'ai-bridge',
			'label'    => 'AI Bridge',
			'children' => array( 'ai-bridge-pending', 'ai-bridge-context', 'ai-bridge-troubleshoot' ),
			'items'    => array(
				array( 'Tokens and apps', admin_url( 'admin.php?page=ai-bridge' ), 'page=ai-bridge' ),
				array( 'Pending changes', admin_url( 'admin.php?page=ai-bridge-pending' ), 'page=ai-bridge-pending' ),
				array( 'Context and skills', admin_url( 'admin.php?page=ai-bridge-context' ), 'page=ai-bridge-context' ),
				array( 'Troubleshoot', admin_url( 'admin.php?page=ai-bridge-troubleshoot' ), 'page=ai-bridge-troubleshoot' ),
			),
		);
		return $groups;
	} );
}, 1 );
