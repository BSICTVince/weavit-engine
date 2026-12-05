<?php
defined( 'ABSPATH' ) || exit;

/**
 * Ghost mode: changes requested by AI clients are saved as proposals instead of
 * being applied. An administrator reviews each one and approves or rejects it.
 */
class AIB_Ghost {
	const OPTION = 'aib_ghost_queue';
	const MAX    = 150;

	/** Abilities that run immediately even in ghost mode. */
	private static function passthrough() {
		return array( 'cache-flush' );
	}

	public static function active() {
		return ( defined( 'AIB_GHOST' ) && AIB_GHOST ) || '1' === get_option( 'aib_ghost_mode', '0' );
	}

	public static function should_queue( $name, $ability ) {
		return self::active() && 'read' !== $ability['group'] && ! in_array( $name, self::passthrough(), true );
	}

	/* ---------- storage ---------- */

	private static function load() {
		$q = get_option( self::OPTION, array() );
		return is_array( $q ) ? $q : array();
	}

	private static function save( $q ) {
		// Keep every pending item; trim only the oldest decided ones.
		if ( count( $q ) > self::MAX ) {
			foreach ( array_keys( $q ) as $id ) {
				if ( count( $q ) <= self::MAX ) {
					break;
				}
				if ( 'pending' !== $q[ $id ]['status'] ) {
					unset( $q[ $id ] );
				}
			}
		}
		update_option( self::OPTION, $q, false );
	}

	public static function all() {
		return self::load();
	}

	public static function count_pending() {
		$n = 0;
		foreach ( self::load() as $i ) {
			if ( 'pending' === $i['status'] ) {
				$n++;
			}
		}
		return $n;
	}

	/* ---------- queueing ---------- */

	private static function base_hash( $name, $args ) {
		if ( 'update-content' === $name && ! empty( $args['id'] ) ) {
			$p = get_post( (int) $args['id'] );
			return $p ? md5( $p->post_title . "\n" . $p->post_content . "\n" . $p->post_excerpt . "\n" . $p->post_status ) : '';
		}
		if ( in_array( $name, array( 'write-file', 'edit-file' ), true ) && ! empty( $args['path'] ) ) {
			$cur = AIB_Abilities::peek_file( $args['path'] );
			return null === $cur ? '' : md5( $cur );
		}
		return '';
	}

	/**
	 * @return string|WP_Error The queue item ID.
	 */
	public static function queue( $token, $name, $args ) {
		if ( strlen( wp_json_encode( $args ) ) > 600 * 1024 ) {
			return new WP_Error( 'aib_too_big', 'That change is too large to queue (over 600 KB).' );
		}
		$pending = self::count_pending();
		if ( $pending >= 50 ) {
			return new WP_Error( 'aib_queue_full', 'There are already 50 changes waiting for approval. Ask the site owner to review them.' );
		}
		$id     = wp_generate_password( 10, false, false );
		$q      = self::load();
		$q[ $id ] = array(
			'id'       => $id,
			'time'     => time(),
			'token'    => $token['label'],
			'user_id'  => (int) $token['user_id'],
			'ability'  => $name,
			'args'     => $args,
			'base'     => self::base_hash( $name, $args ),
			'status'   => 'pending',
			'result'   => '',
			'decided'  => 0,
		);
		self::save( $q );
		return $id;
	}

	/* ---------- decisions ---------- */

	public static function approve( $id ) {
		$q = self::load();
		if ( ! isset( $q[ $id ] ) || 'pending' !== $q[ $id ]['status'] ) {
			return new WP_Error( 'aib_not_found', 'That change is no longer pending.' );
		}
		$item      = $q[ $id ];
		$abilities = AIB_Abilities::all();
		if ( ! isset( $abilities[ $item['ability'] ] ) ) {
			return new WP_Error( 'aib_unknown', 'Unknown ability.' );
		}

		// Run as the token owner so capability checks match what the AI was allowed to do.
		$admin = get_current_user_id();
		wp_set_current_user( $item['user_id'] );
		try {
			$res = call_user_func( $abilities[ $item['ability'] ]['callback'], $item['args'] );
		} catch ( Throwable $e ) {
			$res = new WP_Error( 'aib_exception', $e->getMessage() );
		}
		wp_set_current_user( $admin );

		$q = self::load();
		if ( is_wp_error( $res ) ) {
			$q[ $id ]['status'] = 'failed';
			$q[ $id ]['result'] = $res->get_error_message();
		} else {
			$q[ $id ]['status'] = 'approved';
			$q[ $id ]['result'] = wp_json_encode( $res, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		}
		$q[ $id ]['decided'] = time();
		$q[ $id ]['args']    = self::shrink( $q[ $id ]['args'] );
		self::save( $q );
		AIB_Log::add( $item['token'], 'approve:' . $item['ability'], 'approved' === $q[ $id ]['status'], $q[ $id ]['result'] );
		return $res;
	}

	public static function reject( $id ) {
		$q = self::load();
		if ( isset( $q[ $id ] ) && 'pending' === $q[ $id ]['status'] ) {
			$q[ $id ]['status']  = 'rejected';
			$q[ $id ]['decided'] = time();
			$q[ $id ]['args']    = self::shrink( $q[ $id ]['args'] );
			self::save( $q );
		}
	}

	/** Decided items keep only a short copy of long text to keep the option small. */
	private static function shrink( $args ) {
		foreach ( (array) $args as $k => $v ) {
			if ( is_string( $v ) && strlen( $v ) > 2000 ) {
				$args[ $k ] = mb_substr( $v, 0, 2000 ) . '… [truncated]';
			}
		}
		return $args;
	}

	/* ---------- admin ---------- */

	public static function init() {
		add_action( 'admin_post_aib_ghost_toggle', array( __CLASS__, 'h_toggle' ) );
		add_action( 'admin_post_aib_ghost_approve', array( __CLASS__, 'h_approve' ) );
		add_action( 'admin_post_aib_ghost_reject', array( __CLASS__, 'h_reject' ) );
		add_action( 'admin_post_aib_ghost_reject_all', array( __CLASS__, 'h_reject_all' ) );
	}

	private static function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( $action );
	}

	private static function back( $args = array() ) {
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php?page=ai-bridge-pending' ) ) );
		exit;
	}

	public static function action_url( $action, $id = '' ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . $action . ( $id ? '&id=' . rawurlencode( $id ) : '' ) ), $action );
	}

	public static function h_toggle() {
		self::guard( 'aib_ghost_toggle' );
		$forced = defined( 'AIB_GHOST' ) && AIB_GHOST;
		if ( ! $forced ) {
			update_option( 'aib_ghost_mode', self::active() ? '0' : '1', false );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=ai-bridge' ) );
		exit;
	}

	public static function h_approve() {
		self::guard( 'aib_ghost_approve' );
		$id  = isset( $_GET['id'] ) ? sanitize_text_field( wp_unslash( $_GET['id'] ) ) : '';
		$res = self::approve( $id );
		self::back( array( 'aib_msg' => is_wp_error( $res ) ? 'failed' : 'approved', 'aib_id' => $id ) );
	}

	public static function h_reject() {
		self::guard( 'aib_ghost_reject' );
		self::reject( isset( $_GET['id'] ) ? sanitize_text_field( wp_unslash( $_GET['id'] ) ) : '' );
		self::back( array( 'aib_msg' => 'rejected' ) );
	}

	public static function h_reject_all() {
		self::guard( 'aib_ghost_reject_all' );
		foreach ( self::load() as $id => $i ) {
			self::reject( $id );
		}
		self::back( array( 'aib_msg' => 'rejected' ) );
	}

	private static function summary( $i ) {
		$a = $i['args'];
		switch ( $i['ability'] ) {
			case 'create-content':
				return 'Create ' . ( isset( $a['post_type'] ) ? $a['post_type'] : 'page' ) . ': ' . ( isset( $a['title'] ) ? $a['title'] : '' );
			case 'update-content':
				$p = isset( $a['id'] ) ? get_post( (int) $a['id'] ) : null;
				return 'Update #' . ( isset( $a['id'] ) ? (int) $a['id'] : '?' ) . ( $p ? ' "' . $p->post_title . '"' : '' );
			case 'write-file':
			case 'edit-file':
				return ( 'write-file' === $i['ability'] ? 'Write ' : 'Edit ' ) . ( isset( $a['path'] ) ? $a['path'] : '' );
			case 'run-php':
				return 'Run PHP code';
			case 'search-replace':
				return 'Search-replace: "' . ( isset( $a['search'] ) ? $a['search'] : '' ) . '" to "' . ( isset( $a['replace'] ) ? $a['replace'] : '' ) . '"';
			case 'set-blocks':
			case 'set-elementor':
				return ( 'set-blocks' === $i['ability'] ? 'Rebuild blocks of #' : 'Rebuild Elementor layout of #' ) . ( isset( $a['id'] ) ? (int) $a['id'] : '?' );
			case 'upload-media':
				return 'Upload media: ' . ( ! empty( $a['url'] ) ? $a['url'] : ( isset( $a['filename'] ) ? $a['filename'] : '' ) );
		}
		foreach ( array( 'plugin', 'slug', 'theme', 'name', 'backup' ) as $k ) {
			if ( isset( $a[ $k ] ) && is_string( $a[ $k ] ) ) {
				return $i['ability'] . ': ' . $a[ $k ];
			}
		}
		return $i['ability'];
	}

	private static function diff( $old, $new ) {
		$old  = mb_substr( (string) $old, 0, 50000 );
		$new  = mb_substr( (string) $new, 0, 50000 );
		$html = wp_text_diff( $old, $new );
		return $html ? $html : '<em>No difference.</em>';
	}

	private static function pre( $text ) {
		return '<pre style="max-height:260px;overflow:auto;background:#f6f7f7;padding:8px;white-space:pre-wrap">' . esc_html( mb_substr( (string) $text, 0, 20000 ) ) . '</pre>';
	}

	private static function preview( $i ) {
		$a    = $i['args'];
		$html = '';
		switch ( $i['ability'] ) {
			case 'update-content':
				$p = isset( $a['id'] ) ? get_post( (int) $a['id'] ) : null;
				if ( ! $p ) {
					return '<em>Post not found.</em>';
				}
				$map = array( 'title' => 'post_title', 'content' => 'post_content', 'excerpt' => 'post_excerpt', 'status' => 'post_status' );
				foreach ( $map as $arg => $col ) {
					if ( isset( $a[ $arg ] ) ) {
						$html .= '<h4 style="margin:10px 0 4px">' . esc_html( ucfirst( $arg ) ) . '</h4>' . self::diff( $p->$col, $a[ $arg ] );
					}
				}
				return $html;
			case 'create-content':
				foreach ( array( 'title', 'post_type', 'status', 'excerpt' ) as $k ) {
					if ( isset( $a[ $k ] ) ) {
						$html .= '<div><strong>' . esc_html( $k ) . ':</strong> ' . esc_html( $a[ $k ] ) . '</div>';
					}
				}
				return $html . ( isset( $a['content'] ) ? self::pre( $a['content'] ) : '' );
			case 'write-file':
				$cur = isset( $a['path'] ) ? AIB_Abilities::peek_file( $a['path'] ) : null;
				if ( null === $cur ) {
					return '<div><em>New file.</em></div>' . self::pre( isset( $a['content'] ) ? $a['content'] : '' );
				}
				return self::diff( $cur, isset( $a['content'] ) ? $a['content'] : '' );
			case 'edit-file':
				$cur = isset( $a['path'] ) ? AIB_Abilities::peek_file( $a['path'] ) : null;
				if ( null !== $cur && isset( $a['find'], $a['replace'] ) ) {
					$new = empty( $a['replace_all'] ) ? preg_replace( '/' . preg_quote( $a['find'], '/' ) . '/', str_replace( array( '\\', '$' ), array( '\\\\', '\\$' ), $a['replace'] ), $cur, 1 ) : str_replace( $a['find'], $a['replace'], $cur );
					return self::diff( $cur, (string) $new );
				}
				return '<em>File not found.</em>';
			case 'run-php':
				return '<div><strong>This code would run on your site:</strong></div>' . self::pre( isset( $a['code'] ) ? $a['code'] : '' );
			case 'search-replace':
				$dry = AIB_Tools::search_replace( array_merge( $a, array( 'dry_run' => true ) ) );
				if ( is_wp_error( $dry ) ) {
					return '<em>' . esc_html( $dry->get_error_message() ) . '</em>';
				}
				$html = '<div><strong>Live preview (nothing changed yet):</strong> ' . (int) $dry['replacements'] . ' replacements in ' . (int) $dry['rows_changed'] . ' rows.</div>';
				if ( isset( $a['expected_replacements'] ) && (int) $a['expected_replacements'] !== (int) $dry['replacements'] ) {
					$html .= '<div class="notice notice-warning inline"><p>The count now differs from the ' . (int) $a['expected_replacements'] . ' the AI expected, so approving will fail safely.</p></div>';
				}
				foreach ( $dry['samples'] as $s ) {
					$html .= '<div><code>' . esc_html( $s['where'] ) . '</code> ' . esc_html( $s['before'] ) . '</div>';
				}
				return $html;
			case 'set-blocks':
				$p      = isset( $a['id'] ) ? get_post( (int) $a['id'] ) : null;
				$markup = AIB_Builder::preview_markup( $a );
				if ( ! $p ) {
					return '<em>Post not found.</em>';
				}
				return is_wp_error( $markup ) ? '<em>' . esc_html( $markup->get_error_message() ) . '</em>' : self::diff( $p->post_content, $markup );
			case 'set-elementor':
				$els = isset( $a['data'] ) && is_array( $a['data'] ) ? count( $a['data'] ) : 0;
				return '<div>Replaces the whole Elementor layout of this page with ' . (int) $els . ' top-level section(s). The previous layout is kept and can be restored.</div>' . self::pre( wp_json_encode( isset( $a['data'] ) ? $a['data'] : array(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			case 'upload-media':
				foreach ( array( 'url', 'filename', 'title', 'alt', 'caption', 'post_id' ) as $k ) {
					if ( isset( $a[ $k ] ) && '' !== $a[ $k ] ) {
						$html .= '<div><strong>' . esc_html( $k ) . ':</strong> ' . esc_html( (string) $a[ $k ] ) . '</div>';
					}
				}
				if ( ! empty( $a['base64'] ) ) {
					$html .= '<div><strong>file data:</strong> ' . esc_html( size_format( (int) ( strlen( $a['base64'] ) * 0.75 ) ) ) . ' embedded</div>';
				}
				return $html;
			case 'save-skill':
				$cur = AIB_Skills::get( isset( $a['name'] ) ? $a['name'] : '' );
				$html = '<div><strong>When to use:</strong> ' . esc_html( isset( $a['description'] ) ? $a['description'] : '' ) . '</div>';
				$html .= '<div><em>The AI will follow these instructions in future sessions.</em></div>';
				return $html . ( $cur ? self::diff( $cur['instructions'], isset( $a['instructions'] ) ? $a['instructions'] : '' ) : self::pre( isset( $a['instructions'] ) ? $a['instructions'] : '' ) );
		}
		return self::pre( wp_json_encode( $a, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$q       = array_reverse( self::load(), true );
		$pending = array_filter( $q, function ( $i ) {
			return 'pending' === $i['status'];
		} );
		$done    = array_slice( array_filter( $q, function ( $i ) {
			return 'pending' !== $i['status'];
		} ), 0, 25, true );
		$msg     = isset( $_GET['aib_msg'] ) ? sanitize_key( wp_unslash( $_GET['aib_msg'] ) ) : '';
		?>
		<div class="wrap">
			<h1>AI Bridge: Pending changes</h1>
			<?php if ( 'approved' === $msg ) : ?><div class="notice notice-success"><p>Change applied.</p></div><?php endif; ?>
			<?php if ( 'failed' === $msg ) : ?><div class="notice notice-error"><p>The change could not be applied. See the history below for the reason.</p></div><?php endif; ?>
			<?php if ( 'rejected' === $msg ) : ?><div class="notice notice-info"><p>Change rejected.</p></div><?php endif; ?>

			<p>Ghost mode is <strong><?php echo self::active() ? 'ON' : 'off'; ?></strong>.
				<?php if ( self::active() ) : ?>
					Changes from AI tools wait here until you approve them. Reads still work normally.
				<?php else : ?>
					Turn it on from the AI Bridge page to review AI changes before they go live.
				<?php endif; ?>
			</p>

			<h2>Waiting for approval (<?php echo count( $pending ); ?>)</h2>
			<?php if ( empty( $pending ) ) : ?>
				<p>Nothing is waiting.</p>
			<?php else : ?>
				<p><a href="<?php echo esc_url( self::action_url( 'aib_ghost_reject_all' ) ); ?>" onclick="return confirm('Reject every pending change?')">Reject all</a></p>
				<?php foreach ( $pending as $i ) : ?>
					<?php
					$stale = '' !== $i['base'] && $i['base'] !== self::base_hash( $i['ability'], $i['args'] );
					?>
					<div class="card" style="max-width:960px;margin-top:12px">
						<h3 style="margin-top:0"><?php echo esc_html( self::summary( $i ) ); ?></h3>
						<p class="description">From <?php echo esc_html( $i['token'] ); ?>, <?php echo esc_html( human_time_diff( $i['time'] ) ); ?> ago &middot; <code><?php echo esc_html( $i['ability'] ); ?></code></p>
						<?php if ( $stale ) : ?>
							<div class="notice notice-warning inline"><p>The live version changed after this was proposed. The diff below shows the current version, and approving will overwrite those newer changes.</p></div>
						<?php endif; ?>
						<details open>
							<summary>Preview</summary>
							<?php echo self::preview( $i ); // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts. ?>
						</details>
						<p style="margin-bottom:0">
							<a class="button button-primary" href="<?php echo esc_url( self::action_url( 'aib_ghost_approve', $i['id'] ) ); ?>">Approve and apply</a>
							<a class="button" href="<?php echo esc_url( self::action_url( 'aib_ghost_reject', $i['id'] ) ); ?>">Reject</a>
						</p>
					</div>
				<?php endforeach; ?>
			<?php endif; ?>

			<h2>History</h2>
			<table class="widefat striped" style="max-width:960px">
				<thead><tr><th>Change</th><th>From</th><th>Result</th><th>Decided</th></tr></thead>
				<tbody>
				<?php if ( empty( $done ) ) : ?>
					<tr><td colspan="4">No decisions yet.</td></tr>
				<?php endif; ?>
				<?php foreach ( $done as $i ) : ?>
					<tr>
						<td><?php echo esc_html( self::summary( $i ) ); ?></td>
						<td><?php echo esc_html( $i['token'] ); ?></td>
						<td><?php echo esc_html( ucfirst( $i['status'] ) ); ?><?php echo ( 'failed' === $i['status'] && $i['result'] ) ? ': ' . esc_html( $i['result'] ) : ''; ?></td>
						<td><?php echo $i['decided'] ? esc_html( human_time_diff( $i['decided'] ) . ' ago' ) : ''; ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}
}
