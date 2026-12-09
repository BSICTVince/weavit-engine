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
		return new WP_Error( 'weavit_mc_api', $detail );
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
 * Adds (or updates) one person in the saved audience.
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
	if ( $merge ) {
		$body['merge_fields'] = $merge;
	}
	$tags = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', (array) $tags ) ) ) );
	if ( $tags ) {
		$body['tags'] = $tags;
	}

	$result = weavit_mailchimp_request( 'PUT', '/lists/' . rawurlencode( $s['list_id'] ) . '/members/' . md5( strtolower( $email ) ), $body );
	if ( is_wp_error( $result ) ) {
		weavit_mailchimp_save( array( 'last_error' => gmdate( 'Y-m-d H:i' ) . ' UTC: ' . $result->get_error_message() ) );
		return $result;
	}
	if ( '' !== $s['last_error'] ) {
		weavit_mailchimp_save( array( 'last_error' => '' ) );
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
	$result = weavit_mailchimp_subscribe( $email, array(), apply_filters( 'weavit_mailchimp_newsletter_tags', array( 'Newsletter' ), $entry_id ) );
	update_post_meta( $entry_id, '_weavit_mc_status', is_wp_error( $result ) ? 'failed' : 'added' );
}, 10, 2 );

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
			weavit_mailchimp_save( array( 'list_id' => $l['id'], 'list_name' => $l['name'] ) );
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
	$chg = array( 'lists' => $lists );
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
