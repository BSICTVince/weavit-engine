<?php
defined( 'ABSPATH' ) || exit;

/**
 * Minimal MCP server (Streamable HTTP, JSON responses only) at
 * /wp-json/ai-bridge/v1/mcp. Supports initialize, ping, tools/list, tools/call.
 */
class AIB_MCP {

	/** @var array|null Authenticated token record for the current request. */
	private static $token = null;

	public static function register_routes() {
		register_rest_route(
			'ai-bridge/v1',
			'/mcp',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'handle_post' ),
					'permission_callback' => array( __CLASS__, 'authorize' ),
				),
				array(
					'methods'             => 'GET,DELETE',
					'callback'            => array( __CLASS__, 'handle_other' ),
					'permission_callback' => '__return_true',
				),
			)
		);
	}

	public static function endpoint_url() {
		return rest_url( 'ai-bridge/v1/mcp' );
	}

	public static function authorize( $request ) {
		$result = AIB_Tokens::authenticate( AIB_Tokens::extract_from_request() );
		if ( is_wp_error( $result ) ) {
			if ( 'aib_no_token' !== $result->get_error_code() && 'aib_selftest' !== AIB_Tokens::extract_from_request() ) {
				AIB_Log::add( '-', 'auth', false, $result->get_error_message() );
			}
			// Tell OAuth-capable clients where to start (RFC 9728).
			add_filter(
				'rest_post_dispatch',
				function ( $response ) {
					if ( $response instanceof WP_REST_Response && 401 === $response->get_status() ) {
						$response->header( 'WWW-Authenticate', 'Bearer resource_metadata="' . AIB_OAuth::metadata_url() . '"' );
					}
					return $response;
				}
			);
			return $result;
		}
		self::$token = $result;
		wp_set_current_user( (int) $result['user_id'] );
		return true;
	}

	public static function handle_other() {
		return new WP_REST_Response( array( 'error' => 'Use POST with a JSON-RPC body.' ), 405 );
	}

	public static function handle_post( $request ) {
		$body = json_decode( $request->get_body(), true );
		if ( null === $body ) {
			return self::rpc_error( null, -32700, 'Parse error' );
		}

		$is_batch  = is_array( $body ) && array_keys( $body ) === range( 0, count( $body ) - 1 ) && ! empty( $body );
		$messages  = $is_batch ? $body : array( $body );
		$responses = array();

		foreach ( $messages as $msg ) {
			$res = self::dispatch( $msg );
			if ( null !== $res ) {
				$responses[] = $res;
			}
		}

		if ( empty( $responses ) ) {
			return new WP_REST_Response( null, 202 );
		}
		return new WP_REST_Response( $is_batch ? $responses : $responses[0], 200 );
	}

	private static function dispatch( $msg ) {
		if ( ! is_array( $msg ) || empty( $msg['method'] ) ) {
			return self::rpc_error( null, -32600, 'Invalid request' )->get_data();
		}
		$id     = isset( $msg['id'] ) ? $msg['id'] : null;
		$method = (string) $msg['method'];
		$params = isset( $msg['params'] ) && is_array( $msg['params'] ) ? $msg['params'] : array();

		// Notifications have no id and get no response.
		if ( ! array_key_exists( 'id', $msg ) ) {
			return null;
		}

		switch ( $method ) {
			case 'initialize':
				return self::rpc_result(
					$id,
					array(
						'protocolVersion' => ! empty( $params['protocolVersion'] ) ? $params['protocolVersion'] : '2025-03-26',
						'capabilities'    => array( 'tools' => array( 'listChanged' => false ) ),
						'serverInfo'      => array( 'name' => 'ai-bridge', 'version' => AIB_VERSION ),
						'instructions'    => 'WordPress site: ' . get_bloginfo( 'name' ) . '. Use the tools to read and edit content.' . ( AIB_Ghost::active() ? ' Ghost mode is on: changes are saved for the site owner to approve instead of being applied immediately.' : '' ) . AIB_Skills::instructions_text(),
					)
				);

			case 'ping':
				return self::rpc_result( $id, new stdClass() );

			case 'tools/list':
				return self::rpc_result( $id, array( 'tools' => self::list_tools() ) );

			case 'tools/call':
				return self::rpc_result( $id, self::call_tool( $params ) );
		}

		return self::rpc_error( $id, -32601, 'Method not found: ' . $method )->get_data();
	}

	/** Read mode: when on, only read abilities work, whatever the token allows. */
	public static function read_only() {
		return ( defined( 'AIB_READ_ONLY' ) && AIB_READ_ONLY ) || '1' === get_option( 'aib_read_mode', '0' );
	}

	private static function allowed( $ability ) {
		if ( self::read_only() && 'read' !== $ability['group'] ) {
			return false;
		}
		return in_array( $ability['group'], (array) self::$token['abilities'], true );
	}

	private static function list_tools() {
		$tools = array();
		foreach ( AIB_Abilities::all() as $name => $a ) {
			if ( ! self::allowed( $a ) ) {
				continue;
			}
			$tools[] = array(
				'name'        => $name,
				'description' => $a['description'],
				'inputSchema' => $a['schema'],
			);
		}
		return $tools;
	}

	private static function call_tool( $params ) {
		$name      = isset( $params['name'] ) ? (string) $params['name'] : '';
		$args      = isset( $params['arguments'] ) && is_array( $params['arguments'] ) ? $params['arguments'] : array();
		$abilities = AIB_Abilities::all();
		$label     = self::$token['label'];

		if ( ! isset( $abilities[ $name ] ) ) {
			return self::tool_result( 'Unknown tool: ' . $name, true );
		}
		if ( ! self::allowed( $abilities[ $name ] ) ) {
			$why = self::read_only() && 'read' !== $abilities[ $name ]['group'] ? 'Read mode is on' : 'Not allowed for this token';
			AIB_Log::add( $label, $name, false, $why );
			return self::tool_result( ( self::read_only() && 'read' !== $abilities[ $name ]['group'] ? 'Read mode is on for this site, so changes are blocked. The site owner can turn it off in AI Bridge.' : 'This token is not allowed to use ' . $name . '.' ), true );
		}

		if ( AIB_Ghost::should_queue( $name, $abilities[ $name ] ) ) {
			$qid = AIB_Ghost::queue( self::$token, $name, $args );
			if ( is_wp_error( $qid ) ) {
				AIB_Log::add( $label, $name, false, $qid->get_error_message() );
				return self::tool_result( $qid->get_error_message(), true );
			}
			AIB_Log::add( $label, $name, true, 'queued ' . $qid );
			return self::tool_result( 'Ghost mode is on, so this change was NOT applied. It was saved for approval (ID ' . $qid . '). The site owner can review it under AI Bridge > Pending changes. Do not retry it; tell the user it is waiting for approval.', false );
		}

		try {
			$out = call_user_func( $abilities[ $name ]['callback'], $args );
		} catch ( Throwable $e ) {
			AIB_Log::add( $label, $name, false, $e->getMessage() );
			return self::tool_result( 'Error: ' . $e->getMessage(), true );
		}

		if ( is_wp_error( $out ) ) {
			AIB_Log::add( $label, $name, false, $out->get_error_message() );
			return self::tool_result( $out->get_error_message(), true );
		}

		$note = '';
		if ( isset( $args['id'] ) ) {
			$note = 'id ' . (int) $args['id'];
		} elseif ( isset( $args['path'] ) ) {
			$note = (string) $args['path'];
		} elseif ( isset( $args['backup'] ) ) {
			$note = (string) $args['backup'];
		} elseif ( isset( $args['url'] ) && is_string( $args['url'] ) ) {
			$note = $args['url'];
		} elseif ( isset( $args['filename'] ) && is_string( $args['filename'] ) ) {
			$note = $args['filename'];
		} elseif ( isset( $args['plugin'] ) || isset( $args['slug'] ) || isset( $args['theme'] ) || isset( $args['name'] ) ) {
			foreach ( array( 'plugin', 'slug', 'theme', 'name' ) as $k ) {
				if ( isset( $args[ $k ] ) && is_string( $args[ $k ] ) ) {
					$note = $k . ' ' . $args[ $k ];
					break;
				}
			}
		} elseif ( isset( $args['code'] ) ) {
			$note = preg_replace( '/\s+/', ' ', (string) $args['code'] );
		}
		AIB_Log::add( $label, $name, true, $note );
		// Abilities such as screenshot return an image the AI can look at.
		if ( is_array( $out ) && isset( $out['__image']['data'], $out['__image']['mime'] ) ) {
			$img = $out['__image'];
			unset( $out['__image'] );
			return array(
				'content' => array(
					array( 'type' => 'image', 'data' => $img['data'], 'mimeType' => $img['mime'] ),
					array( 'type' => 'text', 'text' => wp_json_encode( $out, JSON_UNESCAPED_SLASHES ) ),
				),
				'isError' => false,
			);
		}
		return self::tool_result( wp_json_encode( $out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), false );
	}

	private static function tool_result( $text, $is_error ) {
		return array(
			'content' => array( array( 'type' => 'text', 'text' => (string) $text ) ),
			'isError' => (bool) $is_error,
		);
	}

	private static function rpc_result( $id, $result ) {
		return array( 'jsonrpc' => '2.0', 'id' => $id, 'result' => $result );
	}

	private static function rpc_error( $id, $code, $message ) {
		return new WP_REST_Response(
			array(
				'jsonrpc' => '2.0',
				'id'      => $id,
				'error'   => array( 'code' => $code, 'message' => $message ),
			),
			200
		);
	}
}
