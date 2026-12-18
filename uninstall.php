<?php
/**
 * Removes plugin data on uninstall (not on deactivation), on every site of a multisite network.
 * The feedback page is left in place.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

function nvms_uninstall_site() {
	global $wpdb;
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}nvms_feedback" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange
	foreach ( array( 'nvms_db_version', 'nvms_page_id', 'nvms_auto_from', 'nvms_backfill_done', 'nvms_color_brand', 'nvms_color_accent', 'nvms_email_logo', 'nvms_daily_limit', 'nvms_brevo_api_key', 'nvms_alert_email', 'nvms_offers_url', 'nvms_account_enabled', 'nvms_account_page_id' ) as $option ) {
		delete_option( $option );
	}
	wp_clear_scheduled_hook( 'nvms_send_feedback_emails' );
	wp_clear_scheduled_hook( 'archive_old_ponuka_posts_event' );
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $site_id ) {
		switch_to_blog( $site_id );
		nvms_uninstall_site();
		restore_current_blog();
	}
} else {
	nvms_uninstall_site();
}
