<?php
/**
 * E2E seed: test organization, 2 organization managers, 1 volunteer, 1 ponuka. Idempotent.
 *
 *   wp eval-file tests/e2e/seed.php            # seed (prints credentials JSON)
 *   wp eval-file tests/e2e/seed.php teardown   # remove everything it created
 *   php tests/e2e/seed.php [teardown]          # without WP-CLI (WP_LOAD=/path/to/wp-load.php if not in a standard install)
 *
 * Password: E2E_PASSWORD env var, else random (printed). Refuses to run on production.
 */

if ( ! defined( 'ABSPATH' ) ) {
	$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
	require getenv( 'WP_LOAD' ) ?: dirname( __DIR__, 5 ) . '/wp-load.php';
	$args = array_slice( $argv, 1 );
}

if ( 'production' === wp_get_environment_type() ) {
	fwrite( STDERR, "Refusing to seed a production site.\n" );
	exit( 1 );
}

const E2E_ORG    = 'E2E Test Organizácia';
const E2E_PONUKA = 'E2E Test Ponuka';
const E2E_USERS  = array(
	'e2e-manager1'  => array( 'um_custom_role_2', 'Organizácia', 'Manažér', 'Jeden' ),
	'e2e-manager2'  => array( 'um_custom_role_2', 'Organizácia', 'Manažér', 'Dva' ),
	'e2e-volunteer' => array( 'um_custom_role_1', 'Dobrovoľník', 'Dobrovoľník', 'Testovací' ),
);

function e2e_post_id( $type, $title ) {
	$ids = get_posts(
		array(
			'post_type'   => $type,
			'title'       => $title,
			'post_status' => 'any',
			'fields'      => 'ids',
			'numberposts' => 1,
		)
	);
	return $ids ? (int) $ids[0] : 0;
}

if ( in_array( 'teardown', $args ?? array(), true ) ) {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( array_keys( E2E_USERS ) as $login ) {
		$user = get_user_by( 'login', $login );
		if ( $user ) {
			if ( function_exists( 'nvms_table' ) ) {
				$wpdb->delete( nvms_table(), array( 'user_id' => $user->ID ) );
			}
			wp_delete_user( $user->ID );
		}
	}
	foreach ( array( array( 'ponuka', E2E_PONUKA ), array( 'organizacia', E2E_ORG ) ) as $p ) {
		while ( $id = e2e_post_id( $p[0], $p[1] ) ) {
			wp_delete_post( $id, true );
		}
	}
	echo "Teardown done.\n";
	return;
}

$password = getenv( 'E2E_PASSWORD' ) ?: wp_generate_password( 20, false );

// Organization.
$org_id = e2e_post_id( 'organizacia', E2E_ORG ) ?: wp_insert_post(
	array(
		'post_type'   => 'organizacia',
		'post_title'  => E2E_ORG,
		'post_status' => 'publish',
	)
);
update_field( 'organization_name', E2E_ORG, $org_id );
update_field( 'email', 'e2e-org@example.com', $org_id );
update_field( 'telefon', '+421900000000', $org_id );

// Users (example.com = undeliverable, safe for signup emails).
$out = array( 'organization_id' => $org_id );
foreach ( E2E_USERS as $login => list( $role, $rola, $first, $last ) ) {
	$user    = get_user_by( 'login', $login );
	$user_id = wp_insert_user(
		array(
			'ID'         => $user ? $user->ID : 0,
			'user_login' => $login,
			'user_email' => $login . '@example.com',
			'user_pass'  => $password,
			'first_name' => $first,
			'last_name'  => $last,
			'role'       => $role,
		)
	);
	if ( is_wp_error( $user_id ) ) {
		fwrite( STDERR, $login . ': ' . $user_id->get_error_message() . "\n" );
		exit( 1 );
	}
	update_user_meta( $user_id, 'rola', array( $rola ) );
	update_user_meta( $user_id, 'account_status', 'approved' ); // Ultimate Member.
	if ( 'um_custom_role_2' === $role ) {
		update_field( 'organization', array( $org_id ), 'user_' . $user_id ); // Links manager to org (ACL).
	}
	$out['users'][ $login ] = array(
		'id'       => $user_id,
		'email'    => $login . '@example.com',
		'password' => $password,
	);
}

// Ponuka owned by the organization, open for signup, volunteer NOT signed up (the e2e test does that).
$ponuka_id = e2e_post_id( 'ponuka', E2E_PONUKA ) ?: wp_insert_post(
	array(
		'post_type'   => 'ponuka',
		'post_title'  => E2E_PONUKA,
		'post_status' => 'publish',
		'post_author' => $out['users']['e2e-manager1']['id'],
	)
);
update_field( 'name', E2E_PONUKA, $ponuka_id );
update_field( 'organizacia', array( $org_id ), $ponuka_id );
update_field( 'od', wp_date( 'Ymd' ), $ponuka_id );
update_field( 'do', wp_date( 'Ymd', strtotime( '+1 year' ) ), $ponuka_id );
update_field( 'coordinator_name', 'Manažér Jeden', $ponuka_id );
update_field( 'coordinator_email', 'e2e-manager1@example.com', $ponuka_id );
update_field( 'pocet_dobrovolnikov', 5, $ponuka_id );
update_field( 'dobrovolnici', array(), $ponuka_id ); // Reseed = clean state.
if ( function_exists( 'nvms_table' ) ) {
	$GLOBALS['wpdb']->delete( nvms_table(), array( 'ponuka_id' => $ponuka_id ) );
}
$out['ponuka_id']  = $ponuka_id;
$out['ponuka_url'] = get_permalink( $ponuka_id );

echo wp_json_encode( $out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n";
