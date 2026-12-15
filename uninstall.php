<?php
/**
 * Removes plugin data on uninstall (not on deactivation). The feedback page is left in place.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}nvms_feedback" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange

foreach ( array( 'nvms_db_version', 'nvms_page_id', 'nvms_template_id', 'nvms_brevo_key', 'nvms_auto_from', 'nvms_backfill_done' ) as $option ) {
	delete_option( $option );
}
wp_clear_scheduled_hook( 'nvms_send_feedback_emails' );
