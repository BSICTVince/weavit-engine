<?php
/**
 * Forms engine — submission handling. One shared admin-post handler
 * processes every form (form_id travels as a hidden field), storing each
 * submission as a bootg_form_entry post and optionally emailing a
 * notification via wp_mail() (see inc/smtp-settings.php).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'admin_post_bootg_form_submit', 'bootg_handle_form_submit' );
add_action( 'admin_post_nopriv_bootg_form_submit', 'bootg_handle_form_submit' );

/**
 * Reads and checks a submission against the form's saved fields. Shared by the plugin's own submit handler and by
 * themes that submit by AJAX, so the Forms screen is the one place that says what a form asks and what is required.
 *
 * @param int   $form_id Form post ID.
 * @param array $posted  Unslashed values keyed by field_id (an array of strings for a checkbox group).
 * @return array { valid: bool, data: rows of label/value, values: field_id => value, errors: field_id => message }
 */
function bootg_collect_form_data( $form_id, $posted ) {
	$data   = array();
	$values = array();
	$errors = array();

	foreach ( bootg_get_form_schema( $form_id ) as $field ) {
		$id      = $field['field_id'];
		$raw     = $posted[ $id ] ?? '';
		$options = (array) ( $field['options'] ?? array() );
		$req     = ! empty( $field['required'] );
		$type    = $field['type'];

		if ( 'checkbox' === $type ) {
			$value = ! empty( $raw ) ? 'Yes' : 'No';
			if ( $req && 'Yes' !== $value ) {
				$errors[ $id ] = 'required';
			}
		} elseif ( 'checkbox_group' === $type ) {
			$picked = array_values( array_intersect( $options, array_map( 'sanitize_text_field', (array) $raw ) ) );
			$value  = implode( ', ', $picked );
			if ( $req && ! $picked ) {
				$errors[ $id ] = 'required';
			}
		} elseif ( 'radio' === $type ) {
			$value = in_array( (string) $raw, $options, true ) ? (string) $raw : '';
			if ( $req && '' === $value ) {
				$errors[ $id ] = 'required';
			}
		} elseif ( 'textarea' === $type ) {
			$value = sanitize_textarea_field( is_array( $raw ) ? '' : $raw );
		} elseif ( 'email' === $type ) {
			$value = sanitize_email( is_array( $raw ) ? '' : $raw );
			if ( $req && ! is_email( $value ) ) {
				$errors[ $id ] = 'invalid';
			}
		} else {
			$value = sanitize_text_field( is_array( $raw ) ? '' : $raw );
		}

		if ( $req && ! isset( $errors[ $id ] ) && ! in_array( $type, array( 'checkbox', 'checkbox_group', 'radio' ), true ) && '' === trim( (string) $value ) ) {
			$errors[ $id ] = 'required';
		}

		$values[ $id ] = $value;
		$data[]        = array( 'label' => $field['label'], 'value' => $value );
	}

	return array( 'valid' => ! $errors, 'data' => $data, 'values' => $values, 'errors' => $errors );
}

function bootg_handle_form_submit() {
	$form_id     = absint( $_POST['bootg_form_id'] ?? 0 );
	$redirect_to = isset( $_POST['redirect_to'] ) ? esc_url_raw( wp_unslash( $_POST['redirect_to'] ) ) : home_url( '/' );
	$back        = add_query_arg( array( 'bootg_form' => $form_id ), $redirect_to );

	$form = get_post( $form_id );
	if ( ! $form || 'bootg_form' !== $form->post_type ) {
		wp_safe_redirect( add_query_arg( 'status', 'error', $back ) );
		exit;
	}

	if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( $_POST['_wpnonce'], 'bootg_form_submit_' . $form_id ) ) {
		wp_safe_redirect( add_query_arg( 'status', 'error', $back ) );
		exit;
	}

	// Honeypot: silently "succeed" without saving anything.
	if ( ! empty( $_POST['website'] ) ) {
		wp_safe_redirect( add_query_arg( 'status', 'success', $back ) );
		exit;
	}

	if ( ! bootg_verify_recaptcha( bootg_get_submitted_recaptcha_token() ) ) {
		wp_safe_redirect( add_query_arg( 'status', 'recaptcha', $back ) );
		exit;
	}

	$result   = bootg_collect_form_data( $form_id, wp_unslash( (array) ( $_POST['bootg_field'] ?? array() ) ) );
	$data     = $result['data'];
	$is_valid = $result['valid'];

	if ( ! $is_valid ) {
		wp_safe_redirect( add_query_arg( 'status', 'error', $back ) );
		exit;
	}

	$entry_id = wp_insert_post( array(
		'post_type'   => 'bootg_form_entry',
		'post_status' => 'publish',
		/* translators: %s: form title */
		'post_title'  => sprintf( '%s — %s', $form->post_title, current_time( 'Y-m-d H:i:s' ) ),
	), true );

	if ( ! is_wp_error( $entry_id ) ) {
		update_post_meta( $entry_id, '_bootg_entry_form_id', $form_id );
		update_post_meta( $entry_id, '_bootg_entry_data', $data );

		/**
		 * Fires once a submission has been saved as an entry.
		 *
		 * @param int   $entry_id The new entry's post ID.
		 * @param int   $form_id  The form it was submitted through.
		 * @param array $data     Rows of array( 'label' => ..., 'value' => ... ).
		 */
		do_action( 'bootg_form_entry_saved', $entry_id, $form_id, $data );

		$settings = bootg_get_form_settings( $form_id );
		if ( ! empty( $settings['notify_enabled'] ) ) {
			$to = $settings['notify_email'] ?: ( bootg_get_option( 'email' ) ?: get_option( 'admin_email' ) );
			weavit_email_form_notify( $to, $form, $data ); // Wording: Weavit > Email Templates ("Form submission notice").
		}
	}

	wp_safe_redirect( add_query_arg( 'status', 'success', $back ) );
	exit;
}
