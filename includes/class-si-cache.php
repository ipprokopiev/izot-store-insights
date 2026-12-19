<?php
defined( 'ABSPATH' ) || exit;

/**
 * Short-lived cache for reports.
 * Uses the persistent object cache (Redis / Memcached, e.g. from LiteSpeed Cache or Redis Object Cache) when the site has one,
 * otherwise WordPress transients in the database.
 * Every change made from the plugin's admin pages and every new order starts a new "generation", so old results are never shown after a change.
 */
class SI_Cache {

	const GEN    = 'si_cache_gen';
	const PERF   = 'si_perf';
	const REPORT = 600; // 10 minutes

	/** When true (the „Refresh“ link) the results are calculated again. */
	public static $bypass = false;
	/** Time of the last result read from the cache (0 = calculated now). */
	public static $from = 0;

	public static function init() {
		self::$bypass = is_admin() && isset( $_GET['fresh'] ); // phpcs:ignore
		// New and paid orders change the numbers – start a new generation.
		foreach ( array( 'woocommerce_new_order', 'woocommerce_order_status_changed', 'woocommerce_order_refunded' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'flush' ) );
		}
		add_action( 'admin_init', array( __CLASS__, 'flush_on_admin_action' ), 1 );
	}

	/** Every form or button of the plugin (admin-post.php?action=si_…) may change what the reports show. */
	public static function flush_on_admin_action() {
		global $pagenow;
		$action = isset( $_REQUEST['action'] ) ? (string) $_REQUEST['action'] : ''; // phpcs:ignore
		if ( 'admin-post.php' === $pagenow && 0 === strpos( $action, 'si_' ) && current_user_can( 'manage_woocommerce' ) ) {
			self::flush();
			// The pages right after an action may show a one-time message – show them fresh for 2 minutes.
			set_transient( 'si_cache_skip_' . get_current_user_id(), 1, 2 * MINUTE_IN_SECONDS );
		}
	}

	/** True while the user's pages must be shown fresh (right after an action). */
	public static function skip_for_user() {
		return (bool) get_transient( 'si_cache_skip_' . get_current_user_id() );
	}

	public static function persistent() {
		return function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache();
	}

	/** Human name of the storage, for the „Load“ section. */
	public static function backend() {
		if ( ! self::persistent() ) {
			return '';
		}
		global $wp_object_cache;
		$name = is_object( $wp_object_cache ) ? strtolower( get_class( $wp_object_cache ) ) : '';
		if ( false !== strpos( $name, 'redis' ) || ( class_exists( 'Redis' ) && ! class_exists( 'Memcached' ) ) ) {
			return 'Redis';
		}
		if ( false !== strpos( $name, 'memcache' ) || class_exists( 'Memcached' ) ) {
			return 'Memcached';
		}
		return __( 'object cache', 'store-insights' );
	}

	private static function gen() {
		static $gen = null;
		if ( null === $gen ) {
			$gen = (string) get_option( self::GEN, '1' );
		}
		return $gen;
	}

	public static function flush() {
		update_option( self::GEN, (string) microtime( true ), true );
	}

	private static function key( $parts ) {
		return 'si_c_' . md5( wp_json_encode( array( SI_VERSION, self::gen(), get_locale(), $parts ) ) );
	}

	private static function read( $k ) {
		return self::persistent() ? wp_cache_get( $k, 'store-insights' ) : get_transient( $k );
	}

	private static function write( $k, $v, $ttl ) {
		if ( self::persistent() ) {
			wp_cache_set( $k, $v, 'store-insights', $ttl );
		} else {
			set_transient( $k, $v, $ttl );
		}
	}

	/**
	 * Returns the cached value, or calls $cb, stores and returns its result.
	 *
	 * @param mixed    $parts Everything the result depends on.
	 * @param int      $ttl   Seconds.
	 * @param callable $cb    Calculates the value.
	 * @param bool     $obey_bypass Whether the „Refresh“ link recalculates this value.
	 */
	public static function remember( $parts, $ttl, $cb, $obey_bypass = true ) {
		$k = self::key( $parts );
		if ( ! ( $obey_bypass && self::$bypass ) ) {
			$hit = self::read( $k );
			if ( is_array( $hit ) && array_key_exists( 'v', $hit ) ) {
				self::$from = (int) $hit['t'];
				return $hit['v'];
			}
		}
		$start = microtime( true );
		$value = call_user_func( $cb );
		self::write( $k, array( 'v' => $value, 't' => time() ), $ttl );
		self::$from = 0;
		if ( is_array( $parts ) && isset( $parts[0] ) && is_string( $parts[0] ) ) {
			self::note( 'calc:' . $parts[0], ( microtime( true ) - $start ) * 1000 );
		}
		return $value;
	}

	/** Captures printed HTML through the cache. */
	public static function html( $parts, $ttl, $cb ) {
		return self::remember( $parts, $ttl, function () use ( $cb ) {
			ob_start();
			call_user_func( $cb );
			return ob_get_clean();
		} );
	}

	/* ---------- Measurements for the „Load“ section ---------- */

	/**
	 * Remembers how long something took: count, average and slowest time.
	 * Called for a sample of the requests only, so measuring adds almost no load.
	 */
	public static function note( $what, $ms ) {
		$p = get_option( self::PERF, array() );
		$p = is_array( $p ) ? $p : array();
		$r = isset( $p[ $what ] ) && is_array( $p[ $what ] ) ? $p[ $what ] : array( 'n' => 0, 'sum' => 0.0, 'max' => 0.0 );
		if ( $r['n'] >= 500 ) { // keep it a moving average
			$r['sum'] = $r['sum'] / $r['n'] * 250;
			$r['n']   = 250;
		}
		$r['n']++;
		$r['sum'] += $ms;
		$r['max']  = max( (float) $r['max'], $ms );
		$r['last'] = $ms;
		$r['at']   = time();
		$p[ $what ] = $r;
		update_option( self::PERF, $p, false );
	}

	public static function stats() {
		$p = get_option( self::PERF, array() );
		return is_array( $p ) ? $p : array();
	}

	public static function reset_stats() {
		delete_option( self::PERF );
	}
}
