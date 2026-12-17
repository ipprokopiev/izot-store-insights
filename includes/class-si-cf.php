<?php
defined( 'ABSPATH' ) || exit;

/**
 * Cloudflare WAF: sends the blocked addresses and countries as ONE custom rule, so bots are stopped before they reach the site.
 * Moved here from the separate plugin “IZOT Insights – Bot protection (Cloudflare)” 1.1.0.
 * Same option (izic_settings) and the same rule ref in Cloudflare, so the saved token and the existing rule keep working.
 * The admin screen is Settings → Bot protection (trait SI_Admin_Shield).
 */
final class SI_CF {

	const OPT      = 'izic_settings';
	const REF      = 'izot_insights_block';
	const API      = 'https://api.cloudflare.com/client/v4';
	const PHASE    = 'http_request_firewall_custom';
	const MAX_EXPR = 3900;
	const OLD_SLUG = 'izot-insights-cloudflare';

	public static function init() {
		add_action( 'admin_post_izic_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_izic_sync', array( __CLASS__, 'manual_sync' ) );
		add_action( 'admin_post_izic_ip', array( __CLASS__, 'ip_action' ) );
		add_action( 'admin_post_izic_analyze', array( __CLASS__, 'analyze_action' ) );
		add_action( 'admin_post_izic_upload', array( __CLASS__, 'upload_action' ) );
		add_action( 'admin_post_izic_apply', array( __CLASS__, 'apply_action' ) );
		add_action( 'admin_post_izic_unapply', array( __CLASS__, 'unapply_action' ) );
		add_action( 'update_option_' . SI_Settings::OPTION, array( __CLASS__, 'on_si_change' ), 10, 2 );
		add_action( 'add_option_' . SI_Settings::OPTION, array( __CLASS__, 'on_si_add' ), 10, 2 );
		add_action( 'izic_sync_event', array( __CLASS__, 'sync' ) );
		add_action( 'admin_init', array( __CLASS__, 'old_page_redirect' ) );
		SI_Limiter::init();
	}

	/** The old “Bot protection” page (admin.php?page=izot-insights-cloudflare) now opens in Settings. */
	public static function old_page_redirect() {
		if ( isset( $_GET['page'] ) && self::OLD_SLUG === $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification
			wp_safe_redirect( self::page_url() );
			exit;
		}
	}

	/* ---------- Settings ---------- */

	public static function settings() {
		$s = get_option( self::OPT, array() );
		return wp_parse_args( is_array( $s ) ? $s : array(), array(
			// Cloudflare
			'enabled'       => 0,
			'token'         => '',
			'zone_id'       => '',
			'action'        => 'block',   // block | managed_challenge
			'countries'     => 1,
			'last_sync'     => 0,
			'last_error'    => '',
			'last_info'     => '',
			// Counting and automatic blocking
			'count_enabled' => 1,
			'monitor_only'  => 1,         // monitoring only – by default, until the limits are chosen
			'short_limit'   => 300,
			'short_minutes' => 5,
			'long_limit'    => 3000,
			'long_hours'    => 24,
			'ladder'        => '1h, 1d, 7d, 30d',
			'reset_days'    => 30,
			'allow_bots'    => 1,
			'whitelist'     => '',
			// Server log analysis
			'count_source'    => 'log',   // log = from the access log in cron (no database write per request) | php = on every request
			'analyze_enabled' => 1,
			'analyze_hours'   => 24,
			'min_pattern'     => 200,
			'ip_threshold'    => 500,
			'log_path'        => '',
		) );
	}

	private static function put( $changes ) {
		update_option( self::OPT, array_merge( self::settings(), $changes ), true ); // read on every request by the limiter
	}

	public static function page_url( $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => 'store-insights', 'tab' => 'settings', 'section' => 'shield' ), $args ), admin_url( 'admin.php' ) );
	}

	/* ---------- Building the rule ---------- */

	/** Turns an Insights line (IP, CIDR, 1.2.3.*) into a Cloudflare value, or null. */
	public static function to_cf_ip( $rule ) {
		$rule = trim( preg_replace( '/#.*$/', '', (string) $rule ) );
		if ( '' === $rule ) {
			return null;
		}
		if ( false !== strpos( $rule, '*' ) ) {
			$parts = explode( '.', $rule );
			if ( 4 !== count( $parts ) ) {
				return null;
			}
			$stars = 0;
			foreach ( $parts as $i => $p ) {
				if ( '*' === $p ) {
					$stars++;
					$parts[ $i ] = '0';
				} elseif ( $stars ) {
					return null;
				}
			}
			$ip = implode( '.', $parts );
			return filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) && $stars < 4 ? $ip . '/' . ( 32 - 8 * $stars ) : null;
		}
		if ( false !== strpos( $rule, '/' ) ) {
			list( $net, $bits ) = array_map( 'trim', explode( '/', $rule, 2 ) );
			if ( ! filter_var( $net, FILTER_VALIDATE_IP ) || ! ctype_digit( $bits ) ) {
				return null;
			}
			$max = false !== strpos( $net, ':' ) ? 128 : 32;
			return (int) $bits <= $max ? $net . '/' . (int) $bits : null;
		}
		return filter_var( $rule, FILTER_VALIDATE_IP ) ? $rule : null;
	}

	private static function ip_list( $text, &$skipped = array() ) {
		$out = array();
		foreach ( preg_split( '/[\r\n,]+/', (string) $text ) as $line ) {
			$clean = trim( preg_replace( '/#.*$/', '', $line ) );
			if ( '' === $clean ) {
				continue;
			}
			$cf = self::to_cf_ip( $clean );
			if ( $cf ) {
				$out[] = $cf;
			} else {
				$skipped[] = $clean;
			}
		}
		return array_values( array_unique( $out ) );
	}

	private static function path_of( $url ) {
		$p = wp_parse_url( $url, PHP_URL_PATH );
		return $p ? '/' . trim( $p, '/' ) : '';
	}

	/**
	 * The Cloudflare expression: the manual blocks from Insights + the automatic ones.
	 * Returns array( expression|null, info, counts ).
	 */
	public static function build_expression( $si = null, $opts = null, $auto = null ) {
		$si      = null === $si ? SI_Settings::all() : $si;
		$opts    = null === $opts ? self::settings() : $opts;
		// In monitor mode the automatic offences get no end time, so only real (and manual) blocks stay here.
		$auto    = null === $auto ? SI_Limiter::active_ips() : $auto;
		$skipped = array();
		$manual  = ! empty( $si['block_enabled'] ) ? self::ip_list( isset( $si['block_ips'] ) ? $si['block_ips'] : '', $skipped ) : array();
		$allow   = self::ip_list( ( isset( $si['allow_ips'] ) ? $si['allow_ips'] : '' ) . "\n" . $opts['whitelist'] );

		$countries = array();
		if ( ! empty( $si['block_enabled'] ) && ! empty( $opts['countries'] ) && ! empty( $si['block_countries'] ) && is_array( $si['block_countries'] ) ) {
			foreach ( $si['block_countries'] as $cc ) {
				$cc = strtoupper( (string) $cc );
				if ( preg_match( '/^[A-Z]{2}$/', $cc ) ) {
					$countries[] = '"' . $cc . '"';
				}
			}
		}
		$country_part = '';
		if ( $countries ) {
			$in           = 'ip.src.country in {' . implode( ' ', $countries ) . '}';
			$country_part = ( isset( $si['country_mode'] ) && 'allow' === $si['country_mode'] ) ? '(not ' . $in . ')' : '(' . $in . ')';
		}

		$suffix = '';
		if ( $allow ) {
			$suffix .= ' and not (ip.src in {' . implode( ' ', $allow ) . '})';
		}
		if ( ! empty( $si['block_allow_bots'] ) || ! empty( $opts['allow_bots'] ) ) {
			$suffix .= ' and not cf.client.bot';
		}
		$suffix .= ' and not starts_with(http.request.uri.path, "/wp-admin") and not starts_with(http.request.uri.path, "/wp-login.php") and not starts_with(http.request.uri.path, "/izot-mcp/")';
		$scope   = '';
		if ( ! empty( $si['block_enabled'] ) && isset( $si['block_scope'] ) && 'shop' === $si['block_scope'] && function_exists( 'wc_get_cart_url' ) ) {
			$shop = array( 'http.request.uri.query contains "add-to-cart="', 'http.request.uri.path contains "wc-ajax"' );
			foreach ( array( wc_get_cart_url(), wc_get_checkout_url() ) as $u ) {
				$p = self::path_of( $u );
				if ( $p && '/' !== $p ) {
					$shop[] = 'starts_with(http.request.uri.path, "' . $p . '")';
				}
			}
			$scope = ' and (' . implode( ' or ', $shop ) . ')';
		}

		// The manual ones (Insights) follow the Insights scope; the automatic ones are always for the whole site.
		$manual_parts = array();
		if ( $manual ) {
			$manual_parts[] = '(ip.src in {' . implode( ' ', $manual ) . '})';
		}
		if ( $country_part ) {
			$manual_parts[] = $country_part;
		}

		// The automatic ones – as many as fit (newest first).
		$auto    = array_values( array_diff( array_map( 'strval', (array) $auto ), $manual ) );
		$fit     = $auto;
		$dropped = 0;
		$compose = function ( $auto_list ) use ( $manual_parts, $scope, $suffix ) {
			$or = array();
			if ( $manual_parts ) {
				$or[] = '((' . implode( ' or ', $manual_parts ) . ')' . $scope . ')';
			}
			if ( $auto_list ) {
				$or[] = '(ip.src in {' . implode( ' ', $auto_list ) . '})';
			}
			return $or ? '(' . implode( ' or ', $or ) . ')' . $suffix : null;
		};
		$expr = $compose( $fit );
		while ( $expr && strlen( $expr ) > self::MAX_EXPR && $fit ) {
			array_pop( $fit );
			$dropped++;
			$expr = $compose( $fit );
		}

		/* translators: 1: manual IPs/networks, 2: countries, 3: automatic IPs */
		$info = sprintf( __( 'manual: %1$d IPs/networks and %2$d countries; automatic: %3$d IPs', 'store-insights' ), count( $manual ), count( $countries ), count( $fit ) );
		if ( $dropped ) {
			/* translators: %d: number of IPs */
			$info .= ' ' . sprintf( __( '(%d more do not fit in Cloudflare – the site stops them)', 'store-insights' ), $dropped );
		}
		if ( $skipped ) {
			$info .= '; ' . __( 'skipped (unsupported format):', 'store-insights' ) . ' ' . implode( ', ', array_slice( $skipped, 0, 5 ) );
		}
		$counts = array( 'manual' => count( $manual ), 'countries' => count( $countries ), 'auto' => count( $fit ), 'dropped' => $dropped );
		return array( $expr, $info, $counts );
	}

	/* ---------- Cloudflare API ---------- */

	private static function api( $method, $path, $body = null, $token = null ) {
		$token = null === $token ? self::settings()['token'] : $token;
		$args  = array(
			'method'  => $method,
			'timeout' => 15,
			'headers' => array(
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		$res = wp_remote_request( self::API . $path, $args );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'izic_http', $res->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$json = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 404 === $code ) {
			return new WP_Error( 'izic_404', 'not found' );
		}
		if ( $code >= 300 || empty( $json['success'] ) ) {
			$msg = 'HTTP ' . $code;
			if ( ! empty( $json['errors'] ) && is_array( $json['errors'] ) ) {
				$msg .= ': ' . implode( '; ', wp_list_pluck( $json['errors'], 'message' ) );
			}
			return new WP_Error( 'izic_api', $msg );
		}
		return isset( $json['result'] ) ? $json['result'] : array();
	}

	private static function find_zone( $token ) {
		$host = preg_replace( '/^www\./', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$res  = self::api( 'GET', '/zones?name=' . rawurlencode( $host ), null, $token );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( empty( $res[0]['id'] ) ) {
			/* translators: %s: domain */
			return new WP_Error( 'izic_zone', sprintf( __( 'The zone %s was not found with this token.', 'store-insights' ), $host ) );
		}
		return $res[0]['id'];
	}

	/** Syncs the rule in Cloudflare. Returns true or WP_Error. */
	public static function sync() {
		$o = self::settings();
		if ( empty( $o['enabled'] ) || '' === $o['token'] || '' === $o['zone_id'] ) {
			return new WP_Error( 'izic_off', __( 'Sending to Cloudflare is off or there is no token.', 'store-insights' ) );
		}
		list( $expr, $info ) = self::build_expression( null, $o );
		$enabled = null !== $expr;
		$zone    = rawurlencode( $o['zone_id'] );
		$rule    = array(
			'ref'         => self::REF,
			'description' => 'IZOT Insights – blocked IPs/countries (automatic, do not edit by hand)',
			'expression'  => $expr ? $expr : '(ip.src in {192.0.2.1})',
			'action'      => 'managed_challenge' === $o['action'] ? 'managed_challenge' : 'block',
			'enabled'     => $enabled,
		);

		$entry = self::api( 'GET', '/zones/' . $zone . '/rulesets/phases/' . self::PHASE . '/entrypoint' );
		if ( is_wp_error( $entry ) && 'izic_404' === $entry->get_error_code() ) {
			if ( ! $enabled ) {
				return self::done( true, $info );
			}
			return self::done( self::api( 'PUT', '/zones/' . $zone . '/rulesets/phases/' . self::PHASE . '/entrypoint', array( 'rules' => array( $rule ) ) ), $info );
		}
		if ( is_wp_error( $entry ) ) {
			return self::done( $entry, $info );
		}

		$existing = null;
		foreach ( (array) ( isset( $entry['rules'] ) ? $entry['rules'] : array() ) as $r ) {
			if ( isset( $r['ref'] ) && self::REF === $r['ref'] ) {
				$existing = $r;
				break;
			}
		}
		$rs = rawurlencode( $entry['id'] );
		if ( $existing ) {
			$res = self::api( 'PATCH', '/zones/' . $zone . '/rulesets/' . $rs . '/rules/' . rawurlencode( $existing['id'] ), $rule );
		} elseif ( $enabled ) {
			$rule['position'] = array( 'index' => 1 );
			$res              = self::api( 'POST', '/zones/' . $zone . '/rulesets/' . $rs . '/rules', $rule );
		} else {
			$res = true;
		}
		return self::done( $res, $info );
	}

	private static function done( $res, $info ) {
		if ( is_wp_error( $res ) ) {
			self::put( array( 'last_error' => $res->get_error_message(), 'last_info' => $info ) );
			return $res;
		}
		self::put( array( 'last_sync' => time(), 'last_error' => '', 'last_info' => $info ) );
		return true;
	}

	/** Blocking settings in Insights changed → the Cloudflare rule follows at once. */
	public static function on_si_change( $old, $new ) {
		$keys = array( 'block_enabled', 'block_ips', 'allow_ips', 'block_countries', 'country_mode', 'block_allow_bots', 'block_scope' );
		foreach ( $keys as $k ) {
			$a = is_array( $old ) && isset( $old[ $k ] ) ? $old[ $k ] : null;
			$b = is_array( $new ) && isset( $new[ $k ] ) ? $new[ $k ] : null;
			if ( $a !== $b ) {
				self::sync();
				return;
			}
		}
	}

	public static function on_si_add( $name, $value ) {
		self::sync();
	}

	/* ---------- Suggested rules (from the log analysis) in Cloudflare ---------- */

	public static function applied() {
		$a = get_option( 'izic_applied', array() );
		return is_array( $a ) ? $a : array();
	}

	/** Creates or updates a rule by its ref. Returns true or WP_Error. */
	public static function rule_upsert( $ref, $desc, $expr, $action, $enabled = true ) {
		$o = self::settings();
		if ( '' === $o['token'] || '' === $o['zone_id'] ) {
			return new WP_Error( 'izic_off', __( 'There is no Cloudflare token – copy the rule and paste it by hand.', 'store-insights' ) );
		}
		$zone = rawurlencode( $o['zone_id'] );
		$rule = array(
			'ref'         => $ref,
			'description' => $desc,
			'expression'  => $expr,
			'action'      => in_array( $action, array( 'block', 'managed_challenge', 'js_challenge' ), true ) ? $action : 'managed_challenge',
			'enabled'     => (bool) $enabled,
		);
		$entry = self::api( 'GET', '/zones/' . $zone . '/rulesets/phases/' . self::PHASE . '/entrypoint' );
		if ( is_wp_error( $entry ) && 'izic_404' === $entry->get_error_code() ) {
			$res = self::api( 'PUT', '/zones/' . $zone . '/rulesets/phases/' . self::PHASE . '/entrypoint', array( 'rules' => array( $rule ) ) );
			return is_wp_error( $res ) ? $res : true;
		}
		if ( is_wp_error( $entry ) ) {
			return $entry;
		}
		$rs = rawurlencode( $entry['id'] );
		foreach ( (array) ( isset( $entry['rules'] ) ? $entry['rules'] : array() ) as $r ) {
			if ( isset( $r['ref'] ) && $ref === $r['ref'] ) {
				$res = self::api( 'PATCH', '/zones/' . $zone . '/rulesets/' . $rs . '/rules/' . rawurlencode( $r['id'] ), $rule );
				return is_wp_error( $res ) ? $res : true;
			}
		}
		$res = self::api( 'POST', '/zones/' . $zone . '/rulesets/' . $rs . '/rules', $rule );
		return is_wp_error( $res ) ? $res : true;
	}

	public static function rule_delete( $ref ) {
		$o = self::settings();
		if ( '' === $o['token'] || '' === $o['zone_id'] ) {
			return true;
		}
		$zone  = rawurlencode( $o['zone_id'] );
		$entry = self::api( 'GET', '/zones/' . $zone . '/rulesets/phases/' . self::PHASE . '/entrypoint' );
		if ( is_wp_error( $entry ) ) {
			return 'izic_404' === $entry->get_error_code() ? true : $entry;
		}
		foreach ( (array) ( isset( $entry['rules'] ) ? $entry['rules'] : array() ) as $r ) {
			if ( isset( $r['ref'] ) && $ref === $r['ref'] ) {
				$res = self::api( 'DELETE', '/zones/' . $zone . '/rulesets/' . rawurlencode( $entry['id'] ) . '/rules/' . rawurlencode( $r['id'] ) );
				return is_wp_error( $res ) ? $res : true;
			}
		}
		return true;
	}

	private static function find_suggestion( $key ) {
		$rep = SI_Analyzer::report();
		foreach ( (array) ( $rep ? $rep['suggestions'] : array() ) as $s ) {
			if ( $s['key'] === $key ) {
				return $s;
			}
		}
		return null;
	}

	private static function fail( $msg ) {
		self::put( array( 'last_error' => $msg ) );
		wp_safe_redirect( self::page_url( array( 'izic' => 'err' ) ) );
		exit;
	}

	public static function apply_action() {
		self::check( 'izic_apply' );
		$key = isset( $_POST['key'] ) ? sanitize_key( wp_unslash( $_POST['key'] ) ) : '';
		$s   = self::find_suggestion( $key );
		if ( ! $s ) {
			self::fail( __( 'The suggestion is no longer in the latest analysis.', 'store-insights' ) );
		}
		$res = self::rule_upsert( 'izic_' . $key, 'IZOT – ' . $s['title'] . ' (suggested by the log analysis)', $s['expr'], $s['action'] );
		if ( is_wp_error( $res ) ) {
			self::fail( 'Cloudflare: ' . $res->get_error_message() );
		}
		$a         = self::applied();
		$a[ $key ] = array( 'title' => $s['title'], 'expr' => $s['expr'], 'action' => $s['action'], 'at' => time() );
		update_option( 'izic_applied', $a, false );
		wp_safe_redirect( self::page_url( array( 'izic' => 'applied' ) ) );
		exit;
	}

	public static function unapply_action() {
		self::check( 'izic_apply' );
		$key = isset( $_POST['key'] ) ? sanitize_key( wp_unslash( $_POST['key'] ) ) : '';
		$res = self::rule_delete( 'izic_' . $key );
		if ( is_wp_error( $res ) ) {
			self::fail( 'Cloudflare: ' . $res->get_error_message() );
		}
		$a = self::applied();
		unset( $a[ $key ] );
		update_option( 'izic_applied', $a, false );
		wp_safe_redirect( self::page_url( array( 'izic' => 'done' ) ) );
		exit;
	}

	public static function analyze_action() {
		self::check( 'izic_analyze' );
		$res = SI_Analyzer::run_from_server();
		if ( is_wp_error( $res ) ) {
			self::fail( $res->get_error_message() );
		}
		wp_safe_redirect( self::page_url( array( 'izic' => 'analyzed' ) ) );
		exit;
	}

	public static function upload_action() {
		self::check( 'izic_upload' );
		$f = isset( $_FILES['izic_log'] ) ? $_FILES['izic_log'] : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( ! $f || ! empty( $f['error'] ) || empty( $f['tmp_name'] ) || ! is_uploaded_file( $f['tmp_name'] ) ) {
			self::fail( __( 'The file was not uploaded.', 'store-insights' ) );
		}
		$name = sanitize_file_name( (string) $f['name'] );
		$path = $f['tmp_name'];
		if ( '.gz' === strtolower( substr( $name, -3 ) ) ) {
			$gz = $path . '.gz';
			@rename( $path, $gz ); // phpcs:ignore
			$path = $gz;
		}
		/* translators: %s: file name */
		$rep = SI_Analyzer::analyze_file( $path, (int) self::settings()['analyze_hours'], 104857600, sprintf( __( 'uploaded file: %s', 'store-insights' ), $name ) );
		@unlink( $path ); // phpcs:ignore
		if ( is_wp_error( $rep ) ) {
			self::fail( $rep->get_error_message() );
		}
		update_option( SI_Analyzer::REPORT_OPT, $rep, false );
		wp_safe_redirect( self::page_url( array( 'izic' => 'analyzed' ) ) );
		exit;
	}

	/* ---------- Admin actions ---------- */

	private static function int_field( $key, $min, $max, $default ) {
		$v = isset( $_POST[ $key ] ) ? (int) $_POST[ $key ] : $default; // phpcs:ignore WordPress.Security.NonceVerification -- checked by the caller
		return max( $min, min( $max, $v ) );
	}

	private static function check( $nonce ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'store-insights' ) );
		}
		check_admin_referer( $nonce );
	}

	public static function save() {
		self::check( 'izic_save' );
		$token   = isset( $_POST['izic_token'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['izic_token'] ) ) ) : '';
		$ladder  = isset( $_POST['izic_ladder'] ) ? sanitize_text_field( wp_unslash( $_POST['izic_ladder'] ) ) : '';
		$changes = array(
			'enabled'       => empty( $_POST['izic_enabled'] ) ? 0 : 1,
			'countries'     => empty( $_POST['izic_countries'] ) ? 0 : 1,
			'action'        => ( isset( $_POST['izic_action'] ) && 'managed_challenge' === $_POST['izic_action'] ) ? 'managed_challenge' : 'block',
			'count_enabled' => empty( $_POST['izic_count_enabled'] ) ? 0 : 1,
			'monitor_only'  => empty( $_POST['izic_monitor_only'] ) ? 0 : 1,
			'allow_bots'    => empty( $_POST['izic_allow_bots'] ) ? 0 : 1,
			'short_limit'   => self::int_field( 'izic_short_limit', 0, 100000, 300 ),
			'short_minutes' => self::int_field( 'izic_short_minutes', 1, 120, 5 ),
			'long_limit'    => self::int_field( 'izic_long_limit', 0, 1000000, 3000 ),
			'long_hours'    => self::int_field( 'izic_long_hours', 1, 24, 24 ),
			'reset_days'    => self::int_field( 'izic_reset_days', 1, 365, 30 ),
			'whitelist'     => isset( $_POST['izic_whitelist'] ) ? sanitize_textarea_field( wp_unslash( $_POST['izic_whitelist'] ) ) : '',
			'count_source'    => ( isset( $_POST['izic_count_source'] ) && 'php' === $_POST['izic_count_source'] ) ? 'php' : 'log',
			'analyze_enabled' => empty( $_POST['izic_analyze_enabled'] ) ? 0 : 1,
			'analyze_hours'   => self::int_field( 'izic_analyze_hours', 1, 168, 24 ),
			'min_pattern'     => self::int_field( 'izic_min_pattern', 20, 100000, 200 ),
			'ip_threshold'    => self::int_field( 'izic_ip_threshold', 50, 1000000, 500 ),
			'log_path'        => isset( $_POST['izic_log_path'] ) ? sanitize_text_field( wp_unslash( $_POST['izic_log_path'] ) ) : '',
		);
		if ( '' !== $changes['log_path'] && ( '/' !== $changes['log_path'][0] || false !== strpos( $changes['log_path'], '..' ) ) ) {
			$changes['log_path'] = ''; // only an absolute path, no ".."
		}
		$parts = array();
		foreach ( preg_split( '/[\s,;]+/', $ladder ) as $p ) {
			if ( SI_Limiter::parse_duration( $p ) > 0 ) {
				$parts[] = $p;
			}
		}
		$changes['ladder'] = $parts ? implode( ', ', $parts ) : '1h, 1d, 7d, 30d';

		if ( ! empty( $_POST['izic_clear_token'] ) ) {
			$changes['token']   = '';
			$changes['zone_id'] = '';
		} elseif ( '' !== $token ) {
			$zone = self::find_zone( $token );
			if ( is_wp_error( $zone ) ) {
				self::put( array_merge( $changes, array( 'last_error' => __( 'The token was not accepted:', 'store-insights' ) . ' ' . $zone->get_error_message() ) ) );
				wp_safe_redirect( self::page_url( array( 'izic' => 'err' ) ) );
				exit;
			}
			$changes['token']   = $token;
			$changes['zone_id'] = $zone;
		}
		$was_monitor = (int) self::settings()['monitor_only'];
		self::put( $changes );
		if ( $was_monitor !== (int) $changes['monitor_only'] ) {
			SI_Limiter::rebuild_active();
		}
		$o   = self::settings();
		$res = ( $o['enabled'] && $o['token'] ) ? self::sync() : true;
		wp_safe_redirect( self::page_url( array( 'izic' => is_wp_error( $res ) ? 'err' : 'ok' ) ) );
		exit;
	}

	public static function manual_sync() {
		self::check( 'izic_sync' );
		SI_Limiter::rebuild_active();
		$res = self::sync();
		wp_safe_redirect( self::page_url( array( 'izic' => is_wp_error( $res ) ? 'err' : 'ok' ) ) );
		exit;
	}

	/** Buttons in the tables: block by the ladder, unblock, forget. */
	public static function ip_action() {
		self::check( 'izic_ip' );
		$ip = isset( $_POST['ip'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['ip'] ) ) ) : '';
		$do = isset( $_POST['do'] ) ? sanitize_key( $_POST['do'] ) : '';
		if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			if ( 'block' === $do ) {
				$o                 = self::settings();
				$o['monitor_only'] = 0; // a manual block also applies in monitor mode
				SI_Limiter::punish( $ip, __( 'manually from the dashboard', 'store-insights' ), $o );
			} elseif ( 'unblock' === $do ) {
				SI_Limiter::unblock( $ip, false );
			} elseif ( 'forget' === $do ) {
				SI_Limiter::unblock( $ip, true );
			}
		}
		wp_safe_redirect( self::page_url( array( 'izic' => 'done' ) ) );
		exit;
	}
}
