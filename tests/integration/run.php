<?php
/**
 * Integration test against a real WordPress (CI or local). Creates its own data and cleans up.
 *
 *   WP_LOAD=/path/to/wp-load.php php -d zend.assertions=1 -d assert.exception=1 tests/integration/run.php
 *
 * No real mail is sent: wp_mail is captured via pre_wp_mail.
 */

$_SERVER['HTTP_HOST']      = $_SERVER['HTTP_HOST'] ?? 'localhost';
$_SERVER['REQUEST_METHOD'] = 'GET';
require getenv( 'WP_LOAD' ) ?: dirname( __DIR__, 5 ) . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/user.php';

assert( 1 === 1 ) ; // fails loudly below if assertions are off
if ( ! ini_get( 'zend.assertions' ) || '1' !== ini_get( 'zend.assertions' ) ) {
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
require_once NVMS_DIR . 'includes/admin.php';

global $wpdb;
$t = nvms_table();

// Install.
assert( $wpdb->get_var( "SHOW TABLES LIKE '$t'" ) === $t, 'table' );
assert( (bool) get_permalink( get_option( 'nvms_page_id' ) ), 'feedback page' );
assert( (bool) wp_next_scheduled( 'nvms_send_feedback_emails' ), 'cron' );
ok( 'install: table, page, cron' );

// Lazy re-install (multisite: activation hook may not run on a site).
wp_clear_scheduled_hook( 'nvms_send_feedback_emails' );
nvms_ensure_cron();
assert( (bool) wp_next_scheduled( 'nvms_send_feedback_emails' ), 'cron self-heal' );
ok( 'cron re-created when missing' );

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
$opt_auto = get_option( 'nvms_auto_from' );

$users = array();
foreach ( array( 'nvms-test-a', 'nvms-test-b' ) as $login ) {
	$users[] = wp_insert_user( array( 'user_login' => $login, 'user_email' => "$login@example.com", 'user_pass' => wp_generate_password(), 'first_name' => 'Test' ) );
}
list( $u1, $u2 ) = $users;
$org = wp_insert_post( array( 'post_type' => 'organizacia', 'post_title' => 'Test Org', 'post_status' => 'draft' ) );
$p   = wp_insert_post( array( 'post_type' => 'ponuka', 'post_title' => 'Test Ponuka', 'post_status' => 'draft' ) );
update_post_meta( $p, 'organizacia', array( (string) $org ) );

try {
	// Signup recording.
	update_post_meta( $p, 'dobrovolnici', array( (string) $u1 ) );          // add path
	update_post_meta( $p, 'dobrovolnici', array( (string) $u1, $u2 ) );     // update path, only u2 new
	update_post_meta( $p, 'dobrovolnici', array( (string) $u1, $u2 ) );     // unchanged
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t WHERE ponuka_id=%d ORDER BY id", $p ) );
	assert( 2 === count( $rows ), 'two signups' );
	assert( 'Test Org' === $rows[0]->org_name && 'Test Ponuka' === $rows[0]->ponuka_title && $rows[0]->signed_at, 'snapshot + date' );
	ok( 'signups recorded once each, with ponuka, organization and date' );

	// Sending rules.
	update_option( 'nvms_auto_from', '2999-01-01' );
	$wpdb->query( $wpdb->prepare( "UPDATE $t SET signed_at = %s WHERE id=%d", gmdate( 'Y-m-d H:i:s', time() - 31 * DAY_IN_SECONDS ), $rows[0]->id ) );
	nvms_send_due_emails();
	assert( ! nvms_get_by_token( $rows[0]->token )->sent_at, 'gate' );
	ok( 'nothing sent before the start date' );

	update_option( 'nvms_auto_from', '2000-01-01' );
	nvms_send_due_emails();
	nvms_send_due_emails();
	$r0 = nvms_get_by_token( $rows[0]->token );
	$r1 = nvms_get_by_token( $rows[1]->token );
	assert( $r0->sent_at && ! $r0->send_error, 'due sent: ' . $r0->send_error );
	assert( ! $r1->sent_at, 'fresh not sent' );
	assert( 1 === count( $mails ), 'exactly one mail' );
	ok( '30+ days old → one email; fresh signup → none; no duplicates' );

	// Daily cap: one sent in last 24h, cap 1 → second due row waits.
	update_option( 'nvms_daily_limit', 1 );
	$wpdb->query( $wpdb->prepare( "UPDATE $t SET signed_at = %s WHERE id=%d", gmdate( 'Y-m-d H:i:s', time() - 31 * DAY_IN_SECONDS ), $rows[1]->id ) );
	nvms_send_due_emails();
	assert( ! nvms_get_by_token( $rows[1]->token )->sent_at && 1 === count( $mails ), 'cap holds' );
	$wpdb->query( $wpdb->prepare( "UPDATE $t SET signed_at = NOW() WHERE id=%d", $rows[1]->id ) );
	ok( 'daily cap: nothing beyond the 24h limit' );

	// Email content.
	$m = $mails[0];
	assert( 'nvms-test-a@example.com' === $m['to'], 'recipient' );
	assert( false !== strpos( $m['message'], get_bloginfo( 'name' ) ), 'site name in email' );
	assert( false !== strpos( $m['message'], get_option( 'nvms_color_brand', NVMS_COLOR_BRAND ) ), 'brand colour in email' );
	assert( false !== strpos( $m['message'], 'Test Ponuka' ) && false !== strpos( $m['message'], 'Test Org' ), 'ponuka + org' );
	assert( 6 === substr_count( $m['message'], $r0->token ), '6 rating links' );
	ok( 'email: site name, brand colour, ponuka, organization, 6 links' );

	// Feedback page + saving.
	$_GET = array( 't' => $r0->token, 'r' => '1' );
	$html = nvms_render_feedback();
	assert( false !== strpos( $html, 'nevenoval' ) && false !== strpos( $html, 'contact_ok' ), 'unhappy form' );
	$_GET = array( 't' => 'bogus', 'r' => '1' );
	assert( false !== strpos( nvms_render_feedback(), 'neplatný' ), 'invalid token' );
	ok( 'feedback page: reasons for unhappy, invalid link rejected' );

	$_SERVER['REQUEST_METHOD'] = 'POST';
	add_filter(
		'wp_redirect',
		function () {
			throw new Exception( 'redirect' );
		}
	);
	$post = function ( $data ) {
		$_POST = $data;
		try {
			nvms_handle_feedback_post();
		} catch ( Exception $e ) {
			assert( 'redirect' === $e->getMessage() );
		}
	};
	$post( array( 'nvms_token' => $r0->token, 'rating' => '1', 'reasons' => array( 'nevenoval', 'neozvali', 'x' ), 'comment' => '=cmd <b>hi</b>', 'contact_ok' => '1' ) );
	$r0 = nvms_get_by_token( $r0->token );
	assert( 1 === (int) $r0->rating && 'nevenoval' === $r0->reasons && 1 === (int) $r0->contact_ok && '=cmd hi' === $r0->comment, 'saved' );
	ok( 'answer saved; unknown reasons dropped; HTML stripped' );

	$post( array( 'nvms_token' => $r1->token, 'rating' => '0', 'reasons' => array( 'plany' ), 'contact_ok' => '1' ) );
	$r1 = nvms_get_by_token( $r1->token );
	assert( 0 === (int) $r1->rating && 'plany' === $r1->reasons && 0 === (int) $r1->contact_ok, 'no-show' );
	ok( 'no-show: own reasons, contact checkbox ignored' );

	// Admin helpers.
	assert( "'=cmd" === nvms_csv_safe( '=cmd' ) && 'ok' === nvms_csv_safe( 'ok' ), 'csv injection' );
	$d = nvms_row_display( $r0 );
	assert( 'Nikto sa mi nevenoval' === $d['reasons'] && 'Veľmi nespokojný/á' === $d['rating'], 'labels' );
	ok( 'CSV formula injection neutralised, labels resolved' );

	// One-time year send (backfill) is idempotent.
	$wpdb->delete( $t, array( 'ponuka_id' => $p ) );
	assert( nvms_record_signup( $u1, $p, 'backfill' ), 'backfill insert' );
	assert( ! nvms_record_signup( $u1, $p, 'backfill' ), 'backfill no dupe' );
	assert( null === $wpdb->get_var( $wpdb->prepare( "SELECT signed_at FROM $t WHERE ponuka_id=%d", $p ) ), 'backfill date unknown' );
	ok( 'backfill: one row per signup, date unknown' );

	echo "ALL OK\n";
} finally {
	$wpdb->delete( $t, array( 'ponuka_id' => $p ) );
	wp_delete_post( $p, true );
	wp_delete_post( $org, true );
	foreach ( $users as $u ) {
		wp_delete_user( $u );
	}
	update_option( 'nvms_auto_from', $opt_auto );
	delete_option( 'nvms_daily_limit' );
}
