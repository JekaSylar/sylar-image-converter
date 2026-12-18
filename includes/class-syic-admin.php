<?php
/**
 * Menu, media library controls and AJAX.
 *
 * @package Sylar_Image_Converter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin interface.
 */
class SYIC_Admin {

	const PAGE  = 'sylar-image-converter';
	const NONCE = 'syic_admin';

	/**
	 * Short name for menus and columns. It is the same in every language.
	 */
	const LABEL = 'WebP / AVIF';

	/**
	 * Registers hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_notices', array( __CLASS__, 'conflict_notice' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'page_assets' ) );
		add_action( 'wp_enqueue_media', array( __CLASS__, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( SYIC_FILE ), array( __CLASS__, 'action_links' ) );
		add_filter( 'attachment_fields_to_edit', array( __CLASS__, 'attachment_field' ), 20, 2 );
		add_filter( 'manage_media_columns', array( __CLASS__, 'column' ) );
		add_action( 'manage_media_custom_column', array( __CLASS__, 'column_content' ), 10, 2 );
		add_filter( 'bulk_actions-upload', array( __CLASS__, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-upload', array( __CLASS__, 'handle_bulk_action' ), 10, 3 );
		add_filter( 'removable_query_args', array( __CLASS__, 'removable_args' ) );
		add_action( 'admin_notices', array( __CLASS__, 'excluded_notice' ) );

		add_action( 'admin_post_syic_archive', array( __CLASS__, 'archive_download' ) );
		foreach ( array( 'image', 'queue', 'process', 'report', 'stats', 'save_load', 'server_test', 'delete_backups', 'allow_excluded', 'exclude', 'clear_log', 'job_save', 'job_count', 'job_action', 'schedule', 'cron_check', 'cleaner', 'archive' ) as $action ) {
			add_action( 'wp_ajax_syic_' . $action, array( __CLASS__, 'ajax_' . $action ) );
		}
	}

	/**
	 * Adds the settings page.
	 */
	public static function menu() {
		add_options_page(
			__( 'Image Converter', 'sylar-image-converter' ),
			self::LABEL,
			'manage_options',
			self::PAGE,
			array( 'SYIC_Page', 'render' )
		);
	}

	/**
	 * Registers the settings and restores the daily task if it is missing.
	 */
	public static function register() {
		register_setting(
			'syic',
			SYIC_Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( 'SYIC_Settings', 'sanitize' ),
			)
		);

		if ( get_option( 'syic_version' ) !== SYIC_VERSION ) {
			SYIC_Store::activate();
		} else {
			SYIC_Store::schedule();
			SYIC_Runner::schedule();
		}
		if ( ! wp_next_scheduled( SYIC_Cleaner::HOOK ) ) {
			SYIC_Cleaner::schedule(); // Also moves the backups of version 1.6.0 and earlier to the new deletion.
		}
	}

	/**
	 * Adds a settings link on the Plugins screen.
	 *
	 * @param string[] $links Links.
	 * @return string[]
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url( 'settings' ) ) . '">' . esc_html__( 'Settings', 'sylar-image-converter' ) . '</a>' );

		return $links;
	}

	/**
	 * Plugin page URL.
	 *
	 * @param string $tab Tab.
	 * @return string
	 */
	public static function url( $tab = '' ) {
		return admin_url( 'options-general.php?page=' . self::PAGE . ( $tab ? '&tab=' . $tab : '' ) );
	}

	/**
	 * Warns about other active converters.
	 */
	public static function conflict_notice() {
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, array( 'plugins', 'upload', 'settings_page_' . self::PAGE ), true ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$conflicts = SYIC_Settings::conflicts();
		if ( $conflicts ) {
			echo '<div class="notice notice-warning"><p><strong>Sylar Image Converter:</strong> ';
			/* translators: %s: plugin names. */
			echo esc_html( sprintf( __( 'conversion is paused because another image converter is active: %s.', 'sylar-image-converter' ), implode( ', ', $conflicts ) ) );
			echo '</p></div>';
		}
	}

	/**
	 * Loads assets on the plugin page and media screens.
	 *
	 * @param string $hook Screen hook.
	 */
	public static function page_assets( $hook ) {
		$screen = get_current_screen();
		if ( 'settings_page_' . self::PAGE === $hook || 'upload.php' === $hook || ( $screen && 'attachment' === $screen->id ) ) {
			self::assets();
		}
		if ( 'settings_page_' . self::PAGE !== $hook ) {
			return;
		}

		$tab = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( in_array( $tab, array( 'schedule', 'excluded', 'backups' ), true ) ) {
			wp_enqueue_script( 'syic-' . $tab, SYIC_URL . 'assets/' . $tab . '.js', array( 'syic-admin' ), SYIC_VERSION, true );
		}
		if ( 'schedule' === $tab ) {
			// The background deletion of backups is set up on the Schedule tab.
			wp_enqueue_script( 'syic-backups', SYIC_URL . 'assets/backups.js', array( 'syic-admin' ), SYIC_VERSION, true );
		}
		if ( 'excluded' === $tab ) {
			wp_enqueue_media();
		}
	}

	/**
	 * Enqueues the script and styles.
	 */
	public static function assets() {
		if ( wp_script_is( 'syic-admin', 'enqueued' ) || ! is_admin() ) {
			return;
		}

		wp_enqueue_style( 'syic-admin', SYIC_URL . 'assets/admin.css', array(), SYIC_VERSION );
		wp_enqueue_script( 'syic-admin', SYIC_URL . 'assets/admin.js', array(), SYIC_VERSION, true );
		wp_localize_script(
			'syic-admin',
			'syicData',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( self::NONCE ),
				'i18n'    => array(
					'working'         => __( 'Processing…', 'sylar-image-converter' ),
					'error'           => __( 'The request failed. Please try again.', 'sylar-image-converter' ),
					'saved'           => __( 'Saved', 'sylar-image-converter' ),
					'confirmOne'      => __( 'Convert this image and replace its links across the site?', 'sylar-image-converter' ),
					'confirmNoCopy'   => __( 'Backups are turned off: the original will be deleted permanently.', 'sylar-image-converter' ),
					'confirmBulk'     => __( 'Start converting? Originals will be removed after the links are updated. Make a full backup of the site files and database first.', 'sylar-image-converter' ),
					'confirmDelete'   => __( 'Delete these backups permanently? This cannot be undone, and the originals can no longer be restored.', 'sylar-image-converter' ),
					'confirmAllow'    => __( 'Allow the conversion of all excluded images, including those you excluded manually?', 'sylar-image-converter' ),
					'confirmRest'     => __( 'Restore the original and its links?', 'sylar-image-converter' ),
					'confirmRestAll'  => __( 'Restore the originals and their links? The converted files will be deleted. Make a full backup of the site files and database first.', 'sylar-image-converter' ),
					'confirmSelected' => __( 'Convert the selected images and replace their links across the site?', 'sylar-image-converter' ),
					'count'           => __( 'Images: %1$s', 'sylar-image-converter' ),
					'nothing'         => __( 'There are no images to process.', 'sylar-image-converter' ),
					'preparing'       => __( 'Preparing the list of images…', 'sylar-image-converter' ),
					'progress'        => __( 'Processed: %1$s of %2$s (%3$s%)', 'sylar-image-converter' ),
					'leftHours'       => __( 'about %1$s h %2$s min left', 'sylar-image-converter' ),
					'leftMinutes'     => __( 'about %1$s min left', 'sylar-image-converter' ),
					'sumConvert'      => __( 'Converted: %1$s · Skipped: %2$s · Errors: %3$s · Saved: %4$s', 'sylar-image-converter' ),
					'sumTest'         => __( 'Will be smaller: %1$s · Will be skipped: %2$s · Errors: %3$s · Will be saved: %4$s', 'sylar-image-converter' ),
					'sumRestore'      => __( 'Restored: %1$s · Errors: %3$s', 'sylar-image-converter' ),
					'sumDelete'       => __( 'Deleted backups: %1$s · Errors: %3$s · Freed: %4$s', 'sylar-image-converter' ),
					'sumErrors'       => __( 'Errors: %1$s', 'sylar-image-converter' ),
					'done'            => __( 'Finished.', 'sylar-image-converter' ),
					'doneTest'        => __( 'The check is finished. Nothing was changed.', 'sylar-image-converter' ),
					'estimate'        => __( 'Forecast for all images (%1$s): now about %2$s, after conversion about %3$s. Saved: about %4$s (%5$s%).', 'sylar-image-converter' ),
					'exact'           => __( 'All images (%1$s) have been checked: now %2$s, after conversion %3$s. Saved: %4$s (%5$s%).', 'sylar-image-converter' ),
					'retry'           => __( 'Retry failed images (%1$s)', 'sylar-image-converter' ),
					'stopped'         => __( 'Stopped. Start again to continue with the remaining images.', 'sylar-image-converter' ),
					'paused'          => __( 'Paused', 'sylar-image-converter' ),
					'resting'         => __( 'Server break: %1$s s', 'sylar-image-converter' ),
					'pause'           => __( 'Pause', 'sylar-image-converter' ),
					'resume'          => __( 'Continue', 'sylar-image-converter' ),
					'stop'            => __( 'Stop', 'sylar-image-converter' ),
					'confirmJob'      => __( 'Save the task? It will convert images without further questions and replace their links. Make a full backup of the site files and database first.', 'sylar-image-converter' ),
					'confirmJobEdit'  => __( 'Save the changes? The task will use them for all the remaining images.', 'sylar-image-converter' ),
					'confirmRun'      => __( 'Start now and work until all images are processed? The start date and working hours will be ignored. You can pause the task at any time.', 'sylar-image-converter' ),
					/* translators: %1$s: number of images. */
					'confirmTrial'    => __( 'Convert %1$s images now? These are real changes: the files and links will be replaced.', 'sylar-image-converter' ),
					'confirmCancel'   => __( 'Cancel this task? Everything already converted stays converted. A cancelled task cannot be started again.', 'sylar-image-converter' ),
					'confirmRemove'   => __( 'Delete this task and its journal? The images will not change.', 'sylar-image-converter' ),
					'counting'        => __( 'Counting the images…', 'sylar-image-converter' ),
					'copied'          => __( 'Copied', 'sylar-image-converter' ),
					'checking'        => __( 'Checking… This can take up to half a minute.', 'sylar-image-converter' ),
					'chooseTitle'     => __( 'Choose images that must not be converted', 'sylar-image-converter' ),
					'chooseButton'    => __( 'Exclude from conversion', 'sylar-image-converter' ),
					'confirmInclude'  => __( 'Remove the selected images from the list? Their files are not deleted, but they can be converted again.', 'sylar-image-converter' ),
					'selected'        => __( 'Selected: %1$s', 'sylar-image-converter' ),
					'tooMany'         => __( 'Stopped after several failed requests in a row. Check the server and start again.', 'sylar-image-converter' ),
					/* translators: %s: number of backups. */
					'confirmCleanSome' => __( 'Delete the %s oldest backups in the background? Their originals can no longer be restored. You can stop this before all of them are deleted.', 'sylar-image-converter' ),
					'confirmCleanAll' => __( 'Delete all backups in the background? They will be deleted in portions at the next cron starts, and the originals can no longer be restored. You can stop this before all of them are deleted.', 'sylar-image-converter' ),
					'deleting'        => __( 'Deleting… This can take up to half a minute.', 'sylar-image-converter' ),
					'confirmArchiveDelete' => __( 'Delete the archive from the server? Download it first if you need it.', 'sylar-image-converter' ),
					'archiveProgress' => __( 'Making the archive: %1$s of %2$s images. Keep this tab open.', 'sylar-image-converter' ),
				),
				'noCopy'  => 0 === SYIC_Settings::backup_days(),
				'trial'   => SYIC_Jobs::TRIAL,
				'load'    => SYIC_Settings::load(),
				'units'   => self::units(),
			)
		);
	}

	/**
	 * Size units in the current language, from bytes to terabytes.
	 *
	 * @return string[]
	 */
	private static function units() {
		$units = array();
		foreach ( array( 1, KB_IN_BYTES, MB_IN_BYTES, GB_IN_BYTES, TB_IN_BYTES ) as $bytes ) {
			$units[] = trim( str_replace( '1', '', (string) size_format( $bytes ) ) );
		}

		return $units;
	}

	/**
	 * Whether the current user can convert an existing image.
	 *
	 * Conversion edits links in other people's posts, so editing one's own file is not enough.
	 *
	 * @param int $id Attachment ID.
	 * @return bool
	 */
	private static function can_convert( $id ) {
		return current_user_can( 'edit_others_posts' ) && current_user_can( 'edit_post', $id );
	}

	/**
	 * Adds the panel to the attachment details.
	 *
	 * @param array   $fields Fields.
	 * @param WP_Post $post   Attachment.
	 * @return array
	 */
	public static function attachment_field( $fields, $post ) {
		$html = self::panel( $post->ID );
		if ( '' !== $html ) {
			$fields['syic'] = array(
				'label' => self::LABEL,
				'input' => 'html',
				'html'  => $html,
			);
		}

		return $fields;
	}

	/**
	 * Adds a column to the media list.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public static function column( $columns ) {
		if ( current_user_can( 'edit_others_posts' ) ) {
			$columns['syic'] = self::LABEL;
		}

		return $columns;
	}

	/**
	 * Outputs the column.
	 *
	 * @param string $column Column name.
	 * @param int    $id     Attachment ID.
	 */
	public static function column_content( $column, $id ) {
		if ( 'syic' === $column ) {
			echo self::panel( $id ) ?: '—'; // phpcs:ignore WordPress.Security.EscapeOutput -- Escaped in panel().
		}
	}

	/**
	 * Adds bulk actions to the media list. The script processes the selected images one by one.
	 *
	 * @param array $actions Actions.
	 * @return array
	 */
	public static function bulk_actions( $actions ) {
		if ( current_user_can( 'edit_others_posts' ) ) {
			$actions['syic_convert'] = __( 'Convert to WebP / AVIF', 'sylar-image-converter' );
			$actions['syic_restore'] = __( 'Restore originals', 'sylar-image-converter' );
			$actions['syic_exclude'] = __( 'Exclude from conversion', 'sylar-image-converter' );
			$actions['syic_include'] = __( 'Allow conversion', 'sylar-image-converter' );
		}

		return $actions;
	}

	/**
	 * Excludes the selected images or allows their conversion.
	 *
	 * @param string $url    Where to return.
	 * @param string $action Action.
	 * @param int[]  $ids    Attachment IDs.
	 * @return string
	 */
	public static function handle_bulk_action( $url, $action, $ids ) {
		if ( ! in_array( $action, array( 'syic_exclude', 'syic_include' ), true ) ) {
			return $url;
		}

		return add_query_arg( 'syic_changed', self::set_excluded( (array) $ids, 'syic_exclude' === $action ), remove_query_arg( 'syic_changed', $url ) );
	}

	/**
	 * Excludes images or allows their conversion.
	 *
	 * @param int[] $ids     Attachment IDs.
	 * @param bool  $exclude Exclude or allow.
	 * @return int Number of images with the new state.
	 */
	private static function set_excluded( $ids, $exclude ) {
		$changed = 0;
		foreach ( array_unique( array_map( 'absint', $ids ) ) as $id ) {
			if ( ! $id || 'attachment' !== get_post_type( $id ) || ! self::can_convert( $id ) || ( $exclude && ! in_array( get_post_mime_type( $id ), SYIC_Settings::SOURCES, true ) ) ) {
				continue;
			}
			if ( $exclude ) {
				SYIC_Store::exclude( $id, 'manual' );
			} else {
				delete_post_meta( $id, SYIC_Store::EXCLUDED );
			}
			++$changed;
		}

		return $changed;
	}

	/**
	 * Removes the result of a bulk action from the address bar.
	 *
	 * @param string[] $args Query arguments.
	 * @return string[]
	 */
	public static function removable_args( $args ) {
		$args[] = 'syic_changed';

		return $args;
	}

	/**
	 * Shows the result of a bulk action in the media library.
	 */
	public static function excluded_notice() {
		$screen = get_current_screen();
		if ( ! $screen || 'upload' !== $screen->id || ! isset( $_GET['syic_changed'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}

		echo '<div class="notice notice-success is-dismissible"><p>';
		/* translators: %d: number of images. */
		echo esc_html( sprintf( __( 'Images changed: %d', 'sylar-image-converter' ), absint( $_GET['syic_changed'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( current_user_can( 'manage_options' ) ) {
			echo ' <a href="' . esc_url( self::url( 'excluded' ) ) . '">' . esc_html__( 'Open the list of exclusions', 'sylar-image-converter' ) . '</a>';
		}
		echo '</p></div>';
	}

	/**
	 * Panel for one image.
	 *
	 * The inputs have no name on purpose: otherwise the media window would try to save them.
	 *
	 * @param int    $id      Attachment ID.
	 * @param string $message Message after an action.
	 * @param bool   $error   Whether the message is an error.
	 * @return string Escaped HTML.
	 */
	private static function panel( $id, $message = '', $error = false ) {
		$state   = SYIC_Store::state( $id );
		$mime    = (string) get_post_mime_type( $id );
		$current = (string) array_search( $mime, SYIC_Settings::SOURCES, true );
		$formats = SYIC_Settings::targets( $mime, '' === $state ); // Images processed by the plugin are never recompressed.

		// For WebP and AVIF images, offer only what the server can do with them.
		if ( isset( SYIC_Settings::FORMATS[ $current ] ) ) {
			$engine  = SYIC_Settings::get( 'engine' );
			$formats = array_values(
				array_filter(
					$formats,
					static function ( $format ) use ( $engine, $mime ) {
						return SYIC_Encoder::supports( $format, $engine, $mime );
					}
				)
			);
		}
		if ( ! self::can_convert( $id ) || ( ! $formats && '' === $state ) ) {
			return '';
		}

		$record   = SYIC_Store::record( $id );
		$excluded = (bool) get_post_meta( $id, SYIC_Store::EXCLUDED, true );
		$skip     = get_post_meta( $id, SYIC_Store::SKIP, true );
		$lines    = array();
		$buttons  = array();

		if ( $record ) {
			/* translators: 1: old size, 2: new size. */
			$lines[] = sprintf( __( 'Size with thumbnails: %1$s → %2$s', 'sylar-image-converter' ), size_format( $record['old_bytes'], 1 ), size_format( $record['new_bytes'], 1 ) );
		} elseif ( is_array( $skip ) ) {
			/* translators: 1: old size, 2: new size. */
			$text    = $skip['new'] < $skip['old'] ? __( 'The saving is too small, original kept: %1$s → %2$s', 'sylar-image-converter' ) : __( 'Not smaller, original kept: %1$s → %2$s', 'sylar-image-converter' );
			$lines[] = sprintf( $text, size_format( $skip['old'], 1 ), size_format( $skip['new'], 1 ) );
		}

		if ( 'backup' === $state ) {
			/* translators: %s: date. */
			$lines[]            = sprintf( __( 'The original can be restored until %s.', 'sylar-image-converter' ), wp_date( get_option( 'date_format' ), (int) get_post_meta( $id, SYIC_Store::UNTIL, true ) ) );
			$buttons['restore'] = __( 'Restore original', 'sylar-image-converter' );
		} elseif ( 'processing' === $state ) {
			$lines[]            = __( 'The conversion was interrupted.', 'sylar-image-converter' );
			$buttons['convert'] = __( 'Finish conversion', 'sylar-image-converter' );
		} elseif ( 'restoring' === $state ) {
			$lines[]            = __( 'The restore was interrupted.', 'sylar-image-converter' );
			$buttons['restore'] = __( 'Restore original', 'sylar-image-converter' );
		} else {
			if ( 'final' === $state ) {
				$lines[] = __( 'Converted. The original has been deleted.', 'sylar-image-converter' );
			}
			if ( $excluded ) {
				$lines[]            = __( 'This image is excluded from conversion.', 'sylar-image-converter' );
				$buttons['include'] = __( 'Allow conversion', 'sylar-image-converter' );
			} elseif ( $formats ) {
				if ( array( $current ) === $formats ) {
					$buttons['convert'] = __( 'Recompress', 'sylar-image-converter' );
				} elseif ( 1 === count( $formats ) ) {
					/* translators: %s: format name. */
					$buttons['convert'] = sprintf( __( 'Convert to %s', 'sylar-image-converter' ), SYIC_Settings::FORMATS[ $formats[0] ] );
				} else {
					$buttons['convert'] = __( 'Convert', 'sylar-image-converter' );
				}
				$buttons['test']    = __( 'Compare size', 'sylar-image-converter' );
				$buttons['exclude'] = __( 'Do not convert', 'sylar-image-converter' );
			}
		}

		// Images that already have the format from the settings are processed only with their own button:
		// a bulk action must not turn them into the other format, or recompress them if this is off.
		$format = SYIC_Settings::get( 'format' );
		$manual = isset( $buttons['test'] ) && ( ! in_array( $format, $formats, true ) || ( $format === $current && ! SYIC_Settings::get( 'recompress' ) ) );

		$html = '<div class="syic-panel" data-id="' . (int) $id . '"' . ( $manual ? ' data-manual' : '' ) . '>';
		foreach ( $lines as $line ) {
			$html .= '<p>' . esc_html( $line ) . '</p>';
		}
		if ( isset( $buttons['test'] ) ) {
			$html .= self::panel_options( $formats, $current );
		}

		$html .= '<p class="syic-buttons">';
		foreach ( $buttons as $action => $label ) {
			$html .= '<button type="button" class="button button-small" data-syic="' . esc_attr( $action ) . '">' . esc_html( $label ) . '</button> ';
		}
		$html .= '<span class="spinner"></span></p>';
		$html .= '<p class="syic-message' . ( $error ? ' syic-error' : '' ) . '" role="status">' . esc_html( $message ) . '</p></div>';

		return $html;
	}

	/**
	 * Per-image options.
	 *
	 * @param string[] $formats Formats to choose from.
	 * @param string   $current Current format of the image.
	 * @return string Escaped HTML.
	 */
	private static function panel_options( $formats, $current ) {
		$default = SYIC_Settings::get( 'format' );
		$options = SYIC_Settings::conversion( array( 'format' => in_array( $default, $formats, true ) ? $default : $formats[0] ) );

		$html = '<details><summary>' . esc_html__( 'Options for this image', 'sylar-image-converter' ) . '</summary><label>' . esc_html__( 'Format', 'sylar-image-converter' ) . ' <select data-field="format">';
		foreach ( $formats as $format ) {
			/* translators: %s: format name. */
			$label = $format === $current ? sprintf( __( '%s (recompress)', 'sylar-image-converter' ), SYIC_Settings::FORMATS[ $format ] ) : SYIC_Settings::FORMATS[ $format ];
			$html .= '<option value="' . $format . '" data-quality="' . (int) SYIC_Settings::get( 'quality_' . $format ) . '"' . selected( $options['format'], $format, false ) . disabled( SYIC_Encoder::supports( $format, $options['engine'] ), false, false ) . '>' . esc_html( $label ) . '</option>';
		}
		$html .= '</select></label>';
		$html .= '<label>' . esc_html__( 'Quality', 'sylar-image-converter' ) . ' <input type="number" min="1" max="100" data-field="quality" value="' . (int) $options['quality'] . '"></label>';
		$html .= '<label>' . esc_html__( 'Longest side, px (0 = no limit)', 'sylar-image-converter' ) . ' <input type="number" min="0" max="10000" data-field="max_edge" value="' . (int) $options['max_edge'] . '"></label>';

		return $html . '</details>';
	}

	/**
	 * Reads per-image options from the request. The nonce is checked by the caller.
	 *
	 * @return array
	 */
	private static function request_options() {
		$options = array();
		foreach ( array( 'format', 'quality', 'max_edge' ) as $key ) {
			if ( isset( $_POST[ $key ] ) && '' !== $_POST[ $key ] ) { // phpcs:ignore WordPress.Security.NonceVerification
				$options[ $key ] = sanitize_text_field( wp_unslash( $_POST[ $key ] ) ); // phpcs:ignore WordPress.Security.NonceVerification
			}
		}

		return $options;
	}

	/**
	 * AJAX: an action for one image.
	 */
	public static function ajax_image() {
		check_ajax_referer( self::NONCE, 'nonce' );

		$id   = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		$task = isset( $_POST['task'] ) ? sanitize_key( $_POST['task'] ) : '';
		if ( ! $id || 'attachment' !== get_post_type( $id ) || ! self::can_convert( $id ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'sylar-image-converter' ) ), 403 );
		}

		switch ( $task ) {
			case 'convert':
			case 'test':
				$result = SYIC_Converter::convert( $id, self::request_options(), array( 'dry' => 'test' === $task ) );
				break;
			case 'restore':
				$result = SYIC_Converter::restore( $id );
				break;
			case 'exclude':
				SYIC_Store::exclude( $id, 'manual' );
				$result = array( 'message' => '' );
				break;
			case 'include':
				delete_post_meta( $id, SYIC_Store::EXCLUDED );
				$result = array( 'message' => '' );
				break;
			default:
				wp_send_json_error( array( 'message' => __( 'Unknown action.', 'sylar-image-converter' ) ), 400 );
		}

		$error   = is_wp_error( $result );
		$message = $error ? $result->get_error_message() : $result['message'];
		if ( ! $error && isset( $result['old_bytes'] ) && 'restore' !== $task ) {
			$message .= ' ' . size_format( $result['old_bytes'], 1 ) . ' → ' . size_format( $result['new_bytes'], 1 );
		}

		wp_send_json_success(
			array(
				'html'    => self::panel( $id, $message, $error ),
				'message' => $message,
				'error'   => $error,
				'nonce'   => wp_create_nonce( self::NONCE ),
				'changed' => ! $error && in_array( $result['status'] ?? '', array( 'converted', 'restored' ), true ),
			)
		);
	}

	/**
	 * Checks the nonce and administrator rights.
	 */
	private static function check_admin() {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'sylar-image-converter' ) ), 403 );
		}
	}

	/**
	 * Task of a bulk request. The nonce is checked by the caller.
	 *
	 * @param string[] $allowed Allowed tasks.
	 * @return string
	 */
	private static function request_task( $allowed ) {
		$task = isset( $_POST['task'] ) ? sanitize_key( $_POST['task'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! in_array( $task, $allowed, true ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown action.', 'sylar-image-converter' ) ), 400 );
		}

		return $task;
	}

	/**
	 * AJAX: IDs for a bulk task.
	 */
	public static function ajax_queue() {
		self::check_admin();

		$task   = self::request_task( array( 'convert', 'test', 'restore', 'delete' ) );
		$year   = isset( $_POST['year'] ) ? absint( $_POST['year'] ) : 0;
		$sample = isset( $_POST['sample'] ) ? min( 500, absint( $_POST['sample'] ) ) : 0;
		if ( 'restore' === $task ) {
			$job = isset( $_POST['job'] ) ? absint( $_POST['job'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
			$ids = $job ? SYIC_Jobs::restorable( $job ) : self::restore_queue( $year );
		} elseif ( 'delete' === $task ) {
			$ids = self::restore_queue( 0, array( 'backup' ) );
		} else {
			$ids = SYIC_Queue::ids( $year, isset( $_POST['folder'] ) ? sanitize_text_field( wp_unslash( $_POST['folder'] ) ) : '' );
		}
		$total = count( $ids );

		if ( 'test' === $task ) {
			// A random order also makes the forecast fair if the check is stopped early.
			shuffle( $ids );
			if ( empty( $_POST['all'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
				$ids = array_slice( $ids, 0, max( 1, $sample ) );
			}
		}

		wp_send_json_success(
			array(
				'ids'   => $ids,
				'total' => $total,
			)
		);
	}

	/**
	 * Images with a backup, including interrupted restores by default.
	 *
	 * @param int      $year   Upload year or 0 for all.
	 * @param string[] $states States.
	 * @return int[]
	 */
	public static function restore_queue( $year = 0, $states = array( 'backup', 'restoring' ) ) {
		global $wpdb;

		$marks = implode( ',', array_fill( 0, count( $states ), '%s' ) );
		$date  = $year ? $wpdb->prepare( ' AND YEAR(p.post_date) = %d', $year ) : '';

		// phpcs:ignore WordPress.DB
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} st ON st.post_id = p.ID AND st.meta_key = %s WHERE p.post_type = 'attachment' AND st.meta_value IN ({$marks}){$date} ORDER BY st.meta_value = 'restoring' DESC, p.ID DESC", array_merge( array( SYIC_Store::STATE ), $states ) ) );

		return array_map( 'intval', $ids );
	}

	/**
	 * AJAX: processes one image from the bulk queue.
	 */
	public static function ajax_process() {
		self::check_admin();

		$task = self::request_task( array( 'convert', 'test', 'restore' ) );
		$id   = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		if ( ! $id || 'attachment' !== get_post_type( $id ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown image.', 'sylar-image-converter' ) ), 400 );
		}

		$result = 'restore' === $task
			? SYIC_Converter::restore( $id, ! empty( $_POST['exclude'] ) )
			: SYIC_Converter::convert( $id, array(), array( 'dry' => 'test' === $task ) );
		$data   = array(
			'title'  => html_entity_decode( get_the_title( $id ), ENT_QUOTES, 'UTF-8' ),
			'edit'   => (string) get_edit_post_link( $id, 'raw' ),
			'status' => 'error',
			'sizes'  => '',
			'disk'   => 0,
			'saved'  => 0,
			'nonce'  => wp_create_nonce( self::NONCE ), // A long run can outlive the first nonce.
		);

		if ( is_wp_error( $result ) ) {
			$data['message'] = $result->get_error_message();
		} else {
			$data['status']  = $result['status'];
			$data['message'] = $result['message'];
			$sizes           = array( size_format( $result['old_bytes'], 1 ), size_format( $result['new_bytes'], 1 ) );
			$data['sizes']   = implode( ' → ', 'restored' === $result['status'] ? array_reverse( $sizes ) : $sizes );
			$data['disk']    = isset( $result['disk_bytes'] ) ? $result['disk_bytes'] : 0;
			$data['saved']   = in_array( $result['status'], array( 'converted', 'dry' ), true ) ? $result['disk_bytes'] - $result['new_bytes'] : 0;
		}

		wp_send_json_success( $data );
	}

	/**
	 * AJAX: logs a request that the server did not finish. PHP cannot log a gateway timeout itself.
	 */
	public static function ajax_report() {
		self::check_admin();

		$task   = self::request_task( array( 'convert', 'test', 'restore' ) );
		$id     = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		$status = isset( $_POST['status'] ) ? absint( $_POST['status'] ) : 0;
		if ( ! $id || 'attachment' !== get_post_type( $id ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown image.', 'sylar-image-converter' ) ), 400 );
		}

		// A fatal PHP error has usually been logged already, with its exact reason.
		foreach ( SYIC_Store::log_entries() as $row ) {
			if ( $row['id'] === $id && $row['time'] > time() - MINUTE_IN_SECONDS ) {
				wp_send_json_success();
			}
		}

		SYIC_Store::log(
			$id,
			$status
				/* translators: %d: HTTP status code. */
				? sprintf( __( 'The server did not finish the request (HTTP code %d). The memory or time limit may be too low.', 'sylar-image-converter' ), $status )
				: __( 'The connection to the server was lost.', 'sylar-image-converter' ),
			$task
		);
		wp_send_json_success();
	}

	/**
	 * AJAX: current numbers for the plugin page.
	 */
	public static function ajax_stats() {
		self::check_admin();
		wp_send_json_success( self::stats() );
	}

	/**
	 * Numbers for the plugin page.
	 *
	 * @return string[] Formatted values.
	 */
	public static function stats() {
		global $wpdb;

		// The sizes are read from the serialized records in SQL: loading thousands of records would need too much memory.
		$size = "CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(r.meta_value, '\"%s\";i:', -1), ';', 1) AS SIGNED)";
		$old  = sprintf( $size, 'old_bytes' );
		$new  = sprintf( $size, 'new_bytes' );
		// These two are 0 in the records of older versions.
		$disk    = sprintf( $size, 'disk_bytes' );
		$earlier = sprintf( $size, 'earlier_bytes' );
		// phpcs:disable WordPress.DB
		$done     = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS images, SUM(GREATEST({$old}, {$disk}) - {$new} + {$earlier}) AS bytes FROM {$wpdb->postmeta} st
				INNER JOIN {$wpdb->postmeta} r ON r.post_id = st.post_id AND r.meta_key = %s
				WHERE st.meta_key = %s AND st.meta_value IN ('backup','final')",
				SYIC_Store::RECORD,
				SYIC_Store::STATE
			)
		);
		$kept     = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT SUM(GREATEST({$old}, {$disk})) FROM {$wpdb->postmeta} st
				INNER JOIN {$wpdb->postmeta} r ON r.post_id = st.post_id AND r.meta_key = %s
				WHERE st.meta_key = %s AND st.meta_value = 'backup'",
				SYIC_Store::RECORD,
				SYIC_Store::STATE
			)
		);
		$excluded = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s", SYIC_Store::EXCLUDED ) );
		$until    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MIN(CAST(meta_value AS UNSIGNED)) FROM {$wpdb->postmeta} WHERE meta_key = %s AND CAST(meta_value AS UNSIGNED) > %d", SYIC_Store::UNTIL, time() ) );
		// phpcs:enable

		$stats = array(
			'waiting'   => number_format_i18n( count( SYIC_Queue::ids() ) ),
			'converted' => number_format_i18n( $done ? (int) $done->images : 0 ),
			'saved'     => $done && $done->bytes > 0 ? size_format( (int) $done->bytes, 1 ) : '0',
			'excluded'  => number_format_i18n( (int) $excluded ),
			'backups'   => number_format_i18n( count( self::restore_queue() ) ),
			'kept'      => $kept > 0 ? size_format( $kept, 1 ) : '0',
			'until'     => $until ? wp_date( get_option( 'date_format' ), $until ) : '—',
			'expired'   => number_format_i18n( SYIC_Cleaner::due() ),
			'errors'    => number_format_i18n( count( SYIC_Store::log_entries() ) ),
		);

		// Some languages use &nbsp; in numbers, but the script inserts plain text.
		foreach ( $stats as $key => $value ) {
			$stats[ $key ] = html_entity_decode( (string) $value, ENT_QUOTES, 'UTF-8' );
		}

		return $stats;
	}

	/**
	 * AJAX: saves the server load settings.
	 */
	public static function ajax_save_load() {
		self::check_admin();
		wp_send_json_success( SYIC_Settings::save_load( wp_unslash( $_POST ) ) ); // phpcs:ignore WordPress.Security -- The nonce is checked above; only known numeric fields are used.
	}

	/**
	 * AJAX: repeats the server test.
	 */
	public static function ajax_server_test() {
		self::check_admin();
		SYIC_Encoder::server_test( true );
		wp_send_json_success();
	}

	/**
	 * AJAX: deletes the backups of up to 50 images.
	 */
	public static function ajax_delete_backups() {
		self::check_admin();

		$ids    = isset( $_POST['ids'] ) ? wp_parse_id_list( sanitize_text_field( wp_unslash( $_POST['ids'] ) ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification
		$result = SYIC_Store::delete_backups( array_slice( array_filter( $ids ), 0, 50 ) );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		$failed = array();
		foreach ( $result['failed'] as $id => $message ) {
			$failed[] = array(
				'id'      => $id,
				'title'   => html_entity_decode( get_the_title( $id ), ENT_QUOTES, 'UTF-8' ),
				'edit'    => (string) get_edit_post_link( $id, 'raw' ),
				'status'  => 'error',
				'message' => $message,
			);
		}
		$result['failed'] = $failed;
		$result['nonce']  = wp_create_nonce( self::NONCE );

		wp_send_json_success( $result );
	}

	/**
	 * AJAX: allows the conversion of every excluded image.
	 */
	public static function ajax_allow_excluded() {
		self::check_admin();
		delete_post_meta_by_key( SYIC_Store::EXCLUDED );
		wp_send_json_success();
	}

	/**
	 * AJAX: excludes images or removes them from the exclusions.
	 */
	public static function ajax_exclude() {
		self::check_admin();

		$ids     = isset( $_POST['ids'] ) ? wp_parse_id_list( sanitize_text_field( wp_unslash( $_POST['ids'] ) ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification
		$exclude = ! empty( $_POST['exclude'] ); // phpcs:ignore WordPress.Security.NonceVerification
		$changed = self::set_excluded( $ids, $exclude );
		$message = '';
		if ( $exclude && $changed < count( $ids ) ) {
			/* translators: 1: number of added images, 2: number of other images. */
			$message = sprintf( __( 'Added: %1$d. Not added, because images of this type are never converted: %2$d.', 'sylar-image-converter' ), $changed, count( $ids ) - $changed );
		}

		wp_send_json_success( array( 'message' => $message ) );
	}

	/**
	 * Task ID of a request. The nonce is checked by the caller.
	 *
	 * @return int
	 */
	private static function request_job() {
		return isset( $_POST['job'] ) ? absint( $_POST['job'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
	}

	/**
	 * Checked task options from the request. The nonce is checked by the caller.
	 *
	 * @return array
	 */
	private static function request_job_options() {
		$options = SYIC_Jobs::sanitize( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security -- Every value is checked in sanitize().
		if ( is_wp_error( $options ) ) {
			wp_send_json_error( array( 'message' => $options->get_error_message() ) );
		}

		return $options;
	}

	/**
	 * AJAX: creates or changes a scheduled task.
	 */
	public static function ajax_job_save() {
		self::check_admin();

		$id    = self::request_job();
		$saved = SYIC_Jobs::save( self::request_job_options(), $id );
		if ( ! $saved ) {
			wp_send_json_error( array( 'message' => $id ? __( 'This task can no longer be changed.', 'sylar-image-converter' ) : __( 'The task could not be saved in the database.', 'sylar-image-converter' ) ) );
		}
		SYIC_Runner::schedule();

		wp_send_json_success( array( 'url' => self::url( 'schedule' ) . '#syic-tasks' ) );
	}

	/**
	 * AJAX: number of images for the options of a task.
	 */
	public static function ajax_job_count() {
		self::check_admin();

		$options = self::request_job_options();
		$found   = SYIC_Jobs::images( array_merge( $options, array( 'folders' => array() ) ) );
		$window  = SYIC_Jobs::window( $options, time() );
		$total   = $options['folders'] ? count( array_intersect( $found, $options['folders'] ) ) : count( $found );
		$text    = sprintf(
			/* translators: 1: number of images, 2: date and time. */
			__( 'Images to convert: %1$s. Start according to the schedule: %2$s.', 'sylar-image-converter' ),
			number_format_i18n( $total ),
			$window[0] <= time() ? __( 'now', 'sylar-image-converter' ) : SYIC_Page_Schedule::date( $window[0] )
		);

		wp_send_json_success(
			array(
				'text'    => html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ),
				'folders' => (object) array_count_values( $found ),
				'nonce'   => wp_create_nonce( self::NONCE ),
			)
		);
	}

	/**
	 * AJAX: an action for a scheduled task.
	 */
	public static function ajax_job_action() {
		self::check_admin();

		$task = isset( $_POST['task'] ) ? sanitize_key( $_POST['task'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! SYIC_Jobs::act( self::request_job(), $task ) ) {
			wp_send_json_error( array( 'message' => __( 'This is no longer possible: the state of the task has changed.', 'sylar-image-converter' ) ) );
		}

		$result = '';
		if ( in_array( $task, array( 'run', 'trial' ), true ) ) {
			$result = SYIC_Runner::start();
		} else {
			SYIC_Runner::schedule();
		}

		wp_send_json_success(
			array_merge(
				self::schedule_data(),
				array( 'message' => 'cron' === $result ? __( 'The site cannot start the work on its own, so it will begin with the next cron start.', 'sylar-image-converter' ) : '' )
			)
		);
	}

	/**
	 * AJAX: current state of the Schedule tab.
	 */
	public static function ajax_schedule() {
		self::check_admin();
		wp_send_json_success( self::schedule_data() );
	}

	/**
	 * AJAX: checks whether the site can start the next portion on its own.
	 */
	public static function ajax_cron_check() {
		self::check_admin();
		$result = SYIC_Runner::check();
		wp_send_json_success( array_merge( self::schedule_data(), array( 'result' => SYIC_Page_Schedule::check_result( $result ) ) ) );
	}

	/**
	 * Parts of the Schedule tab that change by themselves.
	 *
	 * @return array
	 */
	private static function schedule_data() {
		return array(
			'jobs'  => SYIC_Page_Schedule::jobs_html(),
			'cron'  => SYIC_Page_Schedule::cron_html(),
			'nonce' => wp_create_nonce( self::NONCE ),
		);
	}

	/**
	 * AJAX: clears the error log.
	 */
	public static function ajax_clear_log() {
		self::check_admin();
		delete_option( SYIC_Store::LOG );
		wp_send_json_success();
	}

	/**
	 * AJAX: background deletion of backups.
	 */
	public static function ajax_cleaner() {
		self::check_admin();

		// phpcs:disable WordPress.Security.NonceVerification -- Checked above.
		$op      = isset( $_POST['op'] ) ? sanitize_key( $_POST['op'] ) : '';
		$message = __( 'Saved', 'sylar-image-converter' );
		if ( 'save' === $op ) {
			SYIC_Cleaner::save( wp_unslash( $_POST ) );
		} elseif ( 'all' === $op || 'cancel' === $op ) {
			SYIC_Cleaner::delete_all( 'all' === $op, isset( $_POST['limit'] ) ? absint( $_POST['limit'] ) : 0 );
		} elseif ( 'now' === $op ) {
			$result  = SYIC_Cleaner::run( true );
			$message = $result
				/* translators: 1: number of backups, 2: size. */
				? sprintf( __( 'Deleted backups: %1$s · Freed: %2$s', 'sylar-image-converter' ), number_format_i18n( $result[0] ), size_format( $result[1], 1 ) )
				: __( 'The deletion is already running in another request. Please try again in a minute.', 'sylar-image-converter' );
		} else {
			wp_send_json_error( array( 'message' => __( 'Unknown action.', 'sylar-image-converter' ) ), 400 );
		}
		// phpcs:enable

		wp_send_json_success(
			array(
				'message' => $message,
				'html'    => SYIC_Page::cleaner_status(),
				'hint'    => SYIC_Page::cleaner_hint(),
				'all'     => (bool) SYIC_Cleaner::get()['all'],
				'stats'   => self::stats(),
			)
		);
	}

	/**
	 * AJAX: the archive of the backups.
	 */
	public static function ajax_archive() {
		self::check_admin();

		$op     = isset( $_POST['op'] ) ? sanitize_key( $_POST['op'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- Checked above.
		$result = null;
		if ( 'start' === $op ) {
			$result = SYIC_Archive::start();
		} elseif ( 'step' === $op ) {
			$result = SYIC_Archive::step();
		} elseif ( 'delete' === $op ) {
			SYIC_Archive::delete();
		} else {
			wp_send_json_error( array( 'message' => __( 'Unknown action.', 'sylar-image-converter' ) ), 400 );
		}
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		$state = SYIC_Archive::get();
		wp_send_json_success(
			array(
				'status' => $state['status'],
				'done'   => $state['done'],
				'total'  => $state['total'],
				'html'   => SYIC_Page::archive_status(),
			)
		);
	}

	/**
	 * Sends a finished part of the archive.
	 */
	public static function archive_download() {
		check_admin_referer( 'syic_archive' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'sylar-image-converter' ), '', array( 'response' => 403 ) );
		}

		SYIC_Archive::download( isset( $_GET['part'] ) ? absint( $_GET['part'] ) : 0 );
	}
}
