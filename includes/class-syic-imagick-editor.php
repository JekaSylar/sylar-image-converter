<?php
/**
 * Imagick editor that keeps the chosen quality for lossless WebP images.
 *
 * @package Sylar_Image_Converter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WordPress uses the highest quality for lossless WebP sources, even when the new file is AVIF.
 */
class SYIC_Imagick_Editor extends WP_Image_Editor_Imagick {

	/**
	 * Sets the quality.
	 *
	 * @param int|null $quality Quality, or null for the default.
	 * @param array    $dims    Image dimensions (WordPress 6.8+).
	 * @return true|WP_Error
	 */
	public function set_quality( $quality = null, $dims = array() ) {
		if ( 'image/webp' !== $this->mime_type ) {
			return parent::set_quality( $quality, $dims );
		}

		$result = WP_Image_Editor::set_quality( $quality, $dims );
		if ( true !== $result ) {
			return $result;
		}

		try {
			$this->image->setImageCompressionQuality( $this->get_quality() );
			$this->image->setCompressionQuality( $this->get_quality() );
		} catch ( Exception $error ) {
			return new WP_Error( 'image_quality_error', $error->getMessage() );
		}

		return true;
	}
}
