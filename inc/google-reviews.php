<?php
/**
 * Google Reviews: shows the business's Google rating, review count and up to 5 reviews, straight from Google.
 * Replaces Trustindex style widget plugins. Uses the Places API (New), so it needs a Place ID and an API key
 * (Weavit > Google Reviews).
 *
 * Google's rules, kept on purpose:
 *  - The API returns at most 5 reviews. Every card shows the author's name and a link back to Google.
 *  - Review text is not stored in the database. It is held in a short-lived transient (default 6 hours, max 24),
 *    then fetched again. A failed fetch is remembered for 10 minutes only so Google is not hit on every page view.
 *  - The Place ID is the only thing stored long term.
 *
 * Use it from a theme:  $data = weavit_google_reviews();  (false when not set up or Google did not answer)
 * Or in content:        [weavit_google_reviews limit="5" min_rating="4"]
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Defined before the module check: PHP still declares the functions below when the module is off, so a theme that
// calls them must not hit an undefined constant.
const WEAVIT_GREVIEWS_OPTION = 'weavit_google_reviews_settings';
const WEAVIT_GREVIEWS_CACHE  = 'weavit_google_reviews_cache';

if ( ! bootg_module_enabled( 'google-reviews' ) ) {
	return;
}

function weavit_greviews_settings() {
	return wp_parse_args( get_option( WEAVIT_GREVIEWS_OPTION, array() ), array(
		'place_id'  => '',
		'api_key'   => '',
		'hours'     => 6,
		'min_stars' => 4,
	) );
}

function weavit_greviews_ready() {
	if ( ! bootg_module_enabled( 'google-reviews' ) ) {
		return false; // module off: nothing is fetched or shown
	}
	$s = weavit_greviews_settings();
	return $s['place_id'] && $s['api_key'];
}

/** Calls Google. Returns the cleaned data array, or a WP_Error that says what went wrong. */
function weavit_greviews_fetch() {
	$s = weavit_greviews_settings();
	if ( ! weavit_greviews_ready() ) {
		return new WP_Error( 'weavit_greviews_setup', 'Add the Place ID and API key first.' );
	}
	$res = wp_remote_get( 'https://places.googleapis.com/v1/places/' . rawurlencode( $s['place_id'] ), array(
		'timeout' => 10,
		'headers' => array(
			'X-Goog-Api-Key'   => $s['api_key'],
			'X-Goog-FieldMask' => 'displayName,rating,userRatingCount,googleMapsUri,reviews',
		),
	) );
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	$code = wp_remote_retrieve_response_code( $res );
	$body = json_decode( wp_remote_retrieve_body( $res ), true );
	if ( 200 !== $code || ! is_array( $body ) ) {
		$msg = $body['error']['message'] ?? ( 'Google answered with HTTP ' . $code . '.' );
		return new WP_Error( 'weavit_greviews_http', $msg );
	}

	$reviews = array();
	foreach ( (array) ( $body['reviews'] ?? array() ) as $r ) {
		$text = $r['text']['text'] ?? ( $r['originalText']['text'] ?? '' );
		$reviews[] = array(
			'author' => $r['authorAttribution']['displayName'] ?? '',
			'photo'  => $r['authorAttribution']['photoUri'] ?? '',
			'url'    => $r['authorAttribution']['uri'] ?? '',
			'rating' => (int) ( $r['rating'] ?? 0 ),
			'when'   => $r['relativePublishTimeDescription'] ?? '',
			'text'   => (string) $text,
		);
	}
	return array(
		'name'      => $body['displayName']['text'] ?? '',
		'rating'    => isset( $body['rating'] ) ? (float) $body['rating'] : 0,
		'count'     => (int) ( $body['userRatingCount'] ?? 0 ),
		'maps_url'  => $body['googleMapsUri'] ?? '',
		'write_url' => 'https://search.google.com/local/writereview?placeid=' . rawurlencode( $s['place_id'] ),
		'reviews'   => $reviews,
	);
}

/** Cached read. False when not set up or Google is not answering (the caller should render nothing). */
function weavit_google_reviews( $refresh = false ) {
	if ( ! weavit_greviews_ready() ) {
		return false;
	}
	if ( ! $refresh ) {
		$cached = get_transient( WEAVIT_GREVIEWS_CACHE );
		if ( false !== $cached ) {
			return is_array( $cached ) ? $cached : false; // '' means "failed recently".
		}
	}
	$data = weavit_greviews_fetch();
	if ( is_wp_error( $data ) ) {
		set_transient( WEAVIT_GREVIEWS_CACHE, '', 10 * MINUTE_IN_SECONDS );
		update_option( 'weavit_greviews_last_error', $data->get_error_message(), false );
		return false;
	}
	delete_option( 'weavit_greviews_last_error' );
	$hours = min( 24, max( 1, (int) weavit_greviews_settings()['hours'] ) );
	set_transient( WEAVIT_GREVIEWS_CACHE, $data, $hours * HOUR_IN_SECONDS );
	return $data;
}

/** Reviews filtered by stars and limited, for a theme or the shortcode. */
function weavit_google_reviews_list( $limit = 5, $min_rating = null ) {
	$data = weavit_google_reviews();
	if ( ! $data ) {
		return array();
	}
	$min = null === $min_rating ? (int) weavit_greviews_settings()['min_stars'] : (int) $min_rating;
	$out = array_filter( $data['reviews'], function ( $r ) use ( $min ) {
		return $r['rating'] >= $min && '' !== trim( $r['text'] );
	} );
	return array_slice( array_values( $out ), 0, max( 1, (int) $limit ) );
}

add_shortcode( 'weavit_google_reviews', function ( $atts ) {
	$a    = shortcode_atts( array( 'limit' => 5, 'min_rating' => '' ), $atts, 'weavit_google_reviews' );
	$data = weavit_google_reviews();
	if ( ! $data ) {
		return '';
	}
	$list = weavit_google_reviews_list( $a['limit'], '' === $a['min_rating'] ? null : $a['min_rating'] );
	ob_start();
	?>
	<div class="weavit-greviews" style="font-family:inherit">
		<p class="weavit-greviews__head"><strong><?php echo esc_html( number_format( $data['rating'], 1 ) ); ?></strong> out of 5 from <?php echo esc_html( number_format_i18n( $data['count'] ) ); ?> Google reviews</p>
		<?php foreach ( $list as $r ) : ?>
			<blockquote class="weavit-greviews__card" style="margin:0 0 16px;padding:16px;border:1px solid #e3e3e3;border-radius:8px">
				<p style="margin:0 0 8px" aria-label="<?php echo esc_attr( $r['rating'] ); ?> out of 5 stars"><?php echo esc_html( str_repeat( '★', $r['rating'] ) ); ?></p>
				<p style="margin:0 0 8px"><?php echo esc_html( $r['text'] ); ?></p>
				<footer><a href="<?php echo esc_url( $r['url'] ?: $data['maps_url'] ); ?>" rel="noopener nofollow" target="_blank"><?php echo esc_html( $r['author'] ); ?></a>, <?php echo esc_html( $r['when'] ); ?></footer>
			</blockquote>
		<?php endforeach; ?>
		<p><a href="<?php echo esc_url( $data['maps_url'] ); ?>" rel="noopener" target="_blank">Read all reviews on Google</a> · <a href="<?php echo esc_url( $data['write_url'] ); ?>" rel="noopener" target="_blank">Leave a review</a></p>
	</div>
	<?php
	return ob_get_clean();
} );

// ---- Settings page -------------------------------------------------------------------------------------------

add_action( 'admin_menu', function () {
	add_submenu_page( 'weavit', 'Google Reviews', 'Google Reviews', 'manage_options', 'weavit-google-reviews', 'weavit_greviews_page' );
} );

add_action( 'admin_post_weavit_greviews_save', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Not allowed.' );
	}
	check_admin_referer( 'weavit_greviews_save' );
	$old = weavit_greviews_settings();
	$key = trim( sanitize_text_field( wp_unslash( $_POST['api_key'] ?? '' ) ) );
	update_option( WEAVIT_GREVIEWS_OPTION, array(
		'place_id'  => sanitize_text_field( wp_unslash( $_POST['place_id'] ?? '' ) ),
		'api_key'   => '' === $key ? $old['api_key'] : $key, // Blank keeps the saved key.
		'hours'     => min( 24, max( 1, (int) ( $_POST['hours'] ?? 6 ) ) ),
		'min_stars' => min( 5, max( 1, (int) ( $_POST['min_stars'] ?? 4 ) ) ),
	), false );
	delete_transient( WEAVIT_GREVIEWS_CACHE );
	$result = weavit_google_reviews( true );
	wp_safe_redirect( add_query_arg( array( 'page' => 'weavit-google-reviews', 'tested' => $result ? 'ok' : 'fail' ), admin_url( 'admin.php' ) ) );
	exit;
} );

function weavit_greviews_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$s    = weavit_greviews_settings();
	$data = weavit_greviews_ready() ? weavit_google_reviews() : false;
	$err  = get_option( 'weavit_greviews_last_error', '' );
	?>
	<div class="wrap">
		<h1>Google Reviews</h1>
		<?php if ( isset( $_GET['tested'] ) && 'ok' === $_GET['tested'] ) : ?>
			<div class="notice notice-success"><p>Saved. Google answered, the connection works.</p></div>
		<?php elseif ( isset( $_GET['tested'] ) ) : ?>
			<div class="notice notice-error"><p>Saved, but Google did not answer: <?php echo esc_html( $err ?: 'check the Place ID and key.' ); ?></p></div>
		<?php endif; ?>
		<p class="description" style="max-width:720px">Shows your Google rating, review count and up to 5 reviews, live from Google. Google only supplies 5 reviews, and asks that review text is not stored, so it is re-fetched every few hours and never saved in the database.</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'weavit_greviews_save' ); ?>
			<input type="hidden" name="action" value="weavit_greviews_save">
			<table class="form-table" role="presentation">
				<tr><th><label for="place_id">Place ID</label></th><td><input id="place_id" name="place_id" class="regular-text" value="<?php echo esc_attr( $s['place_id'] ); ?>"><p class="description">Find it with Google's Place ID Finder (search the business name). Starts with ChIJ.</p></td></tr>
				<tr><th><label for="api_key">Google API key</label></th><td><input id="api_key" name="api_key" class="regular-text" type="password" autocomplete="off" placeholder="<?php echo $s['api_key'] ? esc_attr( 'saved (ends ' . substr( $s['api_key'], -4 ) . '), leave blank to keep' ) : ''; ?>"><p class="description">Google Cloud project with Places API (New) enabled. Restrict the key to this site's server IP and to the Places API.</p></td></tr>
				<tr><th><label for="hours">Refresh every (hours)</label></th><td><input id="hours" name="hours" type="number" min="1" max="24" value="<?php echo esc_attr( $s['hours'] ); ?>"></td></tr>
				<tr><th><label for="min_stars">Show reviews of at least</label></th><td><input id="min_stars" name="min_stars" type="number" min="1" max="5" value="<?php echo esc_attr( $s['min_stars'] ); ?>"> stars <p class="description">Shown reviews are chosen from the 5 Google returns. Reviews with no text are always skipped.</p></td></tr>
			</table>
			<?php submit_button( 'Save and test connection' ); ?>
		</form>
		<?php if ( $data ) : ?>
			<h2>Live preview</h2>
			<p><strong><?php echo esc_html( $data['name'] ); ?></strong>: <?php echo esc_html( number_format( $data['rating'], 1 ) ); ?> from <?php echo esc_html( $data['count'] ); ?> reviews. Google returned <?php echo esc_html( count( $data['reviews'] ) ); ?> review(s).</p>
			<p>Shortcode: <code>[weavit_google_reviews limit="5"]</code></p>
		<?php endif; ?>
	</div>
	<?php
}

// Weavit > Google Reviews turned off: the cache is dropped so nothing lingers.
register_deactivation_hook( WEAVIT_ENGINE_DIR . 'weavit-engine.php', function () {
	delete_transient( WEAVIT_GREVIEWS_CACHE );
} );
