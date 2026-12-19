<?php
defined( 'ABSPATH' ) || exit;

/**
 * Блокиране по държава и IP адрес.
 *
 * Обхват: целият сайт, или само покупките (количка, каса, добавяне в количката).
 * Никога не се блокират: вписани администратори/мениджъри на магазина, страницата за вход, wp-admin, WP-Cron и WP-CLI.
 * Аварийно изключване: define( 'IZOT_DISABLE_BLOCKING', true ); в wp-config.php.
 */
class SI_Block {

	const BOT_UA = '/Googlebot|Google-InspectionTool|AdsBot-Google|bingbot|Applebot|YandexBot/i';

	private static $verdict = false; // кеш за текущата заявка (false = още не е изчислено)

	public static function init() {
		$s = SI_Settings::all();
		if ( empty( $s['block_enabled'] ) || ( defined( 'IZOT_DISABLE_BLOCKING' ) && IZOT_DISABLE_BLOCKING ) ) {
			return;
		}
		if ( 'shop' === $s['block_scope'] ) {
			add_filter( 'woocommerce_add_to_cart_validation', array( __CLASS__, 'guard_add_to_cart' ), 1 );
			add_action( 'woocommerce_checkout_process', array( __CLASS__, 'guard_checkout' ), 1 );
			add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'guard_store_api' ), 1 );
			add_action( 'template_redirect', array( __CLASS__, 'guard_shop_pages' ), 1 );
		} else {
			add_action( 'init', array( __CLASS__, 'guard_site' ), 1 );
		}
	}

	private static function exempt() {
		if ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return true;
		}
		$script = isset( $_SERVER['SCRIPT_NAME'] ) ? basename( (string) wp_unslash( $_SERVER['SCRIPT_NAME'] ) ) : '';
		if ( 'wp-login.php' === $script || ( is_admin() && ! wp_doing_ajax() ) ) {
			return true; // входът и таблото остават достъпни – администраторът не може да се заключи
		}
		return is_user_logged_in() && current_user_can( 'manage_woocommerce' );
	}

	/**
	 * Решение за IP: null = разрешен, иначе array( причина, държава ).
	 * Причини: ip, country, unknown.
	 */
	public static function verdict( $ip = null, $settings = null ) {
		$s    = $settings ? $settings : SI_Settings::all();
		$test = null !== $ip;
		$ip   = $test ? trim( $ip ) : SI_Geo::client_ip();
		if ( ! SI_Geo::valid_ip( $ip ) ) {
			return null;
		}
		if ( SI_Geo::ip_match( $ip, $s['allow_ips'] ) ) {
			return null;
		}
		// Полезните ботове от официалните списъци не се блокират – нито по държава, нито по IP.
		if ( ! empty( $s['block_allow_bots'] ) && SI_Bots::match( $ip ) ) {
			return null;
		}
		if ( SI_Geo::ip_match( $ip, $s['block_ips'] ) ) {
			return array( 'ip', '' );
		}
		$countries = (array) $s['block_countries'];
		if ( ! $countries ) {
			return null; // празен списък = няма правило по държави (и в режим „разреши само“ – иначе би блокирал всички)
		}
		if ( ! empty( $s['block_allow_bots'] ) && self::is_verified_bot( $ip, $test ) ) {
			return null;
		}
		$geo = SI_Geo::locate( true, $test ? $ip : null );
		$cc  = $geo['country'];
		if ( ! $cc ) {
			// Частни/локални адреси никога не се блокират като „неизвестни“.
			$public = filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
			return ( ! empty( $s['block_unknown'] ) && $public ) ? array( 'unknown', '' ) : null;
		}
		$listed = in_array( $cc, $countries, true );
		$blocked = 'allow' === $s['country_mode'] ? ! $listed : $listed;
		return $blocked ? array( 'country', $cc ) : null;
	}

	/** For the visit recorder: true when the whole site is blocked for this visitor (the visit would get a 403 page). */
	public static function blocked_on_site() {
		$s = SI_Settings::all();
		if ( empty( $s['block_enabled'] ) || 'shop' === $s['block_scope'] || ( defined( 'IZOT_DISABLE_BLOCKING' ) && IZOT_DISABLE_BLOCKING ) ) {
			return false;
		}
		return (bool) self::current_verdict();
	}

	private static function current_verdict() {
		if ( false === self::$verdict ) {
			self::$verdict = self::exempt() ? null : self::verdict();
		}
		return self::$verdict;
	}

	/**
	 * Проверен робот на търсачка: User-Agent + обратен DNS + прав DNS (както препоръчват Google и Bing).
	 * Резултатът се пази 1 ден за всеки IP.
	 */
	public static function is_verified_bot( $ip, $ignore_ua = false ) {
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) : '';
		if ( ! $ignore_ua && ! preg_match( self::BOT_UA, $ua ) ) {
			return false;
		}
		$key    = 'si_bot_' . md5( $ip );
		$cached = get_transient( $key );
		if ( false !== $cached ) {
			return 'yes' === $cached;
		}
		$host = gethostbyaddr( $ip );
		$ok   = false;
		if ( $host && $host !== $ip && preg_match( '/\.(googlebot\.com|google\.com|googleusercontent\.com|search\.msn\.com|applebot\.apple\.com|yandex\.(ru|net|com))$/i', $host ) ) {
			$forward = function_exists( 'dns_get_record' ) ? @dns_get_record( $host, DNS_A | DNS_AAAA ) : array(); // phpcs:ignore
			foreach ( (array) $forward as $rec ) {
				$addr = isset( $rec['ip'] ) ? $rec['ip'] : ( isset( $rec['ipv6'] ) ? $rec['ipv6'] : '' );
				if ( $addr && inet_pton( $addr ) === inet_pton( $ip ) ) {
					$ok = true;
					break;
				}
			}
		}
		set_transient( $key, $ok ? 'yes' : 'no', DAY_IN_SECONDS );
		return $ok;
	}

	/* ---------- Пазачи ---------- */

	public static function guard_site() {
		$v = self::current_verdict();
		if ( $v ) {
			self::deny( $v );
		}
	}

	public static function guard_shop_pages() {
		if ( ( is_cart() || is_checkout() ) && ( $v = self::current_verdict() ) ) {
			self::deny( $v );
		}
	}

	public static function guard_add_to_cart( $passed ) {
		if ( $passed && ( $v = self::current_verdict() ) ) {
			self::log( $v );
			wc_add_notice( self::message(), 'error' );
			return false;
		}
		return $passed;
	}

	public static function guard_checkout() {
		if ( $v = self::current_verdict() ) {
			self::log( $v );
			wc_add_notice( self::message(), 'error' );
		}
	}

	public static function guard_store_api() {
		if ( ( $v = self::current_verdict() ) && class_exists( '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException' ) ) {
			self::log( $v );
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'si_blocked', self::message(), 403 );
		}
	}

	public static function message() {
		$m = trim( (string) SI_Settings::get( 'block_message' ) );
		return $m ? $m : SI_Settings::defaults()['block_message'];
	}

	/** Записва блокирания опит: по един ред на IP за всеки час (брояч), за да не натоварва базата при атака. */
	public static function log( $verdict ) {
		global $wpdb;
		$t    = SI_Install::tables();
		$ip   = SI_Geo::client_ip();
		$now  = current_time( 'mysql', true );
		$hour = gmdate( 'Y-m-d H:00:00' );
		$path = isset( $_SERVER['REQUEST_URI'] ) ? mb_substr( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), 0, 255 ) : '';
		$wpdb->query( $wpdb->prepare(
			"INSERT INTO {$t['blocklog']} (hour,ip,country,reason,path,hits,last_at) VALUES (%s,%s,%s,%s,%s,1,%s)
			 ON DUPLICATE KEY UPDATE hits = hits + 1, last_at = VALUES(last_at), path = VALUES(path), reason = VALUES(reason), country = VALUES(country)",
			$hour, $ip, $verdict[1], $verdict[0], $path, $now
		) );
	}

	private static function deny( $verdict ) {
		self::log( $verdict );
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );

		$redirect = esc_url_raw( (string) SI_Settings::get( 'block_redirect' ) );
		$own      = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( $redirect && wp_parse_url( $redirect, PHP_URL_HOST ) && wp_parse_url( $redirect, PHP_URL_HOST ) !== $own && ! wp_doing_ajax() ) {
			wp_redirect( $redirect, 302, 'IZOT Insights' ); // phpcs:ignore WordPress.Security.SafeRedirect – външен адрес по избор на администратора
			exit;
		}

		status_header( 403 );
		if ( wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( isset( $_SERVER['REQUEST_URI'] ) && false !== strpos( (string) $_SERVER['REQUEST_URI'], '/wp-json/' ) ) ) {
			header( 'Content-Type: application/json; charset=utf-8' );
			echo wp_json_encode( array( 'code' => 'si_blocked', 'message' => self::message() ) );
			exit;
		}

		header( 'Content-Type: text/html; charset=utf-8' );
		$site = get_bloginfo( 'name' );
		echo '<!doctype html><html lang="bg"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">'
			. '<title>' . esc_html( $site ) . '</title><style>'
			. 'body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;background:#f6f7f7;color:#1d2327;padding:24px;box-sizing:border-box}'
			. 'main{max-width:460px;text-align:center;background:#fff;border:1px solid #e4e6ea;border-radius:12px;padding:32px 28px}'
			. 'h1{font-size:20px;margin:0 0 12px}p{line-height:1.55;margin:0;color:#50575e;white-space:pre-line}'
			. '</style></head><body><main><h1>' . esc_html( $site ) . '</h1><p>' . esc_html( self::message() ) . '</p></main></body></html>';
		exit;
	}

	public static function cleanup() {
		global $wpdb;
		$t = SI_Install::tables();
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$t['blocklog']} WHERE hour < %s LIMIT 5000", gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ) );
	}
}
