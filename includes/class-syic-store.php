<?php
/**
 * Records, backup files, redirects, lock and error log.
 *
 * @package Sylar_Image_Converter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plugin storage.
 *
 * Attachment states (_syic_state):
 *  - processing: files are ready, links are being updated; can be resumed;
 *  - backup:     converted, originals are in the backup folder;
 *  - final:      converted, originals are deleted;
 *  - restoring:  the original is being restored; can be resumed.
 */
class SYIC_Store {

	const STATE    = '_syic_state';
	const RECORD   = '_syic_record';
	const SKIP     = '_syic_skip';
	const EXCLUDED = '_syic_excluded';
	const UNTIL    = '_syic_backup_until';
	const PENDING  = '_syic_pending';
	const LOG      = 'syic_log';
	const CRON     = 'syic_purge_backups';
	const FOLDER   = 'sylar-image-converter';

	const LOG_DAYS  = 7;
	const LOG_LIMIT = 500;

	/**
	 * Why an image is excluded.
	 */
	const REASONS = array( 'manual', 'restore' );

	/**
	 * Activation: creates the redirect table and the daily task.
	 */
	public static function activate() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta(
			'CREATE TABLE ' . self::table() . " (
			old_hash char(32) NOT NULL,
			attachment_id bigint(20) unsigned NOT NULL,
			new_path text NOT NULL,
			PRIMARY KEY  (old_hash),
			KEY attachment_id (attachment_id)
			) {$wpdb->get_charset_collate()};"
		);
		SYIC_Jobs::create_tables();

		update_option( 'syic_version', SYIC_VERSION, true );
		self::schedule();
	}

	/**
	 * Deactivation: backups and records stay in place.
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON );
		wp_clear_scheduled_hook( 'syic_purge_page_cache' );
		wp_clear_scheduled_hook( SYIC_Runner::CRON );
	}

	/**
	 * Makes sure the daily task exists.
	 */
	public static function schedule() {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
		}
	}

	/**
	 * Redirect table name.
	 *
	 * @return string
	 */
	private static function table() {
		global $wpdb;

		return $wpdb->prefix . 'syic_redirects';
	}

	/**
	 * Uploads folder path.
	 *
	 * @return string With a trailing slash.
	 */
	public static function base() {
		return trailingslashit( wp_get_upload_dir()['basedir'] );
	}

	/**
	 * Path relative to uploads. Independent of the Windows or Linux slash style.
	 *
	 * @param string $path Absolute path.
	 * @return string Empty when the file is outside uploads.
	 */
	public static function relative( $path ) {
		$path = wp_normalize_path( $path );
		$base = wp_normalize_path( self::base() );

		return 0 === strpos( $path, $base ) && 0 === validate_file( substr( $path, strlen( $base ) ) ) ? substr( $path, strlen( $base ) ) : '';
	}

	/**
	 * A folder for one attachment.
	 *
	 * @param string $type backup or tmp.
	 * @param int    $id   Attachment ID.
	 * @return string With a trailing slash.
	 */
	public static function folder( $type, $id ) {
		return self::base() . self::FOLDER . '/' . $type . '/' . (int) $id . '/';
	}

	/**
	 * Creates a folder and protects the plugin storage from direct access on Apache.
	 *
	 * @param string $dir Folder path.
	 * @return bool
	 */
	public static function make_dir( $dir ) {
		if ( ! wp_mkdir_p( $dir ) ) {
			return false;
		}

		$root = self::base() . self::FOLDER . '/';
		if ( is_dir( $root ) && ! is_file( $root . '.htaccess' ) ) {
			// phpcs:disable WordPress.WP.AlternativeFunctions
			file_put_contents( $root . '.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" );
			file_put_contents( $root . 'index.php', "<?php\n// Silence is golden.\n" );
			// phpcs:enable
		}

		return true;
	}

	/**
	 * Deletes a folder created by folder().
	 *
	 * @param string $type backup or tmp.
	 * @param int    $id   Attachment ID.
	 */
	public static function remove_folder( $type, $id ) {
		$dir = self::folder( $type, $id );
		if ( (int) $id <= 0 || ! is_dir( $dir ) ) {
			return;
		}

		$items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $items as $item ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			$item->isDir() && ! $item->isLink() ? @rmdir( $item->getPathname() ) : @unlink( $item->getPathname() );
		}
		unset( $items );
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
	}

	/**
	 * Fingerprint used to make sure that only our own files are moved or deleted.
	 *
	 * @param string $file Absolute path.
	 * @return string Empty when the file does not exist.
	 */
	public static function hash( $file ) {
		clearstatcache( true, $file );

		return is_file( $file ) ? (string) sha1_file( $file ) : '';
	}

	/**
	 * Current state of an attachment.
	 *
	 * @param int $id Attachment ID.
	 * @return string
	 */
	public static function state( $id ) {
		return (string) get_post_meta( $id, self::STATE, true );
	}

	/**
	 * Conversion record.
	 *
	 * @param int $id Attachment ID.
	 * @return array
	 */
	public static function record( $id ) {
		$record = get_post_meta( $id, self::RECORD, true );

		return is_array( $record ) ? $record : array();
	}

	/**
	 * Excludes an image from conversion. The reason of an earlier exclusion is kept.
	 *
	 * @param int    $id     Attachment ID.
	 * @param string $reason One of REASONS.
	 */
	public static function exclude( $id, $reason ) {
		if ( ! get_post_meta( $id, self::EXCLUDED, true ) ) {
			update_post_meta( $id, self::EXCLUDED, $reason . ':' . time() );
		}
	}

	/**
	 * Reason and time of an exclusion. They were not saved before version 1.6.0.
	 *
	 * @param int $id Attachment ID.
	 * @return array array( reason, time ), or an empty string and 0 if unknown.
	 */
	public static function exclusion( $id ) {
		$parts = explode( ':', (string) get_post_meta( $id, self::EXCLUDED, true ) );

		return isset( $parts[1] ) && in_array( $parts[0], self::REASONS, true ) ? array( $parts[0], (int) $parts[1] ) : array( '', 0 );
	}

	/**
	 * Saves the record first and the state second.
	 *
	 * @param int        $id     Attachment ID.
	 * @param string     $state  State.
	 * @param array|null $record Record, or null to keep the current one.
	 * @return bool Whether the state was stored.
	 */
	public static function save( $id, $state, $record = null ) {
		if ( null !== $record ) {
			update_post_meta( $id, self::RECORD, wp_slash( $record ) );
			if ( self::record( $id ) !== $record ) {
				return false;
			}
		}
		update_post_meta( $id, self::STATE, $state );

		return self::state( $id ) === $state;
	}

	/**
	 * Removes the conversion record.
	 *
	 * @param int $id Attachment ID.
	 */
	public static function forget( $id ) {
		foreach ( array( self::STATE, self::RECORD, self::UNTIL, self::SKIP ) as $key ) {
			delete_post_meta( $id, $key );
		}
	}

	/**
	 * Cancels a conversion. If the image had already been converted before, its earlier record returns.
	 *
	 * @param int   $id     Attachment ID.
	 * @param array $record Record of the cancelled conversion.
	 */
	public static function rewind( $id, $record ) {
		if ( empty( $record['previous'] ) ) {
			self::forget( $id );
			return;
		}

		// The state changes first: the earlier record has no backup, so it must never look restorable.
		update_post_meta( $id, self::STATE, 'final' );
		update_post_meta( $id, self::RECORD, wp_slash( $record['previous'] ) );
		delete_post_meta( $id, self::UNTIL );
		delete_post_meta( $id, self::SKIP );
	}

	/**
	 * Disk space saved by a conversion and all the earlier ones of the same image.
	 *
	 * @param array $record Record, which can be empty.
	 * @return int
	 */
	public static function saved_bytes( $record ) {
		$record = wp_parse_args(
			$record,
			array(
				'old_bytes'     => 0,
				'new_bytes'     => 0,
				'disk_bytes'    => 0,
				'earlier_bytes' => 0,
			)
		);

		return (int) ( max( $record['old_bytes'], $record['disk_bytes'] ) - $record['new_bytes'] + $record['earlier_bytes'] );
	}

	/**
	 * Takes the global lock: two conversions must not edit the same post at once.
	 *
	 * @param int $wait Seconds to wait.
	 * @return bool
	 */
	public static function lock( $wait ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::lock_name(), $wait ) );
	}

	/**
	 * Releases the lock. MySQL also releases it when the request ends or crashes.
	 */
	public static function unlock() {
		global $wpdb;

		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name() ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Lock name that is unique to this site.
	 *
	 * @return string
	 */
	private static function lock_name() {
		global $wpdb;

		return 'syic_' . md5( DB_NAME . $wpdb->prefix );
	}

	/**
	 * Points the existing redirects of an attachment to other files.
	 *
	 * @param int   $id  Attachment ID.
	 * @param array $map Current path => new path.
	 */
	private static function move_redirects( $id, $map ) {
		global $wpdb;

		foreach ( $map as $from => $to ) {
			// phpcs:ignore WordPress.DB
			$wpdb->update(
				self::table(),
				array( 'new_path' => $to ),
				array(
					'attachment_id' => $id,
					'new_path'      => $from,
				),
				array( '%s' ),
				array( '%d', '%s' )
			);
		}
	}

	/**
	 * Saves redirects from the old paths. Redirects from earlier conversions lead to the new files too.
	 *
	 * @param int   $id  Attachment ID.
	 * @param array $map Old path => new path.
	 */
	public static function add_redirects( $id, $map ) {
		global $wpdb;

		self::move_redirects( $id, $map );
		foreach ( $map as $old => $new ) {
			// phpcs:ignore WordPress.DB
			$wpdb->replace(
				self::table(),
				array(
					'old_hash'      => md5( $old ),
					'attachment_id' => $id,
					'new_path'      => $new,
				),
				array( '%s', '%d', '%s' )
			);
		}
	}

	/**
	 * Removes the redirects of a cancelled conversion and keeps those of the earlier ones.
	 *
	 * @param int   $id      Attachment ID.
	 * @param array $map     Old path => new path.
	 * @param array $reverse New path => old path.
	 */
	public static function revert_redirects( $id, $map, $reverse ) {
		global $wpdb;

		foreach ( array_keys( $map ) as $old ) {
			// phpcs:ignore WordPress.DB
			$wpdb->delete(
				self::table(),
				array(
					'old_hash'      => md5( $old ),
					'attachment_id' => $id,
				),
				array( '%s', '%d' )
			);
		}
		self::move_redirects( $id, $reverse );
	}

	/**
	 * Deletes the redirects of an attachment.
	 *
	 * @param int $id Attachment ID.
	 */
	public static function delete_redirects( $id ) {
		global $wpdb;

		$wpdb->delete( self::table(), array( 'attachment_id' => $id ), array( '%d' ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Finds a redirect.
	 *
	 * @param string $path Old path relative to uploads.
	 * @return array|null array( attachment_id, new_path ).
	 */
	public static function find_redirect( $path ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB
		return $wpdb->get_row( $wpdb->prepare( 'SELECT attachment_id, new_path FROM ' . self::table() . ' WHERE old_hash = %s', md5( $path ) ), ARRAY_A );
	}

	/**
	 * Deletes one backup after checking that the converted image exists.
	 *
	 * @param int $id Attachment ID.
	 * @return int|WP_Error Freed bytes.
	 */
	private static function delete_backup( $id ) {
		$record = self::record( $id );
		foreach ( isset( $record['new_files'] ) ? array_keys( $record['new_files'] ) : array( '' ) as $file ) {
			if ( ! is_file( self::base() . $file ) ) {
				return new WP_Error( 'syic_incomplete', __( 'The backup was kept because some converted files are missing.', 'sylar-image-converter' ) );
			}
		}

		$bytes = 0;
		foreach ( array_keys( $record['old_files'] ) as $file ) {
			$path   = self::folder( 'backup', $id ) . $file;
			$bytes += is_file( $path ) ? (int) filesize( $path ) : 0;
		}

		// The state changes first: a partly deleted backup must never look restorable.
		if ( ! self::save( $id, 'final' ) ) {
			return new WP_Error( 'syic_record', __( 'The conversion data could not be saved.', 'sylar-image-converter' ) );
		}
		delete_post_meta( $id, self::UNTIL );
		self::remove_folder( 'backup', $id );

		return $bytes;
	}

	/**
	 * Deletes the backups of several images. Images without a backup are ignored.
	 *
	 * @param int[] $ids Attachment IDs.
	 * @return array|WP_Error array( deleted, freed, failed => ID => error message ).
	 */
	public static function delete_backups( $ids ) {
		if ( ! self::lock( 20 ) ) {
			return new WP_Error( 'syic_locked', __( 'Another image is being processed. Please try again.', 'sylar-image-converter' ) );
		}

		$result = array(
			'deleted' => 0,
			'freed'   => 0,
			'failed'  => array(),
		);
		foreach ( $ids as $id ) {
			wp_cache_delete( $id, 'post_meta' ); // The image may have been restored while this request was waiting.
			if ( 'backup' !== self::state( $id ) ) {
				continue;
			}

			$freed = self::delete_backup( $id );
			if ( is_wp_error( $freed ) ) {
				$result['failed'][ $id ] = $freed->get_error_message();
				self::log( $id, $freed->get_error_message(), 'delete' );
			} else {
				++$result['deleted'];
				$result['freed'] += $freed;
			}
		}
		self::unlock();

		return $result;
	}

	/**
	 * Daily task: deletes expired backups.
	 */
	public static function purge() {
		global $wpdb;

		// phpcs:ignore WordPress.DB
		$ids    = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND CAST(meta_value AS UNSIGNED) <= %d ORDER BY meta_id LIMIT 200", self::UNTIL, time() ) );
		$result = self::delete_backups( array_map( 'intval', $ids ) );
		if ( is_wp_error( $result ) ) {
			return;
		}

		// Try these again later, so that they never block the other backups.
		foreach ( array_keys( $result['failed'] ) as $id ) {
			update_post_meta( $id, self::UNTIL, time() + DAY_IN_SECONDS );
		}
	}

	/**
	 * Adds an error to the log. A repeated error replaces its older copy.
	 *
	 * @param int    $id      Attachment ID.
	 * @param string $message Message.
	 * @param string $task    convert, schedule, test, restore, upload or delete.
	 */
	public static function log( $id, $message, $task = '' ) {
		$message = wp_strip_all_tags( $message );
		$log     = array();
		foreach ( self::log_entries() as $row ) {
			if ( $row['id'] !== (int) $id || $row['message'] !== $message ) {
				$log[] = $row;
			}
		}
		$log[] = array(
			'time'    => time(),
			'id'      => (int) $id,
			'task'    => $task,
			'message' => $message,
		);

		update_option( self::LOG, array_slice( $log, -self::LOG_LIMIT ), false );
	}

	/**
	 * Errors from the last LOG_DAYS days, oldest first. Older ones are hidden even if WP-Cron does not run.
	 *
	 * @return array[]
	 */
	public static function log_entries() {
		$log   = get_option( self::LOG, array() );
		$since = time() - self::LOG_DAYS * DAY_IN_SECONDS;

		return array_values(
			array_filter(
				is_array( $log ) ? $log : array(),
				static function ( $row ) use ( $since ) {
					return is_array( $row ) && isset( $row['time'], $row['id'], $row['message'] ) && $row['time'] > $since;
				}
			)
		);
	}

	/**
	 * Daily task: deletes old errors from the database.
	 */
	public static function prune_log() {
		$log = get_option( self::LOG );
		if ( false === $log ) {
			return;
		}

		$fresh = self::log_entries();
		if ( ! $fresh ) {
			delete_option( self::LOG );
		} elseif ( $fresh !== $log ) {
			update_option( self::LOG, $fresh, false );
		}
	}
}
