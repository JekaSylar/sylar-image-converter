<?php
/**
 * Plugin page.
 *
 * @package Sylar_Image_Converter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Outputs the plugin page and its tabs.
 */
class SYIC_Page {

	/**
	 * Outputs the page.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$tabs    = array(
			'convert'  => __( 'Conversion', 'sylar-image-converter' ),
			'schedule' => __( 'Schedule', 'sylar-image-converter' ),
			'excluded' => __( 'Exclusions', 'sylar-image-converter' ),
			'backups'  => __( 'Restore and backups', 'sylar-image-converter' ),
			'settings' => __( 'Settings', 'sylar-image-converter' ),
			'log'      => __( 'Error log', 'sylar-image-converter' ),
		);
		$current = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$current = isset( $tabs[ $current ] ) ? $current : 'convert';
		$stats   = SYIC_Admin::stats();
		?>
		<div class="wrap syic-page">
			<h1><?php esc_html_e( 'Image Converter', 'sylar-image-converter' ); ?></h1>

			<nav class="nav-tab-wrapper">
				<?php foreach ( $tabs as $tab => $label ) : ?>
				<a href="<?php echo esc_url( SYIC_Admin::url( $tab ) ); ?>" class="nav-tab<?php echo $tab === $current ? ' nav-tab-active' : ''; ?>"<?php echo $tab === $current ? ' aria-current="page"' : ''; ?>>
					<?php echo esc_html( $label ); ?>
					<?php if ( 'log' === $tab ) : ?>
					<span class="syic-count" data-stat="errors"><?php echo esc_html( $stats['errors'] ); ?></span>
					<?php elseif ( 'excluded' === $tab ) : ?>
					<span class="syic-count" data-stat="excluded"><?php echo esc_html( $stats['excluded'] ); ?></span>
					<?php endif; ?>
				</a>
				<?php endforeach; ?>
			</nav>

			<?php
			if ( 'schedule' === $current ) {
				SYIC_Page_Schedule::render();
			} elseif ( 'excluded' === $current ) {
				SYIC_Page_Excluded::render();
			} else {
				call_user_func( array( __CLASS__, 'tab_' . $current ), $stats );
			}
			?>
		</div>
		<?php
	}

	/**
	 * Conversion tab.
	 *
	 * @param string[] $stats Numbers.
	 */
	private static function tab_convert( $stats ) {
		self::stats(
			$stats,
			array(
				'waiting'   => __( 'Waiting for conversion', 'sylar-image-converter' ),
				'converted' => __( 'Converted', 'sylar-image-converter' ),
				'saved'     => __( 'Files are smaller by', 'sylar-image-converter' ),
				'excluded'  => __( 'Excluded from conversion', 'sylar-image-converter' ),
			)
		);
		if ( 0 === SYIC_Settings::backup_days() ) :
			?>
		<div class="notice notice-warning inline"><p>
			<?php esc_html_e( 'Originals are deleted right after conversion and cannot be restored.', 'sylar-image-converter' ); ?>
			<a href="<?php echo esc_url( SYIC_Admin::url( 'settings' ) ); ?>"><?php esc_html_e( 'Change', 'sylar-image-converter' ); ?></a>
		</p></div>
			<?php
		endif;
		self::load_card();
		?>
		<div data-runner>
			<div class="syic-card">
				<h2><?php esc_html_e( 'Check the benefit first (optional)', 'sylar-image-converter' ); ?></h2>
				<p><?php esc_html_e( 'The plugin compares the image sizes before and after conversion, checks the links and shows how much disk space you would save. Images and links on the site do not change. Images with errors are not counted.', 'sylar-image-converter' ); ?></p>
				<p class="syic-buttons">
					<label><?php esc_html_e( 'How many images to check', 'sylar-image-converter' ); ?>
						<input type="number" class="small-text" min="1" max="500" value="30" data-bulk="sample">
					</label>
					<label><input type="checkbox" data-bulk="all"> <?php esc_html_e( 'All images', 'sylar-image-converter' ); ?> (<span data-stat="waiting"><?php echo esc_html( $stats['waiting'] ); ?></span>)</label>
					<button type="button" class="button" data-run="test"><?php esc_html_e( 'Check without changes', 'sylar-image-converter' ); ?></button>
				</p>
				<p class="description"><?php esc_html_e( 'A small number gives a quick forecast. Checking all images gives the exact result but takes about as long as the conversion itself. You can stop at any time and still get a forecast.', 'sylar-image-converter' ); ?></p>
			</div>

			<div class="syic-card">
				<h2><?php esc_html_e( 'Convert existing images', 'sylar-image-converter' ); ?></h2>
				<p><?php esc_html_e( 'If the new files with thumbnails are not smaller, or recompression would save too little, the original is kept. Images with links that cannot be changed safely are skipped. Keep this tab open until the end.', 'sylar-image-converter' ); ?>
					<a href="<?php echo esc_url( SYIC_Admin::url( 'schedule' ) ); ?>"><?php esc_html_e( 'Convert in the background on a schedule', 'sylar-image-converter' ); ?></a>
				</p>
				<p class="syic-buttons">
					<?php
					self::year_select( SYIC_Settings::mimes(), '' );
					self::folder_select();
					?>
					<button type="button" class="button button-primary" data-run="convert"><?php esc_html_e( 'Convert all', 'sylar-image-converter' ); ?></button>
				</p>
				<p class="description"><?php esc_html_e( 'The year is the year of the upload. “No folder” means images that are directly in the uploads folder: they were uploaded while WordPress did not use year and month folders. They are converted in the same way as the others. With “All”, they are included.', 'sylar-image-converter' ); ?></p>
				<p class="description"><?php esc_html_e( 'You can pause or stop at any time: the current image will be finished, and everything already converted stays converted. Start again to continue with the remaining images.', 'sylar-image-converter' ); ?></p>
			</div>

			<?php self::progress(); ?>
		</div>
		<?php
	}

	/**
	 * Restore and backups tab.
	 *
	 * @param string[] $stats Numbers.
	 */
	private static function tab_backups( $stats ) {
		self::stats(
			$stats,
			array(
				'backups' => __( 'Can be restored', 'sylar-image-converter' ),
				'kept'    => __( 'Backups take', 'sylar-image-converter' ),
				'expired' => __( 'Expired, waiting for deletion', 'sylar-image-converter' ),
				'until'   => __( 'The next backups expire on', 'sylar-image-converter' ),
			)
		);
		self::cleaner_summary();
		self::archive_card();
		self::load_card();
		?>
		<div data-runner>
			<?php
			$job = isset( $_GET['job'] ) ? SYIC_Jobs::get( absint( $_GET['job'] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification -- Only chooses what to show.
			if ( $job ) :
				?>
			<div class="syic-card">
				<h2><?php esc_html_e( 'Restore the originals of a task', 'sylar-image-converter' ); ?></h2>
				<p>
					<?php
					/* translators: 1: task name, 2: number of images. */
					echo esc_html( sprintf( __( '%1$s: %2$s converted images still have a backup. Keep this tab open until the end.', 'sylar-image-converter' ), SYIC_Jobs::name( $job ) . ' (' . SYIC_Jobs::title( $job ) . ')', number_format_i18n( count( SYIC_Jobs::restorable( $job->id ) ) ) ) );
					?>
				</p>
				<p>
					<label><input type="checkbox" data-bulk="exclude"> <?php esc_html_e( 'Exclude the restored images from later bulk conversions', 'sylar-image-converter' ); ?></label>
				</p>
				<p class="syic-buttons">
					<input type="hidden" data-bulk="year" value="0">
					<input type="hidden" data-bulk="job" value="<?php echo (int) $job->id; ?>">
					<button type="button" class="button button-primary" data-run="restore"><?php esc_html_e( 'Restore the originals of this task', 'sylar-image-converter' ); ?></button>
					<a href="<?php echo esc_url( SYIC_Admin::url( 'backups' ) ); ?>"><?php esc_html_e( 'All backups', 'sylar-image-converter' ); ?></a>
				</p>
			</div>
			<?php else : ?>
			<div class="syic-card">
				<h2><?php esc_html_e( 'Restore originals', 'sylar-image-converter' ); ?></h2>
				<p><?php esc_html_e( 'Restores the original files and their links for every image that still has a backup. Keep this tab open until the end. To restore only some images, select them in the media library (list view) and choose “Restore originals” in the bulk actions.', 'sylar-image-converter' ); ?></p>
				<p>
					<label><input type="checkbox" data-bulk="exclude"> <?php esc_html_e( 'Exclude the restored images from later bulk conversions', 'sylar-image-converter' ); ?></label>
				</p>
				<p class="description"><?php esc_html_e( 'Leave this off if you want to convert them again, for example with another quality.', 'sylar-image-converter' ); ?></p>
				<p class="syic-buttons">
					<?php self::year_select( array(), "AND ID IN (SELECT post_id FROM {$GLOBALS['wpdb']->postmeta} WHERE meta_key = '" . SYIC_Store::STATE . "' AND meta_value IN ('backup','restoring'))" ); ?>
					<button type="button" class="button button-primary" data-run="restore"><?php esc_html_e( 'Restore all originals', 'sylar-image-converter' ); ?></button>
				</p>
			</div>
			<?php endif; ?>

			<div class="syic-card">
				<h2><?php esc_html_e( 'Delete all backups in this tab', 'sylar-image-converter' ); ?></h2>
				<p><?php esc_html_e( 'Deletes 10 backups per request, with the server breaks above. Keep this tab open until the end. On weak hosting, deleting in the background is safer.', 'sylar-image-converter' ); ?></p>
				<p><button type="button" class="button button-link-delete" data-run="delete"><?php esc_html_e( 'Delete all backups now', 'sylar-image-converter' ); ?></button></p>
			</div>

			<?php self::progress(); ?>
		</div>
		<?php
	}

	/**
	 * Background deletion of backups: settings and buttons, shown on the Schedule tab.
	 */
	public static function cleaner_card() {
		$settings = SYIC_Cleaner::get();
		?>
		<div class="syic-card" id="syic-cleaner" data-cleaner>
			<h2><?php esc_html_e( 'Deleting backups in the background', 'sylar-image-converter' ); ?></h2>
			<p><?php esc_html_e( 'Expired backups are deleted in small portions at each cron start, so the server is never loaded for long. You can close the browser.', 'sylar-image-converter' ); ?></p>
			<div data-cleaner-status><?php echo self::cleaner_status(); // phpcs:ignore WordPress.Security.EscapeOutput -- Escaped inside. ?></div>
			<div class="syic-load">
				<label><?php esc_html_e( 'From', 'sylar-image-converter' ); ?>
					<input type="time" value="<?php echo esc_attr( $settings['from'] ); ?>" data-cleaner-field="from">
				</label>
				<label><?php esc_html_e( 'To', 'sylar-image-converter' ); ?>
					<input type="time" value="<?php echo esc_attr( $settings['to'] ); ?>" data-cleaner-field="to">
				</label>
				<label><?php esc_html_e( 'Portion: backups per cron start', 'sylar-image-converter' ); ?>
					<input type="number" min="<?php echo (int) SYIC_Cleaner::PORTION[0]; ?>" max="<?php echo (int) SYIC_Cleaner::PORTION[1]; ?>" value="<?php echo (int) $settings['portion']; ?>" data-cleaner-field="portion">
				</label>
				<button type="button" class="button" data-cleaner-op="save"><?php esc_html_e( 'Save changes', 'sylar-image-converter' ); ?></button>
			</div>
			<p class="description" data-cleaner-hint><?php echo esc_html( self::cleaner_hint() ); ?></p>
			<h3><?php esc_html_e( 'Delete backups before they expire', 'sylar-image-converter' ); ?></h3>
			<div class="syic-load" data-cleaner-start <?php echo $settings['all'] ? 'hidden' : ''; ?>>
				<label><?php esc_html_e( 'How many to delete', 'sylar-image-converter' ); ?>
					<input type="number" min="1" step="1" placeholder="<?php esc_attr_e( 'all of them', 'sylar-image-converter' ); ?>" data-cleaner-field="limit">
				</label>
				<button type="button" class="button button-link-delete" data-cleaner-op="all"><?php esc_html_e( 'Delete in the background', 'sylar-image-converter' ); ?></button>
			</div>
			<p class="description" data-cleaner-start <?php echo $settings['all'] ? 'hidden' : ''; ?>><?php esc_html_e( 'The oldest backups go first. Leave the field empty to delete all of them. Download the archive on the “Restore and backups” tab first if you want to keep the originals.', 'sylar-image-converter' ); ?></p>
			<p class="syic-buttons">
				<button type="button" class="button" data-cleaner-op="cancel" <?php echo $settings['all'] ? '' : 'hidden'; ?>><?php esc_html_e( 'Stop the deletion', 'sylar-image-converter' ); ?></button>
				<button type="button" class="button" data-cleaner-op="now"><?php esc_html_e( 'Delete one portion now', 'sylar-image-converter' ); ?></button>
			</p>
			<p class="syic-message" data-cleaner-message role="status"></p>
		</div>
		<?php
	}

	/**
	 * Explanation of the working hours and the portion, with the current speed.
	 *
	 * @return string Plain text.
	 */
	public static function cleaner_hint() {
		$portion = (int) SYIC_Cleaner::get()['portion'];

		/* translators: 1: seconds, 2: backups per start, 3: backups per hour. */
		return sprintf( __( '“From” and “To” are the working hours; the same time in both fields means around the clock. The portion is how many backups one cron start deletes: it works for up to %1$d seconds, and while there is work, the next start comes 5 minutes later. Now: %2$s backups per start, up to about %3$s per hour. Weak hosting: 100–300.', 'sylar-image-converter' ), SYIC_Cleaner::BUDGET, number_format_i18n( $portion ), number_format_i18n( $portion * 12 ) );
	}

	/**
	 * Short state of the background deletion on the backups tab, with a link to its settings.
	 */
	private static function cleaner_summary() {
		?>
		<div class="syic-card">
			<h2><?php esc_html_e( 'Deleting backups in the background', 'sylar-image-converter' ); ?></h2>
			<?php echo self::cleaner_status(); // phpcs:ignore WordPress.Security.EscapeOutput -- Escaped inside. ?>
			<p><a class="button" href="<?php echo esc_url( SYIC_Admin::url( 'schedule' ) . '#syic-cleaner' ); ?>"><?php esc_html_e( 'Settings and buttons on the Schedule tab', 'sylar-image-converter' ); ?></a></p>
		</div>
		<?php
	}

	/**
	 * Archive of the backups.
	 */
	private static function archive_card() {
		?>
		<div class="syic-card" data-archive>
			<h2><?php esc_html_e( 'Download the backups', 'sylar-image-converter' ); ?></h2>
			<p><?php esc_html_e( 'Makes a ZIP archive of all the originals that still have a backup, with the same folders as in uploads. Keep it on your computer, and then the backups can be deleted from the server. The archive is made in short steps while this tab is open, and large archives are split into parts of up to 1 GB.', 'sylar-image-converter' ); ?></p>
			<div data-archive-status><?php echo self::archive_status(); // phpcs:ignore WordPress.Security.EscapeOutput -- Escaped inside. ?></div>
			<p class="syic-message" data-archive-message role="status"></p>
		</div>
		<?php
	}

	/**
	 * State and buttons of the archive.
	 *
	 * @return string Escaped HTML.
	 */
	public static function archive_status() {
		$state = SYIC_Archive::get();
		$html  = '';

		if ( 'working' === $state['status'] ) {
			$html .= '<p><progress value="' . (int) $state['done'] . '" max="' . (int) max( 1, $state['total'] ) . '"></progress><br>';
			/* translators: 1: processed images, 2: all images. */
			$html .= esc_html( sprintf( __( 'Not finished: %1$s of %2$s images. Continue to finish the archive.', 'sylar-image-converter' ), number_format_i18n( $state['done'] ), number_format_i18n( $state['total'] ) ) ) . '</p>';
		} elseif ( 'done' === $state['status'] ) {
			/* translators: 1: date and time, 2: number of images. */
			$html .= '<p>' . esc_html( sprintf( __( 'Made on %1$s from the backups of %2$s images. Backups deleted later are still in the archive.', 'sylar-image-converter' ), SYIC_Page_Schedule::date( $state['started'] ), number_format_i18n( $state['total'] ) ) );
			if ( $state['missing'] ) {
				/* translators: %s: number of files. */
				$html .= ' ' . esc_html( sprintf( __( 'Files missing in the backup folder: %s.', 'sylar-image-converter' ), number_format_i18n( $state['missing'] ) ) );
			}
			$html .= '</p><ul class="syic-checks">';
			foreach ( $state['parts'] as $index => $part ) {
				$url   = wp_nonce_url( admin_url( 'admin-post.php?action=syic_archive&part=' . $index ), 'syic_archive' );
				$html .= '<li><a class="button" href="' . esc_url( $url ) . '">' . esc_html( $part['name'] ) . '</a> ' . esc_html( size_format( $part['bytes'], 1 ) . ' · ' . number_format_i18n( $part['files'] ) ) . ' ' . esc_html__( 'files', 'sylar-image-converter' ) . '</li>';
			}
			$html .= '</ul>';
		}

		$html .= '<p class="syic-buttons">';
		if ( 'working' === $state['status'] ) {
			$html .= '<button type="button" class="button button-primary" data-archive-op="step">' . esc_html__( 'Continue', 'sylar-image-converter' ) . '</button>';
		} else {
			$html .= '<button type="button" class="button' . ( 'done' === $state['status'] ? '' : ' button-primary' ) . '" data-archive-op="start">' . esc_html( 'done' === $state['status'] ? __( 'Make the archive again', 'sylar-image-converter' ) : __( 'Make an archive', 'sylar-image-converter' ) ) . '</button>';
		}
		$html .= '<button type="button" class="button" data-archive-op="stop" hidden>' . esc_html__( 'Stop', 'sylar-image-converter' ) . '</button>';
		if ( $state['status'] ) {
			$html .= '<button type="button" class="button button-link-delete" data-archive-op="delete">' . esc_html__( 'Delete the archive from the server', 'sylar-image-converter' ) . '</button>';
		}

		return $html . '</p>';
	}

	/**
	 * State of the background deletion.
	 *
	 * @return string Escaped HTML.
	 */
	public static function cleaner_status() {
		$settings = SYIC_Cleaner::get();
		$due      = SYIC_Cleaner::due();
		$next     = (int) wp_next_scheduled( SYIC_Cleaner::HOOK );
		$total    = SYIC_Cleaner::total();
		$lines    = array();

		/* translators: %s: number of backups. */
		$lines[] = sprintf( __( 'Backups on the server: %s.', 'sylar-image-converter' ), number_format_i18n( $total ) );
		if ( $settings['all'] && $settings['left'] ) {
			/* translators: %s: number of backups. */
			$lines[] = sprintf( __( 'The oldest backups are being deleted. Left to delete: %s.', 'sylar-image-converter' ), number_format_i18n( $due ) );
		} elseif ( $settings['all'] ) {
			/* translators: %s: number of backups. */
			$lines[] = sprintf( __( 'All backups made before the start are being deleted. Left: %s.', 'sylar-image-converter' ), number_format_i18n( $due ) );
		} elseif ( $due ) {
			/* translators: %s: number of backups. */
			$lines[] = sprintf( __( 'Expired backups waiting for deletion: %s.', 'sylar-image-converter' ), number_format_i18n( $due ) );
		}

		if ( ! $next ) {
			$lines[] = __( 'Nothing is planned: there are no backups.', 'sylar-image-converter' );
		} elseif ( $next < time() - HOUR_IN_SECONDS ) { // A cron job every 30 minutes can start it that late.
			/* translators: %s: date and time. */
			$lines[] = '<span class="syic-error">' . esc_html( sprintf( __( 'The start planned for %s is more than an hour late: cron has not run since then. Check the cron history on the Schedule tab, or delete one portion now.', 'sylar-image-converter' ), SYIC_Page_Schedule::date( $next ) ) ) . '</span>';
		} else {
			/* translators: %s: date and time. */
			$lines[] = sprintf( __( 'Next start: %s, or with the first cron start after that.', 'sylar-image-converter' ), SYIC_Page_Schedule::date( $next ) );
		}

		if ( $settings['last'] ) {
			$notes = array(
				'busy' => __( 'It stopped early because images were being converted, and will continue at the next start.', 'sylar-image-converter' ),
				'time' => __( 'It stopped at the time limit of one start, and will continue at the next start.', 'sylar-image-converter' ),
			);
			/* translators: 1: date and time, 2: number of backups, 3: size. */
			$last    = sprintf( __( 'Last start: %1$s. Deleted backups: %2$s, freed: %3$s.', 'sylar-image-converter' ), SYIC_Page_Schedule::date( $settings['last'] ), number_format_i18n( $settings['deleted'] ), $settings['freed'] ? size_format( $settings['freed'], 1 ) : '0' );
			$lines[] = isset( $notes[ $settings['note'] ] ) ? $last . ' ' . $notes[ $settings['note'] ] : $last;
		}

		$html = '<ul class="syic-checks">';
		foreach ( $lines as $line ) {
			$html .= '<li>' . ( 0 === strpos( $line, '<span' ) ? $line : esc_html( $line ) ) . '</li>';
		}

		return $html . '</ul>';
	}

	/**
	 * Settings tab.
	 */
	private static function tab_settings() {
		$settings = SYIC_Settings::all();
		$option   = SYIC_Settings::OPTION;
		$tests    = SYIC_Encoder::server_test();

		self::server_card( $tests );
		?>
		<form method="post" action="options.php" class="syic-card">
			<h2><?php esc_html_e( 'Settings', 'sylar-image-converter' ); ?></h2>
			<?php settings_fields( 'syic' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'New uploads', 'sylar-image-converter' ); ?></th>
					<td>
						<?php self::checkbox( 'auto', __( 'Convert automatically (media library, posts and featured images)', 'sylar-image-converter' ) ); ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="syic-format"><?php esc_html_e( 'Convert to', 'sylar-image-converter' ); ?></label></th>
					<td>
						<select id="syic-format" name="<?php echo esc_attr( $option ); ?>[format]">
							<?php foreach ( SYIC_Settings::FORMATS as $format => $label ) : ?>
							<option value="<?php echo esc_attr( $format ); ?>" data-name="<?php echo esc_attr( $label ); ?>" <?php selected( $settings['format'], $format ); ?> <?php disabled( ! SYIC_Encoder::supports( $format ) && $settings['format'] !== $format ); ?>>
								<?php echo esc_html( SYIC_Encoder::supports( $format ) ? $label : $label . ' — ' . __( 'not supported by the server', 'sylar-image-converter' ) ); ?>
							</option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'AVIF files are often smaller but take longer to create.', 'sylar-image-converter' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Source formats', 'sylar-image-converter' ); ?></th>
					<td>
						<?php
						foreach ( SYIC_Settings::SOURCES as $key => $mime ) {
							self::source( $key, $mime, $settings );
						}
						?>
						<p class="description"><?php esc_html_e( 'Images that the plugin has already converted to another format are included once their backup has been deleted. If there is still a backup, restore the original first: the quality will be better. Animated images are skipped.', 'sylar-image-converter' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Recompression', 'sylar-image-converter' ); ?></th>
					<td>
						<?php self::recompress( $settings ); ?>
						<p class="syic-indent">
							<label>
								<?php
								/* translators: 1: lowest percentage, 2: highest percentage. */
								echo esc_html( sprintf( __( 'Only if they become smaller by at least this percentage (%1$d–%2$d)', 'sylar-image-converter' ), SYIC_Settings::RECOMPRESS_LIMITS[0], SYIC_Settings::RECOMPRESS_LIMITS[1] ) );
								?>
								<input type="number" class="small-text" name="<?php echo esc_attr( $option ); ?>[recompress_min]" value="<?php echo (int) $settings['recompress_min']; ?>" min="<?php echo (int) SYIC_Settings::RECOMPRESS_LIMITS[0]; ?>" max="<?php echo (int) SYIC_Settings::RECOMPRESS_LIMITS[1]; ?>">
							</label>
						</p>
						<p class="description"><?php esc_html_e( 'Useful for images that were uploaded with a high quality or in a large size. Each compression reduces the quality a little, so the plugin does this only once and never recompresses images that it has already processed. The main file and all files together must both become smaller by this percentage. With 25%, images that are already well compressed are usually skipped. If automatic conversion is on, this also applies to new uploads. The new files get new names, and the links are updated.', 'sylar-image-converter' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="syic-engine"><?php esc_html_e( 'Library', 'sylar-image-converter' ); ?></label></th>
					<td>
						<select id="syic-engine" name="<?php echo esc_attr( $option ); ?>[engine]">
							<option value="auto" <?php selected( $settings['engine'], 'auto' ); ?>><?php esc_html_e( 'Automatic', 'sylar-image-converter' ); ?></option>
							<?php
							foreach ( array( 'gd' => 'GD', 'imagick' => 'Imagick' ) as $engine => $label ) :
								$works = $tests[ $engine ]['webp'] || $tests[ $engine ]['avif'];
								?>
							<option value="<?php echo esc_attr( $engine ); ?>" <?php selected( $settings['engine'], $engine ); ?> <?php disabled( ! $works && $settings['engine'] !== $engine ); ?>>
								<?php echo esc_html( $works ? $label : $label . ' — ' . __( 'not supported by the server', 'sylar-image-converter' ) ); ?>
							</option>
							<?php endforeach; ?>
						</select>
					</td>
				</tr>
				<?php
				/* translators: %s: format name. */
				$quality = __( '%s quality (1–100)', 'sylar-image-converter' );
				self::number( 'quality_webp', sprintf( $quality, 'WebP' ), 1, 100 );
				self::number( 'quality_avif', sprintf( $quality, 'AVIF' ), 1, 100 );
				self::number( 'max_edge', __( 'Longest side, px (0 = no limit)', 'sylar-image-converter' ), 0, 10000 );
				?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Originals after conversion', 'sylar-image-converter' ); ?></th>
					<td>
						<fieldset>
							<p>
								<label><input type="radio" name="<?php echo esc_attr( $option ); ?>[delete_originals]" value="0" <?php checked( $settings['delete_originals'], 0 ); ?>> <?php esc_html_e( 'Keep a backup, so that the originals can be restored', 'sylar-image-converter' ); ?></label>
							</p>
							<p class="syic-indent">
								<label><?php esc_html_e( 'Days to keep (1–14)', 'sylar-image-converter' ); ?> <input type="number" class="small-text" name="<?php echo esc_attr( $option ); ?>[backup_days]" value="<?php echo (int) $settings['backup_days']; ?>" min="1" max="14"></label>
							</p>
							<p class="syic-indent">
								<label><input type="checkbox" name="<?php echo esc_attr( $option ); ?>[apply_backup_days]" value="1"> <?php esc_html_e( 'Also apply to the existing backups, counting from the day of their conversion', 'sylar-image-converter' ); ?></label>
							</p>
							<p>
								<label><input type="radio" name="<?php echo esc_attr( $option ); ?>[delete_originals]" value="1" <?php checked( $settings['delete_originals'], 1 ); ?>> <?php esc_html_e( 'Delete immediately', 'sylar-image-converter' ); ?></label>
							</p>
							<p class="syic-indent syic-error"><?php esc_html_e( 'Frees disk space right away, but the originals cannot be restored. This also applies to new uploads.', 'sylar-image-converter' ); ?></p>
						</fieldset>
						<p class="description"><?php esc_html_e( 'Originals are removed only after the new files and all links have been checked. Without the checkbox above, the number of days applies only to future conversions. With it, backups that are older than the new number of days expire at once and are deleted in the background.', 'sylar-image-converter' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'New files', 'sylar-image-converter' ); ?></th>
					<td>
						<?php self::checkbox( 'latin_names', __( 'Use Latin letters in the names of the new files', 'sylar-image-converter' ) ); ?>
						<p class="description"><?php esc_html_e( 'For example, фото-бібліотеки.jpg becomes foto-biblioteky.webp. Cyrillic letters and spaces in file names can break images after moving the site to another server. Names that are already in Latin letters do not change, and neither do names that old links write in different ways (as typed and percent-encoded): a restore must return each link exactly.', 'sylar-image-converter' ); ?></p>
						<?php self::checkbox( 'strip_meta', __( 'Remove photo metadata: EXIF, GPS position, camera and author data', 'sylar-image-converter' ) ); ?>
						<p class="description"><?php esc_html_e( 'Photos from phones often contain the place where they were taken. The colour profile is kept. The GD library always removes metadata; this setting matters for Imagick.', 'sylar-image-converter' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Cron problems', 'sylar-image-converter' ); ?></th>
					<td>
						<?php self::checkbox( 'cron_alert', __( 'Send an email if cron stops and the scheduled work is more than 6 hours late', 'sylar-image-converter' ) ); ?>
						<p class="syic-indent">
							<label><?php esc_html_e( 'Email', 'sylar-image-converter' ); ?> <input type="email" class="regular-text" name="<?php echo esc_attr( $option ); ?>[alert_email]" value="<?php echo esc_attr( $settings['alert_email'] ); ?>" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>"></label>
						</p>
						<p class="description"><?php esc_html_e( 'Checked at site visits, because cron itself is what stopped. One email per problem, and another one when the work runs again.', 'sylar-image-converter' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Old links', 'sylar-image-converter' ); ?></th>
					<td>
						<?php self::checkbox( 'redirects', __( 'Redirect old image URLs to the new files', 'sylar-image-converter' ) ); ?>
						<p class="description"><?php esc_html_e( 'Helps with links on other sites. Works if the web server passes missing files to WordPress.', 'sylar-image-converter' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="syic-domains"><?php esc_html_e( 'Other domains of this site', 'sylar-image-converter' ); ?></label></th>
					<td>
						<textarea id="syic-domains" class="regular-text" rows="3" name="<?php echo esc_attr( $option ); ?>[extra_domains]"><?php echo esc_textarea( $settings['extra_domains'] ); ?></textarea>
						<p class="description"><?php esc_html_e( 'One per line, for example an old domain or a CDN that serves this uploads folder. Do not add the domain of another copy of the site: it has its own files.', 'sylar-image-converter' ); ?></p>
					</td>
				</tr>
			</table>
			<?php submit_button(); ?>
		</form>
		<?php
	}

	/**
	 * Error log tab.
	 */
	private static function tab_log() {
		$log   = array_reverse( SYIC_Store::log_entries() );
		$tasks = array(
			'convert'  => __( 'Conversion', 'sylar-image-converter' ),
			'schedule' => __( 'Scheduled conversion', 'sylar-image-converter' ),
			'restore'  => __( 'Restoring', 'sylar-image-converter' ),
			'test'     => __( 'Check', 'sylar-image-converter' ),
			'upload'   => __( 'New upload', 'sylar-image-converter' ),
			'delete'   => __( 'Deleting a backup', 'sylar-image-converter' ),
		);
		_prime_post_caches( array_unique( wp_list_pluck( $log, 'id' ) ), false, false );
		?>
		<div class="syic-card">
			<h2><?php esc_html_e( 'Error log', 'sylar-image-converter' ); ?></h2>
			<p>
				<?php
				/* translators: 1: number of days, 2: number of errors. */
				echo esc_html( sprintf( __( 'Each error is deleted automatically after %1$d days. The latest %2$d errors are kept. If an error repeats, only its latest entry is shown.', 'sylar-image-converter' ), SYIC_Store::LOG_DAYS, SYIC_Store::LOG_LIMIT ) );
				?>
			</p>
			<p><button type="button" class="button" data-syic-page="clear_log" <?php disabled( ! $log ); ?>><?php esc_html_e( 'Clear log', 'sylar-image-converter' ); ?></button></p>
			<?php if ( ! $log ) : ?>
			<p class="syic-yes"><strong>✔ <?php esc_html_e( 'There are no errors.', 'sylar-image-converter' ); ?></strong></p>
			<?php else : ?>
			<div class="syic-log syic-log-full">
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Time', 'sylar-image-converter' ); ?></th>
							<th><?php esc_html_e( 'Image', 'sylar-image-converter' ); ?></th>
							<th><?php esc_html_e( 'Action', 'sylar-image-converter' ); ?></th>
							<th><?php esc_html_e( 'Error', 'sylar-image-converter' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php
					foreach ( $log as $row ) :
						$link = (string) get_edit_post_link( $row['id'] );
						$task = isset( $row['task'], $tasks[ $row['task'] ] ) ? $tasks[ $row['task'] ] : '—';
						?>
						<tr>
							<td class="syic-nowrap"><?php echo esc_html( wp_date( 'd.m.Y H:i', $row['time'] ) ); ?></td>
							<td>
								<?php if ( $link ) : ?>
								<a href="<?php echo esc_url( $link ); ?>"><?php echo esc_html( html_entity_decode( get_the_title( $row['id'] ), ENT_QUOTES, 'UTF-8' ) ); ?></a>
								<?php endif; ?>
								#<?php echo (int) $row['id']; ?>
							</td>
							<td><?php echo esc_html( $task ); ?></td>
							<td class="syic-error"><?php echo esc_html( $row['message'] ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Outputs numbers that the script refreshes after a bulk task.
	 *
	 * @param string[] $stats  Values.
	 * @param string[] $labels Key => label.
	 */
	private static function stats( $stats, $labels ) {
		echo '<div class="syic-stats">';
		foreach ( $labels as $key => $label ) {
			printf( '<div><strong data-stat="%1$s">%2$s</strong><span>%3$s</span></div>', esc_attr( $key ), esc_html( $stats[ $key ] ), esc_html( $label ) );
		}
		echo '</div>';
	}

	/**
	 * Names of the server load settings.
	 *
	 * @return string[]
	 */
	public static function load_fields() {
		return array(
			'batch_size'  => __( 'Take a break after this many images', 'sylar-image-converter' ),
			'batch_pause' => __( 'Break length, seconds', 'sylar-image-converter' ),
			'image_delay' => __( 'Delay after each image, seconds', 'sylar-image-converter' ),
		);
	}

	/**
	 * Outputs links to the pages of a list.
	 *
	 * @param int $total Number of items.
	 * @param int $size  Items per page.
	 * @param int $page  Current page.
	 */
	public static function pagination( $total, $size, $page ) {
		$links = paginate_links(
			array(
				'base'      => add_query_arg( 'paged', '%#%' ),
				'format'    => '',
				'current'   => $page,
				'total'     => (int) ceil( $total / $size ),
				'prev_text' => '‹',
				'next_text' => '›',
			)
		);
		if ( $links ) {
			echo '<p class="syic-pages">' . wp_kses_post( $links ) . '</p>';
		}
	}

	/**
	 * Server load fields. They are saved as soon as they change and also apply to a running task.
	 */
	private static function load_card() {
		$load = SYIC_Settings::load();
		?>
		<div class="syic-card">
			<h2><?php esc_html_e( 'Server breaks', 'sylar-image-converter' ); ?></h2>
			<p class="syic-load">
				<?php foreach ( self::load_fields() as $key => $label ) : ?>
				<label><?php echo esc_html( $label ); ?>
					<input type="number" min="0" max="<?php echo (int) SYIC_Settings::LOAD[ $key ]; ?>" value="<?php echo (int) $load[ $key ]; ?>" data-load="<?php echo esc_attr( $key ); ?>">
				</label>
				<?php endforeach; ?>
			</p>
			<p class="syic-message" data-load-message role="status"></p>
			<p class="description"><?php esc_html_e( 'Changes are saved immediately and also apply to a running task. Weak hosting: for example, 10 images, 120 s and 3 s. Regular hosting: 30, 60 and 1. Powerful server: 0, 0 and 0 (no breaks). After a slow response or a failed request, the plugin waits longer automatically.', 'sylar-image-converter' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Year filter.
	 *
	 * @param string[] $mimes MIME types, or an empty array for all.
	 * @param string   $where Additional trusted SQL condition.
	 */
	private static function year_select( $mimes, $where ) {
		global $wpdb;

		// phpcs:disable WordPress.DB
		if ( $mimes ) {
			$where .= $wpdb->prepare( ' AND post_mime_type IN (' . implode( ',', array_fill( 0, count( $mimes ), '%s' ) ) . ')', $mimes );
		}
		$years = $wpdb->get_col( "SELECT DISTINCT YEAR(post_date) FROM {$wpdb->posts} WHERE post_type = 'attachment' {$where} ORDER BY 1 DESC" );
		// phpcs:enable
		?>
		<label><?php esc_html_e( 'Upload year', 'sylar-image-converter' ); ?>
			<select data-bulk="year">
				<option value="0"><?php esc_html_e( 'All', 'sylar-image-converter' ); ?></option>
				<?php foreach ( $years as $year ) : ?>
				<option value="<?php echo (int) $year; ?>"><?php echo (int) $year; ?></option>
				<?php endforeach; ?>
			</select>
		</label>
		<?php
	}

	/**
	 * Folder filter with the number of waiting images.
	 */
	private static function folder_select() {
		?>
		<label><?php esc_html_e( 'Folder', 'sylar-image-converter' ); ?>
			<select data-bulk="folder">
				<option value=""><?php esc_html_e( 'All', 'sylar-image-converter' ); ?></option>
				<?php foreach ( SYIC_Queue::count_top( SYIC_Queue::find() ) as $folder => $count ) : ?>
				<option value="<?php echo esc_attr( $folder ); ?>"><?php echo esc_html( self::folder_label( (string) $folder ) . ' (' . number_format_i18n( $count ) . ')' ); ?></option>
				<?php endforeach; ?>
			</select>
		</label>
		<?php
	}

	/**
	 * Name of a folder for people.
	 *
	 * @param string $folder Folder.
	 * @return string
	 */
	public static function folder_label( $folder ) {
		return SYIC_Queue::ROOT === $folder ? __( 'No folder', 'sylar-image-converter' ) : $folder;
	}

	/**
	 * Progress of a bulk task.
	 */
	private static function progress() {
		?>
		<div class="syic-card" data-bulk="progress" hidden>
			<p><span class="spinner" data-bulk="spinner"></span><strong data-bulk="status" role="status"></strong></p>
			<progress value="0" max="1" data-bulk="bar"></progress>
			<p data-bulk="summary"></p>
			<p class="syic-estimate" data-bulk="estimate" hidden></p>
			<p class="syic-buttons">
				<button type="button" class="button" data-bulk="pause" hidden><?php esc_html_e( 'Pause', 'sylar-image-converter' ); ?></button>
				<button type="button" class="button" data-bulk="stop" hidden><?php esc_html_e( 'Stop', 'sylar-image-converter' ); ?></button>
				<button type="button" class="button" data-bulk="retry" hidden></button>
			</p>
			<div class="syic-log"><table class="widefat striped"><tbody data-bulk="rows"></tbody></table></div>
		</div>
		<?php
	}

	/**
	 * Results of the server test and advice on what to choose.
	 *
	 * @param array $tests Results.
	 */
	private static function server_card( $tests ) {
		$webp = $tests['gd']['webp'] || $tests['imagick']['webp'];
		$avif = $tests['gd']['avif'] || $tests['imagick']['avif'];
		if ( $webp && $avif ) {
			$advice = __( 'This server can create WebP and AVIF. WebP is the best choice for most sites: it is fast and works in all modern browsers. AVIF files are often smaller but take longer to create.', 'sylar-image-converter' );
		} elseif ( $webp ) {
			$advice = __( 'Choose WebP: this server cannot create AVIF.', 'sylar-image-converter' );
		} elseif ( $avif ) {
			$advice = __( 'Choose AVIF: this server cannot create WebP.', 'sylar-image-converter' );
		} else {
			$advice = __( 'This server cannot create WebP or AVIF. Ask your hosting provider to enable GD or Imagick with WebP support.', 'sylar-image-converter' );
		}
		$memory = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		?>
		<div class="syic-card">
			<h2><?php esc_html_e( 'What your server supports', 'sylar-image-converter' ); ?></h2>
			<p><?php esc_html_e( 'The plugin creates real test images, so this table shows what actually works on this server.', 'sylar-image-converter' ); ?></p>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Library', 'sylar-image-converter' ); ?></th>
						<th><?php esc_html_e( 'Installed', 'sylar-image-converter' ); ?></th>
						<th>WebP</th>
						<th>AVIF</th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( array( 'gd' => 'GD', 'imagick' => 'Imagick' ) as $engine => $label ) : ?>
					<tr>
						<td><?php echo esc_html( $label ); ?></td>
						<?php foreach ( array( 'available', 'webp', 'avif' ) as $key ) : ?>
						<td><?php echo $tests[ $engine ][ $key ] ? '<span class="syic-yes">✔ ' . esc_html__( 'Yes', 'sylar-image-converter' ) . '</span>' : '<span class="syic-no">✖ ' . esc_html__( 'No', 'sylar-image-converter' ) . '</span>'; ?></td>
						<?php endforeach; ?>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<p class="syic-advice<?php echo $webp || $avif ? '' : ' syic-advice-error'; ?>">
				<?php echo esc_html( $advice ); ?>
				<?php if ( $webp || $avif ) : ?>
					<?php esc_html_e( 'For the library, leave “Automatic”: the plugin will use one that works.', 'sylar-image-converter' ); ?>
				<?php endif; ?>
			</p>
			<p>
				<?php
				/* translators: %s: size or "no limit". */
				echo esc_html( sprintf( __( 'PHP memory limit: %s', 'sylar-image-converter' ), $memory > 0 ? size_format( $memory ) : __( 'no limit', 'sylar-image-converter' ) ) );
				?>
			</p>
			<?php if ( ! function_exists( 'exif_read_data' ) ) : ?>
			<p class="syic-error"><?php esc_html_e( 'The PHP EXIF extension is missing: some phone photos may be rotated incorrectly.', 'sylar-image-converter' ); ?></p>
			<?php endif; ?>
			<p><button type="button" class="button" data-syic-page="server_test"><?php esc_html_e( 'Test again', 'sylar-image-converter' ); ?></button></p>
		</div>
		<?php
	}

	/**
	 * Outputs the checkbox of a source format. The script updates it when another format is chosen.
	 *
	 * @param string $key      Setting key.
	 * @param string $mime     MIME type.
	 * @param array  $settings Settings.
	 */
	private static function source( $key, $mime, $settings ) {
		$works = array();
		foreach ( SYIC_Settings::targets( $mime, false ) as $format ) {
			if ( SYIC_Encoder::supports( $format, 'auto', $mime ) ) {
				$works[] = $format;
			}
		}

		$name = isset( SYIC_Settings::FORMATS[ $key ] ) ? SYIC_Settings::FORMATS[ $key ] : strtoupper( $key );
		self::direction( $key, $key, esc_html( $name ), $works, $settings );
	}

	/**
	 * Outputs the checkbox that turns on recompression.
	 *
	 * @param array $settings Settings.
	 */
	private static function recompress( $settings ) {
		$works = array();
		foreach ( array_keys( SYIC_Settings::FORMATS ) as $format ) {
			if ( SYIC_Encoder::supports( $format, 'auto', 'image/' . $format ) ) {
				$works[] = $format;
			}
		}

		$name = '<span data-target-name>' . esc_html( SYIC_Settings::FORMATS[ $settings['format'] ] ) . '</span>';
		self::direction( 'recompress', '', esc_html__( 'Recompress images that already have this format', 'sylar-image-converter' ) . ': ' . $name, $works, $settings );
	}

	/**
	 * Outputs a checkbox with the chosen format. It can be turned on only if the server supports this conversion.
	 *
	 * @param string   $key      Setting key.
	 * @param string   $source   Source format. It is hidden if the same format is chosen.
	 * @param string   $label    Escaped label.
	 * @param string[] $works    Formats that the server can create from this source.
	 * @param array    $settings Settings.
	 */
	private static function direction( $key, $source, $label, $works, $settings ) {
		$format    = $settings['format'];
		$supported = in_array( $format, $works, true );

		// phpcs:disable WordPress.Security.EscapeOutput -- The label is escaped by the caller; the other unescaped values are fixed attributes.
		printf(
			'<p data-source="%1$s" data-works="%2$s"%3$s><label><input type="checkbox" name="%4$s[%5$s]" value="1" %6$s> %7$s → <span data-target-name>%8$s</span><span data-unsupported%9$s> — %10$s</span></label></p>',
			esc_attr( $source ),
			esc_attr( implode( ' ', $works ) ),
			$source === $format ? ' hidden' : '',
			esc_attr( SYIC_Settings::OPTION ),
			esc_attr( $key ),
			checked( $settings[ $key ], 1, false ) . disabled( ! $supported && ! $settings[ $key ], true, false ),
			$label,
			esc_html( SYIC_Settings::FORMATS[ $format ] ),
			$supported ? ' hidden' : '',
			esc_html__( 'not supported by the server', 'sylar-image-converter' )
		);
		// phpcs:enable
	}

	/**
	 * Outputs a checkbox.
	 *
	 * @param string $key   Setting key.
	 * @param string $label Label.
	 */
	private static function checkbox( $key, $label ) {
		printf(
			'<p><label><input type="checkbox" name="%1$s[%2$s]" value="1" %3$s> %4$s</label></p>',
			esc_attr( SYIC_Settings::OPTION ),
			esc_attr( $key ),
			checked( SYIC_Settings::get( $key ), 1, false ),
			esc_html( $label )
		);
	}

	/**
	 * Outputs a table row with a number field.
	 *
	 * @param string $key         Setting key.
	 * @param string $label       Label.
	 * @param int    $min         Minimum.
	 * @param int    $max         Maximum.
	 * @param string $description Optional description.
	 */
	private static function number( $key, $label, $min, $max, $description = '' ) {
		printf(
			'<tr><th scope="row"><label for="syic-%2$s">%3$s</label></th><td><input type="number" class="small-text" id="syic-%2$s" name="%1$s[%2$s]" value="%4$d" min="%5$d" max="%6$d">%7$s</td></tr>',
			esc_attr( SYIC_Settings::OPTION ),
			esc_attr( $key ),
			esc_html( $label ),
			(int) SYIC_Settings::get( $key ),
			(int) $min,
			(int) $max,
			$description ? '<p class="description">' . esc_html( $description ) . '</p>' : ''
		);
	}
}
