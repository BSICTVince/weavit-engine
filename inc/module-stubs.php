<?php
/**
 * Safe no-op versions of the functions a theme may call, defined only when their module is switched off,
 * so turning a module off never causes a fatal error in a theme that still calls it.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! bootg_module_enabled( 'forms' ) ) {
	foreach ( array( 'bootg_render_form', 'bootg_render_newsletter_form', 'bootg_render_form_field_inner', 'bootg_theme_render_form_fields' ) as $fn ) {
		if ( ! function_exists( $fn ) ) {
			eval( 'function ' . $fn . '() { return ""; }' ); // phpcs:ignore Squiz.PHP.Eval -- fixed names above, no user input.
		}
	}
	foreach ( array( 'bootg_ensure_system_forms', 'bootg_get_system_form_id', 'bootg_get_newsletter_form_id', 'bootg_get_contact_form_id', 'bootg_get_xero_course_form_id', 'bootg_recaptcha_is_active' ) as $fn ) {
		if ( ! function_exists( $fn ) ) {
			eval( 'function ' . $fn . '() { return 0; }' ); // phpcs:ignore Squiz.PHP.Eval
		}
	}
}
