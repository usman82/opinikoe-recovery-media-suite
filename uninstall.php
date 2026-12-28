<?php
/**
 * Uninstall handler for Opinikoe Recovery & Media Suite.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$options = array(
	'odr_storage',
	'odr_google_oauth_config',
	'odr_google_auth',
	'odr_google_folder',
	'odr_last_restore',
	'odr_schedule_settings',
	'odr_backup_settings',
	'odr_activity_log',
);

foreach ( $options as $option ) {
	delete_option( $option );
}

delete_transient( 'opinikoe_mm_ref_index' );
delete_transient( 'opinikoe_mm_scan_results' );

wp_clear_scheduled_hook( 'odr_scheduled_backup_event' );
