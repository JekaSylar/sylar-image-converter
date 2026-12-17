<?php
/**
 * Uninstall: removes only settings, logs and scheduled tasks with their journals.
 *
 * Images, backups, conversion records and redirects are kept on purpose:
 * after the plugin is installed again, originals can still be restored.
 *
 * @package Sylar_Image_Converter
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'syic_settings' );
delete_option( 'syic_log' );
delete_option( 'syic_version' );
delete_option( 'syic_cron_log' );
delete_option( 'syic_runner' );
delete_option( 'syic_worker' );
delete_option( 'syic_cleaner' );
delete_option( 'syic_cron_alert' );
delete_transient( 'syic_server_test' );

global $wpdb;
// phpcs:disable WordPress.DB
foreach ( array( 'jobs', 'job_items', 'job_runs' ) as $syic_table ) {
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}syic_{$syic_table}" );
}
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'syic\\_token\\_%'" );
// phpcs:enable

wp_clear_scheduled_hook( 'syic_run_jobs' );
wp_clear_scheduled_hook( 'syic_purge_backups' );
wp_clear_scheduled_hook( 'syic_purge_page_cache' );
wp_clear_scheduled_hook( 'syic_clean_backups' );

// The archive is only a copy for downloading, so it is removed with the plugin.
$syic_archive = trailingslashit( wp_get_upload_dir()['basedir'] ) . 'sylar-image-converter/archive/';
foreach ( is_dir( $syic_archive ) ? (array) scandir( $syic_archive ) : array() as $syic_file ) {
	if ( is_file( $syic_archive . $syic_file ) ) {
		wp_delete_file( $syic_archive . $syic_file );
	}
}
@rmdir( $syic_archive ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
delete_option( 'syic_archive' );
