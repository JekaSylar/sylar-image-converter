<?php
/**
 * Uploads, deletion, redirects and scheduled tasks.
 *
 * @package Sylar_Image_Converter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WordPress hooks.
 */
class SYIC_Hooks {

	/**
	 * Registers hooks.
	 */
	public static function init() {
		add_action( 'add_attachment', array( __CLASS__, 'mark_upload' ) );
		add_filter( 'wp_generate_attachment_metadata', array( __CLASS__, 'convert_upload' ), 99, 2 );
		add_filter( 'wp_client_side_media_processing_enabled', array( __CLASS__, 'server_side_thumbnails' ) );
		add_action( 'delete_attachment', array( __CLASS__, 'delete_attachment' ) );
		add_action( 'template_redirect', array( __CLASS__, 'redirect' ), 1 );
		add_action( SYIC_Store::CRON, array( 'SYIC_Cleaner', 'check' ), 1, 0 );
		add_action( SYIC_Store::CRON, array( 'SYIC_Store', 'prune_log' ), 5, 0 );
		add_action( SYIC_Store::CRON, array( 'SYIC_Jobs', 'purge' ), 6, 0 );
		add_action( SYIC_Store::CRON, array( 'SYIC_Runner', 'purge' ), 7, 0 );
		add_action( 'syic_purge_page_cache', array( __CLASS__, 'purge_page_cache' ) );
	}

	/**
	 * Whether new uploads should be converted now.
	 *
	 * @return bool
	 */
	private static function auto_enabled() {
		return SYIC_Settings::get( 'auto' ) && ! SYIC_Settings::conflicts();
	}

	/**
	 * Marks a new upload. Regenerating the thumbnails of older images must not convert them.
	 *
	 * @param int $id Attachment ID.
	 */
	public static function mark_upload( $id ) {
		if ( self::auto_enabled() && in_array( get_post_mime_type( $id ), SYIC_Settings::mimes(), true ) ) {
			update_post_meta( $id, SYIC_Store::PENDING, time() );
		}
	}

	/**
	 * Converts an upload after WordPress has created all the thumbnails.
	 *
	 * Works for the media library, post editors, featured images and the REST API.
	 * After any error the original upload is kept.
	 *
	 * @param array $metadata Metadata.
	 * @param int   $id       Attachment ID.
	 * @return array
	 */
	public static function convert_upload( $metadata, $id ) {
		$marked = (int) get_post_meta( $id, SYIC_Store::PENDING, true );
		if ( ! $marked || ! is_array( $metadata ) ) {
			return $metadata;
		}
		delete_post_meta( $id, SYIC_Store::PENDING );

		// An old mark means a delayed retry: the image may already be in use, so check the links.
		$result = SYIC_Converter::convert(
			$id,
			array(),
			array(
				'fresh'    => time() - $marked < 10 * MINUTE_IN_SECONDS,
				'metadata' => $metadata,
			)
		);

		return ! is_wp_error( $result ) && 'converted' === $result['status'] ? $result['metadata'] : $metadata;
	}

	/**
	 * Keeps thumbnail creation on the server: browser-side processing uploads thumbnails
	 * separately, after the attachment has been created.
	 *
	 * @param bool $enabled Whether browser-side processing is enabled.
	 * @return bool
	 */
	public static function server_side_thumbnails( $enabled ) {
		return self::auto_enabled() ? false : $enabled;
	}

	/**
	 * Cleans up when an attachment is deleted.
	 *
	 * @param int $id Attachment ID.
	 */
	public static function delete_attachment( $id ) {
		if ( '' === SYIC_Store::state( $id ) ) {
			return;
		}

		// After an interruption both sets of files can exist. WordPress deletes only the current set.
		if ( in_array( SYIC_Store::state( $id ), array( 'processing', 'restoring' ), true ) ) {
			$record = SYIC_Store::record( $id );
			foreach ( array( 'old_files', 'new_files' ) as $set ) {
				foreach ( isset( $record[ $set ] ) ? $record[ $set ] : array() as $file => $hash ) {
					if ( '' !== $hash && SYIC_Store::hash( SYIC_Store::base() . $file ) === $hash ) {
						SYIC_Encoder::remove( SYIC_Store::base() . $file );
					}
				}
			}
		}

		SYIC_Store::delete_redirects( $id );
		SYIC_Store::remove_folder( 'backup', $id );
		SYIC_Store::remove_folder( 'tmp', $id );
	}

	/**
	 * Redirects old image URLs if the web server passes missing files to WordPress.
	 */
	public static function redirect() {
		if ( ! is_404() || ! SYIC_Settings::get( 'redirects' ) || empty( $_SERVER['REQUEST_URI'] ) ) {
			return;
		}

		$uri    = (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Used only as a hash.
		$prefix = trailingslashit( (string) wp_parse_url( wp_get_upload_dir()['baseurl'], PHP_URL_PATH ) );
		if ( 0 !== strpos( $uri, $prefix ) || ! preg_match( '/\.(?:jpe?g|png|gif|bmp|webp|avif)$/i', $uri ) ) {
			return;
		}

		$found = SYIC_Store::find_redirect( rawurldecode( substr( $uri, strlen( $prefix ) ) ) );
		if ( ! $found || ! is_file( SYIC_Store::base() . $found['new_path'] ) ) {
			return;
		}

		$url = trailingslashit( wp_get_upload_dir()['baseurl'] ) . implode( '/', array_map( 'rawurlencode', explode( '/', $found['new_path'] ) ) );

		// The redirect is temporary while the original can still be restored.
		wp_safe_redirect( set_url_scheme( $url ), 'final' === SYIC_Store::state( (int) $found['attachment_id'] ) ? 301 : 302, 'Sylar Image Converter' );
		exit;
	}

	/**
	 * Tells other code that links have changed, and schedules a page cache purge.
	 *
	 * @param int $id Attachment ID.
	 */
	public static function changed( $id ) {
		/**
		 * Fires after links to an image have changed. Themes can clear their own caches here.
		 *
		 * @param int $id Attachment ID.
		 */
		do_action( 'sylar_image_converter_changed', $id );

		if ( ! wp_next_scheduled( 'syic_purge_page_cache' ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'syic_purge_page_cache' );
		}
	}

	/**
	 * Clears the caches of popular page cache plugins.
	 */
	public static function purge_page_cache() {
		foreach ( array( 'rocket_clean_domain', 'w3tc_flush_all', 'wp_cache_clear_cache', 'sg_cachepress_purge_cache', 'wpfc_clear_all_cache' ) as $function ) {
			if ( function_exists( $function ) ) {
				call_user_func( $function );
			}
		}
		do_action( 'litespeed_purge_all' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals

		/**
		 * Fires when page caches should be cleared.
		 */
		do_action( 'sylar_image_converter_purge_cache' );
	}
}
