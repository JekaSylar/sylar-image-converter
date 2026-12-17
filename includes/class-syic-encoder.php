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
	 * Tiny images for testing which formats can be opened. JPEG and PNG always can.
	 */
	const SAMPLES = array(
		'image/gif'  => 'R0lGODdhAQABAIAAADNmzAAAACwAAAAAAQABAAACAkQBADs=',
		'image/bmp'  => 'Qk1CAAAAAAAAADYAAAAoAAAAAgAAAAIAAAABABgAAAAAAAwAAAAAAAAAAAAAAAAAAAAAAAAAzGYzzGYzAADMZjPMZjMAAA==',
		'image/webp' => 'UklGRjoAAABXRUJQVlA4IC4AAADQAQCdASoCAAIAAUAmJaACdLoB+AADsAD+7nZ//q0PlofLQ/c+/+QWlct3YAAA',
		'image/avif' => 'AAAAIGZ0eXBhdmlmAAAAAGF2aWZtaWYxbWlhZk1BMUIAAADybWV0YQAAAAAAAAAoaGRscgAAAAAAAAAAcGljdAAAAAAAAAAAAAAAAGxpYmF2aWYAAAAADnBpdG0AAAAAAAEAAAAeaWxvYwAAAABEAAABAAEAAAABAAABGgAAAB4AAAAoaWluZgAAAAAAAQAAABppbmZlAgAAAAABAABhdjAxQ29sb3IAAAAAamlwcnAAAABLaXBjbwAAABRpc3BlAAAAAAAAAAIAAAACAAAAEHBpeGkAAAAAAwgICAAAAAxhdjFDgQAMAAAAABNjb2xybmNseAABAA0AAYAAAAAXaXBtYQAAAAAAAAABAAEEAQKDBAAAACZtZGF0EgAKCBgANggIaAwgMhAWQAYYYYQAAHlNCL3kje8I',
	);

	/**
	 * Editor classes by engine name.
	 *
	 * @var array
	 */
	private static $classes = array(
		'imagick' => 'SYIC_Imagick_Editor',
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
		require_once SYIC_DIR . 'includes/class-syic-imagick-editor.php';
	}

	/**
	 * Encodes and opens real test images with every engine, because reported support is not always accurate.
	 *
	 * @param bool $refresh Ignore the cached result.
	 * @return array engine => array( available, webp, avif, read => MIME types that can be opened ).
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
				'read'      => array( 'image/jpeg', 'image/png' ),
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

			foreach ( self::SAMPLES as $mime => $sample ) {
				$file = $source . '.' . $engine . '.' . substr( $mime, 6 );
				file_put_contents( $file, base64_decode( $sample ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions
				if ( self::opens( $class, $file ) ) {
					$result[ $engine ]['read'][] = $mime;
				}
				self::remove( $file );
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
	 * Whether an engine can open a file.
	 *
	 * @param string $class Editor class.
	 * @param string $file  File path.
	 * @return bool
	 */
	private static function opens( $class, $file ) {
		try {
			return true === ( new $class( $file ) )->load();
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/**
	 * Whether the format can really be created, optionally from images of the given type.
	 *
	 * @param string $format webp or avif.
	 * @param string $engine auto, gd or imagick.
	 * @param string $source MIME type of the source image, or empty for any.
	 * @return bool
	 */
	public static function supports( $format, $engine = 'auto', $source = '' ) {
		return '' !== self::editor_class( $format, $engine, $source );
	}

	/**
	 * Editor class of an engine that can both open the source image and create the format.
	 *
	 * @param string $format webp or avif.
	 * @param string $engine auto, gd or imagick.
	 * @param string $source MIME type of the source image, or empty for any.
	 * @return string Empty when nothing fits.
	 */
	private static function editor_class( $format, $engine, $source ) {
		$tests = self::server_test();
		foreach ( self::$classes as $name => $class ) {
			$reads = '' === $source || in_array( $source, $tests[ $name ]['read'], true );
			if ( ( 'auto' === $engine || $engine === $name ) && ! empty( $tests[ $name ][ $format ] ) && $reads ) {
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

		// The type of the file itself: the extension can be wrong.
		$type  = (string) wp_get_image_mime( $source );
		$mime  = 'image/' . $options['format'];
		$class = $testing ? self::$classes[ $options['engine'] ] : self::editor_class( $options['format'], $options['engine'], $type );
		if ( '' === $class ) {
			return self::supports( $options['format'], $options['engine'] )
				/* translators: %s: image type, for example image/avif. */
				? new WP_Error( 'syic_read', sprintf( __( 'This server cannot open images of this type: %s', 'sylar-image-converter' ), $type ) )
				: new WP_Error( 'syic_format', __( 'This server cannot create the selected format.', 'sylar-image-converter' ) );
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

		// GD never keeps metadata. Imagick keeps it, including the GPS position of a photo.
		if ( SYIC_Settings::get( 'strip_meta' ) && method_exists( $editor, 'syic_strip_meta' ) ) {
			$editor->syic_strip_meta();
		}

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

		// Two true-colour copies (source and result), the file that GD reads into memory, and a reserve.
		$needed = $size[0] * $size[1] * 4 * 2.2 + filesize( $source ) + 16 * MB_IN_BYTES;
		if ( memory_get_usage( true ) + $needed > $limit ) {
			return new WP_Error( 'syic_memory', __( 'Not enough PHP memory for this image.', 'sylar-image-converter' ) );
		}

		return true;
	}

	/**
	 * Finds images that GD or Imagick would silently damage.
	 *
	 * The content is checked, not the extension, because the extension can be wrong.
	 *
	 * @param string $file File path.
	 * @return string animated, unusual (the result would be cropped or rotated) or empty when the image is safe.
	 */
	public static function problem( $file ) {
		// phpcs:disable WordPress.WP.AlternativeFunctions
		$handle = @fopen( $file, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! $handle ) {
			return '';
		}

		$problem = '';
		$head    = (string) fread( $handle, 32 );
		if ( "\x89PNG" === substr( $head, 0, 4 ) ) {
			$problem = self::png_problem( $handle );
		} elseif ( 'GIF8' === substr( $head, 0, 4 ) ) {
			$problem = self::gif_problem( $handle );
		} elseif ( 'RIFF' === substr( $head, 0, 4 ) && 'WEBPVP8X' === substr( $head, 8, 8 ) ) {
			$problem = isset( $head[20] ) && ord( $head[20] ) & 2 ? 'animated' : '';
		} elseif ( 'ftyp' === substr( $head, 4, 4 ) ) {
			fseek( $handle, 0 );
			$start  = (string) fread( $handle, 64 * KB_IN_BYTES );
			$brands = substr( $start, 8, max( 0, unpack( 'N', $head )[1] - 8 ) );
			if ( false !== strpos( $brands, 'avis' ) ) {
				$problem = 'animated';
			} elseif ( false !== strpos( $brands, 'avif' ) && preg_match( '/irot|imir/', $start ) ) {
				$problem = 'unusual'; // GD ignores the rotation and mirroring stored in AVIF files.
			}
		}
		fclose( $handle );
		// phpcs:enable

		return $problem;
	}

	/**
	 * Looks for the animation chunk of a PNG image.
	 *
	 * @param resource $handle Open file.
	 * @return string See problem().
	 */
	private static function png_problem( $handle ) {
		fseek( $handle, 8 );
		while ( true ) {
			$header = fread( $handle, 8 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( false === $header || 8 !== strlen( $header ) ) {
				return '';
			}
			$chunk = unpack( 'Nlength/a4type', $header );
			if ( 'acTL' === $chunk['type'] ) {
				return 'animated';
			}
			if ( 'IDAT' === $chunk['type'] || 0 !== fseek( $handle, $chunk['length'] + 4, SEEK_CUR ) ) {
				return '';
			}
		}
	}

	/**
	 * Counts the frames of a GIF image and checks that the first one covers the whole canvas.
	 *
	 * GD and Imagick open only the first frame and ignore the canvas around it.
	 *
	 * @param resource $handle Open file.
	 * @return string See problem().
	 */
	private static function gif_problem( $handle ) {
		// phpcs:disable WordPress.WP.AlternativeFunctions
		$problem = '';
		$frames  = 0;
		fseek( $handle, 6 );
		$header = (string) fread( $handle, 7 );
		if ( 7 !== strlen( $header ) ) {
			return '';
		}
		$canvas = unpack( 'vwidth/vheight/Cflags', $header );
		self::skip_gif_colors( $handle, $canvas['flags'] );

		while ( true ) {
			$type = fread( $handle, 1 );
			if ( '!' === $type ) {
				fseek( $handle, 1, SEEK_CUR ); // The label of an extension.
			} elseif ( ',' === $type ) {
				++$frames;
				$header = (string) fread( $handle, 9 );
				if ( $frames > 1 ) {
					return 'animated';
				}
				if ( 9 !== strlen( $header ) ) {
					return $problem;
				}
				$frame = unpack( 'vleft/vtop/vwidth/vheight/Cflags', $header );
				if ( $frame['left'] || $frame['top'] || $frame['width'] !== $canvas['width'] || $frame['height'] !== $canvas['height'] ) {
					$problem = 'unusual';
				}
				self::skip_gif_colors( $handle, $frame['flags'] );
				fseek( $handle, 1, SEEK_CUR ); // The LZW code size.
			} elseif ( false === $type || '' === $type || ';' === $type ) {
				return $problem; // The end of the image.
			} else {
				continue; // A stray byte: GD skips it too.
			}

			// Both an extension and a frame end with data blocks. The last block is empty.
			do {
				$length = fread( $handle, 1 );
				if ( false === $length || '' === $length ) {
					return $problem;
				}
				fseek( $handle, ord( $length ), SEEK_CUR );
			} while ( "\0" !== $length );
		}
		// phpcs:enable
	}

	/**
	 * Skips a GIF colour table.
	 *
	 * @param resource $handle Open file.
	 * @param int      $flags  Flags that tell whether there is a table and how large it is.
	 */
	private static function skip_gif_colors( $handle, $flags ) {
		if ( $flags & 0x80 ) {
			fseek( $handle, 3 * ( 2 << ( $flags & 7 ) ), SEEK_CUR );
		}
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
