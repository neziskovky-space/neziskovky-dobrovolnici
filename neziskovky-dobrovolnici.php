<?php
/**
 * Plugin Name:       Neziskovky - Dobrovoľníci
 * Plugin URI:        https://neziskovky.space
 * Description:       Systém správy dobrovoľníkov. Hodnotiaci e-mail mesiac po prihlásení na ponuku, ukladanie a export spätnej väzby.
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

if ( is_admin() ) {
	require_once NVMS_DIR . 'includes/admin.php';
}

register_activation_hook( __FILE__, 'nvms_activate' );
register_deactivation_hook( __FILE__, 'nvms_deactivate' );

function nvms_activate() {
	nvms_install_table();
	nvms_maybe_create_page();
	nvms_ensure_cron();
}

/** Also runs on every request: cron events can be lost (concurrent cron array writes), so re-create if missing. */
function nvms_ensure_cron() {
	if ( ! wp_next_scheduled( 'nvms_send_feedback_emails' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'nvms_send_feedback_emails' );
	}
}
add_action( 'init', 'nvms_ensure_cron' );

function nvms_deactivate() {
	wp_clear_scheduled_hook( 'nvms_send_feedback_emails' );
}

// Per site (multisite-safe): activation hooks don't run on every site of a network, so install lazily.
add_action(
	'init',
	function () {
		if ( get_option( 'nvms_db_version' ) !== NVMS_DB_VERSION ) {
			nvms_install_table();
			nvms_maybe_create_page();
		}
	}
);
