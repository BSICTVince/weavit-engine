<?php
defined( 'ABSPATH' ) || exit;

class AIB_Admin {

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_aib_create', array( __CLASS__, 'handle_create' ) );
		add_action( 'admin_post_aib_revoke', array( __CLASS__, 'handle_revoke' ) );
		add_action( 'admin_post_aib_update', array( __CLASS__, 'handle_update' ) );
		add_action( 'admin_post_aib_delete', array( __CLASS__, 'handle_delete' ) );
		add_action( 'admin_post_aib_clear_log', array( __CLASS__, 'handle_clear_log' ) );
		add_action( 'admin_post_aib_oauth_revoke', array( __CLASS__, 'handle_oauth_revoke' ) );
		add_action( 'admin_post_aib_toggle_read_mode', array( __CLASS__, 'handle_toggle_read_mode' ) );
		add_action( 'admin_post_aib_save_settings', array( __CLASS__, 'handle_save_settings' ) );
	}

	public static function handle_oauth_revoke() {
		self::guard( 'aib_oauth_revoke' );
		AIB_OAuth::revoke_grant( isset( $_GET['id'] ) ? sanitize_text_field( wp_unslash( $_GET['id'] ) ) : '' );
		self::back();
	}

	public static function handle_save_settings() {
		self::guard( 'aib_save_settings' );
		$days = isset( $_POST['refresh_days'] ) ? max( 0, min( 3650, (int) $_POST['refresh_days'] ) ) : 0;
		update_option( 'aib_oauth_refresh_days', $days, false );
		self::back();
	}

	public static function menu() {
		// Built into Weavit Engine: the pages sit under Weavit > AI Bridge (a flyout) instead of their own menu.
		$parent = defined( 'WEAVIT_AIB_BUNDLED' ) ? 'weavit' : 'ai-bridge';
		if ( 'ai-bridge' === $parent ) {
			add_menu_page( 'AI Bridge', 'AI Bridge', 'manage_options', 'ai-bridge', array( __CLASS__, 'render' ), 'dashicons-superhero', 80 );
		}
		add_submenu_page( $parent, 'AI Bridge', 'ai-bridge' === $parent ? 'Tokens and apps' : 'AI Bridge', 'manage_options', 'ai-bridge', array( __CLASS__, 'render' ) );
		$n     = AIB_Ghost::count_pending();
		$badge = $n ? ' <span class="awaiting-mod">' . (int) $n . '</span>' : '';
		add_submenu_page( $parent, 'AI Bridge: Pending changes', 'Pending changes' . $badge, 'manage_options', 'ai-bridge-pending', array( 'AIB_Ghost', 'render' ) );
		add_submenu_page( $parent, 'AI Bridge: Context and skills', 'Context and skills', 'manage_options', 'ai-bridge-context', array( 'AIB_Skills', 'render' ) );
		add_submenu_page( $parent, 'AI Bridge: Troubleshoot', 'Troubleshoot', 'manage_options', 'ai-bridge-troubleshoot', array( 'AIB_Doctor', 'render' ) );
	}

	public static function handle_toggle_read_mode() {
		self::guard( 'aib_toggle_read_mode' );
		update_option( 'aib_read_mode', AIB_MCP::read_only() && ! ( defined( 'AIB_READ_ONLY' ) && AIB_READ_ONLY ) ? '0' : '1', false );
		self::back();
	}

	private static function back( $args = array() ) {
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php?page=ai-bridge' ) ) );
		exit;
	}

	private static function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( $action );
	}

	public static function handle_create() {
		self::guard( 'aib_create' );

		$label  = isset( $_POST['label'] ) ? sanitize_text_field( wp_unslash( $_POST['label'] ) ) : '';
		$scopes = isset( $_POST['scopes'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['scopes'] ) ) : array();
		$scopes = array_values( array_intersect( $scopes, array_keys( AIB_Abilities::groups() ) ) );
		$expiry = isset( $_POST['expiry'] ) ? sanitize_key( wp_unslash( $_POST['expiry'] ) ) : 'never';

		if ( '' === $label || empty( $scopes ) ) {
			self::back( array( 'aib_error' => 'missing' ) );
		}

		$map     = array( '30d' => 30 * DAY_IN_SECONDS, '90d' => 90 * DAY_IN_SECONDS, '1y' => 365 * DAY_IN_SECONDS );
		$expires = isset( $map[ $expiry ] ) ? time() + $map[ $expiry ] : 0;

		$res = AIB_Tokens::create( $label, get_current_user_id(), $scopes, $expires );
		set_transient( 'aib_new_token_' . get_current_user_id(), $res['token'], 5 * MINUTE_IN_SECONDS );
		self::back( array( 'aib_created' => 1 ) );
	}

	public static function handle_update() {
		self::guard( 'aib_update' );
		$id     = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';
		$label  = isset( $_POST['label'] ) ? sanitize_text_field( wp_unslash( $_POST['label'] ) ) : '';
		$scopes = isset( $_POST['scopes'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['scopes'] ) ) : array();
		$scopes = array_values( array_intersect( $scopes, array_keys( AIB_Abilities::groups() ) ) );
		$expiry = isset( $_POST['expiry'] ) ? sanitize_key( wp_unslash( $_POST['expiry'] ) ) : 'keep';

		if ( '' === $label || empty( $scopes ) ) {
			self::back( array( 'aib_error' => 'missing', 'edit_token' => $id ) );
		}
		$map     = array( '30d' => 30 * DAY_IN_SECONDS, '90d' => 90 * DAY_IN_SECONDS, '1y' => 365 * DAY_IN_SECONDS );
		$expires = null; // Keep current.
		if ( 'never' === $expiry ) {
			$expires = 0;
		} elseif ( isset( $map[ $expiry ] ) ) {
			$expires = time() + $map[ $expiry ];
		}
		AIB_Tokens::update( $id, $label, $scopes, $expires );
		self::back( array( 'aib_updated' => 1 ) );
	}

	public static function handle_revoke() {
		self::guard( 'aib_revoke' );
		AIB_Tokens::revoke( isset( $_GET['id'] ) ? sanitize_text_field( wp_unslash( $_GET['id'] ) ) : '' );
		self::back();
	}

	public static function handle_delete() {
		self::guard( 'aib_delete' );
		AIB_Tokens::delete( isset( $_GET['id'] ) ? sanitize_text_field( wp_unslash( $_GET['id'] ) ) : '' );
		self::back();
	}

	public static function handle_clear_log() {
		self::guard( 'aib_clear_log' );
		AIB_Log::clear();
		self::back();
	}

	private static function action_url( $action, $id = '' ) {
		$url = admin_url( 'admin-post.php?action=' . $action . ( $id ? '&id=' . rawurlencode( $id ) : '' ) );
		return wp_nonce_url( $url, $action );
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$endpoint = AIB_MCP::endpoint_url();
		$new      = get_transient( 'aib_new_token_' . get_current_user_id() );
		if ( $new ) {
			delete_transient( 'aib_new_token_' . get_current_user_id() );
		}
		$tokens = AIB_Tokens::all();
		$groups = AIB_Abilities::groups();
		?>
		<div class="wrap">
			<h1>AI Bridge</h1>

			<?php
			$forced  = defined( 'AIB_READ_ONLY' ) && AIB_READ_ONLY;
			$ro      = AIB_MCP::read_only();
			?>
			<div class="notice <?php echo $ro ? 'notice-warning' : 'notice-info'; ?> inline" style="padding:10px 14px;display:flex;align-items:center;gap:16px">
				<div style="flex:1">
					<strong>Read mode is <?php echo $ro ? 'ON' : 'off'; ?>.</strong>
					<?php if ( $forced ) : ?>
						It is forced on by AIB_READ_ONLY in wp-config.php.
					<?php elseif ( $ro ) : ?>
						Every token and connected app can only read. Edits, files, PHP and admin tasks are blocked.
					<?php else : ?>
						Turn it on to make every token and connected app read-only at once, whatever permissions they have.
					<?php endif; ?>
				</div>
				<?php if ( ! $forced ) : ?>
					<a class="button <?php echo $ro ? '' : 'button-primary'; ?>" href="<?php echo esc_url( self::action_url( 'aib_toggle_read_mode' ) ); ?>"><?php echo $ro ? 'Turn off' : 'Turn on'; ?></a>
				<?php endif; ?>
			</div>

			<?php
			$gforced = defined( 'AIB_GHOST' ) && AIB_GHOST;
			$ghost   = AIB_Ghost::active();
			$pend    = AIB_Ghost::count_pending();
			?>
			<div class="notice <?php echo $ghost ? 'notice-warning' : 'notice-info'; ?> inline" style="padding:10px 14px;display:flex;align-items:center;gap:16px">
				<div style="flex:1">
					<strong>Ghost mode is <?php echo $ghost ? 'ON' : 'off'; ?>.</strong>
					<?php if ( $ghost ) : ?>
						Changes from AI tools are saved for your approval instead of going live.
						<?php if ( $pend ) : ?>
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=ai-bridge-pending' ) ); ?>"><?php echo (int) $pend; ?> waiting for review</a>.
						<?php endif; ?>
					<?php else : ?>
						Turn it on to review every AI change before it is applied.
					<?php endif; ?>
				</div>
				<?php if ( ! $gforced ) : ?>
					<a class="button <?php echo $ghost ? '' : 'button-primary'; ?>" href="<?php echo esc_url( AIB_Ghost::action_url( 'aib_ghost_toggle' ) ); ?>"><?php echo $ghost ? 'Turn off' : 'Turn on'; ?></a>
				<?php endif; ?>
			</div>

			<?php if ( ! empty( $_GET['aib_updated'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p>Token updated.</p></div>
			<?php endif; ?>

			<?php if ( ! empty( $_GET['aib_error'] ) ) : ?>
				<div class="notice notice-error"><p>Enter a name and pick at least one permission.</p></div>
			<?php endif; ?>

			<?php if ( $new ) : ?>
				<div class="notice notice-success" style="padding:12px 16px">
					<h2 style="margin-top:0">Token created: now connect your apps</h2>
					<p><strong>Step 1. Copy your token now. It won't be shown again.</strong> Keep it private and never paste it into a chat.</p>
					<p><input type="text" readonly value="<?php echo esc_attr( $new ); ?>" style="width:100%;max-width:560px;font-family:monospace" onclick="this.select()"></p>
					<?php self::guide( $new, true ); ?>
				</div>
			<?php else : ?>
				<details style="margin:12px 0">
					<summary><strong>How to connect your apps</strong></summary>
					<div style="padding:8px 0">
						<p>Create a token below. These steps then appear again with your token already filled in, so there is nothing to edit. The version here uses a placeholder.</p>
						<?php self::guide( 'PASTE_YOUR_TOKEN_HERE', false ); ?>
					</div>
				</details>
			<?php endif; ?>

			<h2>Endpoint</h2>
			<p><code><?php echo esc_html( $endpoint ); ?></code></p>
			<?php if ( ! is_ssl() ) : ?>
				<div class="notice notice-warning inline"><p>This site isn't using HTTPS. Tokens would travel unencrypted, so only use this on a local or staging site.</p></div>
			<?php endif; ?>

			<h2>Create a token</h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="aib_create">
				<?php wp_nonce_field( 'aib_create' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th><label for="aib-label">Name</label></th>
						<td><input id="aib-label" name="label" type="text" class="regular-text" placeholder="Claude Code on my PC" required></td>
					</tr>
					<tr>
						<th>Permissions</th>
						<td>
							<?php foreach ( $groups as $key => $desc ) : ?>
								<label style="display:block;margin-bottom:4px">
									<input type="checkbox" name="scopes[]" value="<?php echo esc_attr( $key ); ?>" <?php checked( 'read' === $key ); ?>>
									<?php echo esc_html( $desc ); ?>
								</label>
							<?php endforeach; ?>
							<p class="description">The token acts as your user, so it can never do more than your account can. File and PHP permissions are high risk: use them on staging first, and give them a short expiry. To switch them off site-wide, add <code>define( 'AIB_DISABLE_PHP', true );</code>, <code>define( 'AIB_DISABLE_FILES', true );</code> or <code>define( 'AIB_DISABLE_ADMIN', true );</code> to wp-config.php.</p>
						</td>
					</tr>
					<tr>
						<th><label for="aib-expiry">Expires</label></th>
						<td>
							<select id="aib-expiry" name="expiry">
								<option value="never">Never</option>
								<option value="30d">In 30 days</option>
								<option value="90d">In 90 days</option>
								<option value="1y">In 1 year</option>
							</select>
						</td>
					</tr>
				</table>
				<?php submit_button( 'Create token' ); ?>
			</form>

			<?php
			$edit_id = isset( $_GET['edit_token'] ) ? sanitize_text_field( wp_unslash( $_GET['edit_token'] ) ) : '';
			if ( $edit_id && isset( $tokens[ $edit_id ] ) ) :
				$et = $tokens[ $edit_id ];
				?>
				<div id="aib-edit" class="card" style="max-width:720px;margin-bottom:16px">
					<h2 style="margin-top:0">Edit token: <?php echo esc_html( $et['label'] ); ?></h2>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="aib_update">
						<input type="hidden" name="id" value="<?php echo esc_attr( $edit_id ); ?>">
						<?php wp_nonce_field( 'aib_update' ); ?>
						<p><label>Name <input name="label" type="text" class="regular-text" value="<?php echo esc_attr( $et['label'] ); ?>" required></label></p>
						<p><strong>Permissions</strong></p>
						<?php foreach ( $groups as $key => $desc ) : ?>
							<label style="display:block;margin-bottom:4px">
								<input type="checkbox" name="scopes[]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, $et['abilities'], true ) ); ?>>
								<?php echo esc_html( $desc ); ?>
							</label>
						<?php endforeach; ?>
						<p><label>Expires
							<select name="expiry">
								<option value="keep">Keep current (<?php echo $et['expires'] ? esc_html( wp_date( 'Y-m-d', $et['expires'] ) ) : 'never'; ?>)</option>
								<option value="never">Never</option>
								<option value="30d">30 days from now</option>
								<option value="90d">90 days from now</option>
								<option value="1y">1 year from now</option>
							</select></label></p>
						<p class="description">Changes apply right away. The token string itself stays the same, so your apps don't need updating.</p>
						<?php submit_button( 'Save changes', 'primary', 'submit', false ); ?>
						<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=ai-bridge' ) ); ?>">Cancel</a>
					</form>
				</div>
			<?php endif; ?>

			<h2>Tokens</h2>
			<table class="widefat striped">
				<thead><tr><th>Name</th><th>Token</th><th>Permissions</th><th>Expires</th><th>Last used</th><th></th></tr></thead>
				<tbody>
				<?php if ( empty( $tokens ) ) : ?>
					<tr><td colspan="6">No tokens yet.</td></tr>
				<?php endif; ?>
				<?php foreach ( $tokens as $t ) : ?>
					<?php
					$expired = ! empty( $t['expires'] ) && $t['expires'] < time();
					$status  = ! empty( $t['revoked'] ) ? 'Revoked' : ( $expired ? 'Expired' : '' );
					?>
					<tr>
						<td><?php echo esc_html( $t['label'] ); ?> <?php echo $status ? '<em>(' . esc_html( $status ) . ')</em>' : ''; ?></td>
						<td><code><?php echo esc_html( $t['hint'] ); ?></code></td>
						<td><?php echo esc_html( implode( ', ', $t['abilities'] ) ); ?></td>
						<td><?php echo $t['expires'] ? esc_html( wp_date( 'Y-m-d', $t['expires'] ) ) : 'Never'; ?></td>
						<td><?php echo $t['last_used'] ? esc_html( human_time_diff( $t['last_used'] ) . ' ago' . ( $t['last_ip'] ? ' from ' . $t['last_ip'] : '' ) ) : 'Never'; ?></td>
						<td>
							<?php if ( empty( $t['revoked'] ) ) : ?>
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=ai-bridge&edit_token=' . rawurlencode( $t['id'] ) . '#aib-edit' ) ); ?>">Edit</a> |
									<a href="<?php echo esc_url( self::action_url( 'aib_revoke', $t['id'] ) ); ?>">Revoke</a> |
							<?php endif; ?>
							<a href="<?php echo esc_url( self::action_url( 'aib_delete', $t['id'] ) ); ?>" onclick="return confirm('Delete this token?')">Delete</a>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>

			<h2>Connect ChatGPT or Claude web (OAuth)</h2>
			<p>In the app, add a custom connector with the URL <code><?php echo esc_html( $endpoint ); ?></code> and leave the token blank. The app opens a page on this site where you sign in and choose what it may do. Your site must be public and use HTTPS.</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="aib_save_settings">
				<?php wp_nonce_field( 'aib_save_settings' ); ?>
				<label>Disconnect apps that go unused for
					<input type="number" name="refresh_days" min="0" max="3650" value="<?php echo esc_attr( AIB_OAuth::refresh_days() ); ?>" style="width:80px"> days
				</label>
				<span class="description">0 means never. Apps refresh their access automatically.</span>
				<?php submit_button( 'Save', 'secondary', 'submit', false ); ?>
			</form>
			<h3>Connected apps</h3>
			<table class="widefat striped">
				<thead><tr><th>App</th><th>Permissions</th><th>Connected</th><th>Last used</th><th></th></tr></thead>
				<tbody>
				<?php $grants = AIB_OAuth::grants(); ?>
				<?php if ( empty( $grants ) ) : ?>
					<tr><td colspan="5">No connected apps.</td></tr>
				<?php endif; ?>
				<?php foreach ( $grants as $g ) : ?>
					<?php $owner = get_userdata( $g['user_id'] ); ?>
					<tr>
						<td><?php echo esc_html( $g['client_name'] ); ?><br><small>as <?php echo esc_html( $owner ? $owner->user_login : 'unknown' ); ?></small></td>
						<td><?php echo esc_html( implode( ', ', $g['scopes'] ) ); ?></td>
						<td><?php echo esc_html( wp_date( 'Y-m-d', $g['created'] ) ); ?></td>
						<td><?php echo $g['last_used'] ? esc_html( human_time_diff( $g['last_used'] ) . ' ago' ) : 'Never'; ?></td>
						<td><a href="<?php echo esc_url( self::action_url( 'aib_oauth_revoke', $g['id'] ) ); ?>" onclick="return confirm('Disconnect this app?')">Disconnect</a></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>

			<h2>Activity <a class="page-title-action" href="<?php echo esc_url( self::action_url( 'aib_clear_log' ) ); ?>">Clear</a></h2>
			<table class="widefat striped">
				<thead><tr><th>Time</th><th>Token</th><th>Action</th><th>Result</th><th>IP</th></tr></thead>
				<tbody>
				<?php $log = array_slice( AIB_Log::all(), 0, 50 ); ?>
				<?php if ( empty( $log ) ) : ?>
					<tr><td colspan="5">No activity yet.</td></tr>
				<?php endif; ?>
				<?php foreach ( $log as $row ) : ?>
					<tr>
						<td><?php echo esc_html( wp_date( 'Y-m-d H:i:s', $row['time'] ) ); ?></td>
						<td><?php echo esc_html( $row['token'] ); ?></td>
						<td><?php echo esc_html( $row['ability'] ); ?></td>
						<td><?php echo $row['ok'] ? 'OK' : '<strong>Failed</strong>'; ?> <?php echo esc_html( $row['note'] ); ?></td>
						<td><?php echo esc_html( $row['ip'] ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/** Connection wizard: choose an AI tool, choose a method, see the exact steps. */
	private static function guide( $token, $real ) {
		$endpoint = AIB_MCP::endpoint_url();
		$host     = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$slug     = trim( preg_replace( '/[^a-z0-9]+/', '-', $host ), '-' );
		$name     = 'wp-' . $slug;
		$var      = 'AIB_TOKEN_' . strtoupper( str_replace( '-', '_', $slug ) );
		$prompt   = 'Use ' . $name . ' to list my blog posts.';

		$pre = function ( $t ) {
			return '<pre style="background:#f6f7f7;padding:8px;overflow:auto;margin:6px 0;white-space:pre-wrap;word-break:break-all">' . esc_html( $t ) . '</pre>';
		};
		$json = function ( $a ) {
			return wp_json_encode( $a, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		};

		$win     = '[Environment]::SetEnvironmentVariable("' . $var . '", "' . $token . '", "User")';
		$nix     = 'export ' . $var . '="' . $token . '"';
		$setvar  = '<li>Save the token on your computer. In <strong>PowerShell</strong> (Windows):' . $pre( $win )
			. '<em>macOS or Linux (add to ~/.zshrc or ~/.bashrc):</em>' . $pre( $nix )
			. ( $real ? '' : '<em>Replace PASTE_YOUR_TOKEN_HERE with your real token and keep the quotes.</em>' ) . '</li>';
		$restart = '<li><strong>Quit and reopen</strong> the app completely. Apps only read the saved token when they start.</li>';
		$test    = '<li>In a new chat, type:' . $pre( $prompt ) . '</li>';

		$oauth = function ( $where ) use ( $pre, $endpoint, $prompt ) {
			return '<ol><li>' . $where . '</li>'
				. '<li>Use this address and leave any sign-in or key fields empty:' . $pre( $endpoint ) . '</li>'
				. '<li>The app opens a page on this site. Sign in as an administrator, choose what it may do, then click <strong>Allow</strong>. The site must be public and use HTTPS.</li>'
				. '<li>In a new chat, type:' . $pre( $prompt ) . '</li></ol>';
		};

		$add_cc = 'claude mcp add --transport http --scope user ' . $name . ' ' . $endpoint . " --header 'Authorization: Bearer \${" . $var . "}'";
		$toml   = '[mcp_servers.' . $name . "]\nurl = \"" . $endpoint . "\"\nbearer_token_env_var = \"" . $var . '"';

		$cursor   = $json( array( 'mcpServers' => array( $name => array( 'url' => $endpoint, 'headers' => array( 'Authorization' => 'Bearer ${env:' . $var . '}' ) ) ) ) );
		$windsurf = $json( array( 'mcpServers' => array( $name => array( 'serverUrl' => $endpoint, 'headers' => array( 'Authorization' => 'Bearer ${env:' . $var . '}' ) ) ) ) );
		$vscode   = $json(
			array(
				'inputs'  => array( array( 'type' => 'promptString', 'id' => 'aib-token', 'description' => 'AI Bridge token for ' . $host, 'password' => true ) ),
				'servers' => array( $name => array( 'type' => 'http', 'url' => $endpoint, 'headers' => array( 'Authorization' => 'Bearer ${input:aib-token}' ) ) ),
			)
		);
		$gemini   = $json( array( 'mcpServers' => array( $name => array( 'httpUrl' => $endpoint, 'headers' => array( 'Authorization' => 'Bearer $' . $var ) ) ) ) );
		$desktop  = $json( array( 'mcpServers' => array( $name => array( 'command' => 'npx', 'args' => array( '-y', 'mcp-remote', $endpoint, '--header', 'Authorization:${AUTH}' ), 'env' => array( 'AUTH' => 'Bearer ' . $token ) ) ) ) );
		$generic  = $json( array( 'url' => $endpoint, 'headers' => array( 'Authorization' => 'Bearer ' . $token ) ) );

		$tools = array(
			'claude-code'    => array(
				'label'       => 'Claude Code',
				'recommended' => 'token',
				'methods'     => array(
					'token' => '<ol>' . $setvar . '<li>Register the site, once:' . $pre( $add_cc ) . '</li>' . $restart . $test . '</ol>',
					'oauth' => '<ol><li>Register the site without a token:' . $pre( 'claude mcp add --transport http --scope user ' . $name . ' ' . $endpoint ) . '</li>'
						. '<li>Open Claude Code and type <code>/mcp</code>, choose <strong>' . esc_html( $name ) . '</strong>, then <strong>Authenticate</strong>. A page on this site opens: sign in, choose permissions, click <strong>Allow</strong>.</li>' . $test . '</ol>',
				),
			),
			'claude-desktop' => array(
				'label'       => 'Claude Desktop',
				'recommended' => 'oauth',
				'methods'     => array(
					'oauth' => $oauth( 'Open <em>Settings, Connectors, Add custom connector</em>.' ),
					'token' => '<ol><li>Install <a href="https://nodejs.org" target="_blank" rel="noopener">Node.js</a> if you do not have it.</li>'
						. '<li>Open <em>Settings, Developer, Edit Config</em> and merge this into <code>claude_desktop_config.json</code>. The token is stored in that file:' . $pre( $desktop ) . '</li>' . $restart . $test . '</ol>',
				),
			),
			'claude-web'     => array(
				'label'       => 'Claude.ai (web)',
				'recommended' => 'oauth',
				'methods'     => array( 'oauth' => $oauth( 'On claude.ai open <em>Settings, Connectors, Add custom connector</em>.' ) ),
			),
			'codex-desktop'  => array(
				'label'       => 'Codex in ChatGPT Desktop',
				'recommended' => 'token',
				'methods'     => array(
					'token' => '<ol>' . $setvar . '<li>Add this to <code>~/.codex/config.toml</code> (Windows: <code>C:\Users\YOUR-NAME\.codex\config.toml</code>):' . $pre( $toml ) . '</li>' . $restart . $test . '</ol>',
				),
			),
			'codex-cli'      => array(
				'label'       => 'Codex CLI',
				'recommended' => 'token',
				'methods'     => array(
					'token' => '<ol>' . $setvar . '<li>Add this to <code>~/.codex/config.toml</code> (Windows: <code>C:\Users\YOUR-NAME\.codex\config.toml</code>):' . $pre( $toml ) . '</li>' . $restart
						. '<li>Type <code>/mcp</code> in Codex to confirm <strong>' . esc_html( $name ) . '</strong> is listed.</li>' . $test . '</ol>',
				),
			),
			'chatgpt-web'    => array(
				'label'       => 'ChatGPT.com (web)',
				'recommended' => 'oauth',
				'methods'     => array( 'oauth' => $oauth( 'On chatgpt.com open <em>Settings, Connectors, Advanced, turn on Developer mode</em>, then create a connector. This needs a paid plan.' ) ),
			),
			'cursor'         => array(
				'label'       => 'Cursor',
				'recommended' => 'token',
				'methods'     => array(
					'token' => '<ol>' . $setvar . '<li>Add this to <code>~/.cursor/mcp.json</code> (Windows: <code>C:\Users\YOUR-NAME\.cursor\mcp.json</code>):' . $pre( $cursor ) . '</li>' . $restart . $test . '</ol>',
				),
			),
			'windsurf'       => array(
				'label'       => 'Windsurf',
				'recommended' => 'token',
				'methods'     => array(
					'token' => '<ol>' . $setvar . '<li>Add this to <code>~/.codeium/windsurf/mcp_config.json</code>:' . $pre( $windsurf ) . '</li>' . $restart . $test . '</ol>',
				),
			),
			'vscode'         => array(
				'label'       => 'VS Code (GitHub Copilot)',
				'recommended' => 'token',
				'methods'     => array(
					'token' => '<ol><li>In VS Code, open the Command Palette and run <em>MCP: Open User Configuration</em>. Add this. VS Code asks for the token the first time and stores it for you:' . $pre( $vscode ) . '</li>'
						. '<li>Open Copilot Chat in <strong>Agent</strong> mode and type:' . $pre( $prompt ) . '</li></ol>',
				),
			),
			'gemini-cli'     => array(
				'label'       => 'Gemini CLI',
				'recommended' => 'token',
				'methods'     => array(
					'token' => '<ol>' . $setvar . '<li>Add this to <code>~/.gemini/settings.json</code>:' . $pre( $gemini ) . '</li>' . $restart . $test . '</ol>',
				),
			),
			'other'          => array(
				'label'       => 'Other tool',
				'recommended' => 'oauth',
				'methods'     => array(
					'oauth' => $oauth( 'Find the tool\'s setting for adding a remote or HTTP MCP server (also called a connector).' ),
					'token' => '<ol><li>Find the tool\'s setting for adding a remote or HTTP MCP server.</li><li>Give it the address and send this header with every request. The exact file layout differs per tool, so check its MCP documentation:' . $pre( $generic ) . '</li>' . $test . '</ol>',
				),
			),
		);

		$data = array(
			'first'   => 'claude-code',
			'tools'   => $tools,
			'methods' => array(
				'token' => array( 'title' => 'Access token', 'desc' => 'Save a token on your computer. Works without a browser.' ),
				'oauth' => array( 'title' => 'OAuth', 'desc' => 'Sign in through the browser. No token to copy.' ),
			),
		);
		?>
		<div id="aib-wiz"></div>
		<script>
		window.AIB_WIZ = <?php echo wp_json_encode( $data ); // phpcs:ignore WordPress.Security.EscapeOutput -- server-built, escaped above. ?>;
		(function () {
			var D = window.AIB_WIZ, root = document.getElementById('aib-wiz');
			if (!D || !root) { return; }
			var tool = null;
			root.innerHTML = '<h3>1. Choose your AI tool</h3><div id="aib-chips"></div>'
				+ '<div id="aib-m" style="display:none"><h3>2. Choose how to connect</h3><div id="aib-methods"></div></div>'
				+ '<div id="aib-s" style="display:none"><h3>3. Connect your AI tool</h3><div id="aib-steps"></div></div>';
			function el(t, x) { var e = document.createElement(t); if (x !== undefined) { e.textContent = x; } return e; }
			var chips = document.getElementById('aib-chips');
			Object.keys(D.tools).forEach(function (k) {
				var b = el('button', D.tools[k].label);
				b.type = 'button'; b.className = 'button'; b.setAttribute('data-k', k); b.style.margin = '0 6px 6px 0';
				b.onclick = function () { pick(k); };
				chips.appendChild(b);
			});
			function pick(k) {
				tool = k;
				[].forEach.call(chips.children, function (c) { c.className = 'button' + (c.getAttribute('data-k') === k ? ' button-primary' : ''); });
				var T = D.tools[k], box = document.getElementById('aib-methods');
				box.innerHTML = '';
				Object.keys(T.methods).forEach(function (m) {
					var card = document.createElement('button');
					card.type = 'button'; card.className = 'button'; card.setAttribute('data-m', m);
					card.style.cssText = 'display:inline-block;text-align:left;height:auto;min-height:0;line-height:1.35;padding:5px 10px;margin:0 6px 6px 0;max-width:260px;white-space:normal;vertical-align:top;font-size:13px';
					card.appendChild(el('strong', D.methods[m].title + (m === T.recommended ? ' (recommended)' : '')));
					card.appendChild(document.createElement('br'));
					var d = el('span', D.methods[m].desc);
					d.style.cssText = 'font-size:11px;opacity:.85;line-height:1.3';
					card.appendChild(d);
					card.onclick = function () { show(m); };
					box.appendChild(card);
				});
				document.getElementById('aib-m').style.display = 'block';
				show(T.recommended);
			}
			function show(m) {
				[].forEach.call(document.getElementById('aib-methods').children, function (c) { c.className = 'button' + (c.getAttribute('data-m') === m ? ' button-primary' : ''); });
				document.getElementById('aib-steps').innerHTML = D.tools[tool].methods[m];
				document.getElementById('aib-s').style.display = 'block';
			}
			pick(D.first);
		})();
		</script>
		<p>Not working? Open <a href="<?php echo esc_url( admin_url( 'admin.php?page=ai-bridge-troubleshoot' ) ); ?>">Troubleshoot</a> and click Run checks.</p>
		<p class="description">Safety: this token can do everything you ticked. Use <strong>Edit</strong> in the Tokens table to limit it, and turn on <strong>Ghost mode</strong> to approve each change before it goes live.</p>
		<?php
	}

}
