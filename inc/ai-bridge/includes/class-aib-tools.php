<?php
defined( 'ABSPATH' ) || exit;

/**
 * Database search-replace (with dry run, safeguards and undo) and page screenshots.
 */
class AIB_Tools {

	public static function abilities() {
		$text = array( 'type' => 'string' );

		return array(
			'screenshot'          => array(
				'group'       => 'read',
				'description' => 'Take a screenshot of a public page on this site so you can see how it looks. Defaults to the home page. The page address is sent to the WordPress.com screenshot service, so only public pages work (not drafts). May take up to about 30 seconds.',
				'schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'url'   => array( 'type' => 'string', 'description' => 'Full URL of a page on this site' ),
						'width' => array( 'type' => 'integer', 'description' => '400 to 1600, default 1200' ),
					),
				),
				'callback'    => array( __CLASS__, 'screenshot' ),
			),
			'search-replace'      => array(
				'group'       => 'admin',
				'description' => 'Like "wp search-replace": find and replace text in the database. Handles serialized data and Elementor JSON. It is a DRY RUN unless dry_run is false. Always do a dry run first, then repeat with dry_run false and expected_replacements set to the count the dry run returned. A backup is saved and can be undone with undo-search-replace. Scope can include posts, postmeta, options, comments (default posts and postmeta).',
				'schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'search'                => $text,
						'replace'               => $text,
						'scope'                 => array( 'type' => 'array', 'items' => $text ),
						'dry_run'               => array( 'type' => 'boolean', 'description' => 'Default true' ),
						'expected_replacements' => array( 'type' => 'integer', 'description' => 'Required when dry_run is false' ),
					),
					'required'   => array( 'search', 'replace' ),
				),
				'callback'    => array( __CLASS__, 'search_replace' ),
			),
			'undo-search-replace' => array(
				'group'       => 'admin',
				'description' => 'Undo a search-replace using the backup name it returned. Rows changed again since then are left alone and reported.',
				'schema'      => array( 'type' => 'object', 'properties' => array( 'backup' => $text ), 'required' => array( 'backup' ) ),
				'callback'    => array( __CLASS__, 'undo_search_replace' ),
			),
		);
	}

	/* ---------- screenshot ---------- */

	public static function screenshot( $args ) {
		if ( defined( 'AIB_DISABLE_SCREENSHOT' ) && AIB_DISABLE_SCREENSHOT ) {
			return new WP_Error( 'aib_disabled', 'Screenshots are disabled by AIB_DISABLE_SCREENSHOT in wp-config.php.' );
		}
		$url  = ! empty( $args['url'] ) ? esc_url_raw( (string) $args['url'], array( 'http', 'https' ) ) : home_url( '/' );
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$home = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		if ( '' === $host || $host !== $home ) {
			return new WP_Error( 'aib_bad_url', 'Only pages on this site can be captured.' );
		}
		$w = isset( $args['width'] ) ? max( 400, min( 1600, (int) $args['width'] ) ) : 1200;

		$service = apply_filters( 'aib_screenshot_url', 'https://s.wordpress.com/mshots/v1/' . rawurlencode( $url ) . '?w=' . $w, $url, $w );
		@set_time_limit( 60 );

		// The first capture of a page is slow: the service answers with a "generating" placeholder GIF
		// and keeps working in the background. Wait a little, then ask the AI to call again.
		$last = 'no response';
		for ( $i = 0; $i < 3; $i++ ) {
			$res = wp_safe_remote_get(
				$service,
				array(
					'timeout'     => 20,
					'redirection' => 3,
					'user-agent'  => 'Mozilla/5.0 (compatible; AI-Bridge/' . AIB_VERSION . '; +' . home_url() . ')',
				)
			);
			if ( is_wp_error( $res ) ) {
				$last = $res->get_error_message();
			} else {
				$last = 'HTTP ' . wp_remote_retrieve_response_code( $res ) . ' ' . wp_remote_retrieve_header( $res, 'content-type' );
			}
			if ( ! is_wp_error( $res ) && 200 === wp_remote_retrieve_response_code( $res ) ) {
				$type = strtolower( (string) wp_remote_retrieve_header( $res, 'content-type' ) );
				$body = wp_remote_retrieve_body( $res );
				// While the image is still being made the service returns a small GIF placeholder.
				if ( 0 === strpos( $type, 'image/' ) && 0 !== strpos( $type, 'image/gif' ) && strlen( $body ) > 3000 ) {
					$mime = trim( explode( ';', $type )[0] );
					return array(
						'__image' => array( 'mime' => $mime, 'data' => base64_encode( $body ) ),
						'url'     => $url,
						'width'   => $w,
					);
				}
			}
			if ( $i < 2 ) {
				sleep( 5 );
			}
		}
		return new WP_Error( 'aib_not_ready', 'The screenshot is still being generated (last answer: ' . $last . '). Call screenshot again in about 30 seconds; the first capture of a page is slow. If it never finishes, the page may not be public.' );
	}

	/* ---------- search-replace ---------- */

	private static function sr_blocked() {
		if ( defined( 'AIB_DISABLE_ADMIN' ) && AIB_DISABLE_ADMIN ) {
			return new WP_Error( 'aib_disabled', 'Admin abilities are disabled by AIB_DISABLE_ADMIN in wp-config.php.' );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'aib_forbidden', 'Token owner must be an administrator.' );
		}
		return null;
	}

	/** Replace inside one value, including serialized data. Counts replacements. */
	private static function replace_in( $value, $s, $r, $sj, $rj, &$n, &$skipped ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $k => $v ) {
				$value[ $k ] = self::replace_in( $v, $s, $r, $sj, $rj, $n, $skipped );
			}
			return $value;
		}
		if ( ! is_string( $value ) ) {
			return $value;
		}
		if ( is_serialized( $value ) ) {
			if ( preg_match( '/(^|;|\{)[Oo]:\d+:"/', $value ) ) {
				$skipped++; // Contains objects; rewriting could break them.
				return $value;
			}
			$un = @unserialize( $value, array( 'allowed_classes' => false ) );
			if ( false === $un && 'b:0;' !== $value ) {
				$skipped++;
				return $value;
			}
			$before = $n;
			$new    = self::replace_in( $un, $s, $r, $sj, $rj, $n, $skipped );
			return $n > $before ? serialize( $new ) : $value;
		}
		$c = substr_count( $value, $s );
		if ( $c ) {
			$n    += $c;
			$value = str_replace( $s, $r, $value );
		}
		if ( $sj !== $s ) {
			$trim = ltrim( $value );
			if ( '' !== $trim && ( '{' === $trim[0] || '[' === $trim[0] ) ) {
				$c2 = substr_count( $value, $sj );
				if ( $c2 ) {
					$n    += $c2;
					$value = str_replace( $sj, $rj, $value );
				}
			}
		}
		return $value;
	}

	private static function sr_dir() {
		$dir = AIB_Abilities::backup_dir() . '/sr';
		wp_mkdir_p( $dir );
		return $dir;
	}

	public static function search_replace( $args ) {
		$err = self::sr_blocked();
		if ( $err ) {
			return $err;
		}
		global $wpdb;
		$search  = isset( $args['search'] ) ? (string) $args['search'] : '';
		$replace = isset( $args['replace'] ) ? (string) $args['replace'] : '';
		if ( strlen( $search ) < 3 ) {
			return new WP_Error( 'aib_args', 'The search text must be at least 3 characters.' );
		}
		if ( $search === $replace ) {
			return new WP_Error( 'aib_args', 'Search and replace are the same.' );
		}
		$dry   = ! isset( $args['dry_run'] ) || false !== $args['dry_run'];
		$scope = isset( $args['scope'] ) && is_array( $args['scope'] ) ? $args['scope'] : array( 'posts', 'postmeta' );
		$scope = array_values( array_intersect( array( 'posts', 'postmeta', 'options', 'comments' ), array_map( 'strval', $scope ) ) );
		if ( empty( $scope ) ) {
			return new WP_Error( 'aib_args', 'scope must include posts, postmeta, options or comments.' );
		}

		$sj = trim( (string) wp_json_encode( $search ), '"' );
		$rj = trim( (string) wp_json_encode( $replace ), '"' );

		$targets = array(
			'posts'    => array( $wpdb->posts, 'ID', array( 'post_title', 'post_content', 'post_excerpt' ), " AND post_type NOT IN ('revision','aib_skill')" ),
			'postmeta' => array( $wpdb->postmeta, 'meta_id', array( 'meta_value' ), " AND meta_key NOT IN ('_aib_elementor_prev')" ),
			'options'  => array( $wpdb->options, 'option_id', array( 'option_value' ), " AND option_name NOT LIKE 'aib\\_%' AND option_name NOT LIKE '\\_transient%' AND option_name NOT LIKE '\\_site\\_transient%' AND option_name NOT IN ('siteurl','home')" ),
			'comments' => array( $wpdb->comments, 'comment_ID', array( 'comment_content' ), '' ),
		);

		$like1   = '%' . $wpdb->esc_like( $search ) . '%';
		$like2   = '%' . $wpdb->esc_like( $sj ) . '%';
		$changes = array();
		$summary = array();
		$samples = array();
		$total   = 0;
		$skipped = 0;
		$bytes   = 0;

		foreach ( $scope as $key ) {
			list( $table, $pk, $cols, $extra ) = $targets[ $key ];
			$summary[ $key ]                   = array( 'rows' => 0, 'replacements' => 0 );
			foreach ( $cols as $col ) {
				$last = 0;
				do {
					// $extra holds literal LIKE patterns, so it is appended after prepare() to keep its % signs intact.
					$sql  = $wpdb->prepare( "SELECT `$pk` AS pk, `$col` AS val FROM `$table` WHERE `$pk` > %d AND (`$col` LIKE %s OR `$col` LIKE %s)", $last, $like1, $like2 ) . $extra . " ORDER BY `$pk` ASC LIMIT 200"; // phpcs:ignore WordPress.DB.PreparedSQL -- identifiers are internal constants.
					$rows = $wpdb->get_results( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL
					foreach ( (array) $rows as $row ) {
						$last = (int) $row->pk;
						$n    = 0;
						$new  = self::replace_in( $row->val, $search, $replace, $sj, $rj, $n, $skipped );
						if ( $n < 1 ) {
							continue;
						}
						$total                       += $n;
						$summary[ $key ]['rows']++;
						$summary[ $key ]['replacements'] += $n;
						$bytes                       += strlen( (string) $row->val ) + strlen( (string) $new );
						if ( count( $changes ) >= 2000 || $bytes > 20 * 1024 * 1024 ) {
							return new WP_Error( 'aib_too_broad', 'This would change too many rows to back up safely (limit 2000 rows or 20 MB). Use a longer search phrase or a narrower scope.' );
						}
						$changes[] = array( 'table' => $table, 'pk' => $pk, 'id' => $last, 'col' => $col, 'old' => $row->val, 'new' => $new, 'key' => $key );
						if ( count( $samples ) < 8 ) {
							$pos       = strpos( (string) $row->val, $search );
							$pos       = false === $pos ? 0 : $pos;
							$samples[] = array(
								'where'  => $key . '#' . $last . ' ' . $col,
								'before' => mb_substr( (string) $row->val, max( 0, $pos - 40 ), 120 ),
							);
						}
					}
				} while ( is_array( $rows ) && 200 === count( $rows ) );
			}
		}

		$result = array(
			'dry_run'                    => $dry,
			'replacements'               => $total,
			'rows_changed'               => count( $changes ),
			'by_scope'                   => $summary,
			'skipped_serialized_objects' => $skipped,
			'samples'                    => $samples,
		);
		if ( $dry ) {
			$result['next_step'] = 'If this looks right, call search-replace again with dry_run false and expected_replacements ' . $total . '.';
			return $result;
		}
		if ( ! isset( $args['expected_replacements'] ) || (int) $args['expected_replacements'] !== $total ) {
			return new WP_Error( 'aib_unconfirmed', 'Nothing was changed. This search would make ' . $total . ' replacements, but expected_replacements was ' . ( isset( $args['expected_replacements'] ) ? (int) $args['expected_replacements'] : 'missing' ) . '. Run a dry run and pass its count.' );
		}
		if ( 0 === $total ) {
			return $result;
		}

		// Save the old values first so the change can be undone.
		$backup = gmdate( 'Ymd-His' ) . '-' . wp_generate_password( 6, false, false );
		$rows   = array();
		foreach ( $changes as $c ) {
			$rows[] = array( 'table' => $c['table'], 'pk' => $c['pk'], 'id' => $c['id'], 'col' => $c['col'], 'old' => $c['old'], 'new_md5' => md5( (string) $c['new'] ) );
		}
		$file = self::sr_dir() . '/' . $backup . '.json';
		if ( false === file_put_contents( $file, wp_json_encode( array( 'search' => $search, 'replace' => $replace, 'rows' => $rows ) ) ) ) {
			return new WP_Error( 'aib_backup_failed', 'Could not save a backup, so nothing was changed.' );
		}
		foreach ( $changes as $c ) {
			$wpdb->update( $c['table'], array( $c['col'] => $c['new'] ), array( $c['pk'] => $c['id'] ) );
		}
		self::flush_caches();
		$result['backup'] = $backup;
		return $result;
	}

	private static function flush_caches() {
		wp_cache_flush();
		if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->files_manager ) ) {
			\Elementor\Plugin::$instance->files_manager->clear_cache();
		}
	}

	public static function undo_search_replace( $args ) {
		$err = self::sr_blocked();
		if ( $err ) {
			return $err;
		}
		global $wpdb;
		$name = isset( $args['backup'] ) ? (string) $args['backup'] : '';
		if ( ! preg_match( '/^\d{8}-\d{6}-[A-Za-z0-9]{6}$/', $name ) ) {
			return new WP_Error( 'aib_no_backup', 'Invalid backup name.' );
		}
		$file = self::sr_dir() . '/' . $name . '.json';
		if ( ! is_file( $file ) ) {
			return new WP_Error( 'aib_no_backup', 'Backup not found.' );
		}
		$data = json_decode( (string) file_get_contents( $file ), true );
		if ( ! is_array( $data ) || empty( $data['rows'] ) ) {
			return new WP_Error( 'aib_bad_backup', 'The backup file is unreadable.' );
		}
		$allowed = array( $wpdb->posts, $wpdb->postmeta, $wpdb->options, $wpdb->comments );
		$ok      = 0;
		$skipped = 0;
		foreach ( $data['rows'] as $r ) {
			if ( ! in_array( $r['table'], $allowed, true ) || ! preg_match( '/^[A-Za-z_]+$/', $r['pk'] . $r['col'] ) ) {
				$skipped++;
				continue;
			}
			$cur = $wpdb->get_var( $wpdb->prepare( "SELECT `{$r['col']}` FROM `{$r['table']}` WHERE `{$r['pk']}` = %d", (int) $r['id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( null !== $cur && md5( (string) $cur ) === $r['new_md5'] ) {
				$wpdb->update( $r['table'], array( $r['col'] => $r['old'] ), array( $r['pk'] => (int) $r['id'] ) );
				$ok++;
			} else {
				$skipped++;
			}
		}
		self::flush_caches();
		return array( 'restored_rows' => $ok, 'skipped_rows_changed_since' => $skipped );
	}
}
