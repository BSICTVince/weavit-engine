<?php
/**
 * AI Bridge (bundled in Weavit Engine; loaded by inc/ai-bridge-loader.php)
 * Description: Lets AI tools (Claude Code, Claude Desktop, Codex, ChatGPT) read and edit this site through an MCP endpoint, using your own revocable bearer tokens.
 * Version: 0.9.4
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 * Text Domain: ai-bridge
 */

defined( 'ABSPATH' ) || exit;

define( 'AIB_VERSION', '0.9.4' );
define( 'AIB_DIR', plugin_dir_path( __FILE__ ) );

require_once AIB_DIR . 'includes/class-aib-log.php';
require_once AIB_DIR . 'includes/class-aib-tokens.php';
require_once AIB_DIR . 'includes/class-aib-abilities.php';
require_once AIB_DIR . 'includes/class-aib-builder.php';
require_once AIB_DIR . 'includes/class-aib-tools.php';
require_once AIB_DIR . 'includes/class-aib-mcp.php';
require_once AIB_DIR . 'includes/class-aib-oauth.php';
require_once AIB_DIR . 'includes/class-aib-skills.php';
require_once AIB_DIR . 'includes/class-aib-ghost.php';
require_once AIB_DIR . 'includes/class-aib-doctor.php';
require_once AIB_DIR . 'includes/class-aib-admin.php';

add_action( 'rest_api_init', array( 'AIB_MCP', 'register_routes' ) );
AIB_OAuth::init();
AIB_Skills::init();

if ( is_admin() ) {
	AIB_Admin::init();
	AIB_Ghost::init();
}
