<?php
/**
 * Background deletion of backups.
 *
 * Expired backups are deleted in small portions, one portion per cron start, so that a weak
 * server never has to delete thousands of folders at once. The same applies when all backups
 * are deleted in the background.
 *
 * WordPress can skip its events when a failed request to itself has locked cron. Then the cron
 * job of the hosting starts wp-cron.php, but nothing runs. That is why each start of wp-cron.php
 * also checks whether the deletion is overdue, as the scheduled conversion does.
 *
 * @package Sylar_Image_Converter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Deletes backups in the background.
 */
class SYIC_Cleaner {

	const HOOK   = 'syic_clean_backups';
	const OPTION = 'syic_cleaner';

	/**
	 * Backups deleted under one database lock. Conversions wait for the lock, so it is short.
	 */
	const STEP = 20;

	/**
	 * Longest work in one start, in seconds.
	 */
	const BUDGET = 20;

	/**
	 * Pause between two starts while there is work, in seconds.
	 */
	const GAP = 5 * MINUTE_IN_SECONDS;

	/**
	 * Allowed number of backups per start.
	 */
	const PORTION = array( 10, 2000 );

	/**
	 * Whether this request has already started the deletion.
	 *
	 * @var bool
	 */
	private static $ran = false;

	/**
	 * Registers hooks.
	 */
	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'cron' ) );
		add_action( 'shutdown', array( __CLASS__, 'fallback' ) );
	}

	/**
	 * Settings and state.
	 *
	 * @return array {
	 *     @type string $from    Start of the working hours (HH:MM). The same value as $to means around the clock.
	 *     @type string $to      End of the working hours (HH:MM).
	 *     @type int    $portion Backups per start.
	 *     @type int    $all     The last backup meta ID to delete when all backups are deleted, or 0.
 *     @type int    $left    How many backups are still to be deleted when only some are deleted (oldest first), or 0 for all.
	 *     @type int[]  $skip    Backups that could not be deleted while all backups are deleted.
	 *     @type int    $last    Time of the last start.
	 *     @type int    $deleted Backups deleted by the last start.
	 *     @type int    $freed   Bytes freed by the last start.
	 *     @type string $note    Why the last start stopped early: busy, time, or empty.
	 * }
	 */
	public static function get() {
		wp_cache_delete( self::OPTION, 'options' ); // Two requests can change it at the same time.
		$saved = get_option( self::OPTION );

		return wp_parse_args(
			is_array( $saved ) ? $saved : array(),
			array(
				'from'    => '00:00',
				'to'      => '00:00',
				'portion' => 300,
				'all'     => 0,
				'left'    => 0,
				'skip'    => array(),
				'last'    => 0,
				'deleted' => 0,
				'freed'   => 0,
				'note'    => '',
			)
		);
	}

	/**
	 * Saves a part of the settings and state.
	 *
	 * @param array $data Values.
	 */
	private static function set( $data ) {
		update_option( self::OPTION, array_merge( self::get(), $data ), false );
	}

	/**
	 * Saves the settings form.
	 *
	 * @param array $input Raw values.
	 */
	public static function save( $input ) {
		$time = static function ( $key ) use ( $input ) {
			return isset( $input[ $key ] ) && preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', (string) $input[ $key ] ) ? (string) $input[ $key ] : '00:00';
		};

		self::set(
			array(
				'from'    => $time( 'from' ),
				'to'      => $time( 'to' ),
				'portion' => isset( $input['portion'] ) ? max( self::PORTION[0], min( self::PORTION[1], absint( $input['portion'] ) ) ) : 300,
			)
		);
		self::schedule( true );
	}

	/**
	 * Starts or stops the deletion of all backups, or of the given number of the oldest ones.
	 *
	 * @param bool $on    Whether to delete them.
	 * @param int  $limit How many backups to delete, oldest first; 0 for all.
	 */
	public static function delete_all( $on, $limit = 0 ) {
		global $wpdb;

		// Backups made after this moment get new rows, so they are kept.
		$last = $on ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(meta_id) FROM {$wpdb->postmeta} WHERE meta_key = %s", SYIC_Store::UNTIL ) ) : 0; // phpcs:ignore WordPress.DB
		self::set(
			array(
				'all'  => $last,
				'left' => $on ? max( 0, (int) $limit ) : 0,
				'skip' => array(),
			)
		);
		self::schedule( true );
	}

	/**
	 * The current or next working hours.
	 *
	 * @param int $now Timestamp.
	 * @return int When the deletion may start: $now if it may start now.
	 */
	public static function allowed_from( $now ) {
		$settings = self::get();
		if ( $settings['from'] === $settings['to'] ) {
			return $now;
		}

		$local = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( wp_timezone() );
		$from  = self::minutes( $settings['from'] );
		$to    = self::minutes( $settings['to'] );
		$time  = (int) $local->format( 'G' ) * 60 + (int) $local->format( 'i' );
		if ( $from < $to ? $time >= $from && $time < $to : $time >= $from || $time < $to ) {
			return $now;
		}

		$start = $local->setTime( intdiv( $from, 60 ), $from % 60 );

		return $start->getTimestamp() > $now ? $start->getTimestamp() : $start->modify( '+1 day' )->getTimestamp();
	}

	/**
	 * Minutes after midnight.
	 *
	 * @param string $time HH:MM.
	 * @return int
	 */
	private static function minutes( $time ) {
		list( $hours, $minutes ) = array_map( 'intval', explode( ':', $time ) ) + array( 0, 0 );

		return $hours * 60 + $minutes;
	}

	/**
	 * SQL condition for the backups that must be deleted now.
	 *
	 * @param array $settings Settings.
	 * @param int[] $skip     Attachment IDs to leave out.
	 * @return string
	 */
	private static function due_sql( $settings, $skip = array() ) {
		global $wpdb;

		$where = $wpdb->prepare( 'meta_key = %s AND (CAST(meta_value AS UNSIGNED) <= %d', SYIC_Store::UNTIL, time() );
		if ( $settings['all'] ) {
			$skip   = array_merge( $skip, array_map( 'intval', (array) $settings['skip'] ) );
			$where .= $wpdb->prepare( ' OR meta_id <= %d', $settings['all'] );
		}
		$where .= ')';
		if ( $skip ) {
			$where .= ' AND post_id NOT IN (' . implode( ',', array_map( 'intval', array_unique( $skip ) ) ) . ')';
		}

		return $where;
	}

	/**
	 * Number of backups that must be deleted now.
	 *
	 * @return int
	 */
	public static function due() {
		global $wpdb;

		$settings = self::get();
		$due      = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE " . self::due_sql( $settings ) ); // phpcs:ignore WordPress.DB

		return $settings['all'] && $settings['left'] ? min( $due, (int) $settings['left'] ) : $due;
	}

	/**
	 * Number of backups on the server.
	 *
	 * @return int
	 */
	public static function total() {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s", SYIC_Store::UNTIL ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * When the next backup expires.
	 *
	 * @return int Timestamp, or 0 if there are no backups.
	 */
	private static function next_expiry() {
		global $wpdb;

		// phpcs:ignore WordPress.DB
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT MIN(CAST(meta_value AS UNSIGNED)) FROM {$wpdb->postmeta} WHERE meta_key = %s", SYIC_Store::UNTIL ) );
	}

	/**
	 * Plans the next start: soon if there is work, otherwise when the next backup expires.
	 *
	 * @param bool $exact Move the event even if it is planned earlier.
	 */
	public static function schedule( $exact = false ) {
		$now      = time();
		$settings = self::get();
		$next     = self::next_expiry(); // Usually the only query: most of the time there are no backups.
		if ( $next && ( $next <= $now || ( $settings['all'] && self::due() ) ) ) {
			$next = max( $now, $settings['last'] + self::GAP );
		}
		$next = $next ? self::allowed_from( max( $next, $now ) ) : 0;

		$planned = wp_next_scheduled( self::HOOK );
		if ( ! $next ) {
			if ( $planned ) {
				wp_clear_scheduled_hook( self::HOOK );
			}
			return;
		}
		// An earlier event is harmless: it checks everything again.
		if ( $planned && ( $exact ? abs( $planned - $next ) < MINUTE_IN_SECONDS : $planned <= $next + MINUTE_IN_SECONDS ) ) {
			return;
		}

		wp_clear_scheduled_hook( self::HOOK );
		wp_schedule_single_event( $next, self::HOOK );
	}

	/**
	 * Called after a conversion that keeps a backup.
	 *
	 * @param int $until When the backup expires.
	 */
	public static function expect( $until ) {
		$planned = wp_next_scheduled( self::HOOK );
		if ( ! $planned || $planned > $until + MINUTE_IN_SECONDS ) {
			self::schedule();
		}
	}

	/**
	 * Daily check: restores the event if it was lost.
	 */
	public static function check() {
		self::schedule();
	}

	/**
	 * WP-Cron event.
	 */
	public static function cron() {
		self::run();
	}

	/**
	 * Starts the deletion in wp-cron.php if WordPress did not run the overdue event.
	 */
	public static function fallback() {
		// phpcs:ignore WordPress.Security.NonceVerification
		if ( self::$ran || ! wp_doing_cron() || isset( $_GET[ SYIC_Runner::PARAM ] ) ) {
			return;
		}

		$planned = wp_next_scheduled( self::HOOK );
		if ( $planned && $planned <= time() - MINUTE_IN_SECONDS ) {
			self::run();
		}
	}

	/**
	 * Seconds that this request can still work.
	 *
	 * @return float
	 */
	private static function budget() {
		$limit = (int) ini_get( 'max_execution_time' );
		$start = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime( true );

		return $limit > 0 ? min( self::BUDGET, $limit - ( microtime( true ) - $start ) - 10 ) : self::BUDGET;
	}

	/**
	 * Handles the deadline of an image whose backup is not in the usual state.
	 *
	 * @param int    $id    Attachment ID.
	 * @param string $state State of the image.
	 */
	private static function tidy( $id, $state ) {
		if ( in_array( $state, array( 'final', '' ), true ) ) {
			// Left by an interrupted deletion: this backup can no longer be restored anyway.
			SYIC_Store::remove_folder( 'backup', $id );
			delete_post_meta( $id, SYIC_Store::UNTIL );
		} else {
			// A conversion or a restore is not finished yet. It decides what happens to the backup.
			update_post_meta( $id, SYIC_Store::UNTIL, time() + DAY_IN_SECONDS );
		}
	}

	/**
	 * Deletes one portion of backups.
	 *
	 * @param bool $now_anyway Start outside the working hours (the button on the plugin page).
	 * @return array|null array( deleted, freed, note ), or null if it did not start.
	 */
	public static function run( $now_anyway = false ) {
		global $wpdb;

		if ( self::$ran ) {
			return null;
		}
		self::$ran = true;

		$now = time();
		if ( ! $now_anyway && self::allowed_from( $now ) > $now ) {
			self::schedule( true );
			return null;
		}

		// Only one deletion at a time. MySQL releases the lock if PHP stops.
		$lock = 'syic_clean_' . md5( DB_NAME . $wpdb->prefix );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
			return null;
		}

		$settings = self::get();
		$budget   = self::budget();
		$started  = microtime( true );
		$deleted  = 0;
		$freed    = 0;
		$note     = '';
		$busy     = false;
		$seen     = array(); // Backups that cannot be deleted now must not stop the others.
		$limited  = $settings['all'] && $settings['left'] > 0;
		$portion  = $limited ? min( (int) $settings['portion'], (int) $settings['left'] ) : (int) $settings['portion'];

		while ( $deleted < $portion ) {
			if ( microtime( true ) - $started >= $budget ) {
				$note = 'time';
				break;
			}

			// phpcs:ignore WordPress.DB
			$ids = array_map( 'intval', $wpdb->get_col( "SELECT post_id FROM {$wpdb->postmeta} WHERE " . self::due_sql( $settings, $seen ) . ' ORDER BY CAST(meta_value AS UNSIGNED), meta_id LIMIT ' . (int) min( self::STEP, $portion - $deleted ) ) );
			if ( ! $ids ) {
				break;
			}

			// A conversion holds the lock while it processes one image. Wait for it while time allows.
			$result = SYIC_Store::delete_backups( $ids, 5 );
			if ( is_wp_error( $result ) ) {
				$busy = true;
				continue;
			}

			$busy     = false;
			$deleted += $result['deleted'];
			$freed   += $result['freed'];
			foreach ( array_keys( $result['failed'] ) as $id ) {
				$seen[] = $id;
				if ( $settings['all'] ) {
					$settings['skip'][] = $id;
				}
				// Expired backups are tried again a day later.
				update_post_meta( $id, SYIC_Store::UNTIL, max( time() + DAY_IN_SECONDS, (int) get_post_meta( $id, SYIC_Store::UNTIL, true ) ) );
			}
			foreach ( $result['ignored'] as $id => $state ) {
				$seen[] = $id;
				self::tidy( $id, $state );
			}
		}
		if ( 'time' === $note && $busy ) {
			$note = 'busy';
		}

		$state = array(
			'last'    => time(),
			'deleted' => $deleted,
			'freed'   => $freed,
			'note'    => $note,
			'skip'    => array_values( array_unique( array_map( 'intval', $settings['skip'] ) ) ),
		);
		if ( $limited ) {
			// Expired backups count too: they are the oldest ones and would be deleted anyway.
			$state['left'] = max( 0, (int) $settings['left'] - $deleted );
		}
		if ( $settings['all'] && ( ( ! $note && $deleted < $portion ) || ( $limited && ! $state['left'] ) ) ) {
			$state['all']  = 0; // Everything that could be deleted is gone, or the chosen number is reached.
			$state['left'] = 0;
			$state['skip'] = array();
		}
		self::set( $state );
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );

		self::schedule( true );

		return array( $deleted, $freed, $note );
	}
}
