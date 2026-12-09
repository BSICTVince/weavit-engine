<?php
/**
 * Newsletter > Mailchimp connection. Paste a Mailchimp API key, press Connect, and the site asks Mailchimp for the
 * audiences on that account, so nobody has to dig out a List ID: pick an audience from the dropdown and save.
 *
 *   key  ->  GET /lists  ->  audience dropdown  ->  list id saved
 *   a confirmed subscriber  ->  added to the chosen audience (with optional tags)
 *
 * Other code (a theme's own signup or enquiry form) can add people with:
 *   weavit_mailchimp_subscribe( $email, array( 'first_name' => 'Sam' ), array( 'Website enquiry', 'Payroll' ) );
 * It returns true, or a WP_Error whose message is safe to show to an admin. It does nothing (WP_Error
 * 'weavit_mc_not_ready') until a key and an audience are saved.
 *
 * The key is stored in one option and never printed back: the screen only shows its last four characters.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WEAVIT_MAILCHIMP_OPTION', 'weavit_mailchimp' );

/* ---------------------------------------------------------------------
 * 1. Settings and the Mailchimp API
 * ------------------------------------------------------------------- */

function weavit_mailchimp_defaults() {
	return array(
		'api_key'    => '',
		'server'     => '',
		'list_id'    => '',
		'list_name'  => '',
		'lists'      => array(), // Cache of the audiences last fetched: array( array( 'id', 'name', 'members' ) ).
		'merge_tags' => array(), // Cache of the chosen audience's merge fields: array( 'list' => id, 'tags' => array( 'FNAME', ... ) ).
		'last_error' => '',
	);
}

function weavit_mailchimp_settings() {
	return wp_parse_args( (array) get_option( WEAVIT_MAILCHIMP_OPTION, array() ), weavit_mailchimp_defaults() );
}

function weavit_mailchimp_save( $changes ) {
	update_option( WEAVIT_MAILCHIMP_OPTION, array_merge( weavit_mailchimp_settings(), (array) $changes ), false );
}

/** The datacentre at the end of a key ("abc123-us21" gives "us21"), or '' if the key doesn't look right. */
function weavit_mailchimp_server_from_key( $key ) {
	$pos = strrpos( (string) $key, '-' );
	if ( false === $pos ) {
		return '';
	}
	$server = strtolower( substr( $key, $pos + 1 ) );
	return preg_match( '/^[a-z]{2}\d{1,3}$/', $server ) ? $server : '';
}

/** Whether a key and an audience are saved, so people can be added. */
function weavit_mailchimp_ready() {
	$s = weavit_mailchimp_settings();
	return '' !== $s['api_key'] && '' !== $s['server'] && '' !== $s['list_id'];
}

/**
 * Calls the Mailchimp Marketing API. Returns the decoded body (array) or a WP_Error.
 * Error messages are plain English and never contain the key.
 */
function weavit_mailchimp_request( $method, $path, $body = null, $key = null, $server = null ) {
	$s      = weavit_mailchimp_settings();
	$key    = null === $key ? $s['api_key'] : $key;
	$server = null === $server ? $s['server'] : $server;
	if ( '' === $key || '' === $server ) {
		return new WP_Error( 'weavit_mc_no_key', 'No Mailchimp API key is saved yet.' );
	}

	$args = array(
		'method'  => $method,
		'timeout' => 15,
		'headers' => array(
			'Authorization' => 'Basic ' . base64_encode( 'weavit:' . $key ),
			'Content-Type'  => 'application/json',
			'Accept'        => 'application/json',
		),
	);
	if ( null !== $body ) {
		$args['body'] = wp_json_encode( $body );
	}

	$response = wp_remote_request( 'https://' . $server . '.api.mailchimp.com/3.0' . $path, $args );
	if ( is_wp_error( $response ) ) {
		return new WP_Error( 'weavit_mc_connection', 'Couldn\'t reach Mailchimp just now. Check the server is online and try again.' );
	}

	$code = (int) wp_remote_retrieve_response_code( $response );
	$data = json_decode( wp_remote_retrieve_body( $response ), true );
	$data = is_array( $data ) ? $data : array();

	if ( 401 === $code || 403 === $code ) {
		return new WP_Error( 'weavit_mc_auth', 'Mailchimp didn\'t accept that API key. Check it was copied in full, with the part after the dash (for example -us21).' );
	}
	if ( $code < 200 || $code >= 300 ) {
		$detail = isset( $data['detail'] ) ? wp_strip_all_tags( (string) $data['detail'] ) : 'Mailchimp returned an error (' . $code . ').';
		return new WP_Error( 'weavit_mc_api', $detail, array( 'status' => $code ) );
	}
	return $data;
}

/** Fetches the audiences for a key (or the saved key). Returns array( array( 'id', 'name', 'members' ) ) or a WP_Error. */
function weavit_mailchimp_fetch_lists( $key = null, $server = null ) {
	$data = weavit_mailchimp_request( 'GET', '/lists?count=100&fields=lists.id,lists.name,lists.stats.member_count', null, $key, $server );
	if ( is_wp_error( $data ) ) {
		return $data;
	}
	$lists = array();
	foreach ( (array) ( $data['lists'] ?? array() ) as $l ) {
		if ( ! empty( $l['id'] ) ) {
			$lists[] = array(
				'id'      => sanitize_text_field( $l['id'] ),
				'name'    => sanitize_text_field( $l['name'] ?? $l['id'] ),
				'members' => (int) ( $l['stats']['member_count'] ?? 0 ),
			);
		}
	}
	return $lists;
}

/**
 * The merge field tags (FNAME, LNAME, PHONE...) that exist on the saved audience. Cached per audience; "Refresh
 * audiences" clears the cache. If Mailchimp can't be asked, only the two every audience starts with are assumed.
 */
function weavit_mailchimp_merge_tags() {
	$s = weavit_mailchimp_settings();
	if ( ! empty( $s['merge_tags']['list'] ) && $s['merge_tags']['list'] === $s['list_id'] && ! empty( $s['merge_tags']['tags'] ) ) {
		return $s['merge_tags']['tags'];
	}
	$data = weavit_mailchimp_request( 'GET', '/lists/' . rawurlencode( $s['list_id'] ) . '/merge-fields?count=100&fields=merge_fields.tag' );
	if ( is_wp_error( $data ) ) {
		return array( 'FNAME', 'LNAME' );
	}
	$tags = array();
	foreach ( (array) ( $data['merge_fields'] ?? array() ) as $f ) {
		if ( ! empty( $f['tag'] ) ) {
			$tags[] = strtoupper( sanitize_text_field( $f['tag'] ) );
		}
	}
	if ( $tags ) {
		weavit_mailchimp_save( array( 'merge_tags' => array( 'list' => $s['list_id'], 'tags' => $tags ) ) );
	}
	return $tags ?: array( 'FNAME', 'LNAME' );
}

/**
 * Asks Mailchimp directly about one address in the saved audience.
 * Returns 'subscribed', 'unsubscribed', 'pending', 'cleaned', 'archived' (removed), 'not_found', or a WP_Error if
 * Mailchimp couldn't be asked.
 */
function weavit_mailchimp_member_status( $email ) {
	if ( ! weavit_mailchimp_ready() ) {
		return new WP_Error( 'weavit_mc_not_ready', 'Mailchimp isn\'t connected yet.' );
	}
	$s    = weavit_mailchimp_settings();
	$data = weavit_mailchimp_request( 'GET', '/lists/' . rawurlencode( $s['list_id'] ) . '/members/' . md5( strtolower( trim( $email ) ) ) . '?fields=status' );
	if ( is_wp_error( $data ) ) {
		$err = $data->get_error_data();
		return ( is_array( $err ) && 404 === (int) ( $err['status'] ?? 0 ) ) ? 'not_found' : $data;
	}
	return isset( $data['status'] ) ? sanitize_key( $data['status'] ) : 'unknown';
}

/**
 * Removes one address from the saved audience. Mailchimp archives them (they stay in Mailchimp's records, no longer
 * receive email, and can be added again later). Returns true or a WP_Error.
 */
function weavit_mailchimp_remove( $email ) {
	if ( ! weavit_mailchimp_ready() ) {
		return new WP_Error( 'weavit_mc_not_ready', 'Mailchimp isn\'t connected yet.' );
	}
	$s   = weavit_mailchimp_settings();
	$res = weavit_mailchimp_request( 'DELETE', '/lists/' . rawurlencode( $s['list_id'] ) . '/members/' . md5( strtolower( trim( $email ) ) ) );
	if ( is_wp_error( $res ) ) {
		$err = $res->get_error_data();
		return ( is_array( $err ) && 404 === (int) ( $err['status'] ?? 0 ) ) ? true : $res; // Already not there.
	}
	return true;
}

/**
 * Adds (or updates) one person in the saved audience.
 *
 * Safe to call again for the same person: they are matched by email, never duplicated, and someone who unsubscribed
 * stays unsubscribed (status_if_new only applies to people who are not in the audience yet). Tags are added on top of
 * any they already have; none are removed. Merge fields the audience doesn't have are skipped, not sent.
 *
 * @param string $email   Address to add.
 * @param array  $fields  Optional: first_name, last_name, phone.
 * @param array  $tags    Optional: tag names to apply (created in Mailchimp if new).
 * @return true|WP_Error
 */
function weavit_mailchimp_subscribe( $email, $fields = array(), $tags = array() ) {
	if ( ! weavit_mailchimp_ready() ) {
		return new WP_Error( 'weavit_mc_not_ready', 'Mailchimp isn\'t connected yet.' );
	}
	$email = sanitize_email( $email );
	if ( ! is_email( $email ) ) {
		return new WP_Error( 'weavit_mc_email', 'That email address isn\'t valid.' );
	}

	$s     = weavit_mailchimp_settings();
	$merge = array();
	if ( ! empty( $fields['first_name'] ) ) { $merge['FNAME'] = sanitize_text_field( $fields['first_name'] ); }
	if ( ! empty( $fields['last_name'] ) )  { $merge['LNAME'] = sanitize_text_field( $fields['last_name'] ); }
	if ( ! empty( $fields['phone'] ) )      { $merge['PHONE'] = sanitize_text_field( $fields['phone'] ); }

	$body = array(
		'email_address' => $email,
		'status_if_new' => 'subscribed', // Only called once consent is given (confirmed signup / ticked box).
	);
	$merge = array_intersect_key( $merge, array_flip( weavit_mailchimp_merge_tags() ) );
	if ( $merge ) {
		$body['merge_fields'] = $merge;
	}
	$tags = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', (array) $tags ) ) ) );

	$member = '/lists/' . rawurlencode( $s['list_id'] ) . '/members/' . md5( strtolower( $email ) );
	$status = weavit_mailchimp_member_status( $email );
	if ( in_array( $status, array( 'unsubscribed', 'cleaned' ), true ) ) { // They opted out (or the address bounced): never add them back.
		return new WP_Error( 'weavit_mc_unsubscribed', 'That address is marked ' . $status . ' in Mailchimp, so it was not added again.' );
	}
	if ( 'archived' === $status ) { // Removed earlier: bring them back.
		$body['status'] = 'subscribed';
	}
	$result = weavit_mailchimp_request( 'PUT', $member, $body );
	if ( is_wp_error( $result ) ) {
		weavit_mailchimp_save( array( 'last_error' => gmdate( 'Y-m-d H:i' ) . ' UTC: ' . $result->get_error_message() ) );
		return $result;
	}
	$problem = '';
	if ( $tags ) { // Tags go through their own call, which only adds: a PUT with tags can replace the ones already there.
		$tagged = array();
		foreach ( $tags as $t ) {
			$tagged[] = array( 'name' => $t, 'status' => 'active' );
		}
		$res = weavit_mailchimp_request( 'POST', $member . '/tags', array( 'tags' => $tagged ) );
		if ( is_wp_error( $res ) ) {
			$problem = gmdate( 'Y-m-d H:i' ) . ' UTC: added, but the tags failed: ' . $res->get_error_message();
		}
	}
	if ( $problem || '' !== $s['last_error'] ) {
		weavit_mailchimp_save( array( 'last_error' => $problem ) );
	}
	return true;
}

/* ---------------------------------------------------------------------
 * 2. Newsletter signups: add each confirmed subscriber (confirmation step is in newsletter-confirm.php)
 * ------------------------------------------------------------------- */

add_action( 'weavit_newsletter_confirmed', function ( $entry_id, $email ) {
	if ( ! weavit_mailchimp_ready() || ! apply_filters( 'weavit_mailchimp_add_newsletter_signups', true, $entry_id ) ) {
		return;
	}
	$form_id = (int) get_post_meta( $entry_id, '_bootg_entry_form_id', true );
	$data    = (array) get_post_meta( $entry_id, '_bootg_entry_data', true );
	$tags    = weavit_mailchimp_tags_for_entry( $form_id, $data );
	if ( null === $tags ) { // Mailchimp is switched off for this form.
		return;
	}
	$result = weavit_mailchimp_subscribe( $email, weavit_mailchimp_fields_from_entry( $form_id, $data ), $tags );
	update_post_meta( $entry_id, '_weavit_mc_status', is_wp_error( $result ) ? 'failed' : 'added' );
}, 10, 2 );

/* ---------------------------------------------------------------------
 * 2b. Per-form Mailchimp settings: tags and rules live in each form (Weavit > Forms > edit), so they can be changed any time
 * ------------------------------------------------------------------- */

/** True for the system newsletter form (its signups are added after the confirmation click, not on submit). */
function weavit_mailchimp_is_newsletter_form( $form_id ) {
	return function_exists( 'weavit_newsletter_form_slug' ) && (int) $form_id === (int) bootg_get_system_form_id( weavit_newsletter_form_slug() );
}

/** Cleans a Mailchimp settings array (from a form post or saved data). */
function weavit_mailchimp_clean_form_settings( $in ) {
	$in    = (array) $in;
	$out   = array(
		'enabled'       => ! empty( $in['mc_enabled'] ) || ( isset( $in['enabled'] ) && $in['enabled'] ),
		'tags'          => '',
		'consent_field' => sanitize_key( $in['mc_consent_field'] ?? ( $in['consent_field'] ?? '' ) ),
		'rules'         => array(),
	);
	$tags = sanitize_text_field( (string) ( $in['mc_tags'] ?? ( $in['tags'] ?? '' ) ) );
	$out['tags'] = implode( ', ', array_values( array_unique( array_filter( array_map( 'trim', explode( ',', $tags ) ) ) ) ) );
	if ( isset( $in['mc_rule_field'] ) && is_array( $in['mc_rule_field'] ) ) {
		$fields = $in['mc_rule_field']; $values = (array) ( $in['mc_rule_value'] ?? array() ); $rtags = (array) ( $in['mc_rule_tag'] ?? array() );
		foreach ( $fields as $i => $f ) {
			$out['rules'][] = array( 'field' => sanitize_key( $f ), 'value' => sanitize_text_field( $values[ $i ] ?? '' ), 'tag' => sanitize_text_field( $rtags[ $i ] ?? '' ) );
		}
	} elseif ( ! empty( $in['rules'] ) && is_array( $in['rules'] ) ) {
		foreach ( $in['rules'] as $r ) {
			$out['rules'][] = array( 'field' => sanitize_key( $r['field'] ?? '' ), 'value' => sanitize_text_field( $r['value'] ?? '' ), 'tag' => sanitize_text_field( $r['tag'] ?? '' ) );
		}
	}
	// A rule needs a field, and either a value + tag, or a blank value (meaning: use the answer itself as the tag).
	$out['rules'] = array_values( array_filter( $out['rules'], function ( $r ) {
		return '' !== $r['field'] && ( '' === $r['value'] || '' !== $r['tag'] );
	} ) );
	return $out;
}

/** The Mailchimp settings for a form. The newsletter form defaults to on, with the tag "subscribe", until someone changes it. */
function weavit_mailchimp_form_config( $form_id ) {
	$saved = get_post_meta( $form_id, '_bootg_form_settings', true );
	if ( is_array( $saved ) && isset( $saved['mailchimp'] ) ) {
		return wp_parse_args( (array) $saved['mailchimp'], array( 'enabled' => false, 'tags' => '', 'consent_field' => '', 'rules' => array() ) );
	}
	$is_nl = weavit_mailchimp_is_newsletter_form( $form_id );
	return array( 'enabled' => $is_nl, 'tags' => $is_nl ? 'subscribe' : '', 'consent_field' => '', 'rules' => array() );
}

function weavit_mailchimp_row_value( $data, $label ) {
	foreach ( (array) $data as $row ) {
		if ( isset( $row['label'] ) && (string) $row['label'] === (string) $label ) {
			return trim( (string) ( $row['value'] ?? '' ) );
		}
	}
	return '';
}

/** The label of a field in the form's current layout, from its id (so renaming a label never breaks a rule). */
function weavit_mailchimp_label_for( $form_id, $field_id ) {
	foreach ( bootg_get_form_schema( $form_id ) as $f ) {
		if ( $f['field_id'] === $field_id ) {
			return $f['label'];
		}
	}
	return '';
}

/**
 * The tags to apply for one submission, or null when this person should not be added (Mailchimp off for the form,
 * or the consent tick wasn't ticked).
 */
function weavit_mailchimp_tags_for_entry( $form_id, $data ) {
	$cfg = weavit_mailchimp_form_config( $form_id );
	if ( empty( $cfg['enabled'] ) ) {
		return null;
	}
	if ( '' !== $cfg['consent_field'] ) {
		$v = strtolower( weavit_mailchimp_row_value( $data, weavit_mailchimp_label_for( $form_id, $cfg['consent_field'] ) ) );
		if ( '' === $v || in_array( $v, array( '0', 'no', 'false' ), true ) ) {
			return null;
		}
	}
	$tags = array_filter( array_map( 'trim', explode( ',', (string) $cfg['tags'] ) ) );
	foreach ( (array) $cfg['rules'] as $r ) {
		$answer = weavit_mailchimp_row_value( $data, weavit_mailchimp_label_for( $form_id, $r['field'] ) );
		if ( '' === $answer ) {
			continue;
		}
		if ( '' === $r['value'] ) { // Blank "when" = every answer becomes a tag (e.g. each ticked box).
			foreach ( explode( ',', $answer ) as $a ) {
				$tags[] = trim( $a );
			}
		} elseif ( false !== stripos( $answer, $r['value'] ) && '' !== $r['tag'] ) {
			$tags[] = $r['tag'];
		}
	}
	return array_values( array_unique( array_filter( $tags ) ) );
}

/** FNAME / LNAME / PHONE guessed from the entry's fields (by label, and the phone field type). */
function weavit_mailchimp_fields_from_entry( $form_id, $data ) {
	$out = array();
	foreach ( bootg_get_form_schema( $form_id ) as $f ) {
		$v = weavit_mailchimp_row_value( $data, $f['label'] );
		if ( '' === $v ) {
			continue;
		}
		if ( preg_match( '/^(first )?name$|first name/i', $f['label'] ) && empty( $out['first_name'] ) ) { $out['first_name'] = $v; }
		elseif ( preg_match( '/last name|surname/i', $f['label'] ) ) { $out['last_name'] = $v; }
		elseif ( 'tel' === $f['type'] && empty( $out['phone'] ) ) { $out['phone'] = $v; }
	}
	return $out;
}

/** Any other form with Mailchimp switched on adds the person as soon as it is submitted (the newsletter waits for its confirmation click). */
add_action( 'bootg_form_entry_saved', function ( $entry_id, $form_id, $data ) {
	if ( weavit_mailchimp_is_newsletter_form( $form_id ) || ! weavit_mailchimp_ready() ) {
		return;
	}
	$tags = weavit_mailchimp_tags_for_entry( $form_id, $data );
	if ( null === $tags ) {
		return;
	}
	$email = '';
	foreach ( (array) $data as $row ) {
		if ( isset( $row['value'] ) && is_email( $row['value'] ) ) { $email = $row['value']; break; }
	}
	if ( ! $email ) {
		return;
	}
	$result = weavit_mailchimp_subscribe( $email, weavit_mailchimp_fields_from_entry( $form_id, $data ), $tags );
	update_post_meta( $entry_id, '_weavit_mc_status', is_wp_error( $result ) ? 'failed' : 'added' );
}, 20, 3 );

/** The "Mailchimp" section on the form builder page. */
add_action( 'bootg_form_builder_after_settings', function ( $form_id, $settings, $fields ) {
	$cfg = $form_id ? weavit_mailchimp_form_config( $form_id ) : array( 'enabled' => false, 'tags' => '', 'consent_field' => '', 'rules' => array() );
	$nl  = $form_id && weavit_mailchimp_is_newsletter_form( $form_id );
	$opts = '';
	$field_opts = function ( $selected ) use ( $fields ) {
		$h = '<option value="">Choose a field&hellip;</option>';
		foreach ( (array) $fields as $f ) {
			$h .= '<option value="' . esc_attr( $f['field_id'] ) . '"' . selected( $selected, $f['field_id'], false ) . '>' . esc_html( $f['label'] ) . '</option>';
		}
		return $h;
	};
	?>
	<div class="bootg-builder-settings" id="weavit-mc-section">
		<h3>Mailchimp</h3>
		<input type="hidden" name="mc_present" value="1">
		<?php if ( ! weavit_mailchimp_ready() ) : ?>
			<p class="bootg-hint">Mailchimp isn't connected yet. Connect it on <a href="<?php echo esc_url( admin_url( 'admin.php?page=weavit-newsletter' ) ); ?>">Weavit &rarr; Newsletter</a>. These settings are saved now and start working once it is.</p>
		<?php endif; ?>
		<label class="bootg-toggle-row">
			<span class="bootg-toggle"><input type="checkbox" name="mc_enabled" value="1" <?php checked( ! empty( $cfg['enabled'] ) ); ?>><span class="bootg-toggle-slider"></span></span>
			Add people who submit this form to Mailchimp
		</label>
		<?php if ( $nl ) : ?><p class="bootg-hint">For the newsletter, people are added after they click the link in the confirmation email.</p><?php endif; ?>
		<div class="bootg-field-row">
			<label for="mc_tags">Tags for everyone added (separate with commas)</label>
			<input type="text" id="mc_tags" name="mc_tags" class="bootg-input" value="<?php echo esc_attr( $cfg['tags'] ); ?>" placeholder="subscribe">
		</div>
		<div class="bootg-field-row">
			<label for="mc_consent_field">Only add people who tick this box (leave on "Everyone" to add all)</label>
			<select id="mc_consent_field" name="mc_consent_field" class="bootg-input">
				<option value="">Everyone who submits</option>
				<?php foreach ( (array) $fields as $f ) : if ( 'checkbox' !== $f['type'] ) { continue; } ?>
					<option value="<?php echo esc_attr( $f['field_id'] ); ?>" <?php selected( $cfg['consent_field'], $f['field_id'] ); ?>><?php echo esc_html( $f['label'] ); ?></option>
				<?php endforeach; ?>
			</select>
		</div>
		<div class="bootg-field-row">
			<label>Extra tags from the answers</label>
			<p class="bootg-hint" style="margin:0 0 6px;">Leave "When the answer contains" blank to use each answer as a tag (a ticked box named Payroll becomes the tag Payroll). Or type the words to look for, and the tag to add. You can rename any tag here whenever you like; it applies to new submissions. After adding fields above, save the form once so they appear in these lists.</p>
			<table class="widefat" id="mc-rules" style="max-width:760px;"><thead><tr><th>Field</th><th>When the answer contains</th><th>Tag</th><th></th></tr></thead><tbody>
				<?php foreach ( (array) $cfg['rules'] as $r ) : ?>
					<tr><td><select name="mc_rule_field[]"><?php echo $field_opts( $r['field'] ); // phpcs:ignore ?></select></td><td><input type="text" name="mc_rule_value[]" value="<?php echo esc_attr( $r['value'] ); ?>" placeholder="(blank: use the answer)"></td><td><input type="text" name="mc_rule_tag[]" value="<?php echo esc_attr( $r['tag'] ); ?>"></td><td><button type="button" class="button mc-rule-del">Remove</button></td></tr>
				<?php endforeach; ?>
			</tbody></table>
			<p><button type="button" class="button" id="mc-rule-add">Add a tag rule</button></p>
			<template id="mc-rule-tpl"><tr><td><select name="mc_rule_field[]"><?php echo $field_opts( '' ); // phpcs:ignore ?></select></td><td><input type="text" name="mc_rule_value[]" placeholder="(blank: use the answer)"></td><td><input type="text" name="mc_rule_tag[]"></td><td><button type="button" class="button mc-rule-del">Remove</button></td></tr></template>
		</div>
		<script>
		(function () {
			var body = document.querySelector('#mc-rules tbody'), tpl = document.getElementById('mc-rule-tpl');
			document.getElementById('mc-rule-add').addEventListener('click', function () { body.appendChild(tpl.content.cloneNode(true)); });
			body.addEventListener('click', function (e) { if (e.target.classList.contains('mc-rule-del')) { e.target.closest('tr').remove(); } });
		})();
		</script>
	</div>
	<?php
}, 10, 3 );

/* ---------------------------------------------------------------------
 * 3. Admin actions: connect, choose audience, refresh, disconnect
 * ------------------------------------------------------------------- */

function weavit_mailchimp_back( $code ) {
	return add_query_arg( array( 'page' => 'weavit-newsletter', 'mc' => $code ), admin_url( 'admin.php' ) ) . '#weavit-mailchimp';
}

function weavit_mailchimp_guard( $action ) {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Not allowed.' );
	}
	check_admin_referer( $action );
}

add_action( 'admin_post_weavit_mailchimp_connect', function () {
	weavit_mailchimp_guard( 'weavit_mailchimp_connect' );
	$key    = trim( sanitize_text_field( wp_unslash( $_POST['mc_api_key'] ?? '' ) ) );
	$server = weavit_mailchimp_server_from_key( $key );
	if ( '' === $key || '' === $server ) {
		wp_safe_redirect( weavit_mailchimp_back( 'badkey' ) );
		exit;
	}
	$lists = weavit_mailchimp_fetch_lists( $key, $server );
	if ( is_wp_error( $lists ) ) {
		set_transient( 'weavit_mc_notice_' . get_current_user_id(), $lists->get_error_message(), 60 );
		wp_safe_redirect( weavit_mailchimp_back( 'error' ) );
		exit;
	}
	$old     = weavit_mailchimp_settings();
	$keep    = $old['server'] === $server && '' !== $old['list_id'] && in_array( $old['list_id'], wp_list_pluck( $lists, 'id' ), true );
	$only    = 1 === count( $lists ); // One audience on the account: pick it for them.
	$chosen  = $keep ? array( $old['list_id'], $old['list_name'] ) : ( $only ? array( $lists[0]['id'], $lists[0]['name'] ) : array( '', '' ) );
	weavit_mailchimp_save( array(
		'api_key'    => $key,
		'server'     => $server,
		'lists'      => $lists,
		'list_id'    => $chosen[0],
		'list_name'  => $chosen[1],
		'last_error' => '',
	) );
	wp_safe_redirect( weavit_mailchimp_back( $lists ? 'connected' : 'nolists' ) );
	exit;
} );

add_action( 'admin_post_weavit_mailchimp_select', function () {
	weavit_mailchimp_guard( 'weavit_mailchimp_select' );
	$id = sanitize_text_field( wp_unslash( $_POST['mc_list_id'] ?? '' ) );
	$s  = weavit_mailchimp_settings();
	foreach ( $s['lists'] as $l ) {
		if ( $l['id'] === $id ) {
			weavit_mailchimp_save( array( 'list_id' => $l['id'], 'list_name' => $l['name'], 'merge_tags' => array() ) );
			wp_safe_redirect( weavit_mailchimp_back( 'selected' ) );
			exit;
		}
	}
	wp_safe_redirect( weavit_mailchimp_back( 'badlist' ) );
	exit;
} );

add_action( 'admin_post_weavit_mailchimp_refresh', function () {
	weavit_mailchimp_guard( 'weavit_mailchimp_refresh' );
	$lists = weavit_mailchimp_fetch_lists();
	if ( is_wp_error( $lists ) ) {
		set_transient( 'weavit_mc_notice_' . get_current_user_id(), $lists->get_error_message(), 60 );
		wp_safe_redirect( weavit_mailchimp_back( 'error' ) );
		exit;
	}
	$s   = weavit_mailchimp_settings();
	$ids = wp_list_pluck( $lists, 'id' );
	$chg = array( 'lists' => $lists, 'merge_tags' => array() );
	if ( $s['list_id'] && ! in_array( $s['list_id'], $ids, true ) ) { // The chosen audience no longer exists.
		$chg['list_id']   = '';
		$chg['list_name'] = '';
	}
	weavit_mailchimp_save( $chg );
	wp_safe_redirect( weavit_mailchimp_back( 'refreshed' ) );
	exit;
} );

add_action( 'admin_post_weavit_mailchimp_disconnect', function () {
	weavit_mailchimp_guard( 'weavit_mailchimp_disconnect' );
	delete_option( WEAVIT_MAILCHIMP_OPTION );
	wp_safe_redirect( weavit_mailchimp_back( 'disconnected' ) );
	exit;
} );

/* ---------------------------------------------------------------------
 * 4. The box on Weavit > Newsletter
 * ------------------------------------------------------------------- */

function weavit_mailchimp_render_box() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$s         = weavit_mailchimp_settings();
	$connected = '' !== $s['api_key'] && '' !== $s['server'];
	$mc        = sanitize_key( $_GET['mc'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification
	$notices   = array(
		'connected'    => array( 'success', 'Connected to Mailchimp. Choose the audience new subscribers should join.' ),
		'selected'     => array( 'success', 'Audience saved. New confirmed subscribers will be added to it.' ),
		'refreshed'    => array( 'success', 'Audience list refreshed.' ),
		'disconnected' => array( 'success', 'Mailchimp disconnected and the saved key removed.' ),
		'badkey'       => array( 'error', 'That doesn\'t look like a Mailchimp API key. It should end with a dash and a server name, such as -us21.' ),
		'badlist'      => array( 'error', 'Please choose one of the audiences in the list.' ),
		'nolists'      => array( 'warning', 'Connected, but this Mailchimp account has no audiences yet. Create one in Mailchimp, then press "Refresh audiences".' ),
	);
	$notice = null;
	if ( 'error' === $mc ) {
		$notice = array( 'error', (string) get_transient( 'weavit_mc_notice_' . get_current_user_id() ) ?: 'Something went wrong talking to Mailchimp.' );
		delete_transient( 'weavit_mc_notice_' . get_current_user_id() );
	} elseif ( isset( $notices[ $mc ] ) ) {
		$notice = $notices[ $mc ];
	}
	$post = esc_url( admin_url( 'admin-post.php' ) );
	?>
	<div id="weavit-mailchimp" style="max-width:860px;margin:24px 0;padding:18px 22px;background:#fff;border:1px solid #dcdcde;border-radius:6px;">
		<h2 style="margin-top:0;">Connect Newsletter Provider</h2>
		<?php if ( $notice ) : ?>
			<div class="notice notice-<?php echo esc_attr( $notice[0] ); ?> inline"><p><?php echo esc_html( $notice[1] ); ?></p></div>
		<?php endif; ?>

		<?php if ( ! $connected ) : ?>
			<form action="<?php echo $post; // phpcs:ignore ?>" method="post" autocomplete="off">
				<?php wp_nonce_field( 'weavit_mailchimp_connect' ); ?>
				<input type="hidden" name="action" value="weavit_mailchimp_connect">
				<div style="display:flex;gap:16px;flex-wrap:wrap;align-items:flex-end;">
					<label>Provider<br><select disabled style="min-width:200px;"><option>Mailchimp</option></select></label>
					<label>API Key<br><input type="password" name="mc_api_key" autocomplete="new-password" placeholder="xxxxxxxxxxxxxxxxxxxxxxxx-us21" style="min-width:320px;" required></label>
					<label>List ID<br><input type="text" disabled value="" placeholder="Fills in after you connect" style="min-width:200px;"></label>
				</div>
				<p class="description">In Mailchimp: Account &rarr; Extras &rarr; API keys &rarr; Create A Key. Paste it here and press Connect; we then fetch your audiences so you can pick one. No List ID to look up.</p>
				<?php submit_button( 'Connect', 'primary', 'submit', false ); ?>
			</form>
		<?php else : ?>
			<p>Connected to Mailchimp (key ending <code>&bull;&bull;&bull;&bull;<?php echo esc_html( substr( (string) strstr( $s['api_key'], '-', true ), -4 ) ); ?></code>, server <code><?php echo esc_html( $s['server'] ); ?></code>).
				<?php if ( $s['list_id'] ) : ?>
					New confirmed subscribers are added to <strong><?php echo esc_html( $s['list_name'] ?: $s['list_id'] ); ?></strong>.
				<?php else : ?>
					<strong style="color:#b32d2e;">No audience chosen yet, so nobody is being added.</strong>
				<?php endif; ?>
			</p>
			<form action="<?php echo $post; // phpcs:ignore ?>" method="post" style="margin:0 0 12px;">
				<?php wp_nonce_field( 'weavit_mailchimp_select' ); ?>
				<input type="hidden" name="action" value="weavit_mailchimp_select">
				<label for="mc_list_id"><strong>Audience</strong></label><br>
				<select id="mc_list_id" name="mc_list_id" style="min-width:320px;">
					<option value="">Choose an audience&hellip;</option>
					<?php foreach ( $s['lists'] as $l ) : ?>
						<option value="<?php echo esc_attr( $l['id'] ); ?>" <?php selected( $s['list_id'], $l['id'] ); ?>><?php echo esc_html( $l['name'] . ' (' . number_format_i18n( $l['members'] ) . ' contacts) - ID ' . $l['id'] ); ?></option>
					<?php endforeach; ?>
				</select>
				<?php submit_button( 'Save audience', 'primary', 'submit', false ); ?>
			</form>
			<p class="description" style="margin:0 0 12px;">Tags are set on each form: open <a href="<?php echo esc_url( admin_url( 'admin.php?page=bootg-forms' ) ); ?>">Weavit &rarr; Forms</a>, edit a form and use its Mailchimp section.</p>
			<div style="display:flex;gap:10px;flex-wrap:wrap;">
				<form action="<?php echo $post; // phpcs:ignore ?>" method="post">
					<?php wp_nonce_field( 'weavit_mailchimp_refresh' ); ?>
					<input type="hidden" name="action" value="weavit_mailchimp_refresh">
					<?php submit_button( 'Refresh audiences', 'secondary', 'submit', false ); ?>
				</form>
				<form action="<?php echo $post; // phpcs:ignore ?>" method="post" onsubmit="return confirm('Disconnect Mailchimp and remove the saved key? Existing Mailchimp contacts are not affected.');">
					<?php wp_nonce_field( 'weavit_mailchimp_disconnect' ); ?>
					<input type="hidden" name="action" value="weavit_mailchimp_disconnect">
					<?php submit_button( 'Disconnect', 'secondary', 'submit', false ); ?>
				</form>
			</div>
			<?php if ( $s['last_error'] ) : ?>
				<p style="color:#b32d2e;margin-bottom:0;">Last problem adding someone: <?php echo esc_html( $s['last_error'] ); ?></p>
			<?php endif; ?>
		<?php endif; ?>
	</div>
	<?php
}
