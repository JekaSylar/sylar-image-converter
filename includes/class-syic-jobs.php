<?php
/**
 * Scheduled tasks: storage, working hours, progress and journal.
 *
 * Changes are small SQL queries on separate columns: the background worker and the admin page
 * can use the same task at the same time without overwriting each other's data.
 *
 * Task statuses: waiting, paused, done, cancelled.
 * Image statuses: waiting, working, converted, skipped, error.
 *
 * @package Sylar_Image_Converter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Scheduled tasks.
 */
class SYIC_Jobs {

	/**
	 * How long finished tasks and their journals are kept.
	 */
	const KEEP_DAYS = 30;

	/**
	 * A task is paused after this many interruptions in a row.
	 */
	const MAX_FAILURES = 5;

	/**
	 * An image that stops PHP this many times is skipped.
	 */
	const MAX_ATTEMPTS = 2;

	/**
	 * Number of images in a trial run.
	 */
	const TRIAL = 10;

	/**
	 * Creates the tables. The caller loads upgrade.php.
	 */
	public static function create_tables() {
		global $wpdb;

		$charset = $wpdb->get_charset_collate();
		dbDelta(
			'CREATE TABLE ' . self::table( 'jobs' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			position bigint(20) unsigned NOT NULL DEFAULT 0,
			status varchar(20) NOT NULL DEFAULT 'waiting',
			options longtext NOT NULL,
			note text NOT NULL,
			prepared tinyint(1) NOT NULL DEFAULT 0,
			boost int(11) NOT NULL DEFAULT 0,
			failures int(10) unsigned NOT NULL DEFAULT 0,
			since_break int(10) unsigned NOT NULL DEFAULT 0,
			resume_at bigint(20) unsigned NOT NULL DEFAULT 0,
			seconds bigint(20) unsigned NOT NULL DEFAULT 0,
			timed int(10) unsigned NOT NULL DEFAULT 0,
			created bigint(20) unsigned NOT NULL DEFAULT 0,
			finished bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY status (status)
			) {$charset};"
		);
		dbDelta(
			'CREATE TABLE ' . self::table( 'job_items' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			job_id bigint(20) unsigned NOT NULL,
			attachment_id bigint(20) unsigned NOT NULL,
			run_id bigint(20) unsigned NOT NULL DEFAULT 0,
			status varchar(20) NOT NULL DEFAULT 'waiting',
			attempts int(10) unsigned NOT NULL DEFAULT 0,
			finished bigint(20) unsigned NOT NULL DEFAULT 0,
			old_bytes bigint(20) unsigned NOT NULL DEFAULT 0,
			new_bytes bigint(20) unsigned NOT NULL DEFAULT 0,
			saved bigint(20) NOT NULL DEFAULT 0,
			message text NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY job_image (job_id,attachment_id),
			KEY job_status (job_id,status),
			KEY run_id (run_id)
			) {$charset};"
		);
		dbDelta(
			'CREATE TABLE ' . self::table( 'job_runs' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			job_id bigint(20) unsigned NOT NULL,
			until_at bigint(20) unsigned NOT NULL DEFAULT 0,
			started bigint(20) unsigned NOT NULL DEFAULT 0,
			seen bigint(20) unsigned NOT NULL DEFAULT 0,
			ended bigint(20) unsigned NOT NULL DEFAULT 0,
			reason varchar(20) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY job_id (job_id),
			KEY ended (ended)
			) {$charset};"
		);
	}

	/**
	 * Table name.
	 *
	 * @param string $name jobs, job_items or job_runs.
	 * @return string
	 */
	private static function table( $name ) {
		global $wpdb;

		return $wpdb->prefix . 'syic_' . $name;
	}

	// phpcs:disable WordPress.DB -- Own tables. Caching would hide changes made by another process.

	/**
	 * Default options of a new task. The format, quality and breaks come from the settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array_merge(
			array_intersect_key( SYIC_Settings::conversion(), array_flip( array( 'format', 'quality', 'max_edge' ) ) ),
			SYIC_Settings::load(),
			array(
				'sources' => array_keys( array_intersect( SYIC_Settings::SOURCES, SYIC_Settings::mimes() ) ),
				'folders' => array(), // Empty: all images.
				'start'   => wp_date( 'Y-m-d' ),
				'from'    => '01:00',
				'to'      => '06:00',
				'limit'   => 0,
				'email'   => '',
			)
		);
	}

	/**
	 * Checks the options from the form.
	 *
	 * @param array $input Raw unslashed values.
	 * @return array|WP_Error
	 */
	public static function sanitize( $input ) {
		$clean = self::defaults();
		$text  = static function ( $key ) use ( $input ) {
			return isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ? sanitize_text_field( (string) $input[ $key ] ) : '';
		};
		$items = static function ( $key ) use ( $input ) {
			return isset( $input[ $key ] ) && is_array( $input[ $key ] ) ? array_map( 'strval', array_filter( $input[ $key ], 'is_scalar' ) ) : array();
		};

		$clean['format']   = isset( SYIC_Settings::FORMATS[ $text( 'format' ) ] ) ? $text( 'format' ) : $clean['format'];
		$clean['quality']  = SYIC_Settings::quality( $text( 'quality' ) );
		$clean['max_edge'] = SYIC_Settings::max_edge( $text( 'max_edge' ) );
		$clean['sources']  = array_values( array_intersect( array_keys( SYIC_Settings::SOURCES ), $items( 'sources' ) ) );
		$clean['limit']    = min( 100000, absint( $text( 'limit' ) ) );
		foreach ( SYIC_Settings::LOAD as $key => $max ) {
			$clean[ $key ] = min( $max, absint( $text( $key ) ) );
		}

		if ( ! $clean['sources'] ) {
			return new WP_Error( 'syic_sources', __( 'Choose at least one source format.', 'sylar-image-converter' ) );
		}
		if ( ! SYIC_Encoder::supports( $clean['format'], SYIC_Settings::get( 'engine' ) ) ) {
			return new WP_Error( 'syic_format', __( 'This server cannot create the selected format.', 'sylar-image-converter' ) );
		}

		if ( 'folders' === $text( 'scope' ) ) {
			$clean['folders'] = array_values( array_intersect( SYIC_Queue::folders(), $items( 'folders' ) ) );
			if ( ! $clean['folders'] ) {
				return new WP_Error( 'syic_folders', __( 'Choose at least one folder.', 'sylar-image-converter' ) );
			}
		}

		$clean['start'] = $text( 'start' );
		if ( ! preg_match( '/^(\d{4})-(\d\d)-(\d\d)$/', $clean['start'], $date ) || ! checkdate( (int) $date[2], (int) $date[3], (int) $date[1] ) ) {
			return new WP_Error( 'syic_start', __( 'Enter a correct start date.', 'sylar-image-converter' ) );
		}
		foreach ( array( 'from', 'to' ) as $key ) {
			$clean[ $key ] = $text( $key );
			if ( ! preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/', $clean[ $key ] ) ) {
				return new WP_Error( 'syic_time', __( 'Enter correct working hours.', 'sylar-image-converter' ) );
			}
		}

		$clean['email'] = $text( 'email' );
		if ( '' !== $clean['email'] && ! is_email( $clean['email'] ) ) {
			return new WP_Error( 'syic_email', __( 'Enter a correct email address or leave the field empty.', 'sylar-image-converter' ) );
		}

		return $clean;
	}

	/**
	 * Creates a task or changes the options of an unfinished one.
	 *
	 * @param array $options Options from sanitize().
	 * @param int   $id      Task ID, or 0 for a new task.
	 * @return int Task ID, or 0 on failure.
	 */
	public static function save( $options, $id = 0 ) {
		global $wpdb;

		$json = wp_json_encode( $options );
		if ( $id ) {
			// The list of images is built again. Everything that is already processed stays in the journal.
			$changed = $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table( 'jobs' ) . " SET options = %s, prepared = 0, resume_at = 0, since_break = 0, seconds = 0, timed = 0 WHERE id = %d AND status IN ('waiting','paused')", $json, $id ) );
			$job     = self::get( $id );

			return false !== $changed && $job && $job->raw === $json ? $id : 0;
		}

		$added = $wpdb->insert(
			self::table( 'jobs' ),
			array(
				'options' => $json,
				'note'    => '',
				'created' => time(),
			)
		);
		if ( ! $added ) {
			return 0;
		}

		$id = (int) $wpdb->insert_id;
		self::update( $id, array( 'position' => $id ) );

		return $id;
	}

	/**
	 * Changes columns of a task.
	 *
	 * @param int   $id   Task ID.
	 * @param array $data Column => value.
	 */
	public static function update( $id, $data ) {
		global $wpdb;

		$wpdb->update( self::table( 'jobs' ), $data, array( 'id' => $id ) );
	}

	/**
	 * One task.
	 *
	 * @param int $id Task ID.
	 * @return object|null
	 */
	public static function get( $id ) {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table( 'jobs' ) . ' WHERE id = %d', $id ) );

		return $row ? self::parse( $row ) : null;
	}

	/**
	 * Tasks in the order of execution. Finished tasks come last, newest first.
	 *
	 * @param bool $active Only the tasks that can run. A task that was started manually comes first.
	 * @return object[]
	 */
	public static function all( $active = false ) {
		global $wpdb;

		$rest = $active ? "WHERE status = 'waiting' ORDER BY boost <> 0 DESC, position" : 'ORDER BY finished > 0, finished DESC, position';

		return array_map( array( __CLASS__, 'parse' ), (array) $wpdb->get_results( 'SELECT * FROM ' . self::table( 'jobs' ) . ' ' . $rest ) );
	}

	/**
	 * Converts a database row.
	 *
	 * @param object $row Row.
	 * @return object
	 */
	private static function parse( $row ) {
		$options      = json_decode( $row->options, true );
		$row->raw     = $row->options;
		$row->options = array_merge( self::defaults(), is_array( $options ) ? $options : array() );
		foreach ( array( 'id', 'position', 'prepared', 'boost', 'failures', 'since_break', 'resume_at', 'seconds', 'timed', 'created', 'finished' ) as $key ) {
			$row->$key = (int) $row->$key;
		}

		return $row;
	}

	/**
	 * Whether there are tasks that can run now or later.
	 *
	 * @return bool
	 */
	public static function has_active() {
		global $wpdb;

		return (bool) $wpdb->get_var( 'SELECT id FROM ' . self::table( 'jobs' ) . " WHERE status = 'waiting' LIMIT 1" );
	}

	/**
	 * The current working hours or, if it is not time yet, the next ones.
	 *
	 * The site time zone is used. The same start and end time means around the clock.
	 *
	 * @param array $options Task options.
	 * @param int   $now     Timestamp.
	 * @return int[] array( start, end ).
	 */
	public static function window( $options, $now ) {
		$zone  = wp_timezone();
		$first = new DateTimeImmutable( $options['start'] . ' 00:00', $zone );
		$day   = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( $zone )->setTime( 0, 0 )->modify( '-1 day' ); // The hours that began yesterday may not be over yet.
		$day   = $day < $first ? $first : $day;

		do {
			$last  = $options['to'] > $options['from'] ? $day : $day->modify( '+1 day' );
			$start = new DateTimeImmutable( $day->format( 'Y-m-d ' ) . $options['from'], $zone );
			$end   = new DateTimeImmutable( $last->format( 'Y-m-d ' ) . $options['to'], $zone );
			$day   = $day->modify( '+1 day' );
		} while ( $end->getTimestamp() <= $now || $end <= $start );

		return array( $start->getTimestamp(), $end->getTimestamp() );
	}

	/**
	 * When a task runs according to its schedule. If it can run now, the start is in the past.
	 *
	 * @param object $job Task.
	 * @param int    $now Timestamp.
	 * @return int[] array( start, end ).
	 */
	public static function next_window( $job, $now ) {
		$window = self::window( $job->options, $now );

		return $window[0] <= $now && self::limit_reached( $job, $window[1] ) ? self::window( $job->options, $window[1] ) : $window;
	}

	/**
	 * Whether the task has already processed its maximum number of images in these working hours.
	 *
	 * @param object $job   Task.
	 * @param int    $until End of the working hours.
	 * @return bool
	 */
	private static function limit_reached( $job, $until ) {
		global $wpdb;

		if ( ! $job->options['limit'] ) {
			return false;
		}

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table( 'job_items' ) . ' i INNER JOIN ' . self::table( 'job_runs' ) . " r ON r.id = i.run_id WHERE r.job_id = %d AND r.until_at = %d AND i.status IN ('converted','skipped','error')", $job->id, $until ) ) >= $job->options['limit'];
	}

	/**
	 * The task that the others are waiting for.
	 *
	 * Tasks run strictly one after another. A task that is paused, or whose start date
	 * has not come yet, does not hold up the others.
	 *
	 * @param int $now Timestamp.
	 * @return object|null
	 */
	public static function first( $now ) {
		$today = wp_date( 'Y-m-d', $now );
		foreach ( self::all( true ) as $job ) {
			$window = self::window( $job->options, $now );
			if ( $job->boost || $job->options['start'] <= $today || $window[0] <= $now ) {
				return $job;
			}
		}

		return null;
	}

	/**
	 * Which task must work at the given time.
	 *
	 * @param int $now Timestamp.
	 * @return array|null array( task, end of the working hours or 0 for a manual start ).
	 */
	public static function current( $now ) {
		$job = self::first( $now );
		if ( ! $job ) {
			return null;
		}
		if ( $job->boost ) {
			return array( $job, 0 );
		}

		$window = self::next_window( $job, $now );

		return $window[0] <= $now ? array( $job, $window[1] ) : null;
	}

	/**
	 * Images that match the options of a task.
	 *
	 * @param array $options Task options.
	 * @param int   $id      Check only this image.
	 * @return string[] ID => folder.
	 */
	public static function images( $options, $id = 0 ) {
		$found = SYIC_Queue::interrupted( $id );
		// This query comes last, so that the caller can see its error.
		$found = array_merge(
			$found,
			SYIC_Queue::find(
				array(
					'options' => SYIC_Settings::conversion( $options ),
					'mimes'   => array_values( array_intersect_key( SYIC_Settings::SOURCES, array_flip( $options['sources'] ) ) ),
					'id'      => $id,
				)
			)
		);
		$found = SYIC_Queue::folders_of( array_unique( $found ) );

		return $options['folders'] ? array_intersect( $found, $options['folders'] ) : $found;
	}

	/**
	 * Builds the list of images when the task starts. If this is interrupted, it is repeated.
	 *
	 * @param object $job Task.
	 * @return bool Whether the list was saved.
	 */
	public static function prepare( $job ) {
		global $wpdb;

		$table = self::table( 'job_items' );
		$wpdb->delete(
			$table,
			array(
				'job_id' => $job->id,
				'status' => 'waiting',
			)
		);

		foreach ( array_chunk( array_keys( self::images( $job->options ) ), 500 ) as $ids ) {
			$rows = array();
			foreach ( $ids as $id ) {
				$rows[] = $wpdb->prepare( "(%d, %d, 'waiting', '')", $job->id, $id );
			}
			// After a change of the options, the images that were skipped or failed are tried again.
			if ( false === $wpdb->query( "INSERT INTO {$table} (job_id, attachment_id, status, message) VALUES " . implode( ',', $rows ) . " ON DUPLICATE KEY UPDATE attempts = 0, status = IF(status = 'converted', status, 'waiting')" ) ) {
				return false;
			}
		}

		// If the options have been changed in the meantime, the list will be built again.
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table( 'jobs' ) . ' SET prepared = 1 WHERE id = %d AND options = %s', $job->id, $job->raw ) );

		return true;
	}

	/**
	 * The next image of a task.
	 *
	 * @param int $job_id Task ID.
	 * @return object|null
	 */
	public static function next_item( $job_id ) {
		global $wpdb;

		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table( 'job_items' ) . " WHERE job_id = %d AND status = 'waiting' ORDER BY id LIMIT 1", $job_id ) );
	}

	/**
	 * Images that are being processed, or were being processed when the server stopped PHP.
	 *
	 * @return object[]
	 */
	public static function working_items() {
		global $wpdb;

		return (array) $wpdb->get_results( 'SELECT * FROM ' . self::table( 'job_items' ) . " WHERE status = 'working'" );
	}

	/**
	 * Changes columns of an image.
	 *
	 * @param int   $id   Row ID.
	 * @param array $data Column => value.
	 */
	public static function update_item( $id, $data ) {
		global $wpdb;

		$wpdb->update( self::table( 'job_items' ), $data, array( 'id' => $id ) );
	}

	/**
	 * Saves the result of an image.
	 *
	 * @param object $job  Task.
	 * @param object $item Image.
	 * @param array  $data Columns of the image.
	 */
	public static function finish_item( $job, $item, $data ) {
		global $wpdb;

		self::update_item( $item->id, array_merge( $data, array( 'finished' => time() ) ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table( 'jobs' ) . ' SET failures = 0, boost = IF(boost > 0, boost - 1, boost) WHERE id = %d', $job->id ) );

		$after = 1 === $job->boost ? self::get( $job->id ) : null;
		if ( $after && 0 === $after->boost ) {
			self::close_runs( $job->id, 'trial' );
		}
	}

	/**
	 * Saves when the task can continue, and the time for the forecast.
	 *
	 * @param object $job     Task.
	 * @param float  $seconds Time spent on the image.
	 * @param int    $wait    Delay or break after it.
	 * @param bool   $break   Whether this is a break after a group of images.
	 */
	public static function wait( $job, $seconds, $wait, $break ) {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table( 'jobs' ) . ' SET resume_at = %d, since_break = IF(%d, 0, since_break + 1), seconds = seconds + %d, timed = timed + 1 WHERE id = %d', $wait ? time() + $wait : 0, $break ? 1 : 0, (int) round( $seconds + $wait ), $job->id ) );
	}

	/**
	 * Counts an interruption. After several in a row, the task is paused.
	 *
	 * @param object $item    Image.
	 * @param string $message What happened.
	 */
	public static function interrupted( $item, $message ) {
		global $wpdb;

		$failed = (int) $item->attempts >= self::MAX_ATTEMPTS;
		self::update_item(
			$item->id,
			array(
				'status'   => $failed ? 'error' : 'waiting',
				'message'  => $failed ? $message : '',
				'finished' => $failed ? time() : 0,
			)
		);
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table( 'jobs' ) . ' SET failures = failures + 1, resume_at = %d + failures * 15 WHERE id = %d', time(), $item->job_id ) );

		$job = self::get( (int) $item->job_id );
		if ( $job && 'waiting' === $job->status && $job->failures >= self::MAX_FAILURES ) {
			self::fail( $job->id, __( 'The server stopped the processing several times in a row.', 'sylar-image-converter' ) . ' ' . $message );
		}
	}

	/**
	 * Numbers of images by status.
	 *
	 * @param string $column job_id or run_id.
	 * @param int    $id     Task or run ID.
	 * @return int[] Status => number, and also done, all and saved (bytes).
	 */
	public static function counts( $column, $id ) {
		global $wpdb;

		$counts = array_fill_keys( array( 'waiting', 'working', 'converted', 'skipped', 'error', 'saved' ), 0 );
		$column = 'run_id' === $column ? 'run_id' : 'job_id';
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS images, SUM(saved) AS saved FROM ' . self::table( 'job_items' ) . " WHERE {$column} = %d GROUP BY status", $id ) ) as $row ) {
			$counts[ $row->status ] = (int) $row->images;
			$counts['saved']       += (int) $row->saved;
		}
		$counts['done'] = $counts['converted'] + $counts['skipped'] + $counts['error'];
		$counts['all']  = $counts['done'] + $counts['waiting'] + $counts['working'];

		return $counts;
	}

	/**
	 * Opens a run: one period of work, for example one night. If it already exists, it continues.
	 *
	 * @param int $job_id Task ID.
	 * @param int $until  End of the working hours, or 0 for a manual start.
	 * @return int Run ID.
	 */
	public static function open_run( $job_id, $until ) {
		global $wpdb;

		$table = self::table( 'job_runs' );
		$open  = $until ? '' : ' AND ended = 0';
		$id    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE job_id = %d AND until_at = %d{$open} ORDER BY id DESC LIMIT 1", $job_id, $until ) );
		if ( $id ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET seen = %d, ended = 0, reason = '' WHERE id = %d", time(), $id ) );
			return $id;
		}

		$wpdb->insert(
			$table,
			array(
				'job_id'   => $job_id,
				'until_at' => $until,
				'started'  => time(),
				'seen'     => time(),
			)
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Saves the time of the last activity.
	 *
	 * @param int $run_id Run ID.
	 */
	public static function touch_run( $run_id ) {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table( 'job_runs' ) . ' SET seen = %d WHERE id = %d', time(), $run_id ) );
	}

	/**
	 * Closes the open runs of a task and emails the summary.
	 *
	 * @param int    $job_id Task ID.
	 * @param string $reason Key from reasons().
	 * @param int    $until  Close only the run of these working hours. 0 for all.
	 */
	public static function close_runs( $job_id, $reason, $until = 0 ) {
		global $wpdb;

		$table = self::table( 'job_runs' );
		$where = $until ? $wpdb->prepare( ' AND until_at = %d', $until ) : '';
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE job_id = %d AND ended = 0{$where}", $job_id ) ) as $run ) {
			// Only one process can close the run and send the email. The run ended at its last activity.
			if ( ! $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET ended = GREATEST(seen, 1), reason = %s WHERE id = %d AND ended = 0", $reason, $run->id ) ) ) {
				continue;
			}

			$counts = self::counts( 'run_id', (int) $run->id );
			if ( in_array( $reason, array( 'done', 'failed' ), true ) || ( $counts['done'] && in_array( $reason, array( 'hours', 'limit' ), true ) ) ) {
				self::send_summary( $job_id, $counts, $reason );
			}
			if ( ! $counts['all'] ) {
				$wpdb->delete( $table, array( 'id' => $run->id ) );
			}
		}
	}

	/**
	 * Closes the runs whose working hours are over or whose limit is reached.
	 *
	 * @param int $now Timestamp.
	 */
	public static function close_finished_runs( $now ) {
		global $wpdb;

		foreach ( (array) $wpdb->get_results( 'SELECT job_id, until_at FROM ' . self::table( 'job_runs' ) . ' WHERE ended = 0 AND until_at > 0' ) as $run ) {
			$job   = self::get( (int) $run->job_id );
			$until = (int) $run->until_at;
			if ( $until <= $now ) {
				self::close_runs( (int) $run->job_id, 'hours', $until );
			} elseif ( $job && self::limit_reached( $job, $until ) ) {
				self::close_runs( $job->id, 'limit', $until );
			}
		}
	}

	/**
	 * Why a run ended.
	 *
	 * @return string[]
	 */
	public static function reasons() {
		return array(
			''          => __( 'In progress', 'sylar-image-converter' ),
			'hours'     => __( 'The working hours are over', 'sylar-image-converter' ),
			'limit'     => __( 'The image limit is reached', 'sylar-image-converter' ),
			'done'      => __( 'All images have been processed', 'sylar-image-converter' ),
			'paused'    => __( 'Paused manually', 'sylar-image-converter' ),
			'cancelled' => __( 'Cancelled', 'sylar-image-converter' ),
			'trial'     => __( 'The trial is finished', 'sylar-image-converter' ),
			'failed'    => __( 'Paused because of a problem', 'sylar-image-converter' ),
		);
	}

	/**
	 * Emails the summary of a run if an address is set.
	 *
	 * @param int    $job_id Task ID.
	 * @param int[]  $counts Numbers of the run.
	 * @param string $reason Why the run ended.
	 */
	private static function send_summary( $job_id, $counts, $reason ) {
		$job = self::get( $job_id );
		if ( ! $job || '' === $job->options['email'] ) {
			return;
		}

		$total  = self::counts( 'job_id', $job_id );
		$reason = self::reasons()[ $reason ];
		$lines  = array(
			self::name( $job ) . ': ' . self::title( $job ),
			$reason . ( '' !== $job->note ? ': ' . $job->note : '' ),
			'',
			self::summary( $counts ),
			/* translators: %s: number of images. */
			sprintf( __( 'Images left: %s', 'sylar-image-converter' ), number_format_i18n( $total['waiting'] + $total['working'] ) ),
			'',
			admin_url( 'options-general.php?page=sylar-image-converter&tab=schedule&job=' . $job_id ),
		);
		$subject = '[' . get_option( 'blogname' ) . '] ' . __( 'Image Converter', 'sylar-image-converter' ) . ': ' . $reason;
		wp_mail( $job->options['email'], html_entity_decode( $subject, ENT_QUOTES, 'UTF-8' ), html_entity_decode( implode( "\n", $lines ), ENT_QUOTES, 'UTF-8' ) );
	}

	/**
	 * Numbers as one line of text.
	 *
	 * @param int[] $counts Numbers from counts().
	 * @return string
	 */
	public static function summary( $counts ) {
		return sprintf(
			/* translators: 1: converted images, 2: skipped images, 3: errors, 4: saved size. */
			__( 'Converted: %1$s · Skipped: %2$s · Errors: %3$s · Saved: %4$s', 'sylar-image-converter' ),
			number_format_i18n( $counts['converted'] ),
			number_format_i18n( $counts['skipped'] ),
			number_format_i18n( $counts['error'] ),
			$counts['saved'] > 0 ? size_format( $counts['saved'], 1 ) : '0'
		);
	}

	/**
	 * Name of a task.
	 *
	 * @param object $job Task.
	 * @return string
	 */
	public static function name( $job ) {
		/* translators: %d: task number. */
		return sprintf( __( 'Task #%d', 'sylar-image-converter' ), $job->id );
	}

	/**
	 * What a task converts, for example "2025 (01, 02) · No folder → WebP".
	 *
	 * @param object $job Task.
	 * @return string
	 */
	public static function title( $job ) {
		$groups = array();
		foreach ( $job->options['folders'] as $folder ) {
			$top   = SYIC_Queue::top( $folder );
			$label = SYIC_Queue::ROOT === $top ? __( 'No folder', 'sylar-image-converter' ) : $top;

			$groups[ $label ][] = (string) substr( $folder, strlen( $top ) + 1 );
		}

		$parts = array();
		foreach ( $groups as $label => $subfolders ) {
			$subfolders = array_filter( $subfolders, 'strlen' );
			$parts[]    = $label . ( $subfolders ? ' (' . implode( ', ', array_reverse( $subfolders ) ) . ')' : '' );
		}

		return ( $parts ? implode( ' · ', $parts ) : __( 'All images', 'sylar-image-converter' ) ) . ' → ' . SYIC_Settings::FORMATS[ $job->options['format'] ];
	}

	/**
	 * Pauses a task because of a problem.
	 *
	 * @param int    $id   Task ID.
	 * @param string $note Reason.
	 */
	public static function fail( $id, $note ) {
		if ( self::stop( $id, 'paused', $note ) ) {
			self::close_runs( $id, 'failed' );
		}
	}

	/**
	 * Takes an unfinished task out of work.
	 *
	 * @param int    $id     Task ID.
	 * @param string $status paused or cancelled.
	 * @param string $note   Reason.
	 * @return bool Whether the task was changed.
	 */
	private static function stop( $id, $status, $note = '' ) {
		global $wpdb;

		return (bool) $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table( 'jobs' ) . " SET status = %s, note = %s, boost = 0, failures = 0, resume_at = 0, finished = %d WHERE id = %d AND status IN ('waiting','paused')", $status, $note, 'paused' === $status ? 0 : time(), $id ) );
	}

	/**
	 * Finishes a task when no images are left. If it was changed in the meantime, nothing happens.
	 *
	 * @param int $id Task ID.
	 */
	public static function finish( $id ) {
		global $wpdb;

		if ( $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table( 'jobs' ) . " SET status = 'done', note = '', boost = 0, resume_at = 0, finished = %d WHERE id = %d AND status = 'waiting' AND prepared = 1", time(), $id ) ) ) {
			self::close_runs( $id, 'done' );
		}
	}

	/**
	 * An action from the admin page.
	 *
	 * @param int    $id     Task ID.
	 * @param string $action pause, resume, run, trial, retry, up, cancel or delete.
	 * @return bool Whether the action was possible.
	 */
	public static function act( $id, $action ) {
		global $wpdb;

		$job = self::get( $id );
		if ( ! $job ) {
			return false;
		}
		$open = in_array( $job->status, array( 'waiting', 'paused' ), true );
		$jobs = self::table( 'jobs' );

		switch ( $action ) {
			case 'pause':
			case 'cancel':
				$status = 'pause' === $action ? 'paused' : 'cancelled';
				if ( ! self::stop( $id, $status ) ) {
					return false;
				}
				self::close_runs( $id, $status );
				return true;

			case 'resume':
			case 'run':
			case 'trial':
				$boost = 'run' === $action ? -1 : ( 'trial' === $action ? self::TRIAL : 0 );
				if ( $boost ) {
					// Only one task can be started manually at a time.
					foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$jobs} WHERE boost <> 0 AND id <> %d", $id ) ) as $other ) {
						self::update( (int) $other, array( 'boost' => 0 ) );
						self::close_runs( (int) $other, 'paused' );
					}
				}
				return $open && false !== $wpdb->query( $wpdb->prepare( "UPDATE {$jobs} SET status = 'waiting', note = '', failures = 0, resume_at = 0, boost = %d WHERE id = %d AND status IN ('waiting','paused')", $boost, $id ) );

			case 'retry':
				if ( 'cancelled' === $job->status ) {
					return false;
				}
				$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table( 'job_items' ) . " SET status = 'waiting', attempts = 0, message = '' WHERE job_id = %d AND status = 'error'", $id ) );
				$wpdb->query( $wpdb->prepare( "UPDATE {$jobs} SET status = 'waiting', note = '', failures = 0, resume_at = 0, finished = 0 WHERE id = %d AND status <> 'cancelled'", $id ) );
				return true;

			case 'up':
				$previous = $wpdb->get_row( $wpdb->prepare( "SELECT id, position FROM {$jobs} WHERE status IN ('waiting','paused') AND position < %d ORDER BY position DESC LIMIT 1", $job->position ) );
				if ( ! $open || ! $previous ) {
					return false;
				}
				self::update( $id, array( 'position' => (int) $previous->position ) );
				self::update( (int) $previous->id, array( 'position' => $job->position ) );
				return true;

			case 'delete':
				if ( $open ) {
					return false;
				}
				self::delete( $id );
				return true;
		}

		return false;
	}

	/**
	 * Deletes a task with its journal. Images do not change.
	 *
	 * @param int $id Task ID.
	 */
	private static function delete( $id ) {
		global $wpdb;

		$wpdb->delete( self::table( 'job_items' ), array( 'job_id' => $id ) );
		$wpdb->delete( self::table( 'job_runs' ), array( 'job_id' => $id ) );
		$wpdb->delete( self::table( 'jobs' ), array( 'id' => $id ) );
	}

	/**
	 * Images converted by a task that still have a backup, including interrupted restores.
	 *
	 * @param int $job_id Task ID.
	 * @return int[]
	 */
	public static function restorable( $job_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT i.attachment_id FROM ' . self::table( 'job_items' ) . " i INNER JOIN {$wpdb->postmeta} st ON st.post_id = i.attachment_id AND st.meta_key = %s WHERE i.job_id = %d AND i.status = 'converted' AND st.meta_value IN ('backup','restoring') ORDER BY st.meta_value = 'restoring' DESC, i.attachment_id DESC", SYIC_Store::STATE, $job_id ) ) );
	}

	/**
	 * Daily task: deletes old finished tasks.
	 */
	public static function purge() {
		global $wpdb;

		foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . self::table( 'jobs' ) . " WHERE status IN ('done','cancelled') AND finished < %d", time() - self::KEEP_DAYS * DAY_IN_SECONDS ) ) as $id ) {
			self::delete( (int) $id );
		}
	}

	/**
	 * Runs of a task, newest first.
	 *
	 * @param int $job_id Task ID.
	 * @param int $limit  Maximum number.
	 * @return object[]
	 */
	public static function runs( $job_id, $limit = 60 ) {
		global $wpdb;

		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table( 'job_runs' ) . ' WHERE job_id = %d ORDER BY id DESC LIMIT %d', $job_id, $limit ) );
	}

	/**
	 * Processed images of a task, newest first.
	 *
	 * @param int    $job_id Task ID.
	 * @param string $status converted, skipped or error. Empty for all of them.
	 * @param int    $page   Page number.
	 * @param int    $size   Images per page.
	 * @return array array( rows, total ).
	 */
	public static function journal( $job_id, $status, $page, $size ) {
		global $wpdb;

		$known  = array( 'converted', 'skipped', 'error' );
		$known  = in_array( $status, $known, true ) ? array( $status ) : $known;
		$where  = $wpdb->prepare( 'FROM ' . self::table( 'job_items' ) . ' WHERE job_id = %d', $job_id );
		$where .= " AND status IN ('" . implode( "','", $known ) . "')";

		return array(
			(array) $wpdb->get_results( "SELECT * {$where} ORDER BY finished DESC, id DESC" . $wpdb->prepare( ' LIMIT %d OFFSET %d', $size, ( $page - 1 ) * $size ) ),
			(int) $wpdb->get_var( "SELECT COUNT(*) {$where}" ),
		);
	}
	// phpcs:enable
}
