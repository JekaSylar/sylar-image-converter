<?php
/**
 * Uninstall: removes only settings, the log and scheduled tasks.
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
delete_transient( 'syic_server_test' );
wp_clear_scheduled_hook( 'syic_purge_backups' );
wp_clear_scheduled_hook( 'syic_purge_page_cache' );
