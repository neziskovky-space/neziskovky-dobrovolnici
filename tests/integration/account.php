<?php
/**
 * Integration test: volunteer account page (Môj účet). Real WordPress, creates and cleans its own data.
 *
 *   WP_LOAD=/path/to/wp-load.php php -d zend.assertions=1 -d assert.exception=1 tests/integration/account.php
 */

$_SERVER['HTTP_HOST']      = $_SERVER['HTTP_HOST'] ?? 'localhost';
$_SERVER['REQUEST_METHOD'] = 'GET';
require getenv( 'WP_LOAD' ) ?: dirname( __DIR__, 5 ) . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/user.php';
if ( is_multisite() ) {
	require_once ABSPATH . 'wp-admin/includes/ms.php';
}

if ( '1' !== ini_get( 'zend.assertions' ) ) {
	fwrite( STDERR, "Run with -d zend.assertions=1 -d assert.exception=1\n" );
	exit( 1 );
}

function ok( $name ) {
	echo "  ✓ $name\n";
}

$pf = 'neziskovky-dobrovolnici/neziskovky-dobrovolnici.php';
if ( ! is_plugin_active( $pf ) ) {
	assert( ! is_wp_error( activate_plugin( $pf ) ), 'activate' );
}

global $wpdb;
$t = nvms_table();

$mails = array();
add_filter(
	'pre_wp_mail',
	function ( $null, $atts ) use ( &$mails ) {
		$mails[] = $atts;
		return true;
	},
	10,
	2
);
$redirect = '';
add_filter(
	'wp_redirect',
	function ( $location ) use ( &$redirect ) {
		$redirect = $location;
		throw new Exception( 'redirect' );
	}
);
add_filter( 'send_auth_cookies', '__return_false' );
add_filter(
	'nvms_oblasti_choices',
	function () {
		return array( 'Zvieratá', 'Seniori' );
	}
);
$opt_enabled = get_option( 'nvms_account_enabled' );

$users = array();
$mkuser = function ( $login, $role, $first = '', $last = '' ) use ( &$users ) {
	$id = wp_insert_user( array( 'user_login' => $login, 'user_email' => "$login@example.com", 'user_pass' => wp_generate_password(), 'role' => $role, 'first_name' => $first, 'last_name' => $last ) );
	assert( ! is_wp_error( $id ), "user $login" );
	$users[] = $id;
	return $id;
};
$vol   = $mkuser( 'nvms-acc-v', 'um_custom_role_1', 'Mária', 'Nová' );
$other = $mkuser( 'nvms-acc-o', 'um_custom_role_1', 'Iný', 'Dobrovoľník' );
$coord = $mkuser( 'nvms-acc-c', 'um_custom_role_2' );

$posts = array();
$day   = function ( $offset ) {
	return gmdate( 'Ymd', time() + $offset * DAY_IN_SECONDS );
};
$mk = function ( $title, $status, array $meta, array $volunteers ) use ( &$posts ) {
	$id = wp_insert_post( array( 'post_type' => 'ponuka', 'post_title' => $title, 'post_status' => $status ) );
	foreach ( $meta as $k => $v ) {
		update_post_meta( $id, $k, $v );
	}
	update_post_meta( $id, 'dobrovolnici', array_map( 'strval', $volunteers ) ); // also records feedback rows (signups.php)
	$posts[] = $id;
	return $id;
};
$org = wp_insert_post( array( 'post_type' => 'organizacia', 'post_title' => 'Acc Org', 'post_status' => 'publish' ) );

$open      = $mk( 'Acc Open', 'publish', array( 'do' => $day( 30 ), 'organizacia' => array( (string) $org ), 'coordinator_name' => 'Jana K', 'coordinator_email' => 'k@example.com' ), array( $vol, $other ) );
$nodate    = $mk( 'Acc Nodate', 'publish', array(), array( $vol ) );
$event     = $mk( 'Acc Event', 'draft', array( 'do' => $day( -30 ), 'konanie_od' => $day( 10 ) ), array( $vol ) );
$closed    = $mk( 'Acc Closed', 'draft', array( 'do' => $day( -30 ) ), array( $vol ) );
$eventpast = $mk( 'Acc Eventpast', 'publish', array( 'konanie_do' => $day( -20 ) ), array( $vol ) );
$notmine   = $mk( 'Acc Notmine', 'publish', array(), array( $other ) );

$titles = function ( array $list ) {
	return array_map( 'get_the_title', $list );
};

try {
	// Data.
	assert( nvms_is_volunteer( get_userdata( $vol ) ) && ! nvms_is_volunteer( get_userdata( $coord ) ), 'role check' );
	$l = nvms_user_ponuky( $vol );
	assert( array( 'Acc Event', 'Acc Open', 'Acc Nodate' ) === $titles( $l['current'] ), 'current: ' . implode( ',', $titles( $l['current'] ) ) );
	assert( array( 'Acc Eventpast', 'Acc Closed' ) === $titles( $l['past'] ), 'past: ' . implode( ',', $titles( $l['past'] ) ) );
	ok( 'signups split into Aktuálne / Minulé (event date, status), sorted, other users excluded' );

	assert( 'none' === nvms_feedback_status( $vol, $closed )['state'], 'not sent' );
	$wpdb->update( $t, array( 'sent_at' => current_time( 'mysql', true ) ), array( 'user_id' => $vol, 'ponuka_id' => $closed ) );
	$fb    = nvms_feedback_status( $vol, $closed );
	$token = $wpdb->get_var( $wpdb->prepare( "SELECT token FROM $t WHERE user_id=%d AND ponuka_id=%d", $vol, $closed ) );
	assert( 'open' === $fb['state'] && false !== strpos( $fb['url'], $token ), 'open with token link' );
	$wpdb->update( $t, array( 'responded_at' => current_time( 'mysql', true ) ), array( 'user_id' => $vol, 'ponuka_id' => $closed ) );
	assert( 'done' === nvms_feedback_status( $vol, $closed )['state'], 'answered' );
	ok( 'feedback state: none → Ohodnotiť (token link) → Ohodnotené' );

	assert( 43 === nvms_profile_completeness( $vol ), 'names + email = 3/7, got ' . nvms_profile_completeness( $vol ) );
	ok( 'profile completeness counts 7 items' );

	// Page + rendering.
	assert( (bool) get_permalink( get_option( 'nvms_account_page_id' ) ), 'account page created' );
	assert( has_shortcode( get_post_field( 'post_content', (int) get_option( 'nvms_account_page_id' ) ), 'nvms_ucet' ), 'account page is ours, not an unrelated /moj-ucet/' );
	$page_id = (int) get_option( 'nvms_account_page_id' );
	delete_option( 'nvms_account_page_id' );
	nvms_maybe_create_account_page();
	nvms_maybe_create_account_page();
	assert( $page_id === (int) get_option( 'nvms_account_page_id' ), 'page reused via shortcode lookup' );
	assert( 1 === count( get_posts( array( 'post_type' => 'page', 'post_status' => 'publish', 's' => '[nvms_ucet]', 'numberposts' => -1, 'fields' => 'ids' ) ) ), 'exactly one account page' );
	assert( false !== strpos( nvms_account_url( 'profil' ), 'tab=profil' ), 'url helper' );
	wp_set_current_user( $vol );
	$_GET = array();
	$html = nvms_render_account();
	foreach ( array( 'Mária Nová', 'Acc Open', 'Acc Event', 'Zrušiť prihlásenie', 'Jana K', 'k@example.com', 'Acc Org', 'Aktuálne (3)', 'Minulé (2)', 'Doplniť profil' ) as $needle ) {
		assert( false !== strpos( $html, $needle ), "current view has $needle" );
	}
	assert( false === strpos( $html, 'Acc Closed' ) && false === strpos( $html, 'Acc Notmine' ), 'current view excludes past + others' );
	$_GET = array( 'view' => 'past' );
	$html = nvms_render_account();
	assert( false !== strpos( $html, 'Acc Closed' ) && false !== strpos( $html, 'Ohodnotené' ) && false === strpos( $html, 'Zrušiť prihlásenie' ), 'past view' );
	wp_set_current_user( $coord );
	assert( false !== strpos( nvms_render_account(), 'administrácie' ), 'coordinator pointed to wp-admin' );
	wp_set_current_user( 0 );
	$_GET = array( 'nvms_msg' => 'deleted' );
	assert( false !== strpos( nvms_render_account(), 'Váš účet bol zrušený' ), 'logged-out deleted notice' );
	$_GET = array();
	ok( 'account page: sidebar card, current/past lists, coordinator contact, non-volunteers redirected to admin' );

	// Withdraw.
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$post = function ( array $data ) use ( &$redirect ) {
		$redirect = '';
		$_POST    = $data;
		try {
			nvms_account_handle_post();
		} catch ( Exception $e ) {
			assert( 'redirect' === $e->getMessage() );
		}
		return $redirect;
	};
	wp_set_current_user( $vol );
	$n   = count( $mails );
	$loc = $post( array( 'nvms_account' => 'withdraw', 'ponuka_id' => (string) $open, '_wpnonce' => wp_create_nonce( 'nvms_withdraw' ) ) );
	assert( false !== strpos( $loc, 'nvms_msg=withdrawn' ) && false !== strpos( $loc, "nvms_p=$open" ), 'redirect with notice' );
	assert( array( $other ) === nvms_ids( get_post_meta( $open, 'dobrovolnici', true ) ), 'removed, other volunteer kept' );
	assert( null === $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $t WHERE user_id=%d AND ponuka_id=%d", $vol, $open ) ), 'pending feedback dropped' );
	assert( count( $mails ) === $n + 1, 'one mail' );
	$m = end( $mails );
	assert( 'k@example.com' === $m['to'] && false !== strpos( $m['subject'], 'Acc Open' ) && false !== strpos( $m['message'], 'Mária Nová' ), 'coordinator mail' );
	assert( false !== strpos( implode( "\n", (array) $m['headers'] ), 'Reply-To: Mária Nová <nvms-acc-v@example.com>' ), 'reply-to volunteer' );

	$loc = $post( array( 'nvms_account' => 'withdraw', 'ponuka_id' => (string) $closed, '_wpnonce' => wp_create_nonce( 'nvms_withdraw' ) ) );
	assert( false !== strpos( $loc, 'withdraw_invalid' ) && in_array( $vol, nvms_ids( get_post_meta( $closed, 'dobrovolnici', true ) ), true ), 'past ponuka refused' );
	$loc = $post( array( 'nvms_account' => 'withdraw', 'ponuka_id' => (string) $nodate, '_wpnonce' => 'bad' ) );
	assert( false !== strpos( $loc, 'nvms_msg=expired' ) && in_array( $vol, nvms_ids( get_post_meta( $nodate, 'dobrovolnici', true ) ), true ), 'bad nonce: no change' );
	wp_set_current_user( $coord );
	assert( '' === $post( array( 'nvms_account' => 'withdraw', 'ponuka_id' => (string) $nodate, '_wpnonce' => wp_create_nonce( 'nvms_withdraw' ) ) ), 'non-volunteer ignored' );
	wp_set_current_user( $vol );
	ok( 'withdraw: removed, feedback email cancelled, coordinator notified; past / bad nonce / non-volunteer refused' );

	// Profile.
	$profile = array(
		'nvms_account'     => 'profile',
		'_wpnonce'         => wp_create_nonce( 'nvms_profile' ),
		'first_name'       => '',
		'last_name'        => 'Nová',
		'user_email'       => 'nvms-acc-o@example.com', // taken by $other
		'telephone'        => '0905 123 456',
		'volunteer_gender' => 'žena',
		'oblasti'          => array( 'Seniori', '<b>Hack</b>' ),
		'okres'            => 'Senec',
		'newsletter'       => '1',
	);
	assert( '' === $post( $profile ), 'invalid: no redirect' );
	$state = nvms_profile_state();
	assert( isset( $state['errors']['first_name'], $state['errors']['user_email'] ) && 'Nová' === $state['input']['last_name'], 'errors + kept input' );
	assert( 'nvms-acc-v@example.com' === get_userdata( $vol )->user_email, 'nothing saved' );
	$_GET = array( 'tab' => 'profil' );
	assert( false !== strpos( nvms_render_account(), 'Tento e-mail už používa iný účet' ), 'error rendered' );
	nvms_profile_state( array( 'errors' => array(), 'input' => array() ) );

	$profile['first_name'] = 'Mária';
	$profile['user_email'] = 'nvms-acc-v2@example.com';
	$loc                   = $post( $profile );
	clean_user_cache( $vol );
	$u = get_userdata( $vol );
	assert( false !== strpos( $loc, 'nvms_msg=saved' ) && 'nvms-acc-v2@example.com' === $u->user_email, 'saved email' );
	assert( array( 'Seniori' ) === get_user_meta( $vol, 'nvms_oblasti', true ) && 'Senec' === get_user_meta( $vol, 'nvms_okres', true ), 'oblasti filtered, okres' );
	assert( array( NVMS_NEWSLETTER_LABEL ) === get_user_meta( $vol, 'newsletter', true ) && 'žena' === get_user_meta( $vol, 'volunteer_gender', true ), 'UM formats' );
	assert( 100 === nvms_profile_completeness( $vol ), 'complete' );
	unset( $profile['newsletter'] );
	$post( $profile );
	assert( array() === get_user_meta( $vol, 'newsletter', true ), 'newsletter off' );
	$_GET = array();
	ok( 'profile: validation keeps input, duplicate email refused, saves UM-compatible meta, oblasti limited to choices' );

	// Switch: login redirect + menu label.
	$item = (object) array( 'ID' => 999999, 'title' => 'Prihlásenie', 'url' => home_url( '/prihlasenie/' ) );
	update_option( 'nvms_account_enabled', 0 );
	assert( '/' === apply_filters( 'um_login_redirect_url', '/', $vol ), 'off: redirect unchanged' );
	assert( 'Prihlásenie' === apply_filters( 'wp_nav_menu_objects', array( clone $item ), new stdClass() )[0]->title, 'off: menu unchanged' );
	update_option( 'nvms_account_enabled', 1 );
	assert( nvms_account_url() === apply_filters( 'um_login_redirect_url', '/', $vol ), 'on: volunteer → account' );
	assert( '/' === apply_filters( 'um_login_redirect_url', '/', $coord ), 'on: coordinator unchanged' );
	$menu = apply_filters( 'wp_nav_menu_objects', array( clone $item ), new stdClass() );
	assert( 'Môj účet' === $menu[0]->title && nvms_account_url() === $menu[0]->url, 'on: menu label for volunteer' );
	$um_item = (object) array( 'ID' => 999998, 'title' => 'Môj účet', 'type' => 'post_type', 'object_id' => 4242, 'url' => home_url( '/account/' ) );
	if ( function_exists( 'UM' ) ) { // UM isn't installed in CI
		$um_keep = UM()->options()->get( 'core_account' );
		UM()->options()->update( 'core_account', 4242 );
		assert( nvms_account_url() === apply_filters( 'wp_nav_menu_objects', array( $um_item ), new stdClass() )[0]->url, 'on: UM account item → our page' );
		UM()->options()->update( 'core_account', $um_keep );
	}
	ok( 'switch: login redirect + menu label only when on, only for volunteers' );

	// Hardening.
	wp_set_current_user( $vol );
	$keep = get_option( 'nvms_account_page_id' );
	update_option( 'nvms_account_page_id', 0 );
	assert( '' === nvms_account_url(), 'no page: empty url' );
	assert( '/' === apply_filters( 'um_login_redirect_url', '/', $vol ), 'no page: redirect unchanged' );
	update_option( 'nvms_account_page_id', $keep );
	assert( ! nvms_is_volunteer( false ), 'false is not the current user' );
	$_GET = array( 'nvms_msg' => 'withdrawn', 'nvms_p' => (string) $closed );
	assert( false === strpos( nvms_account_notice(), 'Acc Closed' ), 'draft title not leaked' );
	$_GET = array();
	$loc = $post( array( 'nvms_account' => 'withdraw', 'ponuka_id' => (string) $notmine, '_wpnonce' => wp_create_nonce( 'nvms_withdraw' ) ) );
	assert( false !== strpos( $loc, 'withdraw_invalid' ) && array( $other ) === nvms_ids( get_post_meta( $notmine, 'dobrovolnici', true ) ), 'not signed up: refused, untouched' );
	ok( 'hardening: no-page guards, is_volunteer(false), draft title, withdraw ownership' );

	// Delete account (last: removes $vol).
	$adm = $mkuser( 'nvms-acc-a', 'administrator' );
	get_userdata( $adm )->add_role( 'um_custom_role_1' );
	assert( ! nvms_delete_account( $adm, 'nvms-acc-a@example.com' ) && get_userdata( $adm ), 'admin+volunteer refused' );
	$author = $mkuser( 'nvms-acc-p', 'um_custom_role_1' );
	$apost  = wp_insert_post( array( 'post_type' => 'organizacia', 'post_status' => 'draft', 'post_title' => 'Acc Author', 'post_author' => $author ) );
	assert( ! nvms_delete_account( $author, 'nvms-acc-p@example.com' ) && get_userdata( $author ), 'author of posts not deletable' );
	wp_delete_post( $apost, true );
	$loc =$post( array( 'nvms_account' => 'delete', '_wpnonce' => wp_create_nonce( 'nvms_delete' ), 'confirm_email' => 'wrong@example.com' ) );
	assert( false !== strpos( $loc, 'delete_invalid' ) && get_userdata( $vol ), 'wrong email refused' );
	$loc = $post( array( 'nvms_account' => 'delete', '_wpnonce' => wp_create_nonce( 'nvms_delete' ), 'confirm_email' => 'NVMS-ACC-V2@example.com' ) );
	clean_user_cache( $vol );
	assert( false !== strpos( $loc, 'nvms_msg=deleted' ) && ! get_userdata( $vol ), 'user deleted' );
	assert( ! in_array( $vol, nvms_ids( get_post_meta( $nodate, 'dobrovolnici', true ) ), true ) && ! in_array( $vol, nvms_ids( get_post_meta( $closed, 'dobrovolnici', true ) ), true ), 'removed from ponuky' );
	assert( null === $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $t WHERE user_id=%d AND sent_at IS NULL", $vol ) ), 'unsent feedback dropped' );
	assert( '1' === $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $t WHERE user_id=%d AND ponuka_id=%d", $vol, $closed ) ), 'answered feedback kept for stats' );
	assert( 0 === get_current_user_id(), 'logged out' );
	ok( 'delete account: email confirmation, removed from ponuky, answered feedback kept, logged out' );

	echo "ALL OK\n";
} finally {
	foreach ( $posts as $id ) {
		$wpdb->delete( $t, array( 'ponuka_id' => $id ) );
		wp_delete_post( $id, true );
	}
	wp_delete_post( $org, true );
	foreach ( $users as $u ) {
		if ( get_userdata( $u ) ) {
			is_multisite() ? wpmu_delete_user( $u ) : wp_delete_user( $u );
		}
	}
	update_option( 'nvms_account_enabled', $opt_enabled );
}
