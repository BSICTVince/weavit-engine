<?php
/**
 * Google Reviews: shows the business's Google rating, review count and reviews. Replaces Trustindex style plugins.
 * Reviews come from two places, used together:
 *  - Added by hand (no Google connection): stored in the WEAVIT_GREVIEWS_MANUAL option.
 *  - Google's Places API (New): needs a Place ID and an API key, gives the live score and up to 5 reviews.
 * The dashboard, widgets and review screens are in inc/google-reviews-admin.php.
 *
 * Google's rules, kept on purpose:
 *  - The API returns at most 5 reviews. Every card shows the author's name and a link back to Google.
 *  - Review text from the API is not stored in the database. It is held in a short-lived transient (default 6 hours, max 24),
 *    then fetched again. A failed fetch is remembered for 10 minutes only so Google is not hit on every page view.
 *  - From the API, the Place ID is the only thing stored long term.
 *
 * Use it from a theme:  $data = weavit_google_reviews();  (false when not set up or Google did not answer)
 * Or in content:        [weavit_google_reviews id="1"]  (a widget saved in Weavit > Google Reviews)
 *                       [weavit_google_reviews layout="slider" limit="5" min_rating="4"]  (all layouts: weavit_greviews_layouts())
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Defined before the module check: PHP still declares the functions below when the module is off, so a theme that
// calls them must not hit an undefined constant.
const WEAVIT_GREVIEWS_OPTION = 'weavit_google_reviews_settings';
const WEAVIT_GREVIEWS_CACHE  = 'weavit_google_reviews_cache';
const WEAVIT_GREVIEWS_MANUAL  = 'weavit_google_reviews_manual';  // Reviews added by hand: list of id, author, rating, date, text, photo, url.
const WEAVIT_GREVIEWS_HIDDEN  = 'weavit_google_reviews_hidden';  // Ids of reviews that are never shown.
const WEAVIT_GREVIEWS_WIDGETS = 'weavit_google_reviews_widgets'; // Saved widgets: id => array( name, atts ).

if ( ! bootg_module_enabled( 'google-reviews' ) ) {
	return;
}

function weavit_greviews_settings() {
	return wp_parse_args( get_option( WEAVIT_GREVIEWS_OPTION, array() ), array(
		'place_id'  => '',
		'api_key'   => '',
		'hours'     => 6,
		'min_stars' => 4,
		// Shown when Google is not connected. Empty rating and count are worked out from the reviews added by hand.
		'name'      => '',
		'rating'    => '',
		'count'     => '',
		'maps_url'  => '',
		'import'    => 0, // 1 = the weekly check also brings in new reviews saved by "Widgets for Google Reviews".
	) );
}

function weavit_greviews_has_api() {
	$s = weavit_greviews_settings();
	return $s['place_id'] && $s['api_key'];
}

function weavit_greviews_manual() {
	return array_values( (array) get_option( WEAVIT_GREVIEWS_MANUAL, array() ) );
}

function weavit_greviews_ready() {
	if ( ! bootg_module_enabled( 'google-reviews' ) ) {
		return false; // module off: nothing is fetched or shown
	}
	return weavit_greviews_has_api() || weavit_greviews_manual();
}

/** Calls Google. Returns the cleaned data array, or a WP_Error that says what went wrong. */
function weavit_greviews_fetch() {
	$s = weavit_greviews_settings();
	if ( ! weavit_greviews_has_api() ) {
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
			'date'   => substr( (string) ( $r['publishTime'] ?? '' ), 0, 10 ),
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

/** Everything to show: Google's answer plus the reviews added by hand. False when there is nothing (render nothing). */
function weavit_google_reviews( $refresh = false, $with_hidden = false ) {
	if ( ! weavit_greviews_ready() ) {
		return false;
	}
	$s      = weavit_greviews_settings();
	$manual = weavit_greviews_manual();
	$data   = weavit_greviews_has_api() ? weavit_greviews_api( $refresh ) : false;
	if ( ! $data && ! $manual ) {
		return false;
	}
	if ( ! $data ) {
		$stars = array_column( $manual, 'rating' );
		$place = rawurlencode( $s['place_id'] );
		$data  = array(
			'name'      => $s['name'],
			'rating'    => $s['rating'] ? (float) $s['rating'] : round( array_sum( $stars ) / count( $stars ), 1 ),
			'count'     => $s['count'] ? (int) $s['count'] : count( $manual ),
			'maps_url'  => $s['maps_url'] ?: ( $place ? 'https://search.google.com/local/reviews?placeid=' . $place : '' ),
			'write_url' => $place ? 'https://search.google.com/local/writereview?placeid=' . $place : '',
			'reviews'   => array(),
		);
	}
	// The same person's review from Google wins over the copy added by hand.
	$seen = array();
	foreach ( $data['reviews'] as $i => $r ) {
		$name                         = mb_strtolower( trim( $r['author'] ) );
		$seen[ $name ]                = true;
		$data['reviews'][ $i ]['id']  = 'g' . md5( $name );
		$data['reviews'][ $i ]['src'] = 'google';
	}
	foreach ( $manual as $r ) {
		if ( ! isset( $seen[ mb_strtolower( trim( $r['author'] ) ) ] ) ) {
			$data['reviews'][] = $r + array( 'when' => $r['date'] ? mysql2date( 'F Y', $r['date'] ) : '', 'src' => 'manual' );
		}
	}
	if ( ! $with_hidden ) {
		$hidden          = (array) get_option( WEAVIT_GREVIEWS_HIDDEN, array() );
		$data['reviews'] = array_values( array_filter( $data['reviews'], function ( $r ) use ( $hidden ) {
			return ! in_array( $r['id'], $hidden, true );
		} ) );
	}
	return $data;
}

/** Cached answer from Google. False when Google is not answering. */
function weavit_greviews_api( $refresh = false ) {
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

// ---- Layouts and styles ---------------------------------------------------------------------------------------
//
// [weavit_google_reviews layout="slider" style="soft" limit="6" min_rating="4"]
//   layout: list | grid | masonry | slider | spotlight | marquee | quote | badge
//   style:  classic | soft | accent | filled | minimal            (the look of each card)
//   extras: cols="3" (grid, masonry) theme="dark" accent="#0ea5c6" chars="220" photos="0"
//           autoplay="1" speed="5" (slider, spotlight: seconds per move)  dots="0"
// Every card links the author's name to Google and every layout links to the full list, as Google requires.
// Colours come from CSS variables, so a theme can restyle them: --wv-accent, --wv-ink, --wv-card, --wv-line, --wv-radius.

function weavit_greviews_layouts() {
	return array(
		'list'      => 'List: cards stacked one under another',
		'grid'      => 'Grid: 2, 3 or 4 cards across, equal height',
		'masonry'   => 'Masonry: columns of cards with natural heights',
		'slider'    => 'Carousel: several cards, arrows and dots, swipe on phones',
		'spotlight' => 'Spotlight carousel: one large review at a time, fades between',
		'marquee'   => 'Ticker: cards drift across by themselves, pause on hover',
		'quote'     => 'Quote: one large review',
		'tag'       => 'Tag: small score label, sits beside a button or in a footer',
		'flash'     => 'Flash: small pop-up in the corner, one review at a time',
		'badge'     => 'Badge: rating and review count only',
		'rating'    => 'Rating template: business name, score and review buttons',
	);
}

function weavit_greviews_card_styles() {
	return array(
		'classic' => 'Classic: white card with a thin border',
		'soft'    => 'Soft: no border, gentle shadow',
		'accent'  => 'Accent: thick coloured top edge',
		'filled'  => 'Filled: solid accent colour, white text',
		'minimal' => 'Minimal: no box, large quote mark',
	);
}

/** Made-up reviews for the admin layout gallery only. Never shown on the public site. */
function weavit_greviews_sample() {
	$mk = function ( $a, $t, $w ) {
		return array( 'author' => $a, 'photo' => '', 'url' => '', 'rating' => 5, 'when' => $w, 'text' => $t );
	};
	return array(
		'name'      => 'Sample business',
		'rating'    => 4.9,
		'count'     => 42,
		'maps_url'  => '#',
		'write_url' => '#',
		'reviews'   => array(
			$mk( 'Sample Name', 'Clear, friendly and always on top of things. Our books went from a mess to something we can finally trust, and tax time is no longer a scramble.', 'a month ago' ),
			$mk( 'Another Person', 'Explains everything in plain English. I always know where the business stands.', '2 months ago' ),
			$mk( 'Third Reviewer', 'Quick to reply, tidy work and no surprises on the invoice. Would recommend to any small business owner who is tired of doing it themselves after hours.', '3 months ago' ),
			$mk( 'Fourth Reviewer', 'Setting up the payroll took one afternoon. Stress gone.', '4 months ago' ),
			$mk( 'Fifth Reviewer', 'They found two things my last bookkeeper missed and fixed both in the same week. Honest, careful and easy to talk to.', '5 months ago' ),
		),
	);
}

/** CSS and the one small script, printed once per page. */
function weavit_greviews_assets() {
	static $done = false;
	if ( $done ) {
		return '';
	}
	$done = true;
	$css  = '.weavit-gr{--wv-accent:#0ea5c6;--wv-ink:#1f2937;--wv-muted:#6b7280;--wv-card:#fff;--wv-line:#e5e7eb;--wv-star:#fbbc04;--wv-radius:14px;font-family:inherit;color:var(--wv-ink);line-height:1.5}'
		. '.weavit-gr--dark{--wv-ink:#f3f4f6;--wv-muted:#cbd5e1;--wv-card:#1e293b;--wv-line:#334155}'
		. '.weavit-gr *{box-sizing:border-box}.weavit-gr a{color:inherit}'
		. '.weavit-gr__stars{display:inline-flex;gap:2px;color:var(--wv-star);vertical-align:middle}.weavit-gr__stars svg{width:18px;height:18px;fill:currentColor}.weavit-gr__stars .off{color:var(--wv-line)}'
		. '.weavit-gr__head{display:flex;flex-wrap:wrap;align-items:center;gap:10px;margin:0 0 18px;font-size:15px}.weavit-gr__head strong{font-size:26px;line-height:1}'
		/* card + card styles */
		. '.weavit-gr .weavit-gr__card{position:relative;margin:0;padding:22px;color:var(--wv-ink);font-size:inherit;font-style:normal;font-weight:400;line-height:1.5;text-align:inherit;quotes:none;background:var(--wv-card);border:1px solid var(--wv-line);border-radius:var(--wv-radius);display:flex;flex-direction:column;gap:12px;height:100%}'
		. '.weavit-gr .weavit-gr__text{margin:0;font-size:var(--wv-size,15px);line-height:1.5;color:inherit;font-weight:400;flex:1}.weavit-gr .weavit-gr__by a,.weavit-gr .weavit-gr__tag,.weavit-gr .weavit-gr__badge{color:inherit}.weavit-gr .weavit-gr__more{font-size:13px;color:var(--wv-accent);text-decoration:none;font-weight:600}'
		. '.weavit-gr__by{display:flex;align-items:center;gap:10px;font-size:14px}.weavit-gr__by small{display:block;color:var(--wv-muted);font-size:12px}.weavit-gr__by a{font-weight:600;text-decoration:none}'
		. '.weavit-gr__av{width:40px;height:40px;border-radius:50%;object-fit:cover;flex:none;background:var(--wv-accent);color:#fff;display:inline-flex;align-items:center;justify-content:center;font-weight:700}'
		. '.weavit-gr--s-soft .weavit-gr__card{border-color:transparent;box-shadow:0 6px 24px rgba(15,23,42,.10)}'
		. '.weavit-gr--s-accent .weavit-gr__card{border-color:var(--wv-line);border-top:4px solid var(--wv-accent)}'
		. '.weavit-gr--s-filled .weavit-gr__card{background:var(--wv-accent);border-color:var(--wv-accent);color:#fff}.weavit-gr--s-filled .weavit-gr__by small,.weavit-gr--s-filled .weavit-gr__more{color:rgba(255,255,255,.85)}.weavit-gr--s-filled .weavit-gr__stars{color:#fff}.weavit-gr--s-filled .weavit-gr__av{background:#fff;color:var(--wv-accent)}'
		. '.weavit-gr--s-minimal .weavit-gr__card{background:transparent;border:0;padding:6px 4px 6px 0}.weavit-gr--s-minimal .weavit-gr__card:before{content:"\201C";font-family:Georgia,serif;font-size:56px;line-height:.6;color:var(--wv-accent);height:24px}'
		. '.weavit-gr .weavit-gr__head{margin:0 0 18px}.weavit-gr .weavit-gr__foot{margin:18px 0 0;font-size:14px;display:flex;flex-wrap:wrap;gap:6px 16px}.weavit-gr .weavit-gr__foot a{color:var(--wv-accent);font-weight:600;text-decoration:none}'
		/* list, grid, masonry */
		. '.weavit-gr__list{display:grid;gap:14px}'
		. '.weavit-gr__grid{display:grid;gap:16px;grid-template-columns:repeat(var(--cols,3),minmax(0,1fr))}'
		. '.weavit-gr__masonry{column-count:var(--cols,3);column-gap:16px}.weavit-gr__masonry>.weavit-gr__card{display:flex;height:auto;margin:0 0 16px;break-inside:avoid}'
		. '@media(max-width:820px){.weavit-gr__grid{grid-template-columns:repeat(var(--cols-t,2),minmax(0,1fr))}.weavit-gr__masonry{column-count:var(--cols-t,2)}}@media(max-width:560px){.weavit-gr__grid{grid-template-columns:repeat(var(--cols-p,1),minmax(0,1fr))}.weavit-gr__masonry{column-count:var(--cols-p,1)}}'
		/* carousel */
		. '.weavit-gr__slider{position:relative}.weavit-gr__track{display:flex;gap:16px;overflow-x:auto;scroll-snap-type:x mandatory;scrollbar-width:none;padding:2px 2px 8px;-webkit-overflow-scrolling:touch}.weavit-gr__track::-webkit-scrollbar{display:none}'
		. '.weavit-gr__track>.weavit-gr__card{flex:0 0 min(340px,85%);scroll-snap-align:start;height:auto}'
		. '.weavit-gr__nav{display:flex;align-items:center;gap:8px;margin-top:14px}.weavit-gr__nav button.weavit-gr__arrow{width:40px;height:40px;border-radius:50%;border:1px solid var(--wv-line);background:var(--wv-card);color:var(--wv-ink);font-size:18px;cursor:pointer;line-height:1;padding:0}.weavit-gr__nav button.weavit-gr__arrow:hover{border-color:var(--wv-accent);color:var(--wv-accent)}.weavit-gr__nav button:focus-visible{outline:2px solid var(--wv-accent);outline-offset:2px}'
		. '.weavit-gr__dots{display:flex;gap:8px;margin-left:10px}.weavit-gr__dots button{width:9px;height:9px;border-radius:50%;border:0;padding:0;background:var(--wv-line);cursor:pointer}.weavit-gr__dots button[aria-current=true]{background:var(--wv-accent);width:22px;border-radius:6px}'
		/* spotlight */
		. '.weavit-gr--spotlight{max-width:780px;margin:0 auto;text-align:center}.weavit-gr__stage{display:grid}.weavit-gr__stage>.weavit-gr__card{grid-area:1/1;opacity:0;visibility:hidden;transition:opacity .5s;align-items:center;justify-content:center}.weavit-gr__stage>.weavit-gr__card.is-on{opacity:1;visibility:visible}.weavit-gr--spotlight .weavit-gr__text{font-size:clamp(17px,2.2vw,22px);line-height:1.5;flex:0 0 auto}.weavit-gr--spotlight .weavit-gr__nav{justify-content:center}.weavit-gr--spotlight .weavit-gr__by{justify-content:center;text-align:left}'
		/* ticker */
		. '.weavit-gr__ticker{overflow:hidden;-webkit-mask-image:linear-gradient(90deg,transparent,#000 6%,#000 94%,transparent);mask-image:linear-gradient(90deg,transparent,#000 6%,#000 94%,transparent)}.weavit-gr__ticker-in{display:flex;width:max-content;padding:4px 0;animation:weavit-gr-tick var(--dur,40s) linear infinite}.weavit-gr__ticker:hover .weavit-gr__ticker-in,.weavit-gr__ticker:focus-within .weavit-gr__ticker-in{animation-play-state:paused}.weavit-gr__ticker .weavit-gr__card{width:320px;flex:none;height:auto;margin-right:16px}.weavit-gr__dup{display:contents}'
		. '@keyframes weavit-gr-tick{to{transform:translateX(-50%)}}@media(prefers-reduced-motion:reduce){.weavit-gr__ticker{-webkit-mask-image:none;mask-image:none;overflow-x:auto}.weavit-gr__ticker-in{animation:none}.weavit-gr__dup{display:none}}'
		/* single quote + badge */
		. '.weavit-gr--quote{text-align:center;max-width:760px;margin:0 auto}.weavit-gr--quote .weavit-gr__text{font-size:clamp(18px,2.4vw,24px);line-height:1.45;flex:0 0 auto}.weavit-gr--quote .weavit-gr__card{align-items:center;border:0;background:transparent;padding:0;color:inherit;box-shadow:none}.weavit-gr--quote .weavit-gr__card:before{display:none}.weavit-gr--quote .weavit-gr__by{justify-content:center;text-align:left}'
		. '.weavit-gr--badge{display:inline-block}.weavit-gr__badge{display:inline-flex;align-items:center;gap:10px;padding:10px 16px;border:1px solid var(--wv-line);border-radius:999px;background:var(--wv-card);text-decoration:none;font-size:14px}.weavit-gr__badge strong{font-size:20px;line-height:1}.weavit-gr__badge:hover{border-color:var(--wv-accent)}'
		/* header beside the reviews, buttons, Google logo, long reviews, cards per view, arrows at the sides */
		. '.weavit-gr__head .weavit-gr__name{flex-basis:100%;font-weight:700;font-size:17px}.weavit-gr__g{width:18px;height:18px;flex:none}.weavit-gr__card>.weavit-gr__g{position:absolute;top:22px;right:22px}'
		. '.weavit-gr--side{display:grid;grid-template-columns:minmax(170px,220px) minmax(0,1fr);gap:6px 28px;align-items:center}.weavit-gr.weavit-gr--side .weavit-gr__head{margin:0;grid-row:1/3}.weavit-gr--side .weavit-gr__foot{grid-column:2}@media(max-width:700px){.weavit-gr--side{display:block}.weavit-gr.weavit-gr--side .weavit-gr__head{margin-bottom:18px}}'
		. '.weavit-gr--btns .weavit-gr__foot a{background:var(--wv-accent);color:#fff;padding:9px 16px;border-radius:999px}.weavit-gr--btns .weavit-gr__foot a:hover{filter:brightness(.92)}'
		. '.weavit-gr .weavit-gr__text--scroll{max-height:9em;overflow-y:auto;flex:0 1 auto;padding-right:6px}.weavit-gr button.weavit-gr__more{border:0;background:none;padding:0;cursor:pointer;font-family:inherit}'
		. '.weavit-gr--per .weavit-gr__track>.weavit-gr__card{flex-basis:max(230px,calc((100% - (var(--per) - 1)*16px)/var(--per)))}@media(max-width:820px){.weavit-gr--per .weavit-gr__track>.weavit-gr__card{flex-basis:max(230px,calc((100% - 16px)/2))}}@media(max-width:560px){.weavit-gr--per .weavit-gr__track>.weavit-gr__card{flex-basis:88%}}'
		. '@media(min-width:561px){.weavit-gr--sides .weavit-gr__slider{padding:0 52px}.weavit-gr--sides .weavit-gr__slider .weavit-gr__arrow{position:absolute;top:calc(50% - 30px)}.weavit-gr--sides .weavit-gr__arrow[data-dir="-1"]{left:0}.weavit-gr--sides .weavit-gr__arrow[data-dir="1"]{right:0}.weavit-gr--sides .weavit-gr__nav{justify-content:center;min-height:9px}.weavit-gr--sides .weavit-gr__dots{margin:0}}'
		/* tag, rating template, corner position, flash */
		. '.weavit-gr--tag,.weavit-gr--rating{display:inline-block}.weavit-gr__tag{display:inline-flex;align-items:center;gap:6px;padding:4px 10px;border:1px solid var(--wv-line);border-radius:6px;background:var(--wv-card);text-decoration:none;font-size:13px;line-height:1.4}.weavit-gr__tag .weavit-gr__stars svg{width:13px;height:13px}.weavit-gr__tag .weavit-gr__g{width:14px;height:14px}'
		. '.weavit-gr__rating{padding:24px 28px;background:var(--wv-card);border:1px solid var(--wv-line);border-radius:var(--wv-radius);text-align:center}.weavit-gr__rating .weavit-gr__name{display:block;font-weight:700;font-size:17px}.weavit-gr__rating strong{display:block;font-size:46px;line-height:1.15}.weavit-gr__rating .weavit-gr__stars svg{width:24px;height:24px}.weavit-gr__rating small{display:block;color:var(--wv-muted);font-size:14px;margin-top:6px}.weavit-gr--rating .weavit-gr__foot{justify-content:center}.weavit-gr--s-soft .weavit-gr__rating{border-color:transparent;box-shadow:0 6px 24px rgba(15,23,42,.10)}.weavit-gr--s-accent .weavit-gr__rating{border-top:4px solid var(--wv-accent)}'
		. '.weavit-gr--fix{position:fixed;bottom:18px;z-index:9990}.weavit-gr--left{left:18px}.weavit-gr--right{right:18px}.weavit-gr--fix .weavit-gr__tag,.weavit-gr--fix .weavit-gr__badge,.weavit-gr--fix .weavit-gr__rating{box-shadow:0 6px 24px rgba(15,23,42,.18)}'
		. '.weavit-gr--flash{width:min(340px,calc(100vw - 36px));visibility:hidden;opacity:0;transform:translateY(14px);transition:opacity .35s,transform .35s,visibility .35s}.weavit-gr--flash.is-open{visibility:visible;opacity:1;transform:none}.weavit-gr--flash .weavit-gr__card{box-shadow:0 10px 34px rgba(15,23,42,.22);padding:18px;height:auto}.weavit-gr--flash .weavit-gr__stage{align-items:end}.weavit-gr--flash .weavit-gr__stage>.weavit-gr__card{align-items:stretch}.weavit-gr--flash .weavit-gr__card>.weavit-gr__g{right:52px;top:18px}.weavit-gr button.weavit-gr__close{position:absolute;top:8px;right:8px;z-index:2;width:32px;height:32px;border:0;border-radius:50%;background:transparent;color:var(--wv-muted);font-size:20px;line-height:1;padding:0;cursor:pointer}.weavit-gr--flash.weavit-gr--s-filled .weavit-gr__close{color:#fff}.weavit-gr__close:focus-visible{outline:2px solid var(--wv-accent)}@media(prefers-reduced-motion:reduce){.weavit-gr--flash{transition:none}}';
	// Every class is written twice, which makes the rules stronger than a theme's own quote, paragraph and link styles.
	$css = preg_replace( '/\.(weavit-gr(?:__|--)[a-z-]+)/', '.$1.$1', $css );
	// One script for the three moving layouts. Reduced-motion visitors get no autoplay.
	$js = '(function(){var rm=window.matchMedia&&matchMedia("(prefers-reduced-motion: reduce)").matches;'
		. 'document.querySelectorAll(".weavit-gr[data-wv]").forEach(function(r){if(r.dataset.wvOn)return;r.dataset.wvOn=1;var kind=r.dataset.wv,auto=!rm&&+r.dataset.auto>0?+r.dataset.auto*1000:0,timer;'
		. 'var dots=r.querySelector(".weavit-gr__dots"),prev=r.querySelector("[data-dir=\'-1\']"),next=r.querySelector("[data-dir=\'1\']");'
		. 'if(kind==="spotlight"){var s=[].slice.call(r.querySelectorAll(".weavit-gr__stage>.weavit-gr__card")),i=0;'
		. 'var show=function(n){i=(n+s.length)%s.length;s.forEach(function(c,k){c.classList.toggle("is-on",k===i);c.setAttribute("aria-hidden",k===i?"false":"true");});if(dots)[].forEach.call(dots.children,function(d,k){k===i?d.setAttribute("aria-current","true"):d.removeAttribute("aria-current");});};'
		. 'if(dots){s.forEach(function(c,k){var b=document.createElement("button");b.type="button";b.setAttribute("aria-label","Review "+(k+1));b.onclick=function(){show(k);};dots.appendChild(b);});}'
		. 'prev&&(prev.onclick=function(){show(i-1);});next&&(next.onclick=function(){show(i+1);});show(0);'
		. 'if(auto){var go=function(){timer=setInterval(function(){show(i+1);},auto);};go();r.addEventListener("mouseenter",function(){clearInterval(timer);});r.addEventListener("mouseleave",go);}}'
		. 'if(kind==="slider"){var t=r.querySelector(".weavit-gr__track"),cs=[].slice.call(t.children);'
		. 'var step=function(){var c=cs[0];return c?c.offsetWidth+16:300;};'
		. 'var cur=function(){return Math.round(t.scrollLeft/step());};'
		. 'var upd=function(){if(dots)[].forEach.call(dots.children,function(d,k){k===cur()?d.setAttribute("aria-current","true"):d.removeAttribute("aria-current");});};'
		. 'var move=function(n){t.scrollTo({left:Math.max(0,Math.min(n,cs.length-1))*step(),behavior:"smooth"});};'
		. 'if(dots){cs.forEach(function(c,k){var b=document.createElement("button");b.type="button";b.setAttribute("aria-label","Review "+(k+1));b.onclick=function(){move(k);};dots.appendChild(b);});}'
		. 'prev&&(prev.onclick=function(){move(cur()-1);});next&&(next.onclick=function(){move(cur()+1);});t.addEventListener("scroll",function(){requestAnimationFrame(upd);});upd();'
		. 'if(auto){var go2=function(){timer=setInterval(function(){var atEnd=t.scrollLeft+t.clientWidth>=t.scrollWidth-4;move(atEnd?0:cur()+1);},auto);};go2();r.addEventListener("mouseenter",function(){clearInterval(timer);});r.addEventListener("mouseleave",go2);r.addEventListener("touchstart",function(){clearInterval(timer);},{passive:true});}}'
		. '});'
		// Flash: opens after a delay, changes review by itself, stays closed for the visit once closed.
		. 'document.querySelectorAll(".weavit-gr--flash").forEach(function(r){if(r.dataset.on)return;r.dataset.on=1;var s=[].slice.call(r.querySelectorAll(".weavit-gr__card")),i=0,k="wvgrClosed",shut=false;try{shut=sessionStorage.getItem(k)}catch(e){}if(shut)return;'
		. 'var show=function(n){i=n%s.length;s.forEach(function(c,x){c.classList.toggle("is-on",x===i)})};show(0);setTimeout(function(){r.classList.add("is-open")},(+r.dataset.delay||0)*1000);'
		. 'var hold=false;["mouseenter","focusin"].forEach(function(e){r.addEventListener(e,function(){hold=true})});["mouseleave","focusout"].forEach(function(e){r.addEventListener(e,function(){hold=false})});'
		. 'var tm=!rm&&s.length>1?setInterval(function(){if(!hold)show(i+1)},Math.max(3,+r.dataset.speed||5)*1000):0;'
		. 'r.querySelector(".weavit-gr__close").onclick=function(){clearInterval(tm);r.classList.remove("is-open");try{sessionStorage.setItem(k,1)}catch(e){}}});'
		. 'document.addEventListener("click",function(e){var b=e.target.closest&&e.target.closest("button.weavit-gr__more");if(!b)return;var p=b.parentNode,open=b.getAttribute("aria-expanded")==="true";p.querySelector(".weavit-gr__cut").hidden=!open;p.querySelector(".weavit-gr__full").hidden=open;b.setAttribute("aria-expanded",open?"false":"true");b.textContent=open?"Read more":"Show less"});'
		. '})();';
	return '<style id="weavit-greviews-css">' . $css . '</style>' . '<script id="weavit-greviews-js">window.addEventListener("DOMContentLoaded",function(){' . $js . '});</script>';
}

function weavit_greviews_stars( $n ) {
	$n   = max( 0, min( 5, (int) $n ) );
	$svg = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2l3.1 6.3 6.9 1-5 4.9 1.2 6.8L12 17.8 5.8 21l1.2-6.8-5-4.9 6.9-1z"/></svg>';
	$out = '<span class="weavit-gr__stars" role="img" aria-label="' . esc_attr( $n . ' out of 5 stars' ) . '">';
	for ( $i = 1; $i <= 5; $i++ ) {
		$out .= $i <= $n ? $svg : str_replace( '<svg', '<svg class="off"', $svg );
	}
	return $out . '</span>';
}

function weavit_greviews_logo() {
	return '<svg class="weavit-gr__g" viewBox="0 0 48 48" role="img" aria-label="Google"><path fill="#4285F4" d="M45.1 24.5c0-1.6-.1-3.1-.4-4.5H24v8.5h11.8c-.5 2.8-2 5.1-4.4 6.7v5.5h7.1c4.2-3.8 6.6-9.5 6.6-16.2z"/><path fill="#34A853" d="M24 46c5.9 0 10.9-2 14.5-5.3l-7.1-5.5c-2 1.3-4.5 2.1-7.4 2.1-5.7 0-10.5-3.9-12.3-9H4.3v5.7C7.9 41.1 15.4 46 24 46z"/><path fill="#FBBC05" d="M11.7 28.3c-.4-1.3-.7-2.8-.7-4.3s.2-3 .7-4.3V14H4.3C2.9 17 2 20.4 2 24s.9 7 2.3 10l7.4-5.7z"/><path fill="#EA4335" d="M24 10.7c3.2 0 6.1 1.1 8.4 3.3l6.3-6.3C34.9 4.2 29.9 2 24 2 15.4 2 7.9 6.9 4.3 14l7.4 5.7c1.8-5.2 6.6-9 12.3-9z"/></svg>';
}

function weavit_greviews_card( $r, $data, $o ) {
	$text = trim( $r['text'] );
	$full = $text;
	$more = false;
	if ( $o['chars'] > 0 && 'scroll' !== $o['long'] && mb_strlen( $text ) > $o['chars'] ) {
		$text = rtrim( mb_substr( $text, 0, $o['chars'] ) ) . '…';
		$more = true;
	}
	$link = $r['url'] ?: $data['maps_url'];
	$when = $o['date'] && $r['when'] ? $r['when'] . ' on Google' : 'on Google';
	ob_start();
	?>
	<blockquote class="weavit-gr__card">
		<?php echo weavit_greviews_stars( $r['rating'] ); // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts. ?>
<?php echo $o['logo'] ? weavit_greviews_logo() : ''; // phpcs:ignore WordPress.Security.EscapeOutput ?>
<?php if ( $more && ( 'expand' === $o['long'] || ! $link ) ) : ?>
		<p class="weavit-gr__text"><span class="weavit-gr__cut"><?php echo esc_html( $text ); ?></span><span class="weavit-gr__full" hidden><?php echo nl2br( esc_html( $full ) ); ?></span> <button type="button" class="weavit-gr__more" aria-expanded="false">Read more</button></p>
<?php elseif ( 'scroll' === $o['long'] ) : ?>
		<p class="weavit-gr__text weavit-gr__text--scroll" tabindex="0"><?php echo nl2br( esc_html( $full ) ); ?></p>
<?php else : ?>
		<p class="weavit-gr__text"><?php echo esc_html( $text ); ?><?php if ( $more ) : ?> <a class="weavit-gr__more" href="<?php echo esc_url( $link ); ?>" rel="noopener nofollow" target="_blank">Read more</a><?php endif; ?></p>
<?php endif; ?>
		<footer class="weavit-gr__by">
			<?php if ( $o['photos'] && $r['photo'] ) : ?>
				<img class="weavit-gr__av" src="<?php echo esc_url( $r['photo'] ); ?>" alt="" width="40" height="40" loading="lazy" referrerpolicy="no-referrer">
			<?php elseif ( $o['photos'] ) : ?>
				<span class="weavit-gr__av" aria-hidden="true"><?php echo esc_html( mb_strtoupper( mb_substr( $r['author'] ?: '?', 0, 1 ) ) ); ?></span>
			<?php endif; ?>
			<span><?php if ( $link ) : ?><a href="<?php echo esc_url( $link ); ?>" rel="noopener nofollow" target="_blank"><?php echo esc_html( $r['author'] ); ?></a><?php else : ?><b><?php echo esc_html( $r['author'] ); ?></b><?php endif; ?><small><?php echo esc_html( $when ); ?></small></span>
		</footer>
	</blockquote>
	<?php
	return ob_get_clean();
}

/** Every setting a widget or shortcode can have, with its default. The defaults keep older shortcodes looking the same. */
function weavit_greviews_defaults() {
	return array(
		'layout'      => 'list',
		'style'       => 'classic',
		'limit'       => 6,
		'min_rating'  => '',
		'cols'        => 3,
		'cols_tablet' => 2,
		'cols_phone'  => 1,
		'theme'       => 'light',
		'accent'      => '',
		'star'        => '',
		'card'        => '',
		'ink'         => '',
		'radius'      => '',
		'size'        => '',
		'chars'       => 0,
		'long'        => 'link',    // link (to Google) | expand (opens in place) | scroll
		'photos'      => 1,
		'date'        => 1,
		'logo'        => 0,
		'sort'        => 'default', // default | newest | highest | random
		'exclude'     => '',        // comma separated words
		'autoplay'    => 0,
		'speed'       => 5,
		'dots'        => 1,
		'arrows'      => 'below',   // below | sides | none
		'per_view'    => 0,         // 0 = as many as fit
		'header'      => 'top',     // top | side | none
		'header_name' => 0,
		'see_all'     => 1,
		'write'       => 1,
		'buttons'     => 'links',   // links | buttons
		'position'    => 'inline',  // inline | left | right (tag, badge, rating)
		'delay'       => 3,         // flash
		'class'       => '',
	);
}

/** The HTML for one layout. $data is the array weavit_google_reviews() returns. */
function weavit_greviews_render( $data, $atts = array() ) {
	$o = shortcode_atts( weavit_greviews_defaults(), (array) $atts, 'weavit_google_reviews' );
	$layout = array_key_exists( $o['layout'], weavit_greviews_layouts() ) ? $o['layout'] : 'list';
	$cstyle = array_key_exists( $o['style'], weavit_greviews_card_styles() ) ? $o['style'] : 'classic';
	if ( 0 === (int) $o['chars'] && in_array( $layout, array( 'grid', 'masonry', 'slider', 'marquee', 'flash' ), true ) ) {
		$o['chars'] = 'flash' === $layout ? 140 : 220;
	}
	$o['chars']  = max( 0, (int) $o['chars'] );
	$o['photos'] = (int) $o['photos'];
	$min         = '' === $o['min_rating'] ? (int) weavit_greviews_settings()['min_stars'] : (int) $o['min_rating'];
	$words       = array_filter( array_map( 'trim', explode( ',', (string) $o['exclude'] ) ) );
	$list        = array_values( array_filter( $data['reviews'], function ( $r ) use ( $min, $words ) {
		foreach ( $words as $word ) {
			if ( false !== mb_stripos( $r['text'], $word ) ) {
				return false;
			}
		}
		return $r['rating'] >= $min && '' !== trim( $r['text'] );
	} ) );
	if ( 'random' === $o['sort'] ) {
		shuffle( $list );
	} elseif ( in_array( $o['sort'], array( 'newest', 'highest' ), true ) ) {
		usort( $list, function ( $a, $b ) use ( $o ) {
			$new = strcmp( $b['date'] ?? '', $a['date'] ?? '' );
			return 'highest' === $o['sort'] ? ( $b['rating'] <=> $a['rating'] ?: $new ) : $new;
		} );
	}
	$score_only  = in_array( $layout, array( 'badge', 'tag', 'rating' ), true );
	$list        = array_slice( $list, 0, 'quote' === $layout ? 1 : max( 1, (int) $o['limit'] ) );
	if ( $score_only ? ! $data['rating'] && 'badge' !== $layout : ! $list ) {
		return '';
	}

	$style  = '';
	$accent = sanitize_hex_color( $o['accent'] );
	if ( $accent ) {
		$style .= '--wv-accent:' . $accent . ';';
	}
	foreach ( array( 'star', 'card', 'ink' ) as $key ) {
		$colour = sanitize_hex_color( $o[ $key ] );
		$style .= $colour ? '--wv-' . $key . ':' . $colour . ';' : '';
	}
	$style .= '' !== (string) $o['radius'] ? '--wv-radius:' . min( 60, absint( $o['radius'] ) ) . 'px;' : '';
	$style .= (int) $o['size'] ? '--wv-size:' . max( 11, min( 30, (int) $o['size'] ) ) . 'px;' : '';
	if ( in_array( $layout, array( 'grid', 'masonry' ), true ) ) {
		$style .= '--cols:' . max( 1, min( 4, (int) $o['cols'] ) ) . ';';
		$style .= 2 !== (int) $o['cols_tablet'] ? '--cols-t:' . max( 1, min( 4, (int) $o['cols_tablet'] ) ) . ';' : '';
		$style .= 1 !== (int) $o['cols_phone'] ? '--cols-p:' . max( 1, min( 2, (int) $o['cols_phone'] ) ) . ';' : '';
	}
	if ( 'marquee' === $layout ) {
		$style .= '--dur:' . max( 12, count( $list ) * 9 ) . 's;';
	}
	$cls   = 'weavit-gr weavit-gr--' . $layout . ' weavit-gr--s-' . $cstyle . ( 'dark' === $o['theme'] ? ' weavit-gr--dark' : '' );
	$side   = 'side' === $o['header'] && ! $score_only && ! in_array( $layout, array( 'quote', 'spotlight', 'flash' ), true );
	$arrows = 'none' !== $o['arrows'];
	$fix    = 'flash' === $layout ? ( 'left' === $o['position'] ? 'left' : 'right' ) : ( $score_only && in_array( $o['position'], array( 'left', 'right' ), true ) ? $o['position'] : '' );
	$cls   .= ( $side ? ' weavit-gr--side' : '' ) . ( 'buttons' === $o['buttons'] ? ' weavit-gr--btns' : '' ) . ( $fix ? ' weavit-gr--fix weavit-gr--' . $fix : '' );
	if ( 'slider' === $layout ) {
		$cls   .= 'sides' === $o['arrows'] ? ' weavit-gr--sides' : '';
		$per    = min( 5, absint( $o['per_view'] ) );
		$cls   .= $per ? ' weavit-gr--per' : '';
		$style .= $per ? '--per:' . $per . ';' : '';
	}
	foreach ( preg_split( '/\s+/', (string) $o['class'], -1, PREG_SPLIT_NO_EMPTY ) as $extra ) {
		$cls .= ' ' . sanitize_html_class( $extra );
	}
	$rate  = number_format( (float) $data['rating'], 1 );
	$count = number_format_i18n( (int) $data['count'] );
	$attrs = '';
	if ( in_array( $layout, array( 'slider', 'spotlight' ), true ) ) {
		$attrs = ' data-wv="' . esc_attr( $layout ) . '" data-auto="' . esc_attr( (int) $o['autoplay'] ? max( 2, (int) $o['speed'] ) : 0 ) . '"';
	}
	if ( 'flash' === $layout ) {
		$attrs = ' role="complementary" aria-label="Google reviews" data-delay="' . esc_attr( min( 60, absint( $o['delay'] ) ) ) . '" data-speed="' . esc_attr( absint( $o['speed'] ) ) . '"';
	}
	$foot = '';
	if ( (int) $o['see_all'] && $data['maps_url'] ) {
		$foot .= '<a href="' . esc_url( $data['maps_url'] ) . '" rel="noopener" target="_blank">Read all reviews on Google</a>';
	}
	if ( (int) $o['write'] && $data['write_url'] ) {
		$foot .= '<a href="' . esc_url( $data['write_url'] ) . '" rel="noopener" target="_blank">Leave a review</a>';
	}
	$foot  = $foot ? '<p class="weavit-gr__foot">' . $foot . '</p>' : '';
	$cards = '';
	foreach ( $list as $r ) {
		$cards .= weavit_greviews_card( $r, $data, $o );
	}

	ob_start();
	echo weavit_greviews_assets(); // phpcs:ignore WordPress.Security.EscapeOutput -- fixed CSS and script.
	?>
	<div class="<?php echo esc_attr( $cls ); ?>"<?php echo $attrs; // phpcs:ignore WordPress.Security.EscapeOutput ?><?php echo $style ? ' style="' . esc_attr( $style ) . '"' : ''; ?>>
	<?php if ( 'badge' === $layout ) : ?>
		<a class="weavit-gr__badge" href="<?php echo esc_url( $data['maps_url'] ); ?>" rel="noopener" target="_blank">
			<?php echo weavit_greviews_stars( (int) round( $data['rating'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
			<span><strong><?php echo esc_html( $rate ); ?></strong> from <?php echo esc_html( $count ); ?> Google reviews</span>
		</a>
	<?php elseif ( 'tag' === $layout ) : ?>
		<a class="weavit-gr__tag" href="<?php echo esc_url( $data['maps_url'] ); ?>" rel="noopener" target="_blank"><?php echo weavit_greviews_logo(); // phpcs:ignore WordPress.Security.EscapeOutput ?> <strong><?php echo esc_html( $rate ); ?></strong> <?php echo weavit_greviews_stars( (int) round( $data['rating'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput ?> <span><?php echo esc_html( $count ); ?> reviews</span></a>
	<?php elseif ( 'rating' === $layout ) : ?>
		<div class="weavit-gr__rating">
			<?php if ( $data['name'] ) : ?><span class="weavit-gr__name"><?php echo esc_html( $data['name'] ); ?></span><?php endif; ?>
			<strong><?php echo esc_html( $rate ); ?></strong>
			<?php echo weavit_greviews_stars( (int) round( $data['rating'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
			<small>Based on <?php echo esc_html( $count ); ?> Google reviews</small>
			<?php echo $foot; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts. ?>
		</div>
	<?php elseif ( 'flash' === $layout ) : ?>
		<button type="button" class="weavit-gr__close" aria-label="Close reviews">&times;</button>
		<div class="weavit-gr__stage"><?php echo $cards; // phpcs:ignore WordPress.Security.EscapeOutput ?></div>
	<?php else : ?>
		<?php if ( 'none' !== $o['header'] && ! in_array( $layout, array( 'quote', 'spotlight' ), true ) ) : ?>
			<p class="weavit-gr__head"><?php if ( (int) $o['header_name'] && $data['name'] ) : ?><span class="weavit-gr__name"><?php echo esc_html( $data['name'] ); ?></span><?php endif; ?><strong><?php echo esc_html( $rate ); ?></strong> <?php echo weavit_greviews_stars( (int) round( $data['rating'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput ?> <span>out of 5 from <?php echo esc_html( $count ); ?> Google reviews</span></p>
		<?php endif; ?>
		<?php if ( 'slider' === $layout ) : ?>
			<div class="weavit-gr__slider">
				<div class="weavit-gr__track" tabindex="0" aria-label="Google reviews"><?php echo $cards; // phpcs:ignore WordPress.Security.EscapeOutput ?></div>
				<div class="weavit-gr__nav">
					<?php if ( $arrows ) : ?><button type="button" class="weavit-gr__arrow" data-dir="-1" aria-label="Previous review">&#8249;</button>
					<button type="button" class="weavit-gr__arrow" data-dir="1" aria-label="Next review">&#8250;</button><?php endif; ?>
					<?php if ( (int) $o['dots'] ) : ?><span class="weavit-gr__dots"></span><?php endif; ?>
				</div>
			</div>
		<?php elseif ( 'spotlight' === $layout ) : ?>
			<div class="weavit-gr__stage" aria-live="polite"><?php echo str_replace( 'class="weavit-gr__card"', 'class="weavit-gr__card is-on"', $cards ); // phpcs:ignore WordPress.Security.EscapeOutput ?></div>
			<div class="weavit-gr__nav">
				<?php if ( $arrows ) : ?><button type="button" class="weavit-gr__arrow" data-dir="-1" aria-label="Previous review">&#8249;</button>
				<button type="button" class="weavit-gr__arrow" data-dir="1" aria-label="Next review">&#8250;</button><?php endif; ?>
				<?php if ( (int) $o['dots'] ) : ?><span class="weavit-gr__dots"></span><?php endif; ?>
			</div>
		<?php elseif ( 'marquee' === $layout ) : ?>
			<div class="weavit-gr__ticker"><div class="weavit-gr__ticker-in"><?php echo $cards; // phpcs:ignore WordPress.Security.EscapeOutput ?><span class="weavit-gr__dup" aria-hidden="true"><?php echo $cards; // phpcs:ignore WordPress.Security.EscapeOutput ?></span></div></div>
		<?php else : ?>
			<div class="weavit-gr__<?php echo esc_attr( in_array( $layout, array( 'grid', 'masonry' ), true ) ? $layout : 'list' ); ?>"><?php echo $cards; // phpcs:ignore WordPress.Security.EscapeOutput ?></div>
		<?php endif; ?>
		<?php echo $foot; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts. ?>
	<?php endif; ?>
	</div>
	<?php
	return ob_get_clean();
}

/** A saved widget's settings, or an empty array. */
function weavit_greviews_widget( $id ) {
	$all = (array) get_option( WEAVIT_GREVIEWS_WIDGETS, array() );
	return $all[ (int) $id ]['atts'] ?? array();
}

add_shortcode( 'weavit_google_reviews', function ( $atts ) {
	$atts = (array) $atts;
	if ( ! empty( $atts['id'] ) ) {
		$saved = weavit_greviews_widget( $atts['id'] );
		if ( ! $saved ) {
			return ''; // Deleted widget: show nothing.
		}
		$atts = array_merge( $saved, $atts ); // Anything typed in the shortcode wins.
	}
	$data = weavit_google_reviews();
	return $data ? weavit_greviews_render( $data, $atts ) : '';
} );

// ---- Weekly check --------------------------------------------------------------------------------------------
// Asks Google again (score, count and its 5 reviews) and brings in new reviews the Trustindex plugin has saved.
// Reviews from the API are also fetched again every few hours, because Google does not allow them to be kept longer.

add_action( 'init', function () {
	if ( ! wp_next_scheduled( 'weavit_greviews_weekly' ) ) {
		wp_schedule_event( time() + WEEK_IN_SECONDS, 'weekly', 'weavit_greviews_weekly' );
	}
} );
add_action( 'weavit_greviews_weekly', 'weavit_greviews_check' );

/** Runs the check now. Returns how many reviews were added. */
function weavit_greviews_check() {
	$added = weavit_greviews_settings()['import'] ? weavit_greviews_import() : 0;
	if ( weavit_greviews_has_api() ) {
		weavit_greviews_api( true );
	}
	update_option( 'weavit_greviews_checked', array( 'time' => time(), 'added' => $added ), false );
	return $added;
}

/** The Trustindex plugin's own table of downloaded reviews, or '' when this site has none. */
function weavit_greviews_import_table() {
	global $wpdb;
	$table = $wpdb->prefix . 'trustindex_google_reviews';
	return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ? $table : '';
}

/** Copies reviews that are not here yet, plus the score and count. Reviews deleted here are not brought back. */
function weavit_greviews_import() {
	global $wpdb;
	$table = weavit_greviews_import_table();
	if ( ! $table ) {
		return 0;
	}
	$list = weavit_greviews_manual();
	$skip = array_merge( array_column( $list, 'id' ), (array) get_option( WEAVIT_GREVIEWS_HIDDEN, array() ) );
	$have = array_map( 'mb_strtolower', array_column( $list, 'author' ) );
	$new  = array();
	foreach ( $wpdb->get_results( "SELECT * FROM `$table` WHERE hidden = 0 ORDER BY date DESC, id" ) as $row ) { // phpcs:ignore WordPress.DB -- fixed table name.
		$id = 't' . md5( $row->reviewId ?: $row->user . $row->date );
		if ( in_array( $id, $skip, true ) || in_array( mb_strtolower( trim( $row->user ) ), $have, true ) ) {
			continue;
		}
		$new[] = array(
			'id'     => $id,
			'author' => sanitize_text_field( $row->user ),
			'rating' => max( 1, min( 5, (int) $row->rating ) ),
			'date'   => preg_match( '/^\d{4}-\d\d-\d\d/', (string) $row->date, $m ) ? $m[0] : '',
			'text'   => sanitize_textarea_field( html_entity_decode( (string) $row->text, ENT_QUOTES, 'UTF-8' ) ),
			'photo'  => esc_url_raw( (string) $row->user_photo ),
			'url'    => '',
		);
	}
	if ( $new ) {
		update_option( WEAVIT_GREVIEWS_MANUAL, array_merge( $new, $list ), false ); // Newest at the top.
	}
	$page = (array) get_option( 'trustindex-google-page-details', array() );
	$s    = weavit_greviews_settings();
	if ( ! empty( $page['id'] ) ) {
		$s['place_id'] = $s['place_id'] ?: sanitize_text_field( $page['id'] );
		$s['name']     = $s['name'] ?: trim( sanitize_text_field( $page['name'] ?? '' ), '" ' );
		$s['rating']   = (float) ( $page['rating_score'] ?? 0 ) ?: $s['rating'];
		$s['count']    = (int) ( $page['rating_number'] ?? 0 ) ?: $s['count'];
	}
	$s['import'] = 1;
	update_option( WEAVIT_GREVIEWS_OPTION, $s, false );
	return count( $new );
}

// Widgets set to show on every page (tag, badge, rating template and flash).
add_action( 'wp_footer', function () {
	$data = null;
	foreach ( (array) get_option( WEAVIT_GREVIEWS_WIDGETS, array() ) as $widget ) {
		if ( empty( $widget['atts']['sitewide'] ) ) {
			continue;
		}
		$data = null === $data ? weavit_google_reviews() : $data;
		echo $data ? weavit_greviews_render( $data, $widget['atts'] ) : ''; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in the renderer.
	}
} );

if ( is_admin() ) {
	require_once WEAVIT_ENGINE_DIR . 'inc/google-reviews-admin.php';
}

// Weavit > Google Reviews turned off: the cache is dropped so nothing lingers.
register_deactivation_hook( WEAVIT_ENGINE_DIR . 'weavit-engine.php', function () {
	delete_transient( WEAVIT_GREVIEWS_CACHE );
	wp_clear_scheduled_hook( 'weavit_greviews_weekly' );
} );
