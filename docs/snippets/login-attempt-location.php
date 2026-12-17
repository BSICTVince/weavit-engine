// Login attempt location
// Adds where a failed-login attacker is (country, region, city, network) to the Loginizer
// "Failed Login Attempts from IP ..." alert email. Paste this into a Weavit PHP snippet (no opening PHP tag),
// Run on: Everywhere. It changes only the text of that one email and never blocks mail if anything goes wrong.
//
// Where the location comes from:
//   1. Cloudflare's own headers on the attacker's request (country always; city and region when Cloudflare's
//      "Add visitor location headers" managed transform is on). Free, instant, no third party.
//   2. A lookup of the IP at ip-api.com for city, region and network name, cached for 7 days per IP,
//      3 second timeout. Only the attacker's IP address is sent. Set WEAVIT_LOGIN_GEO_LOOKUP to false in
//      wp-config.php to turn the lookup off and use Cloudflare's headers only.

add_filter( 'wp_mail', function ( $args ) {
	try {
		$subject = isset( $args['subject'] ) ? (string) $args['subject'] : '';
		if ( ! preg_match( '/^Failed .+ Attempts from IP (\S+)/', $subject, $m ) ) {
			return $args;
		}
		$ip = $m[1];
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return $args;
		}

		$country_code = '';
		$city         = '';
		$region       = '';
		$network      = '';
		$flags        = array();

		// 1. Cloudflare headers, trusted only when this request really is from the IP in the email.
		$req_ip = isset( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ? (string) $_SERVER['HTTP_CF_CONNECTING_IP'] : ( isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : '' );
		if ( $req_ip === $ip ) {
			$cc = isset( $_SERVER['HTTP_CF_IPCOUNTRY'] ) ? strtoupper( substr( preg_replace( '/[^A-Za-z]/', '', (string) $_SERVER['HTTP_CF_IPCOUNTRY'] ), 0, 2 ) ) : '';
			if ( 2 === strlen( $cc ) && ! in_array( $cc, array( 'XX', 'T1' ), true ) ) {
				$country_code = $cc;
			}
			$city   = isset( $_SERVER['HTTP_CF_IPCITY'] ) ? sanitize_text_field( rawurldecode( (string) $_SERVER['HTTP_CF_IPCITY'] ) ) : '';
			$region = isset( $_SERVER['HTTP_CF_REGION'] ) ? sanitize_text_field( rawurldecode( (string) $_SERVER['HTTP_CF_REGION'] ) ) : '';
		}

		// 2. Lookup for what Cloudflare did not give us (city, region, network name), cached per IP.
		$country_name = '';
		if ( ( ! defined( 'WEAVIT_LOGIN_GEO_LOOKUP' ) || WEAVIT_LOGIN_GEO_LOOKUP ) && function_exists( 'wp_remote_get' ) ) {
			$key  = 'weavit_geo_' . md5( $ip );
			$info = get_transient( $key );
			if ( false === $info ) {
				$info = array();
				$res  = wp_remote_get( 'http://ip-api.com/json/' . rawurlencode( $ip ) . '?fields=status,country,countryCode,regionName,city,isp,proxy,hosting,mobile', array( 'timeout' => 3 ) );
				if ( ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res ) ) {
					$j = json_decode( wp_remote_retrieve_body( $res ), true );
					if ( is_array( $j ) && isset( $j['status'] ) && 'success' === $j['status'] ) {
						$info = $j;
					}
				}
				set_transient( $key, $info, $info ? 7 * DAY_IN_SECONDS : 10 * MINUTE_IN_SECONDS ); // A failed lookup is retried in 10 minutes.
			}
			if ( $info ) {
				$country_name = isset( $info['country'] ) ? sanitize_text_field( $info['country'] ) : '';
				if ( '' === $country_code && ! empty( $info['countryCode'] ) ) {
					$country_code = strtoupper( substr( preg_replace( '/[^A-Za-z]/', '', (string) $info['countryCode'] ), 0, 2 ) );
				}
				$city    = '' !== $city ? $city : ( isset( $info['city'] ) ? sanitize_text_field( $info['city'] ) : '' );
				$region  = '' !== $region ? $region : ( isset( $info['regionName'] ) ? sanitize_text_field( $info['regionName'] ) : '' );
				$network = isset( $info['isp'] ) ? sanitize_text_field( $info['isp'] ) : '';
				foreach ( array( 'proxy' => 'proxy or VPN', 'hosting' => 'data centre or hosting', 'mobile' => 'mobile network' ) as $k => $label ) {
					if ( ! empty( $info[ $k ] ) ) {
						$flags[] = $label;
					}
				}
			}
		}

		if ( '' === $country_name && '' !== $country_code && class_exists( 'Locale' ) ) {
			$country_name = (string) Locale::getDisplayRegion( '-' . $country_code, 'en' );
		}
		if ( '' === $country_code && '' === $country_name ) {
			return $args; // Nothing known: leave the email exactly as it was.
		}

		$where = array_filter( array( $city, $region, '' !== $country_name ? $country_name : $country_code ) );
		$lines = "\n\nAttacker location (approximate):\n";
		$lines .= 'Where : ' . implode( ', ', array_unique( $where ) ) . ( '' !== $country_code && '' !== $country_name ? ' (' . $country_code . ')' : '' ) . "\n";
		if ( '' !== $network ) {
			$lines .= 'Network : ' . $network . ( $flags ? ' [' . implode( ', ', $flags ) . ']' : '' ) . "\n";
		}
		$lines .= 'More : https://ipinfo.io/' . $ip;

		$msg = isset( $args['message'] ) ? (string) $args['message'] : '';
		$pos = strrpos( $msg, "\n\nRegards," );
		$args['message'] = false === $pos ? $msg . $lines : substr( $msg, 0, $pos ) . $lines . substr( $msg, $pos );
	} catch ( \Throwable $e ) {
		// Never let a location problem stop an alert email.
	}
	return $args;
} );
