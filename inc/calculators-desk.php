<?php
/**
 * Desk calculator: the redesigned look for the Calculators module. One question at a time, a paper tape that
 * shows how each answer is worked out, and Excel templates given to newsletter subscribers.
 *
 * A theme opts in, so every other site keeps the calculators it has:
 *
 *   add_theme_support( 'weavit-calculators-desk' );
 *
 * The same shortcodes and /calculators/<name>/ addresses are used; only what they print changes.
 *
 * The Excel files ship with the plugin in assets/calculator-files/ and are only sent after the sign-up form
 * (direct addresses are blocked there). A theme with its own branded set can point somewhere else:
 *
 *   add_filter( 'weavit_calculator_files_dir', fn() => get_template_directory() . '/my-files' );
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const WEAVIT_CALC_PASS_DAYS = 180;

function weavit_calc_desk_enabled() {
	return bootg_module_enabled( 'calculators' ) && current_theme_supports( 'weavit-calculators-desk' );
}

/** Calculators and toolkits, from assets/data/calculators-desk.json. */
function weavit_calc_desk_data() {
	static $data = null;
	if ( null === $data ) {
		$data = json_decode( (string) file_get_contents( WEAVIT_ENGINE_DIR . 'assets/data/calculators-desk.json' ), true );
		$data = is_array( $data ) ? $data : array( 'calculators' => array(), 'toolkits' => array() );
	}
	return $data;
}

/** Full path of a template, only for names in the catalogue that exist on disk. '' otherwise. */
function weavit_calc_file_path( $file ) {
	$dir = (string) apply_filters( 'weavit_calculator_files_dir', WEAVIT_ENGINE_DIR . 'assets/calculator-files' );
	if ( '' === $dir ) {
		return '';
	}
	$data  = weavit_calc_desk_data();
	$known = array_merge( wp_list_pluck( $data['calculators'], 'file' ), wp_list_pluck( $data['toolkits'], 'file' ) );
	$path  = trailingslashit( $dir ) . $file;
	return in_array( $file, $known, true ) && is_file( $path ) ? $path : '';
}

/* ---------------------------------------------------------------------
 * Page output
 * ------------------------------------------------------------------- */

function weavit_calc_desk_enqueue() {
	wp_enqueue_style( 'weavit-calculators-desk', WEAVIT_ENGINE_URI . 'assets/css/calculators-desk.css', array(), WEAVIT_ENGINE_VERSION );
	wp_enqueue_script( 'weavit-calculators-desk', WEAVIT_ENGINE_URI . 'assets/js/calculators-desk.js', array(), WEAVIT_ENGINE_VERSION, true );
}

/**
 * The calculator, tape and (optionally) the toolkit cards. Print it once per page.
 *
 * @param array $args start: calculator id to open first. toolkits: show the Excel toolkit cards.
 */
function weavit_render_calc_desk( $args = array() ) {
	static $printed = false;
	if ( $printed ) {
		return '';
	}
	$printed = true;

	$args = wp_parse_args( $args, array( 'start' => '', 'toolkits' => true ) );
	$data = weavit_calc_desk_data();
	weavit_calc_desk_enqueue();

	foreach ( $data['calculators'] as &$calc ) {
		$calc['file'] = weavit_calc_file_path( $calc['file'] ) ? $calc['file'] : '';
	}
	unset( $calc );
	$has_files = (bool) array_filter( wp_list_pluck( $data['calculators'], 'file' ) );

	$config = array(
		'calculators' => $data['calculators'],
		'start'       => sanitize_key( $args['start'] ),
		'rest'        => rest_url( 'weavit/v1/calculator-download' ),
		'file'        => home_url( '/' ),
	);
	$keys   = array(
		array( '7', '', '7', '7' ), array( '8', '', '8', '8' ), array( '9', '', '9', '9' ), array( 'back', 'fn', 'Delete', '&#9003;' ),
		array( '4', '', '4', '4' ), array( '5', '', '5', '5' ), array( '6', '', '6', '6' ), array( 'clear', 'fn', 'Clear', 'C' ),
		array( '1', '', '1', '1' ), array( '2', '', '2', '2' ), array( '3', '', '3', '3' ), array( 'prev', 'fn', 'Previous question', '&#8617;' ),
		array( '0', '', '0', '0' ), array( '00', '', 'Double zero', '00' ), array( '.', '', 'Decimal point', '.' ), array( 'enter', 'go', 'Next', '=' ),
	);
	$privacy = get_privacy_policy_url();

	ob_start();
	?>
	<div class="weavit-desk calc">
		<ol class="calc-how">
			<li><b>1</b><span><strong>Pick</strong> what you want to work out</span></li>
			<li><b>2</b><span><strong>Type</strong> your number and press <kbd>=</kbd></span></li>
			<li><b>3</b><span><strong>Read</strong> the tape to see how it was worked out</span></li>
		</ol>
		<div class="calc-picker" role="tablist" aria-label="Choose a calculator"></div>
		<div class="calc-desk">
			<div class="calc-machine" tabindex="0" role="group" aria-label="Calculator">
				<div class="calc-brand"><span><?php echo esc_html( get_bloginfo( 'name' ) ); ?></span><i aria-hidden="true"></i></div>
				<div class="calc-lcd"><small class="calc-step"></small><p class="calc-prompt" aria-live="polite"></p><output class="calc-screen"></output><small class="calc-hint"></small></div>
				<div class="calc-choice" hidden><button type="button" data-choice="add">Add GST</button><button type="button" data-choice="remove">Remove GST</button></div>
				<div class="calc-keys">
					<?php foreach ( $keys as $key ) : ?>
						<button type="button" data-key="<?php echo esc_attr( $key[0] ); ?>" class="<?php echo esc_attr( $key[1] ); ?>" aria-label="<?php echo esc_attr( $key[2] ); ?>"><?php echo $key[3]; // phpcs:ignore WordPress.Security.EscapeOutput -- fixed labels above. ?></button>
					<?php endforeach; ?>
				</div>
			</div>
			<div class="calc-side">
				<div class="calc-printer" aria-hidden="true"></div>
				<div class="calc-tape" aria-live="polite"></div>
				<div class="calc-actions">
					<button type="button" class="btn calc-dl" data-calc-file=""<?php echo $has_files ? '' : ' hidden'; ?>>Download Excel template</button>
					<button type="button" class="calc-again">Start again</button>
				</div>
				<p class="calc-small"><?php echo $has_files ? 'The Excel file has the formulas built in. Fill in the yellow cells and the results work themselves out. ' : ''; ?><?php echo esc_html( bootg_calculators_disclaimer() ); ?></p>
			</div>
		</div>

		<?php if ( $args['toolkits'] && $has_files ) : ?>
			<div id="templates">
				<h2 class="center">Business templates you keep using</h2>
				<p class="center">Full Excel workbooks with many rows, summaries and the formulas already in. Fill in the yellow cells.</p>
				<div class="tk-grid">
					<?php
					foreach ( $data['toolkits'] as $kit ) :
						if ( ! weavit_calc_file_path( $kit['file'] ) ) {
							continue;
						}
						?>
						<article class="tk">
							<h3><?php echo esc_html( $kit['title'] ); ?></h3>
							<p><?php echo esc_html( $kit['text'] ); ?></p>
							<ul><?php foreach ( $kit['list'] as $line ) : ?><li><?php echo esc_html( $line ); ?></li><?php endforeach; ?></ul>
							<button type="button" class="btn" data-calc-file="<?php echo esc_attr( $kit['file'] ); ?>" data-tool="<?php echo esc_attr( $kit['title'] ); ?>">Get the Excel file</button>
						</article>
					<?php endforeach; ?>
				</div>
			</div>
		<?php endif; ?>

		<dialog class="tk-gate" aria-label="Get the Excel file">
			<form novalidate>
				<button type="button" class="tk-x" aria-label="Close">&times;</button>
				<h3>Where should we send your newsletter?</h3>
				<p class="tk-name"></p>
				<label>Your name<input type="text" name="name" autocomplete="name"></label>
				<label>Your email<input type="email" name="email" autocomplete="email" required></label>
				<label class="tk-hp" aria-hidden="true">Leave this empty<input type="text" name="website" tabindex="-1" autocomplete="off"></label>
				<label class="tk-check"><input type="checkbox" name="news" required> <span>Yes, send me the <?php echo esc_html( get_bloginfo( 'name' ) ); ?> newsletter. I can unsubscribe any time. (Required to download)</span></label>
				<p class="tk-error" role="alert" hidden></p>
				<button type="submit" class="btn">Download</button>
				<p class="calc-small">Templates are free for newsletter subscribers. We use your email for the newsletter and to follow up about this template.<?php if ( $privacy ) : ?> See our <a href="<?php echo esc_url( $privacy ); ?>">Privacy Policy</a>.<?php endif; ?></p>
			</form>
		</dialog>
		<script type="application/json" id="calc-data"><?php echo wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP ); ?></script>
	</div>
	<?php
	return ob_get_clean();
}

// Same shortcodes as before; the desk replaces what they print when the theme asks for it.
add_action( 'init', function () {
	if ( ! weavit_calc_desk_enabled() ) {
		return;
	}
	$desk = function ( $atts ) {
		$atts = shortcode_atts( array( 'start' => '', 'toolkits' => 'yes' ), $atts );
		return weavit_render_calc_desk( array( 'start' => $atts['start'], 'toolkits' => 'no' !== $atts['toolkits'] ) );
	};
	add_shortcode( 'bootg_calculators_widget', $desk );
	add_shortcode( 'bootg_calculators_index', $desk );
	add_shortcode( 'weavit_calculators', $desk );
}, 20 );

/* ---------------------------------------------------------------------
 * Excel downloads: sign up once, then a signed pass opens every file
 * ------------------------------------------------------------------- */

function weavit_calc_make_pass() {
	$until = time() + WEAVIT_CALC_PASS_DAYS * DAY_IN_SECONDS;
	return array( 'pass' => $until . '.' . hash_hmac( 'sha256', 'weavit-calc|' . $until, wp_salt( 'auth' ) ), 'until' => $until );
}

function weavit_calc_check_pass( $pass ) {
	$parts = explode( '.', (string) $pass, 2 );
	return 2 === count( $parts ) && ctype_digit( $parts[0] ) && (int) $parts[0] > time()
		&& hash_equals( hash_hmac( 'sha256', 'weavit-calc|' . $parts[0], wp_salt( 'auth' ) ), $parts[1] );
}

/** Adds someone to the site's newsletter form. The usual entry hooks then run: confirmation email, Mailchimp. */
function weavit_calc_subscribe( $name, $email, $source ) {
	if ( ! bootg_module_enabled( 'forms' ) || ! function_exists( 'weavit_newsletter_form_slug' ) ) {
		return new WP_Error( 'unavailable', 'Sign-ups are closed at the moment. Please try again later.', array( 'status' => 503 ) );
	}
	$form_id = bootg_get_system_form_id( weavit_newsletter_form_slug() );
	if ( ! $form_id ) {
		return new WP_Error( 'unavailable', 'Sign-ups are closed at the moment. Please try again later.', array( 'status' => 503 ) );
	}
	foreach ( weavit_newsletter_subscribers() as $row ) {
		if ( 0 === strcasecmp( $row['email'], $email ) ) {
			return true; // already on the list
		}
	}

	// Fill the form's own fields, so entries look the same as any other newsletter sign-up.
	$data      = array();
	$has_email = false;
	foreach ( bootg_get_form_schema( $form_id ) as $field ) {
		if ( 'email' === $field['type'] && ! $has_email ) {
			$data[]    = array( 'label' => $field['label'], 'value' => $email );
			$has_email = true;
		} elseif ( 'text' === $field['type'] && false !== stripos( $field['label'], 'name' ) ) {
			$data[] = array( 'label' => $field['label'], 'value' => $name );
			$name   = '';
		}
	}
	if ( ! $has_email ) {
		return new WP_Error( 'unavailable', 'Sign-ups are closed at the moment. Please try again later.', array( 'status' => 503 ) );
	}
	if ( '' !== $name ) {
		$data[] = array( 'label' => 'Name', 'value' => $name );
	}
	$data[] = array( 'label' => 'Source', 'value' => $source );
	$data[] = array( 'label' => 'Newsletter consent', 'value' => 'Yes' );

	$entry_id = wp_insert_post( array(
		'post_type'   => 'bootg_form_entry',
		'post_status' => 'publish',
		'post_title'  => sprintf( '%s: %s', get_the_title( $form_id ), current_time( 'Y-m-d H:i:s' ) ),
	), true );
	if ( is_wp_error( $entry_id ) ) {
		return $entry_id;
	}
	update_post_meta( $entry_id, '_bootg_entry_form_id', $form_id );
	update_post_meta( $entry_id, '_bootg_entry_data', $data );
	do_action( 'bootg_form_entry_saved', $entry_id, $form_id, $data );
	return true;
}

add_action( 'rest_api_init', function () {
	if ( ! weavit_calc_desk_enabled() ) {
		return;
	}
	register_rest_route( 'weavit/v1', '/calculator-download', array(
		'methods'             => 'POST',
		'permission_callback' => '__return_true', // public sign-up form: rate limited and honeypotted below
		'args'                => array(
			'email' => array( 'required' => true, 'sanitize_callback' => 'sanitize_email' ),
			'name'  => array( 'default' => '', 'sanitize_callback' => 'sanitize_text_field' ),
			'file'  => array( 'required' => true, 'sanitize_callback' => 'sanitize_file_name' ),
			'news'  => array( 'default' => false, 'sanitize_callback' => 'rest_sanitize_boolean' ),
		),
		'callback'            => function ( WP_REST_Request $request ) {
			if ( '' !== (string) $request['website'] ) {
				return new WP_Error( 'invalid', 'Something went wrong. Please try again.', array( 'status' => 400 ) );
			}
			$key   = 'weavit_calc_' . md5( (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ) );
			$tries = (int) get_transient( $key );
			if ( $tries >= 10 ) {
				return new WP_Error( 'busy', 'Too many tries. Please wait an hour and try again.', array( 'status' => 429 ) );
			}
			set_transient( $key, $tries + 1, HOUR_IN_SECONDS );

			if ( ! is_email( $request['email'] ) ) {
				return new WP_Error( 'invalid', 'Please enter a valid email address.', array( 'status' => 400 ) );
			}
			if ( ! $request['news'] ) {
				return new WP_Error( 'invalid', 'Please tick the newsletter box to download.', array( 'status' => 400 ) );
			}
			if ( ! weavit_calc_file_path( $request['file'] ) ) {
				return new WP_Error( 'missing', 'That file is not available.', array( 'status' => 404 ) );
			}
			$done = weavit_calc_subscribe( $request['name'], $request['email'], 'Excel template: ' . $request['file'] );
			return is_wp_error( $done ) ? $done : rest_ensure_response( weavit_calc_make_pass() );
		},
	) );
} );

// /?weavit_calc_file=<name>&pass=<pass> sends the file.
add_action( 'template_redirect', function () {
	// phpcs:disable WordPress.Security.NonceVerification -- a signed pass is checked instead.
	if ( empty( $_GET['weavit_calc_file'] ) || ! weavit_calc_desk_enabled() ) {
		return;
	}
	$path = weavit_calc_file_path( sanitize_file_name( wp_unslash( $_GET['weavit_calc_file'] ) ) );
	$pass = sanitize_text_field( wp_unslash( $_GET['pass'] ?? '' ) );
	// phpcs:enable
	if ( ! $path || ! weavit_calc_check_pass( $pass ) ) {
		wp_safe_redirect( bootg_calculators_archive_url() );
		exit;
	}
	nocache_headers();
	header( 'X-Robots-Tag: noindex, nofollow' );
	header( 'Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' );
	header( 'Content-Disposition: attachment; filename="' . basename( $path ) . '"' );
	header( 'Content-Length: ' . filesize( $path ) );
	readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	exit;
}, 0 );
