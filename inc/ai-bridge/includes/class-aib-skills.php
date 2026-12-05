<?php
defined( 'ABSPATH' ) || exit;

/**
 * Site context (owner-written notes shown to the AI at the start of every
 * session) and skills (saved instruction files the AI can load on demand).
 *
 * Context is edited only in the admin. Skills can be saved by the AI when a
 * token has the "skills" permission; in ghost mode those saves wait for approval.
 */
class AIB_Skills {
	const CPT         = 'aib_skill';
	const CONTEXT_OPT = 'aib_context';
	const MAX_CONTEXT = 8000;
	const MAX_SKILL   = 20000;

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_cpt' ) );
		if ( is_admin() ) {
			add_action( 'admin_post_aib_save_context', array( __CLASS__, 'h_save_context' ) );
			add_action( 'admin_post_aib_save_skill', array( __CLASS__, 'h_save_skill' ) );
			add_action( 'admin_post_aib_delete_skill', array( __CLASS__, 'h_delete_skill' ) );
		}
	}

	public static function register_cpt() {
		register_post_type(
			self::CPT,
			array(
				'label'               => 'AI Bridge skills',
				'public'              => false,
				'show_ui'             => false,
				'show_in_rest'        => false,
				'exclude_from_search' => true,
				'supports'            => array( 'title', 'editor', 'excerpt', 'revisions' ),
				'rewrite'             => false,
				'query_var'           => false,
			)
		);
	}

	/* ---------- context ---------- */

	public static function context() {
		$c = get_option( self::CONTEXT_OPT, '' );
		return is_string( $c ) ? $c : '';
	}

	/* ---------- skills storage ---------- */

	public static function normalize_name( $name ) {
		return substr( sanitize_title( (string) $name ), 0, 60 );
	}

	private static function row( $p, $with_content ) {
		$r = array(
			'name'        => $p->post_name,
			'description' => $p->post_excerpt,
			'updated'     => $p->post_modified_gmt,
		);
		if ( $with_content ) {
			$r['instructions'] = $p->post_content;
		}
		return $r;
	}

	private static function find( $name ) {
		$name = self::normalize_name( $name );
		if ( '' === $name ) {
			return null;
		}
		$found = get_posts(
			array(
				'post_type'      => self::CPT,
				'name'           => $name,
				'post_status'    => 'any',
				'posts_per_page' => 1,
			)
		);
		return $found ? $found[0] : null;
	}

	public static function all() {
		$out = array();
		foreach ( get_posts( array( 'post_type' => self::CPT, 'post_status' => 'any', 'posts_per_page' => 100, 'orderby' => 'title', 'order' => 'ASC' ) ) as $p ) {
			$out[] = self::row( $p, false );
		}
		return $out;
	}

	public static function get( $name ) {
		$p = self::find( $name );
		return $p ? self::row( $p, true ) : null;
	}

	/** @return array|WP_Error */
	public static function save( $name, $description, $instructions ) {
		$slug = self::normalize_name( $name );
		if ( '' === $slug ) {
			return new WP_Error( 'aib_args', 'A skill name is required (letters, numbers, dashes).' );
		}
		$instructions = (string) $instructions;
		if ( strlen( $instructions ) > self::MAX_SKILL ) {
			return new WP_Error( 'aib_too_big', 'Skill instructions are over 20 KB.' );
		}
		$existing = self::find( $slug );
		if ( ! $existing && count( self::all() ) >= 100 ) {
			return new WP_Error( 'aib_limit', 'The limit of 100 skills is reached.' );
		}
		$data = array(
			'post_type'    => self::CPT,
			'post_status'  => 'publish',
			'post_name'    => $slug,
			'post_title'   => $slug,
			'post_excerpt' => sanitize_text_field( mb_substr( (string) $description, 0, 200 ) ),
			'post_content' => $instructions,
		);
		if ( $existing ) {
			$data['ID'] = $existing->ID;
		}
		$id = $existing ? wp_update_post( wp_slash( $data ), true ) : wp_insert_post( wp_slash( $data ), true );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		return array( 'name' => $slug, 'created' => ! $existing, 'bytes' => strlen( $instructions ) );
	}

	public static function delete( $name ) {
		$p = self::find( $name );
		if ( ! $p ) {
			return new WP_Error( 'aib_not_found', 'Skill not found.' );
		}
		wp_delete_post( $p->ID, true );
		return array( 'deleted' => $p->post_name );
	}

	/* ---------- text shown to the AI ---------- */

	/** Appended to the MCP initialize instructions. */
	public static function instructions_text() {
		$text = '';
		$ctx  = trim( self::context() );
		if ( '' !== $ctx ) {
			$text .= "\n\nSite owner's context and rules (follow these):\n" . mb_substr( $ctx, 0, self::MAX_CONTEXT );
		}
		$skills = self::all();
		if ( $skills ) {
			$lines = array();
			foreach ( array_slice( $skills, 0, 30 ) as $s ) {
				$lines[] = '- ' . $s['name'] . ( $s['description'] ? ': ' . $s['description'] : '' );
			}
			$text .= "\n\nSaved skills (load one with get-skill before doing that kind of task):\n" . mb_substr( implode( "\n", $lines ), 0, 2000 );
		}
		return $text;
	}

	/* ---------- ability callbacks ---------- */

	public static function ability_get_context( $args ) {
		$ctx = trim( self::context() );
		return array( 'context' => '' !== $ctx ? $ctx : '(The site owner has not written any context.)' );
	}

	public static function ability_list_skills( $args ) {
		return self::all();
	}

	public static function ability_get_skill( $args ) {
		$s = self::get( isset( $args['name'] ) ? $args['name'] : '' );
		return $s ? $s : new WP_Error( 'aib_not_found', 'Skill not found. Use list-skills to see the names.' );
	}

	public static function ability_save_skill( $args ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'aib_forbidden', 'Token owner must be an administrator.' );
		}
		return self::save(
			isset( $args['name'] ) ? $args['name'] : '',
			isset( $args['description'] ) ? $args['description'] : '',
			isset( $args['instructions'] ) ? $args['instructions'] : ''
		);
	}

	public static function ability_delete_skill( $args ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'aib_forbidden', 'Token owner must be an administrator.' );
		}
		return self::delete( isset( $args['name'] ) ? $args['name'] : '' );
	}

	/* ---------- admin page ---------- */

	private static function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( $action );
	}

	private static function back( $args = array() ) {
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php?page=ai-bridge-context' ) ) );
		exit;
	}

	public static function h_save_context() {
		self::guard( 'aib_save_context' );
		$text = isset( $_POST['context'] ) ? mb_substr( sanitize_textarea_field( wp_unslash( $_POST['context'] ) ), 0, self::MAX_CONTEXT ) : '';
		update_option( self::CONTEXT_OPT, $text, false );
		self::back( array( 'aib_msg' => 'context' ) );
	}

	public static function h_save_skill() {
		self::guard( 'aib_save_skill' );
		$res = self::save(
			isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
			isset( $_POST['description'] ) ? sanitize_text_field( wp_unslash( $_POST['description'] ) ) : '',
			isset( $_POST['instructions'] ) ? wp_unslash( $_POST['instructions'] ) : '' // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- stored as plain text, never rendered as HTML.
		);
		self::back( is_wp_error( $res ) ? array( 'aib_msg' => 'error', 'aib_err' => $res->get_error_message() ) : array( 'aib_msg' => 'skill' ) );
	}

	public static function h_delete_skill() {
		self::guard( 'aib_delete_skill' );
		self::delete( isset( $_GET['name'] ) ? sanitize_text_field( wp_unslash( $_GET['name'] ) ) : '' );
		self::back( array( 'aib_msg' => 'deleted' ) );
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$msg    = isset( $_GET['aib_msg'] ) ? sanitize_key( wp_unslash( $_GET['aib_msg'] ) ) : '';
		$edit   = isset( $_GET['edit'] ) ? self::get( sanitize_text_field( wp_unslash( $_GET['edit'] ) ) ) : null;
		$skills = self::all();
		$post   = admin_url( 'admin-post.php' );
		?>
		<div class="wrap">
			<h1>AI Bridge: Context and skills</h1>
			<?php if ( 'context' === $msg ) : ?><div class="notice notice-success"><p>Context saved.</p></div><?php endif; ?>
			<?php if ( 'skill' === $msg ) : ?><div class="notice notice-success"><p>Skill saved.</p></div><?php endif; ?>
			<?php if ( 'deleted' === $msg ) : ?><div class="notice notice-info"><p>Skill deleted.</p></div><?php endif; ?>
			<?php if ( 'error' === $msg ) : ?><div class="notice notice-error"><p><?php echo esc_html( isset( $_GET['aib_err'] ) ? sanitize_text_field( wp_unslash( $_GET['aib_err'] ) ) : 'Could not save.' ); ?></p></div><?php endif; ?>

			<h2>Site context</h2>
			<p>Notes the AI reads at the start of every session, such as who the site is for, brand voice, and rules like "never edit the header". Only you can edit this. Up to <?php echo (int) self::MAX_CONTEXT; ?> characters.</p>
			<form method="post" action="<?php echo esc_url( $post ); ?>">
				<input type="hidden" name="action" value="aib_save_context">
				<?php wp_nonce_field( 'aib_save_context' ); ?>
				<textarea name="context" rows="8" style="width:100%;max-width:800px" placeholder="Example: This is the site for About Business Books, an Australian bookshop. Use Australian English. Never change prices or the checkout pages."><?php echo esc_textarea( self::context() ); ?></textarea>
				<?php submit_button( 'Save context', 'primary', 'submit', true ); ?>
			</form>

			<h2>Skills</h2>
			<p>Saved instructions for repeat tasks, such as "write a blog post in our style" or "how to add a new product page". The AI sees the list and loads a skill when the task matches. A token with the <em>Skills</em> permission can also save skills; read those before you approve them, because the AI will follow them later.</p>

			<table class="widefat striped" style="max-width:800px">
				<thead><tr><th>Name</th><th>Description</th><th>Updated</th><th></th></tr></thead>
				<tbody>
				<?php if ( empty( $skills ) ) : ?>
					<tr><td colspan="4">No skills yet.</td></tr>
				<?php endif; ?>
				<?php foreach ( $skills as $s ) : ?>
					<tr>
						<td><code><?php echo esc_html( $s['name'] ); ?></code></td>
						<td><?php echo esc_html( $s['description'] ); ?></td>
						<td><?php echo esc_html( human_time_diff( strtotime( $s['updated'] . ' UTC' ) ) . ' ago' ); ?></td>
						<td>
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=ai-bridge-context&edit=' . rawurlencode( $s['name'] ) ) ); ?>">Edit</a> |
							<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=aib_delete_skill&name=' . rawurlencode( $s['name'] ) ), 'aib_delete_skill' ) ); ?>" onclick="return confirm('Delete this skill?')">Delete</a>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>

			<h3><?php echo $edit ? 'Edit skill' : 'Add a skill'; ?></h3>
			<form method="post" action="<?php echo esc_url( $post ); ?>">
				<input type="hidden" name="action" value="aib_save_skill">
				<?php wp_nonce_field( 'aib_save_skill' ); ?>
				<table class="form-table" role="presentation" style="max-width:800px">
					<tr><th><label for="aib-sk-name">Name</label></th><td><input id="aib-sk-name" name="name" class="regular-text" required placeholder="blog-post-style" value="<?php echo esc_attr( $edit ? $edit['name'] : '' ); ?>"></td></tr>
					<tr><th><label for="aib-sk-desc">When to use it</label></th><td><input id="aib-sk-desc" name="description" class="large-text" maxlength="200" placeholder="Use when writing or editing blog posts" value="<?php echo esc_attr( $edit ? $edit['description'] : '' ); ?>"></td></tr>
					<tr><th><label for="aib-sk-ins">Instructions</label></th><td><textarea id="aib-sk-ins" name="instructions" rows="10" class="large-text" required><?php echo esc_textarea( $edit ? $edit['instructions'] : '' ); ?></textarea></td></tr>
				</table>
				<?php submit_button( $edit ? 'Update skill' : 'Save skill' ); ?>
			</form>
		</div>
		<?php
	}
}
