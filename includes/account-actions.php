<?php
/**
 * Volunteer account: POST actions (withdraw, profile, delete). Router on init; PRG redirects with ?nvms_msg.
 */

defined( 'ABSPATH' ) || exit;

add_action( 'init', 'nvms_account_handle_post', 20 ); // after ACF (oblasti choices) and current user are ready

function nvms_account_redirect( $url ) {
	wp_safe_redirect( $url );
	exit;
}

function nvms_account_handle_post() {
	if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || empty( $_POST['nvms_account'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
		return;
	}
	// phpcs:disable WordPress.Security.NonceVerification -- verified below per action.
	$action = sanitize_key( wp_unslash( $_POST['nvms_account'] ) );
	$user   = wp_get_current_user();
	if ( ! in_array( $action, array( 'withdraw', 'profile', 'delete' ), true ) || ! $user->exists() || ! nvms_is_volunteer( $user ) ) {
		return;
	}
	$back = nvms_account_url( 'withdraw' === $action ? 'ponuky' : 'profil' );
	if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ?? '' ) ), 'nvms_' . $action ) ) {
		nvms_account_redirect( add_query_arg( 'nvms_msg', 'expired', $back ) );
		return;
	}
	if ( 'withdraw' === $action ) {
		$id = absint( $_POST['ponuka_id'] ?? 0 );
		nvms_account_redirect( add_query_arg( array( 'nvms_msg' => nvms_withdraw( $user->ID, $id ), 'nvms_p' => $id ), $back ) );
	}
	// phpcs:enable
}

function nvms_withdraw( $user_id, $ponuka_id ) {
	if ( 'ponuka' !== get_post_type( $ponuka_id ) || ! nvms_ponuka_is_current( $ponuka_id ) || ! nvms_remove_volunteer( $ponuka_id, $user_id ) ) {
		return 'withdraw_invalid';
	}
	nvms_notify_withdraw( $user_id, $ponuka_id );
	return 'withdrawn';
}

/** Plain-text mail to the ponuka coordinator. Failure is logged; the withdrawal stands. */
function nvms_notify_withdraw( $user_id, $ponuka_id ) {
	$to = sanitize_email( (string) get_post_meta( $ponuka_id, 'coordinator_email', true ) );
	$u  = get_userdata( $user_id );
	if ( ! $to || ! $u ) {
		return;
	}
	$name  = trim( $u->first_name . ' ' . $u->last_name );
	$name  = $name ? $name : $u->display_name;
	$title = get_the_title( $ponuka_id );
	$phone = (string) get_user_meta( $user_id, 'telephone', true );
	$body  = "Dobrý deň,\n\n"
		. sprintf( "dobrovoľník/čka %s sa odhlásil/a z ponuky „%s“.\n\n", $name, $title )
		. sprintf( "E-mail: %s\nTelefón: %s\n\n", $u->user_email, $phone ? $phone : '—' )
		. 'Táto správa bola odoslaná automaticky zo stránky ' . home_url( '/' );
	$headers = array( sprintf( 'Reply-To: %s <%s>', str_replace( array( "\r", "\n", '<', '>', ',' ), '', $name ), $u->user_email ) );
	if ( ! wp_mail( $to, 'Dobrovoľník sa odhlásil z ponuky ' . $title, $body, $headers ) ) {
		error_log( "nvms: withdraw mail failed (ponuka $ponuka_id, user $user_id)" ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
	}
}
