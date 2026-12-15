<?php
/**
 * Feedback email: hourly cron sends emails that are due.
 * Due = backfill rows (admin-triggered), or live signups older than NVMS_DELAY_DAYS once automation start date is reached.
 */

defined( 'ABSPATH' ) || exit;

const NVMS_DELAY_DAYS  = 30;
const NVMS_BATCH       = 100;
const NVMS_AUTO_FROM   = '2027-01-01'; // Default; editable in settings.

add_action( 'nvms_send_feedback_emails', 'nvms_send_due_emails' );

function nvms_send_due_emails() {
	global $wpdb;
	$table = nvms_table();

	$where = "source = 'backfill'";
	if ( current_time( 'Y-m-d' ) >= get_option( 'nvms_auto_from', NVMS_AUTO_FROM ) ) {
		$where .= $wpdb->prepare( ' OR signed_at <= %s', gmdate( 'Y-m-d H:i:s', time() - NVMS_DELAY_DAYS * DAY_IN_SECONDS ) );
	}

	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where built with prepare() above.
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE sent_at IS NULL AND ($where) ORDER BY id LIMIT %d", NVMS_BATCH ) );

	foreach ( $rows as $row ) {
		$result = nvms_send_feedback_email( $row );
		// ponytail: failures are marked sent with the error (no retry), so a dead address can't loop forever. Add retry count if Brevo 5xx shows up in send_error.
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
		'name'         => $user ? ( $user->first_name ? $user->first_name : $user->display_name ) : '',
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

	$to          = $to ? $to : $user->user_email;
	$template_id = (int) get_option( 'nvms_template_id' );

	if ( $template_id && nvms_brevo_key() ) {
		return nvms_brevo_send( $to, $template_id, $params );
	}

	// No Brevo template configured: plain wp_mail with built-in design (also serves as the draft for review).
	$sent = wp_mail( $to, nvms_subject(), nvms_mail_html( $params ), array( 'Content-Type: text/html; charset=UTF-8' ) );
	return $sent ? true : 'wp_mail zlyhal';
}

function nvms_subject() {
	return 'Ako sa vám páčilo dobrovoľníctvo?';
}

function nvms_brevo_key() {
	return defined( 'NVMS_BREVO_API_KEY' ) ? NVMS_BREVO_API_KEY : (string) get_option( 'nvms_brevo_key' );
}

/** @return true|string */
function nvms_brevo_send( $to, $template_id, $params ) {
	$response = wp_remote_post(
		'https://api.brevo.com/v3/smtp/email',
		array(
			'timeout' => 15,
			'headers' => array(
				'api-key'      => nvms_brevo_key(),
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
			),
			'body'    => wp_json_encode(
				array(
					'to'         => array( array( 'email' => $to ) ),
					'templateId' => $template_id,
					'params'     => $params,
				)
			),
		)
	);

	if ( is_wp_error( $response ) ) {
		return $response->get_error_message();
	}
	$code = (int) wp_remote_retrieve_response_code( $response );
	return ( $code >= 200 && $code < 300 ) ? true : 'Brevo ' . $code . ': ' . wp_remote_retrieve_body( $response );
}

function nvms_mail_html( $p ) {
	$buttons = '';
	foreach ( nvms_ratings() as $rating => $label ) {
		if ( 0 === $rating ) {
			continue;
		}
		$buttons .= sprintf(
			'<tr><td style="padding:4px 0"><a href="%s" style="display:block;padding:12px 16px;background:#1f6f43;color:#ffffff;text-decoration:none;border-radius:6px;text-align:center;font-weight:bold">%s</a></td></tr>',
			esc_url( $p[ 'link_' . $rating ] ),
			esc_html( $label )
		);
	}

	return '<!DOCTYPE html><html lang="sk"><body style="margin:0;background:#f4f4f4;font-family:Arial,sans-serif;color:#222">'
		. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:24px">'
		. '<table role="presentation" width="100%" style="max-width:520px;background:#ffffff;border-radius:8px;padding:24px" cellpadding="0" cellspacing="0">'
		. '<tr><td style="padding-bottom:16px;font-size:16px;line-height:1.5">'
		. 'Dobrý deň' . ( $p['name'] ? ' ' . esc_html( $p['name'] ) : '' ) . ',<br><br>'
		. 'nedávno ste sa prihlásili na dobrovoľnícku ponuku <strong>' . esc_html( $p['opportunity'] ) . '</strong>'
		. ( $p['organization'] ? ' v organizácii <strong>' . esc_html( $p['organization'] ) . '</strong>' : '' ) . '.<br><br>'
		. 'Ako ste boli spokojný/á? Stačí jedno kliknutie.</td></tr>'
		. $buttons
		. '<tr><td style="padding-top:20px;text-align:center;font-size:14px">'
		. '<a href="' . esc_url( $p['link_0'] ) . '" style="color:#555">' . esc_html( nvms_ratings()[0] ) . '</a></td></tr>'
		. '</table></td></tr></table></body></html>';
}
