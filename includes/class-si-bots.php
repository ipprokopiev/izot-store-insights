<?php
defined( 'ABSPATH' ) || exit;

/**
 * Полезни ботове: официалните списъци с IP адреси, които Google, Bing, Apple, DuckDuckGo, OpenAI и Perplexity публикуват.
 * Списъците се изтеглят всеки ден. Ботовете от тях не се блокират и не влизат в статистиката.
 *
 * Обхватите се пазят компактно (двоично: начало, край, източник) и се търсят с двоично търсене,
 * така че проверката на всяка заявка е бърза дори при хиляди обхвата.
 */
class SI_Bots {

	const OPTION = 'si_bot_ranges'; // компактни обхвати + състояние
	const RAW    = 'si_bot_raw';     // суровите CIDR списъци по източник (за повторно сглобяване без мрежа)

	private static $data  = null;
	private static $cache = array();

	public static function sources() {
		$g = 'https://developers.google.com/static/crawling/ipranges/';
		return array(
			'google'          => array( 'name' => 'Googlebot', 'group' => 'search', 'url' => $g . 'common-crawlers.json' ),
			'google_special'  => array( 'name' => __( 'Google – special (AdsBot, Merchant Center…)', 'store-insights' ), 'group' => 'search', 'url' => $g . 'special-crawlers.json' ),
			'google_fetchers' => array( 'name' => __( 'Google – on request (Site Verifier, Feedfetcher…)', 'store-insights' ), 'group' => 'search', 'url' => $g . 'user-triggered-fetchers-google.json' ),
			'bing'            => array( 'name' => 'Bingbot (Bing, Copilot, Yahoo)', 'group' => 'search', 'url' => 'https://www.bing.com/toolbox/bingbot.json' ),
			'apple'           => array( 'name' => 'Applebot (Siri, Spotlight)', 'group' => 'search', 'url' => 'https://search.developer.apple.com/applebot.json' ),
			'duckduckgo'      => array( 'name' => 'DuckDuckBot', 'group' => 'search', 'url' => 'https://duckduckgo.com/duckduckbot.json' ),
			'google_agents'   => array( 'name' => __( 'Google – agents acting for a user', 'store-insights' ), 'group' => 'ai', 'url' => $g . 'user-triggered-agents.json' ),
			'openai_search'   => array( 'name' => __( 'OAI-SearchBot (ChatGPT search)', 'store-insights' ), 'group' => 'ai', 'url' => 'https://openai.com/searchbot.json' ),
			'openai_user'     => array( 'name' => __( 'ChatGPT-User (when a user opens a link)', 'store-insights' ), 'group' => 'ai', 'url' => 'https://openai.com/chatgpt-user.json' ),
			'perplexity'      => array( 'name' => 'PerplexityBot', 'group' => 'ai', 'url' => 'https://www.perplexity.com/perplexitybot.json' ),
			'perplexity_user' => array( 'name' => 'Perplexity-User', 'group' => 'ai', 'url' => 'https://www.perplexity.com/perplexity-user.json' ),
			'gptbot'          => array( 'name' => __( 'GPTBot (training OpenAI models)', 'store-insights' ), 'group' => 'training', 'url' => 'https://openai.com/gptbot.json' ),
		);
	}

	public static function groups() {
		return array(
			'search'   => array( __( 'Search engines', 'store-insights' ), __( 'They index the site – they decide whether people find you in Google, Bing and Apple.', 'store-insights' ) ),
			'ai'       => array( __( 'AI search and assistants', 'store-insights' ), __( 'They show the site in ChatGPT, Perplexity and Gemini answers and send visitors.', 'store-insights' ) ),
			'training' => array( __( 'AI training', 'store-insights' ), __( 'They collect text to train models. They do not send visitors – optional.', 'store-insights' ) ),
		);
	}

	public static function default_enabled() {
		return array_values( array_diff( array_keys( self::sources() ), array( 'gptbot' ) ) );
	}

	public static function init() {
		add_action( 'si_bots_cron', array( __CLASS__, 'refresh' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
		add_action( 'template_redirect', array( __CLASS__, 'log_hit' ), 0 );
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( 'si_bots_cron' ) ) {
			// Първото изтегляне – след минута, после всеки ден.
			wp_schedule_event( time() + ( self::data() ? DAY_IN_SECONDS : MINUTE_IN_SECONDS ), 'daily', 'si_bots_cron' );
		}
	}

	/* ---------- Изтегляне и сглобяване ---------- */

	/** Извлича всички CIDR/IP стойности от JSON (ipv4Prefix, ipv6Prefix или произволен низ, който е валиден обхват). */
	public static function parse( $json ) {
		$data = is_string( $json ) ? json_decode( $json, true ) : $json;
		$out  = array();
		$walk = function ( $node ) use ( &$walk, &$out ) {
			if ( is_array( $node ) ) {
				foreach ( $node as $v ) {
					$walk( $v );
				}
			} elseif ( is_string( $node ) && strlen( $node ) <= 64 && preg_match( '#^[0-9a-fA-F:.]+(/\d{1,3})?$#', $node ) && SI_Geo::valid_rule( $node ) ) {
				$out[] = $node;
			}
		};
		$walk( $data );
		return array_values( array_unique( $out ) );
	}

	/**
	 * Изтегля списъците. $only – само тези източници (напр. новоизбрани); иначе всички включени.
	 * При неуспех за даден източник се пази предишният му списък.
	 */
	public static function refresh( $only = null ) {
		$enabled = (array) SI_Settings::get( 'bot_sources' );
		$raw     = get_option( self::RAW, array() );
		$raw     = is_array( $raw ) ? $raw : array();
		$state   = get_option( self::OPTION, array() );
		$status  = isset( $state['sources'] ) && is_array( $state['sources'] ) ? $state['sources'] : array();

		foreach ( self::sources() as $id => $src ) {
			if ( ! in_array( $id, $enabled, true ) || ( is_array( $only ) && ! in_array( $id, $only, true ) ) ) {
				continue;
			}
			$res  = wp_remote_get( $src['url'], array( 'timeout' => 15, 'user-agent' => 'IZOT Insights/' . SI_VERSION . '; ' . home_url() ) );
			$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
			$list = 200 === $code ? self::parse( wp_remote_retrieve_body( $res ) ) : array();

			if ( $list ) {
				$raw[ $id ]    = $list;
				$status[ $id ] = array( 'count' => count( $list ), 'updated' => time(), 'error' => '' );
			} else {
				$status[ $id ] = array(
					'count'   => isset( $raw[ $id ] ) ? count( $raw[ $id ] ) : 0,
					'updated' => isset( $status[ $id ]['updated'] ) ? $status[ $id ]['updated'] : 0,
					'error'   => is_wp_error( $res ) ? $res->get_error_message() : ( $code ? __( 'response ', 'store-insights' ) . $code : __( 'empty list', 'store-insights' ) ),
				);
			}
		}
		update_option( self::RAW, $raw, false );
		self::build( $raw, $status );
		return $status;
	}

	/** Сглобява компактните обхвати от суровите списъци за включените източници (без мрежа). */
	public static function build( $raw = null, $status = null ) {
		$raw     = null === $raw ? (array) get_option( self::RAW, array() ) : $raw;
		$state   = get_option( self::OPTION, array() );
		$status  = null === $status ? ( isset( $state['sources'] ) ? (array) $state['sources'] : array() ) : $status;
		$enabled = (array) SI_Settings::get( 'bot_sources' );
		$ids     = array_keys( self::sources() );

		$ranges = array( 4 => array(), 16 => array() );
		foreach ( $ids as $idx => $id ) {
			if ( empty( $raw[ $id ] ) || ! in_array( $id, $enabled, true ) ) {
				continue;
			}
			foreach ( $raw[ $id ] as $rule ) {
				$b = SI_Geo::rule_bounds_public( $rule );
				if ( $b ) {
					$ranges[ strlen( $b[0] ) ][] = array( $b[0], $b[1], $idx );
				}
			}
		}

		$packed = array();
		foreach ( $ranges as $len => $list ) {
			usort( $list, function ( $a, $b ) {
				return strcmp( $a[0], $b[0] );
			} );
			// Сливане на застъпващи се обхвати – нужно за двоичното търсене.
			$merged = array();
			foreach ( $list as $r ) {
				$last = count( $merged ) - 1;
				if ( $last >= 0 && strcmp( $r[0], $merged[ $last ][1] ) <= 0 ) {
					if ( strcmp( $r[1], $merged[ $last ][1] ) > 0 ) {
						$merged[ $last ][1] = $r[1];
					}
				} else {
					$merged[] = $r;
				}
			}
			$bin = '';
			foreach ( $merged as $r ) {
				$bin .= $r[0] . $r[1] . chr( $r[2] );
			}
			$packed[ $len ] = base64_encode( $bin );
		}

		$data = array(
			'v4'      => $packed[4],
			'v6'      => $packed[16],
			'ids'     => $ids,
			'sources' => $status,
			'built'   => time(),
		);
		update_option( self::OPTION, $data, true ); // read on every page view (bot check)
		self::$data  = null;
		self::$cache = array();
		return $data;
	}

	private static function data() {
		if ( null === self::$data ) {
			$d = get_option( self::OPTION, array() );
			if ( is_array( $d ) && isset( $d['v4'] ) ) {
				$d['bin4']  = (string) base64_decode( $d['v4'] );
				$d['bin16'] = (string) base64_decode( $d['v6'] );
				self::$data = $d;
			} else {
				self::$data = false;
			}
		}
		return self::$data;
	}

	/** ID на източника, ако IP-то е на полезен бот; иначе null. */
	public static function match( $ip ) {
		if ( isset( self::$cache[ $ip ] ) ) {
			return self::$cache[ $ip ] ? self::$cache[ $ip ] : null;
		}
		$d   = self::data();
		$bin = SI_Geo::valid_ip( $ip ) ? inet_pton( trim( $ip ) ) : false;
		$hit = '';
		if ( $d && false !== $bin ) {
			$len  = strlen( $bin );
			$hay  = 4 === $len ? $d['bin4'] : $d['bin16'];
			$size = $len * 2 + 1;
			$n    = (int) ( strlen( $hay ) / $size );
			$lo   = 0;
			$hi   = $n - 1;
			$pos  = -1;
			while ( $lo <= $hi ) { // последният обхват с начало <= IP
				$mid = ( $lo + $hi ) >> 1;
				if ( strcmp( substr( $hay, $mid * $size, $len ), $bin ) <= 0 ) {
					$pos = $mid;
					$lo  = $mid + 1;
				} else {
					$hi = $mid - 1;
				}
			}
			if ( $pos >= 0 && strcmp( $bin, substr( $hay, $pos * $size + $len, $len ) ) <= 0 ) {
				$idx = ord( $hay[ $pos * $size + 2 * $len ] );
				$hit = isset( $d['ids'][ $idx ] ) ? $d['ids'][ $idx ] : 'bot';
			}
		}
		self::$cache[ $ip ] = $hit;
		return $hit ? $hit : null;
	}

	public static function is_good_bot( $ip = null ) {
		return null !== self::match( null === $ip ? SI_Geo::client_ip() : $ip );
	}

	public static function status() {
		$d = get_option( self::OPTION, array() );
		return isset( $d['sources'] ) && is_array( $d['sources'] ) ? $d['sources'] : array();
	}

	/* ---------- Брояч на обхождането ---------- */

	public static function log_hit() {
		$id = self::match( SI_Geo::client_ip() );
		if ( ! $id ) {
			return;
		}
		global $wpdb;
		$t    = SI_Install::tables();
		$path = isset( $_SERVER['REQUEST_URI'] ) ? mb_substr( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), 0, 255 ) : '';
		$wpdb->query( $wpdb->prepare(
			"INSERT INTO {$t['botlog']} (day,source,hits,last_path,last_at) VALUES (%s,%s,1,%s,%s)
			 ON DUPLICATE KEY UPDATE hits = hits + 1, last_path = VALUES(last_path), last_at = VALUES(last_at)",
			gmdate( 'Y-m-d' ), $id, $path, current_time( 'mysql', true )
		) );
		SI_AI::log_page( $id );
	}

	public static function cleanup() {
		global $wpdb;
		$t = SI_Install::tables();
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$t['botlog']} WHERE day < %s", gmdate( 'Y-m-d', time() - 90 * DAY_IN_SECONDS ) ) );
	}
}
