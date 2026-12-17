<?php
/**
 * Converts and restores attachments.
 *
 * Old and new files both stay in place while links are being updated, so an interrupted
 * process never leaves broken images. Originals are removed only after a second link check.
 *
 * @package Sylar_Image_Converter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Conversion workflow.
 */
class SYIC_Converter {

	/**
	 * Task that is running now: array( id, task ). Used to log fatal errors.
	 *
	 * @var array|null
	 */
	private static $active = null;

	/**
	 * Whether the fatal error handler is registered.
	 *
	 * @var bool
	 */
	private static $watching = false;

	/**
	 * Converts an attachment.
	 *
	 * @param int   $id       Attachment ID.
	 * @param array $override Per-image format, quality and max_edge.
	 * @param array $args {
	 *     Optional arguments.
	 *
	 *     @type bool       $dry      Only compare sizes and check links.
	 *     @type bool       $fresh    A new upload, which cannot be linked anywhere yet.
	 *     @type array|null $metadata Metadata that has not been saved yet.
	 *     @type string     $task     Task name for the log. Detected automatically if it is empty.
	 * }
	 * @return array|WP_Error array( status, message, old_bytes, new_bytes, ... ).
	 */
	public static function convert( $id, $override = array(), $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'dry'      => false,
				'fresh'    => false,
				'metadata' => null,
				'task'     => '',
			)
		);

		$task = $args['dry'] ? 'test' : ( is_array( $args['metadata'] ) ? 'upload' : 'convert' );
		$task = $args['task'] ? $args['task'] : $task;

		return self::guarded(
			$id,
			$task,
			static function () use ( $id, $override, $args ) {
				return self::do_convert( $id, $override, $args );
			}
		);
	}

	/**
	 * Restores the original files from the backup.
	 *
	 * @param int  $id      Attachment ID.
	 * @param bool $exclude Exclude the image from later bulk conversions.
	 * @return array|WP_Error
	 */
	public static function restore( $id, $exclude = true ) {
		return self::guarded(
			$id,
			'restore',
			static function () use ( $id, $exclude ) {
				return self::do_restore( $id, $exclude );
			}
		);
	}

	/**
	 * Runs a task under the lock, turns exceptions into errors and cleans temporary files.
	 *
	 * @param int      $id       Attachment ID.
	 * @param string   $task     Task name for the log: convert, schedule, test, restore or upload.
	 * @param callable $callback Task.
	 * @return array|WP_Error
	 */
	private static function guarded( $id, $task, $callback ) {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		if ( ! SYIC_Store::lock( 20 ) ) {
			return new WP_Error( 'syic_locked', __( 'Another image is being processed. Please try again.', 'sylar-image-converter' ) );
		}

		if ( ! self::$watching ) {
			register_shutdown_function( array( __CLASS__, 'log_fatal' ) );
			self::$watching = true;
		}
		self::$active = array( $id, $task );

		// Another request may have changed the attachment while this one was waiting.
		wp_cache_delete( $id, 'post_meta' );
		clean_post_cache( $id );

		try {
			$result = call_user_func( $callback );
		} catch ( Throwable $error ) {
			$result = new WP_Error( 'syic_exception', $error->getMessage() );
		}

		SYIC_Store::remove_folder( 'tmp', $id );
		SYIC_Store::unlock();
		self::$active = null;

		if ( is_wp_error( $result ) ) {
			SYIC_Store::log( $id, $result->get_error_message(), $task );
		}

		return $result;
	}

	/**
	 * Logs an error that stopped PHP, for example a memory or time limit.
	 *
	 * The conversion state is not changed: an interrupted task can be continued as usual.
	 * If no memory is left even for this, the script reports the failed request instead.
	 *
	 * @return string Message, or empty if nothing was interrupted.
	 */
	public static function log_fatal() {
		if ( ! self::$active ) {
			return '';
		}

		list( $id, $task ) = self::$active;
		self::$active      = null;

		$error = error_get_last();
		$text  = $error && in_array( $error['type'], array( E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR ), true ) ? (string) strtok( $error['message'], "\n" ) : '';
		if ( false !== strpos( $text, 'Allowed memory size' ) || false !== strpos( $text, 'Out of memory' ) ) {
			$message = __( 'Not enough PHP memory for this image.', 'sylar-image-converter' );
		} elseif ( false !== strpos( $text, 'Maximum execution time' ) ) {
			$message = __( 'The server time limit was reached.', 'sylar-image-converter' );
		} else {
			$message = trim( __( 'The server stopped the processing.', 'sylar-image-converter' ) . ' ' . $text );
		}

		SYIC_Store::log( $id, $message, $task );
		SYIC_Store::remove_folder( 'tmp', $id );

		return $message;
	}

	/**
	 * Why an attachment cannot be converted.
	 *
	 * @param int $id Attachment ID.
	 * @return string Empty when it can be converted.
	 */
	public static function blocked( $id ) {
		if ( ! in_array( get_post_mime_type( $id ), SYIC_Settings::SOURCES, true ) ) {
			return __( 'Only JPEG, PNG, GIF, BMP, WebP and AVIF images can be converted.', 'sylar-image-converter' );
		}
		if ( get_post_meta( $id, SYIC_Store::EXCLUDED, true ) ) {
			return __( 'This image is excluded from conversion.', 'sylar-image-converter' );
		}
		if ( (int) get_option( 'site_icon' ) === (int) $id ) {
			return __( 'The site icon is not converted.', 'sylar-image-converter' );
		}
		if ( get_post_meta( $id, '_wp_attachment_backup_sizes', true ) ) {
			return __( 'This image was edited in WordPress and has its own edit backup, so it is skipped.', 'sylar-image-converter' );
		}

		return '';
	}

	/**
	 * Fingerprint of the options, so a skipped image is retried only after they change.
	 *
	 * @param array  $options Conversion options.
	 * @param string $mime    MIME type of the image.
	 * @return string
	 */
	public static function signature( $options, $mime ) {
		if ( 'image/' . $options['format'] === $mime ) {
			$options['recompress_min'] = (int) SYIC_Settings::get( 'recompress_min' );
		}

		return md5( (string) wp_json_encode( $options ) );
	}

	/**
	 * Conversion steps.
	 *
	 * @param int   $id       Attachment ID.
	 * @param array $override Per-image options.
	 * @param array $args     Arguments of convert().
	 * @return array|WP_Error
	 */
	private static function do_convert( $id, $override, $args ) {
		$state = SYIC_Store::state( $id );
		if ( 'processing' === $state ) {
			return $args['dry'] ? new WP_Error( 'syic_state', __( 'This conversion was interrupted. Start the conversion to finish it.', 'sylar-image-converter' ) ) : self::finish( $id, false );
		}
		if ( 'restoring' === $state ) {
			return new WP_Error( 'syic_state', __( 'The restore was interrupted. Click Restore again to finish it.', 'sylar-image-converter' ) );
		}
		if ( 'backup' === $state ) {
			// A new conversion would replace the record that is needed to restore the original.
			return new WP_Error( 'syic_state', __( 'This image still has a backup. Restore the original first and then convert it: the quality will be better.', 'sylar-image-converter' ) );
		}

		$conflicts = SYIC_Settings::conflicts();
		if ( $conflicts && ! $args['dry'] ) {
			/* translators: %s: plugin names. */
			return new WP_Error( 'syic_conflict', sprintf( __( 'Deactivate the other image converter first: %s', 'sylar-image-converter' ), implode( ', ', $conflicts ) ) );
		}

		$blocked = self::blocked( $id );
		if ( '' !== $blocked ) {
			return new WP_Error( 'syic_blocked', $blocked );
		}

		$mime       = (string) get_post_mime_type( $id );
		$options    = SYIC_Settings::conversion( $override );
		$recompress = 'image/' . $options['format'] === $mime;
		if ( $recompress && '' !== $state ) {
			return new WP_Error( 'syic_repeated', __( 'The plugin has already processed this image. Compressing it again in the same format would only reduce its quality.', 'sylar-image-converter' ) );
		}

		$main     = (string) get_attached_file( $id );
		$main_rel = SYIC_Store::relative( $main );
		$metadata = is_array( $args['metadata'] ) ? $args['metadata'] : wp_get_attachment_metadata( $id );
		if ( '' === $main_rel || ! is_file( $main ) || ! is_array( $metadata ) || empty( $metadata['width'] ) || empty( $metadata['file'] ) ) {
			return new WP_Error( 'syic_source', __( 'The source image is damaged or missing.', 'sylar-image-converter' ) );
		}
		if ( ! empty( $metadata['sources'] ) ) {
			return new WP_Error( 'syic_sources', __( 'Another plugin manages the formats of this image.', 'sylar-image-converter' ) );
		}

		// The full-size original is checked too: WordPress can make a static copy of an animated upload.
		$old = self::old_files( $main_rel, $metadata );
		foreach ( array_keys( $old['all'] ) as $file ) {
			$problem = SYIC_Encoder::problem( SYIC_Store::base() . $file );
			if ( 'animated' === $problem ) {
				return new WP_Error( 'syic_animated', __( 'Animated images are not converted.', 'sylar-image-converter' ) );
			}
			if ( 'unusual' === $problem ) {
				return new WP_Error( 'syic_unusual', __( 'This image has an unusual structure and would look different after conversion, so it is skipped.', 'sylar-image-converter' ) );
			}
		}
		if ( self::is_shared( $id, array_keys( $old['all'] ) ) ) {
			return new WP_Error( 'syic_shared', __( 'Another media item uses the same file.', 'sylar-image-converter' ) );
		}

		$space = function_exists( 'disk_free_space' ) ? @disk_free_space( SYIC_Store::base() ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( is_float( $space ) && $space < 2 * array_sum( $old['all'] ) + 50 * MB_IN_BYTES ) {
			return new WP_Error( 'syic_space', __( 'Not enough free disk space.', 'sylar-image-converter' ) );
		}

		$built = self::build( $id, $main_rel, $metadata, $options );
		if ( is_wp_error( $built ) ) {
			return $built;
		}

		// A Latin name has one form in links, while the original may be linked as typed, percent-encoded
		// or JSON-escaped. A restore must put back the same form, so it is remembered; if the links use
		// several forms of the name, a restore could not tell them apart, and the original name is kept.
		$plan      = null;
		$link_form = 0;
		if ( ! $args['fresh'] && $built['renamed'] ) {
			$plan = self::checked_plan( $built['map'] );
			if ( is_wp_error( $plan ) ) {
				return $plan;
			}
			$link_form = SYIC_References::used_form( array_keys( $built['map'] ), wp_list_pluck( $plan['changes'], 'old' ) );
			if ( false === $link_form ) {
				$built = self::build( $id, $main_rel, $metadata, array_merge( $options, array( 'keep_name' => true ) ) );
				if ( is_wp_error( $built ) ) {
					return $built;
				}
				$plan      = null;
				$link_form = 0;
			}
		}

		// Compare only the files that visitors download: the main image and its thumbnails.
		$old_bytes = array_sum( array_intersect_key( $old['all'], $old['served'] ) );
		$new_bytes = array_sum( wp_list_pluck( $built['files'], 'bytes' ) );
		$result    = array(
			'status'     => 'skipped',
			'message'    => __( 'Skipped: the new files are not smaller, so the original was kept.', 'sylar-image-converter' ),
			'old_bytes'  => $old_bytes,
			'new_bytes'  => $new_bytes,
			'disk_bytes' => array_sum( $old['all'] ), // Also includes the full-size original of a scaled image.
			'links'      => 0,
		);

		$enough = $new_bytes < $old_bytes;
		if ( $recompress ) {
			// Each compression reduces the quality, so the saving must be worth it. The main file is checked
			// separately: smaller thumbnails alone are not a reason to compress it again.
			$percent = (int) SYIC_Settings::get( 'recompress_min' );
			$share   = 1 - $percent / 100;
			$enough  = $new_bytes <= $old_bytes * $share && $built['files'][ $built['main'] ]['bytes'] <= $old['all'][ $main_rel ] * $share;

			/* translators: %d: percentage. */
			$result['message'] = sprintf( __( 'Skipped: recompression would save less than %d%%, so the original was kept to protect its quality.', 'sylar-image-converter' ), $percent );
		}

		if ( ! $enough ) {
			if ( ! $args['dry'] ) {
				update_post_meta(
					$id,
					SYIC_Store::SKIP,
					array(
						'sig' => self::signature( $options, $mime ),
						'old' => $old_bytes,
						'new' => $new_bytes,
					)
				);
			}
			return $result;
		}

		if ( ! $args['fresh'] ) {
			$plan = $plan ? $plan : self::checked_plan( $built['map'] );
			if ( is_wp_error( $plan ) ) {
				return $plan;
			}
			$result['links'] = count( $plan['changes'] );
		}

		if ( $args['dry'] ) {
			$result['status']  = 'dry';
			$result['message'] = __( 'Test: the new files are smaller and the links can be updated. Nothing was changed.', 'sylar-image-converter' );
			return $result;
		}

		// The record of an earlier, finished conversion is needed if this one is cancelled or restored.
		$previous = 'final' === $state ? SYIC_Store::record( $id ) : array();
		unset( $previous['previous'] );

		$record = array(
			'previous'      => $previous, // Must come first: the statistics use the last sizes in the record.
			'old_file'      => $main_rel,
			'old_mime'      => $mime,
			'old_meta'      => $metadata,
			'old_files'     => array(),
			'new_file'      => $built['main'],
			'new_mime'      => 'image/' . $options['format'],
			'new_meta'      => $built['metadata'],
			'new_files'     => array(),
			'map'           => $built['map'],
			'link_form'     => $link_form,
			'old_bytes'     => $old_bytes,
			'new_bytes'     => $new_bytes,
			'disk_bytes'    => $result['disk_bytes'],
			'earlier_bytes' => SYIC_Store::saved_bytes( $previous ),
			'backup_days'   => SYIC_Settings::backup_days(),
		);
		foreach ( array_keys( $old['all'] ) as $file ) {
			$record['old_files'][ $file ] = SYIC_Store::hash( SYIC_Store::base() . $file );
		}

		// Publish the new files next to the old ones.
		$published = array();
		foreach ( $built['files'] as $file => $info ) {
			$target = SYIC_Store::base() . $file;
			// phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			if ( file_exists( $target ) || ! @rename( $info['tmp'], $target ) ) {
				self::remove_files( $published );
				return new WP_Error( 'syic_publish', __( 'The converted files could not be saved in the uploads folder.', 'sylar-image-converter' ) );
			}
			self::set_permissions( $target );
			$published[ $file ] = SYIC_Store::hash( $target );
		}
		$record['new_files'] = $published;

		if ( ! SYIC_Store::save( $id, 'processing', $record ) ) {
			SYIC_Store::rewind( $id, $record );
			self::remove_files( $published );
			return new WP_Error( 'syic_record', __( 'The conversion data could not be saved.', 'sylar-image-converter' ) );
		}

		return self::finish( $id, $args['fresh'] );
	}

	/**
	 * Updates links, switches the attachment and removes the originals. Can be run again after a crash.
	 *
	 * @param int  $id    Attachment ID.
	 * @param bool $fresh A new upload without links.
	 * @return array|WP_Error
	 */
	private static function finish( $id, $fresh ) {
		$record  = SYIC_Store::record( $id );
		$current = (string) get_post_meta( $id, '_wp_attached_file', true );
		if ( empty( $record['new_files'] ) || ! in_array( $current, array( $record['old_file'], $record['new_file'] ), true ) ) {
			return new WP_Error( 'syic_record', __( 'The image was changed by something else, so the conversion cannot be finished automatically. No files were deleted.', 'sylar-image-converter' ) );
		}
		foreach ( $record['new_files'] as $file => $hash ) {
			if ( SYIC_Store::hash( SYIC_Store::base() . $file ) !== $hash ) {
				return new WP_Error( 'syic_record', __( 'A converted file is missing or changed. No originals were deleted.', 'sylar-image-converter' ) );
			}
		}

		$changes = array();
		if ( ! $fresh ) {
			$plan    = self::checked_plan( $record['map'] );
			$applied = is_wp_error( $plan ) ? $plan : SYIC_References::apply( $plan['changes'] );
			if ( is_wp_error( $applied ) ) {
				self::roll_back( $id, $record, array() );
				return $applied;
			}
			$changes = $plan['changes'];
		}

		if ( ! self::switch_attachment( $id, $record['new_file'], $record['new_mime'], $record['new_meta'] ) ) {
			self::roll_back( $id, $record, $changes );
			return new WP_Error( 'syic_switch', __( 'WordPress did not accept the new file, so the changes were reverted.', 'sylar-image-converter' ) );
		}

		if ( ! $fresh ) {
			// Second check: no old links may remain before the originals are removed.
			$check = self::checked_plan( $record['map'] );
			if ( is_wp_error( $check ) || $check['changes'] ) {
				self::roll_back( $id, $record, $changes );
				return new WP_Error( 'syic_verify', __( 'Old links were still found after the update, so the changes were reverted.', 'sylar-image-converter' ) );
			}
		}

		SYIC_Store::add_redirects( $id, $record['map'] );
		$kept = self::retire_originals( $id, $record );
		delete_post_meta( $id, SYIC_Store::SKIP );

		// Also needed without direct links: cached pages may contain URLs built from the attachment ID.
		if ( ! $fresh ) {
			SYIC_Hooks::changed( $id );
		}

		return array(
			'status'     => 'converted',
			'message'    => $kept
				/* translators: %d: number of files. */
				? sprintf( __( 'Converted, but some original files could not be removed: %d', 'sylar-image-converter' ), $kept )
				: __( 'Converted.', 'sylar-image-converter' ),
			'old_bytes'  => $record['old_bytes'],
			'new_bytes'  => $record['new_bytes'],
			'disk_bytes' => isset( $record['disk_bytes'] ) ? $record['disk_bytes'] : $record['old_bytes'],
			'links'      => count( $changes ),
			'metadata'   => $record['new_meta'],
		);
	}

	/**
	 * Cancels a conversion. New files are deleted only if every link was reverted.
	 *
	 * @param int   $id      Attachment ID.
	 * @param array $record  Record.
	 * @param array $changes Applied changes.
	 */
	private static function roll_back( $id, $record, $changes ) {
		$reverted = SYIC_References::revert( $changes );
		$switched = self::switch_attachment( $id, $record['old_file'], $record['old_mime'], $record['old_meta'] );

		// An earlier, interrupted run may also have updated some links. If any link
		// to the new files remains, both sets of files stay and the state allows a retry.
		$left = ( new SYIC_References( self::reverse_map( $record ) ) )->plan();
		if ( $reverted && $switched && ! is_wp_error( $left ) && ! $left['changes'] && ! $left['unresolved'] ) {
			SYIC_Store::rewind( $id, $record );
			self::remove_files( $record['new_files'] );
		}
	}

	/**
	 * Moves the originals to the backup folder or deletes them.
	 *
	 * Only files whose fingerprint matches the record are touched.
	 *
	 * @param int   $id     Attachment ID.
	 * @param array $record Record.
	 * @return int Number of files that could not be removed.
	 */
	private static function retire_originals( $id, $record ) {
		$backup = SYIC_Store::folder( 'backup', $id );
		$keep   = $record['backup_days'] > 0;
		$failed = 0;

		// Copy everything first: a partial backup must not replace the originals.
		if ( $keep ) {
			foreach ( $record['old_files'] as $file => $hash ) {
				$target = $backup . $file;
				if ( SYIC_Store::hash( $target ) === $hash ) {
					continue;
				}
				// phpcs:ignore WordPress.PHP.NoSilencedErrors
				if ( ! SYIC_Store::make_dir( dirname( $target ) ) || ! @copy( SYIC_Store::base() . $file, $target ) || SYIC_Store::hash( $target ) !== $hash ) {
					return count( $record['old_files'] ); // Still "processing": starting again will retry.
				}
			}
			$until = time() + $record['backup_days'] * DAY_IN_SECONDS;
			update_post_meta( $id, SYIC_Store::UNTIL, $until );
			SYIC_Cleaner::expect( $until );
		}

		if ( ! SYIC_Store::save( $id, $keep ? 'backup' : 'final' ) ) {
			return count( $record['old_files'] );
		}

		foreach ( $record['old_files'] as $file => $hash ) {
			$path = SYIC_Store::base() . $file;
			if ( is_file( $path ) && ( SYIC_Store::hash( $path ) !== $hash || ! SYIC_Encoder::remove( $path ) ) ) {
				++$failed;
			}
		}
		if ( $failed ) {
			/* translators: %d: number of files. */
			SYIC_Store::log( $id, sprintf( __( 'Converted, but some original files could not be removed: %d', 'sylar-image-converter' ), $failed ), 'convert' );
		}

		return $failed;
	}

	/**
	 * Restore steps.
	 *
	 * @param int  $id      Attachment ID.
	 * @param bool $exclude Exclude the image from later bulk conversions.
	 * @return array|WP_Error
	 */
	private static function do_restore( $id, $exclude ) {
		$record = SYIC_Store::record( $id );
		if ( ! in_array( SYIC_Store::state( $id ), array( 'backup', 'restoring' ), true ) || ! $record ) {
			return new WP_Error( 'syic_no_backup', __( 'There is no backup for this image.', 'sylar-image-converter' ) );
		}

		$current = (string) get_post_meta( $id, '_wp_attached_file', true );
		if ( ! in_array( $current, array( $record['new_file'], $record['old_file'] ), true ) || get_post_meta( $id, '_wp_attachment_backup_sizes', true ) ) {
			return new WP_Error( 'syic_edited', __( 'The image was edited after the conversion, so it cannot be restored automatically.', 'sylar-image-converter' ) );
		}

		// Check everything before copying anything.
		$backup = SYIC_Store::folder( 'backup', $id );
		foreach ( $record['old_files'] as $file => $hash ) {
			if ( SYIC_Store::hash( $backup . $file ) !== $hash ) {
				return new WP_Error( 'syic_backup', __( 'The backup is incomplete or damaged.', 'sylar-image-converter' ) );
			}
			$existing = SYIC_Store::hash( SYIC_Store::base() . $file );
			if ( '' !== $existing && $existing !== $hash ) {
				return new WP_Error( 'syic_taken', __( 'Another file now uses the original file name.', 'sylar-image-converter' ) );
			}
		}

		$map  = self::reverse_map( $record );
		$form = isset( $record['link_form'] ) ? (int) $record['link_form'] : 0;
		$plan = self::checked_plan( $map, $form );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}

		foreach ( $record['old_files'] as $file => $hash ) {
			$target = SYIC_Store::base() . $file;
			if ( SYIC_Store::hash( $target ) === $hash ) {
				continue;
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( ! wp_mkdir_p( dirname( $target ) ) || ! @copy( $backup . $file, $target ) || SYIC_Store::hash( $target ) !== $hash ) {
				return new WP_Error( 'syic_copy', __( 'The original files could not be copied back. Nothing else was changed.', 'sylar-image-converter' ) );
			}
			self::set_permissions( $target );
		}

		if ( ! SYIC_Store::save( $id, 'restoring' ) ) {
			return new WP_Error( 'syic_record', __( 'The conversion data could not be saved.', 'sylar-image-converter' ) );
		}

		// From here on both sets of files exist, so after an error Restore can simply be clicked again.
		$applied = SYIC_References::apply( $plan['changes'] );
		if ( is_wp_error( $applied ) ) {
			return $applied;
		}
		if ( ! self::switch_attachment( $id, $record['old_file'], $record['old_mime'], $record['old_meta'] ) ) {
			return new WP_Error( 'syic_switch', __( 'WordPress did not accept the original file. Click Restore again.', 'sylar-image-converter' ) );
		}
		$check = self::checked_plan( $map, $form );
		if ( is_wp_error( $check ) || $check['changes'] ) {
			return new WP_Error( 'syic_verify', __( 'Some links still point to the converted file. Click Restore again.', 'sylar-image-converter' ) );
		}

		SYIC_Store::revert_redirects( $id, $record['map'], $map );
		if ( $exclude ) {
			SYIC_Store::exclude( $id, 'restore' ); // Otherwise the next bulk run would convert it again.
		}
		SYIC_Store::rewind( $id, $record );
		self::remove_files( $record['new_files'] );
		SYIC_Store::remove_folder( 'backup', $id );

		SYIC_Hooks::changed( $id );

		return array(
			'status'    => 'restored',
			'message'   => $exclude
				? __( 'The original was restored. The image is now excluded from conversion.', 'sylar-image-converter' )
				: __( 'The original was restored.', 'sylar-image-converter' ),
			'old_bytes' => $record['old_bytes'],
			'new_bytes' => $record['new_bytes'],
			'links'     => count( $plan['changes'] ),
		);
	}

	/**
	 * Plans link changes and fails if any link cannot be changed safely.
	 *
	 * @param array $map  Old path => new path.
	 * @param int   $form Form of the new paths, see SYIC_References::used_form().
	 * @return array|WP_Error
	 */
	private static function checked_plan( $map, $form = 0 ) {
		$plan = ( new SYIC_References( $map, $form ) )->plan();
		if ( ! is_wp_error( $plan ) && $plan['unresolved'] ) {
			return new WP_Error(
				'syic_unresolved',
				/* translators: %s: database rows. */
				sprintf( __( 'Skipped: some links cannot be changed safely (%s).', 'sylar-image-converter' ), implode( ', ', array_slice( $plan['unresolved'], 0, 5 ) ) )
			);
		}

		return $plan;
	}

	/**
	 * New path => old path. Several old files can share one new file; the main file wins.
	 *
	 * @param array $record Record.
	 * @return array
	 */
	private static function reverse_map( $record ) {
		$reverse = array( $record['new_file'] => $record['old_file'] );
		foreach ( $record['map'] as $old => $new ) {
			if ( ! isset( $reverse[ $new ] ) ) {
				$reverse[ $new ] = $old;
			}
		}

		return $reverse;
	}

	/**
	 * Points the attachment to another set of files and checks the result.
	 *
	 * @param int    $id       Attachment ID.
	 * @param string $file     Path relative to uploads.
	 * @param string $mime     MIME type.
	 * @param array  $metadata Metadata.
	 * @return bool
	 */
	private static function switch_attachment( $id, $file, $mime, $metadata ) {
		global $wpdb;

		update_post_meta( $id, '_wp_attached_file', wp_slash( $file ) );
		// Saved directly: filters of other plugins must not change or react to this internal switch.
		update_post_meta( $id, '_wp_attachment_metadata', wp_slash( $metadata ) );
		$wpdb->update( $wpdb->posts, array( 'post_mime_type' => $mime ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB
		clean_post_cache( $id );

		$saved = get_post_meta( $id, '_wp_attachment_metadata', true );

		return get_post_meta( $id, '_wp_attached_file', true ) === $file
			&& get_post_mime_type( $id ) === $mime
			&& is_array( $saved ) && isset( $saved['file'] ) && $saved['file'] === $metadata['file'];
	}

	/**
	 * Existing files of an attachment.
	 *
	 * @param string $main_rel Main file.
	 * @param array  $metadata Metadata.
	 * @return array array( all => path => bytes, served => path => true ).
	 */
	private static function old_files( $main_rel, $metadata ) {
		$dir    = self::dir( $main_rel );
		$served = array( $main_rel => true );
		foreach ( self::sizes( $metadata ) as $size ) {
			$served[ $dir . wp_basename( $size['file'] ) ] = true;
		}

		$files = array_keys( $served );
		if ( ! empty( $metadata['original_image'] ) ) {
			$files[] = $dir . wp_basename( $metadata['original_image'] );
		}

		$all = array();
		foreach ( array_unique( $files ) as $file ) {
			if ( is_file( SYIC_Store::base() . $file ) ) {
				$all[ $file ] = (int) filesize( SYIC_Store::base() . $file );
			}
		}

		return array(
			'all'    => $all,
			'served' => $served,
		);
	}

	/**
	 * Valid thumbnail entries.
	 *
	 * @param array $metadata Metadata.
	 * @return array
	 */
	private static function sizes( $metadata ) {
		$sizes = isset( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ? $metadata['sizes'] : array();

		return array_filter(
			$sizes,
			static function ( $size ) {
				return is_array( $size ) && ! empty( $size['file'] ) && ! empty( $size['width'] ) && ! empty( $size['height'] );
			}
		);
	}

	/**
	 * Folder of a relative path.
	 *
	 * @param string $file Relative path.
	 * @return string Empty or with a trailing slash.
	 */
	private static function dir( $file ) {
		$dir = dirname( $file );

		return '.' === $dir ? '' : $dir . '/';
	}

	/**
	 * Whether another attachment uses one of the files.
	 *
	 * @param int      $id    Attachment ID.
	 * @param string[] $files Relative paths.
	 * @return bool
	 */
	private static function is_shared( $id, $files ) {
		global $wpdb;

		$marks = implode( ',', array_fill( 0, count( $files ), '%s' ) );
		// phpcs:ignore WordPress.DB
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND post_id <> %d AND meta_value IN ({$marks}) LIMIT 1", array_merge( array( $id ), $files ) ) );
	}

	/**
	 * Creates the new files in a temporary folder.
	 *
	 * @param int    $id       Attachment ID.
	 * @param string $main_rel Main file.
	 * @param array  $metadata Current metadata.
	 * @param array  $options  Conversion options.
	 * @return array|WP_Error array( files, main, metadata, map, renamed ).
	 */
	private static function build( $id, $main_rel, $metadata, $options ) {
		SYIC_Store::remove_folder( 'tmp', $id );
		$tmp = SYIC_Store::folder( 'tmp', $id );
		if ( ! SYIC_Store::make_dir( $tmp ) ) {
			return new WP_Error( 'syic_tmp', __( 'The temporary folder could not be created.', 'sylar-image-converter' ) );
		}

		$base   = SYIC_Store::base();
		$dir    = self::dir( $main_rel );
		$source = $base . $main_rel;
		$ext    = $options['format'];
		$name   = (string) preg_replace( '~(?:-scaled|-rotated)?\.[^.]+$~', '', wp_basename( $main_rel ) );
		$latin  = empty( $options['keep_name'] ) ? self::name_stem( $name ) : $name;
		$stem   = self::free_stem( $base . $dir, $latin, $ext );
		$info   = wp_getimagesize( $source );
		$edge   = $options['max_edge'];
		$resize = $info && $edge > 0 && max( $info[0], $info[1] ) > $edge ? array( $edge, $edge, false ) : null;

		$main = SYIC_Encoder::encode( $source, $tmp . 'main.' . $ext, $options, $resize );
		if ( is_wp_error( $main ) ) {
			return $main;
		}

		$new_main = $dir . $stem . '.' . $ext;
		$files    = array(
			$new_main => array(
				'tmp'   => $tmp . 'main.' . $ext,
				'bytes' => $main['bytes'],
			),
		);
		$map      = array( $main_rel => $new_main );
		$new_meta = $metadata;

		$new_meta['file']     = $new_main;
		$new_meta['width']    = $main['width'];
		$new_meta['height']   = $main['height'];
		$new_meta['filesize'] = $main['bytes'];
		$new_meta['sizes']    = array();
		if ( ! empty( $metadata['original_image'] ) ) {
			$map[ $dir . wp_basename( $metadata['original_image'] ) ] = $new_main;
			unset( $new_meta['original_image'] );
		}
		if ( $main['rotated'] && isset( $new_meta['image_meta']['orientation'] ) ) {
			$new_meta['image_meta']['orientation'] = 1;
		}

		$registered = wp_get_registered_image_subsizes();
		$mime       = 'image/' . $ext;
		foreach ( self::sizes( $metadata ) as $name => $size ) {
			$old_thumb = $dir . wp_basename( $size['file'] );
			$crop      = isset( $registered[ $name ] ) ? $registered[ $name ]['crop'] : false;
			$width     = (int) $size['width'];
			$height    = (int) $size['height'];
			if ( $main['rotated'] && ! $crop ) {
				list( $width, $height ) = array( $height, $width );
			}

			// A thumbnail cannot be larger than the reduced main image.
			if ( $width > $main['width'] || $height > $main['height'] ) {
				if ( ! isset( $map[ $old_thumb ] ) ) {
					$map[ $old_thumb ] = $new_main;
				}
				continue;
			}

			$new_thumb = $dir . $stem . '-' . $width . 'x' . $height . '.' . $ext;
			if ( ! isset( $files[ $new_thumb ] ) ) {
				$target = $tmp . 'thumb-' . count( $files ) . '.' . $ext;

				// Build the thumbnail from the main image. If the exact size is not possible, use the old thumbnail.
				$thumb = SYIC_Encoder::encode( $source, $target, $options, array( $width, $height, $crop ? $crop : true ) );
				$exact = ! is_wp_error( $thumb ) && $thumb['width'] === $width && $thumb['height'] === $height;
				if ( ! $exact ) {
					SYIC_Encoder::remove( $target );
					if ( ! is_file( $base . $old_thumb ) ) {
						return new WP_Error( 'syic_thumb', __( 'A thumbnail could not be created.', 'sylar-image-converter' ) );
					}
					$thumb = SYIC_Encoder::encode( $base . $old_thumb, $target, $options );
					if ( is_wp_error( $thumb ) ) {
						return $thumb;
					}
				}

				$files[ $new_thumb ] = array(
					'tmp'    => $target,
					'bytes'  => $thumb['bytes'],
					'width'  => $thumb['width'],
					'height' => $thumb['height'],
				);
			}

			$new_meta['sizes'][ $name ] = array_merge(
				$size,
				array(
					'file'      => wp_basename( $new_thumb ),
					'width'     => $files[ $new_thumb ]['width'],
					'height'    => $files[ $new_thumb ]['height'],
					'mime-type' => $mime,
					'filesize'  => $files[ $new_thumb ]['bytes'],
				)
			);
			if ( ! isset( $map[ $old_thumb ] ) ) {
				$map[ $old_thumb ] = $new_thumb;
			}
		}

		return array(
			'files'    => $files,
			'main'     => $new_main,
			'metadata' => $new_meta,
			'map'      => $map,
			'renamed'  => $latin !== $name,
		);
	}

	/**
	 * Name of the new file. Cyrillic letters, spaces and other characters that break links on some
	 * servers are replaced if the setting is on. Plain Latin names stay as they are.
	 *
	 * @param string $stem Name of the original without the extension.
	 * @return string
	 */
	public static function name_stem( $stem ) {
		if ( ! SYIC_Settings::get( 'latin_names' ) || preg_match( '/^[A-Za-z0-9_\-.]+$/', $stem ) ) {
			return $stem;
		}

		// Ukrainian letters, as in the official transliteration, and the Russian ones that differ.
		$letters = array(
			'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'h', 'ґ' => 'g', 'д' => 'd', 'е' => 'e', 'є' => 'ie',
			'ж' => 'zh', 'з' => 'z', 'и' => 'y', 'і' => 'i', 'ї' => 'i', 'й' => 'i', 'к' => 'k', 'л' => 'l',
			'м' => 'm', 'н' => 'n', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't', 'у' => 'u',
			'ф' => 'f', 'х' => 'kh', 'ц' => 'ts', 'ч' => 'ch', 'ш' => 'sh', 'щ' => 'shch', 'ь' => '', 'ю' => 'iu',
			'я' => 'ia', 'ё' => 'e', 'ы' => 'y', 'э' => 'e', 'ъ' => '', '’' => '', "'" => '', 'ʼ' => '',
		); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
		$name    = strtr( function_exists( 'mb_strtolower' ) ? mb_strtolower( $stem, 'UTF-8' ) : strtolower( $stem ), $letters );
		$name    = strtolower( remove_accents( $name ) );
		$name    = trim( (string) preg_replace( '/[^a-z0-9_]+/', '-', $name ), '-_' );

		return '' === $name ? 'image' : $name;
	}

	/**
	 * Finds a file name whose main file and thumbnails do not collide with existing files.
	 *
	 * @param string $dir  Absolute folder.
	 * @param string $stem Preferred name.
	 * @param string $ext  New extension.
	 * @return string
	 */
	private static function free_stem( $dir, $stem, $ext ) {
		$existing = implode( "\n", (array) scandir( $dir ) );
		$name     = $stem;
		$number   = 0;

		while ( preg_match( '~^' . preg_quote( $name, '~' ) . '(?:-\d+x\d+|-scaled|-rotated)?\.' . $ext . '$~mi', $existing ) ) {
			++$number;
			$name = $stem . '-' . $number;
		}

		return $name;
	}

	/**
	 * Deletes files whose fingerprints match.
	 *
	 * @param array $files Relative path => fingerprint.
	 */
	private static function remove_files( $files ) {
		foreach ( $files as $file => $hash ) {
			$path = SYIC_Store::base() . $file;
			if ( '' !== $hash && SYIC_Store::hash( $path ) === $hash ) {
				SYIC_Encoder::remove( $path );
			}
		}
	}

	/**
	 * Sets the same permissions that WordPress uses for uploads.
	 *
	 * @param string $file File path.
	 */
	private static function set_permissions( $file ) {
		$stat = @stat( dirname( $file ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( $stat ) {
			@chmod( $file, $stat['mode'] & 0000666 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		}
	}
}
