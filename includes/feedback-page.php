<?php
/**
 * Public feedback page: shortcode [nvms_feedback] on a page, opened from the email via ?t=TOKEN&r=RATING.
 * The token is the credential (no login, no nonce — email recipients are logged out and pages may be cached).
 */

defined( 'ABSPATH' ) || exit;

const NVMS_PREVIEW_TOKEN = 'preview';

add_shortcode(
	'nvms_feedback',
	function () {
		wp_register_style( 'nvms-feedback', false, array(), NVMS_VERSION );
		wp_enqueue_style( 'nvms-feedback' );
		wp_add_inline_style(
			'nvms-feedback',
			// Theme's textarea:focus adds border+margin; the layout jump on blur swallowed clicks below it.
			'.nvms-wrap{max-width:640px;margin:0 auto;padding:48px 20px}.nvms-wrap fieldset{border:0;padding:0;margin:0 0 16px}.nvms-wrap legend{font-weight:600;margin-bottom:8px}.nvms-wrap label{cursor:pointer}.nvms-wrap textarea,.nvms-wrap textarea:focus{box-sizing:border-box;padding:8px;margin:0;border-width:1px}.nvms-wrap textarea:focus{outline:2px solid currentColor}'
		);
		return '<div class="nvms-wrap">' . nvms_render_feedback() . '</div>';
	}
);
add_action( 'init', 'nvms_handle_feedback_post' );

add_filter(
	'wp_robots',
	function ( $robots ) {
		if ( is_page( (int) get_option( 'nvms_page_id' ) ) ) {
			$robots['noindex'] = true;
		}
		return $robots;
	}
);

function nvms_maybe_create_page() {
	if ( get_post( (int) get_option( 'nvms_page_id' ) ) ) {
		return;
	}
	$id = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'Spätná väzba',
			'post_name'    => 'spatna-vazba',
			'post_content' => '[nvms_feedback]',
		)
	);
	if ( $id && ! is_wp_error( $id ) ) {
		update_option( 'nvms_page_id', $id );
	}
}

/** Saves the answer. `quick=1` is the JS auto-save of the clicked rating (so a click counts even without submitting). */
function nvms_handle_feedback_post() {
	if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || empty( $_POST['nvms_token'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
		return;
	}
	// phpcs:disable WordPress.Security.NonceVerification -- token-authenticated public form.
	$token  = sanitize_key( wp_unslash( $_POST['nvms_token'] ) );
	$rating = isset( $_POST['rating'] ) ? (int) $_POST['rating'] : -1;
	$quick  = ! empty( $_POST['quick'] );
	$row    = NVMS_PREVIEW_TOKEN === $token ? null : nvms_get_by_token( $token );

	if ( ! isset( nvms_ratings()[ $rating ] ) || ( ! $row && NVMS_PREVIEW_TOKEN !== $token ) ) {
		wp_die( esc_html__( 'Neplatný odkaz.', 'neziskovky-dobrovolnici' ), '', array( 'response' => 400 ) );
	}

	if ( $row ) {
		$data = array(
			'rating'       => $rating,
			'responded_at' => current_time( 'mysql', true ),
		);
		if ( ! $quick ) {
			$allowed            = nvms_reasons( $rating );
			$reasons            = array_map( 'sanitize_key', (array) wp_unslash( $_POST['reasons'] ?? array() ) );
			$data['reasons']    = implode( ',', array_intersect( $reasons, array_keys( $allowed ) ) );
			$data['comment']    = mb_substr( sanitize_textarea_field( wp_unslash( $_POST['comment'] ?? '' ) ), 0, 5000 );
			$data['contact_ok'] = ( $allowed && $rating > 0 && ! empty( $_POST['contact_ok'] ) ) ? 1 : 0;
		}
		global $wpdb;
		$wpdb->update( nvms_table(), $data, array( 'id' => $row->id ) );
	}
	// phpcs:enable

	if ( $quick ) {
		wp_send_json_success();
	}
	wp_safe_redirect(
		add_query_arg(
			array(
				't'    => $token,
				'done' => 1,
			),
			get_permalink( (int) get_option( 'nvms_page_id' ) )
		)
	);
	exit;
}

function nvms_render_feedback() {
	// phpcs:disable WordPress.Security.NonceVerification
	$token  = sanitize_key( wp_unslash( $_GET['t'] ?? '' ) );
	$rating = isset( $_GET['r'] ) ? (int) $_GET['r'] : -1;
	$done   = ! empty( $_GET['done'] );
	// phpcs:enable

	$valid = NVMS_PREVIEW_TOKEN === $token || ( $token && nvms_get_by_token( $token ) );
	if ( ! $valid ) {
		return '<p>' . esc_html__( 'Odkaz je neplatný alebo vypršal.', 'neziskovky-dobrovolnici' ) . '</p>';
	}
	if ( $done ) {
		return '<p class="nvms-thanks">' . esc_html__( 'Ďakujeme za vašu spätnú väzbu!', 'neziskovky-dobrovolnici' ) . '</p>';
	}
	if ( ! isset( nvms_ratings()[ $rating ] ) ) {
		return '<p>' . esc_html__( 'Odkaz je neplatný alebo vypršal.', 'neziskovky-dobrovolnici' ) . '</p>';
	}

	wp_register_script( 'nvms-feedback', false, array(), NVMS_VERSION, true );
	wp_enqueue_script( 'nvms-feedback' );
	wp_add_inline_script(
		'nvms-feedback',
		sprintf(
			'fetch(location.href,{method:"POST",credentials:"omit",body:new URLSearchParams({nvms_token:%s,rating:%s,quick:"1"})});',
			wp_json_encode( $token ),
			wp_json_encode( (string) $rating )
		)
	);

	$reasons = nvms_reasons( $rating );
	if ( 0 === $rating ) {
		$heading = 'Ďakujeme, že ste nám dali vedieť.';
		$ask     = 'Prečo ste sa nakoniec nezúčastnili? (nepovinné)';
	} elseif ( $reasons ) {
		$heading = 'Je nám ľúto, že ste neboli spokojný/á.';
		$ask     = 'Čo sa nepodarilo? Môžete označiť viac možností.';
	} else {
		$heading = 'Ďakujeme za vaše hodnotenie!';
		$ask     = '';
	}

	ob_start();
	?>
	<form class="nvms-feedback" method="post">
		<input type="hidden" name="nvms_token" value="<?php echo esc_attr( $token ); ?>">
		<input type="hidden" name="rating" value="<?php echo esc_attr( $rating ); ?>">
		<h2><?php echo esc_html( $heading ); ?></h2>
		<p><?php echo esc_html( 'Vaše hodnotenie: ' . nvms_ratings()[ $rating ] ); ?></p>

		<?php if ( $reasons ) : ?>
			<fieldset>
				<legend><?php echo esc_html( $ask ); ?></legend>
				<?php foreach ( $reasons as $key => $label ) : ?>
					<p><label><input type="checkbox" name="reasons[]" value="<?php echo esc_attr( $key ); ?>"> <?php echo esc_html( $label ); ?></label></p>
				<?php endforeach; ?>
			</fieldset>
		<?php endif; ?>

		<p>
			<label for="nvms-comment"><?php esc_html_e( 'Komentár (nepovinné)', 'neziskovky-dobrovolnici' ); ?></label><br>
			<textarea id="nvms-comment" name="comment" rows="4" maxlength="5000" style="width:100%"></textarea>
		</p>

		<?php if ( $reasons && $rating > 0 ) : ?>
			<p><label><input type="checkbox" name="contact_ok" value="1"> <?php esc_html_e( 'Môžete ma kontaktovať', 'neziskovky-dobrovolnici' ); ?></label></p>
		<?php endif; ?>

		<p><button type="submit" class="bdc-btn-dark"><?php esc_html_e( 'Odoslať', 'neziskovky-dobrovolnici' ); ?></button></p>
	</form>
	<?php
	return ob_get_clean();
}
