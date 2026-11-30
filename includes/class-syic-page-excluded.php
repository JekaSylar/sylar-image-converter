<?php
/**
 * Exclusions tab: images that bulk and scheduled conversion do not touch.
 *
 * @package Sylar_Image_Converter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Exclusions tab.
 */
class SYIC_Page_Excluded {

	/**
	 * Images per page.
	 */
	const PER_PAGE = 40;

	/**
	 * Outputs the tab.
	 */
	public static function render() {
		// phpcs:disable WordPress.Security.NonceVerification -- Only chooses what to show.
		$search = isset( $_GET['s'] ) ? trim( sanitize_text_field( wp_unslash( $_GET['s'] ) ) ) : '';
		$reason = isset( $_GET['reason'] ) ? sanitize_key( $_GET['reason'] ) : '';
		$page   = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable

		$reasons             = self::reasons();
		$reason              = isset( $reasons[ $reason ] ) ? $reason : '';
		list( $ids, $total ) = self::find( $search, $reason, $page );
		if ( ! $ids && $page > 1 ) { // The last images of the last page have been removed.
			$page                = 1;
			list( $ids, $total ) = self::find( $search, $reason, $page );
		}
		_prime_post_caches( $ids, false, true );
		_prime_post_caches( array_filter( array_map( 'wp_get_post_parent_id', $ids ) ), false, false );
		?>
		<div data-excluded>
			<div class="syic-card">
				<h2><?php esc_html_e( 'Images that are not converted', 'sylar-image-converter' ); ?></h2>
				<p><?php esc_html_e( 'Manual and scheduled conversion do not touch these images, not even in a task that is already running. To remove an image from this list, select it and click “Remove from exclusions”: its file is not deleted.', 'sylar-image-converter' ); ?></p>
				<p class="syic-buttons">
					<button type="button" class="button button-primary" data-excluded-add><?php esc_html_e( 'Add images', 'sylar-image-converter' ); ?></button>
					<?php if ( $total && '' === $search && '' === $reason ) : ?>
					<button type="button" class="button" data-syic-page="allow_excluded"><?php esc_html_e( 'Remove all from exclusions', 'sylar-image-converter' ); ?></button>
					<?php endif; ?>
				</p>
				<p class="description"><?php esc_html_e( 'You can also select images in the media library (list view) and choose “Exclude from conversion” in the bulk actions.', 'sylar-image-converter' ); ?></p>
			</div>

			<form method="get" class="syic-card syic-filter">
				<input type="hidden" name="page" value="<?php echo esc_attr( SYIC_Admin::PAGE ); ?>">
				<input type="hidden" name="tab" value="excluded">
				<label><?php esc_html_e( 'Title, file name or ID', 'sylar-image-converter' ); ?> <input type="search" name="s" value="<?php echo esc_attr( $search ); ?>"></label>
				<label><?php esc_html_e( 'Reason', 'sylar-image-converter' ); ?>
					<select name="reason">
						<option value=""><?php esc_html_e( 'All', 'sylar-image-converter' ); ?></option>
						<?php foreach ( $reasons as $key => $label ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $reason, $key ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<button type="submit" class="button"><?php esc_html_e( 'Find', 'sylar-image-converter' ); ?></button>
				<?php if ( '' !== $search || '' !== $reason ) : ?>
				<a class="button" href="<?php echo esc_url( SYIC_Admin::url( 'excluded' ) ); ?>"><?php esc_html_e( 'Reset', 'sylar-image-converter' ); ?></a>
				<?php endif; ?>
			</form>

			<?php if ( ! $ids ) : ?>
			<div class="syic-card"><p><?php echo '' !== $search || '' !== $reason ? esc_html__( 'Nothing was found.', 'sylar-image-converter' ) : esc_html__( 'No images are excluded.', 'sylar-image-converter' ); ?></p></div>
			<?php else : ?>
			<div class="syic-card syic-selection">
				<label><input type="checkbox" data-excluded-all> <?php esc_html_e( 'Select all on this page', 'sylar-image-converter' ); ?></label>
				<button type="button" class="button" data-excluded-remove disabled><?php esc_html_e( 'Remove from exclusions', 'sylar-image-converter' ); ?></button>
				<span data-excluded-count role="status"></span>
			</div>
			<div class="syic-grid">
				<?php
				foreach ( $ids as $id ) {
					self::card( $id, $reasons );
				}
				?>
			</div>
				<?php
				SYIC_Page::pagination( $total, self::PER_PAGE, $page );
			endif;
			?>
		</div>
		<?php
	}

	/**
	 * Reasons for people.
	 *
	 * @return string[]
	 */
	private static function reasons() {
		return array(
			'manual'  => __( 'Added manually', 'sylar-image-converter' ),
			'restore' => __( 'After restoring the original', 'sylar-image-converter' ),
			'unknown' => __( 'Unknown (added before version 1.6.0)', 'sylar-image-converter' ),
		);
	}

	/**
	 * Finds excluded images, the latest first.
	 *
	 * @param string $search Title, file name or ID.
	 * @param string $reason Key from reasons(), or empty.
	 * @param int    $page   Page number.
	 * @return array array( IDs, total ).
	 */
	private static function find( $search, $reason, $page ) {
		global $wpdb;

		// phpcs:disable WordPress.DB
		$from = $wpdb->prepare( "FROM {$wpdb->postmeta} ex INNER JOIN {$wpdb->posts} p ON p.ID = ex.post_id AND p.post_type = 'attachment' WHERE ex.meta_key = %s", SYIC_Store::EXCLUDED );
		if ( 'unknown' === $reason ) {
			foreach ( SYIC_Store::REASONS as $known ) {
				$from .= $wpdb->prepare( ' AND ex.meta_value NOT LIKE %s', $known . ':%' );
			}
		} elseif ( '' !== $reason ) {
			$from .= $wpdb->prepare( ' AND ex.meta_value LIKE %s', $reason . ':%' );
		}
		if ( '' !== $search ) {
			$like  = '%' . $wpdb->esc_like( $search ) . '%';
			$from .= $wpdb->prepare( " AND (p.post_title LIKE %s OR p.ID = %d OR EXISTS (SELECT 1 FROM {$wpdb->postmeta} f WHERE f.post_id = p.ID AND f.meta_key = '_wp_attached_file' AND f.meta_value LIKE %s))", $like, ctype_digit( $search ) ? $search : 0, $like );
		}

		$ids   = $wpdb->get_col( "SELECT p.ID {$from} GROUP BY p.ID ORDER BY MAX(ex.meta_id) DESC" . $wpdb->prepare( ' LIMIT %d OFFSET %d', self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE ) );
		$total = $wpdb->get_var( "SELECT COUNT(DISTINCT p.ID) {$from}" );
		// phpcs:enable

		return array( array_map( 'intval', $ids ), (int) $total );
	}

	/**
	 * Outputs one image.
	 *
	 * @param int      $id      Attachment ID.
	 * @param string[] $reasons Reasons for people.
	 */
	private static function card( $id, $reasons ) {
		$title   = html_entity_decode( get_the_title( $id ), ENT_QUOTES, 'UTF-8' );
		$file    = (string) get_post_meta( $id, '_wp_attached_file', true );
		$path    = (string) get_attached_file( $id );
		$exists  = '' !== $path && is_file( $path );
		$meta    = wp_get_attachment_metadata( $id );
		$parent  = wp_get_post_parent_id( $id );
		$state   = SYIC_Store::state( $id );
		$details = array( strtoupper( (string) preg_replace( '~^image/~', '', (string) get_post_mime_type( $id ) ) ) );
		if ( is_array( $meta ) && ! empty( $meta['width'] ) && ! empty( $meta['height'] ) ) {
			$details[] = (int) $meta['width'] . ' × ' . (int) $meta['height'];
		}
		if ( $exists ) {
			$details[] = size_format( (int) filesize( $path ), 1 );
		}

		list( $reason, $time ) = SYIC_Store::exclusion( $id );
		?>
		<div class="syic-image" data-id="<?php echo (int) $id; ?>">
			<label class="syic-image-select">
				<input type="checkbox" data-excluded-select>
				<span class="screen-reader-text">
					<?php
					/* translators: %s: image title. */
					echo esc_html( sprintf( __( 'Select “%s”', 'sylar-image-converter' ), $title ) );
					?>
				</span>
			</label>
			<?php if ( $exists ) : ?>
			<a class="syic-thumb" href="<?php echo esc_url( (string) wp_get_attachment_url( $id ) ); ?>" target="_blank" rel="noopener" title="<?php esc_attr_e( 'Open the full image', 'sylar-image-converter' ); ?>">
				<?php echo wp_get_attachment_image( $id, 'medium', false, array( 'loading' => 'lazy' ) ); ?>
			</a>
			<?php else : ?>
			<span class="syic-thumb syic-error"><?php esc_html_e( 'The file is missing', 'sylar-image-converter' ); ?></span>
			<?php endif; ?>
			<div class="syic-image-info">
				<strong><a href="<?php echo esc_url( (string) get_edit_post_link( $id ) ); ?>"><?php echo esc_html( '' !== $title ? $title : __( '(no title)', 'sylar-image-converter' ) ); ?></a></strong> #<?php echo (int) $id; ?>
				<code><?php echo esc_html( $file ); ?></code>
				<span><?php echo esc_html( implode( ' · ', $details ) ); ?></span>
				<?php if ( $parent && get_post( $parent ) ) : ?>
				<span>
					<?php esc_html_e( 'Attached to:', 'sylar-image-converter' ); ?>
					<a href="<?php echo esc_url( (string) get_edit_post_link( $parent ) ); ?>"><?php echo esc_html( html_entity_decode( get_the_title( $parent ), ENT_QUOTES, 'UTF-8' ) ); ?></a>
				</span>
				<?php endif; ?>
				<span class="description"><?php echo esc_html( $reasons[ '' !== $reason ? $reason : 'unknown' ] . ( $time ? ' · ' . SYIC_Page_Schedule::date( $time ) : '' ) ); ?></span>
				<?php if ( in_array( $state, array( 'backup', 'final' ), true ) ) : ?>
				<span class="syic-error"><?php esc_html_e( 'This image is already converted. The exclusion only prevents later conversions.', 'sylar-image-converter' ); ?></span>
				<?php endif; ?>
			</div>
			<p class="syic-buttons">
				<button type="button" class="button button-small" data-excluded-one><?php esc_html_e( 'Remove from exclusions', 'sylar-image-converter' ); ?></button>
				<?php if ( in_array( $state, array( 'backup', 'restoring' ), true ) ) : ?>
				<button type="button" class="button button-small" data-excluded-restore><?php esc_html_e( 'Restore original', 'sylar-image-converter' ); ?></button>
				<?php endif; ?>
			</p>
		</div>
		<?php
	}
}
