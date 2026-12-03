<?php
/**
 * Read-only feed of form entries for the client task tracker (its Inquiries tab):
 *   GET /wp-json/weavit/v1/form-entries?after=<entry id>&limit=<1-200>
 * Administrators only (the tracker signs in with an application password). Entries come back oldest first,
 * after the given id, so the tracker can pick up only what is new. Nothing here changes or deletes anything.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'rest_api_init', function () {
	register_rest_route( 'weavit/v1', '/form-entries', array(
		'methods'             => 'GET',
		'permission_callback' => function () {
			return current_user_can( 'manage_options' );
		},
		'args'                => array(
			'after' => array( 'default' => 0, 'sanitize_callback' => 'absint' ),
			'limit' => array( 'default' => 100, 'sanitize_callback' => 'absint' ),
		),
		'callback'            => 'weavit_rest_form_entries',
	) );
} );

function weavit_rest_form_entries( WP_REST_Request $request ) {
	global $wpdb;
	$after = (int) $request->get_param( 'after' );
	$limit = max( 1, min( 200, (int) $request->get_param( 'limit' ) ) );

	// Entry ids only go up, so "after this id" never misses or repeats an entry.
	$ids = $wpdb->get_col( $wpdb->prepare(
		"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'bootg_form_entry' AND post_status = 'publish' AND ID > %d ORDER BY ID ASC LIMIT %d",
		$after,
		$limit
	) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

	$titles  = array();
	$entries = array();
	foreach ( $ids as $id ) {
		$id      = (int) $id;
		$form_id = (int) get_post_meta( $id, '_bootg_entry_form_id', true );
		if ( ! isset( $titles[ $form_id ] ) ) {
			$titles[ $form_id ] = $form_id ? get_the_title( $form_id ) : '';
		}
		$fields = array();
		foreach ( (array) bootg_get_entry_data( $id ) as $row ) {
			if ( is_array( $row ) && isset( $row['label'] ) ) {
				$fields[] = array( 'label' => (string) $row['label'], 'value' => is_scalar( $row['value'] ?? '' ) ? (string) ( $row['value'] ?? '' ) : wp_json_encode( $row['value'] ) );
			}
		}
		$entries[] = array(
			'id'           => $id,
			'form_id'      => $form_id,
			'form_title'   => $titles[ $form_id ],
			'fields'       => $fields,
			'submitted_at' => get_post_time( 'c', true, $id ),
		);
	}

	return rest_ensure_response( array(
		'entries' => $entries,
		'last_id' => $ids ? (int) end( $ids ) : $after,
	) );
}
