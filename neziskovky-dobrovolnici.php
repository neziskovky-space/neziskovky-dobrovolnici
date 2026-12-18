<?php
/**
 * Plugin Name:       Neziskovky - Dobrovoľníci
 * Plugin URI:        https://neziskovky.space
 * Description:       Systém správy dobrovoľníkov: ponuky, organizácie a prístupy, prihlasovanie dobrovoľníkov, hodnotiaci e-mail a export spätnej väzby.
 * Version:           0.1.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Martin Starosta
 * Author URI:        https://neziskovky.space
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       neziskovky-dobrovolnici
 */

defined( 'ABSPATH' ) || exit;

define( 'NVMS_VERSION', '0.1.0' );
define( 'NVMS_DIR', plugin_dir_path( __FILE__ ) );

require_once NVMS_DIR . 'includes/db.php';
require_once NVMS_DIR . 'includes/signups.php';
require_once NVMS_DIR . 'includes/email.php';
require_once NVMS_DIR . 'includes/feedback-page.php';
require_once NVMS_DIR . 'includes/account-data.php';
require_once NVMS_DIR . 'includes/account.php';
require_once NVMS_DIR . 'includes/account-actions.php';

// Moved from Code Snippets. Loads only once those snippets are deactivated (they run at plugins_loaded:1),
// so deploying never double-hooks signups or emails.
add_action(
	'plugins_loaded',
	function () {
		if ( ! function_exists( 'set_post_title_from_acf_field' ) ) {
			require_once NVMS_DIR . 'includes/access.php';
			require_once NVMS_DIR . 'includes/volunteers.php';
		} elseif ( is_admin() ) {
			add_action(
				'admin_notices',
				function () {
					if ( current_user_can( 'manage_options' ) ) {
						echo '<div class="notice notice-warning"><p>Neziskovky - Dobrovoľníci: deaktivujte snippety „Volunteers Management“ a „AJAX Snippets“ (Snippets), ich kód je už v plugine.</p></div>';
					}
				}
			);
		}
	},
	20
);

if ( is_admin() ) {
	require_once NVMS_DIR . 'includes/admin.php';
}

register_activation_hook( __FILE__, 'nvms_activate' );
register_deactivation_hook( __FILE__, 'nvms_deactivate' );

function nvms_activate() {
	nvms_install_table();
	nvms_maybe_create_page();
	nvms_maybe_create_account_page();
	nvms_ensure_cron();
}

/** Also runs on every request: cron events can be lost (concurrent cron array writes), so re-create if missing. */
function nvms_ensure_cron() {
	if ( ! wp_next_scheduled( 'nvms_send_feedback_emails' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'nvms_send_feedback_emails' );
	}
	if ( defined( 'NVMS_ARCHIVE_HOOK' ) && ! wp_next_scheduled( NVMS_ARCHIVE_HOOK ) ) {
		wp_schedule_event( time(), 'daily', NVMS_ARCHIVE_HOOK );
	}
}
add_action( 'init', 'nvms_ensure_cron' );

function nvms_deactivate() {
	wp_clear_scheduled_hook( 'nvms_send_feedback_emails' );
	wp_clear_scheduled_hook( 'archive_old_ponuka_posts_event' );
}

// Per site (multisite-safe): activation hooks don't run on every site of a network, so install lazily.
add_action(
	'init',
	function () {
		if ( get_option( 'nvms_db_version' ) !== NVMS_DB_VERSION ) {
			nvms_install_table();
			nvms_maybe_create_page();
			nvms_maybe_create_account_page();
		}
	}
);
