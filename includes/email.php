<?php
/**
 * Feedback email: hourly cron sends emails that are due.
 * Due = backfill rows (admin-triggered), or live signups older than NVMS_DELAY_DAYS once automation start date is reached.
 */

defined( 'ABSPATH' ) || exit;

const NVMS_DELAY_DAYS  = 30;
const NVMS_BATCH       = 100;
const NVMS_ALERT_EMAIL = 'dobrovolnictvo@dobrovolnictvoba.sk'; // Default; editable in settings.
const NVMS_DAILY_LIMIT = 200; // Default; editable in settings. Keeps headroom under the mail provider's daily cap.
const NVMS_AUTO_FROM   = '2027-01-01'; // Default; editable in settings.
const NVMS_COLOR_BRAND  = '#2E2A4F'; // Defaults; per-site in settings.
const NVMS_COLOR_ACCENT = '#E4572E';

add_action( 'nvms_send_feedback_emails', 'nvms_send_due_emails' );

function nvms_send_due_emails() {
	global $wpdb;
	$table = nvms_table();

	$where = "source = 'backfill'";
	if ( current_time( 'Y-m-d' ) >= get_option( 'nvms_auto_from', NVMS_AUTO_FROM ) ) {
		$where .= $wpdb->prepare( ' OR signed_at <= %s', gmdate( 'Y-m-d H:i:s', time() - NVMS_DELAY_DAYS * DAY_IN_SECONDS ) );
	}

	// Rolling 24h cap so a big backfill can't exhaust the provider's daily quota.
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$sent  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table WHERE sent_at >= %s", gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) );
	$limit = min( NVMS_BATCH, (int) get_option( 'nvms_daily_limit', NVMS_DAILY_LIMIT ) - $sent );
	if ( $limit <= 0 ) {
		return;
	}

	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where built with prepare() above.
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE sent_at IS NULL AND ($where) ORDER BY id LIMIT %d", $limit ) );

	foreach ( $rows as $row ) {
		$result = nvms_send_feedback_email( $row );
		// ponytail: failures are marked sent with the error (no retry), so a dead address can't loop forever. Add a retry count if transient SMTP errors show up in send_error.
		$wpdb->update(
			$table,
			array(
				'sent_at'    => current_time( 'mysql', true ),
				'send_error' => true === $result ? '' : substr( (string) $result, 0, 255 ),
			),
			array( 'id' => $row->id )
		);
	}
}

/**
 * @param object      $row Feedback row (token, user_id, ponuka_title, org_name).
 * @param string|null $to  Override recipient (test email).
 * @return true|string True or error message.
 */
function nvms_send_feedback_email( $row, $to = null ) {
	$user = get_userdata( $row->user_id );
	if ( ! $user && ! $to ) {
		return 'Používateľ neexistuje';
	}

	$page = get_permalink( (int) get_option( 'nvms_page_id' ) );
	if ( ! $page ) {
		return 'Chýba stránka spätnej väzby';
	}

	$params = array(
		'name'         => $user ? trim( $user->first_name ) : '', // only a real first name; never username/display name
		'year'         => 'backfill' === ( $row->source ?? '' ) ? nvms_backfill_year() : 0,
		'opportunity'  => $row->ponuka_title,
		'organization' => $row->org_name,
	);
	foreach ( array_keys( nvms_ratings() ) as $rating ) {
		$params[ 'link_' . $rating ] = add_query_arg(
			array(
				't' => $row->token,
				'r' => $rating,
			),
			$page
		);
	}

	$from_name = function () {
		return wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	};
	$error     = 'wp_mail zlyhal';
	$catcher   = function ( $e ) use ( &$error ) {
		$error = 'wp_mail: ' . $e->get_error_message();
	};
	add_filter( 'wp_mail_from_name', $from_name );
	add_action( 'wp_mail_failed', $catcher );
	$sent = wp_mail( $to ? $to : $user->user_email, nvms_subject(), nvms_mail_html( $params ), array( 'Content-Type: text/html; charset=UTF-8' ) );
	remove_action( 'wp_mail_failed', $catcher );
	remove_filter( 'wp_mail_from_name', $from_name );
	return $sent ? true : $error;
}

/** Year of the one-time send (latest year run), for "V roku X ste sa prihlásili…". */
function nvms_backfill_year() {
	$done = array_keys( (array) get_option( 'nvms_backfill_done', array() ) );
	return $done ? (int) max( $done ) : (int) current_time( 'Y' );
}

function nvms_subject() {
	return 'Ako sa vám páčilo dobrovoľníctvo?';
}

function nvms_mail_html( $p ) {
	ob_start();
	include NVMS_DIR . 'templates/email-feedback.php';
	return ob_get_clean();
}
