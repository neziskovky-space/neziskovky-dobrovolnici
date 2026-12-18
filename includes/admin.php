<?php
/**
 * Admin: responses list, CSV export, one-time backfill, test email, settings.
 */

defined( 'ABSPATH' ) || exit;

const NVMS_CAP = 'manage_options';

add_action( 'admin_menu', 'nvms_admin_menu' );
add_action( 'admin_init', 'nvms_register_settings' );
add_action( 'admin_post_nvms_export', 'nvms_export_csv' );
add_action( 'admin_post_nvms_backfill', 'nvms_backfill' );
add_action( 'admin_post_nvms_test', 'nvms_send_test' );

function nvms_admin_menu() {
	add_menu_page( 'Spätná väzba', 'Spätná väzba', NVMS_CAP, 'nvms-feedback', 'nvms_render_responses', 'dashicons-feedback', 26 );
	add_submenu_page( 'nvms-feedback', 'Odpovede', 'Odpovede', NVMS_CAP, 'nvms-feedback', 'nvms_render_responses' );
	add_submenu_page( 'nvms-feedback', 'Nastavenia spätnej väzby', 'Nastavenia', NVMS_CAP, 'nvms-settings', 'nvms_render_settings' );
}

/* ---------- Settings ---------- */

function nvms_register_settings() {
	register_setting( 'nvms', 'nvms_page_id', array( 'sanitize_callback' => 'absint' ) );
	register_setting(
		'nvms',
		'nvms_auto_from',
		array(
			'default'           => NVMS_AUTO_FROM,
			'sanitize_callback' => function ( $v ) {
				return preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $v ) ? $v : NVMS_AUTO_FROM;
			},
		)
	);

	$color = function ( $default ) {
		return function ( $v ) use ( $default ) {
			return sanitize_hex_color( $v ) ?: $default;
		};
	};
	register_setting( 'nvms', 'nvms_color_brand', array( 'default' => NVMS_COLOR_BRAND, 'sanitize_callback' => $color( NVMS_COLOR_BRAND ) ) );
	register_setting( 'nvms', 'nvms_color_accent', array( 'default' => NVMS_COLOR_ACCENT, 'sanitize_callback' => $color( NVMS_COLOR_ACCENT ) ) );
	register_setting( 'nvms', 'nvms_alert_email', array( 'default' => NVMS_ALERT_EMAIL, 'sanitize_callback' => 'sanitize_email' ) );
	register_setting( 'nvms', 'nvms_offers_url', array( 'sanitize_callback' => 'esc_url_raw' ) );
	register_setting( 'nvms', 'nvms_account_enabled', array( 'sanitize_callback' => 'absint' ) );
	register_setting( 'nvms', 'nvms_account_page_id', array( 'sanitize_callback' => 'absint' ) );
	register_setting( 'nvms', 'nvms_daily_limit', array( 'default' => NVMS_DAILY_LIMIT, 'sanitize_callback' => 'absint' ) );
	register_setting(
		'nvms',
		'nvms_brevo_api_key',
		array(
			'sanitize_callback' => function ( $v ) {
				$v = trim( (string) $v );
				return '' === $v ? (string) get_option( 'nvms_brevo_api_key' ) : sanitize_text_field( $v ); // empty = keep
			},
		)
	);
	register_setting( 'nvms', 'nvms_email_logo', array( 'sanitize_callback' => 'esc_url_raw' ) );

	add_settings_section( 'nvms_main', '', '__return_false', 'nvms-settings' );

	add_settings_field(
		'nvms_page_id',
		'Stránka spätnej väzby',
		function () {
			wp_dropdown_pages(
				array(
					'name'             => 'nvms_page_id',
					'selected'         => (int) get_option( 'nvms_page_id' ),
					'show_option_none' => '—',
				)
			);
			echo '<p class="description">Stránka musí obsahovať shortcode <code>[nvms_feedback]</code>.</p>';
		},
		'nvms-settings',
		'nvms_main'
	);

	add_settings_field(
		'nvms_auto_from',
		'Automatické odosielanie od',
		function () {
			printf( '<input type="date" name="nvms_auto_from" value="%s">', esc_attr( get_option( 'nvms_auto_from', NVMS_AUTO_FROM ) ) );
			printf( '<p class="description">E-mail odíde %d dní po prihlásení, najskôr od tohto dátumu.</p>', (int) NVMS_DELAY_DAYS );
		},
		'nvms-settings',
		'nvms_main'
	);

	add_settings_field(
		'nvms_alert_email',
		'Upozornenia na odpovede',
		function () {
			printf( '<input type="email" name="nvms_alert_email" value="%s" class="regular-text">', esc_attr( get_option( 'nvms_alert_email', NVMS_ALERT_EMAIL ) ) );
			echo '<p class="description">Príde e-mail, keď dobrovoľník zaškrtne „Môžete ma kontaktovať“ alebo „Necítil/a som sa tam dobre alebo bezpečne“. Prázdne = vypnuté.</p>';
		},
		'nvms-settings',
		'nvms_main'
	);

	add_settings_field(
		'nvms_offers_url',
		'Odkaz na ponuky',
		function () {
			printf( '<input type="url" name="nvms_offers_url" value="%s" class="regular-text" placeholder="%s">', esc_attr( get_option( 'nvms_offers_url' ) ), esc_attr( nvms_offers_url() ) );
			echo '<p class="description">Tlačidlo „Pozrieť dobrovoľnícke ponuky“ na stránke s poďakovaním. Prázdne = stránka /dobrovolnicke-ponuky/.</p>';
		},
		'nvms-settings',
		'nvms_main'
	);

	add_settings_field(
		'nvms_account_enabled',
		'Môj účet pre dobrovoľníkov',
		function () {
			printf( '<label><input type="checkbox" name="nvms_account_enabled" value="1"%s> Zapnúť Môj účet</label>', checked( (bool) get_option( 'nvms_account_enabled' ), true, false ) );
			echo '<p class="description">Po prihlásení dobrovoľník príde na stránku účtu a položka menu „Prihlásenie“ sa zmení na „Môj účet“. Vypnuté = stránka funguje len cez priamy odkaz (na ukážku).</p>';
			wp_dropdown_pages(
				array(
					'name'             => 'nvms_account_page_id',
					'selected'         => (int) get_option( 'nvms_account_page_id' ),
					'show_option_none' => '—',
				)
			);
			if ( nvms_account_url() ) {
				printf( ' <a href="%s" target="_blank">Zobraziť</a>', esc_url( nvms_account_url() ) );
			}
		},
		'nvms-settings',
		'nvms_main'
	);

	add_settings_field(
		'nvms_daily_limit',
		'Max. e-mailov za 24 hodín',
		function () {
			printf( '<input type="number" min="0" name="nvms_daily_limit" value="%d" class="small-text">', (int) get_option( 'nvms_daily_limit', NVMS_DAILY_LIMIT ) );
			echo '<p class="description">Nechajte rezervu pod denným limitom e-mailovej služby (napr. Brevo 300/deň) pre ostatné e-maily webu. Zvyšok sa pošle v ďalších dňoch.</p>';
		},
		'nvms-settings',
		'nvms_main'
	);

	add_settings_field(
		'nvms_brevo_api_key',
		'Brevo API kľúč',
		function () {
			if ( defined( 'NVMS_BREVO_API_KEY' ) ) {
				echo '<p class="description">Nastavený v wp-config.php (NVMS_BREVO_API_KEY).</p>';
				return;
			}
			printf( '<input type="password" name="nvms_brevo_api_key" value="" autocomplete="off" class="regular-text" placeholder="%s">', get_option( 'nvms_brevo_api_key' ) ? '•••••• uložený (prázdne = nemeniť)' : 'xkeysib-…' );
			echo '<p class="description">Pre e-maily pri prihlásení na ponuku a registrácii organizácie (šablóny v Brevo).</p>';
		},
		'nvms-settings',
		'nvms_main'
	);

	add_settings_field(
		'nvms_branding',
		'Vzhľad e-mailu',
		function () {
			printf( '<p><label><input type="color" name="nvms_color_brand" value="%s"> Hlavná farba (nadpisy, tlačidlá)</label></p>', esc_attr( get_option( 'nvms_color_brand', NVMS_COLOR_BRAND ) ) );
			printf( '<p><label><input type="color" name="nvms_color_accent" value="%s"> Akcentová farba</label></p>', esc_attr( get_option( 'nvms_color_accent', NVMS_COLOR_ACCENT ) ) );
			printf( '<p><label>Logo (URL, PNG/JPG) <input type="url" name="nvms_email_logo" value="%s" class="regular-text" placeholder="%s"></label></p>', esc_attr( get_option( 'nvms_email_logo' ) ), esc_attr( (string) get_site_icon_url( 96 ) ) );
			echo '<p class="description">Názov webu a ikona webu sa berú z tohto webu (Nastavenia → Všeobecné, Vzhľad → Prispôsobiť). Logo je nepovinné; SVG sa v e-mailoch nezobrazí.</p>';
		},
		'nvms-settings',
		'nvms_main'
	);
}

function nvms_render_settings() {
	if ( ! current_user_can( NVMS_CAP ) ) {
		return;
	}
	echo '<div class="wrap"><h1>Nastavenia spätnej väzby</h1><form method="post" action="options.php">';
	settings_fields( 'nvms' );
	do_settings_sections( 'nvms-settings' );
	submit_button();
	echo '</form></div>';
}

/* ---------- Responses ---------- */

function nvms_render_responses() {
	global $wpdb;
	if ( ! current_user_can( NVMS_CAP ) ) {
		return;
	}
	$table    = nvms_table();
	$per_page = 50;
	$paged    = max( 1, absint( $_GET['paged'] ?? 1 ) ); // phpcs:ignore WordPress.Security.NonceVerification
	$only     = ! empty( $_GET['answered'] ); // phpcs:ignore WordPress.Security.NonceVerification
	$where    = $only ? 'WHERE rating IS NOT NULL' : '';

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name and static where.
	$stats = $wpdb->get_row( "SELECT COUNT(*) total, COUNT(sent_at) sent, COUNT(rating) answered, SUM(sent_at IS NULL) pending FROM $table" );
	$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table $where" );
	$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table $where ORDER BY COALESCE(responded_at, sent_at, signed_at) DESC, id DESC LIMIT %d OFFSET %d", $per_page, ( $paged - 1 ) * $per_page ) );
	// phpcs:enable
	cache_users( wp_list_pluck( $rows, 'user_id' ) );

	$msg = sanitize_key( $_GET['nvms_msg'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification
	?>
	<div class="wrap">
		<h1 class="wp-heading-inline">Spätná väzba dobrovoľníkov</h1>
		<a class="page-title-action" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=nvms_export' ), 'nvms_export' ) ); ?>">Export CSV (Excel)</a>
		<hr class="wp-header-end">

		<?php if ( 'backfill' === $msg ) : ?>
			<div class="notice notice-success"><p><?php echo esc_html( sprintf( 'Pridaných %d prihlášok. E-maily odchádzajú po dávkach každú hodinu.', absint( $_GET['count'] ?? 0 ) ) ); // phpcs:ignore ?></p></div>
		<?php elseif ( 'test' === $msg ) : ?>
			<div class="notice notice-success"><p>Testovací e-mail odoslaný.</p></div>
		<?php elseif ( 'testfail' === $msg ) : ?>
			<div class="notice notice-error"><p><?php echo esc_html( 'Odoslanie zlyhalo: ' . get_transient( 'nvms_test_error' ) ); ?></p></div>
		<?php endif; ?>

		<p>
			Prihlášok: <strong><?php echo (int) $stats->total; ?></strong> ·
			Odoslaných e-mailov: <strong><?php echo (int) $stats->sent; ?></strong> ·
			Čaká na odoslanie: <strong><?php echo (int) $stats->pending; ?></strong> ·
			Odpovedí: <strong><?php echo (int) $stats->answered; ?></strong>
			&nbsp;|&nbsp;
			<?php if ( $only ) : ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=nvms-feedback' ) ); ?>">Zobraziť všetko</a>
			<?php else : ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=nvms-feedback&answered=1' ) ); ?>">Len s odpoveďou</a>
			<?php endif; ?>
		</p>

		<table class="widefat striped">
			<thead><tr>
				<th>Dobrovoľník</th><th>Ponuka</th><th>Organizácia</th><th>Prihlásený</th><th>E-mail odoslaný</th>
				<th>Hodnotenie</th><th>Dôvody</th><th>Komentár</th><th>Kontakt</th>
			</tr></thead>
			<tbody>
			<?php if ( ! $rows ) : ?>
				<tr><td colspan="9">Zatiaľ žiadne záznamy.</td></tr>
			<?php endif; ?>
			<?php foreach ( $rows as $row ) : $r = nvms_row_display( $row ); ?>
				<tr>
					<td><?php echo esc_html( $r['volunteer'] ); ?><br><small><?php echo esc_html( $r['email'] ); ?></small></td>
					<td><a href="<?php echo esc_url( get_edit_post_link( $row->ponuka_id ) ); ?>"><?php echo esc_html( $row->ponuka_title ); ?></a></td>
					<td><?php echo esc_html( $row->org_name ); ?></td>
					<td><?php echo esc_html( $r['signed'] ); ?></td>
					<td><?php echo esc_html( $r['sent'] ); ?><?php if ( $row->send_error ) : ?><br><small style="color:#b32d2e"><?php echo esc_html( $row->send_error ); ?></small><?php endif; ?></td>
					<td><?php echo esc_html( $r['rating'] ); ?></td>
					<td><?php echo esc_html( $r['reasons'] ); ?></td>
					<td><?php echo esc_html( $row->comment ); ?></td>
					<td><?php echo $row->contact_ok ? 'Áno' : ''; ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>

		<?php
		echo '<div class="tablenav"><div class="tablenav-pages">';
		echo wp_kses_post( (string)
			paginate_links(
				array(
					'base'    => add_query_arg( 'paged', '%#%' ),
					'format'  => '',
					'current' => $paged,
					'total'   => (int) ceil( $total / $per_page ),
				)
			)
		);
		echo '</div></div>';
		?>

		<h2>Testovací e-mail</h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="nvms_test">
			<?php wp_nonce_field( 'nvms_test' ); ?>
			<p>Pošle ukážku na ľubovoľnú adresu (nemusí byť registrovaná na webe). Odpovede z ukážky sa neukladajú.</p>
			<p>
				<input type="email" name="to" required class="regular-text" value="<?php echo esc_attr( wp_get_current_user()->user_email ); ?>">
				<label><input type="checkbox" name="backfill" value="1" <?php checked( ! get_option( 'nvms_backfill_done' ) ); ?>> ako jednorazové rozoslanie („V roku <?php echo (int) nvms_backfill_year(); ?> ste sa prihlásili…“)</label>
				<?php submit_button( 'Poslať ukážku', 'secondary', 'submit', false ); ?>
			</p>
		</form>

		<h2>Jednorazové rozoslanie za rok</h2>
		<?php $done = (array) get_option( 'nvms_backfill_done', array() ); ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('Naozaj rozoslať hodnotiace e-maily všetkým prihláseným dobrovoľníkom za zvolený rok?');">
			<input type="hidden" name="action" value="nvms_backfill">
			<?php wp_nonce_field( 'nvms_backfill' ); ?>
			<p>Pridá všetky existujúce prihlášky na ponuky vytvorené v danom roku alebo s prihlasovaním do daného roka a pošle im e-mail (po <?php echo (int) NVMS_BATCH; ?> každú hodinu). Kto už e-mail dostal, druhý nedostane.</p>
			<p>
				<input type="number" name="year" value="<?php echo esc_attr( current_time( 'Y' ) ); ?>" min="2020" max="2100" class="small-text">
				<?php submit_button( 'Rozoslať', 'primary', 'submit', false ); ?>
			</p>
			<?php foreach ( $done as $y => $ts ) : ?>
				<p class="description"><?php echo esc_html( sprintf( 'Rok %d rozoslaný %s.', $y, wp_date( 'j. n. Y H:i', $ts ) ) ); ?></p>
			<?php endforeach; ?>
		</form>
	</div>
	<?php
}

/* ---------- Actions ---------- */

function nvms_check( $action ) {
	if ( ! current_user_can( NVMS_CAP ) ) {
		wp_die( 'Nemáte oprávnenie.', 403 );
	}
	check_admin_referer( $action );
}

function nvms_export_csv() {
	global $wpdb;
	nvms_check( 'nvms_export' );

	$rows = $wpdb->get_results( 'SELECT * FROM ' . nvms_table() . ' ORDER BY id' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	cache_users( wp_list_pluck( $rows, 'user_id' ) );

	nocache_headers();
	header( 'Content-Type: text/csv; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename=spatna-vazba-' . gmdate( 'Y-m-d' ) . '.csv' );

	$out = fopen( 'php://output', 'w' );
	fwrite( $out, "\xEF\xBB\xBF" ); // BOM so Excel reads UTF-8 diacritics.
	$cols = array( 'Dobrovoľník', 'E-mail', 'Ponuka', 'Organizácia', 'Prihlásený', 'E-mail odoslaný', 'Chyba odoslania', 'Hodnotenie', 'Dôvody', 'Komentár', 'Môžeme kontaktovať', 'Odpoveď' );
	fputcsv( $out, $cols, ';' ); // ';' = Excel default separator in SK locale.

	foreach ( $rows as $row ) {
		$r = nvms_row_display( $row );
		fputcsv(
			$out,
			array_map(
				'nvms_csv_safe',
				array( $r['volunteer'], $r['email'], $row->ponuka_title, $row->org_name, $r['signed'], $r['sent'], $row->send_error, $r['rating'], $r['reasons'], $row->comment, $row->contact_ok ? 'Áno' : 'Nie', $r['responded'] )
			),
			';'
		);
	}
	fclose( $out );
	exit;
}

/** Neutralize spreadsheet formula injection from public comments. */
function nvms_csv_safe( $value ) {
	$value = (string) $value;
	return ( '' !== $value && false !== strpos( "=+-@\t\r", $value[0] ) ) ? "'" . $value : $value;
}

function nvms_backfill() {
	nvms_check( 'nvms_backfill' );
	$year = absint( $_POST['year'] ?? 0 );
	if ( $year < 2020 || $year > 2100 ) {
		wp_die( 'Neplatný rok.' );
	}

	$base = array(
		'post_type'      => 'ponuka',
		'post_status'    => 'any',
		'posts_per_page' => -1,
		'fields'         => 'ids',
		'no_found_rows'  => true,
	);
	$ids = array_unique(
		array_merge(
			get_posts( $base + array( 'date_query' => array( array( 'year' => $year ) ) ) ),
			get_posts( $base + array( 'meta_query' => array( array( 'key' => 'do', 'value' => $year . '0101', 'compare' => '>=' ) ) ) )
		)
	);

	$count = 0;
	foreach ( $ids as $ponuka_id ) {
		foreach ( nvms_ids( get_post_meta( $ponuka_id, 'dobrovolnici', true ) ) as $user_id ) {
			$count += (int) nvms_record_signup( $user_id, $ponuka_id, 'backfill' );
		}
	}

	$done          = (array) get_option( 'nvms_backfill_done', array() );
	$done[ $year ] = time();
	update_option( 'nvms_backfill_done', $done, false );

	wp_safe_redirect( admin_url( 'admin.php?page=nvms-feedback&nvms_msg=backfill&count=' . $count ) );
	exit;
}

function nvms_send_test() {
	nvms_check( 'nvms_test' );
	$row    = (object) array(
		'token'        => NVMS_PREVIEW_TOKEN,
		'user_id'      => get_current_user_id(),
		'ponuka_title' => 'Ukážková ponuka',
		'org_name'     => 'Ukážková organizácia',
		'source'       => empty( $_POST['backfill'] ) ? 'signup' : 'backfill',
	);
	$to     = sanitize_email( wp_unslash( $_POST['to'] ?? '' ) );
	$result = is_email( $to ) ? nvms_send_feedback_email( $row, $to ) : 'Neplatná e-mailová adresa';
	if ( true !== $result ) {
		set_transient( 'nvms_test_error', $result, MINUTE_IN_SECONDS );
	}
	wp_safe_redirect( admin_url( 'admin.php?page=nvms-feedback&nvms_msg=' . ( true === $result ? 'test' : 'testfail' ) ) );
	exit;
}
