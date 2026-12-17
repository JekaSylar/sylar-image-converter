<?php
/**
 * Plugin settings.
 *
 * @package Sylar_Image_Converter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads and sanitizes settings.
 */
class SYIC_Settings {

	const OPTION = 'syic_settings';

	/**
	 * Image types that can be converted: setting key => MIME type.
	 */
	const SOURCES = array(
		'jpeg' => 'image/jpeg',
		'png'  => 'image/png',
		'gif'  => 'image/gif',
		'bmp'  => 'image/bmp',
		'webp' => 'image/webp',
		'avif' => 'image/avif',
	);

	/**
	 * Formats that can be created: setting key => name.
	 */
	const FORMATS = array(
		'webp' => 'WebP',
		'avif' => 'AVIF',
	);

	/**
	 * Allowed minimum saving for recompression, in percent. Compressing a photo again with the same
	 * quality usually saves less than 10%, so a lower limit would reduce the quality for almost nothing.
	 */
	const RECOMPRESS_LIMITS = array( 10, 90 );

	/**
	 * Server load settings and their maximum values. They are saved separately from the settings form.
	 */
	const LOAD = array(
		'batch_size'  => 500,
		'batch_pause' => 3600,
		'image_delay' => 60,
	);

	/**
	 * Default values. The source formats added in version 1.4.0 are off, so that an update never
	 * starts converting more images on its own.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'auto'             => 1,
			'format'           => 'webp',
			'quality_webp'     => 80,
			'quality_avif'     => 55,
			'max_edge'         => 2560,
			'jpeg'             => 1,
			'png'              => 1,
			'gif'              => 0,
			'bmp'              => 0,
			'webp'             => 0,
			'avif'             => 0,
			'recompress'       => 0,
			'recompress_min'   => 25,
			'engine'           => 'auto',
			'delete_originals' => 0,
			'backup_days'      => 14,
			'redirects'        => 1,
			'latin_names'      => 1,
			'strip_meta'       => 1,
			'cron_alert'       => 0,
			'alert_email'      => '',
			'extra_domains'    => '',
			'batch_size'       => 30,
			'batch_pause'      => 60,
			'image_delay'      => 1,
		);
	}

	/**
	 * All settings merged with the defaults.
	 *
	 * @return array
	 */
	public static function all() {
		$saved = get_option( self::OPTION, array() );

		$all   = wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );

		// Before version 1.3.0, zero days meant that the originals were deleted immediately.
		if ( (int) $all['backup_days'] < 1 ) {
			$all['backup_days']      = self::defaults()['backup_days'];
			$all['delete_originals'] = 1;
		}

		return $all;
	}

	/**
	 * How long the originals are kept after a conversion.
	 *
	 * @return int Days, or 0 if they are deleted immediately.
	 */
	public static function backup_days() {
		return self::get( 'delete_originals' ) ? 0 : (int) self::get( 'backup_days' );
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();

		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Sanitizes the settings form.
	 *
	 * @param mixed $input Raw values.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$input = is_array( $input ) ? $input : array();
		$clean = self::defaults();

		foreach ( array_merge( array( 'auto', 'redirects', 'delete_originals', 'recompress', 'latin_names', 'strip_meta', 'cron_alert' ), array_keys( self::SOURCES ) ) as $key ) {
			$clean[ $key ] = empty( $input[ $key ] ) ? 0 : 1;
		}

		$clean['engine'] = isset( $input['engine'] ) && in_array( $input['engine'], array( 'auto', 'gd', 'imagick' ), true ) ? $input['engine'] : 'auto';
		$clean['format'] = isset( $input['format'] ) && 'avif' === $input['format'] ? 'avif' : 'webp';

		foreach ( array( 'quality_webp', 'quality_avif' ) as $key ) {
			if ( isset( $input[ $key ] ) ) {
				$clean[ $key ] = self::quality( $input[ $key ] );
			}
		}

		$clean['max_edge']    = isset( $input['max_edge'] ) ? self::max_edge( $input['max_edge'] ) : $clean['max_edge'];
		$clean['backup_days'] = isset( $input['backup_days'] ) ? max( 1, min( 14, absint( $input['backup_days'] ) ) ) : $clean['backup_days'];

		if ( isset( $input['recompress_min'] ) ) {
			$clean['recompress_min'] = max( self::RECOMPRESS_LIMITS[0], min( self::RECOMPRESS_LIMITS[1], absint( $input['recompress_min'] ) ) );
		}

		// The settings form does not contain these fields, so keep the saved values.
		$saved = self::all();
		foreach ( self::LOAD as $key => $max ) {
			$clean[ $key ] = min( $max, absint( isset( $input[ $key ] ) ? $input[ $key ] : $saved[ $key ] ) );
		}

		$domains = array();
		$raw     = isset( $input['extra_domains'] ) ? (string) $input['extra_domains'] : '';
		foreach ( preg_split( '/[\s,]+/', strtolower( $raw ) ) as $domain ) {
			$domain = (string) preg_replace( '~^(?:https?:)?//|[/:].*$~', '', $domain );
			if ( '' !== $domain && preg_match( '/^[a-z0-9.\-]+$/', $domain ) ) {
				$domains[] = $domain;
			}
		}
		$clean['extra_domains'] = implode( "\n", array_unique( $domains ) );
		$clean['alert_email']   = isset( $input['alert_email'] ) ? sanitize_email( (string) $input['alert_email'] ) : '';

		// Not a setting: a one-time action of the settings form.
		if ( ! empty( $input['apply_backup_days'] ) && ! $clean['delete_originals'] ) {
			SYIC_Store::apply_backup_days( $clean['backup_days'] );
		}

		if ( ! SYIC_Encoder::supports( $clean['format'], $clean['engine'] ) && function_exists( 'add_settings_error' ) ) {
			add_settings_error(
				self::OPTION,
				'syic_format',
				__( 'This server cannot create the selected format with the selected library. Images will stay unchanged until this is fixed.', 'sylar-image-converter' )
			);
		}

		return $clean;
	}

	/**
	 * Server load settings.
	 *
	 * @return int[]
	 */
	public static function load() {
		return array_map( 'intval', array_intersect_key( self::all(), self::LOAD ) );
	}

	/**
	 * Saves only the server load settings.
	 *
	 * @param array $input Raw values.
	 * @return int[] Saved values.
	 */
	public static function save_load( $input ) {
		$all = self::all();
		foreach ( self::LOAD as $key => $max ) {
			if ( isset( $input[ $key ] ) && is_numeric( $input[ $key ] ) ) {
				$all[ $key ] = max( 0, min( $max, (int) $input[ $key ] ) );
			}
		}
		update_option( self::OPTION, $all );

		return self::load();
	}

	/**
	 * Limits quality to 1–100.
	 *
	 * @param mixed $value Raw value.
	 * @return int
	 */
	public static function quality( $value ) {
		return max( 1, min( 100, (int) $value ) );
	}

	/**
	 * Limits the longest edge: 0 (no limit) or 320–10000 px.
	 *
	 * @param mixed $value Raw value.
	 * @return int
	 */
	public static function max_edge( $value ) {
		$value = absint( $value );

		return 0 === $value ? 0 : max( 320, min( 10000, $value ) );
	}

	/**
	 * Conversion options: saved settings with per-image overrides.
	 *
	 * @param array $override Optional format, quality and max_edge.
	 * @return array
	 */
	public static function conversion( $override = array() ) {
		$all    = self::all();
		$format = isset( $override['format'] ) && isset( self::FORMATS[ $override['format'] ] ) ? $override['format'] : $all['format'];

		return array(
			'format'   => $format,
			'quality'  => self::quality( ! empty( $override['quality'] ) ? $override['quality'] : $all[ 'quality_' . $format ] ),
			'max_edge' => self::max_edge( isset( $override['max_edge'] ) && '' !== $override['max_edge'] ? $override['max_edge'] : $all['max_edge'] ),
			'engine'   => $all['engine'],
		);
	}

	/**
	 * Source MIME types enabled in the settings.
	 *
	 * Images that already have the chosen format are included only if recompression is on.
	 *
	 * @return string[]
	 */
	public static function mimes() {
		$all   = self::all();
		$mimes = array();
		foreach ( self::SOURCES as $key => $mime ) {
			if ( $key === $all['format'] ? $all['recompress'] : $all[ $key ] ) {
				$mimes[] = $mime;
			}
		}

		return $mimes;
	}

	/**
	 * Formats that an image can be converted to.
	 *
	 * @param string $mime       MIME type of the image.
	 * @param bool   $recompress Whether a WebP or AVIF image can also keep its format.
	 * @return string[] Empty when the image type is not supported.
	 */
	public static function targets( $mime, $recompress ) {
		$source = array_search( $mime, self::SOURCES, true );

		return $source ? array_values( array_diff( array_keys( self::FORMATS ), $recompress ? array() : array( $source ) ) ) : array();
	}

	/**
	 * Other active converters that would process the same uploads.
	 *
	 * @return string[] Plugin names.
	 */
	public static function conflicts() {
		$known = array(
			'Designed2Use Convert to WebP/AVIF' => defined( 'D2UCW_VERSION' ),
			'WebP Conversion'                   => class_exists( 'WEBPCbySheepFish', false ),
			'imagIn'                            => defined( 'IMAGIN_VERSION' ),
			'Plus WebP or AVIF'                 => class_exists( 'PlusWebp', false ),
			'Modern Image Formats'              => defined( 'WEBP_UPLOADS_VERSION' ),
		);

		/**
		 * Filters the list of conflicting converters.
		 *
		 * @param string[] $names Names of active conflicting plugins.
		 */
		return (array) apply_filters( 'sylar_image_converter_conflicts', array_keys( array_filter( $known ) ) );
	}
}
