<?php
/**
 * Background worker for scheduled tasks.
 *
 * Hosting providers limit how long PHP may run, so the work is split into short portions.
 * After each portion, the site sends a request to itself to start the next one. WP-Cron
 * starts the work and continues it if this chain stops. If the site cannot reach itself,
 * the portions started by WP-Cron become longer, as far as the server allows.
 *
 * The lease and the tokens are options that are read and written only with direct
 * SQL queries: an object cache could return old values.
 *
 * @package Sylar_Image_Converter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Background worker.
 */
class SYIC_Runner {

	const CRON     = 'syic_run_jobs';
	const SCHEDULE = 'syic_five_minutes';
	const STATE    = 'syic_runner';
	const LEASE    = 'syic_worker';
	const TOKEN    = 'syic_token_';
	const PARAM    = 'syic_worker';

	/**
	 * Length of one portion in seconds. The current image is always finished.
	 */
	const PORTION = 50;

	/**
	 * Shortest, first and longest total time without the chain, in seconds.
	 */
	const SOLO = array( 15, 120, 1200 );

	/**
	 * A worker that has been silent for longer than this is considered stopped.
	 */
	const LEASE_TIME = 300;

	/**
	 * Errors that would happen with every image. The task is paused instead of failing them all.
	 */
	const COMMON_ERRORS = array( 'syic_conflict', 'syic_format', 'syic_space', 'syic_tmp' );

	/**
	 * Current value of the lease, or empty.
	 *
	 * @var string
	 */
	private static $lease = '';

	/**
	 * Image that is being processed.
	 *
	 * @var object|null
	 */
	private static $item = null;

	/**
	 * Number of images processed by this PHP process.
	 *
	 * @var int
	 */
	private static $processed = 0;

	/**
	 * Whether this request has already checked the tasks.
	 *
	 * @var bool
	 */
	private static $ticked = false;

	/**
	 * Whether the page caches must be cleared after the portion.
	 *
	 * @var bool
	 */
	private static $changed = false;

	/**
	 * Registers hooks.
	 */
	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'add_schedule' ) ); // phpcs:ignore WordPress.WP.CronInterval
		add_action( self::CRON, array( __CLASS__, 'cron' ) );
		add_action( 'wp_loaded', array( __CLASS__, 'listen' ), 1 );
		add_action( 'shutdown', array( __CLASS__, 'cron_fallback' ) );
	}

	/**
	 * Adds the WP-Cron interval. The name is not translated: this filter can run before translations are loaded.
	 *
	 * @param array $schedules Intervals.
	 * @return array
	 */
	public static function add_schedule( $schedules ) {
		$schedules[ self::SCHEDULE ] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => 'Every 5 minutes (Sylar Image Converter)',
		);

		return $schedules;
	}

	/**
	 * Keeps the WP-Cron event only while there are tasks that can run.
	 */
	public static function schedule() {
		$next   = wp_next_scheduled( self::CRON );
		$active = SYIC_Jobs::has_active();
		if ( $active && ! $next ) {
			wp_schedule_event( time(), self::SCHEDULE, self::CRON );
		} elseif ( ! $active && $next ) {
			wp_clear_scheduled_hook( self::CRON );
		}
	}

	/**
	 * WP-Cron event: starts or continues the work.
	 */
	public static function cron() {
		self::$ticked = true;
		SYIC_Cron::record();
		self::save_state( array( 'tick' => time() ) );
		SYIC_Jobs::close_finished_runs( time() );
		self::schedule();

		// A separate request does not hold up the WP-Cron events of other plugins.
		if ( SYIC_Jobs::current( time() ) && ! self::busy() && ! self::wake() ) {
			self::run();
		}
	}

	/**
	 * Checks the tasks even if WordPress did not run its events in this request to wp-cron.php.
	 *
	 * After a visit, WordPress locks its cron for a minute and sends a request to itself. If that
	 * request fails, the cron job of the hosting starts during the lock and does nothing. On a busy
	 * site, this can happen almost every time.
	 */
	public static function cron_fallback() {
		if ( wp_doing_cron() && ! self::$ticked && '' === self::$lease && ! isset( $_GET[ self::PARAM ] ) // phpcs:ignore WordPress.Security.NonceVerification
			&& wp_next_scheduled( self::CRON ) && self::state()['tick'] < time() - 4 * MINUTE_IN_SECONDS ) {
			self::cron();
		}
	}

	/**
	 * Starts the work from the admin page without waiting for WP-Cron.
	 *
	 * @return string started, busy, later (it is not time yet) or cron (only WP-Cron can start it).
	 */
	public static function start() {
		self::schedule();
		if ( ! SYIC_Jobs::current( time() ) ) {
			return 'later';
		}
		if ( self::busy() ) {
			return 'busy';
		}

		return self::wake( true ) ? 'started' : 'cron';
	}

	/**
	 * Receives a request that the site sent to itself.
	 */
	public static function listen() {
		// phpcs:disable WordPress.Security.NonceVerification -- The one-time token replaces the nonce.
		if ( ! isset( $_GET[ self::PARAM ] ) || ! is_string( $_GET[ self::PARAM ] ) || ( ! wp_doing_cron() && ! wp_doing_ajax() ) ) {
			return;
		}

		$type = self::claim( sanitize_text_field( wp_unslash( $_GET[ self::PARAM ] ) ) );
		// phpcs:enable
		if ( '' === $type ) {
			status_header( 403 );
			exit;
		}

		nocache_headers();
		if ( 'run' === $type ) {
			ignore_user_abort( true );
			if ( function_exists( 'fastcgi_finish_request' ) ) {
				fastcgi_finish_request();
			} elseif ( function_exists( 'litespeed_finish_request' ) ) {
				litespeed_finish_request();
			}
			self::run();
		}
		exit;
	}

	/**
	 * Works until the task is finished or must stop. Each portion continues in a new request if possible.
	 */
	public static function run() {
		static $watching = false;

		ignore_user_abort( true );
		if ( ! $watching ) {
			register_shutdown_function( array( __CLASS__, 'shutdown' ) );
			$watching = true;
		}

		$begin = time();
		while ( self::acquire( $begin ) ) {
			$limits = self::limits();
			$more   = self::work( time() + $limits['portion'] );
			self::clear_page_cache();
			self::release();

			if ( ! $more || self::wake() ) {
				return;
			}
			if ( self::low_memory() ) {
				return;
			}
			if ( time() - $begin >= $limits['solo'] ) {
				// The server allowed all this time, so try a little more next time.
				self::save_state( array( 'solo' => min( $limits['max'], (int) ( $limits['solo'] * 1.5 ) ) ) );
				return;
			}
		}
	}

	/**
	 * Handles an error that stopped PHP, for example a memory or time limit, and continues with the other images.
	 */
	public static function shutdown() {
		if ( '' === self::$lease ) {
			return;
		}

		$item       = self::$item;
		self::$item = null;
		if ( $item ) {
			// The failed image may still use almost all the memory.
			@ini_set( 'memory_limit', (string) ( memory_get_usage( true ) + 64 * MB_IN_BYTES ) ); // phpcs:ignore WordPress.PHP
			if ( function_exists( 'set_time_limit' ) ) {
				@set_time_limit( 60 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			}

			$message = SYIC_Converter::log_fatal();
			SYIC_Store::unlock();
			SYIC_Jobs::interrupted( $item, '' !== $message ? $message : __( 'The server stopped the processing.', 'sylar-image-converter' ) );
		}

		self::release();
		if ( SYIC_Jobs::current( time() ) ) {
			self::wake();
		}
	}

	/**
	 * Processes images one by one.
	 *
	 * @param int $until When the portion ends.
	 * @return bool Whether there is more work now.
	 */
	private static function work( $until ) {
		while ( true ) {
			$now = time();
			SYIC_Jobs::close_finished_runs( $now );

			$current = SYIC_Jobs::current( $now );
			if ( ! $current || ! self::renew() ) {
				return false;
			}
			if ( $now >= $until || self::low_memory() ) {
				return true;
			}

			list( $job, $end ) = $current;
			if ( $job->resume_at > $now ) {
				sleep( max( 1, min( 5, $job->resume_at - $now, $until - $now ) ) );
				continue;
			}
			if ( ! $job->prepared ) {
				if ( ! SYIC_Jobs::prepare( $job ) ) {
					SYIC_Jobs::fail( $job->id, __( 'The list of images could not be saved in the database.', 'sylar-image-converter' ) );
				}
				continue;
			}

			$item = SYIC_Jobs::next_item( $job->id );
			if ( $item ) {
				self::process( $job, $item, $end );
			} else {
				global $wpdb;
				if ( '' !== $wpdb->last_error ) {
					return false; // WP-Cron will try again later.
				}
				SYIC_Jobs::finish( $job->id );
				self::schedule();
			}
		}
	}

	/**
	 * Processes one image.
	 *
	 * @param object $job  Task.
	 * @param object $item Image.
	 * @param int    $end  End of the working hours, or 0.
	 */
	private static function process( $job, $item, $end ) {
		global $wpdb;

		$id       = (int) $item->attachment_id;
		$previous = array(
			'status'   => 'waiting',
			'attempts' => (int) $item->attempts,
			'run_id'   => (int) $item->run_id,
		);

		$run            = SYIC_Jobs::open_run( $job->id, $end );
		$item->attempts = (int) $item->attempts + 1;
		SYIC_Jobs::update_item(
			$item->id,
			array(
				'status'   => 'working',
				'attempts' => $item->attempts,
				'run_id'   => $run,
			)
		);
		self::$item = $item;
		$started    = microtime( true );

		// The image may have been changed, excluded or deleted after the list was built.
		clean_post_cache( $id );
		$waiting = isset( SYIC_Jobs::images( $job->options, $id )[ $id ] );
		if ( ! $waiting && '' !== $wpdb->last_error ) {
			SYIC_Jobs::update_item( $item->id, $previous );
			SYIC_Jobs::update( $job->id, array( 'resume_at' => time() + 15 ) );
			self::$item = null;
			return;
		}

		$result = $waiting ? SYIC_Converter::convert( $id, $job->options, array( 'task' => 'schedule' ) ) : null;
		$code   = is_wp_error( $result ) ? $result->get_error_code() : '';
		++self::$processed;

		if ( 'syic_locked' === $code || in_array( $code, self::COMMON_ERRORS, true ) ) {
			SYIC_Jobs::update_item( $item->id, $previous );
			if ( 'syic_locked' === $code ) {
				SYIC_Jobs::update( $job->id, array( 'resume_at' => time() + 15 ) ); // A manual conversion is running.
			} else {
				SYIC_Jobs::fail( $job->id, $result->get_error_message() );
				self::schedule();
			}
			self::$item = null;
			return;
		}

		if ( ! $result ) {
			$data = array(
				'status'  => 'skipped',
				'message' => 'attachment' !== get_post_type( $id )
					? __( 'The image has been deleted.', 'sylar-image-converter' )
					: ( get_post_meta( $id, SYIC_Store::EXCLUDED, true )
						? __( 'This image is excluded from conversion.', 'sylar-image-converter' )
						: __( 'The image no longer needs to be converted.', 'sylar-image-converter' ) ),
			);
		} elseif ( '' !== $code ) {
			$data = array(
				'status'  => 'error',
				'message' => $result->get_error_message(),
			);
		} else {
			$converted     = 'converted' === $result['status'];
			self::$changed = self::$changed || $converted;
			$data          = array(
				'status'    => $converted ? 'converted' : 'skipped',
				'message'   => $result['message'],
				'old_bytes' => $result['old_bytes'],
				'new_bytes' => $result['new_bytes'],
				'saved'     => $converted ? $result['disk_bytes'] - $result['new_bytes'] : 0,
			);
		}

		$took = microtime( true ) - $started;
		SYIC_Jobs::touch_run( $run );
		SYIC_Jobs::finish_item( $job, $item, $data );
		self::$item = null;

		if ( $result ) {
			// The same rules as for the manual conversion in the browser.
			$break = $job->options['batch_size'] && $job->since_break + 1 >= $job->options['batch_size'];
			$wait  = $job->options['image_delay'];
			$wait  = $took > 5 ? max( $wait, (int) min( $took, 60 ) ) : $wait;
			$wait  = $break ? max( $wait, $job->options['batch_pause'] ) : $wait;
			SYIC_Jobs::wait( $job, $took, $wait, $break );
		}

		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
		$wpdb->flush();
		$wpdb->queries = array();
	}

	/**
	 * Clears the page caches right after a portion, even if WP-Cron rarely runs.
	 */
	private static function clear_page_cache() {
		if ( self::$changed ) {
			self::$changed = false;
			wp_clear_scheduled_hook( 'syic_purge_page_cache' );
			SYIC_Hooks::purge_page_cache();
		}
	}

	/**
	 * Whether the process uses so much memory that a new one is safer.
	 *
	 * @return bool
	 */
	private static function low_memory() {
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );

		return self::$processed > 0 && $limit > 0 && memory_get_usage( true ) > $limit * 0.7;
	}

	/**
	 * Saved state of the worker.
	 *
	 * @return array {
	 *     @type string $method  How the site reaches itself, or empty.
	 *     @type int    $checked When this was last checked.
	 *     @type string $ip      IP address of the server.
	 *     @type int    $tick    Last WP-Cron event of the worker.
	 *     @type int    $solo    Total time without the chain, in seconds.
	 *     @type int    $cap     Time after which the server stopped PHP, or 0.
	 *     @type int    $capped  When that happened.
	 * }
	 */
	public static function state() {
		$state = get_option( self::STATE );

		return wp_parse_args(
			is_array( $state ) ? $state : array(),
			array(
				'method'  => '',
				'checked' => 0,
				'ip'      => '',
				'tick'    => 0,
				'solo'    => self::SOLO[1],
				'cap'     => 0,
				'capped'  => 0,
			)
		);
	}

	/**
	 * Saves a part of the state.
	 *
	 * @param array $data Values.
	 */
	private static function save_state( $data ) {
		wp_cache_delete( self::STATE, 'options' );
		update_option( self::STATE, array_merge( self::state(), $data ), false );
	}

	/**
	 * Time limits that suit this server. A limit found after an interruption is tried again a day later.
	 *
	 * @return int[] portion, solo and max, in seconds.
	 */
	public static function limits() {
		$state = self::state();
		$max   = $state['cap'] && $state['capped'] > time() - DAY_IN_SECONDS ? $state['cap'] : self::SOLO[2];

		return array(
			'portion' => min( self::PORTION, $max ),
			'solo'    => min( $state['solo'], $max ),
			'max'     => $max,
		);
	}

	/**
	 * Whether a worker is running.
	 *
	 * @return bool
	 */
	public static function busy() {
		$parts = explode( '|', self::read( self::LEASE ) );

		return isset( $parts[2] ) && (int) $parts[2] > time() - self::LEASE_TIME;
	}

	/**
	 * Takes the lease, so that only one worker runs at a time.
	 *
	 * @param int $begin When this process started.
	 * @return bool
	 */
	private static function acquire( $begin ) {
		$lease = wp_generate_password( 12, false ) . '|' . $begin . '|' . time();
		if ( ! self::insert( self::LEASE, $lease ) ) {
			$old   = self::read( self::LEASE );
			$parts = explode( '|', $old );
			if ( '' === $old || ( isset( $parts[2] ) && (int) $parts[2] > time() - self::LEASE_TIME ) ) {
				return false;
			}

			// The database releases this lock when PHP stops. If it is taken, a large image is still being processed.
			if ( ! SYIC_Store::lock( 0 ) ) {
				return false;
			}
			SYIC_Store::unlock();
			if ( ! self::replace( self::LEASE, $old, $lease ) ) {
				return false;
			}

			sleep( 2 ); // The previous worker may be saving its last result right now.
			if ( isset( $parts[2] ) ) {
				self::learn( (int) $parts[2] - (int) $parts[1] );
			}
		}
		self::$lease = $lease;

		// No other worker is running, so these images were interrupted.
		foreach ( SYIC_Jobs::working_items() as $item ) {
			$message = __( 'The server stopped the processing. The memory or time limit may be too low.', 'sylar-image-converter' );
			SYIC_Store::log( (int) $item->attachment_id, $message, 'schedule' );
			SYIC_Jobs::interrupted( $item, $message );
		}

		return true;
	}

	/**
	 * Shows that the worker is still running.
	 *
	 * @return bool False if another worker has taken over.
	 */
	private static function renew() {
		$parts = explode( '|', self::$lease );
		$lease = $parts[0] . '|' . $parts[1] . '|' . time();
		if ( $lease === self::$lease ) {
			return true;
		}
		if ( ! self::replace( self::LEASE, self::$lease, $lease ) ) {
			self::$lease = '';
			return false;
		}
		self::$lease = $lease;

		return true;
	}

	/**
	 * Releases the lease.
	 */
	private static function release() {
		if ( '' !== self::$lease ) {
			self::remove( self::LEASE, self::$lease );
			self::$lease = '';
		}
	}

	/**
	 * Remembers how long the server let PHP run before stopping it.
	 *
	 * After only a few seconds, the image was more likely the cause than a time limit.
	 *
	 * @param int $lived Seconds.
	 */
	private static function learn( $lived ) {
		if ( $lived >= 20 ) {
			$cap = max( self::SOLO[0], (int) ( $lived * 0.8 ) );
			self::save_state(
				array(
					'cap'    => $cap,
					'capped' => time(),
					'solo'   => min( $cap, self::state()['solo'] ),
				)
			);
		}
	}

	/**
	 * Starts the next portion in a new request.
	 *
	 * @param bool $force Try again even if this has just failed.
	 * @return bool Whether the new request has really started.
	 */
	private static function wake( $force = false ) {
		self::remember_ip();
		$state = self::state();
		if ( ! $force && '' === $state['method'] && $state['checked'] > time() - 10 * MINUTE_IN_SECONDS ) {
			return false;
		}

		$methods = self::methods();
		if ( isset( $methods[ $state['method'] ] ) ) {
			$methods = array( $state['method'] => $methods[ $state['method'] ] ) + $methods;
		}
		foreach ( $methods as $name => $method ) {
			if ( '' === self::call( $method, 'run' ) ) {
				if ( $name !== $state['method'] || $state['checked'] < time() - HOUR_IN_SECONDS ) {
					self::save_state(
						array(
							'method'  => $name,
							'checked' => time(),
						)
					);
				}
				return true;
			}
		}

		self::save_state(
			array(
				'method'  => '',
				'checked' => time(),
			)
		);

		return false;
	}

	/**
	 * Checks every way in which the site can reach itself. Nothing is started.
	 *
	 * @return string[] Address => error, empty if it works.
	 */
	public static function check() {
		self::remember_ip();

		$result = array();
		$works  = '';
		foreach ( self::methods() as $name => $method ) {
			$label            = wp_parse_url( $method[0], PHP_URL_PATH ) . ( $method[1] ? ' (' . $method[1] . ')' : '' );
			$result[ $label ] = self::call( $method, 'ping' );
			if ( '' === $result[ $label ] && '' === $works ) {
				$works = $name;
			}
		}
		self::save_state(
			array(
				'method'  => $works,
				'checked' => time(),
			)
		);

		return $result;
	}

	/**
	 * Ways in which the site can reach itself.
	 *
	 * Hosting cron jobs usually open wp-cron.php, so it is rarely blocked. The direct addresses help
	 * if the domain leads to a proxy or firewall such as Cloudflare, or is not known to the server.
	 *
	 * @return array[] Name => array( URL, IP address or empty ).
	 */
	private static function methods() {
		$site    = trailingslashit( get_option( 'siteurl' ) );
		$methods = array(
			'cron' => array( $site . 'wp-cron.php', '' ),
			'ajax' => array( $site . 'wp-admin/admin-ajax.php', '' ),
		);
		if ( function_exists( 'curl_init' ) ) {
			foreach ( array_unique( array( self::state()['ip'], gethostbyname( php_uname( 'n' ) ), '127.0.0.1' ) ) as $ip ) {
				if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
					$methods[ 'ip-' . $ip ] = array( $site . 'wp-cron.php', $ip );
				}
			}
		}

		return $methods;
	}

	/**
	 * Saves the IP address of the server: it is unknown when PHP is started from the command line.
	 */
	private static function remember_ip() {
		$ip = isset( $_SERVER['SERVER_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_ADDR'] ) ) : '';
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) && self::state()['ip'] !== $ip ) {
			self::save_state( array( 'ip' => $ip ) );
		}
	}

	/**
	 * Sends a request to this site with a one-time token.
	 *
	 * The response does not matter: some servers send it only after the whole portion.
	 * The request has started if its token has been used.
	 *
	 * @param array  $method array( URL, IP address or empty ).
	 * @param string $type   run or ping.
	 * @return string Error, or empty on success.
	 */
	private static function call( $method, $type ) {
		list( $url, $ip ) = $method;

		$token  = wp_generate_password( 40, false );
		$name   = self::TOKEN . md5( $token );
		$value  = $type . '|' . time();
		$direct = static function ( $handle ) use ( $url, $ip ) {
			// The domain name stays in the request, so the server chooses the right site and certificate.
			$host  = (string) wp_parse_url( $url, PHP_URL_HOST );
			$hosts = array();
			foreach ( array_unique( array( 80, 443, (int) wp_parse_url( $url, PHP_URL_PORT ) ) ) as $port ) {
				if ( $port ) {
					$hosts[] = $host . ':' . $port . ':' . $ip;
				}
			}
			curl_setopt( $handle, CURLOPT_RESOLVE, $hosts ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		};

		if ( ! self::insert( $name, $value ) ) {
			return __( 'The request failed. Please try again.', 'sylar-image-converter' );
		}

		if ( $ip ) {
			add_action( 'http_api_curl', $direct );
		}
		$response = wp_remote_get(
			add_query_arg( self::PARAM, $token, $url ),
			array(
				'timeout'     => 5,
				'redirection' => 3,
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false, $url ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A WordPress filter.
				'headers'     => array( 'Cache-Control' => 'no-cache' ),
			)
		);
		remove_action( 'http_api_curl', $direct );

		// On some servers, the request waits for a free PHP process.
		for ( $i = 0; $i < 4 && is_wp_error( $response ) && '' !== self::read( $name ); $i++ ) {
			usleep( 500000 );
		}

		// If the token can still be deleted, nobody has used it, and now nobody can.
		if ( ! self::remove( $name, $value ) && '' === self::read( $name ) ) {
			return '';
		}

		return is_wp_error( $response ) ? $response->get_error_message() : 'HTTP ' . (int) wp_remote_retrieve_response_code( $response );
	}

	/**
	 * Uses a one-time token.
	 *
	 * @param string $token Token.
	 * @return string run or ping, or empty if the token is wrong or has expired.
	 */
	private static function claim( $token ) {
		$name  = self::TOKEN . md5( $token );
		$value = self::read( $name );
		if ( '' === $value || ! self::remove( $name, $value ) ) {
			return '';
		}

		list( $type, $time ) = explode( '|', $value ) + array( '', 0 );

		return (int) $time > time() - MINUTE_IN_SECONDS ? $type : '';
	}

	/**
	 * Daily task: deletes the tokens of requests that stopped halfway.
	 */
	public static function purge() {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::TOKEN ) . '%' ) ); // phpcs:ignore WordPress.DB
	}

	// phpcs:disable WordPress.DB -- See the note at the top of this file.

	/**
	 * Adds a row if it does not exist yet.
	 *
	 * @param string $name  Name.
	 * @param string $value Value.
	 * @return bool
	 */
	private static function insert( $name, $value ) {
		global $wpdb;

		return 1 === $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $value ) );
	}

	/**
	 * Reads a row.
	 *
	 * @param string $name Name.
	 * @return string Empty if it does not exist.
	 */
	private static function read( $name ) {
		global $wpdb;

		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
	}

	/**
	 * Changes a row only if it still has the expected value.
	 *
	 * @param string $name Name.
	 * @param string $from Expected value.
	 * @param string $to   New value.
	 * @return bool
	 */
	private static function replace( $name, $from, $to ) {
		global $wpdb;

		return 1 === $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $to, $name, $from ) );
	}

	/**
	 * Deletes a row only if it still has the expected value.
	 *
	 * @param string $name  Name.
	 * @param string $value Expected value.
	 * @return bool
	 */
	private static function remove( $name, $value ) {
		global $wpdb;

		return 1 === $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $value ) );
	}
	// phpcs:enable
}
