<?php
defined( 'ABSPATH' ) || exit;

/**
 * Геолокация и разпознаване на браузър/ОС. IP адресът на посещението се пази според настройката „IP адреси“.
 *
 * Ред на източниците:
 *  1) заглавки от Cloudflare (CF-IPCountry; с „visitor location headers“ – и град/регион);
 *  2) ipinfo.io, ако е въведен токен (с безплатния план Lite – само държава; с Core/стар план – и град);
 *  3) вградената геолокация на WooCommerce (MaxMind при въведен ключ, иначе държава от услугите на WooCommerce).
 * Резултатът за даден IP се пази 7 дни в кеша, за да не се правят повторни заявки.
 */
class SI_Geo {

	/** Официалните мрежи на Cloudflare – само от тях приемаме заглавките CF-*. Може да се допълни с филтъра si_cloudflare_ranges. */
	const CF_RANGES = array(
		'173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
		'108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
		'162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
		'2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
		'2a06:98c0::/29', '2c0f:f248::/32',
	);

	public static function valid_ip( $ip ) {
		return is_string( $ip ) && false !== filter_var( trim( $ip ), FILTER_VALIDATE_IP );
	}

	public static function remote_addr() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? trim( (string) wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return self::valid_ip( $ip ) ? $ip : '';
	}

	/** Дали заявката идва през Cloudflare (и следователно заглавките CF-* са истински). */
	public static function behind_cloudflare() {
		static $result = null;
		if ( null !== $result ) {
			return $result;
		}
		$mode = (string) SI_Settings::get( 'ip_source' );
		if ( 'cloudflare' === $mode ) {
			$result = true;
		} elseif ( 'auto' === $mode || '' === $mode ) {
			$result = ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] )
				&& self::ip_match( self::remote_addr(), apply_filters( 'si_cloudflare_ranges', self::CF_RANGES ) );
		} else {
			$result = false;
		}
		return $result;
	}

	/**
	 * Истинският IP на посетителя според настройката „Откъде идва IP адресът“:
	 * auto – Cloudflare, ако заявката наистина е от Cloudflare, иначе REMOTE_ADDR; remote; cloudflare; xff (зад load balancer).
	 * Заглавки като X-Forwarded-For се приемат само при изрично избран режим, защото лесно се подправят.
	 */
	public static function client_ip() {
		static $ip = null;
		if ( null !== $ip ) {
			return $ip;
		}
		$mode = (string) SI_Settings::get( 'ip_source' );
		if ( 'xff' === $mode && ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
			foreach ( explode( ',', (string) wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) as $candidate ) {
				if ( self::valid_ip( $candidate ) ) {
					return $ip = trim( $candidate );
				}
			}
		}
		if ( self::behind_cloudflare() ) {
			$cf = isset( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ? trim( (string) wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) : '';
			if ( self::valid_ip( $cf ) ) {
				return $ip = $cf;
			}
		}
		return $ip = self::remote_addr();
	}

	/** IP за записване според настройката: целият, скрит (последната част) или нищо. */
	public static function ip_for_storage( $ip = null ) {
		$ip   = null === $ip ? self::client_ip() : $ip;
		$mode = (string) SI_Settings::get( 'ip_mode' );
		if ( 'off' === $mode || ! self::valid_ip( $ip ) ) {
			return '';
		}
		if ( 'masked' === $mode ) {
			return self::mask_ip( $ip );
		}
		return $ip;
	}

	/** 95.87.10.123 → 95.87.10.0; IPv6 – остават първите 3 групи (/48). */
	public static function mask_ip( $ip ) {
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return preg_replace( '/\.\d+$/', '.0', $ip );
		}
		$bin = inet_pton( $ip );
		return $bin ? inet_ntop( substr( $bin, 0, 6 ) . str_repeat( "\0", 10 ) ) : '';
	}

	/** Съвместимост със стария код. */
	public static function ip() {
		return self::client_ip();
	}

	/**
	 * Дали IP попада в списък с правила. Поддържа: точен адрес, CIDR (IPv4 и IPv6), диапазон „a - b“ и * в IPv4.
	 * $rules е масив или текст (по едно правило на ред; всичко след # е коментар).
	 */
	public static function ip_match( $ip, $rules ) {
		$bin = self::valid_ip( $ip ) ? inet_pton( trim( $ip ) ) : false;
		if ( false === $bin ) {
			return false;
		}
		foreach ( self::parse_rules( $rules ) as $rule ) {
			if ( self::rule_matches( $bin, $rule ) ) {
				return true;
			}
		}
		return false;
	}

	/** Разделя текст на правила, без коментари и празни редове. */
	public static function parse_rules( $rules ) {
		if ( ! is_array( $rules ) ) {
			$rules = preg_split( '/[\r\n,]+/', (string) $rules );
		}
		$out = array();
		foreach ( $rules as $line ) {
			$line = trim( preg_replace( '/#.*$/', '', (string) $line ) );
			if ( '' !== $line ) {
				$out[] = $line;
			}
		}
		return $out;
	}

	/** Валидно ли е правилото (за проверка при запазване). */
	public static function valid_rule( $rule ) {
		return null !== self::rule_bounds( $rule );
	}

	public static function rule_bounds_public( $rule ) {
		return self::rule_bounds( $rule );
	}

	/** Превръща правило в [начало, край] като двоични низове от inet_pton, или null. */
	private static function rule_bounds( $rule ) {
		$rule = trim( $rule );
		if ( false !== strpos( $rule, '/' ) ) {
			list( $net, $bits ) = array_map( 'trim', explode( '/', $rule, 2 ) );
			if ( ! self::valid_ip( $net ) || ! ctype_digit( $bits ) ) {
				return null;
			}
			$nb   = inet_pton( $net );
			$len  = strlen( $nb ) * 8;
			$bits = (int) $bits;
			if ( $bits > $len ) {
				return null;
			}
			$lo = $hi = '';
			for ( $i = 0; $i < strlen( $nb ); $i++ ) {
				$take = max( 0, min( 8, $bits - $i * 8 ) );
				$mask = $take ? ( 0xFF << ( 8 - $take ) ) & 0xFF : 0;
				$byte = ord( $nb[ $i ] );
				$lo  .= chr( $byte & $mask );
				$hi  .= chr( ( $byte & $mask ) | ( ~$mask & 0xFF ) );
			}
			return array( $lo, $hi );
		}
		if ( false !== strpos( $rule, '*' ) ) {
			$lo = str_replace( '*', '0', $rule );
			$hi = str_replace( '*', '255', $rule );
			return filter_var( $lo, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) && filter_var( $hi, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 )
				? array( inet_pton( $lo ), inet_pton( $hi ) ) : null;
		}
		if ( preg_match( '/^(.+?)\s*-\s*(.+)$/', $rule, $m ) && self::valid_ip( $m[1] ) && self::valid_ip( $m[2] ) ) {
			$lo = inet_pton( trim( $m[1] ) );
			$hi = inet_pton( trim( $m[2] ) );
			return strlen( $lo ) === strlen( $hi ) && strcmp( $lo, $hi ) <= 0 ? array( $lo, $hi ) : null;
		}
		return self::valid_ip( $rule ) ? array( inet_pton( $rule ), inet_pton( $rule ) ) : null;
	}

	private static function rule_matches( $bin, $rule ) {
		$b = self::rule_bounds( $rule );
		return $b && strlen( $b[0] ) === strlen( $bin ) && strcmp( $b[0], $bin ) <= 0 && strcmp( $bin, $b[1] ) <= 0;
	}

	private static function header( $key ) {
		return isset( $_SERVER[ $key ] ) ? sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) ) : '';
	}

	private static function clip( $geo ) {
		$cc = strtoupper( (string) $geo['country'] );
		return array(
			'country' => preg_match( '/^[A-Z]{2}$/', $cc ) && ! in_array( $cc, array( 'XX', 'T1', 'EU', 'AP' ), true ) ? $cc : '',
			'region'  => mb_substr( (string) $geo['region'], 0, 100 ),
			'city'    => mb_substr( (string) $geo['city'], 0, 100 ),
		);
	}

	/**
	 * @param bool        $force Търси държавата дори при изключена геолокация (нужно за блокирането по държави).
	 * @param string|null $ip    Конкретен IP (напр. за проверка от администратора); тогава заглавките на Cloudflare не се ползват.
	 */
	public static function locate( $force = false, $ip = null ) {
		$s   = SI_Settings::all();
		$out = array( 'country' => '', 'region' => '', 'city' => '' );
		if ( 'off' === $s['geo_provider'] && ! $force ) {
			return $out;
		}

		// 1) Cloudflare – само ако заявката наистина минава през Cloudflare.
		if ( null === $ip && self::behind_cloudflare() ) {
			$out = self::clip( array(
				'country' => self::header( 'HTTP_CF_IPCOUNTRY' ),
				'city'    => rawurldecode( self::header( 'HTTP_CF_IPCITY' ) ),
				'region'  => rawurldecode( self::header( 'HTTP_CF_REGION' ) ),
			) );
			if ( $out['country'] && ( $out['city'] || 'ipinfo' !== $s['geo_provider'] ) ) {
				return $out;
			}
		}

		$ip = null === $ip ? self::client_ip() : trim( $ip );
		if ( ! $ip || ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return $out;
		}

		$cache_key = 'si_geo_' . md5( $ip . wp_salt( 'nonce' ) );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		// 2) ipinfo.io (автоматично според плана на токена)
		if ( 'ipinfo' === $s['geo_provider'] && $s['geo_token'] ) {
			$found = self::ipinfo_lookup( $ip, self::clean_token( $s['geo_token'] ) );
			if ( $found ) {
				$out = $found;
			}
		}

		// 3) WooCommerce
		if ( ! $out['country'] && class_exists( 'WC_Geolocation' ) ) {
			$g   = WC_Geolocation::geolocate_ip( $ip, false, true );
			$out = self::clip( array(
				'country' => $g['country'] ?? '',
				'region'  => $g['state'] ?? '',
				'city'    => $g['city'] ?? '',
			) );
		}

		set_transient( $cache_key, $out, 7 * DAY_IN_SECONDS );
		return $out;
	}

	/* ---------- ipinfo.io ---------- */

	public static function ipinfo_modes() {
		return array(
		'lookup' => __( 'IPinfo Core/Plus – country, region and city', 'store-insights' ),
		'legacy' => __( 'legacy free IPinfo plan – country, region and city (up to 50,000 requests per month)', 'store-insights' ),
		'lite'   => __( 'IPinfo Lite – country only (free, unlimited requests)', 'store-insights' ),
		);
	}

	/** Приема токен или целия адрес от таблото на ipinfo (…?token=XXXX) и връща само токена. */
	public static function clean_token( $raw ) {
		$raw = trim( (string) $raw );
		if ( preg_match( '/[?&]token=([A-Za-z0-9]+)/', $raw, $m ) ) {
			return $m[1];
		}
		$raw = preg_replace( '/[^A-Za-z0-9]/', '', $raw );
		// Поправка на вече записан адрес без символите (напр. „httpsapiipinfoiolite8888token424fff…“).
		if ( preg_match( '/^https?.*ipinfo.*token([A-Za-z0-9]+)$/i', $raw, $m ) ) {
			return $m[1];
		}
		return $raw;
	}

	/** Разчита всеки от трите формата на отговор (Core/lookup, стария JSON и Lite). */
	public static function ipinfo_parse( $j ) {
		if ( ! is_array( $j ) ) {
			return null;
		}
		$geo     = isset( $j['geo'] ) && is_array( $j['geo'] ) ? $j['geo'] : $j;
		$country = '';
		foreach ( array( $geo['country_code'] ?? '', $j['country_code'] ?? '', $geo['country'] ?? '', $j['country'] ?? '' ) as $c ) {
			if ( is_string( $c ) && preg_match( '/^[A-Za-z]{2}$/', $c ) ) {
				$country = strtoupper( $c );
				break;
			}
		}
		if ( ! $country ) {
			return null;
		}
		return self::clip( array(
			'country' => $country,
			'region'  => sanitize_text_field( (string) ( $geo['region'] ?? '' ) ),
			'city'    => sanitize_text_field( (string) ( $geo['city'] ?? '' ) ),
		) );
	}

	/** Една заявка: масив при успех, false ако планът не позволява този адрес, null при друга грешка. */
	private static function ipinfo_request( $mode, $ip, $token ) {
		$urls = array(
			'lookup' => 'https://api.ipinfo.io/lookup/%s?token=%s',
			'legacy' => 'https://ipinfo.io/%s/json?token=%s',
			'lite'   => 'https://api.ipinfo.io/lite/%s?token=%s',
		);
		$res = wp_remote_get( sprintf( $urls[ $mode ], rawurlencode( $ip ), rawurlencode( $token ) ), array( 'timeout' => 3 ) );
		if ( is_wp_error( $res ) ) {
			return null;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( in_array( $code, array( 401, 403, 404 ), true ) ) {
			return false;
		}
		return 200 === $code ? self::ipinfo_parse( json_decode( wp_remote_retrieve_body( $res ), true ) ) : null;
	}

	/**
	 * Търси IP в ipinfo. Първия път открива кой адрес позволява планът (Core → стар безплатен → Lite) и го запомня;
	 * ако по-късно спре да работи (напр. изчерпан лимит), опитва следващия.
	 */
	public static function ipinfo_lookup( $ip, $token ) {
		$state = get_option( 'si_ipinfo_mode', array() );
		$modes = array_keys( self::ipinfo_modes() );
		if ( ! empty( $state['mode'] ) && ( $state['token'] ?? '' ) === md5( $token ) ) {
			$modes = array_merge( array( $state['mode'] ), array_diff( $modes, array( $state['mode'] ) ) );
		}
		foreach ( $modes as $mode ) {
			$r = self::ipinfo_request( $mode, $ip, $token );
			if ( is_array( $r ) ) {
				if ( ( $state['mode'] ?? '' ) !== $mode || ( $state['token'] ?? '' ) !== md5( $token ) ) {
					update_option( 'si_ipinfo_mode', array( 'mode' => $mode, 'token' => md5( $token ), 'checked' => time(), 'error' => '' ), false );
				}
				return $r;
			}
		}
		return null;
	}

	/** Проверка от настройките: открива плана и връща [режим, примерен резултат] или WP_Error. */
	public static function ipinfo_test( $token ) {
		delete_option( 'si_ipinfo_mode' );
		$r = self::ipinfo_lookup( '8.8.8.8', $token );
		if ( ! $r ) {
			update_option( 'si_ipinfo_mode', array( 'mode' => '', 'token' => md5( $token ), 'checked' => time(), 'error' => __( 'The token was not accepted by ipinfo.io. Check it in their dashboard.', 'store-insights' ) ), false );
			return new WP_Error( 'si_ipinfo', __( 'The token was not accepted by ipinfo.io.', 'store-insights' ) );
		}
		return array( get_option( 'si_ipinfo_mode', array() )['mode'] ?? '', $r );
	}

	/** Груб, но надежден разбор на User-Agent. */
	public static function parse_ua( $ua = null ) {
		$ua = null === $ua ? ( isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) : '' ) : $ua;

		$browsers = array(
			'/Edg(e|A|iOS)?\//'          => 'Edge',
			'/OPR\/|Opera/'              => 'Opera',
			'/SamsungBrowser/'           => 'Samsung Internet',
			'/YaBrowser/'                => 'Yandex',
			'/FxiOS|Firefox\//'          => 'Firefox',
			'/CriOS|Chrome\//'           => 'Chrome',
			'/Version\/[\d.]+.*Safari/'  => 'Safari',
		);
		$oses = array(
			'/iPhone|iPad|iPod/' => 'iOS',
			'/Android/'          => 'Android',
			'/Windows NT/'       => 'Windows',
			'/CrOS/'             => 'ChromeOS',
			'/Mac OS X|Macintosh/' => 'macOS',
			'/Linux/'            => 'Linux',
		);
		$browser = 'Друг';
		foreach ( $browsers as $re => $name ) {
			if ( preg_match( $re, $ua ) ) {
				$browser = $name;
				break;
			}
		}
		$os = 'Друга';
		foreach ( $oses as $re => $name ) {
			if ( preg_match( $re, $ua ) ) {
				$os = $name;
				break;
			}
		}
		return array( 'browser' => $browser, 'os' => $os );
	}

	/** Флаг-емоджи от двубуквен код. */
	public static function flag( $cc ) {
		$cc = strtoupper( (string) $cc );
		if ( ! preg_match( '/^[A-Z]{2}$/', $cc ) ) {
			return '';
		}
		return '&#' . ( 127397 + ord( $cc[0] ) ) . ';&#' . ( 127397 + ord( $cc[1] ) ) . ';';
	}

	public static function country_name( $cc ) {
		if ( ! $cc ) {
			return _x( 'Unknown', 'country', 'store-insights' );
		}
		$list = function_exists( 'WC' ) && WC()->countries ? WC()->countries->get_countries() : array();
		return isset( $list[ $cc ] ) ? html_entity_decode( $list[ $cc ], ENT_QUOTES, 'UTF-8' ) : $cc;
	}

	/** „🇧🇬 София, България“ (HTML, escape-нато). */
	public static function place_html( $cc, $city = '', $region = '' ) {
		if ( ! $cc ) {
			return __( '<span class="si-muted">unknown</span>', 'store-insights' );
		}
		$parts = array_filter( array( $city, $region && $region !== $city ? $region : '', self::country_name( $cc ) ) );
		return '<span class="si-flag">' . self::flag( $cc ) . '</span> ' . esc_html( implode( ', ', $parts ) );
	}
}
