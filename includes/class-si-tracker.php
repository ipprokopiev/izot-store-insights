<?php
defined( 'ABSPATH' ) || exit;

/**
 * Проследява посетители, сесии и прегледани страници.
 * Използва малък JS „beacon“, за да работи и при кеширани страници и да пропуска повечето ботове.
 */
class SI_Tracker {

	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'wp_ajax_si_track', array( __CLASS__, 'handle' ) );
		add_action( 'wp_ajax_nopriv_si_track', array( __CLASS__, 'handle' ) );

		// New sessions and logged-in visitors come here through admin-ajax.php. Record them right after the plugins
		// are loaded: the theme, page builders and the "init" work of every plugin are skipped (about 3 times lighter).
		if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() && isset( $_POST['action'] ) && 'si_track' === $_POST['action'] && ! has_filter( 'si_should_track' ) ) { // phpcs:ignore
			self::handle();
		}
	}

	/** User agents that are not people. The same list is in track.php and assets/tracker.js. */
	const BOT_UA = '/bot|crawl|spider|slurp|facebookexternalhit|headless|lighthouse|pingdom|monitor|curl|wget|python|scrapy|preview|phantom|selenium|puppeteer|playwright|gtmetrix|pagespeed|ptst|scan|okhttp|go-http|axios|node-fetch|java\\/|httpclient|libwww|feedfetcher|validator|archiver|transcoder|wordpress\\//i';

	public static function should_track_user() {
		if ( SI_Settings::get( 'exclude_admins' ) && is_user_logged_in() && current_user_can( 'manage_woocommerce' ) ) {
			return false;
		}
		return (bool) apply_filters( 'si_should_track', true );
	}

	/** Полезен бот от официалните списъци (когато е включено „не ги брой в статистиката“). */
	public static function is_listed_bot() {
		return SI_Settings::get( 'bots_exclude_stats' ) && class_exists( 'SI_Bots' ) && SI_Bots::is_good_bot();
	}

	public static function is_bot() {
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) : '';
		return strlen( $ua ) < 20 || (bool) preg_match( self::BOT_UA, $ua ); // real browsers always send a long user agent
	}

	public static function enqueue() {
		if ( ! self::should_track_user() ) {
			return;
		}
		wp_enqueue_script( 'si-tracker', SI_URL . 'assets/tracker.js', array(), SI_VERSION, true );
		wp_localize_script( 'si-tracker', 'SI_TRACK', array_merge(
			array(
				'ajax' => admin_url( 'admin-ajax.php' ),
				// Лек endpoint за страници в съществуваща сесия (виж track.php). Филтърът позволява да се изключи.
				// Logged-in users always need the full handler (track.php refuses them), so they skip the extra request.
				'fast' => apply_filters( 'si_fast_tracking', true ) && ! is_user_logged_in() ? SI_URL . 'track.php' : '',
			),
			self::page_context()
		) );
	}

	const PAGE_TYPES = array( 'home', 'search', 'shop', 'category', 'product', 'cart', 'checkout', 'thankyou', 'account', 'post', 'page', 'archive', '404', 'other' );

	/** Вид на страницата + ID на продукт/категория/страница (за фунията и отчета за продукти). */
	private static function page_context() {
		$type = 'other';
		$id   = 0;
		$wc   = function_exists( 'is_woocommerce' );
		if ( is_front_page() ) {
			$type = 'home';
		} elseif ( is_search() ) {
			$type = 'search';
		} elseif ( $wc && is_product() ) {
			$type = 'product';
			$id   = get_queried_object_id();
		} elseif ( $wc && ( is_product_category() || is_product_tag() ) ) {
			$type = 'category';
			$id   = get_queried_object_id();
		} elseif ( $wc && is_shop() ) {
			$type = 'shop';
		} elseif ( $wc && is_cart() ) {
			$type = 'cart';
		} elseif ( $wc && is_checkout() ) {
			$type = is_order_received_page() ? 'thankyou' : 'checkout';
		} elseif ( $wc && is_account_page() ) {
			$type = 'account';
		} elseif ( is_404() ) {
			$type = '404';
		} elseif ( is_singular( 'post' ) ) {
			$type = 'post';
			$id   = get_queried_object_id();
		} elseif ( is_page() ) {
			$type = 'page';
			$id   = get_queried_object_id();
		} elseif ( is_archive() ) {
			$type = 'archive';
		}
		return array(
			'type' => $type,
			'oid'  => (int) $id,
			'q'    => is_search() ? get_search_query( false ) : '',
			'qn'   => is_search() && isset( $GLOBALS['wp_query'] ) ? (int) $GLOBALS['wp_query']->found_posts : -1,
		);
	}

	public static function clean_id( $value ) {
		$value = is_string( $value ) ? strtolower( $value ) : '';
		return preg_match( '/^[a-f0-9]{32}$/', $value ) ? $value : '';
	}

	/** Идентификатор на посетителя от бисквитката si_vid (създава се, ако липсва и $create е true). */
	public static function visitor_id( $create = false ) {
		$vid = isset( $_COOKIE['si_vid'] ) ? self::clean_id( wp_unslash( $_COOKIE['si_vid'] ) ) : '';
		if ( ! $vid && $create ) {
			$vid = bin2hex( random_bytes( 16 ) );
			self::set_cookie( 'si_vid', $vid, 2 * YEAR_IN_SECONDS );
		}
		return $vid;
	}

	public static function set_cookie( $name, $value, $ttl ) {
		$_COOKIE[ $name ] = $value;
		if ( ! headers_sent() ) {
			setcookie( $name, $value, array(
				'expires'  => time() + $ttl,
				'path'     => '/',
				'secure'   => is_ssl(),
				'httponly' => false,
				'samesite' => 'Lax',
			) );
		}
	}

	private static function done() {
		status_header( 204 );
		exit;
	}

	public static function handle() {
		$start = microtime( true );
		if ( self::is_bot() || self::is_listed_bot() || ! self::should_track_user() || ( class_exists( 'SI_Block' ) && SI_Block::blocked_on_site() ) ) {
			self::done();
		}

		$vid = self::clean_id( isset( $_POST['vid'] ) ? wp_unslash( $_POST['vid'] ) : '' );
		$sid = self::clean_id( isset( $_POST['sid'] ) ? wp_unslash( $_POST['sid'] ) : '' );
		if ( ! $vid || ! $sid ) {
			self::done();
		}

		$url   = esc_url_raw( isset( $_POST['url'] ) ? wp_unslash( $_POST['url'] ) : '' );
		$parts = wp_parse_url( $url );
		$host  = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		if ( empty( $parts['host'] ) || strtolower( $parts['host'] ) !== strtolower( $host ) ) {
			self::done();
		}

		$path  = isset( $parts['path'] ) ? rawurldecode( $parts['path'] ) : '/';
		$path  = mb_substr( $path, 0, 500 );
		$query = array();
		if ( ! empty( $parts['query'] ) ) {
			parse_str( $parts['query'], $query );
		}

		$title  = mb_substr( sanitize_text_field( isset( $_POST['title'] ) ? wp_unslash( $_POST['title'] ) : '' ), 0, 255 );
		$ref    = esc_url_raw( isset( $_POST['ref'] ) ? wp_unslash( $_POST['ref'] ) : '' );
		$width  = isset( $_POST['w'] ) ? absint( $_POST['w'] ) : 0;
		$device = 0 === $width ? 'unknown' : ( $width < 768 ? 'mobile' : ( $width < 1024 ? 'tablet' : 'desktop' ) );
		$type   = isset( $_POST['type'] ) ? sanitize_key( $_POST['type'] ) : 'other';
		$type   = in_array( $type, self::PAGE_TYPES, true ) ? $type : 'other';
		$oid    = isset( $_POST['oid'] ) ? absint( $_POST['oid'] ) : 0;
		$search = mb_substr( sanitize_text_field( isset( $_POST['q'] ) ? wp_unslash( $_POST['q'] ) : '' ), 0, 191 );
		$found  = '' !== $search && isset( $_POST['qn'] ) && is_numeric( $_POST['qn'] ) ? max( -1, (int) $_POST['qn'] ) : -1;
		$now    = current_time( 'mysql', true );
		$uid    = get_current_user_id();

		global $wpdb;
		$t = SI_Install::tables();

		// Every match increments pageviews, so affected rows also tell us whether the session exists.
		$updated = $wpdb->query( $wpdb->prepare(
			"UPDATE {$t['sessions']} SET last_activity = %s, pageviews = pageviews + 1, current_path = %s, current_title = %s WHERE session_id = %s",
			$now, $path, $title, $sid
		) );
		if ( false === $updated ) {
			self::done();
		}
		if ( $updated ) {
			// The visitor row is touched only when someone logs in during the visit; "last seen" is set when a session starts.
			if ( $uid > 0 ) {
				$wpdb->query( $wpdb->prepare(
					"UPDATE {$t['visitors']} SET last_seen = %s, user_id = %d WHERE visitor_id = %s AND user_id <> %d",
					$now, $uid, $vid, $uid
				) );
			}
		} else {
			// Нова сесия: източник, геолокация и устройство се определят веднъж.
			$src  = self::classify( $ref, $query, $host );
			$geo  = SI_Geo::locate();
			$ua   = SI_Geo::parse_ua();
			$lang = substr( preg_replace( '/[^A-Za-z-]/', '', isset( $_POST['lang'] ) ? wp_unslash( $_POST['lang'] ) : '' ), 0, 20 );
			$scr  = substr( preg_replace( '/[^0-9x]/', '', isset( $_POST['scr'] ) ? wp_unslash( $_POST['scr'] ) : '' ), 0, 20 );

			$wpdb->query( $wpdb->prepare(
				"INSERT INTO {$t['visitors']} (visitor_id,user_id,first_seen,last_seen,source,medium,campaign,referrer,landing_page,device,country,city,browser,os)
				 VALUES (%s,%d,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s)
				 ON DUPLICATE KEY UPDATE last_seen = VALUES(last_seen), user_id = IF(VALUES(user_id) > 0, VALUES(user_id), user_id),
				   country = IF(VALUES(country) <> '', VALUES(country), country), city = IF(VALUES(city) <> '', VALUES(city), city),
				   device = VALUES(device), browser = VALUES(browser), os = VALUES(os)",
				$vid, $uid, $now, $now, $src['source'], $src['medium'], $src['campaign'], $src['referrer'], $path, $device,
				$geo['country'], $geo['city'], $ua['browser'], $ua['os']
			) );
			$returning = 1 === (int) $wpdb->rows_affected ? 0 : 1; // 1 = нов ред, 2 = съществуващ посетител

			$wpdb->query( $wpdb->prepare(
				"INSERT INTO {$t['sessions']} (session_id,visitor_id,started_at,last_activity,pageviews,source,medium,campaign,keyword,referrer,landing_page,device,country,region,city,browser,os,language,screen,is_returning,current_path,current_title,ip)
				 VALUES (%s,%s,%s,%s,1,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%d,%s,%s,%s)
				 ON DUPLICATE KEY UPDATE last_activity = VALUES(last_activity), pageviews = pageviews + 1, current_path = VALUES(current_path), current_title = VALUES(current_title)",
				$sid, $vid, $now, $now, $src['source'], $src['medium'], $src['campaign'], $src['keyword'], $src['referrer'], $path, $device,
				$geo['country'], $geo['region'], $geo['city'], $ua['browser'], $ua['os'], $lang, $scr, $returning, $path, $title,
				SI_Geo::ip_for_storage()
			) );
		}

		// A plain INSERT – $wpdb->insert() would first read the table's column list on every request.
		$wpdb->query( $wpdb->prepare(
			"INSERT INTO {$t['pageviews']} (visitor_id,session_id,path,title,page_type,object_id,search,search_results,created_at) VALUES (%s,%s,%s,%s,%s,%d,%s,%d,%s)",
			$vid, $sid, $path, $title, $type, $oid, $search, $found, $now
		) );

		// Time 1 of every 20 visits for Settings → Load on the server.
		if ( 0 === wp_rand( 0, 19 ) && class_exists( 'SI_Cache' ) ) {
			$req = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : $start;
			SI_Cache::note( $updated ? 'track_full_known' : 'track', ( microtime( true ) - $req ) * 1000 );
			SI_Cache::note( 'track_db', ( microtime( true ) - $start ) * 1000 );
		}

		self::done();
	}

	/**
	 * Определя източник/канал по UTM параметри, рекламни click-id и referrer.
	 */
	public static function classify( $ref, $query, $home_host ) {
		$clip = function ( $v, $len ) {
			return mb_substr( sanitize_text_field( (string) $v ), 0, $len );
		};

		$ref_host = $ref ? strtolower( (string) wp_parse_url( $ref, PHP_URL_HOST ) ) : '';
		$ref_host = preg_replace( '/^www\./', '', $ref_host );
		$own      = preg_replace( '/^www\./', '', strtolower( $home_host ) );
		$external = $ref_host && $ref_host !== $own;

		$out = array(
			'source'   => '(direct)',
			'medium'   => '(none)',
			'campaign' => isset( $query['utm_campaign'] ) ? $clip( $query['utm_campaign'], 191 ) : '',
			'keyword'  => isset( $query['utm_term'] ) ? $clip( $query['utm_term'], 191 ) : '',
			'referrer' => $external ? mb_substr( $ref, 0, 500 ) : '',
		);

		// Малкото търсачки, които още подават фразата в адреса (q, p, text, wd, query…).
		if ( '' === $out['keyword'] && $external ) {
			$rq = wp_parse_url( $ref, PHP_URL_QUERY );
			if ( $rq ) {
				parse_str( $rq, $rparams );
				foreach ( array( 'q', 'p', 'query', 'text', 'wd', 'k', 'searchfor' ) as $param ) {
					if ( ! empty( $rparams[ $param ] ) && is_string( $rparams[ $param ] ) ) {
						$out['keyword'] = $clip( $rparams[ $param ], 191 );
						break;
					}
				}
			}
		}

		if ( ! empty( $query['utm_source'] ) ) {
			$out['source'] = strtolower( $clip( $query['utm_source'], 100 ) );
			// ChatGPT and other assistants add utm_source=chatgpt.com (without utm_medium) to their links.
			if ( empty( $query['utm_medium'] ) && SI_AI::assistant( $out['source'] ) ) {
				$out['medium'] = 'ai';
				return $out;
			}
			$out['medium'] = ! empty( $query['utm_medium'] ) ? strtolower( $clip( $query['utm_medium'], 100 ) ) : 'campaign';
			return $out;
		}
		if ( ! empty( $query['gclid'] ) || ! empty( $query['gbraid'] ) || ! empty( $query['wbraid'] ) ) {
			return array_merge( $out, array( 'source' => 'google', 'medium' => 'cpc' ) );
		}
		if ( ! empty( $query['msclkid'] ) ) {
			return array_merge( $out, array( 'source' => 'bing', 'medium' => 'cpc' ) );
		}
		if ( ! empty( $query['fbclid'] ) ) {
			return array_merge( $out, array( 'source' => 'facebook', 'medium' => 'social' ) );
		}
		if ( ! $external ) {
			return $out;
		}

		// AI assistants first – gemini.google.com must not count as Google search.
		if ( $external && SI_AI::assistant( $ref_host ) ) {
			return array_merge( $out, array( 'source' => $ref_host, 'medium' => 'ai' ) );
		}

		$rules = array(
			'/^(mail|outlook|webmail)\./'                         => array( $ref_host, 'email' ),
			'/(^|\.)google\./'                                    => array( 'google', 'organic' ),
			'/(^|\.)bing\.com$/'                                  => array( 'bing', 'organic' ),
			'/(^|\.)yahoo\./'                                     => array( 'yahoo', 'organic' ),
			'/(^|\.)duckduckgo\.com$/'                            => array( 'duckduckgo', 'organic' ),
			'/(^|\.)yandex\./'                                    => array( 'yandex', 'organic' ),
			'/(^|\.)ecosia\.org$/'                                => array( 'ecosia', 'organic' ),
			'/(^|\.)(facebook\.com|fb\.com|fb\.me)$/'             => array( 'facebook', 'social' ),
			'/(^|\.)instagram\.com$/'                             => array( 'instagram', 'social' ),
			'/^(t\.co|twitter\.com|x\.com)$/'                     => array( 'twitter', 'social' ),
			'/(^|\.)(linkedin\.com|lnkd\.in)$/'                   => array( 'linkedin', 'social' ),
			'/(^|\.)pinterest\./'                                 => array( 'pinterest', 'social' ),
			'/(^|\.)tiktok\.com$/'                                => array( 'tiktok', 'social' ),
			'/(^|\.)(youtube\.com|youtu\.be)$/'                   => array( 'youtube', 'social' ),
			'/(^|\.)reddit\.com$/'                                => array( 'reddit', 'social' ),
			'/(^|\.)(chatgpt\.com|perplexity\.ai|claude\.ai)$/'   => array( $ref_host, 'ai' ),
		);
		foreach ( $rules as $pattern => $match ) {
			if ( preg_match( $pattern, $ref_host ) ) {
				return array_merge( $out, array( 'source' => $match[0], 'medium' => $match[1] ) );
			}
		}

		return array_merge( $out, array( 'source' => mb_substr( $ref_host, 0, 100 ), 'medium' => 'referral' ) );
	}
}
