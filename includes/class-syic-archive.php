<?php
/**
 * ZIP archive of the backups, made in short steps.
 *
 * The originals can be downloaded and kept elsewhere before the backups are deleted from the server.
 * ZipArchive rewrites the whole archive each time a file is added, which on thousands of backups
 * means gigabytes of extra writing. This class appends files without compression (photos do not
 * compress anyway) and writes the table of contents only at the end of each part. A part never
 * exceeds 1 GB, so no ZIP64 is needed and every archive program can open it.
 *
 * @package Sylar_Image_Converter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Backup archive.
 */
class SYIC_Archive {

	const OPTION = 'syic_archive';

	/**
	 * Largest part in bytes.
	 */
	const PART_BYTES = 1073741824;

	/**
	 * Most files in one part (the ZIP limit without ZIP64 is 65535).
	 */
	const PART_FILES = 60000;

	/**
	 * Longest step in seconds.
	 */
	const STEP_SECONDS = 15;

	/**
	 * Largest part in bytes, at most 1 GB.
	 *
	 * @return int
	 */
	private static function part_bytes() {
		/**
		 * Filters the largest part of the backup archive, for example for a hosting that limits downloads.
		 *
		 * @param int $bytes Bytes, at most 1 GB.
		 */
		return max( MB_IN_BYTES, min( self::PART_BYTES, (int) apply_filters( 'sylar_image_converter_archive_part_bytes', self::PART_BYTES ) ) );
	}

	/**
	 * Folder of the archive.
	 *
	 * @return string With a trailing slash.
	 */
	public static function dir() {
		return SYIC_Store::base() . SYIC_Store::FOLDER . '/archive/';
	}

	/**
	 * State.
	 *
	 * @return array {
	 *     @type string $status  Empty, working or done.
	 *     @type int    $total   Number of images.
	 *     @type int    $done    Number of processed images.
	 *     @type int    $missing Backup files that were not found.
	 *     @type array  $parts   Each part: name, bytes (written so far), files, finished.
	 *     @type int    $started When the archive was started.
	 * }
	 */
	public static function get() {
		wp_cache_delete( self::OPTION, 'options' );
		$saved = get_option( self::OPTION );

		return wp_parse_args(
			is_array( $saved ) ? $saved : array(),
			array(
				'status'  => '',
				'total'   => 0,
				'done'    => 0,
				'missing' => 0,
				'parts'   => array(),
				'started' => 0,
				'key'     => '',
			)
		);
	}

	/**
	 * Saves the state.
	 *
	 * @param array $state State.
	 */
	private static function save( $state ) {
		update_option( self::OPTION, $state, false );
	}

	/**
	 * Starts a new archive. An older one is deleted.
	 *
	 * @return array|WP_Error State.
	 */
	public static function start() {
		if ( ! function_exists( 'hash_file' ) || ! in_array( 'crc32b', hash_algos(), true ) ) {
			return new WP_Error( 'syic_archive', __( 'This server cannot calculate the checksums that a ZIP archive needs.', 'sylar-image-converter' ) );
		}

		$ids   = SYIC_Admin::restore_queue( 0, array( 'backup' ) );
		$bytes = self::backup_bytes( $ids );
		$space = function_exists( 'disk_free_space' ) ? @disk_free_space( SYIC_Store::base() ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! $ids ) {
			return new WP_Error( 'syic_archive', __( 'There are no backups.', 'sylar-image-converter' ) );
		}
		if ( is_float( $space ) && $space < $bytes + 50 * MB_IN_BYTES ) {
			/* translators: %s: size. */
			return new WP_Error( 'syic_space', sprintf( __( 'Not enough free disk space: the archive needs about %s.', 'sylar-image-converter' ), size_format( $bytes + 50 * MB_IN_BYTES, 1 ) ) );
		}

		self::delete();
		if ( ! SYIC_Store::make_dir( self::dir() ) || false === file_put_contents( self::dir() . 'list.json', wp_json_encode( $ids ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			return new WP_Error( 'syic_archive', __( 'The archive folder could not be created.', 'sylar-image-converter' ) );
		}

		$state = array(
			'status'  => 'working',
			'total'   => count( $ids ),
			'done'    => 0,
			'missing' => 0,
			'parts'   => array(),
			'started' => time(),
			'key'     => strtolower( wp_generate_password( 10, false ) ), // Nginx does not read .htaccess, so the name must not be guessable.
		);
		self::save( $state );

		return $state;
	}

	/**
	 * Approximate size of the backups of these images.
	 *
	 * @param int[] $ids Attachment IDs.
	 * @return int Bytes.
	 */
	private static function backup_bytes( $ids ) {
		$bytes = 0;
		foreach ( $ids as $id ) {
			$record = SYIC_Store::record( $id );
			$bytes += isset( $record['disk_bytes'] ) ? max( (int) $record['disk_bytes'], (int) $record['old_bytes'] ) : 0;
		}

		return $bytes;
	}

	/**
	 * Adds the backups of the next images.
	 *
	 * @return array|WP_Error State.
	 */
	public static function step() {
		global $wpdb;

		$lock = 'syic_archive_' . md5( DB_NAME . $wpdb->prefix );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
			return new WP_Error( 'syic_locked', __( 'The archive is being made in another request. Please try again in a minute.', 'sylar-image-converter' ) );
		}

		$state = self::get();
		$ids   = json_decode( (string) @file_get_contents( self::dir() . 'list.json' ), true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		if ( 'working' !== $state['status'] || ! is_array( $ids ) ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			return new WP_Error( 'syic_archive', __( 'The archive is not being made. Start it again.', 'sylar-image-converter' ) );
		}

		$started = microtime( true );
		$result  = self::trim_toc( $state );
		while ( true === $result && $state['done'] < count( $ids ) && microtime( true ) - $started < self::STEP_SECONDS ) {
			$id     = (int) $ids[ $state['done'] ];
			$record = SYIC_Store::record( $id );
			$files  = isset( $record['old_files'] ) && is_array( $record['old_files'] ) ? array_keys( $record['old_files'] ) : array();
			foreach ( $files as $file ) {
				$path = SYIC_Store::folder( 'backup', $id ) . $file;
				if ( ! is_file( $path ) ) {
					++$state['missing']; // Deleted or restored since the start.
					continue;
				}
				$result = self::add( $state, $path, $file );
				if ( is_wp_error( $result ) ) {
					break 2;
				}
			}
			++$state['done'];
		}

		if ( ! is_wp_error( $result ) && $state['done'] >= count( $ids ) ) {
			$result = self::finish_part( $state );
			if ( ! is_wp_error( $result ) ) {
				$state['status'] = 'done';
				@unlink( self::dir() . 'list.json' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			}
		}

		self::save( $state );
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );

		return is_wp_error( $result ) ? $result : $state;
	}

	/**
	 * Appends one file to the current part.
	 *
	 * @param array  $state State, changed in place.
	 * @param string $path  Absolute path of the backup file.
	 * @param string $name  Path inside the archive.
	 * @return true|WP_Error
	 */
	private static function add( &$state, $path, $name ) {
		$size   = (int) filesize( $path );
		$header = 30 + strlen( $name );
		$part   = end( $state['parts'] );
		if ( ! $part || $part['finished'] || $part['bytes'] + $header + $size > self::part_bytes() || $part['files'] >= self::PART_FILES ) {
			if ( $part && ! $part['finished'] ) {
				$finished = self::finish_part( $state );
				if ( is_wp_error( $finished ) ) {
					return $finished;
				}
			}
			$state['parts'][] = array(
				'name'     => 'backups-' . gmdate( 'Y-m-d', $state['started'] ) . '-' . $state['key'] . '-' . ( count( $state['parts'] ) + 1 ) . '.zip',
				'bytes'    => 0,
				'files'    => 0,
				'finished' => false,
			);
		}
		$index = count( $state['parts'] ) - 1;
		$part  = $state['parts'][ $index ];

		$crc  = hexdec( (string) hash_file( 'crc32b', $path ) );
		$time = filemtime( $path );
		$dos  = self::dos_time( $time ? $time : time() );

		// Anything after the last complete file was left by an interrupted step.
		$zip = @fopen( self::dir() . $part['name'], 'c+b' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		$src = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		if ( ! $zip || ! $src || ! ftruncate( $zip, $part['bytes'] ) || 0 !== fseek( $zip, $part['bytes'] ) ) {
			return new WP_Error( 'syic_archive', __( 'The archive file could not be written.', 'sylar-image-converter' ) );
		}

		// Local file header: stored (no compression), UTF-8 name.
		$local   = pack( 'VvvvvvVVVvv', 0x04034b50, 20, 0x0800, 0, $dos[0], $dos[1], $crc, $size, $size, strlen( $name ), 0 ) . $name;
		$written = fwrite( $zip, $local ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$copied  = stream_copy_to_stream( $src, $zip );
		fclose( $src ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fclose( $zip ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( strlen( $local ) !== $written || $size !== $copied ) {
			return new WP_Error( 'syic_space', __( 'The archive file could not be written. The disk may be full.', 'sylar-image-converter' ) );
		}

		// The table of contents is kept next to the part until the part is finished.
		$entry = array( $name, $crc, $size, $dos[0], $dos[1], $part['bytes'] );
		if ( false === file_put_contents( self::dir() . $part['name'] . '.toc', wp_json_encode( $entry ) . "\n", FILE_APPEND ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			return new WP_Error( 'syic_archive', __( 'The archive file could not be written.', 'sylar-image-converter' ) );
		}

		$state['parts'][ $index ]['bytes'] += $header + $size;
		++$state['parts'][ $index ]['files'];

		return true;
	}

	/**
	 * Entries of the current part that belong to the saved state.
	 *
	 * A step that stopped halfway (time limit, server restart) may have written files and their
	 * entries without saving the state. The next step writes them again at the same place, so the
	 * entries after the saved end are dropped.
	 *
	 * @param array $state State.
	 * @return array[] Entries in file order.
	 */
	private static function entries( $state ) {
		$part = end( $state['parts'] );
		if ( ! $part || $part['finished'] ) {
			return array();
		}

		$toc     = self::dir() . $part['name'] . '.toc';
		$entries = array();
		foreach ( is_file( $toc ) ? (array) file( $toc, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) : array() as $line ) {
			$entry = json_decode( $line, true );
			if ( is_array( $entry ) && 6 === count( $entry ) && $entry[5] < $part['bytes'] ) {
				$entries[ (int) $entry[5] ] = $entry;
			}
		}
		ksort( $entries );

		return array_slice( array_values( $entries ), 0, $part['files'] );
	}

	/**
	 * Rewrites the table of contents of the current part without the entries of an interrupted step.
	 *
	 * @param array $state State.
	 * @return true|WP_Error
	 */
	private static function trim_toc( $state ) {
		$part = end( $state['parts'] );
		if ( ! $part || $part['finished'] ) {
			return true;
		}

		$lines = '';
		foreach ( self::entries( $state ) as $entry ) {
			$lines .= wp_json_encode( $entry ) . "\n";
		}

		return false === file_put_contents( self::dir() . $part['name'] . '.toc', $lines ) // phpcs:ignore WordPress.WP.AlternativeFunctions
			? new WP_Error( 'syic_archive', __( 'The archive file could not be written.', 'sylar-image-converter' ) )
			: true;
	}

	/**
	 * Writes the table of contents at the end of the current part.
	 *
	 * @param array $state State, changed in place.
	 * @return true|WP_Error
	 */
	private static function finish_part( &$state ) {
		$index = count( $state['parts'] ) - 1;
		if ( $index < 0 || $state['parts'][ $index ]['finished'] ) {
			return true;
		}

		$part    = $state['parts'][ $index ];
		$toc     = self::dir() . $part['name'] . '.toc';
		$central = '';
		$count   = 0;
		foreach ( self::entries( $state ) as $entry ) {
			list( $name, $crc, $size, $time, $date, $offset ) = $entry;
			$central .= pack( 'VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, 0, $time, $date, $crc, $size, $size, strlen( $name ), 0, 0, 0, 0, 0, $offset ) . $name;
			++$count;
		}
		$end = pack( 'VvvvvVVv', 0x06054b50, 0, 0, $count, $count, strlen( $central ), $part['bytes'], 0 );

		$zip = @fopen( self::dir() . $part['name'], 'c+b' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		if ( ! $zip || ! ftruncate( $zip, $part['bytes'] ) || 0 !== fseek( $zip, $part['bytes'] ) || strlen( $central . $end ) !== fwrite( $zip, $central . $end ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			return new WP_Error( 'syic_archive', __( 'The archive file could not be written.', 'sylar-image-converter' ) );
		}
		fclose( $zip ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		@unlink( $toc ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions

		$state['parts'][ $index ]['bytes']   += strlen( $central . $end );
		$state['parts'][ $index ]['files']    = $count;
		$state['parts'][ $index ]['finished'] = true;

		return true;
	}

	/**
	 * Time and date in the MS-DOS format that ZIP uses.
	 *
	 * @param int $time Timestamp.
	 * @return int[] array( time, date ).
	 */
	private static function dos_time( $time ) {
		$date = getdate( $time );
		$year = max( 1980, $date['year'] );

		return array(
			( $date['hours'] << 11 ) | ( $date['minutes'] << 5 ) | intdiv( $date['seconds'], 2 ),
			( ( $year - 1980 ) << 9 ) | ( $date['mon'] << 5 ) | $date['mday'],
		);
	}

	/**
	 * Deletes the archive.
	 */
	public static function delete() {
		$dir = self::dir();
		foreach ( is_dir( $dir ) ? (array) scandir( $dir ) : array() as $file ) {
			if ( is_file( $dir . $file ) ) {
				@unlink( $dir . $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			}
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		delete_option( self::OPTION );
	}

	/**
	 * Sends a finished part to the browser. The folder itself is closed to visitors.
	 *
	 * @param int $index Part number, from 0.
	 */
	public static function download( $index ) {
		$state = self::get();
		$part  = isset( $state['parts'][ $index ] ) ? $state['parts'][ $index ] : null;
		$path  = $part ? self::dir() . $part['name'] : '';
		if ( ! $part || ! $part['finished'] || ! is_file( $path ) ) {
			wp_die( esc_html__( 'This part of the archive does not exist.', 'sylar-image-converter' ), '', array( 'response' => 404 ) );
		}

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . $part['name'] . '"' );
		header( 'Content-Length: ' . filesize( $path ) );
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}
}
