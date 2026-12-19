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
			'.nvms-wrap{max-width:640px;margin:0 auto;padding:48px 20px}.nvms-wrap fieldset{border:0;padding:0;margin:0 0 16px}.nvms-wrap legend{font-weight:600;margin-bottom:8px}.nvms-wrap label{cursor:pointer}.nvms-wrap textarea,.nvms-wrap textarea:focus{box-sizing:border-box;padding:8px;margin:0;border-width:1px}.nvms-wrap textarea:focus{outline:2px solid currentColor}.nvms-noshow:not(:has(input[value=neozvali]:checked)) .nvms-contact{display:none}'
				. str_replace(
					array( 'BRAND', 'ACCENT' ),
					array( sanitize_hex_color( get_option( 'nvms_color_brand', NVMS_COLOR_BRAND ) ), sanitize_hex_color( get_option( 'nvms_color_accent', NVMS_COLOR_ACCENT ) ) ),
					// Rating choice = the email's look (templates/email-feedback.php).
					'.nvms-wrap .nvms-rate-hi{color:BRAND;font-size:24px;margin:0 0 16px}.nvms-wrap .nvms-rate-intro{margin:0 0 20px}.nvms-rate-card{background:#F4F3F7;border-left:4px solid ACCENT;border-radius:8px;padding:14px 18px;margin:0 0 28px}.nvms-rate-card strong{display:block;color:BRAND}.nvms-rate-card span{display:block;font-size:14px;margin-top:4px}.nvms-wrap .nvms-rate-q{color:BRAND;font-size:17px;font-weight:700;margin:0 0 16px}.nvms-rate a{display:block;margin:0 0 10px;padding:13px 18px;border:2px solid BRAND;border-radius:8px;color:BRAND!important;font-weight:600;text-decoration:none}.nvms-rate a:hover{background:#F4F3F7}.nvms-rate a span{font-size:20px;vertical-align:middle;margin-right:10px}.nvms-rate-0{margin:24px 0 0;padding-top:20px;border-top:1px solid #E7E4EF;text-align:center}.nvms-rate-0 a{color:BRAND!important;text-decoration:underline}'
				)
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
			$data['contact_ok'] = ( ! empty( $_POST['contact_ok'] ) && nvms_contact_offered( $rating, explode( ',', $data['reasons'] ) ) ) ? 1 : 0;
		}
		global $wpdb;
		$wpdb->update( nvms_table(), $data, array( 'id' => $row->id ) );
		if ( ! $quick ) {
			nvms_maybe_alert( nvms_get_by_token( $token ) );
		}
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

/** "Môžete ma kontaktovať": unhappy (1–2), or no-show because the organization didn't reply. */
function nvms_contact_offered( $rating, array $reasons ) {
	return ( $rating >= 1 && $rating <= 2 ) || ( 0 === $rating && in_array( 'neozvali', $reasons, true ) );
}

/** Answers BDC wants to act on immediately: contact requested, or felt unsafe. Emails the alert address. */
function nvms_maybe_alert( $row ) {
	$to = get_option( 'nvms_alert_email', NVMS_ALERT_EMAIL );
	if ( ! $row || ! is_email( $to ) || ! ( $row->contact_ok || in_array( 'bezpecie', explode( ',', (string) $row->reasons ), true ) ) ) {
		return;
	}
	$d    = nvms_row_display( $row );
	$body = implode(
		"\n",
		array(
			'Nová spätná väzba, ktorá si vyžaduje pozornosť:',
			'',
			'Dobrovoľník: ' . $d['volunteer'] . ' <' . $d['email'] . '>',
			'Ponuka: ' . $row->ponuka_title,
			'Organizácia: ' . $row->org_name,
			'Hodnotenie: ' . $d['rating'],
			'Dôvody: ' . ( $d['reasons'] ? $d['reasons'] : '–' ),
			'Komentár: ' . ( $row->comment ? $row->comment : '–' ),
			'Môžeme kontaktovať: ' . ( $row->contact_ok ? 'Áno' : 'Nie' ),
			'',
			admin_url( 'admin.php?page=nvms-feedback&answered=1' ),
		)
	);
	wp_mail( $to, 'Spätná väzba: ' . $d['volunteer'] . ' – ' . $row->ponuka_title, $body, $d['email'] ? array( 'Reply-To: ' . $d['email'] ) : array() );
}

/** Link on the thank-you page: setting, else the site's "dobrovolnicke-ponuky" page. */
function nvms_offers_url() {
	$url = get_option( 'nvms_offers_url' );
	if ( ! $url ) {
		$page = get_page_by_path( 'dobrovolnicke-ponuky' );
		$url  = $page ? get_permalink( $page ) : '';
	}
	return $url;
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
		$html = '<h2 class="nvms-thanks">' . esc_html__( 'Ďakujeme za vašu spätnú väzbu!', 'neziskovky-dobrovolnici' ) . '</h2>';
		if ( nvms_offers_url() ) {
			$html .= '<p>' . esc_html__( 'Hľadáte ďalšiu príležitosť pomôcť?', 'neziskovky-dobrovolnici' ) . '</p><p><a class="bdc-btn-dark" href="' . esc_url( nvms_offers_url() ) . '">' . esc_html__( 'Pozrieť dobrovoľnícke ponuky', 'neziskovky-dobrovolnici' ) . '</a></p>';
		}
		return $html;
	}
	if ( -1 === $rating ) { // opened from the volunteer account ("Ohodnotiť"): same choice as the email
		$row   = nvms_get_by_token( $token );
		$link  = function ( $value ) use ( $token ) {
			return esc_url( add_query_arg( array( 't' => $token, 'r' => $value ) ) );
		};
		$faces = array( 5 => '😍', 4 => '🙂', 3 => '😐', 2 => '🙁', 1 => '😞' );
		$user  = $row ? get_userdata( (int) $row->user_id ) : false;
		$name  = $user ? trim( $user->first_name ) : '';
		$html  = '<h2 class="nvms-rate-hi">' . esc_html( $name ? 'Dobrý deň, ' . $name . '!' : 'Dobrý deň!' ) . '</h2>';
		$html .= '<p class="nvms-rate-intro">Nedávno ste sa prihlásili na dobrovoľnícku ponuku. Zaujíma nás, ako to dopadlo – vaša odpoveď nám pomôže zlepšovať dobrovoľnícke ponuky.</p>';
		if ( $row ) {
			$html .= '<div class="nvms-rate-card"><strong>' . esc_html( $row->ponuka_title ) . '</strong>' . ( $row->org_name ? '<span>' . esc_html( $row->org_name ) . '</span>' : '' ) . '</div>';
		}
		$html .= '<p class="nvms-rate-q">' . esc_html__( 'Ako hodnotíte svoju dobrovoľnícku skúsenosť?', 'neziskovky-dobrovolnici' ) . '</p><div class="nvms-rate">';
		foreach ( $faces as $value => $face ) {
			$html .= '<a href="' . $link( $value ) . '"><span aria-hidden="true">' . $face . '</span>' . esc_html( nvms_ratings()[ $value ] ) . '</a>';
		}
		return $html . '</div><p class="nvms-rate-0"><a href="' . $link( 0 ) . '">' . esc_html( nvms_ratings()[0] ) . '</a></p>';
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
		$heading = 'Je nám ľúto, že vaša skúsenosť nebola dobrá.';
		$ask     = 'Čo sa nepodarilo? Môžete označiť viac možností.';
	} else {
		$heading = 'Ďakujeme za vaše hodnotenie!';
		$ask     = '';
	}

	ob_start();
	?>
	<form class="nvms-feedback<?php echo 0 === $rating ? ' nvms-noshow' : ''; ?>" method="post">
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

		<?php if ( nvms_contact_offered( $rating, array( 'neozvali' ) ) ) : ?>
			<p class="nvms-contact"><label><input type="checkbox" name="contact_ok" value="1"> <?php esc_html_e( 'Môžete ma kontaktovať', 'neziskovky-dobrovolnici' ); ?></label>
			<?php if ( 0 === $rating ) : ?>
				<br><small><?php esc_html_e( 'Radi vám pomôžeme nájsť inú ponuku.', 'neziskovky-dobrovolnici' ); ?></small>
			<?php endif; ?></p>
		<?php endif; ?>

		<p><button type="submit" class="bdc-btn-dark"><?php esc_html_e( 'Odoslať', 'neziskovky-dobrovolnici' ); ?></button></p>
	</form>
	<?php
	return ob_get_clean();
}
