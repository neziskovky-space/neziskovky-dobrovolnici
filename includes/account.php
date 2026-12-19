<?php
/**
 * Volunteer account page "Môj účet": shortcode [nvms_ucet], sidebar + tabs (?tab=ponuky|profil, ?view=current|past).
 * Login redirect and menu label only when option nvms_account_enabled is on.
 */

defined( 'ABSPATH' ) || exit;

function nvms_maybe_create_account_page() {
	global $wpdb;
	if ( 'publish' === get_post_status( (int) get_option( 'nvms_account_page_id' ) ) ) {
		return;
	}
	// Reuse a published page carrying our shortcode; never an unrelated one (prod has a leftover WooCommerce /moj-ucet/).
	$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'page' AND post_status = 'publish' AND post_content LIKE %s ORDER BY ID LIMIT 1", '%' . $wpdb->esc_like( '[nvms_ucet]' ) . '%' ) );
	if ( ! $id ) {
		// Atomic lock against concurrent requests right after a deploy; a lock older than 60 s is stale.
		if ( ! add_option( 'nvms_account_page_lock', time(), '', 'no' ) ) {
			if ( time() - (int) get_option( 'nvms_account_page_lock' ) < 60 || ! delete_option( 'nvms_account_page_lock' ) || ! add_option( 'nvms_account_page_lock', time(), '', 'no' ) ) {
				return;
			}
		}
		$id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Môj účet',
				'post_name'    => 'dobrovolnik',
				'post_content' => '[nvms_ucet]',
			)
		);
	}
	if ( $id && ! is_wp_error( $id ) ) {
		update_option( 'nvms_account_page_id', $id );
	}
}

function nvms_account_url( $tab = '' ) {
	$id = (int) get_option( 'nvms_account_page_id' );
	if ( ! $id ) {
		return ''; // get_permalink( 0 ) falls back to the global $post
	}
	$url = (string) get_permalink( $id );
	return $url && $tab ? add_query_arg( 'tab', $tab, $url ) : $url;
}

function nvms_account_enabled() {
	return (bool) get_option( 'nvms_account_enabled' );
}

function nvms_is_account_page() {
	$id = (int) get_option( 'nvms_account_page_id' );
	return $id && is_page( $id ); // is_page( 0 ) would match every page
}

add_shortcode(
	'nvms_ucet',
	function () {
		$c = sanitize_hex_color( get_option( 'nvms_color_brand', NVMS_COLOR_BRAND ) ) ?: NVMS_COLOR_BRAND;
		wp_register_style( 'nvms-account', false, array(), NVMS_VERSION );
		wp_enqueue_style( 'nvms-account' );
		wp_add_inline_style( 'nvms-account', str_replace( 'BRAND', $c, nvms_account_css() ) );
		return nvms_render_account();
	}
);

function nvms_account_css() {
	return '.nvms-acc{display:flex;gap:32px;max-width:1100px;margin:0 auto;padding:40px 20px;align-items:flex-start}'
		. '.nvms-acc-side{flex:0 0 240px;background:#f6f7f9;border-radius:8px;padding:20px 0}'
		. '.nvms-acc-card{text-align:center;padding:0 16px 16px;border-bottom:1px solid #e3e3e3}.nvms-acc-card strong,.nvms-acc-card small{display:block}'
		. '.nvms-acc-avatar{width:64px;height:64px;border-radius:50%;background:BRAND;color:#fff;display:flex;align-items:center;justify-content:center;font-size:22px;font-weight:700;margin:0 auto 8px}'
		. '.nvms-acc-bar{height:6px;background:#e3e3e3;border-radius:3px;margin:8px 0 4px}.nvms-acc-bar i{display:block;height:6px;background:BRAND;border-radius:3px}'
		. '.nvms-acc-side ul{list-style:none;margin:12px 0 0;padding:0}.nvms-acc-side li a{display:block;padding:10px 20px;color:inherit;text-decoration:none;border-left:3px solid transparent}'
		. '.nvms-acc-side li a.on{background:#fff;border-left-color:BRAND;font-weight:600;color:BRAND!important}'
		. '.nvms-acc-main{flex:1;min-width:0}.nvms-acc-pills a{display:inline-block;padding:4px 12px;border-radius:16px;background:#eee;color:inherit;text-decoration:none;margin-right:6px}.nvms-acc-pills a.on{background:BRAND;color:#fff!important}'
		. '.nvms-acc-row{display:flex;justify-content:space-between;gap:16px;border:1px solid #e6e6e6;border-radius:8px;padding:14px 16px;margin:12px 0}.nvms-acc-row small{display:block;color:#666}'
		. '.nvms-acc-act{align-self:center;white-space:nowrap}.nvms-acc-act form{margin:0}'
		. '.nvms-acc-btn{display:inline-block;border:1px solid BRAND;color:BRAND;background:#fff;padding:6px 12px;border-radius:6px;cursor:pointer;text-decoration:none;font:inherit}.nvms-acc-btn-f{background:BRAND;color:#fff}'
		. '.nvms-acc-ok{color:#2a8a3a}.nvms-acc-err{color:#b00020;display:block}.nvms-notice{background:#eef7ee;border-left:4px solid #2a8a3a;padding:10px 14px}'
		. '.nvms-acc-main label{display:block;font-weight:600;margin-bottom:4px}.nvms-acc-main fieldset label{display:inline-block;font-weight:400;margin:0 16px 6px 0}'
		. '.nvms-acc-main input[type=text],.nvms-acc-main input[type=email],.nvms-acc-main input[type=tel],.nvms-acc-main select{width:100%;max-width:420px;box-sizing:border-box;padding:8px}'
		. '.nvms-acc-main fieldset{border:0;padding:0;margin:0 0 16px}.nvms-acc-danger{margin-top:40px;padding-top:20px;border-top:1px solid #e3e3e3}'
		. '@media(max-width:767px){.nvms-acc{flex-direction:column;gap:16px;padding:20px 12px}.nvms-acc-side{flex:none;width:100%;padding:0;background:none}.nvms-acc-card{display:none}'
		. '.nvms-acc-side ul{display:flex;overflow-x:auto;margin:0;border-bottom:1px solid #e3e3e3}.nvms-acc-side li a{border-left:0;border-bottom:3px solid transparent;white-space:nowrap;padding:10px 14px}'
		. '.nvms-acc-side li a.on{border-bottom-color:BRAND;background:none}.nvms-acc-row{flex-direction:column}}';
}

/* ---------- Routing ---------- */

add_action(
	'template_redirect',
	function () {
		if ( ! nvms_is_account_page() ) {
			return;
		}
		nocache_headers(); // per-user content
		defined( 'DONOTCACHEPAGE' ) || define( 'DONOTCACHEPAGE', true );
		if ( is_user_logged_in() || ! empty( $_GET['nvms_msg'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$login = function_exists( 'um_get_core_page' ) ? um_get_core_page( 'login' ) : wp_login_url();
		wp_safe_redirect( add_query_arg( 'redirect_to', rawurlencode( nvms_account_url() ), $login ) );
		exit;
	}
);

add_filter(
	'wp_robots',
	function ( $robots ) {
		if ( nvms_is_account_page() ) {
			$robots['noindex'] = true;
		}
		return $robots;
	}
);

/* ---------- Rendering ---------- */

function nvms_account_notice() {
	// phpcs:disable WordPress.Security.NonceVerification -- display only.
	$msg = sanitize_key( wp_unslash( $_GET['nvms_msg'] ?? '' ) );
	$pid = absint( $_GET['nvms_p'] ?? 0 );
	// phpcs:enable
	$map = array(
		'withdrawn'        => 'Boli ste odhlásený/á z ponuky „%s“.',
		'withdraw_invalid' => 'Z tejto ponuky sa už nedá odhlásiť.',
		'expired'          => 'Platnosť formulára vypršala, skúste znova.',
		'saved'            => 'Profil uložený.',
		'delete_invalid'   => 'Zadaný e-mail nesúhlasí, účet nebol zrušený.',
		'deleted'          => 'Váš účet bol zrušený.',
	);
	if ( ! isset( $map[ $msg ] ) ) {
		return '';
	}
	$title = $pid && 'publish' === get_post_status( $pid ) ? get_the_title( $pid ) : '';
	return '<p class="nvms-notice" role="status">' . esc_html( $title ? sprintf( $map[ $msg ], $title ) : ( 'withdrawn' === $msg ? 'Boli ste odhlásený/á z ponuky.' : $map[ $msg ] ) ) . '</p>';
}

function nvms_render_account() {
	$user = wp_get_current_user();
	if ( ! $user->exists() ) {
		return nvms_account_notice() . '<p><a href="' . esc_url( home_url( '/' ) ) . '">Späť na úvodnú stránku</a></p>';
	}
	if ( ! nvms_is_volunteer( $user ) ) {
		return '<p>Táto stránka je určená dobrovoľníkom. <a href="' . esc_url( admin_url() ) . '">Prejsť do administrácie</a></p>';
	}
	$tab  = 'profil' === ( $_GET['tab'] ?? '' ) ? 'profil' : 'ponuky'; // phpcs:ignore WordPress.Security.NonceVerification
	$main = 'profil' === $tab ? nvms_render_profile_tab( $user ) : nvms_render_ponuky_tab( $user );
	return '<div class="nvms-acc">' . nvms_render_sidebar( $user, $tab ) . '<div class="nvms-acc-main">' . nvms_account_notice() . $main . '</div></div>';
}

function nvms_render_sidebar( $user, $tab ) {
	$pct      = nvms_profile_completeness( $user->ID );
	$initials = mb_strtoupper( mb_substr( $user->first_name, 0, 1 ) . mb_substr( $user->last_name, 0, 1 ) );
	$gender   = get_user_meta( $user->ID, 'volunteer_gender', true );
	$label    = 'žena' === $gender ? 'Dobrovoľníčka' : ( 'muž' === $gender ? 'Dobrovoľník' : 'Dobrovoľník/čka' );
	$name     = trim( $user->first_name . ' ' . $user->last_name );
	$links    = array(
		array( nvms_account_url( 'ponuky' ), 'Moje dobrovoľníctvo', 'ponuky' === $tab ),
		array( nvms_account_url( 'profil' ), 'Môj profil', 'profil' === $tab ),
		array( nvms_offers_url(), 'Hľadať ponuky', false ),
		array( wp_logout_url( home_url( '/' ) ), 'Odhlásiť sa', false ),
	);
	ob_start();
	?>
	<nav class="nvms-acc-side" aria-label="Môj účet">
		<div class="nvms-acc-card">
			<div class="nvms-acc-avatar" aria-hidden="true"><?php echo esc_html( $initials ? $initials : '?' ); ?></div>
			<strong><?php echo esc_html( $name ? $name : $user->display_name ); ?></strong>
			<small><?php echo esc_html( $label . ' od ' . mysql2date( 'Y', $user->user_registered ) ); ?></small>
			<?php if ( $pct < 100 ) : ?>
				<div class="nvms-acc-bar" role="progressbar" aria-valuenow="<?php echo (int) $pct; ?>" aria-valuemin="0" aria-valuemax="100"><i style="width:<?php echo (int) $pct; ?>%"></i></div>
				<small>Profil vyplnený na <?php echo (int) $pct; ?> % · <a href="<?php echo esc_url( nvms_account_url( 'profil' ) ); ?>">Doplniť profil →</a></small>
			<?php endif; ?>
		</div>
		<ul>
			<?php foreach ( $links as $link ) : ?>
				<?php if ( $link[0] ) : ?>
					<li><a href="<?php echo esc_url( $link[0] ); ?>"<?php echo $link[2] ? ' class="on" aria-current="page"' : ''; ?>><?php echo esc_html( $link[1] ); ?></a></li>
				<?php endif; ?>
			<?php endforeach; ?>
		</ul>
	</nav>
	<?php
	return ob_get_clean();
}

function nvms_render_ponuky_tab( $user ) {
	$list = nvms_user_ponuky( $user->ID );
	$view = 'past' === ( $_GET['view'] ?? '' ) ? 'past' : 'current'; // phpcs:ignore WordPress.Security.NonceVerification
	$html = '<h2>Moje dobrovoľníctvo</h2><p class="nvms-acc-pills">';
	foreach ( array( 'current' => 'Aktuálne', 'past' => 'Minulé' ) as $key => $label ) {
		$html .= sprintf(
			'<a href="%s"%s>%s (%d)</a>',
			esc_url( add_query_arg( 'view', $key, nvms_account_url( 'ponuky' ) ) ),
			$key === $view ? ' class="on" aria-current="page"' : '',
			esc_html( $label ),
			count( $list[ $key ] )
		);
	}
	$html .= '</p>';
	if ( ! $list[ $view ] ) {
		$html .= '<p>' . esc_html( 'current' === $view ? 'Zatiaľ ste sa neprihlásili na žiadnu aktuálnu ponuku.' : 'Zatiaľ tu nič nie je.' ) . '</p>';
		if ( 'current' === $view && nvms_offers_url() ) {
			$html .= '<p><a class="nvms-acc-btn nvms-acc-btn-f" href="' . esc_url( nvms_offers_url() ) . '">Pozrieť dobrovoľnícke ponuky</a></p>';
		}
		return $html;
	}
	foreach ( $list[ $view ] as $ponuka ) {
		$html .= nvms_render_ponuka_row( $ponuka, $user->ID, 'current' === $view );
	}
	return $html;
}

function nvms_format_ymd( $ymd ) {
	$d = DateTime::createFromFormat( 'Ymd', (string) $ymd );
	return $d ? $d->format( 'j. n. Y' ) : '';
}

function nvms_render_ponuka_row( $ponuka, $user_id, $current ) {
	$id    = $ponuka->ID;
	$title = get_the_title( $ponuka );
	$plain = get_post_field( 'post_title', $id );
	$orgs  = nvms_ids( get_post_meta( $id, 'organizacia', true ) );
	$od    = nvms_format_ymd( get_post_meta( $id, 'konanie_od', true ) );
	$do    = nvms_format_ymd( get_post_meta( $id, 'konanie_do', true ) );
	$until = nvms_format_ymd( get_post_meta( $id, 'do', true ) );
	if ( $od || $do ) {
		$when = 'Termín: ' . implode( ' – ', array_filter( array( $od, $do ) ) );
	} elseif ( $until ) {
		$when = 'Prihlasovanie do ' . $until;
	} else {
		$when = 'Priebežne';
	}
	$meta  = array_filter( array( $orgs ? get_the_title( $orgs[0] ) : '', $when ) );
	$cname = (string) get_post_meta( $id, 'coordinator_name', true );
	$cmail = sanitize_email( (string) get_post_meta( $id, 'coordinator_email', true ) );
	$link  = 'publish' === $ponuka->post_status ? get_permalink( $ponuka ) : ''; // drafts are not viewable
	ob_start();
	?>
	<div class="nvms-acc-row">
		<div>
			<strong><?php echo $link ? '<a href="' . esc_url( $link ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title ); ?></strong>
			<small><?php echo esc_html( implode( ' · ', $meta ) ); ?></small>
			<?php if ( $current && ( $cname || $cmail ) ) : ?>
				<small>Koordinátor: <?php echo esc_html( $cname ); ?><?php echo $cmail ? ' · <a href="mailto:' . esc_attr( $cmail ) . '">' . esc_html( $cmail ) . '</a>' : ''; ?></small>
			<?php endif; ?>
		</div>
		<div class="nvms-acc-act">
			<?php if ( $current ) : ?>
				<form method="post" onsubmit="return confirm(<?php echo esc_attr( wp_json_encode( 'Naozaj chcete zrušiť prihlásenie na ponuku „' . $plain . '“?' ) ); ?>)">
					<?php wp_nonce_field( 'nvms_withdraw', '_wpnonce', false ); ?>
					<input type="hidden" name="nvms_account" value="withdraw">
					<input type="hidden" name="ponuka_id" value="<?php echo (int) $id; ?>">
					<button type="submit" class="nvms-acc-btn">Zrušiť prihlásenie</button>
				</form>
			<?php else : ?>
				<?php $fb = nvms_feedback_status( $user_id, $id ); ?>
				<?php if ( 'open' === $fb['state'] ) : ?>
					<a class="nvms-acc-btn nvms-acc-btn-f" href="<?php echo esc_url( $fb['url'] ); ?>">Ohodnotiť</a>
				<?php elseif ( 'done' === $fb['state'] ) : ?>
					<span class="nvms-acc-ok">✓ Ohodnotené</span>
				<?php endif; ?>
			<?php endif; ?>
		</div>
	</div>
	<?php
	return ob_get_clean();
}

function nvms_render_profile_tab( $user ) {
	$state = function_exists( 'nvms_profile_state' ) ? nvms_profile_state() : array( 'errors' => array(), 'input' => array() );
	$err   = $state['errors'];
	$v     = $state['input'] ? $state['input'] : array(
		'first_name'       => $user->first_name,
		'last_name'        => $user->last_name,
		'user_email'       => $user->user_email,
		'telephone'        => (string) get_user_meta( $user->ID, 'telephone', true ),
		'volunteer_gender' => (string) get_user_meta( $user->ID, 'volunteer_gender', true ),
		'oblasti'          => array_filter( (array) get_user_meta( $user->ID, 'nvms_oblasti', true ) ),
		'okres'            => (string) get_user_meta( $user->ID, 'nvms_okres', true ),
		'newsletter'       => (bool) get_user_meta( $user->ID, 'newsletter', true ),
	);
	$error = function ( $key ) use ( $err ) {
		return isset( $err[ $key ] ) ? '<small class="nvms-acc-err" id="nvms-' . esc_attr( $key ) . '-err">' . esc_html( $err[ $key ] ) . '</small>' : '';
	};
	$input = function ( $key, $label, $type = 'text' ) use ( $v, $err, $error ) {
		return sprintf(
			'<p><label for="nvms-%1$s">%2$s</label><input id="nvms-%1$s" type="%3$s" name="%1$s" value="%4$s" required%5$s>%6$s</p>',
			esc_attr( $key ),
			esc_html( $label ),
			esc_attr( $type ),
			esc_attr( $v[ $key ] ),
			isset( $err[ $key ] ) ? ' aria-invalid="true" aria-describedby="nvms-' . esc_attr( $key ) . '-err"' : '',
			$error( $key )
		);
	};
	$reset = function_exists( 'um_get_core_page' ) ? um_get_core_page( 'password-reset' ) : wp_lostpassword_url();
	ob_start();
	?>
	<h2>Môj profil</h2>
	<form method="post" class="nvms-acc-profile">
		<?php wp_nonce_field( 'nvms_profile', '_wpnonce', false ); ?>
		<input type="hidden" name="nvms_account" value="profile">
		<?php
		echo $input( 'first_name', 'Meno' ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in $input
		echo $input( 'last_name', 'Priezvisko' ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo $input( 'user_email', 'E-mail', 'email' ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo $input( 'telephone', 'Telefón', 'tel' ); // phpcs:ignore WordPress.Security.EscapeOutput
		?>
		<p><label for="nvms-gender">Pohlavie</label>
			<select id="nvms-gender" name="volunteer_gender">
				<option value="">—</option>
				<?php foreach ( NVMS_GENDERS as $g ) : ?>
					<option value="<?php echo esc_attr( $g ); ?>"<?php selected( $v['volunteer_gender'], $g ); ?>><?php echo esc_html( $g ); ?></option>
				<?php endforeach; ?>
			</select></p>
		<?php if ( nvms_oblasti_choices() ) : ?>
			<fieldset><legend><strong>Čo vás zaujíma</strong></legend>
				<?php foreach ( nvms_oblasti_choices() as $o ) : ?>
					<label><input type="checkbox" name="oblasti[]" value="<?php echo esc_attr( $o ); ?>"<?php checked( in_array( $o, $v['oblasti'], true ) ); ?>> <?php echo esc_html( $o ); ?></label>
				<?php endforeach; ?>
			</fieldset>
		<?php endif; ?>
		<p><label for="nvms-okres">Kde chcete pomáhať</label>
			<select id="nvms-okres" name="okres">
				<option value="">—</option>
				<?php foreach ( NVMS_OKRESY as $o ) : ?>
					<option value="<?php echo esc_attr( $o ); ?>"<?php selected( $v['okres'], $o ); ?>><?php echo esc_html( $o ); ?></option>
				<?php endforeach; ?>
			</select></p>
		<p><label style="font-weight:400"><input type="checkbox" name="newsletter" value="1"<?php checked( $v['newsletter'] ); ?>> <?php echo esc_html( NVMS_NEWSLETTER_LABEL ); ?></label></p>
		<p><button type="submit" class="nvms-acc-btn nvms-acc-btn-f">Uložiť</button> &nbsp; <a href="<?php echo esc_url( $reset ); ?>">Zmeniť heslo</a></p>
	</form>

	<section class="nvms-acc-danger">
		<h3>Zrušiť účet</h3>
		<p>Účet a vaše prihlásenia na ponuky sa natrvalo vymažú. Pre potvrdenie zadajte svoj e-mail.</p>
		<form method="post" onsubmit="return confirm('Naozaj chcete natrvalo zrušiť svoj účet?')">
			<?php wp_nonce_field( 'nvms_delete', '_wpnonce', false ); ?>
			<input type="hidden" name="nvms_account" value="delete">
			<p><label for="nvms-confirm">E-mail</label><input id="nvms-confirm" type="email" name="confirm_email" required autocomplete="off"></p>
			<p><button type="submit" class="nvms-acc-btn">Zrušiť účet</button></p>
		</form>
	</section>
	<?php
	return ob_get_clean();
}

/* ---------- Behind the switch ---------- */

add_filter(
	'um_login_redirect_url',
	function ( $url, $user_id ) {
		return nvms_account_enabled() && nvms_is_volunteer( get_userdata( $user_id ) ) && nvms_account_url() ? nvms_account_url() : $url;
	},
	10,
	2
);

/** Logged-in volunteers: menu items to UM's account page (or "Prihlásenie") become "Môj účet" → our page. */
add_filter(
	'wp_nav_menu_objects',
	function ( $items ) {
		if ( ! nvms_account_enabled() || ! nvms_is_volunteer() || ! nvms_account_url() ) {
			return $items;
		}
		$um_account = function_exists( 'UM' ) ? (int) UM()->options()->get( 'core_account' ) : 0;
		foreach ( $items as $item ) {
			if ( ( $um_account && 'post_type' === ( $item->type ?? '' ) && $um_account === (int) ( $item->object_id ?? 0 ) ) || false !== strpos( (string) $item->url, '/prihlasenie' ) ) {
				$item->title = 'Môj účet';
				$item->url   = nvms_account_url();
			}
		}
		return $items;
	}
);

/**
 * Ponuka page (Oxygen template renders "Chcem pomôcť" #send-email-button): a signed-up volunteer gets
 * "Odhlásiť sa" instead. The original button stays in the DOM, hidden, so the template's JS keeps working.
 */
add_action(
	'template_redirect',
	function () {
		if ( ! is_singular( 'ponuka' ) || ! nvms_account_enabled() || ! nvms_is_volunteer() ) {
			return;
		}
		$id     = get_queried_object_id();
		$signed = in_array( get_current_user_id(), nvms_ids( get_post_meta( $id, 'dobrovolnici', true ) ), true ) && nvms_ponuka_is_current( $id );
		$msg    = isset( $_GET['nvms_msg'] ) ? nvms_account_notice() : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! $signed && ! $msg ) {
			return;
		}
		ob_start(
			function ( $html ) use ( $id, $signed, $msg ) {
				$form = '';
				if ( $signed ) {
					$form = '<form method="post" class="nvms-ponuka-withdraw" onsubmit="if(!confirm(' . esc_attr( wp_json_encode( 'Naozaj sa chcete odhlásiť z ponuky „' . get_post_field( 'post_title', $id ) . '“?' ) ) . '))return false;localStorage.removeItem(\'emailSentForOpportunity' . (int) $id . '\')">'
						. wp_nonce_field( 'nvms_withdraw', '_wpnonce', false, false )
						. '<input type="hidden" name="nvms_account" value="withdraw"><input type="hidden" name="nvms_back_ponuka" value="1"><input type="hidden" name="ponuka_id" value="' . (int) $id . '">'
						. '<button type="submit" class="bdc-btn-dark" style="background:transparent;color:#393748;box-shadow:inset 0 0 0 2px #393748;cursor:pointer">Odhlásiť sa</button></form>';
					$html = str_replace( 'Stlačením tlačidla zareaguješ na&nbsp;ponuku.', 'Na túto ponuku si prihlásený/á.', $html );
				}
				return preg_replace_callback(
					'#<button[^>]*id="send-email-button"[^>]*>.*?</button>#s',
					function ( $m ) use ( $signed, $form, $msg ) {
						return $msg . ( $signed ? str_replace( '<button', '<button hidden', $m[0] ) . $form : $m[0] );
					},
					$html,
					1
				);
			}
		);
	}
);
