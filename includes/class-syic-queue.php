<?php
/**
 * Finds the images that are waiting for conversion.
 *
 * Used by the manual bulk conversion in the admin area and by scheduled tasks in the background.
 *
 * @package Sylar_Image_Converter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Conversion queue.
 */
class SYIC_Queue {

	/**
	 * Name of the uploads folder itself, for images that are not in any subfolder.
	 */
	const ROOT = '.';

	/**
	 * Images waiting for conversion, newest first.
	 *
	 * Already processed images are included if they have no backup and would get another format.
	 *
	 * @param array $args {
	 *     Optional arguments.
	 *
	 *     @type array    $options Conversion options. The settings by default.
	 *     @type string[] $mimes   Source MIME types. The settings by default.
	 *     @type int      $year    Upload year, or 0 for all.
	 *     @type int      $id      Check only this image.
	 * }
	 * @return int[]
	 */
	public static function find( $args = array() ) {
		global $wpdb;

		$options = isset( $args['options'] ) ? $args['options'] : SYIC_Settings::conversion();
		$mimes   = isset( $args['mimes'] ) ? $args['mimes'] : SYIC_Settings::mimes();
		$where   = empty( $args['year'] ) ? '' : $wpdb->prepare( ' AND YEAR(p.post_date) = %d', $args['year'] );
		$where  .= empty( $args['id'] ) ? '' : $wpdb->prepare( ' AND p.ID = %d', $args['id'] );
		if ( ! $mimes ) {
			return array();
		}

		$marks = implode( ',', array_fill( 0, count( $mimes ), '%s' ) );
		// phpcs:disable WordPress.DB
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_mime_type, s.meta_value AS syic_skip FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->postmeta} st ON st.post_id = p.ID AND st.meta_key = %s
				LEFT JOIN {$wpdb->postmeta} ex ON ex.post_id = p.ID AND ex.meta_key = %s
				LEFT JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = %s
				WHERE p.post_type = 'attachment' AND p.post_mime_type IN ({$marks}) AND (st.meta_id IS NULL OR (st.meta_value = 'final' AND p.post_mime_type <> %s)) AND ex.meta_id IS NULL{$where}
				ORDER BY p.ID DESC",
				array_merge( array( SYIC_Store::STATE, SYIC_Store::EXCLUDED, SYIC_Store::SKIP ), $mimes, array( 'image/' . $options['format'] ) )
			)
		);
		// phpcs:enable

		$signatures = array();
		foreach ( $mimes as $mime ) {
			$signatures[ $mime ] = SYIC_Converter::signature( $options, $mime );
		}

		$found = array();
		foreach ( (array) $rows as $row ) {
			$skip = $row->syic_skip ? maybe_unserialize( $row->syic_skip ) : null;
			if ( ! is_array( $skip ) || $skip['sig'] !== $signatures[ $row->post_mime_type ] ) {
				$found[] = (int) $row->ID;
			}
		}

		return $found;
	}

	/**
	 * Images whose conversion was interrupted. They can always be finished.
	 *
	 * @param int $id Check only this image.
	 * @return int[]
	 */
	public static function interrupted( $id = 0 ) {
		global $wpdb;

		$where = $id ? $wpdb->prepare( ' AND post_id = %d', $id ) : '';

		// phpcs:ignore WordPress.DB
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = 'processing'{$where}", SYIC_Store::STATE ) ) );
	}

	/**
	 * Folders of images, relative to uploads.
	 *
	 * @param int[] $ids Attachment IDs.
	 * @return string[] ID => folder, in the same order.
	 */
	public static function folders_of( $ids ) {
		global $wpdb;

		$files = array();
		if ( count( $ids ) > 1 ) {
			// Reading all the paths at once is much faster than joining them to the other queries.
			// phpcs:ignore WordPress.DB
			foreach ( (array) $wpdb->get_results( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file'" ) as $row ) {
				$files[ (int) $row->post_id ] = $row->meta_value;
			}
		}

		$folders = array();
		foreach ( $ids as $id ) {
			$folders[ $id ] = self::folder( (string) ( isset( $files[ $id ] ) ? $files[ $id ] : get_post_meta( $id, '_wp_attached_file', true ) ) );
		}

		return $folders;
	}

	/**
	 * Queue for the manual bulk conversion. Interrupted conversions always come first.
	 *
	 * @param int    $year Upload year, or 0 for all.
	 * @param string $top  Top-level folder, ROOT for images without a folder, or empty for all.
	 * @return int[]
	 */
	public static function ids( $year = 0, $top = '' ) {
		$ids = self::find( array( 'year' => $year ) );
		if ( '' !== $top ) {
			$ids = array_keys( array_intersect( array_map( array( __CLASS__, 'top' ), self::folders_of( $ids ) ), array( $top ) ) );
		}

		return array_values( array_unique( array_merge( self::interrupted(), $ids ) ) );
	}

	/**
	 * Every folder that contains images, including those that are already converted.
	 *
	 * @return string[] Newest first, ROOT last.
	 */
	public static function folders() {
		global $wpdb;

		$marks = implode( ',', array_fill( 0, count( SYIC_Settings::SOURCES ), '%s' ) );
		// phpcs:ignore WordPress.DB
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type IN ({$marks})", array_values( SYIC_Settings::SOURCES ) ) );

		return array_map( 'strval', array_keys( self::sort( array_flip( self::folders_of( $ids ) ) ) ) );
	}

	/**
	 * Sorts folders: newest first, images without a folder last.
	 *
	 * @param array $folders Folder => any value.
	 * @return array
	 */
	public static function sort( $folders ) {
		uksort(
			$folders,
			static function ( $a, $b ) {
				if ( self::ROOT === (string) $a || self::ROOT === (string) $b ) {
					return (int) ( self::ROOT === (string) $a ) - (int) ( self::ROOT === (string) $b );
				}
				// Year folders come before folders with other names.
				$years = (int) ctype_digit( substr( (string) $b, 0, 4 ) ) - (int) ctype_digit( substr( (string) $a, 0, 4 ) );

				return $years ? $years : strnatcmp( (string) $b, (string) $a );
			}
		);

		return $folders;
	}

	/**
	 * Adds up numbers of images by top-level folder.
	 *
	 * @param int[] $ids Attachment IDs.
	 * @return int[] Top-level folder => number of images.
	 */
	public static function count_top( $ids ) {
		return self::sort( array_count_values( array_map( array( __CLASS__, 'top' ), self::folders_of( $ids ) ) ) );
	}

	/**
	 * Top-level folder, for example 2025 for 2025/03.
	 *
	 * @param string $folder Folder.
	 * @return string
	 */
	public static function top( $folder ) {
		return (string) strtok( (string) $folder, '/' );
	}

	/**
	 * Folder of a file.
	 *
	 * @param string $file Value of _wp_attached_file.
	 * @return string Without slashes at the ends, or ROOT.
	 */
	private static function folder( $file ) {
		// Very old sites can store the full path.
		if ( preg_match( '~^(?:/|[a-z]:[\\\\/])~i', $file ) ) {
			$file = SYIC_Store::relative( $file );
		}
		$dir = trim( dirname( $file ), '/' );

		return '' === $dir ? self::ROOT : $dir;
	}
}
