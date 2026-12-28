<?php
/**
 * Classic Editor: a module that swaps the block editor for the classic one on every post type.
 *
 * It also covers any screen where the block editor is off (this module, or a theme that edits a page with fields):
 * the tabs of the Weavit side panel (inc/editor-panel.php) only exist in the block editor, so here the same fields
 * are shown in an ordinary box under the text. Both save to the same place, so switching back loses nothing.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( bootg_module_enabled( 'classic-editor' ) ) {
	add_filter( 'use_block_editor_for_post_type', '__return_false', 100 );
}

/** The side panel's tabs that are plain fields. The block navigator tab has no meaning here. */
function weavit_classic_tabs( $post_type ) {
	return array_filter( apply_filters( 'weavit_editor_panel_tabs', array(), $post_type ), function ( $tab ) {
		return ! empty( $tab['fields'] );
	} );
}

add_action( 'add_meta_boxes', function ( $post_type ) {
	if ( post_type_exists( $post_type ) && weavit_classic_tabs( $post_type ) ) {
		// Back-compat boxes are left out of the block editor, which has the side panel.
		add_meta_box( 'weavit_classic_fields', 'Weavit', 'weavit_classic_render', $post_type, 'normal', 'default', array( '__back_compat_meta_box' => true ) );
	}
} );

function weavit_classic_render( $post ) {
	wp_nonce_field( 'weavit_classic_fields', 'weavit_classic_nonce' );
	foreach ( weavit_classic_tabs( $post->post_type ) as $tab ) {
		echo '<h3 style="margin:16px 0 4px;">' . esc_html( $tab['label'] ) . '</h3>';
		foreach ( $tab['fields'] as $key => $field ) {
			$name  = 'weavit_classic[' . $key . ']';
			$id    = 'weavit-classic-' . $key;
			$value = get_post_meta( $post->ID, $key, true );
			echo '<p>';
			if ( 'checkbox' === $field['type'] ) {
				printf( '<label><input type="checkbox" name="%s" value="1" %s> %s</label>', esc_attr( $name ), checked( ! empty( $value ), true, false ), esc_html( $field['label'] ) );
			} else {
				printf( '<label for="%s"><strong>%s</strong></label><br>', esc_attr( $id ), esc_html( $field['label'] ) );
				if ( 'textarea' === $field['type'] ) {
					printf( '<textarea class="widefat" rows="3" id="%s" name="%s">%s</textarea>', esc_attr( $id ), esc_attr( $name ), esc_textarea( $value ) );
				} else {
					printf( '<input class="widefat" type="%s" id="%s" name="%s" value="%s">', 'url' === $field['type'] ? 'url' : 'text', esc_attr( $id ), esc_attr( $name ), esc_attr( $value ) );
				}
			}
			if ( ! empty( $field['help'] ) ) {
				echo '<br><span class="description">' . esc_html( $field['help'] ) . '</span>';
			}
			echo '</p>';
		}
	}
}

add_action( 'save_post', function ( $post_id, $post ) {
	if ( ! isset( $_POST['weavit_classic_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['weavit_classic_nonce'] ), 'weavit_classic_fields' ) ) {
		return;
	}
	if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
		return;
	}
	if ( (int) ( $_POST['post_ID'] ?? 0 ) !== $post_id ) {
		return; // Another post saved during the same request.
	}
	$sent = (array) ( $_POST['weavit_classic'] ?? array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- update_post_meta() cleans each one with its registered callback.
	foreach ( weavit_classic_tabs( $post->post_type ) as $tab ) {
		foreach ( $tab['fields'] as $key => $field ) {
			$value = 'checkbox' === $field['type'] ? ! empty( $sent[ $key ] ) : ( is_string( $sent[ $key ] ?? null ) ? $sent[ $key ] : '' );
			if ( '' === $value || false === $value ) {
				delete_post_meta( $post_id, $key );
			} else {
				update_post_meta( $post_id, $key, $value );
			}
		}
	}
}, 10, 2 );
