<?php
/**
 * Schedule tab: tasks, cron check, task form and journal.
 *
 * @package Sylar_Image_Converter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Schedule tab.
 */
class SYIC_Page_Schedule {

	/**
	 * Images per page of the journal.
	 */
	const PER_PAGE = 100;

	/**
	 * Outputs the tab.
	 */
	public static function render() {
		// phpcs:disable WordPress.Security.NonceVerification -- Only chooses what to show.
		$job  = isset( $_GET['job'] ) ? SYIC_Jobs::get( absint( $_GET['job'] ) ) : null;
		$edit = isset( $_GET['edit'] ) ? SYIC_Jobs::get( absint( $_GET['edit'] ) ) : null;
		// phpcs:enable

		if ( $job ) {
			self::journal( $job );
			return;
		}
		if ( $edit && in_array( $edit->status, array( 'waiting', 'paused' ), true ) ) {
			self::form( $edit );
			return;
		}
		?>
		<div data-schedule>
			<div class="syic-card">
				<h2><?php esc_html_e( 'Conversion on a schedule', 'sylar-image-converter' ); ?></h2>
				<p><?php esc_html_e( 'Tasks work in the background: you can close the browser and turn off your computer. When the working hours are over, the current image is finished, and the task continues next time until all its images are processed. Several tasks run one after another.', 'sylar-image-converter' ); ?></p>
				<p><a class="button" href="#syic-new-task"><?php esc_html_e( 'Add a task', 'sylar-image-converter' ); ?></a></p>
			</div>
			<p class="syic-message" data-schedule-message role="status"></p>
			<div id="syic-tasks" data-jobs><?php echo self::jobs_html(); // phpcs:ignore WordPress.Security.EscapeOutput -- Escaped inside. ?></div>

			<div class="syic-card">
				<div data-cron><?php echo self::cron_html(); // phpcs:ignore WordPress.Security.EscapeOutput -- Escaped inside. ?></div>
				<p class="syic-buttons"><button type="button" class="button" data-cron-check><?php esc_html_e( 'Check now', 'sylar-image-converter' ); ?></button></p>
				<div data-cron-result role="status"></div>
				<details class="syic-details">
					<summary><?php esc_html_e( 'How to set up the cron job of the hosting', 'sylar-image-converter' ); ?></summary>
					<p><?php esc_html_e( 'If your hosting already has a cron job that opens wp-cron.php, leave it as it is: the plugin uses it, and a second one is not needed. Otherwise, add one of these commands in the hosting panel. Every 5 minutes is best (*/5 * * * *), and every 30 minutes also works if the site can continue the work on its own.', 'sylar-image-converter' ); ?></p>
					<?php foreach ( SYIC_Cron::commands() as $command ) : ?>
					<p class="syic-command"><code><?php echo esc_html( $command ); ?></code> <button type="button" class="button button-small" data-copy><?php esc_html_e( 'Copy', 'sylar-image-converter' ); ?></button></p>
					<?php endforeach; ?>
					<p class="description"><?php esc_html_e( 'Start with the first command. The second one is for hosting without curl. The third one opens the site directly through the server address: it helps if Cloudflare or a firewall blocks the request.', 'sylar-image-converter' ); ?></p>
					<p class="description"><?php esc_html_e( 'Turn on DISABLE_WP_CRON only if this page advises it and the cron job of the hosting is already in the history above. Without a working cron job, it stops all scheduled WordPress events.', 'sylar-image-converter' ); ?></p>
				</details>
			</div>
		</div>
		<?php
		self::form( null );

		// Below the conversion: the background deletion of backups.
		SYIC_Page::cleaner_card();
	}

	/**
	 * Date and time in the site time zone.
	 *
	 * @param int $time Timestamp.
	 * @return string
	 */
	public static function date( $time ) {
		return (string) wp_date( 'd.m.Y H:i', $time );
	}

	/**
	 * List of tasks.
	 *
	 * @return string Escaped HTML.
	 */
	public static function jobs_html() {
		$jobs = SYIC_Jobs::all();

		ob_start();
		if ( ! $jobs ) {
			echo '<div class="syic-card"><p>' . esc_html__( 'There are no tasks yet.', 'sylar-image-converter' ) . '</p></div>';
		}
		$above = false;
		foreach ( $jobs as $job ) {
			self::job( $job, $above );
			$above = in_array( $job->status, array( 'waiting', 'paused' ), true );
		}

		return (string) ob_get_clean();
	}

	/**
	 * Outputs one task.
	 *
	 * @param object $job   Task.
	 * @param bool   $above Whether there is an unfinished task before this one.
	 */
	private static function job( $job, $above ) {
		$counts                = SYIC_Jobs::counts( 'job_id', $job->id );
		$open                  = in_array( $job->status, array( 'waiting', 'paused' ), true );
		list( $class, $state ) = self::job_state( $job );

		$buttons = array();
		if ( 'waiting' === $job->status ) {
			$buttons['pause'] = __( 'Pause', 'sylar-image-converter' );
		} elseif ( 'paused' === $job->status ) {
			$buttons['resume'] = __( 'Continue', 'sylar-image-converter' );
		}
		if ( $open && ! $job->boost ) {
			/* translators: %d: number of images. */
			$buttons['trial'] = sprintf( __( 'Try with %d images now', 'sylar-image-converter' ), SYIC_Jobs::TRIAL );
			$buttons['run']   = __( 'Start now', 'sylar-image-converter' );
		}
		if ( $counts['error'] && 'cancelled' !== $job->status ) {
			/* translators: %s: number of images. */
			$buttons['retry'] = sprintf( __( 'Retry failed images (%s)', 'sylar-image-converter' ), number_format_i18n( $counts['error'] ) );
		}
		if ( $open && $above ) {
			$buttons['up'] = __( 'Move up', 'sylar-image-converter' );
		}
		$last = $open ? array( 'cancel', __( 'Cancel the task', 'sylar-image-converter' ) ) : array( 'delete', __( 'Delete from the list', 'sylar-image-converter' ) );
		?>
		<div class="syic-card" data-job="<?php echo (int) $job->id; ?>">
			<h2><?php echo esc_html( SYIC_Jobs::name( $job ) . ': ' . SYIC_Jobs::title( $job ) ); ?></h2>
			<p><span class="syic-state <?php echo esc_attr( $class ); ?>"><?php echo esc_html( $state ); ?></span></p>
			<?php if ( '' !== $job->note ) : ?>
			<p class="syic-error"><?php echo esc_html( $job->note ); ?></p>
			<?php endif; ?>
			<?php if ( $job->prepared ) : ?>
			<progress value="<?php echo (int) $counts['done']; ?>" max="<?php echo (int) max( 1, $counts['all'] ); ?>"></progress>
			<p>
				<?php
				echo esc_html(
					str_replace(
						array( '%1$s', '%2$s', '%3$s' ),
						array( number_format_i18n( $counts['done'] ), number_format_i18n( $counts['all'] ), $counts['all'] ? (int) floor( $counts['done'] / $counts['all'] * 100 ) : 100 ),
						__( 'Processed: %1$s of %2$s (%3$s%)', 'sylar-image-converter' )
					)
				);
				?>
				<br><?php echo esc_html( SYIC_Jobs::summary( $counts ) ); ?>
				<?php if ( $open ) : ?>
				<br><?php echo esc_html( self::forecast( $job, $counts['waiting'] + $counts['working'] ) ); ?>
				<?php endif; ?>
			</p>
			<?php elseif ( $open ) : ?>
			<p class="description"><?php esc_html_e( 'The list of images will be made when the task starts, so that nothing is processed twice.', 'sylar-image-converter' ); ?></p>
			<?php endif; ?>
			<p class="description"><?php echo esc_html( self::details( $job ) ); ?></p>
			<p class="syic-buttons">
				<?php foreach ( $buttons as $action => $label ) : ?>
				<button type="button" class="button" data-job-action="<?php echo esc_attr( $action ); ?>"><?php echo esc_html( $label ); ?></button>
				<?php endforeach; ?>
				<?php if ( $open ) : ?>
				<a class="button" href="<?php echo esc_url( SYIC_Admin::url( 'schedule' ) . '&edit=' . $job->id ); ?>"><?php esc_html_e( 'Edit', 'sylar-image-converter' ); ?></a>
				<?php endif; ?>
				<a class="button" href="<?php echo esc_url( SYIC_Admin::url( 'schedule' ) . '&job=' . $job->id ); ?>"><?php esc_html_e( 'Journal', 'sylar-image-converter' ); ?></a>
				<?php
				$restorable = $counts['converted'] ? count( SYIC_Jobs::restorable( $job->id ) ) : 0;
				if ( $restorable ) :
					?>
				<a class="button" href="<?php echo esc_url( SYIC_Admin::url( 'backups' ) . '&job=' . $job->id ); ?>">
					<?php
					/* translators: %s: number of images. */
					echo esc_html( sprintf( __( 'Restore the originals (%s)', 'sylar-image-converter' ), number_format_i18n( $restorable ) ) );
					?>
				</a>
				<?php endif; ?>
				<button type="button" class="button button-link-delete" data-job-action="<?php echo esc_attr( $last[0] ); ?>"><?php echo esc_html( $last[1] ); ?></button>
			</p>
		</div>
		<?php
	}

	/**
	 * What a task is doing.
	 *
	 * @param object $job Task.
	 * @return string[] array( CSS class, text ).
	 */
	private static function job_state( $job ) {
		$now = time();
		if ( 'paused' === $job->status ) {
			return array( 'is-paused', __( 'Paused', 'sylar-image-converter' ) );
		}
		if ( 'done' === $job->status ) {
			/* translators: %s: date and time. */
			return array( 'is-done', sprintf( __( 'Finished: %s', 'sylar-image-converter' ), self::date( $job->finished ) ) );
		}
		if ( 'cancelled' === $job->status ) {
			/* translators: %s: date and time. */
			return array( '', sprintf( __( 'Cancelled: %s', 'sylar-image-converter' ), self::date( $job->finished ) ) );
		}

		$first = SYIC_Jobs::first( $now );
		if ( ! $first || $first->id !== $job->id ) {
			$window = SYIC_Jobs::window( $job->options, $now );
			if ( ! $first || $job->options['start'] > wp_date( 'Y-m-d', $now ) ) {
				/* translators: %s: date and time. */
				return array( '', sprintf( __( 'Waiting. Next start: %s', 'sylar-image-converter' ), self::date( $window[0] ) ) );
			}
			/* translators: %d: task number. */
			return array( '', sprintf( __( 'Waiting until task #%d is finished or paused', 'sylar-image-converter' ), $first->id ) );
		}

		$current = SYIC_Jobs::current( $now );
		if ( ! $current ) {
			$window = SYIC_Jobs::next_window( $job, $now );
			/* translators: %s: date and time. */
			return array( '', sprintf( __( 'Waiting. Next start: %s', 'sylar-image-converter' ), self::date( $window[0] ) ) );
		}
		if ( ! SYIC_Runner::busy() ) {
			return array( 'is-paused', __( 'It is time to work. Waiting for the next cron start or site visit', 'sylar-image-converter' ) );
		}

		$text = __( 'Working now', 'sylar-image-converter' );
		if ( $job->boost > 0 ) {
			/* translators: %d: number of images. */
			$text .= ' · ' . sprintf( __( 'trial, images left: %d', 'sylar-image-converter' ), $job->boost );
		} elseif ( $job->boost < 0 ) {
			$text .= ' · ' . __( 'started manually', 'sylar-image-converter' );
		} else {
			/* translators: %s: time. */
			$text .= ' · ' . sprintf( __( 'until %s', 'sylar-image-converter' ), wp_date( 'H:i', $current[1] ) );
		}
		if ( $job->resume_at > $now + 5 ) {
			/* translators: %s: time. */
			$text .= ' · ' . sprintf( __( 'server break until %s', 'sylar-image-converter' ), wp_date( 'H:i:s', $job->resume_at ) );
		}

		return array( 'is-working', $text );
	}

	/**
	 * Remaining images and time.
	 *
	 * @param object $job  Task.
	 * @param int    $left Number of images.
	 * @return string
	 */
	private static function forecast( $job, $left ) {
		/* translators: %s: number of images. */
		$text = sprintf( __( 'Images left: %s', 'sylar-image-converter' ), number_format_i18n( $left ) );
		if ( $job->timed < 3 || ! $left ) {
			return $text;
		}

		$seconds = $job->seconds / $job->timed * $left;
		$minutes = max( 1, (int) round( $seconds / 60 ) );
		$text   .= ' · ' . ( $minutes < 60
			? str_replace( '%1$s', (string) $minutes, __( 'about %1$s min left', 'sylar-image-converter' ) )
			: str_replace( array( '%1$s', '%2$s' ), array( (string) floor( $minutes / 60 ), (string) ( $minutes % 60 ) ), __( 'about %1$s h %2$s min left', 'sylar-image-converter' ) ) );

		// Without the chain, the work depends on how often cron runs, so this cannot be calculated reliably.
		if ( '' !== SYIC_Runner::state()['method'] ) {
			$window = SYIC_Jobs::window( $job->options, time() );
			$nights = ceil( $seconds / ( $window[1] - $window[0] ) );
			$nights = $job->options['limit'] ? max( $nights, ceil( $left / $job->options['limit'] ) ) : $nights;
			/* translators: %s: number. */
			$text .= ' · ' . sprintf( __( 'working periods (for example, nights): about %s', 'sylar-image-converter' ), number_format_i18n( $nights ) );
		}

		return $text;
	}

	/**
	 * Options of a task as one line of text.
	 *
	 * @param object $job Task.
	 * @return string
	 */
	private static function details( $job ) {
		$options = $job->options;
		$sources = array_map( 'strtoupper', $options['sources'] );
		$parts   = array(
			/* translators: 1: date, 2: start time, 3: end time. */
			$options['from'] === $options['to'] ? sprintf( __( 'From %1$s, around the clock from %2$s', 'sylar-image-converter' ), wp_date( 'd.m.Y', strtotime( $options['start'] . ' 12:00 UTC' ), new DateTimeZone( 'UTC' ) ), $options['from'] ) : sprintf( __( 'From %1$s, every day %2$s–%3$s', 'sylar-image-converter' ), wp_date( 'd.m.Y', strtotime( $options['start'] . ' 12:00 UTC' ), new DateTimeZone( 'UTC' ) ), $options['from'], $options['to'] ),
			implode( ', ', $sources ) . ' → ' . SYIC_Settings::FORMATS[ $options['format'] ],
			/* translators: %d: quality. */
			sprintf( __( 'quality %d', 'sylar-image-converter' ), $options['quality'] ),
			/* translators: %d: number of pixels. */
			$options['max_edge'] ? sprintf( __( 'up to %d px', 'sylar-image-converter' ), $options['max_edge'] ) : __( 'size is not limited', 'sylar-image-converter' ),
		);
		if ( $options['limit'] ) {
			/* translators: %s: number of images. */
			$parts[] = sprintf( __( 'up to %s images at a time', 'sylar-image-converter' ), number_format_i18n( $options['limit'] ) );
		}
		if ( $options['batch_size'] && $options['batch_pause'] ) {
			/* translators: 1: number of images, 2: seconds. */
			$parts[] = sprintf( __( 'a break after every %1$d images: %2$d s', 'sylar-image-converter' ), $options['batch_size'], $options['batch_pause'] );
		}
		if ( $options['image_delay'] ) {
			/* translators: %d: seconds. */
			$parts[] = sprintf( __( 'a delay after each image: %d s', 'sylar-image-converter' ), $options['image_delay'] );
		}
		if ( '' !== $options['email'] ) {
			$parts[] = $options['email'];
		}

		return implode( ' · ', $parts );
	}

	/**
	 * Cron status and history.
	 *
	 * @return string Escaped HTML.
	 */
	public static function cron_html() {
		$report   = SYIC_Cron::report();
		$state    = SYIC_Runner::state();
		$minutes  = max( 1, (int) round( $report['gap'] / 60 ) );
		$disabled = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$last     = $report['last'] ? self::date( $report['last'] ) : '';
		$good     = 'good' === $report['status'];
		$chain    = '' !== $state['method'];
		$unsure   = in_array( $report['status'], array( 'one', 'waiting' ), true );

		$texts = array(
			/* translators: 1: minutes, 2: date and time. */
			'good'    => sprintf( __( 'The cron job of the hosting works: about every %1$d min. Last start: %2$s.', 'sylar-image-converter' ), $minutes, $last ),
			/* translators: %s: date and time. */
			'stopped' => sprintf( __( 'The cron job of the hosting has not started for a long time. Last start: %s.', 'sylar-image-converter' ), $last ),
			/* translators: %s: date and time. */
			'one'     => sprintf( __( 'The cron job of the hosting has started once: %s. The next start will show how often it runs.', 'sylar-image-converter' ), $last ),
			/* translators: %s: date and time. */
			'waiting' => sprintf( __( 'Waiting for the first start by the hosting. The observation began at %s. With a cron job every 30 minutes, come back in about half an hour.', 'sylar-image-converter' ), self::date( $report['since'] ) ),
			/* translators: %s: date and time. */
			'none'    => sprintf( __( 'No starts by the hosting in the last 24 hours. The observation began at %s.', 'sylar-image-converter' ), self::date( $report['since'] ) ),
		);

		if ( $good && $chain ) {
			$advice = __( 'Everything is ready: tasks will work on schedule even if nobody visits the site.', 'sylar-image-converter' );
			if ( $minutes > 10 ) {
				/* translators: %d: minutes. */
				$advice .= ' ' . sprintf( __( 'Because of the cron interval, the start, or the continuation after a failure, can be up to %d min late.', 'sylar-image-converter' ), $minutes );
			}
		} elseif ( $good && $state['checked'] ) {
			$advice = sprintf(
				/* translators: %d: minutes. */
				__( 'Tasks will work, but more slowly: the site cannot start the next portion on its own, so each cron start currently works for up to %d min. Set the cron job of the hosting to every 5 minutes, or ask the hosting provider to allow the site to send requests to itself.', 'sylar-image-converter' ),
				max( 1, (int) round( SYIC_Runner::limits()['solo'] / 60 ) )
			);
		} elseif ( ! $state['checked'] ) {
			$advice = __( 'Click “Check now” to find out whether the site can continue the work on its own.', 'sylar-image-converter' );
		} elseif ( $unsure ) {
			$advice = __( 'Leave the cron job of the hosting on and check the history after its next starts, preferably in the morning.', 'sylar-image-converter' );
		} elseif ( $disabled ) {
			$advice = __( 'Tasks will not start: WordPress cron is turned off by DISABLE_WP_CRON, and the cron job of the hosting does not work. Set it up as described below.', 'sylar-image-converter' );
		} else {
			$advice = __( 'Tasks will start only after site visits, so at night they may not start at all. Set up the cron job of the hosting as described below.', 'sylar-image-converter' );
		}

		ob_start();
		?>
		<h2><?php esc_html_e( 'Cron check', 'sylar-image-converter' ); ?></h2>
		<ul class="syic-checks">
			<?php
			self::check_line( $good ? 1 : ( $unsure ? 0 : -1 ), $texts[ $report['status'] ] );
			self::check_line(
				$chain ? 1 : ( $state['checked'] ? -1 : 0 ),
				$chain
					? __( 'The site can start the next portion on its own.', 'sylar-image-converter' )
					: ( $state['checked'] ? __( 'The site cannot start the next portion on its own.', 'sylar-image-converter' ) : __( 'It is not known yet whether the site can start the next portion on its own.', 'sylar-image-converter' ) )
			);
			if ( $report['overdue'] ) {
				/* translators: %s: number of tasks. */
				self::check_line( -1, sprintf( __( 'WordPress scheduled events that are more than an hour late: %s.', 'sylar-image-converter' ), number_format_i18n( $report['overdue'] ) ) );
			}
			self::check_line(
				$disabled && ! $good ? -1 : 0,
				$disabled
					? __( 'DISABLE_WP_CRON is on: site visits do not start cron.', 'sylar-image-converter' )
					: __( 'DISABLE_WP_CRON is off: WordPress also tries to start cron after site visits.', 'sylar-image-converter' )
			);
			if ( ! $disabled && $state['checked'] && 'cron' !== $state['method'] ) {
				self::check_line(
					-1,
					$good
						? __( 'On this server, WordPress cannot start cron after visits: the site cannot open wp-cron.php at its own address. Each failed attempt locks cron for a minute, so the cron job of the hosting can skip scheduled posts and other WordPress events. The tasks of this plugin still work. The cron job of the hosting works, so add this line to wp-config.php before “That\'s all, stop editing!”: define( \'DISABLE_WP_CRON\', true );', 'sylar-image-converter' )
						: __( 'On this server, WordPress cannot start cron after visits: the site cannot open wp-cron.php at its own address. First make sure that the cron job of the hosting works. This page will then show what else to change.', 'sylar-image-converter' )
				);
			}
			?>
		</ul>
		<p class="syic-advice<?php echo ( $good || $unsure ) && ( $chain || ! $state['checked'] ) ? '' : ' syic-advice-error'; ?>"><?php echo esc_html( $advice ); ?></p>

		<h3><?php esc_html_e( 'Cron starts in the last 24 hours', 'sylar-image-converter' ); ?></h3>
		<div class="syic-hours">
			<?php
			foreach ( $report['hours'] as $hour ) :
				/* translators: 1: time, 2: starts by the hosting, 3: starts after visits. */
				$title = sprintf( __( 'From %1$s: by the hosting %2$d, after visits %3$d', 'sylar-image-converter' ), wp_date( 'H:i', $hour[0] ), $hour[1], $hour[2] );
				?>
			<span class="<?php echo esc_attr( $hour[1] ? 'is-hosting' : ( $hour[2] ? 'is-visit' : '' ) ); ?>" title="<?php echo esc_attr( $title ); ?>">
				<b><?php echo (int) ( $hour[1] ? $hour[1] : $hour[2] ); ?></b>
				<small><?php echo esc_html( wp_date( 'H', $hour[0] ) ); ?></small>
			</span>
			<?php endforeach; ?>
		</div>
		<p class="description">
			<?php
			/* translators: 1: starts by the hosting, 2: starts after visits. */
			echo esc_html( sprintf( __( 'The bottom number is the hour, and the top number is how many times cron started. Green: by the hosting (%1$d in total). Grey: only after site visits, including this page (%2$d in total). To see whether cron works at night, open this page in the morning.', 'sylar-image-converter' ), $report['hosting'], $report['visits'] ) );
			?>
		</p>
		<?php

		return (string) ob_get_clean();
	}

	/**
	 * Outputs one line of the check.
	 *
	 * @param int    $status 1: good, 0: neutral, -1: problem.
	 * @param string $text   Text.
	 */
	private static function check_line( $status, $text ) {
		$icons = array(
			1  => array( 'syic-yes', '✔' ),
			0  => array( '', '•' ),
			-1 => array( 'syic-no', '✖' ),
		);
		echo '<li class="' . esc_attr( $icons[ $status ][0] ) . '"><span aria-hidden="true">' . esc_html( $icons[ $status ][1] ) . '</span> ' . esc_html( $text ) . '</li>';
	}

	/**
	 * Result of the chain check.
	 *
	 * @param string[] $result Address => error, empty if it works.
	 * @return string Escaped HTML.
	 */
	public static function check_result( $result ) {
		ob_start();
		echo '<p>' . ( in_array( '', $result, true )
			? esc_html__( 'The check is finished. One working address is enough: the plugin uses the first one and switches to another if it stops working.', 'sylar-image-converter' )
			: esc_html__( 'The check is finished. None of the addresses works. This can be caused by a site password, Cloudflare, a security plugin or the hosting firewall.', 'sylar-image-converter' ) ) . '</p><ul class="syic-checks">';
		foreach ( $result as $address => $error ) {
			self::check_line( '' === $error ? 1 : -1, $address . ( '' === $error ? '' : ': ' . $error ) );
		}
		echo '</ul><p>' . esc_html__( 'This button checks only how the site continues the work. Whether the cron job of the hosting works is shown by the history above.', 'sylar-image-converter' ) . '</p>';

		return (string) ob_get_clean();
	}

	/**
	 * Task form.
	 *
	 * @param object|null $job Task, or null for a new one.
	 */
	private static function form( $job ) {
		$options = $job ? $job->options : SYIC_Jobs::defaults();
		$engine  = SYIC_Settings::get( 'engine' );
		$days    = SYIC_Settings::backup_days();
		$zone    = wp_timezone_string();

		$groups = array();
		foreach ( SYIC_Queue::folders() as $folder ) {
			$groups[ SYIC_Queue::top( $folder ) ][] = $folder;
		}
		?>
		<form class="syic-card" id="syic-new-task" data-job-form data-edit="<?php echo $job ? (int) $job->id : 0; ?>">
			<h2>
				<?php
				/* translators: %d: task number. */
				echo $job ? esc_html( sprintf( __( 'Edit task #%d', 'sylar-image-converter' ), $job->id ) ) : esc_html__( 'New task', 'sylar-image-converter' );
				?>
			</h2>
			<?php if ( $job ) : ?>
			<p><?php esc_html_e( 'Everything that is already converted stays converted. For the other images, the list is made again with the new options. Images that were skipped or failed are tried again if they match them.', 'sylar-image-converter' ); ?></p>
			<?php endif; ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'What to convert', 'sylar-image-converter' ); ?></th>
					<td>
						<fieldset>
							<p><label><input type="radio" name="scope" value="all" <?php checked( ! $options['folders'] ); ?>> <?php esc_html_e( 'All images, including those without a folder', 'sylar-image-converter' ); ?></label></p>
							<p><label><input type="radio" name="scope" value="folders" <?php checked( (bool) $options['folders'] ); ?>> <?php esc_html_e( 'Only the selected folders', 'sylar-image-converter' ); ?></label></p>
						</fieldset>
						<div class="syic-tree" data-tree <?php echo $options['folders'] ? '' : 'hidden'; ?>>
							<?php foreach ( $groups as $top => $folders ) : ?>
							<div class="syic-tree-row" data-tree-group>
								<?php if ( array( (string) $top ) === $folders ) : ?>
									<?php self::folder_box( (string) $top, SYIC_Page::folder_label( (string) $top ), $options['folders'], true ); ?>
								<?php else : ?>
								<label class="syic-tree-top"><input type="checkbox" data-tree-all> <strong><?php echo esc_html( $top ); ?></strong> <span data-tree-sum></span></label>
								<span class="syic-tree-list">
									<?php
									foreach ( array_reverse( $folders ) as $folder ) {
										self::folder_box( $folder, $folder === (string) $top ? '/' : substr( $folder, strlen( (string) $top ) + 1 ), $options['folders'] );
									}
									?>
								</span>
								<?php endif; ?>
							</div>
							<?php endforeach; ?>
							<p class="description"><?php esc_html_e( 'In brackets: how many images are waiting for conversion with the options of this task. “No folder” means images that are directly in the uploads folder.', 'sylar-image-converter' ); ?></p>
						</div>
						<p class="syic-advice" data-job-count role="status"></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="syic-job-format"><?php esc_html_e( 'Convert to', 'sylar-image-converter' ); ?></label></th>
					<td class="syic-fields">
						<select id="syic-job-format" name="format">
							<?php foreach ( SYIC_Settings::FORMATS as $format => $label ) : ?>
							<option value="<?php echo esc_attr( $format ); ?>" data-quality="<?php echo (int) SYIC_Settings::get( 'quality_' . $format ); ?>" <?php selected( $options['format'], $format ); ?> <?php disabled( ! SYIC_Encoder::supports( $format, $engine ) ); ?>>
								<?php echo esc_html( SYIC_Encoder::supports( $format, $engine ) ? $label : $label . ' — ' . __( 'not supported by the server', 'sylar-image-converter' ) ); ?>
							</option>
							<?php endforeach; ?>
						</select>
						<label><?php esc_html_e( 'Quality', 'sylar-image-converter' ); ?> <input type="number" class="small-text" name="quality" min="1" max="100" required value="<?php echo (int) $options['quality']; ?>"></label>
						<label><?php esc_html_e( 'Longest side, px (0 = no limit)', 'sylar-image-converter' ); ?> <input type="number" class="small-text" name="max_edge" min="0" max="10000" required value="<?php echo (int) $options['max_edge']; ?>"></label>
						<p class="description"><?php esc_html_e( 'These values are saved in the task. Later changes in the Settings tab do not affect them.', 'sylar-image-converter' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Source formats', 'sylar-image-converter' ); ?></th>
					<td class="syic-fields">
						<fieldset>
							<?php
							foreach ( SYIC_Settings::SOURCES as $key => $mime ) :
								$works = array();
								foreach ( array_keys( SYIC_Settings::FORMATS ) as $format ) {
									if ( SYIC_Encoder::supports( $format, $engine, $mime ) ) {
										$works[] = $format;
									}
								}
								?>
							<label>
								<input type="checkbox" name="sources" value="<?php echo esc_attr( $key ); ?>" data-formats="<?php echo esc_attr( implode( ' ', $works ) ); ?>" <?php checked( in_array( $key, $options['sources'], true ) ); ?>>
								<?php echo esc_html( isset( SYIC_Settings::FORMATS[ $key ] ) ? SYIC_Settings::FORMATS[ $key ] : strtoupper( $key ) ); ?>
								<span data-recompress hidden><?php esc_html_e( '(recompression)', 'sylar-image-converter' ); ?></span>
							</label>
							<?php endforeach; ?>
						</fieldset>
						<p class="description"><?php esc_html_e( 'Recompression follows the limit from the Settings tab and is done only once per image.', 'sylar-image-converter' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'When to work', 'sylar-image-converter' ); ?></th>
					<td>
						<p class="syic-load">
							<label><?php esc_html_e( 'Start date', 'sylar-image-converter' ); ?> <input type="date" name="start" required value="<?php echo esc_attr( $options['start'] ); ?>"></label>
							<label><?php esc_html_e( 'From', 'sylar-image-converter' ); ?> <input type="time" name="from" required value="<?php echo esc_attr( $options['from'] ); ?>"></label>
							<label><?php esc_html_e( 'To', 'sylar-image-converter' ); ?> <input type="time" name="to" required value="<?php echo esc_attr( $options['to'] ); ?>"></label>
							<label><?php esc_html_e( 'Maximum images at a time (0 = no limit)', 'sylar-image-converter' ); ?> <input type="number" name="limit" min="0" max="100000" required value="<?php echo (int) $options['limit']; ?>"></label>
						</p>
						<p class="description">
							<?php
							/* translators: 1: date and time, 2: time zone. */
							echo esc_html( sprintf( __( 'Site time now: %1$s (%2$s). The task works every day during these hours until it is finished. The hours can pass midnight, for example 23:00–06:00. The same time in both fields means around the clock. The limit applies to one working period, for example one night.', 'sylar-image-converter' ), self::date( time() ), $zone ) );
							?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Server breaks', 'sylar-image-converter' ); ?></th>
					<td>
						<p class="syic-load">
							<?php foreach ( SYIC_Page::load_fields() as $key => $label ) : ?>
							<label><?php echo esc_html( $label ); ?> <input type="number" name="<?php echo esc_attr( $key ); ?>" min="0" max="<?php echo (int) SYIC_Settings::LOAD[ $key ]; ?>" required value="<?php echo (int) $options[ $key ]; ?>"></label>
							<?php endforeach; ?>
						</p>
						<p class="description"><?php esc_html_e( 'Weak hosting: for example, 10 images, 120 s and 3 s. Regular hosting: 30, 60 and 1. Powerful server: 0, 0 and 0 (no breaks). If an image takes longer than 5 seconds, the plugin waits longer automatically.', 'sylar-image-converter' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="syic-job-email"><?php esc_html_e( 'Email the results (optional)', 'sylar-image-converter' ); ?></label></th>
					<td>
						<input type="email" class="regular-text" id="syic-job-email" name="email" value="<?php echo esc_attr( $options['email'] ); ?>" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>">
						<p class="description"><?php esc_html_e( 'After each working period, when the task is finished, and if it is paused because of a problem. Leave it empty if you do not need emails.', 'sylar-image-converter' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Originals after conversion', 'sylar-image-converter' ); ?></th>
					<td>
						<?php if ( $days ) : ?>
						<p>
							<?php
							/* translators: %d: number of days. */
							echo esc_html( sprintf( __( 'A backup of each original is kept for this number of days after its conversion: %d. Until then, it also takes up disk space. Check the result before the backups are deleted.', 'sylar-image-converter' ), $days ) );
							?>
						</p>
						<?php else : ?>
						<p class="syic-error"><strong><?php esc_html_e( 'Originals are deleted right after conversion and cannot be restored.', 'sylar-image-converter' ); ?></strong></p>
						<?php endif; ?>
						<p class="description"><?php esc_html_e( 'The task always uses the current value from the Settings tab.', 'sylar-image-converter' ); ?> <a href="<?php echo esc_url( SYIC_Admin::url( 'settings' ) ); ?>"><?php esc_html_e( 'Change', 'sylar-image-converter' ); ?></a></p>
					</td>
				</tr>
			</table>
			<p class="syic-buttons">
				<button type="submit" class="button button-primary"><?php echo $job ? esc_html__( 'Save changes', 'sylar-image-converter' ) : esc_html__( 'Create the task', 'sylar-image-converter' ); ?></button>
				<?php if ( $job ) : ?>
				<a class="button" href="<?php echo esc_url( SYIC_Admin::url( 'schedule' ) ); ?>"><?php esc_html_e( 'Back', 'sylar-image-converter' ); ?></a>
				<?php endif; ?>
			</p>
			<p class="syic-message syic-error" data-form-message role="alert"></p>
		</form>
		<?php
	}

	/**
	 * Outputs a folder checkbox.
	 *
	 * @param string   $folder   Folder.
	 * @param string   $label    Label.
	 * @param string[] $selected Selected folders.
	 * @param bool     $top      Whether this is a top-level folder.
	 */
	private static function folder_box( $folder, $label, $selected, $top = false ) {
		printf(
			'<label%1$s><input type="checkbox" name="folders" value="%2$s"%3$s> %4$s <span data-folder-count></span></label>',
			$top ? ' class="syic-tree-top"' : '',
			esc_attr( $folder ),
			checked( in_array( $folder, $selected, true ), true, false ),
			$top ? '<strong>' . esc_html( $label ) . '</strong>' : esc_html( $label )
		);
	}

	/**
	 * Journal of one task.
	 *
	 * @param object $job Task.
	 */
	private static function journal( $job ) {
		// phpcs:disable WordPress.Security.NonceVerification -- Only chooses what to show.
		$status = isset( $_GET['result'] ) ? sanitize_key( $_GET['result'] ) : '';
		$page   = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable

		$base                 = SYIC_Admin::url( 'schedule' ) . '&job=' . $job->id;
		$counts               = SYIC_Jobs::counts( 'job_id', $job->id );
		$reasons              = SYIC_Jobs::reasons();
		$runs                 = SYIC_Jobs::runs( $job->id );
		list( $rows, $total ) = SYIC_Jobs::journal( $job->id, $status, $page, self::PER_PAGE );
		$filters              = array(
			''          => array( __( 'All', 'sylar-image-converter' ), $counts['done'] ),
			'converted' => array( __( 'Converted', 'sylar-image-converter' ), $counts['converted'] ),
			'skipped'   => array( __( 'Skipped', 'sylar-image-converter' ), $counts['skipped'] ),
			'error'     => array( __( 'Errors', 'sylar-image-converter' ), $counts['error'] ),
		);
		_prime_post_caches( array_map( 'intval', wp_list_pluck( $rows, 'attachment_id' ) ), false, false );
		?>
		<p><a href="<?php echo esc_url( SYIC_Admin::url( 'schedule' ) ); ?>">← <?php esc_html_e( 'All tasks', 'sylar-image-converter' ); ?></a></p>
		<div class="syic-card">
			<h2><?php echo esc_html( SYIC_Jobs::name( $job ) . ': ' . SYIC_Jobs::title( $job ) ); ?></h2>
			<p><?php echo esc_html( SYIC_Jobs::summary( $counts ) ); ?></p>
			<p class="description"><?php echo esc_html( self::details( $job ) ); ?></p>
			<p class="description">
				<?php
				/* translators: %d: number of days. */
				echo esc_html( sprintf( __( 'The journal is deleted automatically %d days after the task is finished or cancelled. Errors are also shown in the Error log tab.', 'sylar-image-converter' ), SYIC_Jobs::KEEP_DAYS ) );
				?>
			</p>
		</div>

		<div class="syic-card">
			<h2><?php esc_html_e( 'Working periods', 'sylar-image-converter' ); ?></h2>
			<?php if ( ! $runs ) : ?>
			<p><?php esc_html_e( 'The task has not worked yet.', 'sylar-image-converter' ); ?></p>
			<?php else : ?>
			<div class="syic-log">
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Time', 'sylar-image-converter' ); ?></th>
							<th><?php esc_html_e( 'Result', 'sylar-image-converter' ); ?></th>
							<th><?php esc_html_e( 'Why it ended', 'sylar-image-converter' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $runs as $run ) : ?>
						<tr>
							<td class="syic-nowrap">
								<?php echo esc_html( self::date( (int) $run->started ) . ' – ' . ( $run->ended ? wp_date( wp_date( 'Ymd', (int) $run->started ) === wp_date( 'Ymd', (int) $run->ended ) ? 'H:i' : 'd.m.Y H:i', (int) $run->ended ) : '…' ) ); ?>
								<?php if ( ! (int) $run->until_at ) : ?>
								<br><span class="description"><?php esc_html_e( 'started manually', 'sylar-image-converter' ); ?></span>
								<?php endif; ?>
							</td>
							<td><?php echo esc_html( SYIC_Jobs::summary( SYIC_Jobs::counts( 'run_id', (int) $run->id ) ) ); ?></td>
							<td><?php echo esc_html( isset( $reasons[ $run->reason ] ) ? $reasons[ $run->reason ] : '—' ); ?></td>
						</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<?php endif; ?>
		</div>

		<div class="syic-card">
			<h2><?php esc_html_e( 'Images', 'sylar-image-converter' ); ?></h2>
			<p class="syic-buttons">
				<?php foreach ( $filters as $key => $filter ) : ?>
				<a class="button<?php echo $key === $status ? ' button-primary' : ''; ?>" href="<?php echo esc_url( $base . ( $key ? '&result=' . $key : '' ) ); ?>"><?php echo esc_html( $filter[0] . ' (' . number_format_i18n( $filter[1] ) . ')' ); ?></a>
				<?php endforeach; ?>
			</p>
			<?php if ( ! $rows ) : ?>
			<p><?php esc_html_e( 'There is nothing here yet.', 'sylar-image-converter' ); ?></p>
			<?php else : ?>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Time', 'sylar-image-converter' ); ?></th>
						<th><?php esc_html_e( 'Image', 'sylar-image-converter' ); ?></th>
						<th><?php esc_html_e( 'Size with thumbnails', 'sylar-image-converter' ); ?></th>
						<th><?php esc_html_e( 'Result', 'sylar-image-converter' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php
					foreach ( $rows as $row ) :
						$id   = (int) $row->attachment_id;
						$link = (string) get_edit_post_link( $id );
						?>
					<tr>
						<td class="syic-nowrap"><?php echo esc_html( wp_date( 'd.m.Y H:i:s', (int) $row->finished ) ); ?></td>
						<td>
							<?php if ( $link ) : ?>
							<a href="<?php echo esc_url( $link ); ?>"><?php echo esc_html( html_entity_decode( get_the_title( $id ), ENT_QUOTES, 'UTF-8' ) ); ?></a>
							<?php endif; ?>
							#<?php echo (int) $id; ?>
						</td>
						<td class="syic-nowrap"><?php echo esc_html( (int) $row->old_bytes ? size_format( (int) $row->old_bytes, 1 ) . ' → ' . size_format( (int) $row->new_bytes, 1 ) : '—' ); ?></td>
						<td<?php echo 'error' === $row->status ? ' class="syic-error"' : ''; ?>><?php echo esc_html( $row->message ); ?></td>
					</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
				<?php
				SYIC_Page::pagination( $total, self::PER_PAGE, $page );
			endif;
			?>
		</div>
		<?php
	}
}
