<?php
/**
 * Ponuky, organizations, registration and volunteer signup.
 * Moved from the Code Snippets snippets "Volunteers Management" and "AJAX Snippets".
 */

defined( 'ABSPATH' ) || exit;

/** Brevo transactional template IDs (content lives in Brevo). */
const NVMS_TPL_SIGNUP_COORDINATOR = 1;
const NVMS_TPL_NEW_ORGANIZATION   = 2;
const NVMS_TPL_SIGNUP_VOLUNTEER   = 6;
const NVMS_ADMIN_EMAIL            = 'ahoj@dobrovolnictvoba.sk';

/* ---------- Titles from ACF ---------- */

/** Post title + slug follow the ACF name field (ponuka: `name`, organizacia: `organization_name`). */
add_action(
	'save_post',
	function ( $post_id ) {
		$fields = array( 'ponuka' => 'name', 'organizacia' => 'organization_name' );
		$type   = get_post_type( $post_id );
		if ( ! isset( $fields[ $type ] ) || ! function_exists( 'get_field' ) ) {
			return;
		}
		$name = get_field( $fields[ $type ], $post_id );
		if ( $name && get_the_title( $post_id ) !== $name ) {
			wp_update_post( array( 'ID' => $post_id, 'post_title' => $name, 'post_name' => sanitize_title( $name ) ) ); // re-enters, stops on equal title
		}
	}
);

/* ---------- Daily: unpublish ponuky whose `do` date passed ---------- */

const NVMS_ARCHIVE_HOOK = 'archive_old_ponuka_posts_event'; // name kept from the snippet so the existing event is reused

function nvms_archive_old_ponuky() {
	$ids = get_posts(
		array(
			'post_type'      => 'ponuka',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'meta_query'     => array( array( 'key' => 'do', 'value' => current_time( 'Ymd' ), 'compare' => '<', 'type' => 'DATE' ) ),
		)
	);
	foreach ( $ids as $id ) {
		wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ) );
	}
}
add_action( NVMS_ARCHIVE_HOOK, 'nvms_archive_old_ponuky' );

/* ---------- Registration (Ultimate Member) ---------- */

/** Organization registering: create a draft organizacia (form field `organization_name`, rola = Organizácia). */
add_action(
	'um_after_register_user',
	function ( $user_id ) {
		if ( 'Organizácia' !== get_user_meta( $user_id, 'rola', true ) ) {
			return;
		}
		$post_id = wp_insert_post(
			array(
				'post_type'   => 'organizacia',
				'post_title'  => sanitize_text_field( get_user_meta( $user_id, 'organization_name', true ) ),
				'post_status' => 'draft',
			)
		);
		if ( $post_id && function_exists( 'update_field' ) ) {
			update_field( 'telefon', get_user_meta( $user_id, 'telephone', true ), $post_id );
		}
	}
);

/** Registration form with `organizacia1`: create a draft organizacia owned by the user and notify by email. */
add_action(
	'um_before_save_registration_details',
	function ( $user_id, $submitted ) {
		$org = isset( $submitted['organizacia1'] ) ? sanitize_text_field( $submitted['organizacia1'] ) : '';
		if ( ! $org ) {
			return;
		}
		$first = isset( $submitted['first_name'] ) ? sanitize_text_field( $submitted['first_name'] ) : 'Neuvedene';
		$last  = isset( $submitted['last_name'] ) ? sanitize_text_field( $submitted['last_name'] ) : '';
		$phone = isset( $submitted['telephone'] ) ? sanitize_text_field( $submitted['telephone'] ) : '';

		$post_id = wp_insert_post(
			array(
				'post_type'   => 'organizacia',
				'post_title'  => $org,
				'post_status' => 'draft',
				'post_author' => $user_id,
			)
		);
		if ( $post_id && function_exists( 'update_field' ) ) {
			update_field( 'telefon', $phone, $post_id );
		}

		$user = get_userdata( $user_id );
		if ( $user ) {
			nvms_brevo_send(
				array( $user->user_email, NVMS_ADMIN_EMAIL ),
				NVMS_TPL_NEW_ORGANIZATION,
				array( 'name' => $first, 'surname' => $last, 'email' => $user->user_email, 'organization' => $org, 'phone' => $phone )
			);
		}
	},
	10,
	2
);

/** UM sometimes builds reset links as https://https//… */
function nvms_fix_url( $url ) {
	return str_replace( array( 'https://https//', 'https//' ), 'https://', $url );
}
add_filter( 'um_reset_password_url', 'nvms_fix_url', 99 );
add_filter(
	'um_email_template_tags_hook',
	function ( $output, $tag ) {
		return 'reset_password_url' === $tag ? nvms_fix_url( $output ) : $output;
	},
	99,
	2
);

/* ---------- Ponuka text fields: max 750 words ---------- */

function nvms_validate_word_count( $valid, $value ) {
	if ( true === $valid && str_word_count( wp_strip_all_tags( (string) $value ) ) > 750 ) {
		return 'Text je príliš dlhý, prosím skráťte ho.';
	}
	return $valid;
}
foreach ( array( 'field_667c08066083e', 'field_667c07ef6083d', 'field_667c07b27c633' ) as $nvms_field_key ) {
	add_filter( "acf/validate_value/key=$nvms_field_key", 'nvms_validate_word_count', 10, 2 );
}

/* ---------- Brevo transactional templates ---------- */

/** API key: wp-config constant NVMS_BREVO_API_KEY, else the site option (Spätná väzba → Nastavenia). */
function nvms_brevo_key() {
	return defined( 'NVMS_BREVO_API_KEY' ) ? NVMS_BREVO_API_KEY : (string) get_option( 'nvms_brevo_api_key' );
}

/**
 * @param string[] $to       Recipient emails (empty ones are skipped).
 * @param int      $template Brevo template ID.
 * @param array    $params   Template params.
 * @return bool Sent (HTTP 201).
 */
function nvms_brevo_send( array $to, $template, array $params ) {
	$to = array_values( array_filter( array_unique( $to ), 'is_email' ) );
	if ( ! $to || ! nvms_brevo_key() ) {
		return false;
	}
	$response = wp_remote_post(
		'https://api.brevo.com/v3/smtp/email',
		array(
			'timeout' => 15,
			'headers' => array( 'Content-Type' => 'application/json', 'api-key' => nvms_brevo_key() ),
			'body'    => wp_json_encode(
				array(
					'to'         => array_map( function ( $email ) { return array( 'email' => $email ); }, $to ),
					'templateId' => (int) $template,
					'params'     => $params,
				)
			),
		)
	);
	return 201 === wp_remote_retrieve_response_code( $response );
}

/* ---------- Volunteer signs up for a ponuka (AJAX action `send_email`, called by the Oxygen template) ---------- */

/** Extra copy of signup emails (filterable; was hardcoded in the snippet). */
function nvms_signup_copy() {
	return (array) apply_filters( 'nvms_signup_copy', array( 'martin.starosta@labzone.tech' ) );
}

function nvms_ajax_signup() {
	if ( ! check_ajax_referer( 'send_email_nonce', 'security_nonce', false ) ) {
		wp_send_json_error( 'Invalid security token.', 400 );
	}
	if ( ! is_user_logged_in() ) {
		wp_send_json_error( 'You must be logged in to send email.', 401 );
	}

	$ponuka = get_post( absint( $_POST['opportunity'] ?? 0 ) );
	if ( ! $ponuka || 'ponuka' !== $ponuka->post_type ) {
		wp_send_json_error( 'Invalid opportunity.', 400 );
	}

	$user   = wp_get_current_user();
	$orgs   = array_filter( array_map( 'intval', (array) get_post_meta( $ponuka->ID, 'organizacia', true ) ) );
	$params = array(
		'name'        => $user->first_name,
		'surname'     => $user->last_name,
		'email'       => $user->user_email,
		'opportunity' => $ponuka->post_title,
	);

	// Coordinator email decides success (as before); the volunteer confirmation is best-effort.
	$sent = nvms_brevo_send(
		array_merge( array( (string) get_post_meta( $ponuka->ID, 'coordinator_email', true ), NVMS_ADMIN_EMAIL ), nvms_signup_copy() ),
		NVMS_TPL_SIGNUP_COORDINATOR,
		$params
	);
	nvms_brevo_send(
		array_merge( array( $user->user_email ), nvms_signup_copy() ),
		NVMS_TPL_SIGNUP_VOLUNTEER,
		array( 'opportunity' => $ponuka->post_title, 'organization' => $orgs ? get_the_title( reset( $orgs ) ) : '' )
	);

	if ( ! $sent ) {
		wp_send_json_error( 'Error sending email. Please try again later.', 500 );
	}

	$ids = nvms_ids( get_post_meta( $ponuka->ID, 'dobrovolnici', true ) );
	if ( ! in_array( (int) $user->ID, $ids, true ) ) {
		$ids[] = (int) $user->ID;
		update_post_meta( $ponuka->ID, 'dobrovolnici', array_map( 'strval', $ids ) ); // ACF user field format
	}
	wp_send_json_success( 'Email sent successfully!' );
}
add_action( 'wp_ajax_send_email', 'nvms_ajax_signup' );
