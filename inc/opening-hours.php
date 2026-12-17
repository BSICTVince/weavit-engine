<?php
/**
 * Opening hours + closure periods (Weavit > Opening Hours).
 *
 * One place to say when the business is open and when it is closed (Christmas,
 * Easter, a long weekend...). The theme calls weavit_hours_render() on the
 * contact page: it shows the weekly hours and, while a closure is coming up or
 * under way, a notice plus a calendar for the CURRENT month only. A closure
 * switches itself off once the business has reopened, so nothing needs removing.
 * The same settings feed the site's schema (Google) through
 * weavit_hours_schema_lines() and weavit_hours_special_specs().
 *
 * All dates and times are read in the timezone set on the screen (Sydney by
 * default), not the WordPress site timezone.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WEAVIT_HOURS_OPTION', 'weavit_opening_hours' );

/* ---------------------------------------------------------------------
 * Settings
 * ------------------------------------------------------------------- */

function weavit_hours_defaults() {
	$days = array();
	for ( $d = 1; $d <= 7; $d++ ) {
		$days[ $d ] = array( 'open' => $d <= 5, 'from' => '09:00', 'to' => '17:00' );
	}
	return array(
		'tz'       => 'Australia/Sydney',
		'days'     => $days,
		// Until the screen is saved, the first closure is Christmas 2026 so the site keeps showing it.
		'closures' => array(
			array(
				'label'     => 'Christmas closure',
				'from_date' => '2026-12-18',
				'from_time' => '17:00',
				'to_date'   => '2027-01-07',
				'to_time'   => '08:00',
				'lead'      => 21,
				'message'   => '',
			),
		),
	);
}

function weavit_hours_get() {
	$def   = weavit_hours_defaults();
	$saved = get_option( WEAVIT_HOURS_OPTION, null );
	if ( ! is_array( $saved ) ) {
		return $def;
	}
	$cfg = array(
		'tz'       => isset( $saved['tz'] ) ? (string) $saved['tz'] : $def['tz'],
		'days'     => $def['days'],
		'closures' => isset( $saved['closures'] ) && is_array( $saved['closures'] ) ? array_values( $saved['closures'] ) : array(),
	);
	if ( isset( $saved['days'] ) && is_array( $saved['days'] ) ) {
		foreach ( $cfg['days'] as $d => $row ) {
			if ( isset( $saved['days'][ $d ] ) && is_array( $saved['days'][ $d ] ) ) {
				$cfg['days'][ $d ] = array_merge( $row, $saved['days'][ $d ] );
			}
		}
	}
	return $cfg;
}

function weavit_hours_tz( $cfg = null ) {
	$cfg = $cfg ? $cfg : weavit_hours_get();
	try {
		return new DateTimeZone( $cfg['tz'] );
	} catch ( Exception $e ) {
		return new DateTimeZone( 'Australia/Sydney' );
	}
}

/** "Sydney" from "Australia/Sydney", for the sentence "(Sydney time)". */
function weavit_hours_tz_label( $cfg ) {
	$parts = explode( '/', $cfg['tz'] );
	return str_replace( '_', ' ', end( $parts ) );
}

/** The current moment in the hours timezone. The filter lets a test pretend it is another day. */
function weavit_hours_now( $cfg ) {
	$now = apply_filters( 'weavit_hours_now', null, weavit_hours_tz( $cfg ) );
	return $now instanceof DateTimeImmutable ? $now : new DateTimeImmutable( 'now', weavit_hours_tz( $cfg ) );
}

function weavit_hours_dt( $date, $time, $tz ) {
	$dt = DateTimeImmutable::createFromFormat( 'Y-m-d H:i', $date . ' ' . $time, $tz );
	return $dt ? $dt : false;
}

/** '17:00' -> '5', '09:30' -> '9:30' (for "9 to 5"). */
function weavit_hours_short( $time ) {
	list( $h, $m ) = array_map( 'intval', explode( ':', $time . ':0' ) );
	$h12 = $h % 12 ? $h % 12 : 12;
	return $m ? sprintf( '%d:%02d', $h12, $m ) : (string) $h12;
}

/** '17:00' -> '5 pm', '08:30' -> '8:30 am'. */
function weavit_hours_ampm( $time ) {
	$h = (int) $time;
	return weavit_hours_short( $time ) . ' ' . ( $h >= 12 ? 'pm' : 'am' );
}

/** '09:00' -> '9:00 am' (for the weekly list). */
function weavit_hours_long( $time ) {
	list( $h, $m ) = array_map( 'intval', explode( ':', $time . ':0' ) );
	$h12 = $h % 12 ? $h % 12 : 12;
	return sprintf( '%d:%02d %s', $h12, $m, $h >= 12 ? 'pm' : 'am' );
}

/* ---------------------------------------------------------------------
 * Reading the settings
 * ------------------------------------------------------------------- */

/** Weekly hours grouped into runs: array( array( 'Monday to Friday', '9:00 am to 5:00 pm' ), ... ). */
function weavit_hours_rows( $cfg ) {
	$names = array( 1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday' );
	$runs  = array();
	foreach ( $cfg['days'] as $d => $row ) {
		$value = ! empty( $row['open'] ) ? weavit_hours_long( $row['from'] ) . ' to ' . weavit_hours_long( $row['to'] ) : 'Closed';
		$last  = count( $runs ) - 1;
		if ( $last >= 0 && $runs[ $last ]['value'] === $value ) {
			$runs[ $last ]['to'] = $d;
		} else {
			$runs[] = array( 'from' => $d, 'to' => $d, 'value' => $value );
		}
	}
	$rows = array();
	foreach ( $runs as $r ) {
		$n = $r['to'] - $r['from'] + 1;
		if ( 1 === $n ) {
			$label = $names[ $r['from'] ];
		} elseif ( 2 === $n ) {
			$label = $names[ $r['from'] ] . ' and ' . $names[ $r['to'] ];
		} else {
			$label = $names[ $r['from'] ] . ' to ' . $names[ $r['to'] ];
		}
		$rows[] = array( $label, $r['value'] );
	}
	return $rows;
}

/** Closures that have not finished yet, as objects with real DateTimes, soonest first. */
function weavit_hours_closures( $cfg, DateTimeImmutable $now ) {
	$tz  = weavit_hours_tz( $cfg );
	$out = array();
	foreach ( $cfg['closures'] as $c ) {
		$from = weavit_hours_dt( $c['from_date'] ?? '', $c['from_time'] ?? '00:00', $tz );
		$to   = weavit_hours_dt( $c['to_date'] ?? '', $c['to_time'] ?? '00:00', $tz );
		if ( ! $from || ! $to || $to <= $from || $to <= $now ) {
			continue; // Invalid, or already over.
		}
		$lead  = isset( $c['lead'] ) ? max( 0, (int) $c['lead'] ) : 21;
		$out[] = array(
			'label'   => (string) ( $c['label'] ?? '' ),
			'from'    => $from,
			'to'      => $to,
			'from_t'  => $c['from_time'] ?? '00:00',
			'to_t'    => $c['to_time'] ?? '00:00',
			'show_at' => $from->modify( '-' . $lead . ' days' ),
			'message' => trim( (string) ( $c['message'] ?? '' ) ),
		);
	}
	usort( $out, function ( $a, $b ) {
		return $a['from'] <=> $b['from'];
	} );
	return $out;
}

function weavit_hours_message( $c, $cfg ) {
	if ( '' !== $c['message'] ) {
		return $c['message'];
	}
	return sprintf(
		'We are closed from %s %s and reopen at %s %s (%s time).',
		weavit_hours_ampm( $c['from_t'] ),
		$c['from']->format( 'l j F Y' ),
		weavit_hours_ampm( $c['to_t'] ),
		$c['to']->format( 'l j F Y' ),
		weavit_hours_tz_label( $cfg )
	);
}

/* ---------------------------------------------------------------------
 * Front end: the section on the contact page
 * ------------------------------------------------------------------- */

function weavit_hours_render() {
	$cfg     = weavit_hours_get();
	$tz      = weavit_hours_tz( $cfg );
	$now     = weavit_hours_now( $cfg );
	$rows    = weavit_hours_rows( $cfg );
	$all     = weavit_hours_closures( $cfg, $now );
	$current = null;
	foreach ( $all as $c ) {
		if ( $now >= $c['show_at'] ) {
			$current = $c;
			break;
		}
	}
	$show_cal = null !== $current;
	$any_open = false;
	foreach ( $cfg['days'] as $row ) {
		$any_open = $any_open || ! empty( $row['open'] );
	}
	if ( ! $rows || ( ! $any_open && ! $show_cal ) ) {
		return;
	}
	?>
<style>
  .abb-cal{width:100%;border-collapse:separate;border-spacing:4px;table-layout:fixed;text-align:center;font-size:14px}
  .abb-cal caption{caption-side:top;text-align:left;font-weight:600;padding:0 2px 6px}
  .abb-cal th{font-size:12px;font-weight:600;color:rgba(0,0,0,.55);padding-bottom:2px}
  .abb-cal td{height:46px;line-height:1.15;border-radius:10px;background:#fff;vertical-align:middle}
  .abb-t{display:block;font-size:10px;font-weight:400;color:rgba(0,0,0,.55)}
  .abb-cal td.is-closure .abb-t{color:rgba(255,255,255,.7)}
  .abb-cal td.is-reopen .abb-t{color:#000}
  .abb-cal td.is-weekend{background:transparent;color:rgba(0,0,0,.4)}
  .abb-cal td.is-closure{background:#111;color:#fff}
  .abb-cal td.is-last{box-shadow:inset 0 0 0 2px #0cb4da;font-weight:600}
  .abb-cal td.is-reopen{background:#0cb4da;color:#000;font-weight:600}
  .abb-cal td.is-today{outline:2px solid #0cb4da;outline-offset:1px}
  .abb-cal td.is-empty{background:transparent}
  .abb-key{display:flex;flex-wrap:wrap;gap:6px 14px;margin-top:10px;font-size:13px;color:rgba(0,0,0,.7)}
  .abb-key span{display:inline-flex;align-items:center;gap:6px}
  .abb-key i{display:inline-block;width:14px;height:14px;border-radius:5px;border:1px solid rgba(0,0,0,.15)}
  @media (max-width:420px){.abb-cal td{height:34px}.abb-cal{font-size:13px}.abb-t{display:none}}
</style>
<section id="opening-hours" class="mx-auto max-w-7xl px-4 md:px-6 pb-14 md:pb-20">
  <div class="rounded-3xl bg-white ring-1 ring-black/10 p-7 md:p-10 grid gap-8 md:grid-cols-2 items-center">
    <div>
      <p class="eyebrow text-ink/50 mb-3">Opening hours</p>
      <h2 class="font-display font-semibold text-3xl">When you can reach us</h2>
      <dl class="mt-5 max-w-sm text-[15px] space-y-2">
		<?php foreach ( $rows as $r ) : ?>
        <div class="flex justify-between gap-4"><dt><?php echo esc_html( $r[0] ); ?></dt><dd class="font-semibold"><?php echo esc_html( $r[1] ); ?></dd></div>
		<?php endforeach; ?>
      </dl>
      <p class="mt-2 text-sm text-ink/60">All times are <?php echo esc_html( weavit_hours_tz_label( $cfg ) ); ?> time.</p>
		<?php if ( $show_cal ) : ?>
      <div class="mt-6">
			<?php if ( '' !== $current['label'] ) : ?>
        <p class="font-semibold"><?php echo esc_html( $current['label'] ); ?></p>
			<?php endif; ?>
        <p class="mt-1 text-[15px] text-ink/75"><?php echo esc_html( weavit_hours_message( $current, $cfg ) ); ?></p>
      </div>
		<?php endif; ?>
    </div>
	<?php
	if ( $show_cal ) :
		$first  = $now->modify( 'first day of this month' )->setTime( 0, 0 );
		$days   = (int) $first->format( 't' );
		$offset = (int) $first->format( 'N' ) - 1; // Monday first.
		$today  = $now->format( 'Y-m-d' );
		?>
    <div class="w-full max-w-md md:justify-self-end rounded-2xl bg-sand p-4 md:p-5">
      <table class="abb-cal">
        <caption><?php echo esc_html( $first->format( 'F Y' ) ); ?></caption>
        <thead><tr><?php foreach ( array( 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun' ) as $h ) { echo '<th scope="col">' . esc_html( $h ) . '</th>'; } ?></tr></thead>
        <tbody>
		<?php
		$cell = 0;
		echo '<tr>';
		for ( $i = 0; $i < $offset; $i++ ) {
			echo '<td class="is-empty"></td>';
			$cell++;
		}
		for ( $d = 1; $d <= $days; $d++ ) {
			if ( $cell > 0 && 0 === $cell % 7 ) {
				echo '</tr><tr>';
			}
			$start = $first->modify( '+' . ( $d - 1 ) . ' days' );
			$end   = $start->modify( '+1 day' );
			$ymd   = $start->format( 'Y-m-d' );
			$dow   = (int) $start->format( 'N' );
			$dcfg  = $cfg['days'][ $dow ];
			$cls   = array();
			$lbl   = $start->format( 'l j F' );
			$sub   = '';
			$base  = '';
			foreach ( $all as $c ) {
				if ( $c['from'] <= $start && $end <= $c['to'] ) {
					$base = 'closed';
					break;
				}
				if ( $c['to'] > $start && $c['to'] < $end ) {
					$base = 'reopen';
					$sub  = weavit_hours_ampm( $c['to_t'] );
					$lbl .= ': reopen at ' . $sub;
					break;
				}
			}
			if ( 'closed' === $base ) {
				$cls[] = 'is-closure';
				$lbl  .= ': closed';
			} elseif ( 'reopen' === $base ) {
				$cls[] = 'is-reopen';
			} elseif ( empty( $dcfg['open'] ) ) {
				$cls[] = 'is-weekend';
				$lbl  .= ': closed';
			} else {
				$sub  = weavit_hours_short( $dcfg['from'] ) . ' to ' . weavit_hours_short( $dcfg['to'] );
				$lbl .= ': open ' . weavit_hours_ampm( $dcfg['from'] ) . ' to ' . weavit_hours_ampm( $dcfg['to'] );
				foreach ( $all as $c ) {
					if ( $c['from'] > $start && $c['from'] < $end ) {
						$cls[] = 'is-last';
						$sub   = weavit_hours_short( $dcfg['from'] ) . ' to ' . weavit_hours_short( $c['from_t'] ); // Closes early on the last day.
						$lbl  .= ' (last day, closes ' . weavit_hours_ampm( $c['from_t'] ) . ')';
						break;
					}
				}
			}
			if ( $ymd === $today ) {
				$cls[] = 'is-today';
				$lbl  .= ' (today)';
			}
			echo '<td class="' . esc_attr( implode( ' ', $cls ) ) . '" aria-label="' . esc_attr( $lbl ) . '">' . (int) $d . ( $sub ? '<span class="abb-t">' . esc_html( $sub ) . '</span>' : '' ) . '</td>';
			$cell++;
		}
		while ( 0 !== $cell % 7 ) {
			echo '<td class="is-empty"></td>';
			$cell++;
		}
		echo '</tr>';
		?>
        </tbody>
      </table>
      <div class="abb-key" aria-hidden="true">
        <span><i style="background:#fff"></i>Open</span>
        <span><i style="background:#111"></i>Closed</span>
        <span><i style="background:#0cb4da"></i>Reopens</span>
      </div>
    </div>
	<?php endif; ?>
  </div>
</section>
	<?php
}

/* ---------------------------------------------------------------------
 * Schema (Google): weekly lines and upcoming closures
 * ------------------------------------------------------------------- */

/** Lines in the format schema.org uses: "Mo-Fr 09:00-17:00". Empty array if nothing is open. */
function weavit_hours_schema_lines() {
	$cfg   = weavit_hours_get();
	$codes = array( 1 => 'Mo', 2 => 'Tu', 3 => 'We', 4 => 'Th', 5 => 'Fr', 6 => 'Sa', 7 => 'Su' );
	$runs  = array();
	foreach ( $cfg['days'] as $d => $row ) {
		if ( empty( $row['open'] ) ) {
			continue;
		}
		$span = $row['from'] . '-' . $row['to'];
		$last = count( $runs ) - 1;
		if ( $last >= 0 && $runs[ $last ]['span'] === $span && $runs[ $last ]['to'] === $d - 1 ) {
			$runs[ $last ]['to'] = $d;
		} else {
			$runs[] = array( 'from' => $d, 'to' => $d, 'span' => $span );
		}
	}
	$lines = array();
	foreach ( $runs as $r ) {
		$days    = $r['from'] === $r['to'] ? $codes[ $r['from'] ] : $codes[ $r['from'] ] . '-' . $codes[ $r['to'] ];
		$lines[] = $days . ' ' . $r['span'];
	}
	return $lines;
}

/** specialOpeningHoursSpecification entries for closures that have not finished yet (whole days only). */
function weavit_hours_special_specs() {
	$cfg   = weavit_hours_get();
	$tz    = weavit_hours_tz( $cfg );
	$now   = weavit_hours_now( $cfg );
	$specs = array();
	foreach ( weavit_hours_closures( $cfg, $now ) as $c ) {
		$first = $c['from']->setTime( 0, 0 );
		if ( $c['from'] > $first ) {
			$first = $first->modify( '+1 day' ); // The day it closes part-way through still has opening hours.
		}
		$last = $c['to']->setTime( 0, 0 )->modify( '-1 day' ); // The reopening day is (part) open.
		if ( $last < $first ) {
			continue;
		}
		$specs[] = array(
			'@type'        => 'OpeningHoursSpecification',
			'validFrom'    => $first->format( 'Y-m-d' ),
			'validThrough' => $last->format( 'Y-m-d' ),
			'opens'        => '00:00:00',
			'closes'       => '00:00:00',
		);
	}
	return $specs;
}

/* ---------------------------------------------------------------------
 * Admin screen: Weavit > Opening Hours
 * ------------------------------------------------------------------- */

add_action( 'admin_menu', function () {
	add_submenu_page( 'weavit', 'Opening Hours', 'Opening Hours', 'manage_options', 'weavit-opening-hours', 'weavit_hours_render_admin' );
} );

add_action( 'admin_post_weavit_save_hours', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Not allowed.' );
	}
	check_admin_referer( 'weavit_save_hours' );
	$in      = isset( $_POST['hours'] ) && is_array( $_POST['hours'] ) ? wp_unslash( $_POST['hours'] ) : array();
	$def     = weavit_hours_defaults();
	$time_ok = function ( $v, $fallback ) {
		return is_string( $v ) && preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $v ) ? $v : $fallback;
	};
	$date_ok = function ( $v ) {
		if ( ! is_string( $v ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m ) ) {
			return '';
		}
		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $v : '';
	};

	$tz = isset( $in['tz'] ) ? sanitize_text_field( $in['tz'] ) : $def['tz'];
	if ( ! in_array( $tz, timezone_identifiers_list(), true ) ) {
		$tz = $def['tz'];
	}

	$days = array();
	for ( $d = 1; $d <= 7; $d++ ) {
		$row        = isset( $in['days'][ $d ] ) && is_array( $in['days'][ $d ] ) ? $in['days'][ $d ] : array();
		$days[ $d ] = array(
			'open' => ! empty( $row['open'] ),
			'from' => $time_ok( $row['from'] ?? '', $def['days'][ $d ]['from'] ),
			'to'   => $time_ok( $row['to'] ?? '', $def['days'][ $d ]['to'] ),
		);
	}

	$closures = array();
	$skipped  = 0;
	$tzo      = new DateTimeZone( $tz );
	if ( isset( $in['closures'] ) && is_array( $in['closures'] ) ) {
		foreach ( $in['closures'] as $c ) {
			if ( ! is_array( $c ) || ! empty( $c['delete'] ) ) {
				continue;
			}
			$fd = $date_ok( $c['from_date'] ?? '' );
			$td = $date_ok( $c['to_date'] ?? '' );
			if ( '' === $fd && '' === $td && '' === trim( (string) ( $c['label'] ?? '' ) ) ) {
				continue; // An untouched blank row.
			}
			$ft   = $time_ok( $c['from_time'] ?? '', '17:00' );
			$tt   = $time_ok( $c['to_time'] ?? '', '09:00' );
			$from = '' !== $fd ? weavit_hours_dt( $fd, $ft, $tzo ) : false;
			$to   = '' !== $td ? weavit_hours_dt( $td, $tt, $tzo ) : false;
			if ( ! $from || ! $to || $to <= $from ) {
				$skipped++;
				continue;
			}
			$closures[] = array(
				'label'     => sanitize_text_field( $c['label'] ?? '' ),
				'from_date' => $fd,
				'from_time' => $ft,
				'to_date'   => $td,
				'to_time'   => $tt,
				'lead'      => max( 0, min( 120, (int) ( $c['lead'] ?? 21 ) ) ),
				'message'   => sanitize_textarea_field( $c['message'] ?? '' ),
			);
		}
	}
	usort( $closures, function ( $a, $b ) {
		return strcmp( $a['from_date'] . $a['from_time'], $b['from_date'] . $b['from_time'] );
	} );

	update_option( WEAVIT_HOURS_OPTION, array( 'tz' => $tz, 'days' => $days, 'closures' => $closures ), false );
	wp_safe_redirect( add_query_arg( array( 'page' => 'weavit-opening-hours', 'saved' => 1, 'skipped' => $skipped ), admin_url( 'admin.php' ) ) );
	exit;
} );

function weavit_hours_render_admin() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$cfg   = weavit_hours_get();
	$tz    = weavit_hours_tz( $cfg );
	$now   = weavit_hours_now( $cfg );
	$names = array( 1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday' );

	$rows = $cfg['closures'];
	$rows[] = array();
	$rows[] = array(); // Two blank rows to add new closures.
	?>
	<div class="wrap">
		<h1>Opening Hours</h1>
		<?php if ( isset( $_GET['saved'] ) ) : // phpcs:ignore ?>
			<div class="notice notice-success is-dismissible"><p>Opening hours saved.</p></div>
			<?php if ( ! empty( $_GET['skipped'] ) ) : // phpcs:ignore ?>
				<div class="notice notice-warning"><p><?php echo (int) $_GET['skipped']; // phpcs:ignore ?> closure row(s) were skipped because a date was missing or the reopening time was not after the closing time.</p></div>
			<?php endif; ?>
		<?php endif; ?>
		<p>These hours show on the Contact page and are sent to Google in the site's schema. Times are read in the timezone below, not the WordPress site timezone.</p>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="weavit_save_hours">
			<?php wp_nonce_field( 'weavit_save_hours' ); ?>

			<h2>Weekly hours</h2>
			<table class="widefat striped" style="max-width:560px">
				<thead><tr><th>Day</th><th>Open</th><th>From</th><th>To</th></tr></thead>
				<tbody>
				<?php foreach ( $names as $d => $name ) : $row = $cfg['days'][ $d ]; ?>
					<tr>
						<td><?php echo esc_html( $name ); ?></td>
						<td><input type="checkbox" name="hours[days][<?php echo (int) $d; ?>][open]" value="1" <?php checked( ! empty( $row['open'] ) ); ?>></td>
						<td><input type="time" name="hours[days][<?php echo (int) $d; ?>][from]" value="<?php echo esc_attr( $row['from'] ); ?>"></td>
						<td><input type="time" name="hours[days][<?php echo (int) $d; ?>][to]" value="<?php echo esc_attr( $row['to'] ); ?>"></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<p><label>Timezone <input type="text" name="hours[tz]" value="<?php echo esc_attr( $cfg['tz'] ); ?>" class="regular-text" list="weavit-tz"></label>
			<datalist id="weavit-tz"><option value="Australia/Sydney"><option value="Australia/Melbourne"><option value="Australia/Brisbane"><option value="Australia/Adelaide"><option value="Australia/Perth"><option value="Australia/Hobart"><option value="Australia/Darwin"></datalist>
			<span class="description">Now: <?php echo esc_html( $now->format( 'D j M Y, g:i a' ) ); ?></span></p>

			<h2>Closures</h2>
			<p>Add a closure for Christmas, Easter or any other time the office is shut. The notice and calendar appear on the Contact page the chosen number of days before it starts, and disappear on their own once the office has reopened. Leave the message blank to use the standard sentence.</p>
			<table class="widefat striped">
				<thead><tr><th>Name</th><th>Closes (date, time)</th><th>Reopens (date, time)</th><th>Show it this many days before</th><th>Message (optional)</th><th>Status</th><th>Delete</th></tr></thead>
				<tbody>
				<?php foreach ( $rows as $i => $c ) :
					$c      = wp_parse_args( $c, array( 'label' => '', 'from_date' => '', 'from_time' => '17:00', 'to_date' => '', 'to_time' => '09:00', 'lead' => 21, 'message' => '' ) );
					$status = '';
					if ( '' !== $c['from_date'] && '' !== $c['to_date'] ) {
						$f = weavit_hours_dt( $c['from_date'], $c['from_time'], $tz );
						$t = weavit_hours_dt( $c['to_date'], $c['to_time'], $tz );
						if ( $f && $t ) {
							if ( $t <= $now ) {
								$status = 'Finished';
							} elseif ( $f <= $now ) {
								$status = 'Closed now';
							} elseif ( $now >= $f->modify( '-' . (int) $c['lead'] . ' days' ) ) {
								$status = 'Showing on site';
							} else {
								$status = 'Scheduled';
							}
						}
					}
					?>
					<tr>
						<td><input type="text" name="hours[closures][<?php echo (int) $i; ?>][label]" value="<?php echo esc_attr( $c['label'] ); ?>" placeholder="Christmas closure"></td>
						<td><input type="date" name="hours[closures][<?php echo (int) $i; ?>][from_date]" value="<?php echo esc_attr( $c['from_date'] ); ?>"> <input type="time" name="hours[closures][<?php echo (int) $i; ?>][from_time]" value="<?php echo esc_attr( $c['from_time'] ); ?>"></td>
						<td><input type="date" name="hours[closures][<?php echo (int) $i; ?>][to_date]" value="<?php echo esc_attr( $c['to_date'] ); ?>"> <input type="time" name="hours[closures][<?php echo (int) $i; ?>][to_time]" value="<?php echo esc_attr( $c['to_time'] ); ?>"></td>
						<td><input type="number" min="0" max="120" name="hours[closures][<?php echo (int) $i; ?>][lead]" value="<?php echo (int) $c['lead']; ?>" style="width:70px"></td>
						<td><textarea name="hours[closures][<?php echo (int) $i; ?>][message]" rows="2" class="large-text" placeholder="We are closed from 5 pm Friday ..."><?php echo esc_textarea( $c['message'] ); ?></textarea></td>
						<td><?php echo esc_html( $status ); ?></td>
						<td><input type="checkbox" name="hours[closures][<?php echo (int) $i; ?>][delete]" value="1"></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php submit_button( 'Save opening hours' ); ?>
		</form>
	</div>
	<?php
}
