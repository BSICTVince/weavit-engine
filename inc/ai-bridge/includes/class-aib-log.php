<?php
defined( 'ABSPATH' ) || exit;

/**
 * Small ring-buffer activity log stored in a non-autoloaded option.
 */
class AIB_Log {
	const OPTION = 'aib_log';
	const MAX    = 200;

	public static function add( $token_label, $ability, $ok, $note = '' ) {
		$log = get_option( self::OPTION, array() );
		if ( ! is_array( $log ) ) {
			$log = array();
		}
		array_unshift(
			$log,
			array(
				'time'    => time(),
				'token'   => $token_label,
				'ability' => $ability,
				'ok'      => (bool) $ok,
				'note'    => mb_substr( (string) $note, 0, 200 ),
				'ip'      => self::ip(),
			)
		);
		$log = array_slice( $log, 0, self::MAX );
		update_option( self::OPTION, $log, false );
	}

	public static function all() {
		$log = get_option( self::OPTION, array() );
		return is_array( $log ) ? $log : array();
	}

	public static function clear() {
		update_option( self::OPTION, array(), false );
	}

	public static function ip() {
		return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	}
}
