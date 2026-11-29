<?php
/**
 * Image encoding with GD or Imagick through the WordPress image editor.
 *
 * @package Sylar_Image_Converter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creates WebP and AVIF files.
 */
class SYIC_Encoder {

	const TEST_TRANSIENT = 'syic_server_test';

	/**
	 * Editor classes by engine name.
	 *
	 * @var array
	 */
	private static $classes = array(
		'imagick' => 'WP_Image_Editor_Imagick',
		'gd'      => 'SYIC_GD_Editor',
	);

	/**
	 * Loads the WordPress editor classes.
	 */
	private static function load() {
		require_once ABSPATH . WPINC . '/class-wp-image-editor.php';
		require_once ABSPATH . WPINC . '/class-wp-image-editor-gd.php';
		require_once ABSPATH . WPINC . '/class-wp-image-editor-imagick.php';
		require_once SYIC_DIR . 'includes/class-syic-gd-editor.php';
	}

	/**
	 * Encodes a real test image with every engine, because reported support is not always accurate.
	 *
	 * @param bool $refresh Ignore the cached result.
	 * @return array engine => array( available, webp, avif ).
	 */
	public static function server_test( $refresh = false ) {
		$key    = md5( PHP_VERSION . PHP_SAPI . SYIC_VERSION );
		$cached = get_transient( self::TEST_TRANSIENT );
		if ( ! $refresh && is_array( $cached ) && isset( $cached['key'] ) && $key === $cached['key'] ) {
			return $cached['result'];
		}

		self::load();
		require_once ABSPATH . 'wp-admin/includes/file.php';

		$result = array();
		// A 1x1 image is enough for the editor to load; it is encoded without resizing.
		$png    = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		$source = wp_tempnam( 'syic-test.png' );

		file_put_contents( $source, $png ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		foreach ( self::$classes as $engine => $class ) {
			$result[ $engine ] = array(
				'available' => extension_loaded( $engine ),
				'webp'      => false,
				'avif'      => false,
			);
			if ( ! $result[ $engine ]['available'] || ! call_user_func( array( $class, 'test' ) ) ) {
				continue;
			}

			foreach ( array( 'webp', 'avif' ) as $format ) {
				$target  = $source . '.' . $engine . '.' . $format;
				$options = array(
					'format'  => $format,
					'quality' => 60,
					'engine'  => $engine,
				);

				$result[ $engine ][ $format ] = ! is_wp_error( self::encode( $source, $target, $options, null, true ) );
				self::remove( $target );
			}
		}
		self::remove( $source );

		set_transient(
			self::TEST_TRANSIENT,
			array(
				'key'    => $key,
				'result' => $result,
			),
			HOUR_IN_SECONDS
		);

		return $result;
	}

	/**
	 * Whether the format can really be created.
	 *
	 * @param string $format webp or avif.
	 * @param string $engine auto, gd or imagick.
	 * @return bool
	 */
	public static function supports( $format, $engine = 'auto' ) {
		foreach ( self::server_test() as $name => $row ) {
			if ( ( 'auto' === $engine || $engine === $name ) && ! empty( $row[ $format ] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Editor class for the format.
	 *
	 * @param string $format  webp or avif.
	 * @param string $engine  auto, gd or imagick.
	 * @param bool   $testing Skip the support lookup during the server test.
	 * @return string Empty when nothing fits.
	 */
	private static function editor_class( $format, $engine, $testing ) {
		if ( $testing ) {
			return self::$classes[ $engine ];
		}

		$tests = self::server_test();
		foreach ( self::$classes as $name => $class ) {
			if ( ( 'auto' === $engine || $engine === $name ) && ! empty( $tests[ $name ][ $format ] ) ) {
				return $class;
			}
		}

		return '';
	}

	/**
	 * Encodes one file.
	 *
	 * @param string     $source  Source path.
	 * @param string     $target  Target path.
	 * @param array      $options format, quality, engine.
	 * @param array|null $resize  array( width, height, crop ) or null to keep the dimensions.
	 * @param bool       $testing Internal flag for the server test.
	 * @return array|WP_Error array( width, height, bytes, rotated ).
	 */
	public static function encode( $source, $target, $options, $resize = null, $testing = false ) {
		self::load();

		$mime  = 'image/' . $options['format'];
		$class = self::editor_class( $options['format'], $options['engine'], $testing );
		if ( '' === $class ) {
			return new WP_Error( 'syic_format', __( 'This server cannot create the selected format.', 'sylar-image-converter' ) );
		}

		$memory = self::check_memory( $source, $class );
		if ( is_wp_error( $memory ) ) {
			return $memory;
		}

		$editor = new $class( $source );
		$loaded = $editor->load();
		if ( is_wp_error( $loaded ) ) {
			return $loaded;
		}

		// WebP and AVIF do not reliably keep the EXIF rotation flag, so rotate the pixels.
		$rotated = true === $editor->maybe_exif_rotate();

		if ( $resize ) {
			$resized = $editor->resize( $resize[0], $resize[1], $resize[2] );
			if ( is_wp_error( $resized ) ) {
				return $resized;
			}
		}

		// WordPress resets the quality to its default when save() changes the format,
		// so set_quality() alone has no effect. The filter keeps the chosen value.
		$quality = static function () use ( $options ) {
			return $options['quality'];
		};
		add_filter( 'wp_editor_set_quality', $quality, PHP_INT_MAX );
		try {
			$editor->set_quality( $options['quality'] );
			$saved = $editor->save( $target, $mime );
		} finally {
			remove_filter( 'wp_editor_set_quality', $quality, PHP_INT_MAX );
		}
		unset( $editor );

		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		clearstatcache();
		$path = isset( $saved['path'] ) ? $saved['path'] : $target;
		if ( wp_normalize_path( $path ) !== wp_normalize_path( $target ) ) {
			if ( ! @rename( $path, $target ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
				self::remove( $path );
				return new WP_Error( 'syic_save', __( 'The converted file could not be saved.', 'sylar-image-converter' ) );
			}
		}

		// Check the file itself instead of trusting the editor's answer.
		$bytes = is_file( $target ) ? (int) filesize( $target ) : 0;
		$info  = $bytes ? wp_getimagesize( $target ) : false;
		if ( ! $info || empty( $info[0] ) || empty( $info[1] ) || wp_get_image_mime( $target ) !== $mime ) {
			self::remove( $target );
			return new WP_Error( 'syic_invalid', __( 'The converted file is damaged.', 'sylar-image-converter' ) );
		}

		return array(
			'width'   => (int) $info[0],
			'height'  => (int) $info[1],
			'bytes'   => $bytes,
			'rotated' => $rotated,
		);
	}

	/**
	 * Returns an error instead of letting GD exhaust the PHP memory.
	 *
	 * @param string $source Source path.
	 * @param string $class  Editor class.
	 * @return true|WP_Error
	 */
	private static function check_memory( $source, $class ) {
		wp_raise_memory_limit( 'image' );

		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		$size  = wp_getimagesize( $source );
		if ( ! $size ) {
			return new WP_Error( 'syic_source', __( 'The source image is damaged or missing.', 'sylar-image-converter' ) );
		}
		if ( self::$classes['gd'] !== $class || $limit <= 0 ) {
			return true;
		}

		// Two true-colour copies (source and result) plus a reserve.
		$needed = $size[0] * $size[1] * 4 * 2.2 + 16 * MB_IN_BYTES;
		if ( memory_get_usage( true ) + $needed > $limit ) {
			return new WP_Error( 'syic_memory', __( 'Not enough PHP memory for this image.', 'sylar-image-converter' ) );
		}

		return true;
	}

	/**
	 * Whether a PNG is animated. Converting it would lose the animation.
	 *
	 * @param string $file File path.
	 * @return bool
	 */
	public static function is_animated_png( $file ) {
		$handle = @fopen( $file, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		if ( ! $handle ) {
			return false;
		}

		$animated = false;
		fseek( $handle, 8 );
		while ( true ) {
			$header = fread( $handle, 8 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( false === $header || 8 !== strlen( $header ) ) {
				break;
			}
			$chunk = unpack( 'Nlength/a4type', $header );
			if ( 'acTL' === $chunk['type'] ) {
				$animated = true;
				break;
			}
			if ( 'IDAT' === $chunk['type'] || 0 !== fseek( $handle, $chunk['length'] + 4, SEEK_CUR ) ) {
				break;
			}
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		return $animated;
	}

	/**
	 * Deletes a file if it exists.
	 *
	 * @param string $file File path.
	 * @return bool Whether the file is gone.
	 */
	public static function remove( $file ) {
		if ( is_file( $file ) ) {
			@unlink( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			clearstatcache( true, $file );
		}

		return ! is_file( $file );
	}
}
