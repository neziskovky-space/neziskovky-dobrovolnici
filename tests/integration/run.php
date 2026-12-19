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
	assert( false !== strpos( $m['message'], 'Dobrý deň, Test!' ) && false !== strpos( $m['message'], 'Nedávno ste sa prihlásili' ), 'greeting + live intro' );
	assert( false !== strpos( $m['message'], 'nám pomôže zlepšovať' ) && false !== strpos( $m['message'], 'Ako hodnotíte svoju dobrovoľnícku skúsenosť?' ) && false === strpos( $m['message'], 'organizáciám' ), 'copy' );
	// No first name → plain greeting, never the username. One-time send → "V roku X".
	$users[] = $u3 = wp_insert_user( array( 'user_login' => 'jana.novak92', 'user_email' => 'nvms-test-c@example.com', 'user_pass' => wp_generate_password() ) );
	nvms_send_feedback_email( (object) array( 'token' => 'x', 'user_id' => $u3, 'ponuka_title' => 'P', 'org_name' => 'O', 'source' => 'backfill' ) );
	$m3 = end( $mails )['message'];
	array_pop( $mails );
	assert( false !== strpos( $m3, 'Dobrý deň!' ) && false === strpos( $m3, 'jana.novak92' ), 'no username in greeting' );
	assert( false !== strpos( $m3, 'V roku ' . nvms_backfill_year() . ' ste sa prihlásili' ), 'one-time intro' );
	ok( 'email: site name, brand colour, ponuka, organization, 6 links, greeting (first name or none), year intro, copy' );

	// Feedback page + saving.
	$_GET = array( 't' => $r0->token, 'r' => '1' );
	$html = nvms_render_feedback();
	assert( false !== strpos( $html, 'nevenoval' ) && false !== strpos( $html, 'contact_ok' ), 'unhappy form' );
	$_GET = array( 't' => 'bogus', 'r' => '1' );
	assert( false !== strpos( nvms_render_feedback(), 'neplatný' ), 'invalid token' );
	$_GET = array( 't' => $r0->token );
	$html = nvms_render_feedback();
	assert( false !== strpos( $html, 'Ako hodnotíte' ) && false !== strpos( $html, 'r=1' ), 'rating chooser without r' );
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
	$alert = end( $mails );
	assert( NVMS_ALERT_EMAIL === $alert['to'] && false !== strpos( $alert['message'], 'Môžeme kontaktovať: Áno' ) && false !== strpos( $alert['message'], 'Test Ponuka' ), 'alert on contact_ok' );
	ok( 'alert email to BDC when contact requested' );
	$_GET = array( 't' => $r0->token, 'done' => '1' );
	assert( false !== strpos( nvms_render_feedback(), 'Pozrieť dobrovoľnícke ponuky' ) || ! nvms_offers_url(), 'offers link' );
	update_option( 'nvms_offers_url', 'https://example.com/ponuky/' );
	assert( false !== strpos( nvms_render_feedback(), 'https://example.com/ponuky/' ), 'offers link setting' );
	delete_option( 'nvms_offers_url' );
	ok( 'thank-you page links to ponuky' );

	$n = count( $mails );
	$post( array( 'nvms_token' => $r1->token, 'rating' => '0', 'reasons' => array( 'plany' ), 'contact_ok' => '1' ) );
	$r1 = nvms_get_by_token( $r1->token );
	assert( 0 === (int) $r1->rating && 'plany' === $r1->reasons && 0 === (int) $r1->contact_ok, 'no-show' );
	assert( count( $mails ) === $n, 'no alert without contact/safety' );
	$post( array( 'nvms_token' => $r1->token, 'rating' => '0', 'reasons' => array( 'neozvali' ), 'contact_ok' => '1' ) );
	assert( 1 === (int) nvms_get_by_token( $r1->token )->contact_ok && count( $mails ) === $n + 1, 'no-show org silent → contact + alert' );
	$post( array( 'nvms_token' => $r0->token, 'rating' => '2', 'reasons' => array( 'bezpecie' ) ) );
	assert( false !== strpos( end( $mails )['message'], 'bezpečne' ), 'alert on unsafe' );
	ok( 'no-show: own reasons; contact only when org did not reply; alerts on contact / unsafe only' );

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

	// Access control (moved from the snippet).
	assert( function_exists( 'nvms_ajax_signup' ), 'snippet code loaded (deactivate the Code Snippets copies locally)' );
	$org2    = wp_insert_post( array( 'post_type' => 'organizacia', 'post_title' => 'Other Org', 'post_status' => 'draft' ) );
	$p2      = wp_insert_post( array( 'post_type' => 'ponuka', 'post_title' => 'Other Ponuka', 'post_status' => 'draft', 'post_author' => $u1 ) );
	$users[] = $m = wp_insert_user( array( 'user_login' => 'nvms-test-m', 'user_email' => 'nvms-test-m@example.com', 'user_pass' => wp_generate_password(), 'role' => 'um_custom_role_2' ) );
	update_post_meta( $p2, 'organizacia', array( (string) $org2 ) );
	update_user_meta( $m, 'organization', array( (string) $org ) );
	nvms_add_caps();
	clean_user_cache( $m );
	assert( user_can( $m, 'edit_post', $p ) && user_can( $m, 'edit_post', $org ), 'manager edits own org + its ponuka' );
	assert( ! user_can( $m, 'edit_post', $p2 ) && ! user_can( $m, 'edit_post', $org2 ), 'not other org' );
	assert( ! user_can( $m, 'delete_post', $p ), 'cannot delete others ponuka' );
	assert( array( $p ) === nvms_visible_ids( $m, 'ponuka' ), 'admin list filtered' );
	ok( 'access: manager edits own org + its ponuky only, cannot delete, list filtered' );

	// Signup (AJAX send_email): Brevo mocked.
	$reqs = array();
	$code = 400;
	add_filter(
		'pre_http_request',
		function ( $pre, $args, $url ) use ( &$reqs, &$code ) {
			$reqs[] = array( 'url' => $url, 'args' => $args, 'body' => json_decode( $args['body'], true ) );
			return array( 'response' => array( 'code' => $code, 'message' => '' ), 'body' => '{}', 'headers' => array(), 'cookies' => array() );
		},
		10,
		3
	);
	add_filter( 'wp_doing_ajax', '__return_true' );
	add_filter( 'wp_die_ajax_handler', function () { return function () { throw new Exception( 'die' ); }; } );
	update_option( 'nvms_brevo_api_key', 'test-key' );
	update_post_meta( $p, 'coordinator_email', 'koord@example.com' );
	delete_post_meta( $p, 'dobrovolnici' );
	$wpdb->delete( $t, array( 'ponuka_id' => $p ) );
	wp_set_current_user( $u2 );
	$signup = function () use ( $p ) {
		$_POST = array( 'opportunity' => (string) $p, 'security_nonce' => wp_create_nonce( 'send_email_nonce' ) );
		$_REQUEST = $_POST;
		ob_start();
		try {
			nvms_ajax_signup();
		} catch ( Exception $e ) {
			assert( 'die' === $e->getMessage() );
		}
		return json_decode( ob_get_clean(), true );
	};
	$res = $signup();
	assert( false === $res['success'] && ! get_post_meta( $p, 'dobrovolnici', true ), 'brevo fail → not signed up' );
	$code = 201;
	$reqs = array();
	$res  = $signup();
	assert( true === $res['success'] && array( $u2 ) === nvms_ids( get_post_meta( $p, 'dobrovolnici', true ) ), 'signed up' );
	assert( 2 === count( $reqs ) && 'test-key' === $reqs[0]['args']['headers']['api-key'] && false !== $reqs[0]['args']['sslverify'], 'brevo calls' );
	$to = wp_list_pluck( $reqs[0]['body']['to'], 'email' );
	assert( in_array( 'koord@example.com', $to, true ) && 1 === $reqs[0]['body']['templateId'], 'coordinator email' );
	assert( 'Test Org' === $reqs[1]['body']['params']['organization'] && 6 === $reqs[1]['body']['templateId'], 'volunteer email with org name' );
	assert( 'signup' === $wpdb->get_var( $wpdb->prepare( "SELECT source FROM $t WHERE ponuka_id=%d AND user_id=%d", $p, $u2 ) ), 'feedback row' );
	ok( 'signup: Brevo failure keeps user out; success saves signup, emails coordinator + volunteer, records feedback row' );

	// Click in the email alone records the rating (page JS posts quick=1 on load), without submitting the form.
	$tok = $wpdb->get_var( $wpdb->prepare( "SELECT token FROM $t WHERE ponuka_id=%d AND user_id=%d", $p, $u2 ) );
	$_POST = array( 'nvms_token' => $tok, 'rating' => '4', 'quick' => '1' );
	ob_start();
	try {
		nvms_handle_feedback_post();
	} catch ( Exception $e ) {
		assert( 'die' === $e->getMessage() );
	}
	ob_end_clean();
	$q = nvms_get_by_token( $tok );
	assert( 4 === (int) $q->rating && $q->responded_at && '' === (string) $q->comment, 'quick save' );
	ok( 'rating saved on click, without submitting' );

	echo "ALL OK\n";
} finally {
	$wpdb->delete( $t, array( 'ponuka_id' => $p ) );
	wp_delete_post( $p, true );
	wp_delete_post( $org, true );
	foreach ( array( $p2 ?? 0, $org2 ?? 0 ) as $id ) {
		$id && wp_delete_post( $id, true );
	}
	delete_option( 'nvms_brevo_api_key' );
	foreach ( $users as $u ) {
		wp_delete_user( $u );
	}
	update_option( 'nvms_auto_from', $opt_auto );
	delete_option( 'nvms_daily_limit' );
}
