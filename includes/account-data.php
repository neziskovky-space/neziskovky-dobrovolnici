<?php
/**
 * Volunteer account: data helpers (no output, no side effects except nvms_remove_volunteer).
 */

defined( 'ABSPATH' ) || exit;

const NVMS_VOLUNTEER_ROLE   = 'um_custom_role_1';
const NVMS_GENDERS          = array( 'muž', 'žena', 'iné', 'nechcem uviesť' ); // same options as the UM registration form
const NVMS_OKRESY           = array( 'Bratislava I', 'Bratislava II', 'Bratislava III', 'Bratislava IV', 'Bratislava V', 'Malacky', 'Pezinok', 'Senec', 'iné' );
const NVMS_NEWSLETTER_LABEL = 'Súhlasím so zasielaním noviniek'; // UM stores the checkbox as array( label )
const NVMS_OBLASTI_FIELD    = 'field_65b38234a880e'; // ACF select "oblasti_dobrovolnictva" on ponuka

function nvms_is_volunteer( $user = null ) {
	$user = null === $user ? wp_get_current_user() : $user;
	return $user instanceof WP_User && in_array( NVMS_VOLUNTEER_ROLE, (array) $user->roles, true );
}

/** Sort date (Ymd): event start, else event end, else signup deadline. */
function nvms_ponuka_date( $id ) {
	foreach ( array( 'konanie_od', 'konanie_do', 'do' ) as $key ) {
		$v = (string) get_post_meta( $id, $key, true );
		if ( '' !== $v ) {
			return $v;
		}
	}
	return '';
}

/**
 * Event date set → current until it passes (any status: the archive job drafts ponuky when signups close).
 * No event date → current while published.
 */
function nvms_ponuka_is_current( $id ) {
	$event = (string) get_post_meta( $id, 'konanie_do', true );
	if ( '' === $event ) {
		$event = (string) get_post_meta( $id, 'konanie_od', true );
	}
	if ( '' !== $event ) {
		return $event >= current_time( 'Ymd' );
	}
	return 'publish' === get_post_status( $id );
}

/** @return array{current: WP_Post[], past: WP_Post[]} */
function nvms_user_ponuky( $user_id ) {
	global $wpdb;
	$user_id = (int) $user_id;
	// LIKE is only a prefilter (serialized array); exact membership checked below.
	$ids = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT DISTINCT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID
			WHERE p.post_type = 'ponuka' AND p.post_status NOT IN ('trash','auto-draft') AND m.meta_key = 'dobrovolnici'
			AND ( m.meta_value LIKE %s OR m.meta_value LIKE %s )",
			'%' . $wpdb->esc_like( '"' . $user_id . '"' ) . '%',
			'%' . $wpdb->esc_like( 'i:' . $user_id . ';' ) . '%'
		)
	);
	$out = array( 'current' => array(), 'past' => array() );
	foreach ( $ids as $id ) {
		if ( in_array( $user_id, nvms_ids( get_post_meta( $id, 'dobrovolnici', true ) ), true ) ) {
			$out[ nvms_ponuka_is_current( $id ) ? 'current' : 'past' ][] = get_post( $id );
		}
	}
	usort(
		$out['current'],
		function ( $a, $b ) {
			return strcmp( nvms_ponuka_date( $a->ID ) ?: '99999999', nvms_ponuka_date( $b->ID ) ?: '99999999' );
		}
	);
	usort(
		$out['past'],
		function ( $a, $b ) {
			return strcmp( nvms_ponuka_date( $b->ID ), nvms_ponuka_date( $a->ID ) );
		}
	);
	return $out;
}

/** @return array{state: string, url?: string} none = no email sent yet, open = can rate, done = answered. */
function nvms_feedback_status( $user_id, $ponuka_id ) {
	global $wpdb;
	$t   = nvms_table();
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT token, sent_at, responded_at FROM $t WHERE user_id = %d AND ponuka_id = %d", $user_id, $ponuka_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	if ( ! $row || ! $row->sent_at ) {
		return array( 'state' => 'none' );
	}
	if ( $row->responded_at ) {
		return array( 'state' => 'done' );
	}
	if ( ! (int) get_option( 'nvms_page_id' ) ) {
		return array( 'state' => 'none' ); // get_permalink( 0 ) falls back to the global $post
	}
	return array(
		'state' => 'open',
		'url'   => add_query_arg( 't', $row->token, get_permalink( (int) get_option( 'nvms_page_id' ) ) ),
	);
}

/** Choices of the existing ponuka field, so volunteer interests and ponuky share one list (BDC edits it in ACF). */
function nvms_oblasti_choices() {
	$field   = function_exists( 'acf_get_field' ) ? acf_get_field( NVMS_OBLASTI_FIELD ) : null;
	$choices = $field && ! empty( $field['choices'] ) ? array_keys( (array) $field['choices'] ) : array();
	return array_values( (array) apply_filters( 'nvms_oblasti_choices', $choices ) );
}

/** 0–100: first name, last name, email, phone, gender, ≥1 oblasť, okres. */
function nvms_profile_completeness( $user_id ) {
	$u = get_userdata( $user_id );
	if ( ! $u ) {
		return 0;
	}
	$items = array(
		$u->first_name,
		$u->last_name,
		$u->user_email,
		get_user_meta( $user_id, 'telephone', true ),
		get_user_meta( $user_id, 'volunteer_gender', true ),
		array_filter( (array) get_user_meta( $user_id, 'nvms_oblasti', true ) ),
		get_user_meta( $user_id, 'nvms_okres', true ),
	);
	return (int) round( 100 * count( array_filter( $items ) ) / count( $items ) );
}

/** Removes the volunteer from a ponuka and drops their not-yet-sent feedback email. False if not signed up. */
function nvms_remove_volunteer( $ponuka_id, $user_id ) {
	global $wpdb;
	$ids = nvms_ids( get_post_meta( $ponuka_id, 'dobrovolnici', true ) );
	if ( ! in_array( (int) $user_id, $ids, true ) ) {
		return false;
	}
	update_post_meta( $ponuka_id, 'dobrovolnici', array_map( 'strval', array_values( array_diff( $ids, array( (int) $user_id ) ) ) ) ); // ACF user field format
	$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . nvms_table() . ' WHERE user_id = %d AND ponuka_id = %d AND sent_at IS NULL', $user_id, $ponuka_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	return true;
}
