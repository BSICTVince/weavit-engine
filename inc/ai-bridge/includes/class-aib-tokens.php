<?php
defined( 'ABSPATH' ) || exit;

/**
 * Bearer tokens. Only a SHA-256 hash is stored; the plain token is shown once.
 * Each token has an owner (WP user whose capabilities it runs as), a list of
 * allowed abilities, and an optional expiry (0 = never).
 */
class AIB_Tokens {
	const OPTION = 'aib_tokens';

	private static function load() {
		$t = get_option( self::OPTION, array() );
		return is_array( $t ) ? $t : array();
	}

	private static function save( $tokens ) {
		update_option( self::OPTION, $tokens, false );
	}

	public static function all() {
		return self::load();
	}

	/**
	 * @return array{id:string,token:string}
	 */
	public static function create( $label, $user_id, $abilities, $expires ) {
		$plain  = 'aib_' . wp_generate_password( 40, false, false );
		$id     = wp_generate_password( 10, false, false );
		$tokens = self::load();

		$tokens[ $id ] = array(
			'id'        => $id,
			'label'     => sanitize_text_field( $label ),
			'hash'      => hash( 'sha256', $plain ),
			'hint'      => substr( $plain, 0, 8 ) . '…' . substr( $plain, -4 ),
			'user_id'   => (int) $user_id,
			'abilities' => array_values( array_map( 'sanitize_key', (array) $abilities ) ),
			'expires'   => (int) $expires,
			'created'   => time(),
			'last_used' => 0,
			'last_ip'   => '',
			'revoked'   => false,
		);
		self::save( $tokens );

		return array(
			'id'    => $id,
			'token' => $plain,
		);
	}

	/**
	 * Change a token's name, permissions and expiry without changing the secret.
	 *
	 * @param int|null $expires New expiry timestamp, 0 for never, null to keep the current one.
	 */
	public static function update( $id, $label, $abilities, $expires ) {
		$tokens = self::load();
		if ( ! isset( $tokens[ $id ] ) ) {
			return false;
		}
		$tokens[ $id ]['label']     = sanitize_text_field( $label );
		$tokens[ $id ]['abilities'] = array_values( array_map( 'sanitize_key', (array) $abilities ) );
		if ( null !== $expires ) {
			$tokens[ $id ]['expires'] = (int) $expires;
		}
		self::save( $tokens );
		return true;
	}

	public static function revoke( $id ) {
		$tokens = self::load();
		if ( isset( $tokens[ $id ] ) ) {
			$tokens[ $id ]['revoked'] = true;
			self::save( $tokens );
		}
	}

	public static function delete( $id ) {
		$tokens = self::load();
		unset( $tokens[ $id ] );
		self::save( $tokens );
	}

	/**
	 * Pull the token string from the request headers.
	 */
	public static function extract_from_request() {
		$header = '';
		foreach ( array( 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION' ) as $key ) {
			if ( ! empty( $_SERVER[ $key ] ) ) {
				$header = sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) );
				break;
			}
		}
		if ( '' === $header && function_exists( 'getallheaders' ) ) {
			foreach ( getallheaders() as $name => $value ) {
				if ( 0 === strcasecmp( $name, 'Authorization' ) ) {
					$header = sanitize_text_field( $value );
					break;
				}
			}
		}
		if ( preg_match( '/^Bearer\s+(\S+)$/i', $header, $m ) ) {
			return $m[1];
		}
		if ( ! empty( $_SERVER['HTTP_X_AIB_TOKEN'] ) ) {
			return sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_AIB_TOKEN'] ) );
		}
		return '';
	}

	/**
	 * @return array|WP_Error Token record on success.
	 */
	public static function authenticate( $plain ) {
		if ( '' === $plain ) {
			return new WP_Error( 'aib_no_token', 'Missing bearer token.', array( 'status' => 401 ) );
		}
		$hash   = hash( 'sha256', $plain );
		$tokens = self::load();

		foreach ( $tokens as $id => $t ) {
			if ( ! hash_equals( $t['hash'], $hash ) ) {
				continue;
			}
			if ( ! empty( $t['revoked'] ) ) {
				return new WP_Error( 'aib_revoked', 'This token was revoked.', array( 'status' => 401 ) );
			}
			if ( ! empty( $t['expires'] ) && $t['expires'] < time() ) {
				return new WP_Error( 'aib_expired', 'This token has expired.', array( 'status' => 401 ) );
			}
			if ( ! get_userdata( $t['user_id'] ) ) {
				return new WP_Error( 'aib_no_user', 'The token owner no longer exists.', array( 'status' => 401 ) );
			}
			// Throttled so busy sessions do not rewrite the whole option on every call.
			if ( time() - (int) $t['last_used'] > 60 ) {
				$fresh = self::load();
				if ( isset( $fresh[ $id ] ) ) {
					$fresh[ $id ]['last_used'] = time();
					$fresh[ $id ]['last_ip']   = AIB_Log::ip();
					self::save( $fresh );
				}
			}
			return $t;
		}
		$oauth = AIB_OAuth::authenticate( $hash );
		if ( $oauth ) {
			return $oauth;
		}
		return new WP_Error( 'aib_bad_token', 'Invalid token.', array( 'status' => 401 ) );
	}
}
