<?php
defined( 'ABSPATH' ) || exit;

/**
 * OAuth 2.1 authorization server for MCP clients that cannot use a pasted token
 * (ChatGPT, Claude web). Supports:
 *  - RFC 9728 protected resource metadata and RFC 8414 server metadata
 *  - RFC 7591 dynamic client registration (public clients only)
 *  - Authorization code flow with mandatory PKCE (S256)
 *  - Refresh tokens (rotated on every use)
 */
class AIB_OAuth {
	const CLIENTS    = 'aib_oauth_clients';
	const GRANTS     = 'aib_oauth_grants';
	const ACCESS     = 'aib_oauth_access';
	const ACCESS_TTL = 3600;

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'init', array( __CLASS__, 'maybe_serve' ), 1 );
	}

	/* ---------- URLs and settings ---------- */

	public static function issuer() {
		return untrailingslashit( home_url() );
	}

	public static function authorize_url() {
		return add_query_arg( 'aib_oauth', 'authorize', home_url( '/' ) );
	}

	public static function metadata_url() {
		return rest_url( 'ai-bridge/v1/oauth/resource-metadata' );
	}

	public static function refresh_days() {
		return max( 0, (int) get_option( 'aib_oauth_refresh_days', 0 ) );
	}

	/* ---------- storage ---------- */

	private static function get_map( $opt ) {
		$v = get_option( $opt, array() );
		return is_array( $v ) ? $v : array();
	}

	private static function put_map( $opt, $v ) {
		update_option( $opt, $v, false );
	}

	public static function grants() {
		return self::get_map( self::GRANTS );
	}

	private static function get_client( $id ) {
		$c = self::get_map( self::CLIENTS );
		return isset( $c[ $id ] ) ? $c[ $id ] : null;
	}

	private static function rand( $prefix ) {
		return $prefix . wp_generate_password( 48, false, false );
	}

	private static function b64u( $bin ) {
		return rtrim( strtr( base64_encode( $bin ), '+/', '-_' ), '=' );
	}

	/* ---------- routes ---------- */

	public static function register_routes() {
		$open = '__return_true';
		register_rest_route( 'ai-bridge/v1', '/oauth/register', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'handle_register' ), 'permission_callback' => $open ) );
		register_rest_route( 'ai-bridge/v1', '/oauth/token', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'handle_token' ), 'permission_callback' => $open ) );
		register_rest_route( 'ai-bridge/v1', '/oauth/resource-metadata', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'rest_resource_metadata' ), 'permission_callback' => $open ) );
		register_rest_route( 'ai-bridge/v1', '/oauth/server-metadata', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'rest_server_metadata' ), 'permission_callback' => $open ) );
	}

	public static function resource_metadata() {
		return array(
			'resource'                 => AIB_MCP::endpoint_url(),
			'authorization_servers'    => array( self::issuer() ),
			'bearer_methods_supported' => array( 'header' ),
		);
	}

	public static function server_metadata() {
		return array(
			'issuer'                                => self::issuer(),
			'authorization_endpoint'                => self::authorize_url(),
			'token_endpoint'                        => rest_url( 'ai-bridge/v1/oauth/token' ),
			'registration_endpoint'                 => rest_url( 'ai-bridge/v1/oauth/register' ),
			'response_types_supported'              => array( 'code' ),
			'grant_types_supported'                 => array( 'authorization_code', 'refresh_token' ),
			'code_challenge_methods_supported'      => array( 'S256' ),
			'token_endpoint_auth_methods_supported' => array( 'none' ),
			'scopes_supported'                      => array( 'mcp' ),
		);
	}

	public static function rest_resource_metadata() {
		return new WP_REST_Response( self::resource_metadata(), 200 );
	}

	public static function rest_server_metadata() {
		return new WP_REST_Response( self::server_metadata(), 200 );
	}

	/**
	 * Serve /.well-known/oauth-* documents and the browser authorize page.
	 */
	public static function maybe_serve() {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );

		if ( preg_match( '#/\.well-known/(oauth-authorization-server|oauth-protected-resource)(/.*)?$#', $path, $m ) ) {
			if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'OPTIONS' === $_SERVER['REQUEST_METHOD'] ) {
				header( 'Access-Control-Allow-Origin: *' );
				header( 'Access-Control-Allow-Methods: GET, OPTIONS' );
				header( 'Access-Control-Allow-Headers: Content-Type, Authorization, MCP-Protocol-Version' );
				status_header( 204 );
				exit;
			}
			nocache_headers();
			header( 'Content-Type: application/json; charset=utf-8' );
			header( 'Access-Control-Allow-Origin: *' );
			echo wp_json_encode( 'oauth-protected-resource' === $m[1] ? self::resource_metadata() : self::server_metadata(), JSON_UNESCAPED_SLASHES );
			exit;
		}

		if ( isset( $_GET['aib_oauth'] ) && 'authorize' === $_GET['aib_oauth'] ) {
			self::serve_authorize();
			exit;
		}
	}

	/* ---------- dynamic client registration ---------- */

	private static function is_loopback( $host ) {
		return in_array( strtolower( (string) $host ), array( 'localhost', '127.0.0.1', '[::1]', '::1' ), true );
	}

	private static function valid_redirect( $uri ) {
		if ( ! is_string( $uri ) || strlen( $uri ) > 500 || preg_match( '/[\x00-\x20\x7f#]/', $uri ) ) {
			return false;
		}
		$u = wp_parse_url( $uri );
		if ( ! $u || empty( $u['scheme'] ) || empty( $u['host'] ) || isset( $u['user'] ) || isset( $u['pass'] ) ) {
			return false;
		}
		$scheme = strtolower( $u['scheme'] );
		if ( 'https' === $scheme ) {
			return true;
		}
		return 'http' === $scheme && self::is_loopback( $u['host'] );
	}

	private static function redirect_allowed( $client, $uri ) {
		$given = wp_parse_url( $uri );
		foreach ( (array) $client['redirect_uris'] as $reg ) {
			if ( $reg === $uri ) {
				return true;
			}
			// RFC 8252: loopback redirects may use any port.
			$r = wp_parse_url( $reg );
			if ( $r && $given && isset( $r['scheme'], $r['host'], $given['scheme'], $given['host'] )
				&& 'http' === $r['scheme'] && 'http' === $given['scheme']
				&& self::is_loopback( $r['host'] ) && self::is_loopback( $given['host'] )
				&& ( isset( $r['path'] ) ? $r['path'] : '/' ) === ( isset( $given['path'] ) ? $given['path'] : '/' )
				&& ( isset( $r['query'] ) ? $r['query'] : '' ) === ( isset( $given['query'] ) ? $given['query'] : '' ) ) {
				return true;
			}
		}
		return false;
	}

	private static function json_response( $data, $status = 200 ) {
		$res = new WP_REST_Response( $data, $status );
		$res->header( 'Cache-Control', 'no-store' );
		$res->header( 'Pragma', 'no-cache' );
		return $res;
	}

	private static function oauth_error( $error, $desc, $status = 400 ) {
		return self::json_response( array( 'error' => $error, 'error_description' => $desc ), $status );
	}

	public static function handle_register( $request ) {
		// Registration is open by design, so limit how fast one address can create clients.
		$rl_key = 'aib_reg_' . md5( AIB_Log::ip() );
		$rl     = (int) get_transient( $rl_key );
		if ( $rl >= 20 ) {
			return self::oauth_error( 'temporarily_unavailable', 'Too many registrations. Try again later.', 429 );
		}
		set_transient( $rl_key, $rl + 1, HOUR_IN_SECONDS );

		$body = $request->get_json_params();
		$uris = isset( $body['redirect_uris'] ) ? $body['redirect_uris'] : null;
		if ( ! is_array( $uris ) || empty( $uris ) || count( $uris ) > 5 ) {
			return self::oauth_error( 'invalid_redirect_uri', 'Provide 1 to 5 redirect_uris.' );
		}
		foreach ( $uris as $u ) {
			if ( ! self::valid_redirect( $u ) ) {
				return self::oauth_error( 'invalid_redirect_uri', 'Redirect URIs must be https (or http on localhost).' );
			}
		}
		$name = isset( $body['client_name'] ) && is_string( $body['client_name'] ) ? sanitize_text_field( mb_substr( $body['client_name'], 0, 100 ) ) : '';
		$name = '' !== $name ? $name : 'Unnamed app';

		$clients = self::get_map( self::CLIENTS );
		if ( count( $clients ) >= 100 ) {
			$in_use = array_column( self::grants(), 'client_id' );
			uasort( $clients, function ( $a, $b ) {
				return $a['created'] <=> $b['created'];
			} );
			foreach ( array_keys( $clients ) as $cid ) {
				if ( count( $clients ) < 100 ) {
					break;
				}
				if ( ! in_array( $cid, $in_use, true ) ) {
					unset( $clients[ $cid ] );
				}
			}
			if ( count( $clients ) >= 100 ) {
				return self::oauth_error( 'server_error', 'Too many registered apps.', 503 );
			}
		}

		$id             = self::rand( 'aibc_' );
		$clients[ $id ] = array(
			'client_id'     => $id,
			'client_name'   => $name,
			'redirect_uris' => array_values( $uris ),
			'created'       => time(),
		);
		self::put_map( self::CLIENTS, $clients );

		return self::json_response(
			array(
				'client_id'                  => $id,
				'client_id_issued_at'        => time(),
				'client_name'                => $name,
				'redirect_uris'              => array_values( $uris ),
				'grant_types'                => array( 'authorization_code', 'refresh_token' ),
				'response_types'             => array( 'code' ),
				'token_endpoint_auth_method' => 'none',
			),
			201
		);
	}

	/* ---------- authorize page ---------- */

	private static function req( $key ) {
		// Read POST then GET only, never cookies (which $_REQUEST may include).
		if ( isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ) {
			return wp_unslash( $_POST[ $key ] );
		}
		return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? wp_unslash( $_GET[ $key ] ) : '';
	}

	private static function page( $title, $body, $status = 200 ) {
		status_header( $status );
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Frame-Options: DENY' );
		header( "Content-Security-Policy: frame-ancestors 'none'" );
		header( 'Referrer-Policy: no-referrer' );
		echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">';
		echo '<title>' . esc_html( $title ) . '</title><style>body{font:16px/1.5 system-ui,sans-serif;background:#f0f0f1;margin:0;padding:24px;color:#1d2327}.box{max-width:520px;margin:40px auto;background:#fff;border:1px solid #c3c4c7;border-radius:8px;padding:24px}h1{font-size:20px;margin:0 0 12px}.muted{color:#50575e;font-size:14px}.warn{background:#fcf0f1;border-left:4px solid #d63638;padding:8px 12px;margin:12px 0;font-size:14px}label{display:block;margin:6px 0}button{font:inherit;padding:8px 16px;border-radius:4px;border:1px solid #2271b1;background:#2271b1;color:#fff;cursor:pointer;margin-right:8px}button.sec{background:#fff;color:#2271b1}code{background:#f0f0f1;padding:1px 5px;border-radius:3px;word-break:break-all}</style></head><body><div class="box">';
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts below.
		echo '</div></body></html>';
	}

	private static function error_page( $msg ) {
		self::page( 'Cannot connect', '<h1>Cannot connect this app</h1><p>' . esc_html( $msg ) . '</p>', 400 );
	}

	private static function redirect_back( $redirect_uri, $params ) {
		$params = array_filter( $params, function ( $v ) {
			return '' !== $v && null !== $v;
		} );
		$url    = $redirect_uri . ( false === strpos( $redirect_uri, '?' ) ? '?' : '&' ) . http_build_query( $params );
		nocache_headers();
		header( 'Location: ' . $url, true, 302 );
		exit;
	}

	private static function serve_authorize() {
		$client_id    = self::req( 'client_id' );
		$redirect_uri = self::req( 'redirect_uri' );
		$state        = self::req( 'state' );
		$client       = self::get_client( $client_id );

		if ( ! $client ) {
			self::error_page( 'This app is not registered with the site. Remove the connector and add it again.' );
			return;
		}
		if ( ! self::redirect_allowed( $client, $redirect_uri ) ) {
			self::error_page( 'The return address does not match what this app registered.' );
			return;
		}
		if ( 'code' !== self::req( 'response_type' ) ) {
			self::redirect_back( $redirect_uri, array( 'error' => 'unsupported_response_type', 'state' => $state ) );
		}
		$challenge = self::req( 'code_challenge' );
		if ( ! preg_match( '/^[A-Za-z0-9\-._~]{43,128}$/', $challenge ) || 'S256' !== self::req( 'code_challenge_method' ) ) {
			self::redirect_back( $redirect_uri, array( 'error' => 'invalid_request', 'error_description' => 'PKCE with S256 is required.', 'state' => $state ) );
		}

		if ( ! is_user_logged_in() ) {
			$here = add_query_arg( array_map( 'rawurlencode', array_map( 'wp_unslash', array_filter( $_GET, 'is_string' ) ) ), home_url( '/' ) );
			nocache_headers();
			header( 'Location: ' . wp_login_url( $here ), true, 302 );
			exit;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			self::error_page( 'Only a site administrator can approve this connection. Sign in with an administrator account.' );
			return;
		}

		$is_post = isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'];
		if ( $is_post ) {
			if ( ! wp_verify_nonce( self::req( '_aibnonce' ), 'aib_oauth_consent' ) ) {
				self::error_page( 'This approval page expired. Go back to the app and try connecting again.' );
				return;
			}
			if ( 'allow' !== self::req( 'decision' ) ) {
				self::redirect_back( $redirect_uri, array( 'error' => 'access_denied', 'state' => $state ) );
			}
			$scopes = isset( $_POST['scopes'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['scopes'] ) ) : array();
			$scopes = array_values( array_intersect( $scopes, array_keys( AIB_Abilities::groups() ) ) );
			if ( empty( $scopes ) ) {
				self::redirect_back( $redirect_uri, array( 'error' => 'access_denied', 'error_description' => 'No permissions were granted.', 'state' => $state ) );
			}
			$code = wp_generate_password( 48, false, false );
			set_transient(
				'aib_oc_' . hash( 'sha256', $code ),
				array(
					'client_id'    => $client_id,
					'redirect_uri' => $redirect_uri,
					'user_id'      => get_current_user_id(),
					'scopes'       => $scopes,
					'challenge'    => $challenge,
				),
				10 * MINUTE_IN_SECONDS
			);
			self::redirect_back( $redirect_uri, array( 'code' => $code, 'state' => $state ) );
		}

		// Consent screen.
		$u      = wp_get_current_user();
		$host   = (string) wp_parse_url( $redirect_uri, PHP_URL_HOST );
		$hidden = '';
		foreach ( array( 'client_id', 'redirect_uri', 'state', 'response_type', 'code_challenge', 'code_challenge_method' ) as $k ) {
			$hidden .= '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( self::req( $k ) ) . '">';
		}
		$hidden .= '<input type="hidden" name="_aibnonce" value="' . esc_attr( wp_create_nonce( 'aib_oauth_consent' ) ) . '">';

		$boxes = '';
		foreach ( AIB_Abilities::groups() as $key => $desc ) {
			$boxes .= '<label><input type="checkbox" name="scopes[]" value="' . esc_attr( $key ) . '"' . ( 'read' === $key ? ' checked' : '' ) . '> ' . esc_html( $desc ) . '</label>';
		}
		$days    = self::refresh_days();
		$expires = $days ? 'for up to ' . $days . ' days without use' : 'until you disconnect it';

		$body  = '<h1>Connect <strong>' . esc_html( $client['client_name'] ) . '</strong> to ' . esc_html( get_bloginfo( 'name' ) ) . '?</h1>';
		$body .= '<p class="muted">Signed in as ' . esc_html( $u->display_name ) . '. Returning to <code>' . esc_html( $host ) . '</code>.</p>';
		$body .= '<p>This app will act as you on this site. Choose what it may do:</p>';
		$body .= '<form method="post" action="' . esc_url( self::authorize_url() ) . '">' . $hidden . $boxes;
		$known = false;
		foreach ( array( 'claude.ai', 'claude.com', 'anthropic.com', 'chatgpt.com', 'openai.com', 'localhost', '127.0.0.1', '[::1]' ) as $k ) {
			if ( strtolower( $host ) === $k || substr( strtolower( $host ), -strlen( $k ) - 1 ) === '.' . $k ) {
				$known = true;
			}
		}
		if ( ! $known ) {
			$body .= '<div class="warn"><strong>Unrecognised app.</strong> It will send you to <code>' . esc_html( $host ) . '</code>, which is not a Claude or ChatGPT address. Cancel unless you know this app.</div>';
		}
		$body .= '<div class="warn">The app name is chosen by the app itself. Only continue if you started this connection.</div>';
		$body .= '<p class="muted">The connection stays active ' . esc_html( $expires ) . '. You can disconnect it any time under AI Bridge in the WordPress admin.</p>';
		$body .= '<button type="submit" name="decision" value="allow">Allow</button><button class="sec" type="submit" name="decision" value="deny">Cancel</button></form>';
		self::page( 'Connect app', $body );
	}

	/* ---------- token endpoint ---------- */

	public static function handle_token( $request ) {
		$type      = (string) $request->get_param( 'grant_type' );
		$client_id = (string) $request->get_param( 'client_id' );
		$client    = self::get_client( $client_id );
		if ( ! $client ) {
			return self::oauth_error( 'invalid_client', 'Unknown client.', 401 );
		}

		if ( 'authorization_code' === $type ) {
			return self::grant_code( $request, $client );
		}
		if ( 'refresh_token' === $type ) {
			return self::grant_refresh( $request, $client );
		}
		return self::oauth_error( 'unsupported_grant_type', 'Use authorization_code or refresh_token.' );
	}

	private static function grant_code( $request, $client ) {
		$code = (string) $request->get_param( 'code' );
		$key  = 'aib_oc_' . hash( 'sha256', $code );
		$data = get_transient( $key );
		delete_transient( $key ); // Single use.

		if ( ! $data || $data['client_id'] !== $client['client_id'] || (string) $request->get_param( 'redirect_uri' ) !== $data['redirect_uri'] ) {
			return self::oauth_error( 'invalid_grant', 'The authorization code is invalid or expired.' );
		}
		$verifier = (string) $request->get_param( 'code_verifier' );
		if ( ! preg_match( '/^[A-Za-z0-9\-._~]{43,128}$/', $verifier ) || ! hash_equals( $data['challenge'], self::b64u( hash( 'sha256', $verifier, true ) ) ) ) {
			return self::oauth_error( 'invalid_grant', 'PKCE verification failed.' );
		}
		if ( ! get_userdata( $data['user_id'] ) ) {
			return self::oauth_error( 'invalid_grant', 'The approving user no longer exists.' );
		}

		$gid    = wp_generate_password( 12, false, false );
		$grants = self::grants();
		$grants[ $gid ] = array(
			'id'              => $gid,
			'client_id'       => $client['client_id'],
			'client_name'     => $client['client_name'],
			'user_id'         => (int) $data['user_id'],
			'scopes'          => $data['scopes'],
			'created'         => time(),
			'last_used'       => 0,
			'last_ip'         => '',
			'refresh_hash'    => '',
			'refresh_expires' => 0,
		);
		return self::issue( $grants, $gid );
	}

	private static function grant_refresh( $request, $client ) {
		$hash   = hash( 'sha256', (string) $request->get_param( 'refresh_token' ) );
		$grants = self::grants();
		foreach ( $grants as $gid => $g ) {
			if ( ! empty( $g['refresh_hash'] ) && hash_equals( $g['refresh_hash'], $hash ) ) {
				if ( $g['client_id'] !== $client['client_id'] ) {
					return self::oauth_error( 'invalid_grant', 'Refresh token was issued to another app.' );
				}
				if ( ! empty( $g['refresh_expires'] ) && $g['refresh_expires'] < time() ) {
					self::revoke_grant( $gid );
					return self::oauth_error( 'invalid_grant', 'The connection expired. Connect the app again.' );
				}
				if ( ! get_userdata( $g['user_id'] ) ) {
					self::revoke_grant( $gid );
					return self::oauth_error( 'invalid_grant', 'The approving user no longer exists.' );
				}
				return self::issue( $grants, $gid );
			}
		}
		return self::oauth_error( 'invalid_grant', 'The refresh token is invalid or was already used.' );
	}

	/** Create a fresh access token and rotated refresh token for a grant. */
	private static function issue( $grants, $gid ) {
		$access  = self::rand( 'aibo_' );
		$refresh = self::rand( 'aibr_' );
		$days    = self::refresh_days();

		$grants[ $gid ]['refresh_hash']    = hash( 'sha256', $refresh );
		$grants[ $gid ]['refresh_expires'] = $days ? time() + $days * DAY_IN_SECONDS : 0;
		self::put_map( self::GRANTS, $grants );

		$map = self::get_map( self::ACCESS );
		foreach ( $map as $h => $a ) {
			if ( $a['expires'] < time() ) {
				unset( $map[ $h ] );
			}
		}
		$map[ hash( 'sha256', $access ) ] = array( 'grant_id' => $gid, 'expires' => time() + self::ACCESS_TTL );
		self::put_map( self::ACCESS, $map );

		return self::json_response(
			array(
				'access_token'  => $access,
				'token_type'    => 'Bearer',
				'expires_in'    => self::ACCESS_TTL,
				'refresh_token' => $refresh,
				'scope'         => 'mcp',
			)
		);
	}

	/* ---------- used by AIB_Tokens and the admin page ---------- */

	/**
	 * @return array|null Token-shaped record, or null if this is not an OAuth access token.
	 */
	public static function authenticate( $hash ) {
		$map = self::get_map( self::ACCESS );
		if ( ! isset( $map[ $hash ] ) || $map[ $hash ]['expires'] < time() ) {
			return null;
		}
		$grants = self::grants();
		$gid    = $map[ $hash ]['grant_id'];
		if ( ! isset( $grants[ $gid ] ) || ! get_userdata( $grants[ $gid ]['user_id'] ) ) {
			return null;
		}
		$g = $grants[ $gid ];
		if ( time() - (int) $g['last_used'] > 60 ) {
			$grants[ $gid ]['last_used'] = time();
			$grants[ $gid ]['last_ip']   = AIB_Log::ip();
			self::put_map( self::GRANTS, $grants );
		}
		return array(
			'id'        => 'oauth:' . $gid,
			'label'     => 'OAuth: ' . $g['client_name'],
			'user_id'   => $g['user_id'],
			'abilities' => $g['scopes'],
			'expires'   => $map[ $hash ]['expires'],
			'revoked'   => false,
		);
	}

	public static function revoke_grant( $gid ) {
		$grants = self::grants();
		unset( $grants[ $gid ] );
		self::put_map( self::GRANTS, $grants );

		$map = self::get_map( self::ACCESS );
		foreach ( $map as $h => $a ) {
			if ( $a['grant_id'] === $gid ) {
				unset( $map[ $h ] );
			}
		}
		self::put_map( self::ACCESS, $map );
	}
}
