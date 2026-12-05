<?php
defined( 'ABSPATH' ) || exit;

/**
 * Connection checks for the Troubleshoot page. Each check returns
 * array( id, label, status (pass|warn|fail), detail, hint ).
 */
class AIB_Doctor {

	private static function check( $id, $label, $status, $detail, $hint = '' ) {
		return compact( 'id', 'label', 'status', 'detail', 'hint' );
	}

	private static function loop( $method, $url, $headers = array(), $body = null ) {
		return wp_remote_request(
			$url,
			array(
				'method'      => $method,
				'timeout'     => 10,
				'redirection' => 0,
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ),
				'headers'     => $headers,
				'body'        => $body,
			)
		);
	}

	private static function error_code( $res ) {
		$json = json_decode( wp_remote_retrieve_body( $res ), true );
		return is_array( $json ) && isset( $json['code'] ) ? (string) $json['code'] : '';
	}

	public static function run( $network = true ) {
		$out = array();

		// Environment.
		$out[] = self::check(
			'php',
			'PHP version',
			version_compare( PHP_VERSION, '7.4', '>=' ) ? 'pass' : 'fail',
			'PHP ' . PHP_VERSION,
			'AI Bridge needs PHP 7.4 or newer. Ask your host to upgrade.'
		);
		$out[] = self::check(
			'wp',
			'WordPress version',
			version_compare( get_bloginfo( 'version' ), '6.0', '>=' ) ? 'pass' : 'fail',
			'WordPress ' . get_bloginfo( 'version' ),
			'AI Bridge needs WordPress 6.0 or newer.'
		);
		$missing = array();
		foreach ( array( 'mbstring', 'json', 'hash' ) as $ext ) {
			if ( ! extension_loaded( $ext ) ) {
				$missing[] = $ext;
			}
		}
		$out[] = self::check( 'ext', 'PHP extensions', $missing ? 'fail' : 'pass', $missing ? 'Missing: ' . implode( ', ', $missing ) : 'mbstring, json, hash loaded', 'Ask your host to enable the missing extensions.' );

		$https = 0 === strpos( home_url(), 'https://' );
		$out[] = self::check(
			'https',
			'HTTPS',
			$https ? 'pass' : 'warn',
			home_url(),
			'Tokens and OAuth need HTTPS. ChatGPT and Claude web will refuse a plain http site. Fine for local testing only.'
		);

		$permalinks = get_option( 'permalink_structure' );
		$out[]      = self::check(
			'permalinks',
			'Pretty permalinks',
			$permalinks ? 'pass' : 'warn',
			$permalinks ? $permalinks : 'Plain permalinks (?rest_route=)',
			'Go to Settings > Permalinks and pick any option other than Plain. The /.well-known/ OAuth addresses need this.'
		);

		// Network checks via loopback.
		if ( $network ) {
			$mcp   = AIB_MCP::endpoint_url();
			$hdrs  = array( 'Content-Type' => 'application/json' );
			$ping  = '{"jsonrpc":"2.0","id":1,"method":"ping"}';
			$res_a = self::loop( 'POST', $mcp, $hdrs, $ping );

			if ( is_wp_error( $res_a ) ) {
				$out[] = self::check( 'reach', 'MCP endpoint reachable', 'warn', $res_a->get_error_message(), 'This server could not call itself (common on local or locked-down hosts). Test from your computer with: curl -i -X POST ' . $mcp );
			} else {
				$code = wp_remote_retrieve_response_code( $res_a );
				$ec   = self::error_code( $res_a );
				if ( 401 === $code && 'aib_no_token' === $ec ) {
					$out[] = self::check( 'reach', 'MCP endpoint reachable', 'pass', 'Answers 401 without a token, as expected' );
					$www   = wp_remote_retrieve_header( $res_a, 'www-authenticate' );
					$out[] = self::check(
						'www',
						'OAuth discovery header',
						$www ? 'pass' : 'warn',
						$www ? (string) $www : 'WWW-Authenticate header missing',
						'ChatGPT and Claude web rely on this header. A proxy or cache may be removing it.'
					);
				} elseif ( 'rest_no_route' === $ec || 404 === $code ) {
					$out[] = self::check( 'reach', 'MCP endpoint reachable', 'fail', 'HTTP ' . $code . ' (route not found)', 'The REST API may be disabled by a plugin or the permalink rules are broken. Re-save Settings > Permalinks.' );
				} else {
					$out[] = self::check( 'reach', 'MCP endpoint reachable', 'fail', 'HTTP ' . $code . ( $ec ? ' (' . $ec . ')' : '' ), 'A firewall, security plugin, or Cloudflare rule is probably blocking requests to /wp-json/. Allow this path.' );
				}

				// Does the Authorization header survive?
				$res_b = self::loop( 'POST', $mcp, $hdrs + array( 'Authorization' => 'Bearer aib_selftest' ), $ping );
				if ( ! is_wp_error( $res_b ) ) {
					$eb = self::error_code( $res_b );
					if ( 'aib_bad_token' === $eb ) {
						$out[] = self::check( 'authhdr', 'Authorization header passes through', 'pass', 'The server received the bearer token' );
					} elseif ( 'aib_no_token' === $eb ) {
						$sw    = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : 'unknown';
						$hint  = ( false !== stripos( $sw, 'nginx' ) )
							? 'Add to your PHP location block: fastcgi_param HTTP_AUTHORIZATION $http_authorization;'
							: 'Add to .htaccess above the WordPress block: RewriteEngine On  then  RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]';
						$out[] = self::check( 'authhdr', 'Authorization header passes through', 'fail', 'The server stripped the Authorization header (' . $sw . ')', $hint . ' Pasted tokens still work through the X-AIB-Token header, but OAuth connectors need this fixed.' );
					} else {
						$out[] = self::check( 'authhdr', 'Authorization header passes through', 'warn', 'Unexpected answer: ' . wp_remote_retrieve_response_code( $res_b ) . ' ' . $eb );
					}
				}
			}

			// OAuth metadata at the root, as clients expect.
			$well = self::loop( 'GET', home_url( '/.well-known/oauth-authorization-server' ) );
			$meta = is_wp_error( $well ) ? null : json_decode( wp_remote_retrieve_body( $well ), true );
			if ( is_array( $meta ) && isset( $meta['issuer'], $meta['token_endpoint'] ) ) {
				$out[] = self::check( 'wellknown', 'OAuth metadata at /.well-known/', 'pass', 'Served correctly' );
			} else {
				$code  = is_wp_error( $well ) ? $well->get_error_message() : 'HTTP ' . wp_remote_retrieve_response_code( $well );
				$out[] = self::check( 'wellknown', 'OAuth metadata at /.well-known/', 'warn', $code, 'Some servers block paths starting with a dot. Allow /.well-known/oauth-* in your server or CDN rules. Pasted tokens are not affected.' );
			}
			$rest_meta = self::loop( 'GET', AIB_OAuth::metadata_url() );
			$out[]     = self::check(
				'restmeta',
				'OAuth metadata via REST',
				( ! is_wp_error( $rest_meta ) && 200 === wp_remote_retrieve_response_code( $rest_meta ) ) ? 'pass' : 'warn',
				is_wp_error( $rest_meta ) ? $rest_meta->get_error_message() : 'HTTP ' . wp_remote_retrieve_response_code( $rest_meta )
			);
		}

		// Plugins that commonly interfere.
		$risky   = array( 'wordfence/', 'sucuri-scanner/', 'better-wp-security/', 'solid-security/', 'all-in-one-wp-security-and-firewall/', 'disable-json-api/', 'disable-wp-rest-api/', 'wp-cerber/', 'ninjafirewall/', 'bulletproof-security/' );
		$found   = array();
		foreach ( (array) get_option( 'active_plugins', array() ) as $p ) {
			foreach ( $risky as $r ) {
				if ( 0 === strpos( $p, $r ) ) {
					$found[] = $p;
				}
			}
		}
		$out[] = self::check(
			'secplugins',
			'Security plugins',
			$found ? 'warn' : 'pass',
			$found ? implode( ', ', $found ) : 'None of the usual blockers found',
			'These can block REST calls or the Authorization header. If connections fail, allow /wp-json/ai-bridge/ in their settings.'
		);

		// Files and writes.
		$up      = wp_upload_dir();
		$bdir    = trailingslashit( $up['basedir'] ) . 'ai-bridge-backups';
		$ok_bdir = is_dir( $bdir ) ? is_writable( $bdir ) : is_writable( $up['basedir'] );
		$out[]   = self::check( 'backupdir', 'Backup folder writable', $ok_bdir ? 'pass' : 'fail', $bdir, 'File edits need a backup folder. Make wp-content/uploads writable.' );

		$mods  = defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS;
		$out[] = self::check( 'filemods', 'Plugin and file changes allowed', $mods ? 'warn' : 'pass', $mods ? 'DISALLOW_FILE_MODS is on' : 'Allowed', 'Installs, updates and file edits are blocked while DISALLOW_FILE_MODS is true in wp-config.php.' );

		// Switches.
		$sw = array();
		foreach ( array( 'AIB_READ_ONLY', 'AIB_DISABLE_FILES', 'AIB_DISABLE_PHP', 'AIB_DISABLE_ADMIN' ) as $c ) {
			if ( defined( $c ) && constant( $c ) ) {
				$sw[] = $c;
			}
		}
		$out[] = self::check( 'switches', 'wp-config switches', $sw ? 'warn' : 'pass', $sw ? 'On: ' . implode( ', ', $sw ) : 'None set', 'These turn abilities off for every token. Remove the line from wp-config.php to re-enable.' );
		$out[] = self::check( 'readmode', 'Read mode', AIB_MCP::read_only() ? 'warn' : 'pass', AIB_MCP::read_only() ? 'On: edits are blocked for every token' : 'Off', 'Turn it off on the AI Bridge page when you want AI tools to make changes.' );

		$pend  = AIB_Ghost::count_pending();
		$out[] = self::check( 'ghost', 'Ghost mode', ( AIB_Ghost::active() || $pend ) ? 'warn' : 'pass', ( AIB_Ghost::active() ? 'On' : 'Off' ) . ', ' . $pend . ' change(s) waiting for approval', 'In ghost mode AI changes do nothing until you approve them under AI Bridge > Pending changes.' );

		// Tokens and recent failures.
		$tokens = AIB_Tokens::all();
		$active = 0;
		$stale  = 0;
		foreach ( $tokens as $t ) {
			if ( ! empty( $t['revoked'] ) || ( ! empty( $t['expires'] ) && $t['expires'] < time() ) ) {
				$stale++;
			} else {
				$active++;
			}
		}
		$grants = count( AIB_OAuth::grants() );
		$out[]  = self::check( 'tokens', 'Tokens and apps', ( $active + $grants ) ? 'pass' : 'warn', $active . ' active token(s), ' . $stale . ' expired or revoked, ' . $grants . ' connected app(s)', 'Create a token on the AI Bridge page first.' );

		$fails = array_filter(
			AIB_Log::all(),
			function ( $r ) {
				return 'auth' === $r['ability'] && $r['time'] > time() - DAY_IN_SECONDS;
			}
		);
		$last  = $fails ? reset( $fails ) : null;
		$out[] = self::check(
			'authfails',
			'Failed sign-ins (24 hours)',
			count( $fails ) > 5 ? 'warn' : 'pass',
			count( $fails ) . ' failed' . ( $last ? ', latest: ' . $last['note'] : '' ),
			'Expired or revoked tokens show up here. A high number may mean someone is guessing tokens.'
		);

		return $out;
	}

	public static function report_text( $checks ) {
		$lines = array( 'AI Bridge ' . AIB_VERSION . ' on ' . home_url() );
		foreach ( $checks as $c ) {
			$lines[] = '[' . strtoupper( $c['status'] ) . '] ' . $c['label'] . ': ' . $c['detail'];
		}
		return implode( "\n", $lines );
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$ran = isset( $_GET['run'] ) && isset( $_GET['_wpnonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'aib_run_checks' );
		$url = wp_nonce_url( admin_url( 'admin.php?page=ai-bridge-troubleshoot&run=1' ), 'aib_run_checks' );
		?>
		<div class="wrap">
			<h1>AI Bridge: Troubleshoot</h1>
			<p>Runs connection checks from this server. Takes a few seconds because it calls the site's own endpoints.</p>
			<p><a class="button button-primary" href="<?php echo esc_url( $url ); ?>"><?php echo $ran ? 'Run again' : 'Run checks'; ?></a></p>
			<?php
			if ( $ran ) :
				$checks = self::run( true );
				$icons  = array( 'pass' => array( '&#10003;', '#00a32a' ), 'warn' => array( '!', '#dba617' ), 'fail' => array( '&#10005;', '#d63638' ) );
				$count  = array( 'pass' => 0, 'warn' => 0, 'fail' => 0 );
				foreach ( $checks as $c ) {
					$count[ $c['status'] ]++;
				}
				?>
				<p><strong><?php echo (int) $count['pass']; ?> passed, <?php echo (int) $count['warn']; ?> warnings, <?php echo (int) $count['fail']; ?> failed</strong></p>
				<table class="widefat striped" style="max-width:960px">
					<tbody>
					<?php foreach ( $checks as $c ) : ?>
						<tr>
							<td style="width:28px;font-weight:bold;color:<?php echo esc_attr( $icons[ $c['status'] ][1] ); ?>"><?php echo $icons[ $c['status'] ][0]; // phpcs:ignore WordPress.Security.EscapeOutput -- fixed entities. ?></td>
							<td>
								<strong><?php echo esc_html( $c['label'] ); ?></strong><br>
								<?php echo esc_html( $c['detail'] ); ?>
								<?php if ( 'pass' !== $c['status'] && $c['hint'] ) : ?>
									<br><em><?php echo esc_html( $c['hint'] ); ?></em>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<h3>Copy this report</h3>
				<textarea readonly rows="10" style="width:100%;max-width:960px;font-family:monospace" onclick="this.select()"><?php echo esc_textarea( self::report_text( $checks ) ); ?></textarea>
			<?php endif; ?>
		</div>
		<?php
	}
}
