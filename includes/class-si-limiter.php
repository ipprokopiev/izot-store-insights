<?php
defined( 'ABSPATH' ) || exit;

/**
 * Request limit per IP and automatic blocking with a ladder of durations (1 h → 1 day → 7 days → 30 days).
 * Moved here from the separate plugin “IZOT Insights – Bot protection (Cloudflare)” 1.1.0.
 * The tables (izic_hits, izic_blocks) and the options (izic_*) keep their names, so nothing is lost on the move.
 */
final class SI_Limiter {

	const DB_VERSION = '1';
	const ACTIVE_OPT = 'izic_active_blocks'; // ip => until (fast check on every request)

	private static $ip = null;

	public static function init() {
		add_action( 'init', array( __CLASS__, 'on_request' ), 0 );
		add_action( 'izic_cron', array( __CLASS__, 'cron' ) );
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) );
		add_action( 'init', array( __CLASS__, 'ensure_cron' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_install' ) );
	}

	/* ---------- Tables ---------- */

	public static function t_hits() {
		global $wpdb;
		return $wpdb->prefix . 'izic_hits';
	}

	public static function t_blocks() {
		global $wpdb;
		return $wpdb->prefix . 'izic_blocks';
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();
		dbDelta( 'CREATE TABLE ' . self::t_hits() . " (
			ip varchar(45) NOT NULL,
			bucket int(10) unsigned NOT NULL,
			hits int(10) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (ip,bucket),
			KEY bucket (bucket)
		) $c;" );
		dbDelta( 'CREATE TABLE ' . self::t_blocks() . " (
			ip varchar(45) NOT NULL,
			level tinyint(3) unsigned NOT NULL DEFAULT 0,
			offenses int(10) unsigned NOT NULL DEFAULT 0,
			blocked_until int(10) unsigned NOT NULL DEFAULT 0,
			last_offense int(10) unsigned NOT NULL DEFAULT 0,
			reason varchar(190) NOT NULL DEFAULT '',
			PRIMARY KEY  (ip),
			KEY blocked_until (blocked_until)
		) $c;" );
		update_option( 'izic_db_version', self::DB_VERSION, true ); // read on every request
	}

	public static function maybe_install() {
		if ( self::DB_VERSION !== get_option( 'izic_db_version' ) ) {
			self::install();
		}
	}

	/* ---------- Cron ---------- */

	public static function schedules( $s ) {
		$s['izic_5min'] = array( 'interval' => 300, 'display' => 'Every 5 minutes (IZOT Insights)' );
		return $s;
	}

	public static function ensure_cron() {
		if ( ! wp_next_scheduled( 'izic_cron' ) ) {
			wp_schedule_event( time() + 60, 'izic_5min', 'izic_cron' );
		}
	}

	/** Ends expired blocks, cleans old counters and updates Cloudflare when the list changed. */
	public static function cron() {
		global $wpdb;
		self::maybe_install();
		$now = time();
		// Counters are kept for 26 hours (covers the long 24 h limit).
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::t_hits() . ' WHERE bucket < %d', (int) floor( ( $now - 26 * HOUR_IN_SECONDS ) / 60 ) ) );
		$o      = SI_CF::settings();
		$forget = max( 1, (int) $o['reset_days'] ) * DAY_IN_SECONDS;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::t_blocks() . ' WHERE blocked_until < %d AND last_offense < %d', $now, $now - $forget ) );

		// Server log analysis – at most every 15 minutes. With “count from the log” the offenders found there are punished
		// here, so nothing is written to the database on each visitor request.
		if ( ! empty( $o['analyze_enabled'] ) && ! get_transient( 'izic_analyze_lock' ) ) {
			set_transient( 'izic_analyze_lock', 1, 14 * MINUTE_IN_SECONDS );
			$rep = SI_Analyzer::run_from_server();
			if ( ! is_wp_error( $rep ) && 'log' === $o['count_source'] && ! empty( $o['count_enabled'] ) && ! empty( $rep['over'] ) ) {
				$active = self::active();
				foreach ( $rep['over'] as $ip => $why ) {
					if ( ( isset( $active[ $ip ] ) && $active[ $ip ] > $now ) || self::whitelisted( $ip, $o ) ) {
						continue;
					}
					self::punish( $ip, $why, $o );
				}
			}
		}

		$before = self::active();
		$after  = self::rebuild_active();
		if ( array_keys( $before ) !== array_keys( $after ) ) {
			SI_CF::sync();
		}
	}

	/* ---------- Active blocks cache ---------- */

	public static function active() {
		$a = get_option( self::ACTIVE_OPT, null );
		if ( null === $a ) {
			return self::rebuild_active(); // e.g. the old separate plugin deleted it when it was deactivated
		}
		return is_array( $a ) ? $a : array();
	}

	public static function rebuild_active() {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT ip, blocked_until FROM ' . self::t_blocks() . ' WHERE blocked_until > %d ORDER BY blocked_until DESC', time() ) );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ $r->ip ] = (int) $r->blocked_until;
		}
		ksort( $out );
		update_option( self::ACTIVE_OPT, $out, true );
		return $out;
	}

	/** ip => from which moment requests count (end of the last punishment or the last offence). */
	public static function since_map() {
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT ip, blocked_until, last_offense FROM ' . self::t_blocks() . ' LIMIT 20000' ); // phpcs:ignore
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ $r->ip ] = max( (int) $r->blocked_until, (int) $r->last_offense );
		}
		return $out;
	}

	/** Active automatic blocks (for Cloudflare) – newest first. */
	public static function active_ips() {
		$now = time();
		$a   = array_filter( self::active(), function ( $until ) use ( $now ) {
			return $until > $now;
		} );
		arsort( $a );
		return array_keys( $a );
	}

	public static function active_count() {
		return count( self::active_ips() );
	}

	/* ---------- Request handling ---------- */

	public static function client_ip() {
		if ( null !== self::$ip ) {
			return self::$ip;
		}
		$ip = trim( (string) SI_Geo::client_ip() );
		return self::$ip = filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	private static function exempt_request() {
		if ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ) {
			return true;
		}
		if ( is_admin() && ! wp_doing_ajax() ) {
			return true; // the dashboard is never counted or blocked
		}
		return is_user_logged_in() && current_user_can( 'manage_woocommerce' );
	}

	/** IPs that are never counted or blocked. */
	public static function whitelisted( $ip, $o = null ) {
		$o = $o ? $o : SI_CF::settings();
		if ( '' === $ip ) {
			return true;
		}
		// Private and local addresses (the server itself, a proxy).
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return true;
		}
		$server = isset( $_SERVER['SERVER_ADDR'] ) ? (string) $_SERVER['SERVER_ADDR'] : '';
		if ( $server && $server === $ip ) {
			return true;
		}
		$rules = trim( (string) SI_Settings::get( 'allow_ips' ) . "\n" . $o['whitelist'] );
		if ( '' !== $rules && SI_Geo::ip_match( $ip, $rules ) ) {
			return true;
		}
		// Verified search engines (the official lists of the good bots).
		return ! empty( $o['allow_bots'] ) && SI_Bots::match( $ip );
	}

	public static function on_request() {
		if ( defined( 'IZOT_DISABLE_BLOCKING' ) && IZOT_DISABLE_BLOCKING ) {
			return;
		}
		$o = SI_CF::settings();
		// Counting from the server log (default): nothing blocked = no work at all on the request;
		// otherwise only a read of the cached list of blocked addresses (autoloaded option, no query).
		if ( 'php' !== $o['count_source'] && ! get_option( self::ACTIVE_OPT ) ) {
			return;
		}
		if ( self::exempt_request() || self::DB_VERSION !== get_option( 'izic_db_version' ) ) {
			return; // the tables are created on the next visit to the dashboard
		}
		$ip = self::client_ip();
		if ( '' === $ip ) {
			return;
		}

		// 1) Already blocked – stopped at once (until Cloudflare takes over the address).
		$active = self::active();
		if ( isset( $active[ $ip ] ) && $active[ $ip ] > time() && ! self::whitelisted( $ip, $o ) ) {
			self::deny( $active[ $ip ] );
		}

		// 2) Counting in the database – only with “count in PHP on every request”.
		if ( 'php' !== $o['count_source'] || empty( $o['count_enabled'] ) ) {
			return;
		}
		global $wpdb;
		$bucket = (int) floor( time() / 60 );
		$affected = $wpdb->query( $wpdb->prepare(
			'INSERT INTO ' . self::t_hits() . ' (ip, bucket, hits) VALUES (%s, %d, 1) ON DUPLICATE KEY UPDATE hits = hits + 1',
			$ip,
			$bucket
		) );

		// A new (IP, minute) row has exactly one hit. An increment affects two rows
		// in MySQL's ON DUPLICATE KEY accounting, so only that path needs a read.
		if ( 1 === $affected ) {
			return;
		}

		// 3) Limits are checked on every 10th request in the minute, not on every request.
		$minute = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT hits FROM ' . self::t_hits() . ' WHERE ip = %s AND bucket = %d', $ip, $bucket ) );
		if ( 0 !== $minute % 10 ) {
			return;
		}
		if ( isset( $active[ $ip ] ) && $active[ $ip ] > time() ) {
			return; // already punished
		}
		// Only requests after the end of the last block (or the last recorded offence in monitor mode) count –
		// otherwise the old requests would raise the next level at once.
		$row    = $wpdb->get_row( $wpdb->prepare( 'SELECT blocked_until, last_offense FROM ' . self::t_blocks() . ' WHERE ip = %s', $ip ) );
		$since  = $row ? max( (int) $row->blocked_until, (int) $row->last_offense ) : 0;
		$reason = self::over_limit( $ip, $o, $since );
		if ( $reason && ! self::whitelisted( $ip, $o ) ) {
			self::punish( $ip, $reason, $o );
		}
	}

	public static function count_since( $ip, $minutes, $not_before = 0 ) {
		global $wpdb;
		$from = (int) floor( time() / 60 ) - max( 1, (int) $minutes ) + 1;
		if ( $not_before > 0 ) {
			$from = max( $from, (int) ceil( $not_before / 60 ) );
		}
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(hits),0) FROM ' . self::t_hits() . ' WHERE ip = %s AND bucket >= %d', $ip, $from ) );
	}

	/** The reason (text) when the address is over a limit, otherwise ''. */
	public static function over_limit( $ip, $o, $since = 0 ) {
		if ( (int) $o['short_limit'] > 0 ) {
			$n = self::count_since( $ip, (int) $o['short_minutes'], $since );
			if ( $n >= (int) $o['short_limit'] ) {
				/* translators: 1: requests, 2: minutes */
				return sprintf( __( '%1$d requests in %2$d min.', 'store-insights' ), $n, (int) $o['short_minutes'] );
			}
		}
		if ( (int) $o['long_limit'] > 0 ) {
			$n = self::count_since( $ip, (int) $o['long_hours'] * 60, $since );
			if ( $n >= (int) $o['long_limit'] ) {
				/* translators: 1: requests, 2: hours */
				return sprintf( __( '%1$d requests in %2$d h', 'store-insights' ), $n, (int) $o['long_hours'] );
			}
		}
		return '';
	}

	/** The ladder of durations in seconds. */
	public static function ladder( $o = null ) {
		$o   = $o ? $o : SI_CF::settings();
		$out = array();
		foreach ( preg_split( '/[\s,;]+/', (string) $o['ladder'] ) as $part ) {
			$sec = self::parse_duration( $part );
			if ( $sec > 0 ) {
				$out[] = $sec;
			}
		}
		return $out ? $out : array( HOUR_IN_SECONDS, DAY_IN_SECONDS, WEEK_IN_SECONDS, 30 * DAY_IN_SECONDS );
	}

	/** “1ч”, “1h”, “24ч”, “1д”, “7d”, “30д”, “1с”/“1w” (week), “15m”/“15мин” -> seconds. */
	public static function parse_duration( $s ) {
		$s = mb_strtolower( trim( (string) $s ) );
		if ( ! preg_match( '/^(\d+)\s*(m|мин|h|ч|d|д|w|с)?$/u', $s, $m ) ) {
			return 0;
		}
		$n = (int) $m[1];
		switch ( isset( $m[2] ) ? $m[2] : 'h' ) {
			case 'm':
			case 'мин':
				return $n * MINUTE_IN_SECONDS;
			case 'd':
			case 'д':
				return $n * DAY_IN_SECONDS;
			case 'w':
			case 'с':
				return $n * WEEK_IN_SECONDS;
			default:
				return $n * HOUR_IN_SECONDS;
		}
	}

	public static function human( $sec ) {
		$sec = (int) $sec;
		if ( $sec >= WEEK_IN_SECONDS && 0 === $sec % WEEK_IN_SECONDS ) {
			$n = $sec / WEEK_IN_SECONDS;
			/* translators: %d: weeks */
			return sprintf( _n( '%d week', '%d weeks', $n, 'store-insights' ), $n );
		}
		if ( 0 === $sec % DAY_IN_SECONDS ) {
			$n = $sec / DAY_IN_SECONDS;
			/* translators: %d: days */
			return sprintf( _n( '%d day', '%d days', $n, 'store-insights' ), $n );
		}
		if ( 0 === $sec % HOUR_IN_SECONDS ) {
			$n = $sec / HOUR_IN_SECONDS;
			/* translators: %d: hours */
			return sprintf( _n( '%d hour', '%d hours', $n, 'store-insights' ), $n );
		}
		/* translators: %d: minutes */
		return sprintf( __( '%d min.', 'store-insights' ), round( $sec / 60 ) );
	}

	/** Records an offence and blocks by the ladder. */
	public static function punish( $ip, $reason, $o = null, $manual_level = null ) {
		global $wpdb;
		$o      = $o ? $o : SI_CF::settings();
		$now    = time();
		$ladder = self::ladder( $o );
		$row    = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t_blocks() . ' WHERE ip = %s', $ip ) );
		$forget = max( 1, (int) $o['reset_days'] ) * DAY_IN_SECONDS;

		if ( $row && (int) $row->last_offense > $now - $forget ) {
			$level = min( count( $ladder ) - 1, (int) $row->level + 1 );
			$offs  = (int) $row->offenses + 1;
		} else {
			$level = 0;
			$offs  = 1;
		}
		if ( null !== $manual_level ) {
			$level = max( 0, min( count( $ladder ) - 1, (int) $manual_level ) );
		}
		$until = $now + $ladder[ $level ];
		$label = ( ! empty( $o['monitor_only'] ) ? '[' . __( 'monitoring', 'store-insights' ) . '] ' : '' ) . $reason;

		$wpdb->replace(
			self::t_blocks(),
			array(
				'ip'            => $ip,
				'level'         => $level,
				'offenses'      => $offs,
				'blocked_until' => ! empty( $o['monitor_only'] ) ? 0 : $until,
				'last_offense'  => $now,
				'reason'        => mb_substr( $label, 0, 190 ),
			),
			array( '%s', '%d', '%d', '%d', '%d', '%s' )
		);
		if ( empty( $o['monitor_only'] ) ) {
			self::rebuild_active();
			// Cloudflare is updated in a background request, so the visitor's request is not slowed down.
			if ( ! wp_next_scheduled( 'izic_sync_event' ) ) {
				wp_schedule_single_event( time(), 'izic_sync_event' );
			}
			do_action( 'izic_blocked', $ip, $until, $level, $reason );
		}
	}

	public static function unblock( $ip, $forget = false ) {
		global $wpdb;
		if ( $forget ) {
			$wpdb->delete( self::t_blocks(), array( 'ip' => $ip ), array( '%s' ) );
		} else {
			$wpdb->update( self::t_blocks(), array( 'blocked_until' => 0 ), array( 'ip' => $ip ), array( '%d' ), array( '%s' ) );
		}
		self::rebuild_active();
		SI_CF::sync();
	}

	private static function deny( $until ) {
		SI_Block::log( array( 'flood', '' ) ); // one row per IP and hour in “Blocked attempts”
		$left = max( 60, (int) $until - time() );
		if ( ! headers_sent() ) {
			status_header( 429 );
			header( 'Retry-After: ' . $left );
			header( 'Cache-Control: no-store' );
			header( 'Content-Type: text/plain; charset=utf-8' );
		}
		echo "Твърде много заявки от вашия адрес. Опитайте отново по-късно.\nToo many requests from your address. Please try again later.";
		exit;
	}

	/* ---------- Reports ---------- */

	/** The most active addresses in the last N minutes. */
	public static function top( $minutes, $limit = 30 ) {
		global $wpdb;
		$from = (int) floor( time() / 60 ) - max( 1, (int) $minutes ) + 1;
		return $wpdb->get_results( $wpdb->prepare(
			'SELECT ip, SUM(hits) AS hits, MAX(bucket) AS last_bucket FROM ' . self::t_hits() . ' WHERE bucket >= %d GROUP BY ip ORDER BY hits DESC LIMIT %d',
			$from,
			(int) $limit
		) );
	}

	public static function totals( $minutes ) {
		global $wpdb;
		$from = (int) floor( time() / 60 ) - max( 1, (int) $minutes ) + 1;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT COALESCE(SUM(hits),0) AS hits, COUNT(DISTINCT ip) AS ips FROM ' . self::t_hits() . ' WHERE bucket >= %d', $from ) );
	}

	public static function blocks( $limit = 100 ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t_blocks() . ' ORDER BY last_offense DESC LIMIT %d', (int) $limit ) );
	}
}
