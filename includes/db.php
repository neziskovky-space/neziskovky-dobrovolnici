<?php
/**
 * Storage: one row per (volunteer, ponuka) signup, holding the email state and the feedback answer.
 */

defined( 'ABSPATH' ) || exit;

const NVMS_DB_VERSION = '1';

function nvms_table() {
	global $wpdb;
	return $wpdb->prefix . 'nvms_feedback';
}

function nvms_install_table() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	$table   = nvms_table();
	$collate = $wpdb->get_charset_collate();

	// All datetimes are UTC.
	dbDelta(
		"CREATE TABLE $table (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		token char(32) NOT NULL,
		user_id bigint(20) unsigned NOT NULL,
		ponuka_id bigint(20) unsigned NOT NULL,
		ponuka_title varchar(255) NOT NULL DEFAULT '',
		org_id bigint(20) unsigned NOT NULL DEFAULT 0,
		org_name varchar(255) NOT NULL DEFAULT '',
		source varchar(10) NOT NULL DEFAULT 'signup',
		signed_at datetime DEFAULT NULL,
		sent_at datetime DEFAULT NULL,
		send_error varchar(255) NOT NULL DEFAULT '',
		rating tinyint(1) DEFAULT NULL,
		reasons varchar(255) NOT NULL DEFAULT '',
		comment text NULL,
		contact_ok tinyint(1) NOT NULL DEFAULT 0,
		responded_at datetime DEFAULT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY token (token),
		UNIQUE KEY user_ponuka (user_id,ponuka_id),
		KEY sent_at (sent_at)
		) $collate;"
	);

	update_option( 'nvms_db_version', NVMS_DB_VERSION, false );
}

/**
 * Store a signup. Ponuka and organization names are snapshotted so exports survive later edits/deletes.
 *
 * @param string $source 'signup' (live, dated now) or 'backfill' (historical, date unknown).
 * @return bool True if a new row was inserted.
 */
function nvms_record_signup( $user_id, $ponuka_id, $source = 'signup' ) {
	global $wpdb;

	$orgs   = array_filter( array_map( 'intval', (array) get_post_meta( $ponuka_id, 'organizacia', true ) ) );
	$org_id = $orgs ? reset( $orgs ) : 0;

	return (bool) $wpdb->query(
		$wpdb->prepare(
			'INSERT IGNORE INTO ' . nvms_table() . ' (token, user_id, ponuka_id, ponuka_title, org_id, org_name, source, signed_at)
			VALUES (%s, %d, %d, %s, %d, %s, %s, NULLIF(%s, \'\'))',
			bin2hex( random_bytes( 16 ) ),
			$user_id,
			$ponuka_id,
			get_post_field( 'post_title', $ponuka_id ),
			$org_id,
			$org_id ? get_post_field( 'post_title', $org_id ) : '',
			$source,
			'signup' === $source ? current_time( 'mysql', true ) : ''
		)
	);
}

function nvms_get_by_token( $token ) {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . nvms_table() . ' WHERE token = %s', $token ) );
}

/** Rating value => label. 0 = did not attend. Order is the order of buttons in the email. */
function nvms_ratings() {
	return array(
		5 => 'Veľmi spokojný/á',
		4 => 'Spokojný/á',
		3 => 'Ani-ani',
		2 => 'Nespokojný/á',
		1 => 'Veľmi nespokojný/á',
		0 => 'Nakoniec som sa nezúčastnil/a',
	);
}

/** Reasons offered for a rating; empty = comment only. */
function nvms_reasons( $rating ) {
	if ( 0 === $rating ) {
		return array(
			'neozvali' => 'Organizácia sa neozvala',
			'plany'    => 'Zmenili sa mi plány',
			'zrusena'  => 'Aktivita sa zrušila alebo presunula',
			'ine'      => 'Iné',
		);
	}
	if ( $rating <= 2 ) {
		return array(
			'nevenoval'   => 'Nikto sa mi nevenoval',
			'malo_info'   => 'Mal/a som málo informácií',
			'nezodpoveda' => 'Aktivita nezodpovedala popisu',
			'bezpecie'    => 'Necítil/a som sa tam dobre alebo bezpečne',
			'ine'         => 'Iné',
		);
	}
	return array();
}
