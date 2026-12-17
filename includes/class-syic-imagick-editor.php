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

	/**
	 * Removes EXIF, GPS, IPTC, XMP and other metadata. Colour profiles stay: without them colours can change.
	 *
	 * WordPress itself keeps EXIF, IPTC and XMP, and the GPS position is part of EXIF.
	 *
	 * @return true|WP_Error
	 */
	public function syic_strip_meta() {
		try {
			foreach ( array_keys( $this->image->getImageProfiles( '*', true ) ) as $name ) {
				if ( ! in_array( strtolower( $name ), array( 'icc', 'icm' ), true ) ) {
					$this->image->removeImageProfile( $name );
				}
			}
			foreach ( $this->image->getImageProperties( 'exif:*' ) as $name => $value ) {
				$this->image->deleteImageProperty( $name );
			}
		} catch ( Exception $error ) {
			return new WP_Error( 'image_strip_meta_error', $error->getMessage() );
		}

		return true;
	}
}
