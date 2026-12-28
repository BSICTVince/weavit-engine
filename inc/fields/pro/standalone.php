<?php
/**
 * Weavit Fields has no licence, activation or update server.
 *
 * The rest of the code, and some add-ons, still ask these questions, so they are
 * answered here: every feature is available and nothing contacts an outside server.
 * To add your own update service later, this is the place to do it.
 *
 * @package Weavit Fields
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function acf_pro_is_license_active( $status = array() ) {
	return true;
}

function acf_pro_is_license_expired( $status = array() ) {
	return false;
}

function acf_pro_was_license_refunded( $status = array() ) {
	return false;
}

function acf_pro_is_updates_page_visible() {
	return false;
}

function acf_pro_get_license() {
	return false;
}

function acf_pro_get_license_key( $skip_url_check = false ) {
	return false;
}

function acf_pro_get_license_status( $force_check = false ) {
	return array(
		'status' => 'active',
		'name'   => 'Weavit Fields',
		'expiry' => '',
	);
}

function acf_pro_get_manage_license_url( $status = array() ) {
	return '';
}

function acf_pro_is_legacy_multisite( array $status = array() ) {
	return false;
}

/** Add-ons call this to register their own updates; there is nothing to register with. */
function acf_register_plugin_update( $plugin ) {}

/** Number of registered blocks, used by Site Health. */
function acf_pro_get_registered_block_count() {
	return acf_get_store( 'block-types' )->count();
}
