<?php
defined( 'ABSPATH' ) || exit;

/**
 * Page building abilities: Gutenberg blocks as structured data, and Elementor data.
 */
class AIB_Builder {

	public static function abilities() {
		$int  = array( 'type' => 'integer' );
		$text = array( 'type' => 'string' );

		return array(
			'list-block-types'  => array(
				'group'       => 'read',
				'description' => 'List registered Gutenberg block types (name, title, category). Use these names with set-blocks.',
				'schema'      => array( 'type' => 'object', 'properties' => array( 'search' => $text ) ),
				'callback'    => array( __CLASS__, 'list_block_types' ),
			),
			'get-blocks'        => array(
				'group'       => 'read',
				'description' => 'Read a post or page as a tree of Gutenberg blocks: name, attrs, innerContent (HTML strings with null where a child block goes), and inner (child blocks).',
				'schema'      => array( 'type' => 'object', 'properties' => array( 'id' => $int ), 'required' => array( 'id' ) ),
				'callback'    => array( __CLASS__, 'get_blocks' ),
			),
			'set-blocks'        => array(
				'group'       => 'content',
				'description' => 'Replace a post or page content with a block tree. Each block: name (e.g. core/paragraph), attrs (object), and either html (leaf blocks, the full inner HTML such as <p>Hello</p>) or open/close wrapper HTML plus inner (child blocks), e.g. core/group with open <div class="wp-block-group"> and close </div>. Easiest: call get-blocks first and edit what it returns.',
				'schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'id'     => $int,
						'blocks' => array( 'type' => 'array', 'items' => array( 'type' => 'object' ) ),
					),
					'required'   => array( 'id', 'blocks' ),
				),
				'callback'    => array( __CLASS__, 'set_blocks' ),
			),
			'get-elementor'     => array(
				'group'       => 'read',
				'description' => 'Read the Elementor layout (sections, columns, widgets) of a page as JSON. Needs Elementor to be active.',
				'schema'      => array( 'type' => 'object', 'properties' => array( 'id' => $int ), 'required' => array( 'id' ) ),
				'callback'    => array( __CLASS__, 'get_elementor' ),
			),
			'set-elementor'     => array(
				'group'       => 'content',
				'description' => 'Replace the Elementor layout of a page. "data" is the full array of elements as returned by get-elementor. The previous layout is kept so it can be restored with restore-elementor. Needs Elementor to be active.',
				'schema'      => array(
					'type'       => 'object',
					'properties' => array( 'id' => $int, 'data' => array( 'type' => 'array', 'items' => array( 'type' => 'object' ) ) ),
					'required'   => array( 'id', 'data' ),
				),
				'callback'    => array( __CLASS__, 'set_elementor' ),
			),
			'restore-elementor' => array(
				'group'       => 'content',
				'description' => 'Undo the last set-elementor on a page by restoring the layout it replaced.',
				'schema'      => array( 'type' => 'object', 'properties' => array( 'id' => $int ), 'required' => array( 'id' ) ),
				'callback'    => array( __CLASS__, 'restore_elementor' ),
			),
		);
	}

	/* ---------- Gutenberg ---------- */

	public static function list_block_types( $args ) {
		$search = isset( $args['search'] ) ? strtolower( (string) $args['search'] ) : '';
		$out    = array();
		foreach ( WP_Block_Type_Registry::get_instance()->get_all_registered() as $name => $type ) {
			$title = isset( $type->title ) ? (string) $type->title : '';
			if ( $search && false === strpos( strtolower( $name . ' ' . $title ), $search ) ) {
				continue;
			}
			$out[] = array(
				'name'     => $name,
				'title'    => $title,
				'category' => isset( $type->category ) ? $type->category : '',
				'attrs'    => array_keys( (array) $type->attributes ),
			);
			if ( count( $out ) >= 300 ) {
				break;
			}
		}
		return $out;
	}

	private static function simplify( $blocks ) {
		$out = array();
		foreach ( $blocks as $b ) {
			if ( empty( $b['blockName'] ) ) {
				// Whitespace between blocks.
				if ( '' === trim( (string) $b['innerHTML'] ) ) {
					continue;
				}
				$b['blockName'] = 'core/freeform';
			}
			$out[] = array(
				'name'         => $b['blockName'],
				'attrs'        => (object) $b['attrs'],
				'innerContent' => $b['innerContent'],
				'inner'        => self::simplify( $b['innerBlocks'] ),
			);
		}
		return $out;
	}

	public static function get_blocks( $args ) {
		$p = get_post( isset( $args['id'] ) ? (int) $args['id'] : 0 );
		if ( ! $p ) {
			return new WP_Error( 'aib_not_found', 'Post not found.' );
		}
		if ( ! current_user_can( 'read_post', $p->ID ) ) {
			return new WP_Error( 'aib_forbidden', 'Token owner cannot read this post.' );
		}
		return array( 'id' => $p->ID, 'title' => $p->post_title, 'blocks' => self::simplify( parse_blocks( $p->post_content ) ) );
	}

	/**
	 * Turn the simplified tree back into WordPress block arrays.
	 *
	 * @return array|WP_Error
	 */
	private static function build( $list, $depth, &$count ) {
		if ( $depth > 10 ) {
			return new WP_Error( 'aib_too_deep', 'Blocks are nested more than 10 levels.' );
		}
		$out = array();
		foreach ( (array) $list as $b ) {
			if ( ! is_array( $b ) || empty( $b['name'] ) || ! is_string( $b['name'] ) ) {
				return new WP_Error( 'aib_bad_block', 'Every block needs a name.' );
			}
			if ( ++$count > 500 ) {
				return new WP_Error( 'aib_too_many', 'More than 500 blocks.' );
			}
			$name = $b['name'];
			if ( ! preg_match( '#^[a-z0-9-]+/[a-z0-9-]+$#', $name ) ) {
				return new WP_Error( 'aib_bad_block', 'Invalid block name: ' . $name );
			}
			if ( 'core/freeform' !== $name && ! WP_Block_Type_Registry::get_instance()->is_registered( $name ) ) {
				return new WP_Error( 'aib_bad_block', 'Block type is not registered: ' . $name . '. Use list-block-types.' );
			}
			$attrs = isset( $b['attrs'] ) && is_array( $b['attrs'] ) ? $b['attrs'] : array();
			$inner = ! empty( $b['inner'] ) ? self::build( $b['inner'], $depth + 1, $count ) : array();
			if ( is_wp_error( $inner ) ) {
				return $inner;
			}

			if ( isset( $b['innerContent'] ) && is_array( $b['innerContent'] ) ) {
				$content = array();
				$slots   = 0;
				foreach ( $b['innerContent'] as $piece ) {
					if ( null === $piece ) {
						$content[] = null;
						$slots++;
					} else {
						$content[] = AIB_Abilities::clean_html( (string) $piece );
					}
				}
				if ( $slots !== count( $inner ) ) {
					return new WP_Error( 'aib_bad_block', $name . ': innerContent has ' . $slots . ' empty slots but ' . count( $inner ) . ' child blocks.' );
				}
			} elseif ( $inner ) {
				$content = array( AIB_Abilities::clean_html( isset( $b['open'] ) ? (string) $b['open'] : '' ) );
				foreach ( $inner as $i => $unused ) {
					$content[] = null;
					if ( $i < count( $inner ) - 1 ) {
						$content[] = "\n\n";
					}
				}
				$content[] = AIB_Abilities::clean_html( isset( $b['close'] ) ? (string) $b['close'] : '' );
			} else {
				$content = array( AIB_Abilities::clean_html( isset( $b['html'] ) ? (string) $b['html'] : '' ) );
			}

			$out[] = array(
				'blockName'    => 'core/freeform' === $name ? null : $name,
				'attrs'        => $attrs,
				'innerBlocks'  => $inner,
				'innerHTML'    => implode( '', array_filter( $content, 'is_string' ) ),
				'innerContent' => $content,
			);
		}
		return $out;
	}

	public static function set_blocks( $args ) {
		$id = isset( $args['id'] ) ? (int) $args['id'] : 0;
		if ( ! $id || ! get_post( $id ) ) {
			return new WP_Error( 'aib_not_found', 'Post not found.' );
		}
		if ( ! current_user_can( 'edit_post', $id ) ) {
			return new WP_Error( 'aib_forbidden', 'Token owner cannot edit this post.' );
		}
		if ( ! isset( $args['blocks'] ) || ! is_array( $args['blocks'] ) ) {
			return new WP_Error( 'aib_args', 'blocks must be an array.' );
		}
		$count  = 0;
		$blocks = self::build( $args['blocks'], 0, $count );
		if ( is_wp_error( $blocks ) ) {
			return $blocks;
		}
		$markup = serialize_blocks( $blocks );
		$res    = wp_update_post( wp_slash( array( 'ID' => $id, 'post_content' => $markup ) ), true );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return array( 'id' => $id, 'blocks' => $count, 'bytes' => strlen( $markup ) );
	}

	/** Used by the ghost-mode preview: the markup set-blocks would save, or an error string. */
	public static function preview_markup( $args ) {
		$count  = 0;
		$blocks = self::build( isset( $args['blocks'] ) ? $args['blocks'] : array(), 0, $count );
		return is_wp_error( $blocks ) ? $blocks : serialize_blocks( $blocks );
	}

	/* ---------- Elementor ---------- */

	private static function elementor_check( $id, $cap ) {
		if ( ! defined( 'ELEMENTOR_VERSION' ) ) {
			return new WP_Error( 'aib_no_elementor', 'Elementor is not active on this site.' );
		}
		if ( ! $id || ! get_post( $id ) ) {
			return new WP_Error( 'aib_not_found', 'Post not found.' );
		}
		if ( ! current_user_can( $cap, $id ) ) {
			return new WP_Error( 'aib_forbidden', 'Token owner lacks permission for this post.' );
		}
		return null;
	}

	public static function get_elementor( $args ) {
		$id  = isset( $args['id'] ) ? (int) $args['id'] : 0;
		$err = self::elementor_check( $id, 'read_post' );
		if ( $err ) {
			return $err;
		}
		$raw = get_post_meta( $id, '_elementor_data', true );
		if ( ! is_string( $raw ) || '' === $raw ) {
			return new WP_Error( 'aib_not_elementor', 'This page has no Elementor layout.' );
		}
		if ( strlen( $raw ) > 300000 ) {
			return new WP_Error( 'aib_too_big', 'The Elementor layout is over 300 KB, which is too large to return.' );
		}
		$data = json_decode( $raw, true );
		return null === $data ? new WP_Error( 'aib_bad_json', 'Stored Elementor data is not valid JSON.' ) : array( 'id' => $id, 'data' => $data );
	}

	private static function valid_elements( $list, $depth = 0 ) {
		if ( $depth > 20 || ! is_array( $list ) ) {
			return false;
		}
		foreach ( $list as $el ) {
			if ( ! is_array( $el ) || empty( $el['id'] ) || empty( $el['elType'] ) ) {
				return false;
			}
			if ( isset( $el['elements'] ) && ! self::valid_elements( $el['elements'], $depth + 1 ) ) {
				return false;
			}
		}
		return true;
	}

	public static function set_elementor( $args ) {
		$id  = isset( $args['id'] ) ? (int) $args['id'] : 0;
		$err = self::elementor_check( $id, 'edit_post' );
		if ( $err ) {
			return $err;
		}
		$data = isset( $args['data'] ) ? $args['data'] : null;
		if ( is_string( $data ) ) {
			$data = json_decode( $data, true );
		}
		if ( ! is_array( $data ) || ! self::valid_elements( $data ) ) {
			return new WP_Error( 'aib_bad_data', 'data must be an array of Elementor elements, each with "id" and "elType".' );
		}
		$json = wp_json_encode( $data );
		if ( strlen( $json ) > 600000 ) {
			return new WP_Error( 'aib_too_big', 'The layout is over 600 KB.' );
		}
		$prev = get_post_meta( $id, '_elementor_data', true );
		if ( is_string( $prev ) && '' !== $prev ) {
			update_post_meta( $id, '_aib_elementor_prev', wp_slash( $prev ) );
		}
		update_post_meta( $id, '_elementor_data', wp_slash( $json ) );
		update_post_meta( $id, '_elementor_edit_mode', 'builder' );
		if ( ! get_post_meta( $id, '_elementor_template_type', true ) ) {
			update_post_meta( $id, '_elementor_template_type', 'wp-page' );
		}
		self::elementor_clear( $id );
		return array( 'id' => $id, 'bytes' => strlen( $json ), 'previous_saved' => (bool) $prev );
	}

	public static function restore_elementor( $args ) {
		$id  = isset( $args['id'] ) ? (int) $args['id'] : 0;
		$err = self::elementor_check( $id, 'edit_post' );
		if ( $err ) {
			return $err;
		}
		$prev = get_post_meta( $id, '_aib_elementor_prev', true );
		if ( ! is_string( $prev ) || '' === $prev ) {
			return new WP_Error( 'aib_no_backup', 'No earlier layout is saved for this page.' );
		}
		$cur = get_post_meta( $id, '_elementor_data', true );
		update_post_meta( $id, '_elementor_data', wp_slash( $prev ) );
		update_post_meta( $id, '_aib_elementor_prev', wp_slash( (string) $cur ) );
		self::elementor_clear( $id );
		return array( 'id' => $id, 'restored' => true );
	}

	private static function elementor_clear( $id ) {
		delete_post_meta( $id, '_elementor_css' );
		if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->files_manager ) ) {
			\Elementor\Plugin::$instance->files_manager->clear_cache();
		}
		clean_post_cache( $id );
	}
}
