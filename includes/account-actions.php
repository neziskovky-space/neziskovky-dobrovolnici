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
		if ( ! empty( $_POST['nvms_back_ponuka'] ) && 'ponuka' === get_post_type( $id ) ) {
			$back = get_permalink( $id ); // withdrawn from the ponuka page itself
		}
		nvms_account_redirect( add_query_arg( array( 'nvms_msg' => nvms_withdraw( $user->ID, $id ), 'nvms_p' => $id ), $back ) );
	} elseif ( 'profile' === $action ) {
		if ( ! nvms_save_profile( $user->ID, wp_unslash( $_POST ) ) ) {
			nvms_account_redirect( add_query_arg( 'nvms_msg', 'saved', $back ) );
		} // else: errors kept in nvms_profile_state(), page renders the form again
	} elseif ( 'delete' === $action ) {
		$ok = nvms_delete_account( $user->ID, (string) wp_unslash( $_POST['confirm_email'] ?? '' ) );
		nvms_account_redirect( add_query_arg( 'nvms_msg', $ok ? 'deleted' : 'delete_invalid', $ok ? nvms_account_url() : $back ) );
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
	$title = get_post_field( 'post_title', $ponuka_id );
	$phone = (string) get_user_meta( $user_id, 'telephone', true );
	$body  = "Dobrý deň,\n\n"
		. sprintf( "dobrovoľník/čka %s sa odhlásil/a z ponuky „%s“.\n\n", $name, $title )
		. sprintf( "E-mail: %s\nTelefón: %s\n\n", $u->user_email, $phone ? $phone : '—' )
		. 'Táto správa bola odoslaná automaticky zo stránky ' . home_url( '/' );
	$clean   = trim( str_replace( array( "\r", "\n", '<', '>', ',' ), '', $name ) );
	$headers = array( sprintf( 'Reply-To: %s <%s>', '' === $clean ? $u->user_email : $clean, $u->user_email ) );
	if ( ! wp_mail( $to, 'Dobrovoľník sa odhlásil z ponuky ' . $title, $body, $headers ) ) {
		error_log( "nvms: withdraw mail failed (ponuka $ponuka_id, user $user_id)" ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
	}
}

/** Request-scoped form state for re-rendering after validation errors. */
function nvms_profile_state( $set = null ) {
	static $state = array( 'errors' => array(), 'input' => array() );
	if ( null !== $set ) {
		$state = $set;
	}
	return $state;
}

function nvms_profile_clean( array $raw ) {
	$gender = (string) ( $raw['volunteer_gender'] ?? '' );
	$okres  = (string) ( $raw['okres'] ?? '' );
	return array(
		'first_name'       => sanitize_text_field( (string) ( $raw['first_name'] ?? '' ) ),
		'last_name'        => sanitize_text_field( (string) ( $raw['last_name'] ?? '' ) ),
		'user_email'       => sanitize_email( (string) ( $raw['user_email'] ?? '' ) ),
		'telephone'        => sanitize_text_field( (string) ( $raw['telephone'] ?? '' ) ),
		'volunteer_gender' => in_array( $gender, NVMS_GENDERS, true ) ? $gender : '',
		'oblasti'          => array_values( array_intersect( nvms_oblasti_choices(), array_map( 'strval', (array) ( $raw['oblasti'] ?? array() ) ) ) ),
		'okres'            => in_array( $okres, NVMS_OKRESY, true ) ? $okres : '',
		'newsletter'       => ! empty( $raw['newsletter'] ),
	);
}

/** @return array Field => error message. Empty = saved. */
function nvms_save_profile( $user_id, array $raw ) {
	$v = nvms_profile_clean( $raw );
	$e = array();
	foreach ( array( 'first_name' => 'Vyplňte meno.', 'last_name' => 'Vyplňte priezvisko.', 'telephone' => 'Vyplňte telefón.' ) as $key => $message ) {
		if ( '' === $v[ $key ] ) {
			$e[ $key ] = $message;
		}
	}
	$owner = $v['user_email'] ? email_exists( $v['user_email'] ) : false;
	if ( ! is_email( $v['user_email'] ) ) {
		$e['user_email'] = 'Zadajte platný e-mail.';
	} elseif ( $owner && (int) $owner !== (int) $user_id ) {
		$e['user_email'] = 'Tento e-mail už používa iný účet.';
	}
	if ( ! $e ) {
		$r = wp_update_user( array( 'ID' => $user_id, 'first_name' => $v['first_name'], 'last_name' => $v['last_name'], 'user_email' => $v['user_email'] ) ); // WP notifies the old address on email change
		if ( is_wp_error( $r ) ) {
			$e['user_email'] = $r->get_error_message();
		}
	}
	if ( $e ) {
		nvms_profile_state( array( 'errors' => $e, 'input' => $v ) );
		return $e;
	}
	update_user_meta( $user_id, 'telephone', $v['telephone'] );
	update_user_meta( $user_id, 'volunteer_gender', $v['volunteer_gender'] );
	update_user_meta( $user_id, 'nvms_oblasti', $v['oblasti'] );
	update_user_meta( $user_id, 'nvms_okres', $v['okres'] );
	update_user_meta( $user_id, 'newsletter', $v['newsletter'] ? array( NVMS_NEWSLETTER_LABEL ) : array() ); // UM checkbox format
	if ( function_exists( 'UM' ) && method_exists( UM()->user(), 'remove_cache' ) ) {
		UM()->user()->remove_cache( $user_id );
	}
	return array();
}

/**
 * GDPR self-delete. Sent/answered feedback rows stay (statistics) with the orphaned user ID —
 * UNIQUE(user_id, ponuka_id) rules out zeroing it; after deletion the ID identifies no one.
 */
function nvms_delete_account( $user_id, $typed_email ) {
	$user = get_userdata( $user_id );
	if ( ! $user || ! nvms_is_volunteer( $user ) || is_super_admin( $user_id ) || user_can( $user, 'manage_options' ) || 0 !== strcasecmp( trim( $typed_email ), $user->user_email ) ) {
		return false;
	}
	if ( get_posts( array( 'author' => $user_id, 'post_type' => array( 'ponuka', 'organizacia', 'post', 'page' ), 'post_status' => array_keys( get_post_stati() ), 'numberposts' => 1, 'fields' => 'ids' ) ) ) {
		return false; // would reassign/delete authored content; count_user_posts() ignores drafts
	}
	$list = nvms_user_ponuky( $user_id );
	foreach ( array_merge( $list['current'], $list['past'] ) as $ponuka ) {
		nvms_remove_volunteer( $ponuka->ID, $user_id );
	}
	wp_logout();
	require_once ABSPATH . 'wp-admin/includes/user.php';
	if ( is_multisite() ) {
		require_once ABSPATH . 'wp-admin/includes/ms.php';
		if ( count( get_blogs_of_user( $user_id, true ) ) > 1 ) { // also a member elsewhere in the network (archived sites count): leave this site only
			return ! is_wp_error( remove_user_from_blog( $user_id, get_current_blog_id() ) );
		}
		return wpmu_delete_user( $user_id );
	}
	return wp_delete_user( $user_id );
}
