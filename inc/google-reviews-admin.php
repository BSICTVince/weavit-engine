<?php
/**
 * Weavit > Google Reviews: the dashboard, the widget builder, the list of reviews and the Connect Reviews window.
 * Loaded by inc/google-reviews.php, in wp-admin only and only when the module is on. Every change goes through one
 * admin-ajax action (weavit_gr) that checks the nonce and manage_options.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'admin_menu', function () {
	add_submenu_page( 'weavit', 'Google Reviews', 'Google Reviews', 'manage_options', 'weavit-google-reviews', 'weavit_greviews_page' );
} );

add_action( 'admin_enqueue_scripts', function ( $hook ) {
	if ( false === strpos( $hook, 'weavit-google-reviews' ) ) {
		return;
	}
	wp_enqueue_style( 'weavit-greviews-admin', WEAVIT_ENGINE_URI . 'assets/css/greviews-admin.css', array(), filemtime( WEAVIT_ENGINE_DIR . 'assets/css/greviews-admin.css' ) );
	wp_enqueue_script( 'weavit-greviews-admin', WEAVIT_ENGINE_URI . 'assets/js/greviews-admin.js', array(), filemtime( WEAVIT_ENGINE_DIR . 'assets/js/greviews-admin.js' ), true );
	wp_add_inline_script( 'weavit-greviews-admin', 'window.weavitGR=' . wp_json_encode( array(
		'ajax'  => admin_url( 'admin-ajax.php' ),
		'nonce' => wp_create_nonce( 'weavit_gr' ),
		'edit'  => weavit_greviews_url( 'widgets', array( 'widget' => '' ) ),
	) ) . ';', 'before' );
} );

function weavit_greviews_url( $tab, $more = array() ) {
	return add_query_arg( array( 'page' => 'weavit-google-reviews', 'tab' => $tab ) + $more, admin_url( 'admin.php' ) );
}

// ---- The builder's settings ----------------------------------------------------------------------------------
//
// One list drives the panel, the live preview and what is allowed to be saved.
// Each field: label, type, then options (select) or array( min, max ) (number), and the layouts it applies to (all when left out).

function weavit_greviews_schema() {
	$cards  = array( 'list', 'grid', 'masonry', 'slider', 'spotlight', 'marquee', 'quote', 'flash' );
	$headed = array( 'list', 'grid', 'masonry', 'slider', 'marquee' );
	$score  = array( 'tag', 'badge', 'rating' );
	$moving = array( 'slider', 'spotlight' );
	$links  = array_merge( array_diff( $cards, array( 'flash' ) ), array( 'rating' ) );
	return array(
		'Slider options'      => array(
			'per_view' => array( 'Reviews in view (0 = as many as fit)', 'number', array( 0, 5 ), array( 'slider' ) ),
			'arrows'   => array( 'Arrows', 'select', array( 'below' => 'Below', 'sides' => 'At the sides', 'none' => 'Hidden' ), $moving ),
			'dots'     => array( 'Show dots', 'check', null, $moving ),
			'autoplay' => array( 'Move by itself', 'check', null, $moving ),
			'speed'    => array( 'Seconds per review', 'number', array( 2, 30 ), array( 'slider', 'spotlight', 'flash' ) ),
			'delay'    => array( 'Open after (seconds)', 'number', array( 0, 60 ), array( 'flash' ) ),
		),
		'Column options'      => array(
			'cols'        => array( 'Columns on computers', 'number', array( 1, 4 ), array( 'grid', 'masonry' ) ),
			'cols_tablet' => array( 'Columns on tablets', 'number', array( 1, 4 ), array( 'grid', 'masonry' ) ),
			'cols_phone'  => array( 'Columns on phones', 'number', array( 1, 2 ), array( 'grid', 'masonry' ) ),
		),
		'Template options'    => array(
			'style'    => array( 'Card style', 'select', weavit_greviews_card_styles(), array_merge( array_diff( $cards, array( 'quote' ) ), array( 'rating' ) ) ),
			'theme'    => array( 'Colours', 'select', array( 'light' => 'Light', 'dark' => 'Dark' ) ),
			'position' => array( 'Position', 'select', array( 'inline' => 'Where the shortcode is', 'left' => 'Bottom left corner', 'right' => 'Bottom right corner' ), array_merge( $score, array( 'flash' ) ) ),
			'sitewide' => array( 'Show on every page (no shortcode needed)', 'check', null, array_merge( $score, array( 'flash' ) ) ),
		),
		'Header options'      => array(
			'header'      => array( 'Score', 'select', array( 'top' => 'Above the reviews', 'side' => 'Beside the reviews', 'none' => 'Hidden' ), $headed ),
			'header_name' => array( 'Show the business name', 'check', null, $headed ),
			'see_all'     => array( 'Link: Read all reviews on Google', 'check', null, $links ),
			'write'       => array( 'Link: Leave a review', 'check', null, $links ),
			'buttons'     => array( 'Show the links as', 'select', array( 'links' => 'Text links', 'buttons' => 'Buttons' ), $links ),
		),
		'Reviews options'     => array(
			'limit'      => array( 'How many reviews', 'number', array( 1, 50 ), array_diff( $cards, array( 'quote' ) ) ),
			'min_rating' => array( 'Lowest rating to show', 'select', array( '' => 'Same as the main setting', '5' => '5 stars', '4' => '4 stars and up', '3' => '3 stars and up', '1' => 'All' ), $cards ),
			'sort'       => array( 'Order', 'select', array( 'default' => 'As listed', 'newest' => 'Newest first', 'highest' => 'Highest rating first', 'random' => 'Mixed up on each load' ), $cards ),
			'long'       => array( 'Long reviews', 'select', array( 'link' => 'Read more, on Google', 'expand' => 'Read more, opens here', 'scroll' => 'Scroll inside the card' ), $cards ),
			'chars'      => array( 'Shorten after (letters, 0 = automatic)', 'number', array( 0, 2000 ), $cards ),
			'exclude'    => array( 'Leave out reviews with these words', 'text', 'word, another word', $cards ),
			'photos'     => array( 'Show photos or initials', 'check', null, $cards ),
			'date'       => array( 'Show dates', 'check', null, $cards ),
			'logo'       => array( 'Show the Google logo on cards', 'check', null, $cards ),
		),
		'Appearance: ratings' => array(
			'star'   => array( 'Star colour', 'color' ),
			'accent' => array( 'Button and link colour', 'color' ),
		),
		'Appearance: reviews' => array(
			'card'   => array( 'Card colour', 'color' ),
			'ink'    => array( 'Text colour', 'color' ),
			'size'   => array( 'Text size (px, 0 = standard)', 'number', array( 0, 30 ), $cards ),
			'radius' => array( 'Rounded corners (px, empty = standard)', 'number', array( 0, 60 ) ),
		),
		'Advanced options'    => array(
			'class' => array( 'Extra CSS class', 'text', 'my-class' ),
		),
	);
}

/** Only known settings with allowed values. Checkboxes that were not sent count as off. */
function weavit_greviews_clean( $in ) {
	$out = array( 'layout' => array_key_exists( $in['layout'] ?? '', weavit_greviews_layouts() ) ? $in['layout'] : 'slider' );
	$def = weavit_greviews_defaults();
	foreach ( weavit_greviews_schema() as $fields ) {
		foreach ( $fields as $key => $f ) {
			$value = is_scalar( $in[ $key ] ?? '' ) ? (string) ( $in[ $key ] ?? '' ) : '';
			if ( 'check' === $f[1] ) {
				$value = (int) ! empty( $value );
				$value = 'sitewide' === $key && ! in_array( $out['layout'], $f[3], true ) ? 0 : $value;
			} elseif ( 'select' === $f[1] ) {
				$value = array_key_exists( $value, $f[2] ) ? $value : $def[ $key ];
			} elseif ( 'number' === $f[1] ) {
				$value = '' === $value ? $def[ $key ] : max( $f[2][0], min( $f[2][1], (int) $value ) );
			} elseif ( 'color' === $f[1] ) {
				$value = (string) sanitize_hex_color( $value );
			} else {
				$value = sanitize_text_field( $value );
			}
			$out[ $key ] = $value;
		}
	}
	return $out;
}

// ---- Saving --------------------------------------------------------------------------------------------------

add_action( 'wp_ajax_weavit_gr', function () {
	check_ajax_referer( 'weavit_gr', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( 'Not allowed.', 403 );
	}
	$in   = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- each value is cleaned where it is used.
	$text = function ( $key ) use ( $in ) {
		return is_string( $in[ $key ] ?? null ) ? trim( sanitize_text_field( $in[ $key ] ) ) : '';
	};
	$widgets = (array) get_option( WEAVIT_GREVIEWS_WIDGETS, array() );
	$id      = (int) $text( 'id' );

	switch ( $text( 'do' ) ) {
		case 'preview':
			$real = weavit_google_reviews();
			$html = weavit_greviews_render( $real ?: weavit_greviews_sample(), weavit_greviews_clean( (array) ( $in['w'] ?? array() ) ) );
			$html = $html ?: '<p style="color:#6b7280">No reviews match these settings.</p>';
			wp_send_json_success( array(
				'sample' => ! $real,
				'html'   => '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width"><style>body{margin:0;padding:26px;font-family:system-ui,sans-serif}</style>' . $html
					. '<script>(function(){var f=document.querySelector(".weavit-gr--fix");function s(){parent.postMessage({weavitGR:f?460:document.documentElement.offsetHeight},"*")}addEventListener("load",s);addEventListener("resize",s);new ResizeObserver(s).observe(document.body)})()</script>',
			) );

		case 'save_widget':
			if ( ! $id || ! isset( $widgets[ $id ] ) ) {
				$id = (int) get_option( 'weavit_greviews_next', 1 );
				$id = max( $id, $widgets ? max( array_keys( $widgets ) ) + 1 : 1 );
				update_option( 'weavit_greviews_next', $id + 1, false ); // Ids are never used twice, so an old shortcode cannot show a different widget.
			}
			$widgets[ $id ] = array( 'name' => $text( 'name' ) ?: 'Google reviews ' . $id, 'atts' => weavit_greviews_clean( (array) ( $in['w'] ?? array() ) ), 'time' => time() );
			update_option( WEAVIT_GREVIEWS_WIDGETS, $widgets );
			wp_send_json_success( array( 'id' => $id, 'message' => 'Widget saved.' ) );

		case 'copy_widget':
			if ( isset( $widgets[ $id ] ) ) {
				$new             = max( (int) get_option( 'weavit_greviews_next', 1 ), max( array_keys( $widgets ) ) + 1 );
				$widgets[ $new ] = array( 'name' => $widgets[ $id ]['name'] . ' (copy)', 'time' => time() ) + $widgets[ $id ];
				$widgets[ $new ]['atts']['sitewide'] = 0;
				update_option( 'weavit_greviews_next', $new + 1, false );
				update_option( WEAVIT_GREVIEWS_WIDGETS, $widgets );
			}
			wp_send_json_success( array( 'reload' => 1 ) );

		case 'delete_widget':
			unset( $widgets[ $id ] );
			update_option( WEAVIT_GREVIEWS_WIDGETS, $widgets );
			wp_send_json_success( array( 'reload' => 1 ) );

		case 'save_review':
			$date   = $text( 'date' );
			$review = array(
				'id'     => $text( 'review' ),
				'author' => $text( 'author' ),
				'rating' => max( 1, min( 5, (int) $text( 'rating' ) ) ),
				'date'   => preg_match( '/^\d{4}-\d\d-\d\d$/', $date ) ? $date : '',
				'text'   => trim( sanitize_textarea_field( (string) ( $in['text'] ?? '' ) ) ),
				'photo'  => esc_url_raw( $text( 'photo' ) ),
				'url'    => esc_url_raw( $text( 'url' ) ),
			);
			if ( ! $review['author'] ) {
				wp_send_json_error( 'Add the name of the person who wrote the review.' );
			}
			$list = weavit_greviews_manual();
			$at   = $review['id'] ? array_search( $review['id'], array_column( $list, 'id' ), true ) : false;
			if ( false === $at ) {
				$review['id'] = 'm' . strtolower( wp_generate_password( 12, false ) );
				array_unshift( $list, $review );
			} else {
				$list[ $at ] = $review;
			}
			update_option( WEAVIT_GREVIEWS_MANUAL, $list, false );
			wp_send_json_success( array( 'reload' => 1, 'message' => false === $at ? 'Review added.' : 'Review saved.' ) );

		case 'delete_review':
			$key  = $text( 'review' );
			$list = array_values( array_filter( weavit_greviews_manual(), function ( $r ) use ( $key ) {
				return $r['id'] !== $key;
			} ) );
			update_option( WEAVIT_GREVIEWS_MANUAL, $list, false );
			if ( 't' === substr( $key, 0, 1 ) ) { // Brought in from another plugin: remember it, so the weekly check does not bring it back.
				update_option( WEAVIT_GREVIEWS_HIDDEN, array_values( array_unique( array_merge( (array) get_option( WEAVIT_GREVIEWS_HIDDEN, array() ), array( $key ) ) ) ), true );
			}
			wp_send_json_success( array( 'reload' => 1 ) );

		case 'toggle_review':
			$key    = $text( 'review' );
			$hidden = (array) get_option( WEAVIT_GREVIEWS_HIDDEN, array() );
			$hidden = in_array( $key, $hidden, true ) ? array_diff( $hidden, array( $key ) ) : array_merge( $hidden, array( $key ) );
			update_option( WEAVIT_GREVIEWS_HIDDEN, array_values( $hidden ), true );
			wp_send_json_success( array( 'reload' => 1 ) );

		case 'business':
			$s              = weavit_greviews_settings();
			$rating         = (float) str_replace( ',', '.', $text( 'rating' ) );
			$s['name']      = $text( 'name' );
			$s['rating']    = $rating ? max( 1, min( 5, round( $rating, 1 ) ) ) : '';
			$s['count']     = absint( $text( 'count' ) ) ?: '';
			$s['maps_url']  = esc_url_raw( $text( 'maps_url' ) );
			$s['min_stars'] = max( 1, min( 5, (int) $text( 'min_stars' ) ) );
			update_option( WEAVIT_GREVIEWS_OPTION, $s, false );
			wp_send_json_success( array( 'reload' => 1 ) );

		case 'connect':
			$s             = weavit_greviews_settings();
			$s['place_id'] = $text( 'place_id' );
			$s['api_key']  = $text( 'api_key' ) ?: $s['api_key']; // Blank keeps the saved key.
			$s['hours']    = max( 1, min( 24, (int) $text( 'hours' ) ) );
			if ( ! $s['place_id'] || ! $s['api_key'] ) {
				wp_send_json_error( 'Add both the Place ID and the API key.' );
			}
			update_option( WEAVIT_GREVIEWS_OPTION, $s, false );
			delete_transient( WEAVIT_GREVIEWS_CACHE );
			if ( ! weavit_greviews_api( true ) ) {
				wp_send_json_error( 'Saved, but Google did not accept it: ' . get_option( 'weavit_greviews_last_error', 'check the Place ID and key.' ) );
			}
			wp_send_json_success( array( 'reload' => 1, 'message' => 'Connected. Google answered.' ) );

		case 'disconnect':
			$s            = weavit_greviews_settings();
			$s['api_key'] = '';
			update_option( WEAVIT_GREVIEWS_OPTION, $s, false );
			delete_transient( WEAVIT_GREVIEWS_CACHE );
			wp_send_json_success( array( 'reload' => 1 ) );

		case 'import':
			$new = weavit_greviews_import();
			wp_send_json_success( array( 'reload' => 1, 'message' => $new ? $new . ' reviews brought in.' : 'Nothing new to bring in.' ) );

		case 'import_off':
			$s           = weavit_greviews_settings();
			$s['import'] = 0;
			update_option( WEAVIT_GREVIEWS_OPTION, $s, false );
			wp_send_json_success( array( 'reload' => 1 ) );

		case 'check':
			$new = weavit_greviews_check();
			wp_send_json_success( array( 'reload' => 1, 'message' => 'Checked. ' . ( $new ? $new . ' new reviews.' : 'Nothing new.' ) ) );
	}
	wp_send_json_error( 'Unknown request.', 400 );
} );

// ---- Pages ---------------------------------------------------------------------------------------------------

function weavit_greviews_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$tabs = array( 'overview' => 'Overview', 'widgets' => 'Widgets', 'reviews' => 'Reviews' );
	$tab  = sanitize_key( $_GET['tab'] ?? 'overview' ); // phpcs:ignore WordPress.Security.NonceVerification -- only picks the tab.
	$tab  = isset( $tabs[ $tab ] ) ? $tab : 'overview';
	$id   = sanitize_key( $_GET['widget'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification
	?>
	<div class="wrap wvgr">
		<header class="wvgr-top">
			<h1>Google Reviews</h1>
			<nav><?php foreach ( $tabs as $key => $label ) : ?><a href="<?php echo esc_url( weavit_greviews_url( $key ) ); ?>"<?php echo $key === $tab ? ' class="on" aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a><?php endforeach; ?></nav>
			<button type="button" class="button button-primary" data-connect="manual">Connect Reviews</button>
		</header>
		<hr class="wp-header-end">
		<p class="wvgr-msg" role="status" hidden></p>
		<?php
		if ( 'widgets' === $tab && $id ) {
			weavit_greviews_page_builder( $id );
		} else {
			call_user_func( 'weavit_greviews_page_' . $tab );
		}
		weavit_greviews_dialog();
		?>
	</div>
	<?php
}

function weavit_greviews_page_overview() {
	$data = weavit_google_reviews( false, true );
	if ( ! $data ) {
		?>
		<div class="wvgr-empty"><h2>No reviews yet</h2><p>Add reviews by hand, or connect Google with an API key. You can use both together.</p><button type="button" class="button button-primary" data-connect="manual">Connect Reviews</button></div>
		<?php
		return;
	}
	$all    = $data['reviews'];
	$total  = count( $all );
	$hidden = count( array_filter( array_column( $all, 'id' ), function ( $id ) {
		return in_array( $id, (array) get_option( WEAVIT_GREVIEWS_HIDDEN, array() ), true );
	} ) );
	$stars  = array_count_values( array_column( $all, 'rating' ) );
	$years  = array_count_values( array_filter( array_map( function ( $r ) {
		return substr( $r['date'] ?? '', 0, 4 );
	}, $all ) ) );
	if ( $years ) { // Years without a review still get a column, so the gaps are honest.
		$years = $years + array_fill_keys( range( max( min( array_keys( $years ) ), max( array_keys( $years ) ) - 7 ), max( array_keys( $years ) ) ), 0 );
		ksort( $years );
		$years = array_slice( $years, -8, null, true );
	}
	$get     = function ( ...$n ) use ( $stars ) {
		return array_sum( array_intersect_key( $stars, array_flip( $n ) ) );
	};
	$pct     = function ( $n ) use ( $total ) {
		return $total ? round( $n / $total * 100 ) : 0;
	};
	$s       = weavit_greviews_settings();
	$checked = (array) get_option( 'weavit_greviews_checked', array() );
	$next    = wp_next_scheduled( 'weavit_greviews_weekly' );
	?>
	<div class="wvgr-cards">
		<section><h2>Average rating</h2><p class="wvgr-big"><?php echo esc_html( number_format( $data['rating'], 1 ) ); ?> <i aria-hidden="true">&#9733;</i></p><p><?php echo weavit_greviews_has_api() ? 'Live from Google.' : 'From your saved details.'; ?></p></section>
		<section><h2>Total reviews</h2><p class="wvgr-big"><?php echo esc_html( number_format_i18n( $data['count'] ) ); ?></p><p><?php echo esc_html( $total . ' available here' . ( $hidden ? ', ' . $hidden . ' hidden' : '' ) . '.' ); ?></p></section>
		<section><h2>Automatic check</h2><p class="wvgr-big">Every week</p>
			<p>Last: <?php echo esc_html( $checked ? wp_date( 'j F Y, g:i a', $checked['time'] ) : 'not yet' ); ?><br>Next: <?php echo esc_html( $next ? wp_date( 'j F Y, g:i a', $next ) : 'not planned' ); ?></p>
			<p><?php echo esc_html( weavit_greviews_has_api() || $s['import'] ? 'Checks: ' . implode( ' and ', array_filter( array( weavit_greviews_has_api() ? 'Google' : '', $s['import'] ? 'the Widgets for Google Reviews plugin' : '' ) ) ) . '.' : 'Nothing is connected, so there is nothing to check yet. Reviews added by hand do not change.' ); ?></p>
			<button type="button" class="button" data-do="check">Check now</button></section>
		<section><h2>Star breakdown</h2><table class="wvgr-bars"><?php for ( $n = 5; $n; $n-- ) : ?><tr><th scope="row"><?php echo (int) $n; ?> <i aria-hidden="true">&#9733;</i><span class="screen-reader-text">stars</span></th><td><span style="width:<?php echo esc_attr( $pct( $get( $n ) ) ); ?>%"></span></td><td><?php echo esc_html( $get( $n ) . ' (' . $pct( $get( $n ) ) . '%)' ); ?></td></tr><?php endfor; ?></table></section>
		<section><h2>Reviews by year</h2>
			<?php if ( $years ) : ?><ol class="wvgr-years"><?php foreach ( $years as $year => $n ) : ?><li><b><?php echo (int) $n; ?></b><span style="height:<?php echo esc_attr( round( $n / max( $years ) * 100 ) ); ?>px"></span><?php echo (int) $year; ?></li><?php endforeach; ?></ol>
			<?php else : ?><p>Shows once reviews have dates.</p><?php endif; ?></section>
		<section><h2>How people feel</h2><table class="wvgr-bars wvgr-feel">
			<?php foreach ( array( 'Positive' => array( 4, 5 ), 'Neutral' => array( 3 ), 'Negative' => array( 1, 2 ) ) as $label => $n ) : ?><tr class="<?php echo esc_attr( strtolower( $label ) ); ?>"><th scope="row"><?php echo esc_html( $label ); ?></th><td><span style="width:<?php echo esc_attr( $pct( $get( ...$n ) ) ); ?>%"></span></td><td><?php echo esc_html( $get( ...$n ) . ' (' . $pct( $get( ...$n ) ) . '%)' ); ?></td></tr><?php endforeach; ?>
			</table><p>By stars: 4 and 5 positive, 3 neutral, 1 and 2 negative.</p></section>
	</div>
	<p class="description">The breakdown, years and feelings use the <?php echo (int) $total; ?> reviews available here, not all <?php echo esc_html( number_format_i18n( $data['count'] ) ); ?> on Google. Reply rate and reply time need the owner to sign in with Google, which is not available yet.</p>
	<?php
}

function weavit_greviews_page_widgets() {
	$widgets = (array) get_option( WEAVIT_GREVIEWS_WIDGETS, array() );
	$layouts = weavit_greviews_layouts();
	?>
	<p><a class="button button-primary" href="<?php echo esc_url( weavit_greviews_url( 'widgets', array( 'widget' => 'new' ) ) ); ?>">Create widget</a></p>
	<?php if ( ! $widgets ) : ?>
		<div class="wvgr-empty"><h2>No widgets yet</h2><p>Make a widget once, then use its shortcode on as many pages as you like. Change the widget and every page follows.</p></div>
		<?php
		return;
	endif;
	?>
	<table class="widefat striped wvgr-table">
		<thead><tr><th>Title</th><th>ID</th><th>Theme</th><th>Shortcode</th><th>Changed</th><th></th></tr></thead>
		<tbody>
		<?php foreach ( array_reverse( $widgets, true ) as $id => $w ) : ?>
			<tr>
				<td><a href="<?php echo esc_url( weavit_greviews_url( 'widgets', array( 'widget' => $id ) ) ); ?>"><strong><?php echo esc_html( $w['name'] ); ?></strong></a></td>
				<td><?php echo (int) $id; ?></td>
				<td><?php echo esc_html( strtok( $layouts[ $w['atts']['layout'] ] ?? '', ':' ) . ( ! empty( $w['atts']['sitewide'] ) ? ' (every page)' : '' ) ); ?></td>
				<td><input type="text" class="wvgr-code" readonly value="<?php echo esc_attr( '[weavit_google_reviews id="' . (int) $id . '"]' ); ?>" aria-label="Shortcode"> <button type="button" class="button" data-copy>Copy</button></td>
				<td><?php echo esc_html( wp_date( 'j M Y, g:i a', $w['time'] ?? 0 ) ); ?></td>
				<td><button type="button" class="button-link" data-do="copy_widget" data-id="<?php echo (int) $id; ?>">Duplicate</button> <button type="button" class="button-link button-link-delete" data-do="delete_widget" data-id="<?php echo (int) $id; ?>" data-sure="Delete this widget? Pages that use its shortcode will show nothing there.">Delete</button></td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
	<?php
}

function weavit_greviews_page_builder( $id ) {
	$widgets = (array) get_option( WEAVIT_GREVIEWS_WIDGETS, array() );
	$w       = $widgets[ (int) $id ] ?? array( 'name' => 'Google reviews', 'atts' => array( 'layout' => 'slider', 'arrows' => 'sides', 'header' => 'side', 'header_name' => 1, 'buttons' => 'buttons', 'logo' => 1, 'per_view' => 3, 'long' => 'scroll', 'accent' => '#0b6f86' ) );
	$id      = isset( $widgets[ (int) $id ] ) ? (int) $id : 0;
	$atts    = $w['atts'] + weavit_greviews_defaults() + array( 'sitewide' => 0 );
	?>
	<form class="wvgr-build" data-id="<?php echo (int) $id; ?>">
		<div class="wvgr-stage">
			<div class="wvgr-bar">
				<input type="text" name="name" value="<?php echo esc_attr( $w['name'] ); ?>" aria-label="Widget title" class="wvgr-name">
				<label>Shortcode <input type="text" class="wvgr-code" readonly value="<?php echo $id ? esc_attr( '[weavit_google_reviews id="' . $id . '"]' ) : 'Save to get one'; ?>"></label>
				<button type="button" class="button" data-copy<?php disabled( ! $id ); ?>>Copy</button>
				<span class="wvgr-sizes" role="group" aria-label="Preview size"><button type="button" data-size="390" aria-label="Phone"><span class="dashicons dashicons-smartphone"></span></button><button type="button" data-size="780" aria-label="Tablet"><span class="dashicons dashicons-tablet"></span></button><button type="button" data-size="" class="on" aria-label="Computer"><span class="dashicons dashicons-desktop"></span></button></span>
				<button class="button button-primary">Save widget</button>
			</div>
			<p class="wvgr-sample" hidden>These are sample reviews, to show the design. They are never shown on the site. Use Connect Reviews to add yours.</p>
			<div class="wvgr-view"><iframe title="Preview" sandbox="allow-scripts allow-popups"></iframe></div>
			<p class="description">On the site the widget uses the theme's own font. To use it in a theme file: <code>&lt;?php echo do_shortcode( '[weavit_google_reviews id="<?php echo $id ? (int) $id : 'number'; ?>"]' ); ?&gt;</code></p>
		</div>
		<aside class="wvgr-panel">
			<p class="wvgr-field"><label for="wvgr-layout">Theme</label><select id="wvgr-layout" name="w[layout]"><?php foreach ( weavit_greviews_layouts() as $key => $label ) : ?><option value="<?php echo esc_attr( $key ); ?>" title="<?php echo esc_attr( $label ); ?>"<?php selected( $atts['layout'], $key ); ?>><?php echo esc_html( 'slider' === $key ? 'Slider' : strtok( $label, ':' ) ); ?></option><?php endforeach; ?></select></p>
			<?php foreach ( weavit_greviews_schema() as $title => $fields ) : ?>
				<details><summary><?php echo esc_html( $title ); ?></summary>
				<?php
				foreach ( $fields as $key => $f ) {
					weavit_greviews_field( $key, $f, $atts[ $key ] );
				}
				?>
				</details>
			<?php endforeach; ?>
		</aside>
	</form>
	<?php
}

function weavit_greviews_field( $key, $f, $value ) {
	$fid  = 'wvgr-' . $key;
	$name = 'w[' . $key . ']';
	echo '<p class="wvgr-field"' . ( ! empty( $f[3] ) ? ' data-only="' . esc_attr( implode( ' ', $f[3] ) ) . '"' : '' ) . '>';
	if ( 'check' === $f[1] ) {
		echo '<label><input type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . checked( $value, 1, false ) . '> ' . esc_html( $f[0] ) . '</label></p>';
		return;
	}
	echo '<label for="' . esc_attr( $fid ) . '">' . esc_html( $f[0] ) . '</label>';
	if ( 'select' === $f[1] ) {
		echo '<select id="' . esc_attr( $fid ) . '" name="' . esc_attr( $name ) . '">';
		foreach ( $f[2] as $v => $label ) {
			echo '<option value="' . esc_attr( $v ) . '"' . selected( (string) $value, (string) $v, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
	} elseif ( 'number' === $f[1] ) {
		echo '<input type="number" id="' . esc_attr( $fid ) . '" name="' . esc_attr( $name ) . '" min="' . (int) $f[2][0] . '" max="' . (int) $f[2][1] . '" value="' . esc_attr( $value ) . '">';
	} elseif ( 'color' === $f[1] ) {
		echo '<span class="wvgr-colour"><input type="color" aria-label="' . esc_attr( 'Pick: ' . $f[0] ) . '" value="' . esc_attr( $value ?: '#ffffff' ) . '"><input type="text" id="' . esc_attr( $fid ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" placeholder="Standard" maxlength="7"></span>';
	} else {
		echo '<input type="text" id="' . esc_attr( $fid ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" placeholder="' . esc_attr( $f[2] ?? '' ) . '">';
	}
	echo '</p>';
}

function weavit_greviews_page_reviews() {
	$data   = weavit_google_reviews( false, true );
	$hidden = (array) get_option( WEAVIT_GREVIEWS_HIDDEN, array() );
	$min    = (int) weavit_greviews_settings()['min_stars'];
	?>
	<p><button type="button" class="button button-primary" data-connect="manual">Add a review</button></p>
	<?php if ( empty( $data['reviews'] ) ) : ?>
		<div class="wvgr-empty"><h2>No reviews yet</h2><p>Add them by hand, or use Connect Reviews.</p></div>
		<?php
		return;
	endif;
	?>
	<table class="widefat striped wvgr-table">
		<thead><tr><th>Name</th><th>Rating</th><th>Review</th><th>Date</th><th>From</th><th>On the site</th><th></th></tr></thead>
		<tbody>
		<?php
		foreach ( $data['reviews'] as $r ) :
			$off    = in_array( $r['id'], $hidden, true );
			$manual = 'manual' === $r['src'];
			$state  = $off ? 'Hidden' : ( '' === trim( $r['text'] ) ? 'Not shown: no text' : ( $r['rating'] < $min ? 'Not shown: under ' . $min . ' stars' : 'Shown' ) );
			?>
			<tr<?php echo $off ? ' class="off"' : ''; ?>>
				<td><strong><?php echo esc_html( $r['author'] ); ?></strong></td>
				<td><?php echo (int) $r['rating']; ?> <i aria-hidden="true">&#9733;</i></td>
				<td><?php echo esc_html( wp_trim_words( $r['text'], 24, '…' ) ); ?></td>
				<td><?php echo esc_html( $r['when'] ); ?></td>
				<td><?php echo $manual ? ( 't' === $r['id'][0] ? 'Brought in' : 'Added by hand' ) : 'Google, live'; ?></td>
				<td><?php echo esc_html( $state ); ?></td>
				<td><button type="button" class="button-link" data-do="toggle_review" data-review="<?php echo esc_attr( $r['id'] ); ?>"><?php echo $off ? 'Show' : 'Hide'; ?></button>
				<?php if ( $manual ) : ?>
					<button type="button" class="button-link" data-edit="<?php echo esc_attr( wp_json_encode( array( 'review' => $r['id'] ) + array_intersect_key( $r, array_flip( array( 'author', 'rating', 'date', 'text', 'photo', 'url' ) ) ) ) ); ?>">Edit</button>
					<button type="button" class="button-link button-link-delete" data-do="delete_review" data-review="<?php echo esc_attr( $r['id'] ); ?>" data-sure="Delete this review from the site? It stays on Google.">Delete</button>
				<?php endif; ?></td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
	<?php
}

function weavit_greviews_dialog() {
	$s     = weavit_greviews_settings();
	$table = weavit_greviews_import_table();
	$api   = weavit_greviews_has_api();
	$nav   = array( 'manual' => 'Add manually', 'business' => 'Score and links' ) + ( $table ? array( 'import' => 'Bring in saved reviews' ) : array() ) + array( 'google' => 'Google API key', 'link' => 'Create sign-in link' );
	?>
	<dialog class="wvgr-dialog" aria-labelledby="wvgr-dt">
		<header><h2 id="wvgr-dt">Connect Reviews</h2><p>Add reviews by hand with no Google connection, or connect Google. You can use both together.</p><button type="button" class="wvgr-x" aria-label="Close">&times;</button></header>
		<div class="wvgr-cols">
			<nav><?php foreach ( $nav as $key => $label ) : ?><button type="button" data-pane="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?><?php echo ( 'google' === $key && $api ) || ( 'import' === $key && $s['import'] ) ? '<span class="wvgr-dot" title="On"></span>' : ''; ?></button><?php endforeach; ?></nav>
			<div>
				<p class="wvgr-err" role="alert" hidden></p>
				<form data-pane="manual" data-do="save_review">
					<input type="hidden" name="review">
					<p>Copy the review from Google exactly as it was written. Only add real reviews.</p>
					<div class="wvgr-two"><p class="wvgr-field"><label for="gr-author">Name</label><input type="text" id="gr-author" name="author" required></p>
					<p class="wvgr-field"><label for="gr-rating">Stars</label><select id="gr-rating" name="rating"><?php for ( $n = 5; $n; $n-- ) : ?><option><?php echo (int) $n; ?></option><?php endfor; ?></select></p>
					<p class="wvgr-field"><label for="gr-date">Date</label><input id="gr-date" name="date" type="date"></p></div>
					<p class="wvgr-field"><label for="gr-text">Review</label><textarea id="gr-text" name="text" rows="5"></textarea></p>
					<div class="wvgr-two"><p class="wvgr-field"><label for="gr-url">Link to the review (optional)</label><input id="gr-url" name="url" type="url"></p>
					<p class="wvgr-field"><label for="gr-photo">Photo address (optional)</label><input id="gr-photo" name="photo" type="url"></p></div>
					<button class="button button-primary">Save review</button>
				</form>
				<form data-pane="business" data-do="business">
					<p><?php echo $api ? 'Google is connected, so the name, score, count and links come live from Google. These are used only if Google does not answer.' : 'Copy these from the Google profile. Leave the score and count empty to work them out from the reviews added here.'; ?></p>
					<p class="wvgr-field"><label for="gb-name">Business name</label><input type="text" id="gb-name" name="name" value="<?php echo esc_attr( $s['name'] ); ?>"></p>
					<div class="wvgr-two"><p class="wvgr-field"><label for="gb-rating">Google score</label><input type="text" id="gb-rating" name="rating" inputmode="decimal" placeholder="4.8" value="<?php echo esc_attr( $s['rating'] ); ?>"></p>
					<p class="wvgr-field"><label for="gb-count">Number of reviews</label><input id="gb-count" name="count" type="number" min="0" value="<?php echo esc_attr( $s['count'] ); ?>"></p>
					<p class="wvgr-field"><label for="gb-min">Lowest rating to show</label><select id="gb-min" name="min_stars"><?php for ( $n = 5; $n; $n-- ) : ?><option value="<?php echo (int) $n; ?>"<?php selected( (int) $s['min_stars'], $n ); ?>><?php echo esc_html( 5 === $n ? '5 stars' : $n . ' stars and up' ); ?></option><?php endfor; ?></select></p></div>
					<p class="wvgr-field"><label for="gb-url">Link to all reviews on Google (optional)</label><input id="gb-url" name="maps_url" type="url" value="<?php echo esc_attr( $s['maps_url'] ); ?>"></p>
					<button class="button button-primary">Save</button>
				</form>
				<?php if ( $table ) : ?>
				<form data-pane="import" data-do="import">
					<p>The Widgets for Google Reviews (Trustindex) plugin has saved reviews on this site. Bring them in here, then new ones it downloads are added by the weekly check. Its free version only downloads when someone presses refresh in that plugin.</p>
					<button class="button button-primary">Bring them in</button>
					<?php if ( $s['import'] ) : ?><button type="button" class="button" data-do="import_off">Stop the weekly import</button><?php endif; ?>
				</form>
				<?php endif; ?>
				<form data-pane="google" data-do="connect">
					<p>No sign-in needed. Google gives the live score, the count and up to 5 reviews. They update by themselves.</p>
					<p class="wvgr-field"><label for="gg-place">Place ID</label><input type="text" id="gg-place" name="place_id" value="<?php echo esc_attr( $s['place_id'] ); ?>" placeholder="ChIJ..."></p>
					<p class="wvgr-field"><label for="gg-key">Google API key</label><input id="gg-key" name="api_key" type="password" autocomplete="off" placeholder="<?php echo $s['api_key'] ? esc_attr( 'saved (ends ' . substr( $s['api_key'], -4 ) . '), leave blank to keep' ) : ''; ?>"></p>
					<p class="wvgr-field"><label for="gg-hours">Ask Google again every (hours, up to 24)</label><input id="gg-hours" name="hours" type="number" min="1" max="24" value="<?php echo esc_attr( $s['hours'] ); ?>"></p>
					<p class="description">Needs a Google Cloud project with Places API (New) switched on. Limit the key to this site's server and to that API.</p>
					<button class="button button-primary">Save and test</button>
					<?php if ( $s['api_key'] ) : ?><button type="button" class="button" data-do="disconnect" data-sure="Remove the saved API key? Reviews added by hand stay.">Disconnect</button><?php endif; ?>
				</form>
				<div data-pane="link">
					<p><strong>Not available yet.</strong> This will make a link you send to the business owner. They sign in with Google once, and all reviews then stay up to date by themselves.</p>
					<p>Google has to approve our access to its Business Profile service first. Until then, add reviews by hand or use an API key.</p>
				</div>
			</div>
		</div>
	</dialog>
	<?php
}
