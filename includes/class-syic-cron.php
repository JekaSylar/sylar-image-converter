<?php
/**
 * Cron history.
 *
 * WordPress starts wp-cron.php after visits, and so does an open admin page. A simple test would
 * therefore succeed even if the cron job of the hosting does not work. The history shows
 * who started wp-cron.php and when, including at night.
 *
 * @package Sylar_Image_Converter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Records and analyses WP-Cron starts.
 */
class SYIC_Cron {

	const LOG = 'syic_cron_log';

	/**
	 * Maximum number of saved starts: one per minute for 24 hours.
	 */
	const LIMIT = 1440;

	/**
	 * Registers hooks.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'watch' ), 1 );
	}

	/**
	 * Records every start of wp-cron.php except the plugin's own requests.
	 */
	public static function watch() {
		if ( wp_doing_cron() && ! isset( $_GET[ SYIC_Runner::PARAM ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			self::record();
		}
	}

	/**
	 * Records the current start once. WP-CLI calls this only through the event itself.
	 */
	public static function record() {
		static $recorded = false;
		if ( $recorded ) {
			return;
		}
		$recorded = true;

		$log           = self::log();
		$log['runs'][] = array( time(), self::by_visit() ? 'visit' : 'hosting' );
		$log['runs']   = array_slice( self::recent( $log['runs'] ), -self::LIMIT );
		update_option( self::LOG, $log, false );
	}

	/**
	 * Whether WordPress itself started this request after a visit.
	 *
	 * WordPress always adds a time to the doing_wp_cron parameter. Cron jobs leave it empty or do not use it.
	 *
	 * @return bool
	 */
	private static function by_visit() {
		if ( 'cli' === PHP_SAPI ) {
			return false;
		}
		$script = isset( $_SERVER['SCRIPT_NAME'] ) ? wp_basename( sanitize_text_field( wp_unslash( $_SERVER['SCRIPT_NAME'] ) ) ) : '';

		// With ALTERNATE_WP_CRON, the events run in the request of a visitor.
		return ! empty( $_GET['doing_wp_cron'] ) || ( defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON && 'wp-cron.php' !== $script ); // phpcs:ignore WordPress.Security.NonceVerification
	}

	/**
	 * Saved history. Starts the observation if it has not begun yet.
	 *
	 * @return array array( since, runs ).
	 */
	private static function log() {
		$log = get_option( self::LOG );
		if ( ! is_array( $log ) || empty( $log['since'] ) || ! isset( $log['runs'] ) || ! is_array( $log['runs'] ) ) {
			$log = array(
				'since' => time(),
				'runs'  => array(),
			);
			update_option( self::LOG, $log, false );
		}

		return $log;
	}

	/**
	 * Starts of the last 24 hours.
	 *
	 * @param array[] $runs Starts.
	 * @return array[]
	 */
	private static function recent( $runs ) {
		return array_values(
			array_filter(
				$runs,
				static function ( $run ) {
					return isset( $run[0], $run[1] ) && $run[0] > time() - DAY_IN_SECONDS;
				}
			)
		);
	}

	/**
	 * Report for the admin page.
	 *
	 * @return array {
	 *     @type int    $since   When the observation began.
	 *     @type int    $hosting Number of starts by the hosting in 24 hours.
	 *     @type int    $visits  Number of starts after visits in 24 hours.
	 *     @type int    $last    Last start by the hosting.
	 *     @type int    $gap     Typical time between the starts by the hosting, in seconds.
	 *     @type string $status  good, stopped, one, waiting or none.
	 *     @type array  $hours   The last 24 hours, oldest first: array( time, by hosting, by visits ).
	 *     @type int    $overdue Number of WP-Cron events that are more than an hour late.
	 * }
	 */
	public static function report() {
		$log     = self::log();
		$now     = time();
		$first   = $now - $now % HOUR_IN_SECONDS - 23 * HOUR_IN_SECONDS;
		$hours   = array();
		$hosting = array();
		$visits  = 0;
		for ( $i = 0; $i < 24; $i++ ) {
			$hours[] = array( $first + $i * HOUR_IN_SECONDS, 0, 0 );
		}

		foreach ( self::recent( $log['runs'] ) as $run ) {
			$by_hosting = 'hosting' === $run[1];
			$hour       = (int) floor( ( $run[0] - $first ) / HOUR_IN_SECONDS );
			if ( isset( $hours[ $hour ] ) ) {
				++$hours[ $hour ][ $by_hosting ? 1 : 2 ];
			}
			if ( $by_hosting ) {
				$hosting[] = (int) $run[0];
			} else {
				++$visits;
			}
		}

		$gaps = array();
		foreach ( array_slice( $hosting, 1 ) as $index => $time ) {
			$gaps[] = $time - $hosting[ $index ];
		}
		sort( $gaps );
		$gap  = $gaps ? $gaps[ (int) floor( count( $gaps ) / 2 ) ] : 0;
		$last = $hosting ? end( $hosting ) : 0;

		if ( $gap ) {
			$status = $now - $last > max( 2 * $gap, 10 * MINUTE_IN_SECONDS ) ? 'stopped' : 'good';
		} elseif ( $last ) {
			$status = $now - $last > 2 * HOUR_IN_SECONDS ? 'stopped' : 'one';
		} else {
			$status = $now - $log['since'] < HOUR_IN_SECONDS ? 'waiting' : 'none';
		}

		$overdue = 0;
		foreach ( (array) _get_cron_array() as $time => $events ) {
			if ( is_numeric( $time ) && $time < $now - HOUR_IN_SECONDS && is_array( $events ) ) {
				$overdue += count( $events );
			}
		}

		return array(
			'since'   => (int) $log['since'],
			'hosting' => count( $hosting ),
			'visits'  => $visits,
			'last'    => $last,
			'gap'     => $gap,
			'status'  => $status,
			'hours'   => $hours,
			'overdue' => $overdue,
		);
	}

	/**
	 * Commands for the cron job of the hosting, with the address of this site. Any one of them is enough.
	 *
	 * @return string[]
	 */
	public static function commands() {
		$url  = trailingslashit( get_option( 'siteurl' ) ) . 'wp-cron.php?doing_wp_cron';
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		$port = wp_parse_url( $url, PHP_URL_PORT );

		return array(
			'curl -s -S -L -k "' . $url . '" >/dev/null 2>&1',
			'wget -q -O /dev/null --no-check-certificate "' . $url . '" >/dev/null 2>&1',
			'curl -s -S -L -k -H "Host: ' . $host . ( $port ? ':' . $port : '' ) . '" "' . str_replace( '//' . $host, '//$(hostname -i)', $url ) . '" >/dev/null 2>&1',
		);
	}
}
