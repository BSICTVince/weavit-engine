<?php
/**
 * Plugin Name: Weavit Engine
 * Plugin URI: https://vinceorodazo.com
 * Description: Core reusable engine — custom post types, SEO, SMTP, Site Options, Forms, calculators and optional custom fields (Weavit Fields) for Weavit-built themes. Every feature is a module you can switch on or off.
 * Version: 0.1.77
 * Requires at least: 6.5
 * Requires PHP: 8.0
 * Author: Weavit | Vince O. Dazo
 * Author URI: https://vinceorodazo.com
 * Text Domain: weavit-engine
 * Update URI: https://github.com/BSICTVince/weavit-engine
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WEAVIT_ENGINE_VERSION', '0.1.77' );
define( 'WEAVIT_ENGINE_DIR', plugin_dir_path( __FILE__ ) );
define( 'WEAVIT_ENGINE_URI', plugin_dir_url( __FILE__ ) );

require_once WEAVIT_ENGINE_DIR . 'inc/github-installer.php';
require_once WEAVIT_ENGINE_DIR . 'inc/admin-menu.php';
require_once WEAVIT_ENGINE_DIR . 'inc/fields-loader.php';
require_once WEAVIT_ENGINE_DIR . 'inc/cpts.php';
require_once WEAVIT_ENGINE_DIR . 'inc/meta-boxes.php';
require_once WEAVIT_ENGINE_DIR . 'inc/editor-panel.php';
require_once WEAVIT_ENGINE_DIR . 'inc/classic-editor.php';
require_once WEAVIT_ENGINE_DIR . 'inc/components.php';
require_once WEAVIT_ENGINE_DIR . 'inc/testimonial-embeds.php';
require_once WEAVIT_ENGINE_DIR . 'inc/calculators.php';
require_once WEAVIT_ENGINE_DIR . 'inc/calculators-desk.php';
require_once WEAVIT_ENGINE_DIR . 'inc/downloads.php';
require_once WEAVIT_ENGINE_DIR . 'inc/topics-catalog.php';
require_once WEAVIT_ENGINE_DIR . 'inc/menu-groups.php';
require_once WEAVIT_ENGINE_DIR . 'inc/seo-meta.php';
if ( bootg_module_enabled( 'smtp' ) ) { require_once WEAVIT_ENGINE_DIR . 'inc/smtp-settings.php'; }
require_once WEAVIT_ENGINE_DIR . 'inc/newsletter-broadcast.php';
require_once WEAVIT_ENGINE_DIR . 'inc/email-templates.php';
require_once WEAVIT_ENGINE_DIR . 'inc/newsletter-confirm.php';
require_once WEAVIT_ENGINE_DIR . 'inc/newsletter-mailchimp.php';
require_once WEAVIT_ENGINE_DIR . 'inc/image-optimizer.php';
require_once WEAVIT_ENGINE_DIR . 'inc/cache-tools.php';
require_once WEAVIT_ENGINE_DIR . 'inc/site-options.php';
if ( bootg_module_enabled( 'opening-hours' ) ) { require_once WEAVIT_ENGINE_DIR . 'inc/opening-hours.php'; }
require_once WEAVIT_ENGINE_DIR . 'inc/importer.php';
require_once WEAVIT_ENGINE_DIR . 'inc/module-stubs.php';
if ( bootg_module_enabled( 'forms' ) ) { require_once WEAVIT_ENGINE_DIR . 'inc/forms/forms-cpt.php'; }
if ( bootg_module_enabled( 'forms' ) ) { require_once WEAVIT_ENGINE_DIR . 'inc/forms/forms-render.php'; }
if ( bootg_module_enabled( 'forms' ) ) { require_once WEAVIT_ENGINE_DIR . 'inc/forms/forms-submit.php'; }
if ( bootg_module_enabled( 'forms' ) ) { require_once WEAVIT_ENGINE_DIR . 'inc/forms/forms-admin.php'; }
if ( bootg_module_enabled( 'forms' ) ) { require_once WEAVIT_ENGINE_DIR . 'inc/forms/forms-rest.php'; }
require_once WEAVIT_ENGINE_DIR . 'inc/public-preview.php';
require_once WEAVIT_ENGINE_DIR . 'inc/ai-bridge-loader.php';
if ( bootg_module_enabled( 'forms' ) ) { require_once WEAVIT_ENGINE_DIR . 'inc/recaptcha.php'; }
require_once WEAVIT_ENGINE_DIR . 'inc/google-reviews.php';
require_once WEAVIT_ENGINE_DIR . 'inc/analytics.php';
require_once WEAVIT_ENGINE_DIR . 'inc/snippets.php';
if ( bootg_module_enabled( 'seo-tools' ) ) { require_once WEAVIT_ENGINE_DIR . 'inc/seo-tools.php'; }
require_once WEAVIT_ENGINE_DIR . 'inc/seo-suite.php';
require_once WEAVIT_ENGINE_DIR . 'inc/seo-schema.php';
require_once WEAVIT_ENGINE_DIR . 'inc/seo-llms.php';
require_once WEAVIT_ENGINE_DIR . 'inc/seo-indexnow.php';
require_once WEAVIT_ENGINE_DIR . 'inc/seo-404.php';
require_once WEAVIT_ENGINE_DIR . 'inc/seo-analyser.php';
if ( bootg_module_enabled( 'seo-tools' ) ) { require_once WEAVIT_ENGINE_DIR . 'inc/redirects.php'; }
if ( bootg_module_enabled( 'seo-tools' ) ) { require_once WEAVIT_ENGINE_DIR . 'inc/redirects-admin.php'; }
if ( bootg_module_enabled( 'seo-tools' ) ) { require_once WEAVIT_ENGINE_DIR . 'inc/htaccess-editor.php'; }
require_once WEAVIT_ENGINE_DIR . 'inc/admin-notice-card.php';
require_once WEAVIT_ENGINE_DIR . 'inc/updates.php';

/**
 * A theme built for this engine should declare `add_theme_support( 'weavit-engine' )`
 * in its functions.php. If it doesn't (or the theme wasn't built for Weavit
 * at all), nothing breaks — every function here still works standalone —
 * this notice is just a heads-up for whoever is developing the theme.
 */
add_action( 'admin_notices', function () {
	if ( ! current_user_can( 'manage_options' ) || current_theme_supports( 'weavit-engine' ) ) {
		return;
	}
	$screen = get_current_screen();
	if ( ! $screen || 'plugins' !== $screen->id ) {
		return;
	}
	echo '<div class="notice notice-warning"><p>Weavit Engine is active, but the current theme doesn\'t declare <code>add_theme_support( \'weavit-engine\' )</code>. The engine still works standalone, but form field markup will use its plain fallback styling instead of the theme\'s own.</p></div>';
} );

/**
 * Remember that this plugin is meant to be on. An interrupted update can leave a plugin
 * silently deactivated; the theme reads this flag to put it back (see its functions.php).
 * A deliberate deactivation from wp-admin clears the flag, so that choice is respected.
 */
add_action( 'plugins_loaded', function () {
	if ( '1' !== get_option( 'weavit_engine_keep_active' ) ) {
		update_option( 'weavit_engine_keep_active', '1', false );
	}
} );
register_deactivation_hook( __FILE__, function () {
	update_option( 'weavit_engine_keep_active', '0', false );
} );
