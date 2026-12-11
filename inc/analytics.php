<?php
/**
 * Analytics (Google Tag Manager).
 *
 * - Weavit > Analytics holds the Tag Manager container ID (GTM-XXXXXXX). The snippet is printed in <head> and
 *   right after <body> opens. Nothing is printed until a valid ID is saved and the module is on.
 * - Not printed on local, development or staging sites, for signed-in editors, in previews or in wp-admin, so
 *   test visits never pollute the reports. Filters below change that.
 * - window.weavitTrack( 'event_name', { param: 'value' } ) pushes an event to the data layer. Use it from the
 *   theme (for example the Clarity Check quiz: clarity_check_start, clarity_check_complete with clarity_result).
 * - Forms: when a form submits successfully the page it returns to pushes
 *   { event: 'form_submit_success', form_id, form_name } once. Tag Manager turns that into the GA4 generate_lead event.
 *
 * Filters: weavit_gtm_id, weavit_gtm_should_print (bool), weavit_gtm_track_editors (bool, default false).
 * Constant: WEAVIT_GTM_ID in wp-config.php overrides the saved ID.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const WEAVIT_GTM_OPTION = 'weavit_gtm_id'; // Defined before the module check so nothing fatals when the module is off.

if ( ! bootg_module_enabled( 'analytics' ) ) {
	return;
}

/** The container ID to use, or '' when none is set or it is not a valid GTM-XXXX ID. */
function weavit_gtm_id() {
	$id = defined( 'WEAVIT_GTM_ID' ) ? WEAVIT_GTM_ID : get_option( WEAVIT_GTM_OPTION, '' );
	$id = strtoupper( trim( (string) apply_filters( 'weavit_gtm_id', $id ) ) );
	return preg_match( '/^GTM-[A-Z0-9]{4,12}$/', $id ) ? $id : '';
}

/** Why the snippet is held back on this request, or '' when it should print. */
function weavit_gtm_hold_reason() {
	if ( '' === weavit_gtm_id() ) {
		return 'No container ID saved.';
	}
	if ( is_admin() || is_feed() || is_robots() || wp_doing_ajax() || is_customize_preview() || is_preview() ) {
		return 'Not a public page view.';
	}
	$host  = (string) wp_parse_url( home_url(), PHP_URL_HOST );
	$env   = function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'production';
	$local = 'localhost' === $host || in_array( $env, array( 'local', 'development', 'staging' ), true ) || (bool) preg_match( '/\.(local|test|localhost)$/i', $host ) || 0 === strpos( $host, 'staging.' );
	if ( $local && ! apply_filters( 'weavit_gtm_should_print', false ) ) {
		return 'Local, development or staging site (' . $host . ').';
	}
	if ( is_user_logged_in() && current_user_can( 'edit_posts' ) && ! apply_filters( 'weavit_gtm_track_editors', false ) ) {
		return 'Signed-in editors are not tracked.';
	}
	return '';
}

function weavit_gtm_active() {
	return '' === weavit_gtm_hold_reason();
}

add_action( 'wp_head', function () {
	if ( ! weavit_gtm_active() ) {
		return;
	}
	$id = weavit_gtm_id();
	?>
<script>window.dataLayer=window.dataLayer||[];window.weavitTrack=function(e,p){var o={event:e};if(p){for(var k in p){o[k]=p[k];}}window.dataLayer.push(o);};</script>
<script>(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':new Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],j=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';j.async=true;j.src='https://www.googletagmanager.com/gtm.js?id='+i+dl;f.parentNode.insertBefore(j,f);})(window,document,'script','dataLayer','<?php echo esc_js( $id ); ?>');</script>
	<?php
}, 1 );

add_action( 'wp_body_open', function () {
	if ( ! weavit_gtm_active() ) {
		return;
	}
	?>
<noscript><iframe src="https://www.googletagmanager.com/ns.html?id=<?php echo esc_attr( weavit_gtm_id() ); ?>" height="0" width="0" style="display:none;visibility:hidden"></iframe></noscript>
	<?php
}, 1 );

/**
 * Printed by the forms renderer when a form returns with ?status=success. Pushes one form_submit_success event,
 * and not again if the visitor refreshes the thank-you page within 30 minutes.
 */
add_action( 'weavit_form_success_rendered', function ( $form_id, $form_title ) {
	if ( ! weavit_gtm_active() ) {
		return;
	}
	$payload = array(
		'event'     => 'form_submit_success',
		'form_id'   => (string) $form_id,
		'form_name' => (string) $form_title,
	);
	?>
<script>(function(){var k='weavit_form_<?php echo (int) $form_id; ?>',n=Date.now();try{var t=parseInt(sessionStorage.getItem(k)||'0',10);if(t&&n-t<1800000){return;}sessionStorage.setItem(k,String(n));}catch(e){}window.dataLayer=window.dataLayer||[];window.dataLayer.push(<?php echo wp_json_encode( $payload ); ?>);})();</script>
	<?php
}, 10, 2 );

/**
 * Pushes one form_start event the first time a visitor focuses a field in a Weavit form on the page.
 * Forms carry data-form-id and data-form-name (see forms-render.php), so every form, present or future, is covered.
 */
add_action( 'wp_footer', function () {
	if ( ! weavit_gtm_active() ) {
		return;
	}
	?>
<script>(function(){var seen={};document.addEventListener('focusin',function(e){var f=e.target&&e.target.closest?e.target.closest('form.bootg-form[data-form-id]'):null;if(!f){return;}var id=f.getAttribute('data-form-id');if(seen[id]){return;}seen[id]=1;window.dataLayer=window.dataLayer||[];window.dataLayer.push({event:'form_start',form_id:id,form_name:f.getAttribute('data-form-name')||''});});})();</script>
	<?php
}, 20 );

// ---- Settings page -------------------------------------------------------------------------------------------

add_action( 'admin_menu', function () {
	add_submenu_page( 'weavit', 'Analytics', 'Analytics', 'manage_options', 'weavit-analytics', 'weavit_analytics_page' );
} );

add_action( 'admin_post_weavit_analytics_save', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Not allowed.' );
	}
	check_admin_referer( 'weavit_analytics_save' );
	$raw = strtoupper( trim( sanitize_text_field( wp_unslash( $_POST['gtm_id'] ?? '' ) ) ) );
	$ok  = '' === $raw || (bool) preg_match( '/^GTM-[A-Z0-9]{4,12}$/', $raw );
	if ( $ok ) {
		update_option( WEAVIT_GTM_OPTION, $raw, false );
	}
	wp_safe_redirect( add_query_arg( array( 'page' => 'weavit-analytics', 'saved' => $ok ? '1' : 'bad' ), admin_url( 'admin.php' ) ) );
	exit;
} );

function weavit_analytics_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$saved  = get_option( WEAVIT_GTM_OPTION, '' );
	$locked = defined( 'WEAVIT_GTM_ID' );
	$hold   = '';
	if ( '' !== weavit_gtm_id() ) {
		// Judge the public site, not this admin screen.
		$host  = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$env   = function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'production';
		$local = 'localhost' === $host || in_array( $env, array( 'local', 'development', 'staging' ), true ) || (bool) preg_match( '/\.(local|test|localhost)$/i', $host ) || 0 === strpos( $host, 'staging.' );
		$hold  = $local ? 'This looks like a local, development or staging site (' . $host . '), so the snippet is held back here. It prints on the live site.' : '';
	}
	?>
	<div class="wrap">
		<h1>Analytics</h1>
		<?php if ( isset( $_GET['saved'] ) && '1' === $_GET['saved'] ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
			<div class="notice notice-success is-dismissible"><p>Saved.</p></div>
		<?php elseif ( isset( $_GET['saved'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
			<div class="notice notice-error"><p>That is not a Tag Manager container ID. It looks like GTM-ABC1234. Nothing was changed.</p></div>
		<?php endif; ?>
		<p class="description" style="max-width:760px">Adds your Google Tag Manager container to every public page. Tags (Google Analytics, conversion events) are managed inside Tag Manager, so changing them never needs a plugin update.</p>
		<?php if ( $locked ) : ?>
			<div class="notice notice-info inline"><p>The container ID is set in wp-config.php (<code>WEAVIT_GTM_ID</code>) and overrides this screen.</p></div>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'weavit_analytics_save' ); ?>
			<input type="hidden" name="action" value="weavit_analytics_save">
			<table class="form-table" role="presentation">
				<tr>
					<th><label for="gtm_id">Tag Manager container ID</label></th>
					<td><input id="gtm_id" name="gtm_id" class="regular-text" placeholder="GTM-ABC1234" value="<?php echo esc_attr( $saved ); ?>"<?php disabled( $locked ); ?>>
					<p class="description">In Tag Manager it is shown at the top of the workspace. Leave blank to switch the snippet off.</p></td>
				</tr>
			</table>
			<?php submit_button( 'Save', 'primary', 'submit', true, $locked ? array( 'disabled' => 'disabled' ) : null ); ?>
		</form>
		<?php if ( '' !== $hold ) : ?>
			<div class="notice notice-warning inline"><p><?php echo esc_html( $hold ); ?></p></div>
		<?php endif; ?>
		<h2>What is sent to Tag Manager</h2>
		<ul style="list-style:disc;margin-left:20px">
			<li><code>form_submit_success</code> with <code>form_id</code> and <code>form_name</code>, once per successful form.</li>
			<li><code>weavitTrack('event_name', { key: 'value' })</code> is available to the theme for custom events, for example the Clarity Check quiz.</li>
			<li>Not tracked: signed-in editors, wp-admin, previews, and local or staging sites.</li>
		</ul>
	</div>
	<?php
}
