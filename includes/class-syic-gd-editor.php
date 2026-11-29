<?php
/**
 * GD editor with support for palette (256-colour) and lossless WebP images.
 *
 * @package Sylar_Image_Converter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * GD cannot save palette images as WebP, so they are converted to true colour after loading.
 * WordPress uses a special quality for lossless WebP sources, which AVIF does not accept.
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

	/**
	 * Sets the quality without the special value for lossless WebP sources.
	 *
	 * @param int|null $quality Quality, or null for the default.
	 * @param array    $dims    Image dimensions (WordPress 6.8+).
	 * @return true|WP_Error
	 */
	public function set_quality( $quality = null, $dims = array() ) {
		return WP_Image_Editor::set_quality( $quality, $dims );
	}
}
