<?php
/**
 * Records the signup date. The signup itself lives in the ponuka's ACF field `dobrovolnici`
 * (written by the "Volunteers Management" snippet); we watch that meta and log newly added users.
 */

defined( 'ABSPATH' ) || exit;

add_filter( 'add_post_metadata', 'nvms_watch_dobrovolnici', 10, 4 );
add_filter( 'update_post_metadata', 'nvms_watch_dobrovolnici', 10, 4 );

function nvms_watch_dobrovolnici( $check, $post_id, $meta_key, $value ) {
	if ( 'dobrovolnici' !== $meta_key || 'ponuka' !== get_post_type( $post_id ) ) {
		return $check;
	}

	$old = nvms_ids( get_post_meta( $post_id, 'dobrovolnici', true ) );
	foreach ( array_diff( nvms_ids( $value ), $old ) as $user_id ) {
		nvms_record_signup( $user_id, $post_id );
	}

	return $check; // Never short-circuit the save.
}

function nvms_ids( $value ) {
	return array_values( array_filter( array_map( 'intval', (array) maybe_unserialize( $value ) ) ) );
}
