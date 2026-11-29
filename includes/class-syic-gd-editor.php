<?php
/**
 * GD editor with support for palette (256-colour) images.
 *
 * @package Sylar_Image_Converter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * GD cannot save palette images as WebP, so they are converted to true colour after loading.
 */
class SYIC_GD_Editor extends WP_Image_Editor_GD {

	/**
	 * Loads the image.
	 *
	 * @return true|WP_Error
	 */
	public function load() {
		$loaded = parent::load();

		if ( true === $loaded && ! imageistruecolor( $this->image ) ) {
			if ( ! imagepalettetotruecolor( $this->image ) ) {
				return new WP_Error( 'syic_palette', __( 'The source image is damaged or missing.', 'sylar-image-converter' ) );
			}
			imagealphablending( $this->image, false );
			imagesavealpha( $this->image, true );
		}

		return $loaded;
	}
}
