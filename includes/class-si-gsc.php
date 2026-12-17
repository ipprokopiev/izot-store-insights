<?php
defined( 'ABSPATH' ) || exit;

/**
 * Връзка с Google Search Console чрез „service account“ (JSON ключ от Google Cloud).
 * Всеки ден изтегля кликове, показвания и позиции по ден × страница × ключова дума.
 *
 * Google не подава ключовата дума при самото посещение, затова за отделен посетител
 * показваме „вероятните“ думи – тези, които най-често водят до страницата, на която е влязъл.
 */
class SI_GSC {

	const SCOPE = 'https://www.googleapis.com/auth/webmasters.readonly';

	public static function init() {
		add_action( 'si_gsc_cron', array( __CLASS__, 'sync' ) );
		add_action( 'admin_init', array( __CLASS__, 'schedule' ) );
	}

	public static function schedule() {
		$next = wp_next_scheduled( 'si_gsc_cron' );
		if ( self::is_connected() && ! $next ) {
			wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'daily', 'si_gsc_cron' );
		} elseif ( ! self::is_connected() && $next ) {
			wp_clear_scheduled_hook( 'si_gsc_cron' );
		}
	}

	/** Проверява и нормализира съдържанието на JSON ключа. */
	public static function parse_key( $json ) {
		$k = json_decode( (string) $json, true );
		if ( ! is_array( $k ) || empty( $k['client_email'] ) || empty( $k['private_key'] ) ) {
			return null;
		}
		if ( isset( $k['type'] ) && 'service_account' !== $k['type'] ) {
			return null; // напр. OAuth client JSON – не става за тази връзка
		}
		if ( false === strpos( (string) $k['private_key'], 'PRIVATE KEY' ) ) {
			return null;
		}
		return array(
			'client_email' => sanitize_email( $k['client_email'] ),
			'private_key'  => (string) $k['private_key'],
			'token_uri'    => ! empty( $k['token_uri'] ) ? esc_url_raw( $k['token_uri'] ) : 'https://oauth2.googleapis.com/token',
		);
	}

	public static function credentials() {
		return self::parse_key( get_option( 'si_gsc_key', '' ) );
	}

	public static function property() {
		return (string) SI_Settings::get( 'gsc_property' );
	}

	public static function is_connected() {
		return self::credentials() && self::property();
	}

	private static function b64url( $data ) {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
	}

	/** Подписан JWT (RS256) за размяна срещу access token. */
	public static function jwt( $cred, $now = null ) {
		$now    = $now ? $now : time();
		$header = self::b64url( wp_json_encode( array( 'alg' => 'RS256', 'typ' => 'JWT' ) ) );
		$claims = self::b64url( wp_json_encode( array(
			'iss'   => $cred['client_email'],
			'scope' => self::SCOPE,
			'aud'   => $cred['token_uri'],
			'iat'   => $now,
			'exp'   => $now + HOUR_IN_SECONDS,
		) ) );
		$key = openssl_pkey_get_private( $cred['private_key'] );
		if ( ! $key ) {
			return new WP_Error( 'si_gsc', __( 'The private key in the JSON file cannot be read.', 'store-insights' ) );
		}
		$signature = '';
		if ( ! openssl_sign( $header . '.' . $claims, $signature, $key, OPENSSL_ALGO_SHA256 ) ) {
			return new WP_Error( 'si_gsc', __( 'Signing the request to Google failed.', 'store-insights' ) );
		}
		return $header . '.' . $claims . '.' . self::b64url( $signature );
	}

	public static function token() {
		$cached = get_transient( 'si_gsc_token' );
		if ( $cached ) {
			return $cached;
		}
		$cred = self::credentials();
		if ( ! $cred ) {
			return new WP_Error( 'si_gsc', __( 'Google JSON key is missing.', 'store-insights' ) );
		}
		$jwt = self::jwt( $cred );
		if ( is_wp_error( $jwt ) ) {
			return $jwt;
		}
		$res = wp_remote_post( $cred['token_uri'], array(
			'timeout' => 15,
			'body'    => array(
				'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
				'assertion'  => $jwt,
			),
		) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( empty( $body['access_token'] ) ) {
			$msg = isset( $body['error_description'] ) ? $body['error_description'] : __( 'Google denied access.', 'store-insights' );
			return new WP_Error( 'si_gsc', 'Google: ' . $msg );
		}
		set_transient( 'si_gsc_token', $body['access_token'], 50 * MINUTE_IN_SECONDS );
		return $body['access_token'];
	}

	private static function api( $path, $body = null ) {
		$token = self::token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$args = array(
			'timeout' => 30,
			'method'  => null === $body ? 'GET' : 'POST',
			'headers' => array(
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		$res = wp_remote_request( 'https://www.googleapis.com/webmasters/v3/' . $path, $args );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( $code >= 400 ) {
			$msg = isset( $data['error']['message'] ) ? $data['error']['message'] : __( 'error ', 'store-insights' ) . $code;
			if ( 403 === $code ) {
				$msg .= __( ' – add the service account email as a user in Search Console.', 'store-insights' );
			}
			return new WP_Error( 'si_gsc', 'Search Console: ' . $msg );
		}
		return is_array( $data ) ? $data : array();
	}

	/** Свойствата в Search Console, до които ключът има достъп (кешира се за 10 мин.). */
	public static function sites() {
		$cached = get_transient( 'si_gsc_sites' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$data = self::api( 'sites' );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$sites = array();
		foreach ( isset( $data['siteEntry'] ) ? $data['siteEntry'] : array() as $entry ) {
			if ( 'siteUnverifiedUser' !== $entry['permissionLevel'] ) {
				$sites[] = $entry['siteUrl'];
			}
		}
		set_transient( 'si_gsc_sites', $sites, 10 * MINUTE_IN_SECONDS );
		return $sites;
	}

	/** Пълен адрес → път, както го пази тракерът („/produkt/chasha/“). */
	public static function url_to_path( $url ) {
		$path = wp_parse_url( $url, PHP_URL_PATH );
		return mb_substr( rawurldecode( $path ? $path : '/' ), 0, 500 );
	}

	/**
	 * Изтегля данните. Първия път – 90 дни назад, после последните 7 дни (Google допълва данните със закъснение).
	 */
	public static function sync( $days = 0 ) {
		global $wpdb;
		if ( ! self::is_connected() ) {
			return new WP_Error( 'si_gsc', __( 'Search Console is not connected.', 'store-insights' ) );
		}
		$days  = $days ? (int) $days : ( get_option( 'si_gsc_status' ) ? 7 : 90 );
		$start = gmdate( 'Y-m-d', time() - $days * DAY_IN_SECONDS );
		$end   = gmdate( 'Y-m-d', time() - DAY_IN_SECONDS );
		$site  = rawurlencode( self::property() );
		$rows  = array();

		for ( $page = 0; $page < 8; $page++ ) {
			$data = self::api( 'sites/' . $site . '/searchAnalytics/query', array(
				'startDate'  => $start,
				'endDate'    => $end,
				'dimensions' => array( 'date', 'page', 'query' ),
				'rowLimit'   => 25000,
				'startRow'   => $page * 25000,
			) );
			if ( is_wp_error( $data ) ) {
				update_option( 'si_gsc_status', array( 'time' => time(), 'rows' => 0, 'error' => $data->get_error_message() ), false );
				return $data;
			}
			$batch = isset( $data['rows'] ) ? $data['rows'] : array();
			$rows  = array_merge( $rows, $batch );
			if ( count( $batch ) < 25000 ) {
				break;
			}
		}

		$t = SI_Install::tables();
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$t['keywords']} WHERE day BETWEEN %s AND %s", $start, $end ) );

		foreach ( array_chunk( $rows, 500 ) as $chunk ) {
			$values = array();
			foreach ( $chunk as $r ) {
				$values[] = $wpdb->prepare(
					'(%s,%s,%s,%d,%d,%f)',
					$r['keys'][0],
					self::url_to_path( $r['keys'][1] ),
					mb_substr( (string) $r['keys'][2], 0, 191 ),
					(int) $r['clicks'],
					(int) $r['impressions'],
					(float) $r['position']
				);
			}
			$wpdb->query( "INSERT INTO {$t['keywords']} (day,page,query,clicks,impressions,position) VALUES " . implode( ',', $values ) ); // phpcs:ignore
		}

		$keep = gmdate( 'Y-m-d', time() - max( 90, (int) SI_Settings::get( 'retention_days' ) ) * DAY_IN_SECONDS );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$t['keywords']} WHERE day < %s", $keep ) );

		update_option( 'si_gsc_status', array( 'time' => time(), 'rows' => count( $rows ), 'error' => '' ), false );
		return count( $rows );
	}

	/** Най-вероятните ключови думи за дадена входна страница (последните 28 дни). */
	public static function probable_keywords( $path, $limit = 3 ) {
		static $cache = array();
		if ( ! self::is_connected() || '' === (string) $path ) {
			return array();
		}
		if ( isset( $cache[ $path ] ) ) {
			return $cache[ $path ];
		}
		global $wpdb;
		$t               = SI_Install::tables();
		$cache[ $path ] = $wpdb->get_col( $wpdb->prepare(
			"SELECT query FROM {$t['keywords']} WHERE page = %s AND day >= %s
			 GROUP BY query ORDER BY SUM(clicks) DESC, SUM(impressions) DESC LIMIT %d",
			$path,
			gmdate( 'Y-m-d', time() - 28 * DAY_IN_SECONDS ),
			$limit
		) );
		return $cache[ $path ];
	}

	/** HTML за „дошъл с …“: точната дума, ако я има, иначе вероятните от Search Console. */
	public static function keyword_html( $session ) {
		if ( ! empty( $session->keyword ) ) {
			return '<span class="si-kw">„' . esc_html( $session->keyword ) . '“</span>';
		}
		if ( 'organic' === $session->medium && 'google' === $session->source ) {
			$kws = self::probable_keywords( $session->landing_page );
			if ( $kws ) {
				return __( '<span class="si-kw si-kw-probable" title="According to Google Search Console for the landing page">likely: ', 'store-insights' ) . esc_html( implode( ', ', $kws ) ) . '</span>';
			}
		}
		return '';
	}
}
