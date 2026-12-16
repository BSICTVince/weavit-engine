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
 * Or in content:        [weavit_google_reviews layout="slider" limit="5" min_rating="4"]  (layouts: list, grid, masonry, slider, spotlight, marquee, quote, badge)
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
		'badge'     => 'Badge: rating and review count only',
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
		. '.weavit-gr__card{position:relative;margin:0;padding:22px;background:var(--wv-card);border:1px solid var(--wv-line);border-radius:var(--wv-radius);display:flex;flex-direction:column;gap:12px;height:100%}'
		. '.weavit-gr__text{margin:0;font-size:15px;flex:1}.weavit-gr__more{font-size:13px;color:var(--wv-accent);text-decoration:none;font-weight:600}'
		. '.weavit-gr__by{display:flex;align-items:center;gap:10px;font-size:14px}.weavit-gr__by small{display:block;color:var(--wv-muted);font-size:12px}.weavit-gr__by a{font-weight:600;text-decoration:none}'
		. '.weavit-gr__av{width:40px;height:40px;border-radius:50%;object-fit:cover;flex:none;background:var(--wv-accent);color:#fff;display:inline-flex;align-items:center;justify-content:center;font-weight:700}'
		. '.weavit-gr--s-soft .weavit-gr__card{border-color:transparent;box-shadow:0 6px 24px rgba(15,23,42,.10)}'
		. '.weavit-gr--s-accent .weavit-gr__card{border-color:var(--wv-line);border-top:4px solid var(--wv-accent)}'
		. '.weavit-gr--s-filled .weavit-gr__card{background:var(--wv-accent);border-color:var(--wv-accent);color:#fff}.weavit-gr--s-filled .weavit-gr__by small,.weavit-gr--s-filled .weavit-gr__more{color:rgba(255,255,255,.85)}.weavit-gr--s-filled .weavit-gr__stars{color:#fff}.weavit-gr--s-filled .weavit-gr__av{background:#fff;color:var(--wv-accent)}'
		. '.weavit-gr--s-minimal .weavit-gr__card{background:transparent;border:0;padding:6px 4px 6px 0}.weavit-gr--s-minimal .weavit-gr__card:before{content:"\201C";font-family:Georgia,serif;font-size:56px;line-height:.6;color:var(--wv-accent);height:24px}'
		. '.weavit-gr__foot{margin:18px 0 0;font-size:14px;display:flex;flex-wrap:wrap;gap:6px 16px}.weavit-gr__foot a{color:var(--wv-accent);font-weight:600;text-decoration:none}'
		/* list, grid, masonry */
		. '.weavit-gr__list{display:grid;gap:14px}'
		. '.weavit-gr__grid{display:grid;gap:16px;grid-template-columns:repeat(var(--cols,3),minmax(0,1fr))}'
		. '.weavit-gr__masonry{column-count:var(--cols,3);column-gap:16px}.weavit-gr__masonry>.weavit-gr__card{display:flex;height:auto;margin:0 0 16px;break-inside:avoid}'
		. '@media(max-width:820px){.weavit-gr__grid{grid-template-columns:repeat(2,minmax(0,1fr))}.weavit-gr__masonry{column-count:2}}@media(max-width:560px){.weavit-gr__grid{grid-template-columns:1fr}.weavit-gr__masonry{column-count:1}}'
		/* carousel */
		. '.weavit-gr__slider{position:relative}.weavit-gr__track{display:flex;gap:16px;overflow-x:auto;scroll-snap-type:x mandatory;scrollbar-width:none;padding:2px 2px 8px;-webkit-overflow-scrolling:touch}.weavit-gr__track::-webkit-scrollbar{display:none}'
		. '.weavit-gr__track>.weavit-gr__card{flex:0 0 min(340px,85%);scroll-snap-align:start}'
		. '.weavit-gr__nav{display:flex;align-items:center;gap:8px;margin-top:14px}.weavit-gr__nav button.weavit-gr__arrow{width:40px;height:40px;border-radius:50%;border:1px solid var(--wv-line);background:var(--wv-card);color:var(--wv-ink);font-size:18px;cursor:pointer;line-height:1;padding:0}.weavit-gr__nav button.weavit-gr__arrow:hover{border-color:var(--wv-accent);color:var(--wv-accent)}.weavit-gr__nav button:focus-visible{outline:2px solid var(--wv-accent);outline-offset:2px}'
		. '.weavit-gr__dots{display:flex;gap:8px;margin-left:10px}.weavit-gr__dots button{width:9px;height:9px;border-radius:50%;border:0;padding:0;background:var(--wv-line);cursor:pointer}.weavit-gr__dots button[aria-current=true]{background:var(--wv-accent);width:22px;border-radius:6px}'
		/* spotlight */
		. '.weavit-gr--spotlight{max-width:780px;margin:0 auto;text-align:center}.weavit-gr__stage{display:grid}.weavit-gr__stage>.weavit-gr__card{grid-area:1/1;opacity:0;visibility:hidden;transition:opacity .5s;align-items:center;justify-content:center}.weavit-gr__stage>.weavit-gr__card.is-on{opacity:1;visibility:visible}.weavit-gr--spotlight .weavit-gr__text{font-size:clamp(17px,2.2vw,22px);line-height:1.5;flex:0 0 auto}.weavit-gr--spotlight .weavit-gr__nav{justify-content:center}.weavit-gr--spotlight .weavit-gr__by{justify-content:center;text-align:left}'
		/* ticker */
		. '.weavit-gr__ticker{overflow:hidden;-webkit-mask-image:linear-gradient(90deg,transparent,#000 6%,#000 94%,transparent);mask-image:linear-gradient(90deg,transparent,#000 6%,#000 94%,transparent)}.weavit-gr__ticker-in{display:flex;width:max-content;padding:4px 0;animation:weavit-gr-tick var(--dur,40s) linear infinite}.weavit-gr__ticker:hover .weavit-gr__ticker-in,.weavit-gr__ticker:focus-within .weavit-gr__ticker-in{animation-play-state:paused}.weavit-gr__ticker .weavit-gr__card{width:320px;flex:none;height:auto;margin-right:16px}.weavit-gr__dup{display:contents}'
		. '@keyframes weavit-gr-tick{to{transform:translateX(-50%)}}@media(prefers-reduced-motion:reduce){.weavit-gr__ticker{-webkit-mask-image:none;mask-image:none;overflow-x:auto}.weavit-gr__ticker-in{animation:none}.weavit-gr__dup{display:none}}'
		/* single quote + badge */
		. '.weavit-gr--quote{text-align:center;max-width:760px;margin:0 auto}.weavit-gr--quote .weavit-gr__text{font-size:clamp(18px,2.4vw,24px);line-height:1.45;flex:0 0 auto}.weavit-gr--quote .weavit-gr__card{align-items:center;border:0;background:transparent;padding:0;color:inherit;box-shadow:none}.weavit-gr--quote .weavit-gr__card:before{display:none}.weavit-gr--quote .weavit-gr__by{justify-content:center;text-align:left}'
		. '.weavit-gr--badge{display:inline-block}.weavit-gr__badge{display:inline-flex;align-items:center;gap:10px;padding:10px 16px;border:1px solid var(--wv-line);border-radius:999px;background:var(--wv-card);text-decoration:none;font-size:14px}.weavit-gr__badge strong{font-size:20px;line-height:1}.weavit-gr__badge:hover{border-color:var(--wv-accent)}';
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
		. '});})();';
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

function weavit_greviews_card( $r, $data, $o ) {
	$text = trim( $r['text'] );
	$more = false;
	if ( $o['chars'] > 0 && mb_strlen( $text ) > $o['chars'] ) {
		$text = rtrim( mb_substr( $text, 0, $o['chars'] ) ) . '…';
		$more = true;
	}
	$link = $r['url'] ?: $data['maps_url'];
	ob_start();
	?>
	<blockquote class="weavit-gr__card">
		<?php echo weavit_greviews_stars( $r['rating'] ); // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts. ?>
		<p class="weavit-gr__text"><?php echo esc_html( $text ); ?><?php if ( $more ) : ?> <a class="weavit-gr__more" href="<?php echo esc_url( $link ); ?>" rel="noopener nofollow" target="_blank">Read more</a><?php endif; ?></p>
		<footer class="weavit-gr__by">
			<?php if ( $o['photos'] && $r['photo'] ) : ?>
				<img class="weavit-gr__av" src="<?php echo esc_url( $r['photo'] ); ?>" alt="" width="40" height="40" loading="lazy" referrerpolicy="no-referrer">
			<?php elseif ( $o['photos'] ) : ?>
				<span class="weavit-gr__av" aria-hidden="true"><?php echo esc_html( mb_strtoupper( mb_substr( $r['author'] ?: '?', 0, 1 ) ) ); ?></span>
			<?php endif; ?>
			<span><a href="<?php echo esc_url( $link ); ?>" rel="noopener nofollow" target="_blank"><?php echo esc_html( $r['author'] ); ?></a><small><?php echo esc_html( $r['when'] ); ?> on Google</small></span>
		</footer>
	</blockquote>
	<?php
	return ob_get_clean();
}

/** The HTML for one layout. $data is the array weavit_google_reviews() returns. */
function weavit_greviews_render( $data, $atts = array() ) {
	$o = shortcode_atts( array(
		'layout'     => 'list',
		'style'      => 'classic',
		'limit'      => 6,
		'min_rating' => '',
		'cols'       => 3,
		'theme'      => 'light',
		'accent'     => '',
		'chars'      => 0,
		'photos'     => 1,
		'autoplay'   => 0,
		'speed'      => 5,
		'dots'       => 1,
	), (array) $atts, 'weavit_google_reviews' );
	$layout = array_key_exists( $o['layout'], weavit_greviews_layouts() ) ? $o['layout'] : 'list';
	$cstyle = array_key_exists( $o['style'], weavit_greviews_card_styles() ) ? $o['style'] : 'classic';
	if ( 0 === (int) $o['chars'] && in_array( $layout, array( 'grid', 'masonry', 'slider', 'marquee' ), true ) ) {
		$o['chars'] = 220;
	}
	$o['chars']  = max( 0, (int) $o['chars'] );
	$o['photos'] = (int) $o['photos'];
	$min         = '' === $o['min_rating'] ? (int) weavit_greviews_settings()['min_stars'] : (int) $o['min_rating'];
	$list        = array_values( array_filter( $data['reviews'], function ( $r ) use ( $min ) {
		return $r['rating'] >= $min && '' !== trim( $r['text'] );
	} ) );
	$list        = array_slice( $list, 0, 'quote' === $layout ? 1 : max( 1, (int) $o['limit'] ) );
	if ( ! $list && 'badge' !== $layout ) {
		return '';
	}

	$style  = '';
	$accent = sanitize_hex_color( $o['accent'] );
	if ( $accent ) {
		$style .= '--wv-accent:' . $accent . ';';
	}
	if ( in_array( $layout, array( 'grid', 'masonry' ), true ) ) {
		$style .= '--cols:' . max( 1, min( 4, (int) $o['cols'] ) ) . ';';
	}
	if ( 'marquee' === $layout ) {
		$style .= '--dur:' . max( 12, count( $list ) * 9 ) . 's;';
	}
	$cls   = 'weavit-gr weavit-gr--' . $layout . ' weavit-gr--s-' . $cstyle . ( 'dark' === $o['theme'] ? ' weavit-gr--dark' : '' );
	$rate  = number_format( (float) $data['rating'], 1 );
	$count = number_format_i18n( (int) $data['count'] );
	$attrs = '';
	if ( in_array( $layout, array( 'slider', 'spotlight' ), true ) ) {
		$attrs = ' data-wv="' . esc_attr( $layout ) . '" data-auto="' . esc_attr( (int) $o['autoplay'] ? max( 2, (int) $o['speed'] ) : 0 ) . '"';
	}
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
	<?php else : ?>
		<?php if ( ! in_array( $layout, array( 'quote', 'spotlight' ), true ) ) : ?>
			<p class="weavit-gr__head"><strong><?php echo esc_html( $rate ); ?></strong> <?php echo weavit_greviews_stars( (int) round( $data['rating'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput ?> <span>out of 5 from <?php echo esc_html( $count ); ?> Google reviews</span></p>
		<?php endif; ?>
		<?php if ( 'slider' === $layout ) : ?>
			<div class="weavit-gr__slider">
				<div class="weavit-gr__track" tabindex="0" aria-label="Google reviews"><?php echo $cards; // phpcs:ignore WordPress.Security.EscapeOutput ?></div>
				<div class="weavit-gr__nav">
					<button type="button" class="weavit-gr__arrow" data-dir="-1" aria-label="Previous review">&#8249;</button>
					<button type="button" class="weavit-gr__arrow" data-dir="1" aria-label="Next review">&#8250;</button>
					<?php if ( (int) $o['dots'] ) : ?><span class="weavit-gr__dots"></span><?php endif; ?>
				</div>
			</div>
		<?php elseif ( 'spotlight' === $layout ) : ?>
			<div class="weavit-gr__stage" aria-live="polite"><?php echo str_replace( 'class="weavit-gr__card"', 'class="weavit-gr__card is-on"', $cards ); // phpcs:ignore WordPress.Security.EscapeOutput ?></div>
			<div class="weavit-gr__nav">
				<button type="button" class="weavit-gr__arrow" data-dir="-1" aria-label="Previous review">&#8249;</button>
				<button type="button" class="weavit-gr__arrow" data-dir="1" aria-label="Next review">&#8250;</button>
				<?php if ( (int) $o['dots'] ) : ?><span class="weavit-gr__dots"></span><?php endif; ?>
			</div>
		<?php elseif ( 'marquee' === $layout ) : ?>
			<div class="weavit-gr__ticker"><div class="weavit-gr__ticker-in"><?php echo $cards; // phpcs:ignore WordPress.Security.EscapeOutput ?><span class="weavit-gr__dup" aria-hidden="true"><?php echo $cards; // phpcs:ignore WordPress.Security.EscapeOutput ?></span></div></div>
		<?php else : ?>
			<div class="weavit-gr__<?php echo esc_attr( in_array( $layout, array( 'grid', 'masonry' ), true ) ? $layout : 'list' ); ?>"><?php echo $cards; // phpcs:ignore WordPress.Security.EscapeOutput ?></div>
		<?php endif; ?>
		<p class="weavit-gr__foot"><a href="<?php echo esc_url( $data['maps_url'] ); ?>" rel="noopener" target="_blank">Read all reviews on Google</a><a href="<?php echo esc_url( $data['write_url'] ); ?>" rel="noopener" target="_blank">Leave a review</a></p>
	<?php endif; ?>
	</div>
	<?php
	return ob_get_clean();
}

add_shortcode( 'weavit_google_reviews', function ( $atts ) {
	$data = weavit_google_reviews();
	return $data ? weavit_greviews_render( $data, $atts ) : '';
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
		<h2>Layouts</h2>
		<p class="description" style="max-width:760px">Sample text and names, to show the designs. Copy a shortcode into a page. Add <code>style="soft"</code> to change the card look, or <code>theme="dark"</code>, <code>accent="#0ea5c6"</code>, <code>cols="2"</code>, <code>limit="6"</code>, <code>chars="180"</code> (shorten), <code>photos="0"</code>, <code>autoplay="1" speed="6"</code> (carousels), <code>dots="0"</code>.</p>
		<?php foreach ( weavit_greviews_layouts() as $key => $label ) : ?>
			<h3 style="margin-top:28px"><?php echo esc_html( $label ); ?></h3>
			<p><code>[weavit_google_reviews layout="<?php echo esc_html( $key ); ?>"]</code></p>
			<div style="max-width:1000px;padding:18px;background:#f6f7f7;border:1px dashed #c3c4c7"><?php echo weavit_greviews_render( weavit_greviews_sample(), array( 'layout' => $key, 'limit' => 5, 'min_rating' => 1 ) ); // phpcs:ignore WordPress.Security.EscapeOutput ?></div>
		<?php endforeach; ?>
		<h2 style="margin-top:36px">Card styles</h2>
		<p class="description">Work with every layout above. Shown here on the grid.</p>
		<?php foreach ( weavit_greviews_card_styles() as $key => $label ) : ?>
			<h3 style="margin-top:28px"><?php echo esc_html( $label ); ?></h3>
			<p><code>[weavit_google_reviews layout="grid" style="<?php echo esc_html( $key ); ?>"]</code></p>
			<div style="max-width:1000px;padding:18px;background:#f6f7f7;border:1px dashed #c3c4c7"><?php echo weavit_greviews_render( weavit_greviews_sample(), array( 'layout' => 'grid', 'style' => $key, 'limit' => 3, 'min_rating' => 1 ) ); // phpcs:ignore WordPress.Security.EscapeOutput ?></div>
		<?php endforeach; ?>
	</div>
	<?php
}

// Weavit > Google Reviews turned off: the cache is dropped so nothing lingers.
register_deactivation_hook( WEAVIT_ENGINE_DIR . 'weavit-engine.php', function () {
	delete_transient( WEAVIT_GREVIEWS_CACHE );
} );
