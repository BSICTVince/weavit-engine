<?php
defined( 'ABSPATH' ) || exit;

/**
 * Registry of actions an AI client may call. Each ability has a group
 * ("read" or "content") so tokens can be scoped.
 */
class AIB_Abilities {

	public static function groups() {
		return array(
			'read'    => 'Read-only (site info, content, plugins, files)',
			'content' => 'Content edits (create and update posts and pages, upload and edit media)',
			'files'   => 'HIGH RISK: write and edit files in wp-content (themes, plugins), with automatic backups',
			'php'     => 'HIGH RISK: run arbitrary PHP on the site (same power as full admin and server access)',
			'skills'  => 'Skills (save and delete instruction files the AI follows later; review them, since they steer future behavior)',
			'admin'   => 'HIGH RISK: site admin tasks like WP-CLI (install, update, activate plugins, switch theme, edit options, flush caches)',
		);
	}

	public static function all() {
		$text = array( 'type' => 'string' );
		$int  = array( 'type' => 'integer' );

		$list = array(
			'site-info'      => array(
				'group'       => 'read',
				'description' => 'Get site name, URL, WordPress and PHP versions, active theme, and locale.',
				'schema'      => array( 'type' => 'object', 'properties' => new stdClass() ),
				'callback'    => array( __CLASS__, 'site_info' ),
			),
			'list-content'   => array(
				'group'       => 'read',
				'description' => 'List posts, pages, or other post types. Returns id, title, status, date, and link.',
				'schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'post_type' => array( 'type' => 'string', 'description' => 'Default: page' ),
						'status'    => array( 'type' => 'string', 'description' => 'Default: any' ),
						'search'    => $text,
						'per_page'  => array( 'type' => 'integer', 'description' => 'Max 50, default 20' ),
					),
				),
				'callback'    => array( __CLASS__, 'list_content' ),
			),
			'get-content'    => array(
				'group'       => 'read',
				'description' => 'Get one post or page by ID, including its raw content.',
				'schema'      => array(
					'type'       => 'object',
					'properties' => array( 'id' => $int ),
					'required'   => array( 'id' ),
				),
				'callback'    => array( __CLASS__, 'get_content' ),
			),
			'list-plugins'   => array(
				'group'       => 'read',
				'description' => 'List installed plugins with version and active state.',
				'schema'      => array( 'type' => 'object', 'properties' => new stdClass() ),
				'callback'    => array( __CLASS__, 'list_plugins' ),
			),
			'read-file'      => array(
				'group'       => 'read',
				'description' => 'Read a text file inside wp-content (themes, plugins, uploads, debug.log). Path is relative to wp-content. Max 200 KB; use offset to page through larger files.',
				'schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'path'   => array( 'type' => 'string', 'description' => 'e.g. themes/mytheme/style.css' ),
						'offset' => $int,
					),
					'required'   => array( 'path' ),
				),
				'callback'    => array( __CLASS__, 'read_file' ),
			),
			'create-content' => array(
				'group'       => 'content',
				'description' => 'Create a post or page. Defaults to draft status.',
				'schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'title'     => $text,
						'content'   => $text,
						'excerpt'   => $text,
						'post_type' => array( 'type' => 'string', 'description' => 'Default: page' ),
						'status'    => array( 'type' => 'string', 'description' => 'Default: draft' ),
					),
					'required'   => array( 'title' ),
				),
				'callback'    => array( __CLASS__, 'create_content' ),
			),
			'update-content' => array(
				'group'       => 'content',
				'description' => 'Update title, content, excerpt, or status of an existing post or page. WordPress keeps a revision of the previous content.',
				'schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'id'      => $int,
						'title'   => $text,
						'content' => $text,
						'excerpt' => $text,
						'status'  => $text,
					),
					'required'   => array( 'id' ),
				),
				'callback'    => array( __CLASS__, 'update_content' ),
			),
				'schedule-content' => array(
					'group'       => 'content',
					'description' => 'Schedule a post or page to publish at a future date and time (site timezone). Sets status to scheduled; also reschedules an already scheduled item. Use only when the user clearly asks to schedule that item. "date" like 2026-12-15 09:00; it must be in the future.',
					'schema'      => array(
						'type'       => 'object',
						'properties' => array(
							'id'   => $int,
							'date' => array( 'type' => 'string', 'description' => 'Future date and time in the site timezone, e.g. 2026-12-15 09:00' ),
						),
						'required'   => array( 'id', 'date' ),
					),
					'callback'    => array( __CLASS__, 'schedule_content' ),
				),
				'set-content-date' => array(
					'group'       => 'content',
					'description' => 'Change only the planned date and time of a post or page (site timezone) without changing its status. A scheduled item moves to the new date; a draft keeps its status and stores the date. A published item moved to a future date becomes scheduled, so use with care.',
					'schema'      => array(
						'type'       => 'object',
						'properties' => array(
							'id'   => $int,
							'date' => array( 'type' => 'string', 'description' => 'Date and time in the site timezone, e.g. 2026-12-15 09:00' ),
						),
						'required'   => array( 'id', 'date' ),
					),
					'callback'    => array( __CLASS__, 'set_content_date' ),
				),
				'publish-content-now' => array(
					'group'       => 'content',
					'description' => 'Publish a post or page immediately, dated now. Use only when the user clearly asks to publish that specific item right now.',
					'schema'      => array(
						'type'       => 'object',
						'properties' => array( 'id' => $int ),
						'required'   => array( 'id' ),
					),
					'callback'    => array( __CLASS__, 'publish_content_now' ),
				),
			'list-media'     => array(
				'group'       => 'read',
				'description' => 'List items in the media library with ID, title, alt text, type, and URL.',
				'schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'search'    => $text,
						'mime_type' => array( 'type' => 'string', 'description' => 'e.g. image, image/png, application/pdf' ),
						'per_page'  => array( 'type' => 'integer', 'description' => 'Max 50, default 20' ),
					),
				),
				'callback'    => array( __CLASS__, 'list_media' ),
			),
			'upload-media'   => array(
				'group'       => 'content',
				'description' => 'Add a file to the media library. Provide either "url" (an https link, preferred) or "base64" with "filename" (max about 5 MB). Optionally set title, alt text, caption, and post_id to attach it to a post. Returns the media ID and URL.',
				'schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'url'         => array( 'type' => 'string', 'description' => 'https URL to download from' ),
						'base64'      => array( 'type' => 'string', 'description' => 'File content, base64 encoded' ),
						'filename'    => array( 'type' => 'string', 'description' => 'Required with base64, e.g. logo.png' ),
						'title'       => $text,
						'alt'         => $text,
						'caption'     => $text,
						'description' => $text,
						'post_id'     => $int,
					),
				),
				'callback'    => array( __CLASS__, 'upload_media' ),
			),
			'update-media'   => array(
				'group'       => 'content',
				'description' => 'Change the title, alt text, caption, or description of a media item.',
				'schema'      => array(
					'type'       => 'object',
					'properties' => array( 'id' => $int, 'title' => $text, 'alt' => $text, 'caption' => $text, 'description' => $text ),
					'required'   => array( 'id' ),
				),
				'callback'    => array( __CLASS__, 'update_media' ),
			),
			'set-featured-image' => array(
				'group'       => 'content',
				'description' => 'Set the featured image of a post or page to a media item. Use media_id 0 to remove it.',
				'schema'      => array(
					'type'       => 'object',
					'properties' => array( 'post_id' => $int, 'media_id' => $int ),
					'required'   => array( 'post_id', 'media_id' ),
				),
				'callback'    => array( __CLASS__, 'set_featured_image' ),
			),
			'list-files'     => array(
				'group'       => 'files',
				'description' => 'List files and folders inside a wp-content directory. Path is relative to wp-content (empty = wp-content root).',
				'schema'      => array(
					'type'       => 'object',
					'properties' => array( 'path' => array( 'type' => 'string', 'description' => 'e.g. themes/mytheme' ) ),
				),
				'callback'    => array( __CLASS__, 'list_files' ),
			),
			'write-file'     => array(
				'group'       => 'files',
				'description' => 'Create or overwrite a text file inside wp-content. Existing files are backed up first. PHP files are syntax-checked before saving. Max 500 KB.',
				'schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'path'    => array( 'type' => 'string', 'description' => 'Relative to wp-content, e.g. themes/mytheme/footer.php' ),
						'content' => $text,
					),
					'required'   => array( 'path', 'content' ),
				),
				'callback'    => array( __CLASS__, 'write_file' ),
			),
			'edit-file'      => array(
				'group'       => 'files',
				'description' => 'Replace text in an existing file. "find" must match exactly once unless replace_all is true. Backed up first; PHP syntax-checked.',
				'schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'path'        => $text,
						'find'        => $text,
						'replace'     => $text,
						'replace_all' => array( 'type' => 'boolean' ),
					),
					'required'   => array( 'path', 'find', 'replace' ),
				),
				'callback'    => array( __CLASS__, 'edit_file' ),
			),
			'list-backups'   => array(
				'group'       => 'files',
				'description' => 'List file backups made by this plugin, newest first.',
				'schema'      => array( 'type' => 'object', 'properties' => new stdClass() ),
				'callback'    => array( __CLASS__, 'list_backups' ),
			),
			'restore-backup' => array(
				'group'       => 'files',
				'description' => 'Restore a file from a backup name returned by list-backups or write-file. The current version is backed up first.',
				'schema'      => array(
					'type'       => 'object',
					'properties' => array( 'backup' => $text ),
					'required'   => array( 'backup' ),
				),
				'callback'    => array( __CLASS__, 'restore_backup' ),
			),
			'run-php'        => array(
				'group'       => 'php',
				'description' => 'Run PHP code inside WordPress (WordPress is already loaded). Omit the opening <?php tag. Use "return" for a value; echoed output is captured. Max 30 seconds.',
				'schema'      => array(
					'type'       => 'object',
					'properties' => array( 'code' => $text ),
					'required'   => array( 'code' ),
				),
				'callback'    => array( __CLASS__, 'run_php' ),
			),
			'update-status'     => array(
				'group'       => 'admin',
				'description' => 'Like "wp core/plugin/theme check-update": show available updates for WordPress, plugins, and themes.',
				'schema'      => array( 'type' => 'object', 'properties' => new stdClass() ),
				'callback'    => array( __CLASS__, 'update_status' ),
			),
			'plugin-activate'   => array(
				'group'       => 'admin',
				'description' => 'Like "wp plugin activate". Plugin is the file path from list-plugins, e.g. akismet/akismet.php.',
				'schema'      => array( 'type' => 'object', 'properties' => array( 'plugin' => $text ), 'required' => array( 'plugin' ) ),
				'callback'    => array( __CLASS__, 'plugin_activate' ),
			),
			'plugin-deactivate' => array(
				'group'       => 'admin',
				'description' => 'Like "wp plugin deactivate". AI Bridge itself cannot be deactivated this way.',
				'schema'      => array( 'type' => 'object', 'properties' => array( 'plugin' => $text ), 'required' => array( 'plugin' ) ),
				'callback'    => array( __CLASS__, 'plugin_deactivate' ),
			),
			'plugin-install'    => array(
				'group'       => 'admin',
				'description' => 'Like "wp plugin install". Installs a plugin from WordPress.org by slug. Optional activate flag.',
				'schema'      => array(
					'type'       => 'object',
					'properties' => array( 'slug' => $text, 'activate' => array( 'type' => 'boolean' ) ),
					'required'   => array( 'slug' ),
				),
				'callback'    => array( __CLASS__, 'plugin_install' ),
			),
			'plugin-update'     => array(
				'group'       => 'admin',
				'description' => 'Like "wp plugin update". Updates one plugin (file path from list-plugins) to the latest version.',
				'schema'      => array( 'type' => 'object', 'properties' => array( 'plugin' => $text ), 'required' => array( 'plugin' ) ),
				'callback'    => array( __CLASS__, 'plugin_update' ),
			),
			'theme-list'        => array(
				'group'       => 'admin',
				'description' => 'Like "wp theme list": installed themes with version and active state.',
				'schema'      => array( 'type' => 'object', 'properties' => new stdClass() ),
				'callback'    => array( __CLASS__, 'theme_list' ),
			),
			'theme-activate'    => array(
				'group'       => 'admin',
				'description' => 'Like "wp theme activate". Argument is the theme folder name (stylesheet).',
				'schema'      => array( 'type' => 'object', 'properties' => array( 'theme' => $text ), 'required' => array( 'theme' ) ),
				'callback'    => array( __CLASS__, 'theme_activate' ),
			),
			'option-get'        => array(
				'group'       => 'admin',
				'description' => 'Like "wp option get".',
				'schema'      => array( 'type' => 'object', 'properties' => array( 'name' => $text ), 'required' => array( 'name' ) ),
				'callback'    => array( __CLASS__, 'option_get' ),
			),
			'option-update'     => array(
				'group'       => 'admin',
				'description' => 'Like "wp option update". Value can be any JSON value. Core safety options (siteurl, home, admin_email, default_role, user roles) are blocked.',
				'schema'      => array( 'type' => 'object', 'properties' => array( 'name' => $text, 'value' => new stdClass() ), 'required' => array( 'name', 'value' ) ),
				'callback'    => array( __CLASS__, 'option_update' ),
			),
			'cache-flush'       => array(
				'group'       => 'admin',
				'description' => 'Like "wp cache flush", "wp rewrite flush" and "wp transient delete --expired" in one call.',
				'schema'      => array( 'type' => 'object', 'properties' => new stdClass() ),
				'callback'    => array( __CLASS__, 'cache_flush' ),
			),
			'cron-list'         => array(
				'group'       => 'admin',
				'description' => 'Like "wp cron event list": scheduled events with next run time.',
				'schema'      => array( 'type' => 'object', 'properties' => new stdClass() ),
				'callback'    => array( __CLASS__, 'cron_list' ),
			),
			'user-list'         => array(
				'group'       => 'admin',
				'description' => 'Like "wp user list": id, login, display name, and roles (max 100).',
				'schema'      => array( 'type' => 'object', 'properties' => array( 'role' => $text ) ),
				'callback'    => array( __CLASS__, 'user_list' ),
			),
			'get-activity'      => array(
				'group'       => 'read',
				'description' => 'Show the most recent AI Bridge calls: time, token name, ability, result, and any note. Use it to check what was just done on the site.',
				'schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'limit'       => array( 'type' => 'integer', 'description' => 'Default 25, max 100' ),
						'failed_only' => array( 'type' => 'boolean' ),
					),
				),
				'callback'    => array( __CLASS__, 'get_activity' ),
			),
			'get-context'       => array(
				'group'       => 'read',
				'description' => 'Get the site owner\'s notes and rules for working on this site. Read this before making changes.',
				'schema'      => array( 'type' => 'object', 'properties' => new stdClass() ),
				'callback'    => array( 'AIB_Skills', 'ability_get_context' ),
			),
			'list-skills'       => array(
				'group'       => 'read',
				'description' => 'List saved skills (instruction files for repeat tasks) with a short description of when to use each.',
				'schema'      => array( 'type' => 'object', 'properties' => new stdClass() ),
				'callback'    => array( 'AIB_Skills', 'ability_list_skills' ),
			),
			'get-skill'         => array(
				'group'       => 'read',
				'description' => 'Load one saved skill by name and follow its instructions for the task.',
				'schema'      => array( 'type' => 'object', 'properties' => array( 'name' => $text ), 'required' => array( 'name' ) ),
				'callback'    => array( 'AIB_Skills', 'ability_get_skill' ),
			),
			'save-skill'        => array(
				'group'       => 'skills',
				'description' => 'Create or replace a saved skill. Give a short lowercase name, a one-line "when to use" description, and clear step-by-step instructions.',
				'schema'      => array(
					'type'       => 'object',
					'properties' => array( 'name' => $text, 'description' => $text, 'instructions' => $text ),
					'required'   => array( 'name', 'instructions' ),
				),
				'callback'    => array( 'AIB_Skills', 'ability_save_skill' ),
			),
			'delete-skill'      => array(
				'group'       => 'skills',
				'description' => 'Delete a saved skill by name.',
				'schema'      => array( 'type' => 'object', 'properties' => array( 'name' => $text ), 'required' => array( 'name' ) ),
				'callback'    => array( 'AIB_Skills', 'ability_delete_skill' ),
			),
		);

		return array_merge( $list, AIB_Builder::abilities(), AIB_Tools::abilities() );
	}

	/* ---------- admin (WP-CLI-style) abilities ---------- */

	private static function admin_blocked( $cap = 'manage_options' ) {
		if ( defined( 'AIB_DISABLE_ADMIN' ) && AIB_DISABLE_ADMIN ) {
			return new WP_Error( 'aib_disabled', 'Admin abilities are disabled by AIB_DISABLE_ADMIN in wp-config.php.' );
		}
		if ( ! current_user_can( $cap ) ) {
			return new WP_Error( 'aib_forbidden', 'Token owner lacks the "' . $cap . '" capability.' );
		}
		return null;
	}

	private static function mods_blocked() {
		if ( defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS ) {
			return new WP_Error( 'aib_disabled', 'Installing and updating is disabled on this site (DISALLOW_FILE_MODS).' );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		if ( 'direct' !== get_filesystem_method() ) {
			return new WP_Error( 'aib_fs', 'WordPress needs FTP credentials to write files here, so installs and updates cannot run automatically.' );
		}
		WP_Filesystem();
		return null;
	}

	private static function valid_plugin( $plugin ) {
		$plugin = self::norm_rel( $plugin );
		if ( '' === $plugin || ! preg_match( '#^[A-Za-z0-9._\-/]+\.php$#', $plugin ) || false !== strpos( $plugin, '..' ) ) {
			return new WP_Error( 'aib_args', 'Invalid plugin file path.' );
		}
		if ( ! file_exists( WP_PLUGIN_DIR . '/' . $plugin ) ) {
			return new WP_Error( 'aib_not_found', 'Plugin not found: ' . $plugin );
		}
		return $plugin;
	}

	public static function update_status( $args ) {
		$err = self::admin_blocked( 'update_plugins' );
		if ( $err ) {
			return $err;
		}
		require_once ABSPATH . 'wp-admin/includes/update.php';
		wp_version_check();
		wp_update_plugins();
		wp_update_themes();

		$core    = array();
		$updates = get_core_updates();
		if ( is_array( $updates ) ) {
			foreach ( $updates as $u ) {
				if ( isset( $u->response ) && 'upgrade' === $u->response ) {
					$core[] = $u->current;
				}
			}
		}
		$plugins = array();
		$pt      = get_site_transient( 'update_plugins' );
		if ( ! empty( $pt->response ) ) {
			foreach ( $pt->response as $file => $d ) {
				$plugins[] = array( 'plugin' => $file, 'new_version' => $d->new_version );
			}
		}
		$themes = array();
		$tt     = get_site_transient( 'update_themes' );
		if ( ! empty( $tt->response ) ) {
			foreach ( $tt->response as $slug => $d ) {
				$themes[] = array( 'theme' => $slug, 'new_version' => $d['new_version'] );
			}
		}
		return array( 'current_wordpress' => get_bloginfo( 'version' ), 'core' => $core, 'plugins' => $plugins, 'themes' => $themes );
	}

	public static function plugin_activate( $args ) {
		$err = self::admin_blocked( 'activate_plugins' );
		if ( $err ) {
			return $err;
		}
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$plugin = self::valid_plugin( isset( $args['plugin'] ) ? $args['plugin'] : '' );
		if ( is_wp_error( $plugin ) ) {
			return $plugin;
		}
		$res = activate_plugin( $plugin );
		return is_wp_error( $res ) ? $res : array( 'plugin' => $plugin, 'active' => true );
	}

	public static function plugin_deactivate( $args ) {
		$err = self::admin_blocked( 'activate_plugins' );
		if ( $err ) {
			return $err;
		}
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$plugin = self::valid_plugin( isset( $args['plugin'] ) ? $args['plugin'] : '' );
		if ( is_wp_error( $plugin ) ) {
			return $plugin;
		}
		if ( plugin_basename( AIB_DIR . 'ai-bridge.php' ) === $plugin || ( defined( 'WEAVIT_ENGINE_DIR' ) && plugin_basename( WEAVIT_ENGINE_DIR . 'weavit-engine.php' ) === $plugin ) ) {
			return new WP_Error( 'aib_blocked', 'AI Bridge cannot deactivate itself.' );
		}
		deactivate_plugins( $plugin );
		return array( 'plugin' => $plugin, 'active' => is_plugin_active( $plugin ) );
	}

	public static function plugin_install( $args ) {
		$err = self::admin_blocked( 'install_plugins' );
		if ( $err ) {
			return $err;
		}
		$slug = isset( $args['slug'] ) ? sanitize_key( $args['slug'] ) : '';
		if ( '' === $slug ) {
			return new WP_Error( 'aib_args', 'slug is required.' );
		}
		$err = self::mods_blocked();
		if ( $err ) {
			return $err;
		}
		@set_time_limit( 120 );
		$api = plugins_api( 'plugin_information', array( 'slug' => $slug, 'fields' => array( 'sections' => false ) ) );
		if ( is_wp_error( $api ) ) {
			return $api;
		}
		$skin     = new Automatic_Upgrader_Skin();
		$upgrader = new Plugin_Upgrader( $skin );
		$res      = $upgrader->install( $api->download_link );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( ! $res ) {
			return new WP_Error( 'aib_install_failed', 'Install failed: ' . implode( ' ', array_map( 'wp_strip_all_tags', (array) $skin->get_upgrade_messages() ) ) );
		}
		$file   = $upgrader->plugin_info();
		$result = array( 'installed' => $file, 'version' => $api->version, 'active' => false );
		if ( $file && ! empty( $args['activate'] ) && current_user_can( 'activate_plugins' ) ) {
			$act = activate_plugin( $file );
			if ( is_wp_error( $act ) ) {
				$result['activate_error'] = $act->get_error_message();
			} else {
				$result['active'] = true;
			}
		}
		return $result;
	}

	public static function plugin_update( $args ) {
		$err = self::admin_blocked( 'update_plugins' );
		if ( $err ) {
			return $err;
		}
		$err = self::mods_blocked();
		if ( $err ) {
			return $err;
		}
		$plugin = self::valid_plugin( isset( $args['plugin'] ) ? $args['plugin'] : '' );
		if ( is_wp_error( $plugin ) ) {
			return $plugin;
		}
		@set_time_limit( 120 );
		wp_update_plugins();
		$was_active = is_plugin_active( $plugin );
		$before     = get_plugin_data( WP_PLUGIN_DIR . '/' . $plugin, false, false );
		$skin       = new Automatic_Upgrader_Skin();
		$upgrader   = new Plugin_Upgrader( $skin );
		$res        = $upgrader->upgrade( $plugin );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( false === $res ) {
			return new WP_Error( 'aib_update_failed', 'No update was applied: ' . implode( ' ', array_map( 'wp_strip_all_tags', (array) $skin->get_upgrade_messages() ) ) );
		}
		wp_clean_plugins_cache( true );
		if ( $was_active && ! is_plugin_active( $plugin ) ) {
			activate_plugin( $plugin );
		}
		$after = get_plugin_data( WP_PLUGIN_DIR . '/' . $plugin, false, false );
		return array( 'plugin' => $plugin, 'from' => $before['Version'], 'to' => $after['Version'], 'active' => is_plugin_active( $plugin ) );
	}

	public static function theme_list( $args ) {
		$err = self::admin_blocked( 'switch_themes' );
		if ( $err ) {
			return $err;
		}
		$active = get_stylesheet();
		$out    = array();
		foreach ( wp_get_themes() as $slug => $t ) {
			$out[] = array( 'theme' => $slug, 'name' => $t->get( 'Name' ), 'version' => $t->get( 'Version' ), 'active' => $slug === $active );
		}
		return $out;
	}

	public static function theme_activate( $args ) {
		$err = self::admin_blocked( 'switch_themes' );
		if ( $err ) {
			return $err;
		}
		$slug  = isset( $args['theme'] ) ? sanitize_text_field( $args['theme'] ) : '';
		$theme = wp_get_theme( $slug );
		if ( '' === $slug || ! $theme->exists() ) {
			return new WP_Error( 'aib_not_found', 'Theme not found: ' . $slug );
		}
		if ( $theme->errors() ) {
			return new WP_Error( 'aib_bad_theme', $theme->errors()->get_error_message() );
		}
		$previous = get_stylesheet();
		switch_theme( $slug );
		return array( 'active' => get_stylesheet(), 'previous' => $previous );
	}

	private static function option_blocked( $name, $writing ) {
		$name  = strtolower( (string) $name );
		$never = array( 'aib_tokens', 'aib_log' );
		$write = array( 'siteurl', 'home', 'admin_email', 'default_role', 'users_can_register', 'active_plugins', 'template', 'stylesheet', 'wp_user_roles' );
		if ( '' === $name || 0 === strpos( $name, 'aib_' ) || in_array( $name, $never, true ) ) {
			return true;
		}
		if ( preg_match( '/(password|secret|_key$|_salt$|api_key|token)/', $name ) && ! $writing ) {
			return true;
		}
		if ( $writing && ( in_array( $name, $write, true ) || preg_match( '/user_roles$/', $name ) ) ) {
			return true;
		}
		return false;
	}

	public static function option_get( $args ) {
		$err = self::admin_blocked();
		if ( $err ) {
			return $err;
		}
		$name = isset( $args['name'] ) ? sanitize_text_field( $args['name'] ) : '';
		if ( self::option_blocked( $name, false ) ) {
			return new WP_Error( 'aib_blocked', 'That option is blocked.' );
		}
		$val = get_option( $name, null );
		if ( null === $val ) {
			return new WP_Error( 'aib_not_found', 'Option not found.' );
		}
		return array( 'name' => $name, 'value' => $val );
	}

	public static function option_update( $args ) {
		$err = self::admin_blocked();
		if ( $err ) {
			return $err;
		}
		$name = isset( $args['name'] ) ? sanitize_text_field( $args['name'] ) : '';
		if ( ! array_key_exists( 'value', $args ) ) {
			return new WP_Error( 'aib_args', 'value is required.' );
		}
		if ( self::option_blocked( $name, true ) ) {
			return new WP_Error( 'aib_blocked', 'That option is blocked from changes.' );
		}
		$old = get_option( $name, null );
		update_option( $name, $args['value'] );
		return array( 'name' => $name, 'previous' => $old, 'value' => get_option( $name ) );
	}

	public static function cache_flush( $args ) {
		$err = self::admin_blocked();
		if ( $err ) {
			return $err;
		}
		$did = array( 'object_cache' => (bool) wp_cache_flush() );
		flush_rewrite_rules();
		$did['rewrite_rules'] = true;
		if ( function_exists( 'delete_expired_transients' ) ) {
			delete_expired_transients( true );
			$did['expired_transients'] = true;
		}
		if ( function_exists( 'opcache_reset' ) ) {
			$did['opcache'] = (bool) @opcache_reset();
		}
		return $did;
	}

	public static function cron_list( $args ) {
		$err = self::admin_blocked();
		if ( $err ) {
			return $err;
		}
		$out = array();
		foreach ( (array) _get_cron_array() as $time => $hooks ) {
			foreach ( $hooks as $hook => $events ) {
				foreach ( $events as $ev ) {
					$out[] = array( 'hook' => $hook, 'next_run' => gmdate( 'Y-m-d H:i:s', $time ) . ' UTC', 'schedule' => $ev['schedule'] ? $ev['schedule'] : 'once' );
				}
			}
		}
		return array_slice( $out, 0, 200 );
	}

	public static function user_list( $args ) {
		$err = self::admin_blocked( 'list_users' );
		if ( $err ) {
			return $err;
		}
		$q = array( 'number' => 100, 'fields' => array( 'ID', 'user_login', 'display_name' ) );
		if ( ! empty( $args['role'] ) ) {
			$q['role'] = sanitize_key( $args['role'] );
		}
		$out = array();
		foreach ( get_users( $q ) as $u ) {
			$user  = get_userdata( $u->ID );
			$out[] = array( 'id' => (int) $u->ID, 'login' => $u->user_login, 'name' => $u->display_name, 'roles' => $user ? $user->roles : array() );
		}
		return $out;
	}

	/* ---------- media abilities ---------- */

	private static function media_row( $p ) {
		return array(
			'id'     => $p->ID,
			'title'  => $p->post_title,
			'alt'    => (string) get_post_meta( $p->ID, '_wp_attachment_image_alt', true ),
			'type'   => $p->post_mime_type,
			'url'    => wp_get_attachment_url( $p->ID ),
			'parent' => (int) $p->post_parent,
			'date'   => $p->post_date,
		);
	}

	public static function list_media( $args ) {
		if ( ! current_user_can( 'upload_files' ) ) {
			return new WP_Error( 'aib_forbidden', 'Token owner cannot view the media library.' );
		}
		$q = array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'posts_per_page' => isset( $args['per_page'] ) ? max( 1, min( 50, (int) $args['per_page'] ) ) : 20,
			'orderby'        => 'date',
			'order'          => 'DESC',
			'no_found_rows'  => true,
		);
		if ( ! empty( $args['search'] ) ) {
			$q['s'] = sanitize_text_field( $args['search'] );
		}
		if ( ! empty( $args['mime_type'] ) ) {
			$q['post_mime_type'] = sanitize_text_field( $args['mime_type'] );
		}
		$out = array();
		foreach ( ( new WP_Query( $q ) )->posts as $p ) {
			$out[] = self::media_row( $p );
		}
		return $out;
	}

	public static function upload_media( $args ) {
		if ( ! current_user_can( 'upload_files' ) ) {
			return new WP_Error( 'aib_forbidden', 'Token owner cannot upload files.' );
		}
		$post_id = isset( $args['post_id'] ) ? (int) $args['post_id'] : 0;
		if ( $post_id && ( ! get_post( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) ) {
			return new WP_Error( 'aib_forbidden', 'Cannot attach to that post.' );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$tmp  = '';
		$name = '';

		if ( ! empty( $args['url'] ) ) {
			$url = esc_url_raw( (string) $args['url'], array( 'https' ) );
			if ( '' === $url ) {
				return new WP_Error( 'aib_bad_url', 'Only https URLs are allowed.' );
			}
			// download_url() uses wp_safe_remote_get(), which refuses private and local addresses.
			$limit = function ( $r ) {
				$r['limit_response_size'] = 10 * 1024 * 1024;
				return $r;
			};
			add_filter( 'http_request_args', $limit );
			$tmp = download_url( $url, 30 );
			remove_filter( 'http_request_args', $limit );
			if ( is_wp_error( $tmp ) ) {
				return new WP_Error( 'aib_download_failed', 'Download failed: ' . $tmp->get_error_message() );
			}
			$name = sanitize_file_name( wp_basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) );
		} elseif ( ! empty( $args['base64'] ) ) {
			$name = isset( $args['filename'] ) ? sanitize_file_name( wp_basename( (string) $args['filename'] ) ) : '';
			if ( '' === $name ) {
				return new WP_Error( 'aib_args', 'filename is required with base64.' );
			}
			$raw = (string) $args['base64'];
			if ( preg_match( '#^data:[^;]+;base64,#', $raw ) ) {
				$raw = preg_replace( '#^data:[^;]+;base64,#', '', $raw );
			}
			if ( strlen( $raw ) > 7 * 1024 * 1024 ) {
				return new WP_Error( 'aib_too_big', 'File is over about 5 MB. Upload it from a URL instead.' );
			}
			$bin = base64_decode( $raw, true );
			if ( false === $bin || '' === $bin ) {
				return new WP_Error( 'aib_bad_base64', 'The base64 data is not valid.' );
			}
			$tmp = wp_tempnam( $name );
			if ( ! $tmp || false === file_put_contents( $tmp, $bin ) ) {
				return new WP_Error( 'aib_write_failed', 'Could not write a temporary file.' );
			}
		} else {
			return new WP_Error( 'aib_args', 'Provide either url or base64 with filename.' );
		}

		if ( filesize( $tmp ) > 10 * 1024 * 1024 ) {
			@unlink( $tmp );
			return new WP_Error( 'aib_too_big', 'File is over 10 MB.' );
		}

		// A URL without an extension: infer one from the real image type.
		if ( '' === pathinfo( $name, PATHINFO_EXTENSION ) ) {
			$mime = wp_get_image_mime( $tmp );
			$ext  = $mime ? array_search( $mime, get_allowed_mime_types(), true ) : false;
			if ( $ext ) {
				$ext   = explode( '|', $ext );
				$name  = ( '' !== $name ? $name : 'upload' ) . '.' . $ext[0];
			}
		}
		if ( '' === $name ) {
			$name = 'upload';
		}

		$title   = isset( $args['title'] ) ? sanitize_text_field( $args['title'] ) : '';
		$file    = array( 'name' => $name, 'tmp_name' => $tmp );
		$post_ar = array();
		if ( isset( $args['caption'] ) ) {
			$post_ar['post_excerpt'] = sanitize_textarea_field( $args['caption'] );
		}
		if ( isset( $args['description'] ) ) {
			$post_ar['post_content'] = sanitize_textarea_field( $args['description'] );
		}
		$id = media_handle_sideload( $file, $post_id, '' !== $title ? $title : null, $post_ar );
		if ( is_wp_error( $id ) ) {
			@unlink( $tmp );
			return new WP_Error( 'aib_upload_failed', 'Upload failed: ' . $id->get_error_message() );
		}
		if ( isset( $args['alt'] ) ) {
			update_post_meta( $id, '_wp_attachment_image_alt', sanitize_text_field( $args['alt'] ) );
		}
		return self::media_row( get_post( $id ) );
	}

	public static function update_media( $args ) {
		$id = isset( $args['id'] ) ? (int) $args['id'] : 0;
		$p  = $id ? get_post( $id ) : null;
		if ( ! $p || 'attachment' !== $p->post_type ) {
			return new WP_Error( 'aib_not_found', 'Media item not found.' );
		}
		if ( ! current_user_can( 'edit_post', $id ) ) {
			return new WP_Error( 'aib_forbidden', 'Token owner cannot edit this media item.' );
		}
		$update = array( 'ID' => $id );
		if ( isset( $args['title'] ) ) {
			$update['post_title'] = sanitize_text_field( $args['title'] );
		}
		if ( isset( $args['caption'] ) ) {
			$update['post_excerpt'] = sanitize_textarea_field( $args['caption'] );
		}
		if ( isset( $args['description'] ) ) {
			$update['post_content'] = sanitize_textarea_field( $args['description'] );
		}
		if ( count( $update ) > 1 ) {
			$res = wp_update_post( wp_slash( $update ), true );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
		}
		if ( isset( $args['alt'] ) ) {
			update_post_meta( $id, '_wp_attachment_image_alt', sanitize_text_field( $args['alt'] ) );
		}
		return self::media_row( get_post( $id ) );
	}

	public static function set_featured_image( $args ) {
		$post_id  = isset( $args['post_id'] ) ? (int) $args['post_id'] : 0;
		$media_id = isset( $args['media_id'] ) ? (int) $args['media_id'] : 0;
		if ( ! $post_id || ! get_post( $post_id ) ) {
			return new WP_Error( 'aib_not_found', 'Post not found.' );
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error( 'aib_forbidden', 'Token owner cannot edit this post.' );
		}
		if ( 0 === $media_id ) {
			delete_post_thumbnail( $post_id );
			return array( 'post_id' => $post_id, 'featured_image' => null );
		}
		if ( ! wp_attachment_is_image( $media_id ) ) {
			return new WP_Error( 'aib_bad_media', 'That media item is not an image.' );
		}
		if ( ! set_post_thumbnail( $post_id, $media_id ) ) {
			return new WP_Error( 'aib_failed', 'Could not set the featured image.' );
		}
		return array( 'post_id' => $post_id, 'featured_image' => $media_id );
	}

	/* ---------- file abilities ---------- */

	private static function files_blocked() {
		if ( defined( 'AIB_DISABLE_FILES' ) && AIB_DISABLE_FILES ) {
			return new WP_Error( 'aib_disabled', 'File abilities are disabled by AIB_DISABLE_FILES in wp-config.php.' );
		}
		if ( defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS ) {
			return new WP_Error( 'aib_disabled', 'File changes are disabled on this site (DISALLOW_FILE_MODS).' );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'aib_forbidden', 'Token owner must be an administrator.' );
		}
		return null;
	}

	private static function norm_rel( $path ) {
		return trim( preg_replace( '#/+#', '/', str_replace( '\\', '/', (string) $path ) ), '/' );
	}

	/**
	 * Resolve a wp-content-relative path to a safe absolute path.
	 *
	 * @return string|WP_Error
	 */
	private static function resolve( $rel, $must_exist ) {
		$rel  = self::norm_rel( $rel );
		$base = realpath( WP_CONTENT_DIR );
		if ( ! $base || false !== strpos( $rel, "\0" ) ) {
			return new WP_Error( 'aib_bad_path', 'Invalid path.' );
		}
		foreach ( explode( '/', $rel ) as $seg ) {
			if ( '..' === $seg ) {
				return new WP_Error( 'aib_bad_path', 'Path may not contain "..".' );
			}
		}
		$target = $base . '/' . $rel;
		if ( is_link( $target ) ) {
			return new WP_Error( 'aib_bad_path', 'Symbolic links are not allowed.' );
		}
		if ( file_exists( $target ) ) {
			$real = realpath( $target );
		} elseif ( $must_exist ) {
			return new WP_Error( 'aib_bad_path', 'File not found.' );
		} else {
			// Walk up to the nearest existing parent and confirm it is inside wp-content.
			$parent = dirname( $target );
			while ( ! file_exists( $parent ) && $parent !== dirname( $parent ) ) {
				$parent = dirname( $parent );
			}
			$real_parent = realpath( $parent );
			if ( ! $real_parent || ( $real_parent !== $base && 0 !== strpos( $real_parent, $base . DIRECTORY_SEPARATOR ) ) ) {
				return new WP_Error( 'aib_bad_path', 'Path is outside wp-content.' );
			}
			$real = $target;
		}
		if ( ! $real || ( $real !== $base && 0 !== strpos( str_replace( '\\', '/', $real ), str_replace( '\\', '/', $base ) . '/' ) ) ) {
			return new WP_Error( 'aib_bad_path', 'Path is outside wp-content.' );
		}
		return $real;
	}

	/** Current text of a wp-content file for previews, or null if missing or unreadable. */
	public static function peek_file( $rel ) {
		$full = self::resolve( $rel, true );
		if ( is_wp_error( $full ) || ! is_file( $full ) || filesize( $full ) > 500 * 1024 ) {
			return null;
		}
		$text = file_get_contents( $full );
		return false === $text ? null : $text;
	}

	private static function writable_check( $rel, $full ) {
		$rel   = self::norm_rel( $rel );
		$lower = strtolower( $rel );
		$name  = basename( $lower );

		if ( in_array( $name, array( 'wp-config.php', '.env', '.htaccess', '.htpasswd', 'php.ini', '.user.ini' ), true ) ) {
			return new WP_Error( 'aib_blocked', 'That file is blocked.' );
		}
		if ( 0 === strpos( $lower, 'plugins/ai-bridge/' ) || 0 === strpos( $lower, 'plugins/weavit-engine/inc/ai-bridge/' ) || 0 === strpos( $lower, 'uploads/ai-bridge-backups' ) ) {
			return new WP_Error( 'aib_blocked', 'The AI Bridge plugin and its backups cannot be edited through AI Bridge.' );
		}
		$ext = pathinfo( $name, PATHINFO_EXTENSION );
		if ( ! in_array( $ext, array( 'php', 'css', 'js', 'json', 'html', 'htm', 'txt', 'md', 'svg', 'xml', 'scss', 'twig', 'po', 'pot', 'csv' ), true ) ) {
			return new WP_Error( 'aib_blocked', 'File type ".' . $ext . '" is not allowed.' );
		}
		if ( is_dir( $full ) ) {
			return new WP_Error( 'aib_bad_path', 'That path is a folder.' );
		}
		return true;
	}

	private static function php_syntax_error( $code ) {
		try {
			token_get_all( $code, TOKEN_PARSE );
		} catch ( ParseError $e ) {
			return 'PHP syntax error on line ' . $e->getLine() . ': ' . $e->getMessage();
		}
		return null;
	}

	public static function backup_dir() {
		$up  = wp_upload_dir();
		$dir = trailingslashit( $up['basedir'] ) . 'ai-bridge-backups';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
			file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" );
			file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" );
		}
		return $dir;
	}

	private static function b64u( $s ) {
		return rtrim( strtr( base64_encode( $s ), '+/', '-_' ), '=' );
	}

	private static function b64u_decode( $s ) {
		return base64_decode( strtr( $s, '-_', '+/' ) );
	}

	private static function make_backup( $rel, $full ) {
		if ( ! is_file( $full ) ) {
			return '';
		}
		$name = gmdate( 'Ymd-His' ) . '--' . self::b64u( self::norm_rel( $rel ) );
		if ( ! @copy( $full, self::backup_dir() . '/' . $name ) ) {
			return false;
		}
		return $name;
	}

	private static function save_file( $rel, $content ) {
		if ( strlen( $content ) > 500 * 1024 ) {
			return new WP_Error( 'aib_too_big', 'File content is over 500 KB.' );
		}
		$full = self::resolve( $rel, false );
		if ( is_wp_error( $full ) ) {
			return $full;
		}
		$ok = self::writable_check( $rel, $full );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		if ( 'php' === strtolower( pathinfo( $full, PATHINFO_EXTENSION ) ) ) {
			$err = self::php_syntax_error( $content );
			if ( $err ) {
				return new WP_Error( 'aib_syntax', $err . '. Nothing was saved.' );
			}
		}
		$backup = '';
		if ( file_exists( $full ) ) {
			$backup = self::make_backup( $rel, $full );
			if ( false === $backup ) {
				return new WP_Error( 'aib_backup_failed', 'Could not create a backup, so nothing was changed.' );
			}
		} else {
			wp_mkdir_p( dirname( $full ) );
		}
		if ( false === file_put_contents( $full, $content, LOCK_EX ) ) {
			return new WP_Error( 'aib_write_failed', 'Could not write the file.' );
		}
		if ( function_exists( 'opcache_invalidate' ) ) {
			@opcache_invalidate( $full, true );
		}
		return array(
			'path'   => self::norm_rel( $rel ),
			'bytes'  => strlen( $content ),
			'backup' => $backup ? $backup : null,
		);
	}

	public static function list_files( $args ) {
		$err = self::files_blocked();
		if ( $err ) {
			return $err;
		}
		$rel  = isset( $args['path'] ) ? $args['path'] : '';
		$full = self::resolve( $rel, true );
		if ( is_wp_error( $full ) ) {
			return $full;
		}
		if ( ! is_dir( $full ) ) {
			return new WP_Error( 'aib_bad_path', 'That path is not a folder.' );
		}
		$out = array();
		foreach ( array_slice( scandir( $full ), 0, 500 ) as $f ) {
			if ( '.' === $f || '..' === $f ) {
				continue;
			}
			$p     = $full . '/' . $f;
			$out[] = array( 'name' => $f, 'type' => is_dir( $p ) ? 'dir' : 'file', 'size' => is_file( $p ) ? filesize( $p ) : null );
		}
		return $out;
	}

	public static function write_file( $args ) {
		$err = self::files_blocked();
		if ( $err ) {
			return $err;
		}
		if ( ! isset( $args['path'], $args['content'] ) ) {
			return new WP_Error( 'aib_args', 'path and content are required.' );
		}
		return self::save_file( $args['path'], (string) $args['content'] );
	}

	public static function edit_file( $args ) {
		$err = self::files_blocked();
		if ( $err ) {
			return $err;
		}
		if ( ! isset( $args['path'], $args['find'], $args['replace'] ) || '' === $args['find'] ) {
			return new WP_Error( 'aib_args', 'path, find and replace are required.' );
		}
		$full = self::resolve( $args['path'], true );
		if ( is_wp_error( $full ) ) {
			return $full;
		}
		$ok = self::writable_check( $args['path'], $full );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$current = file_get_contents( $full );
		$count   = substr_count( $current, $args['find'] );
		if ( 0 === $count ) {
			return new WP_Error( 'aib_no_match', 'The text to replace was not found.' );
		}
		if ( $count > 1 && empty( $args['replace_all'] ) ) {
			return new WP_Error( 'aib_ambiguous', 'The text matches ' . $count . ' times. Add more context or set replace_all.' );
		}
		$res = self::save_file( $args['path'], str_replace( $args['find'], $args['replace'], $current ) );
		if ( is_array( $res ) ) {
			$res['replacements'] = $count;
		}
		return $res;
	}

	public static function list_backups( $args ) {
		$err = self::files_blocked();
		if ( $err ) {
			return $err;
		}
		$files = glob( self::backup_dir() . '/*--*' );
		rsort( $files );
		$out = array();
		foreach ( array_slice( $files, 0, 100 ) as $f ) {
			$name  = basename( $f );
			$parts = explode( '--', $name, 2 );
			$out[] = array( 'backup' => $name, 'time' => $parts[0], 'path' => self::b64u_decode( $parts[1] ), 'size' => filesize( $f ) );
		}
		return $out;
	}

	public static function restore_backup( $args ) {
		$err = self::files_blocked();
		if ( $err ) {
			return $err;
		}
		$name = isset( $args['backup'] ) ? basename( (string) $args['backup'] ) : '';
		$src  = self::backup_dir() . '/' . $name;
		if ( '' === $name || ! preg_match( '/^\d{8}-\d{6}--[A-Za-z0-9_-]+$/', $name ) || ! is_file( $src ) ) {
			return new WP_Error( 'aib_no_backup', 'Backup not found.' );
		}
		$parts = explode( '--', $name, 2 );
		return self::save_file( self::b64u_decode( $parts[1] ), file_get_contents( $src ) );
	}

	/* ---------- PHP ability ---------- */

	public static function run_php( $args ) {
		if ( defined( 'AIB_DISABLE_PHP' ) && AIB_DISABLE_PHP ) {
			return new WP_Error( 'aib_disabled', 'run-php is disabled by AIB_DISABLE_PHP in wp-config.php.' );
		}
		if ( ! current_user_can( 'manage_options' ) || ( is_multisite() && ! is_super_admin() ) ) {
			return new WP_Error( 'aib_forbidden', 'Token owner must be an administrator (super admin on multisite).' );
		}
		$code = isset( $args['code'] ) ? (string) $args['code'] : '';
		if ( '' === trim( $code ) ) {
			return new WP_Error( 'aib_args', 'code is required.' );
		}
		$err = self::php_syntax_error( "<?php\n" . $code );
		if ( $err ) {
			return new WP_Error( 'aib_syntax', $err );
		}
		@set_time_limit( 30 );
		ob_start();
		try {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- intentional, admin-only, opt-in ability.
			$value = eval( $code );
			$out   = ob_get_clean();
		} catch ( Throwable $e ) {
			ob_end_clean();
			return new WP_Error( 'aib_php_error', get_class( $e ) . ': ' . $e->getMessage() . ' (line ' . $e->getLine() . ')' );
		}
		return array(
			'return' => $value,
			'output' => mb_substr( (string) $out, 0, 100 * 1024 ),
		);
	}

	/* ---------- read abilities ---------- */

	public static function site_info( $args ) {
		$theme = wp_get_theme();
		return array(
			'name'      => get_bloginfo( 'name' ),
			'url'       => home_url(),
			'wordpress' => get_bloginfo( 'version' ),
			'php'       => PHP_VERSION,
			'theme'     => $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ),
			'locale'    => get_locale(),
			'plugin'    => 'AI Bridge ' . AIB_VERSION,
		);
	}

	public static function get_activity( $args ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'aib_forbidden', 'Token owner must be an administrator to view activity.' );
		}
		$limit = isset( $args['limit'] ) ? max( 1, min( 100, (int) $args['limit'] ) ) : 25;
		$only  = ! empty( $args['failed_only'] );
		$out   = array();
		foreach ( AIB_Log::all() as $row ) {
			if ( $only && $row['ok'] ) {
				continue;
			}
			$out[] = array(
				'time'    => gmdate( 'Y-m-d H:i:s', $row['time'] ) . ' UTC',
				'token'   => $row['token'],
				'ability' => $row['ability'],
				'ok'      => $row['ok'],
				'note'    => $row['note'],
				'ip'      => $row['ip'],
			);
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}

	public static function list_content( $args ) {
		$per_page = isset( $args['per_page'] ) ? max( 1, min( 50, (int) $args['per_page'] ) ) : 20;
		$q        = new WP_Query(
			array(
				'post_type'      => ! empty( $args['post_type'] ) ? sanitize_key( $args['post_type'] ) : 'page',
				'post_status'    => ! empty( $args['status'] ) ? sanitize_key( $args['status'] ) : 'any',
				's'              => ! empty( $args['search'] ) ? sanitize_text_field( $args['search'] ) : '',
				'posts_per_page' => $per_page,
				'no_found_rows'  => true,
			)
		);
		$out = array();
		foreach ( $q->posts as $p ) {
			if ( ! current_user_can( 'read_post', $p->ID ) ) {
				continue;
			}
			$out[] = array(
				'id'     => $p->ID,
				'title'  => $p->post_title,
				'status' => $p->post_status,
				'type'   => $p->post_type,
				'date'   => $p->post_date,
				'link'   => get_permalink( $p ),
			);
		}
		return $out;
	}

	public static function get_content( $args ) {
		$p = get_post( isset( $args['id'] ) ? (int) $args['id'] : 0 );
		if ( ! $p ) {
			return new WP_Error( 'aib_not_found', 'Post not found.' );
		}
		if ( ! current_user_can( 'read_post', $p->ID ) ) {
			return new WP_Error( 'aib_forbidden', 'Token owner cannot read this post.' );
		}
		return array(
			'id'      => $p->ID,
			'title'   => $p->post_title,
			'status'  => $p->post_status,
			'type'    => $p->post_type,
			'excerpt' => $p->post_excerpt,
			'content' => $p->post_content,
			'link'    => get_permalink( $p ),
		);
	}

	public static function list_plugins( $args ) {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return new WP_Error( 'aib_forbidden', 'Token owner cannot list plugins.' );
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$out = array();
		foreach ( get_plugins() as $file => $data ) {
			$out[] = array(
				'file'    => $file,
				'name'    => $data['Name'],
				'version' => $data['Version'],
				'active'  => is_plugin_active( $file ),
			);
		}
		return $out;
	}

	public static function read_file( $args ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'aib_forbidden', 'Token owner must be an administrator to read files.' );
		}
		$rel  = isset( $args['path'] ) ? ltrim( str_replace( '\\', '/', (string) $args['path'] ), '/' ) : '';
		$base = realpath( WP_CONTENT_DIR );
		$full = realpath( WP_CONTENT_DIR . '/' . $rel );

		if ( ! $base || ! $full || 0 !== strpos( $full, $base . DIRECTORY_SEPARATOR ) || ! is_file( $full ) ) {
			return new WP_Error( 'aib_bad_path', 'File not found inside wp-content.' );
		}
		if ( preg_match( '/(^|[\/\\\\])(\.env|wp-config\.php|\.htpasswd)$/i', $full ) ) {
			return new WP_Error( 'aib_blocked', 'That file is blocked.' );
		}
		$ext = strtolower( pathinfo( $full, PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, array( 'php', 'css', 'js', 'json', 'html', 'htm', 'txt', 'md', 'svg', 'xml', 'scss', 'twig', 'po', 'pot', 'csv', 'log' ), true ) ) {
			return new WP_Error( 'aib_blocked', 'File type ".' . $ext . '" cannot be read.' );
		}
		if ( false !== strpos( str_replace( '\\', '/', $full ), '/uploads/ai-bridge-backups/' ) ) {
			return new WP_Error( 'aib_blocked', 'Use list-backups and restore-backup for backups.' );
		}
		$offset = isset( $args['offset'] ) ? max( 0, (int) $args['offset'] ) : 0;
		$size   = filesize( $full );
		$chunk  = file_get_contents( $full, false, null, $offset, 200 * 1024 );
		if ( false === $chunk ) {
			return new WP_Error( 'aib_read_failed', 'Could not read the file.' );
		}
		if ( false !== strpos( $chunk, "\0" ) ) {
			return new WP_Error( 'aib_binary', 'Binary files are not supported.' );
		}
		return array(
			'path'      => $rel,
			'size'      => $size,
			'offset'    => $offset,
			'truncated' => ( $offset + strlen( $chunk ) ) < $size,
			'content'   => $chunk,
		);
	}

	/* ---------- content abilities ---------- */

	/** Keep scripts/styles only if the token owner could add them in the editor. */
	public static function clean_html( $html ) {
		$html = (string) $html;
		return current_user_can( 'unfiltered_html' ) ? $html : wp_kses_post( $html );
	}

	private static function allowed_status( $status ) {
		return in_array( $status, array( 'draft', 'pending', 'private', 'publish' ), true ) ? $status : 'draft';
	}

	public static function create_content( $args ) {
		$type = ! empty( $args['post_type'] ) ? sanitize_key( $args['post_type'] ) : 'page';
		$obj  = get_post_type_object( $type );
		if ( ! $obj || ! current_user_can( $obj->cap->create_posts ) ) {
			return new WP_Error( 'aib_forbidden', 'Token owner cannot create this content type.' );
		}
		$status = self::allowed_status( isset( $args['status'] ) ? $args['status'] : 'draft' );
		if ( 'publish' === $status && ! current_user_can( $obj->cap->publish_posts ) ) {
			$status = 'pending';
		}
		$id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => $type,
					'post_status'  => $status,
					'post_title'   => isset( $args['title'] ) ? sanitize_text_field( $args['title'] ) : '',
					'post_content' => isset( $args['content'] ) ? self::clean_html( $args['content'] ) : '',
					'post_excerpt' => isset( $args['excerpt'] ) ? sanitize_textarea_field( $args['excerpt'] ) : '',
				)
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		return array( 'id' => $id, 'status' => $status, 'edit_link' => get_edit_post_link( $id, 'raw' ) );
	}

	public static function update_content( $args ) {
		$id = isset( $args['id'] ) ? (int) $args['id'] : 0;
		if ( ! $id || ! get_post( $id ) ) {
			return new WP_Error( 'aib_not_found', 'Post not found.' );
		}
		if ( ! current_user_can( 'edit_post', $id ) ) {
			return new WP_Error( 'aib_forbidden', 'Token owner cannot edit this post.' );
		}
		$update = array( 'ID' => $id );
		if ( isset( $args['title'] ) ) {
			$update['post_title'] = sanitize_text_field( $args['title'] );
		}
		if ( isset( $args['content'] ) ) {
			$update['post_content'] = self::clean_html( $args['content'] );
		}
		if ( isset( $args['excerpt'] ) ) {
			$update['post_excerpt'] = sanitize_textarea_field( $args['excerpt'] );
		}
		if ( isset( $args['status'] ) ) {
			$status = self::allowed_status( $args['status'] );
			if ( 'publish' === $status && ! current_user_can( 'publish_post', $id ) ) {
				return new WP_Error( 'aib_forbidden', 'Token owner cannot publish this post.' );
			}
			$update['post_status'] = $status;
		}
		$res = wp_update_post( wp_slash( $update ), true );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return array( 'id' => $id, 'updated' => array_keys( $update ) );
	}

	/* ---------- scheduling abilities ---------- */

	/** Parse a site-timezone date string. Returns array( local, gmt, ts ) or WP_Error. */
	private static function parse_date( $str ) {
		$str = is_string( $str ) ? trim( $str ) : '';
		if ( '' === $str ) {
			return new WP_Error( 'aib_bad_date', 'A date is required, e.g. 2026-12-15 09:00.' );
		}
		try {
			$dt = new DateTimeImmutable( $str, wp_timezone() );
		} catch ( Exception $e ) {
			return new WP_Error( 'aib_bad_date', 'Could not read that date. Use a format like 2026-12-15 09:00.' );
		}
		return array(
			'local' => $dt->format( 'Y-m-d H:i:s' ),
			'gmt'   => $dt->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ),
			'ts'    => $dt->getTimestamp(),
		);
	}

	private static function dated_result( $id ) {
		$p = get_post( $id );
		return array(
			'id'        => $id,
			'status'    => $p->post_status,
			'date'      => $p->post_date,
			'link'      => get_permalink( $id ),
			'edit_link' => get_edit_post_link( $id, 'raw' ),
		);
	}

	public static function schedule_content( $args ) {
		$id = isset( $args['id'] ) ? (int) $args['id'] : 0;
		if ( ! $id || ! get_post( $id ) ) {
			return new WP_Error( 'aib_not_found', 'Post not found.' );
		}
		if ( ! current_user_can( 'publish_post', $id ) ) {
			return new WP_Error( 'aib_forbidden', 'Token owner cannot publish or schedule this post.' );
		}
		$d = self::parse_date( isset( $args['date'] ) ? $args['date'] : '' );
		if ( is_wp_error( $d ) ) {
			return $d;
		}
		if ( $d['ts'] <= time() + 60 ) {
			return new WP_Error( 'aib_bad_date', 'Scheduling needs a future date. Use publish-content-now to publish immediately.' );
		}
		$res = wp_update_post(
			array(
				'ID'            => $id,
				'post_status'   => 'future',
				'post_date'     => $d['local'],
				'post_date_gmt' => $d['gmt'],
				'edit_date'     => true,
			),
			true
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return self::dated_result( $id );
	}

	public static function set_content_date( $args ) {
		$id = isset( $args['id'] ) ? (int) $args['id'] : 0;
		$p  = $id ? get_post( $id ) : null;
		if ( ! $p ) {
			return new WP_Error( 'aib_not_found', 'Post not found.' );
		}
		if ( ! current_user_can( 'edit_post', $id ) ) {
			return new WP_Error( 'aib_forbidden', 'Token owner cannot edit this post.' );
		}
		if ( in_array( $p->post_status, array( 'publish', 'future' ), true ) && ! current_user_can( 'publish_post', $id ) ) {
			return new WP_Error( 'aib_forbidden', 'Token owner cannot change the date of a published or scheduled post.' );
		}
		$d = self::parse_date( isset( $args['date'] ) ? $args['date'] : '' );
		if ( is_wp_error( $d ) ) {
			return $d;
		}
		$update = array(
			'ID'            => $id,
			'post_date'     => $d['local'],
			'post_date_gmt' => $d['gmt'],
			'edit_date'     => true,
		);
		if ( 'future' === $p->post_status && $d['ts'] <= time() + 60 ) {
			$update['post_status'] = 'publish'; // moved into the past: it goes live now.
		}
		$res = wp_update_post( $update, true );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return self::dated_result( $id );
	}

	public static function publish_content_now( $args ) {
		$id = isset( $args['id'] ) ? (int) $args['id'] : 0;
		if ( ! $id || ! get_post( $id ) ) {
			return new WP_Error( 'aib_not_found', 'Post not found.' );
		}
		if ( ! current_user_can( 'publish_post', $id ) ) {
			return new WP_Error( 'aib_forbidden', 'Token owner cannot publish this post.' );
		}
		$res = wp_update_post(
			array(
				'ID'            => $id,
				'post_status'   => 'publish',
				'post_date'     => current_time( 'mysql' ),
				'post_date_gmt' => current_time( 'mysql', true ),
				'edit_date'     => true,
			),
			true
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return self::dated_result( $id );
	}
}
