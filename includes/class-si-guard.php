<?php
defined( 'ABSPATH' ) || exit;

/**
 * Bot protection – works on its own, without country/IP blocking.
 *
 *  1. Fake crawlers: a User-Agent that claims to be Googlebot, Bingbot, Applebot, GPTBot… but the IP is not in the
 *     official list of that bot and fails the DNS check → 403.
 *  2. Scripts and attack tools (python-requests, curl, Go-http-client, headless browsers, sqlmap…) → 403 on the shop pages.
 *  3. SEO/data crawlers (Ahrefs, Semrush, Bytespider…) → 403, optional (off by default).
 *  4. Bots cannot add to cart – not even the good ones (they follow "add to cart" links and leave fake carts).
 *  5. Rate limit per IP for add to cart and checkout (card testing, cart flooding) → temporary ban.
 *
 * Applies only to front-end pages (template_redirect) and to cart/checkout actions. REST API, wc-api (payment
 * callbacks), feeds, llms.txt and the app are served earlier and are never affected.
 * Never applies to: logged-in shop managers, “Always allowed” IPs, wp-admin, login, cron and WP-CLI.
 * Emergency switch-off: define( 'IZOT_DISABLE_BLOCKING', true ); in wp-config.php.
 */
class SI_Guard {

	/** Any bot / non-browser (same rule as the statistics). */
	const UA_ANY_BOT = '/bot|crawl|spider|slurp|facebookexternalhit|headless|lighthouse|pingdom|monitor|curl|wget|python|scrapy|preview/i';

	/** Scripts, HTTP libraries, headless browsers and vulnerability scanners. */
	const UA_TOOLS = '/python-requests|python-urllib|python-httpx|aiohttp|httpx\/|Go-http-client|\bcurl\/|\bwget\/|libwww-perl|\bJava\/|okhttp|Apache-HttpClient|node-fetch|axios\/|undici|Scrapy|HeadlessChrome|PhantomJS|Puppeteer|Playwright|Selenium|masscan|zgrab|nikto|sqlmap|nuclei|WPScan|Nmap|Fuzz Faster|feroxbuster|gobuster|dirbuster/i';

	/** SEO, marketing and data crawlers – they do not bring customers, but load the server. */
	const UA_SEO = '/AhrefsBot|SemrushBot|MJ12bot|DotBot|BLEXBot|PetalBot|Bytespider|DataForSeoBot|serpstatbot|MegaIndex|Barkrowler|AwarioBot|ImagesiftBot|Amazonbot|ClaudeBot|CCBot|meta-externalagent|Timpibot|omgili|Scrapy|SeekportBot|ZoominfoBot|MauiBot|linkdexbot|Sogou|YisouSpider/i';

	/** User-Agent name of a well-known crawler → the official IP lists (SI_Bots sources) it must come from. */
	public static function claims() {
		return array(
			'/Googlebot|Google-InspectionTool|AdsBot-Google|Mediapartners-Google|Storebot-Google|GoogleOther|Google-Site-Verification|FeedFetcher-Google/i' => array( 'google', 'google_special', 'google_fetchers', 'google_agents' ),
			'/bingbot|BingPreview|msnbot|adidxbot/i' => array( 'bing' ),
			'/Applebot/i'                            => array( 'apple' ),
			'/DuckDuckBot/i'                         => array( 'duckduckgo' ),
			'/OAI-SearchBot/i'                       => array( 'openai_search' ),
			'/ChatGPT-User/i'                        => array( 'openai_user' ),
			'/GPTBot/i'                              => array( 'gptbot' ),
			'/PerplexityBot/i'                       => array( 'perplexity' ),
			'/Perplexity-User/i'                     => array( 'perplexity_user' ),
		);
	}

	const BAN_SECONDS = HOUR_IN_SECONDS;

	public static function init() {
		$s = SI_Settings::all();
		if ( empty( $s['guard_enabled'] ) || ( defined( 'IZOT_DISABLE_BLOCKING' ) && IZOT_DISABLE_BLOCKING ) ) {
			return;
		}
		add_action( 'template_redirect', array( __CLASS__, 'guard_page' ), -10 );
		if ( ! empty( $s['guard_cart_bots'] ) ) {
			// Before WooCommerce handles ?add-to-cart= (wp_loaded, priority 20).
			add_action( 'wp_loaded', array( __CLASS__, 'guard_cart_links' ), 1 );
		}
		add_filter( 'woocommerce_add_to_cart_validation', array( __CLASS__, 'guard_add_to_cart' ), 0 );
		if ( ! empty( $s['guard_rate'] ) ) {
			add_action( 'woocommerce_checkout_process', array( __CLASS__, 'guard_checkout' ), 0 );
			add_action( 'woocommerce_before_pay_action', array( __CLASS__, 'guard_checkout' ), 0 );
			add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'guard_store_api' ), 0 );
		}
	}

	/* ---------- Who is it ---------- */

	public static function ua() {
		return isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) : '';
	}

	private static function exempt( $ip ) {
		if ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return true;
		}
		$script = isset( $_SERVER['SCRIPT_NAME'] ) ? basename( (string) wp_unslash( $_SERVER['SCRIPT_NAME'] ) ) : '';
		if ( 'wp-login.php' === $script || ( is_admin() && ! wp_doing_ajax() ) ) {
			return true;
		}
		if ( is_user_logged_in() && current_user_can( 'manage_woocommerce' ) ) {
			return true;
		}
		return $ip && SI_Geo::ip_match( $ip, (string) SI_Settings::get( 'allow_ips' ) );
	}

	/**
	 * Verdict for a request: null = let through, otherwise the reason (fake_bot | tool | seo | custom | rate).
	 * $ua and $ip can be passed to test (admin "Check" form); then the DNS check is also done for the test.
	 */
	public static function verdict( $ua = null, $ip = null, $check_ban = true ) {
		$s  = SI_Settings::all();
		$ua = null === $ua ? self::ua() : (string) $ua;
		$ip = null === $ip ? SI_Geo::client_ip() : trim( (string) $ip );

		if ( $check_ban && $ip && self::banned( $ip ) ) {
			return 'rate';
		}
		if ( ! empty( $s['guard_fake_bots'] ) && $ip && self::is_fake_crawler( $ua, $ip ) ) {
			return 'fake_bot';
		}
		// A real crawler from an official list is never refused by its name.
		if ( $ip && SI_Bots::match( $ip ) ) {
			return null;
		}
		if ( ! empty( $s['guard_tools'] ) && ( '' === trim( $ua ) || preg_match( self::UA_TOOLS, $ua ) ) ) {
			return 'tool';
		}
		if ( ! empty( $s['guard_seo'] ) && preg_match( self::UA_SEO, $ua ) ) {
			return 'seo';
		}
		if ( '' !== $ua && self::custom_match( $ua, (string) $s['guard_ua_extra'] ) ) {
			return 'custom';
		}
		return null;
	}

	/** The User-Agent claims to be a known crawler, but the IP is not in its official list and fails the DNS check. */
	public static function is_fake_crawler( $ua, $ip ) {
		if ( '' === $ua || ! SI_Geo::valid_ip( $ip ) ) {
			return false;
		}
		$status  = SI_Bots::status();
		$enabled = (array) SI_Settings::get( 'bot_sources' );
		foreach ( self::claims() as $pattern => $sources ) {
			if ( ! preg_match( $pattern, $ua ) ) {
				continue;
			}
			// We can only judge when we have the list for this bot – otherwise we let it through.
			$known = false;
			foreach ( $sources as $id ) {
				if ( in_array( $id, $enabled, true ) && ! empty( $status[ $id ]['count'] ) ) {
					$known = true;
				}
			}
			if ( ! $known || SI_Bots::match( $ip ) ) {
				return false;
			}
			// Second chance for Google, Bing and Apple: reverse + forward DNS (cached for a day per IP).
			return ! SI_Block::is_verified_bot( $ip, true );
		}
		return false;
	}

	/** One pattern per line; plain text = "contains" (case-insensitive). After # – a note. */
	public static function custom_match( $ua, $rules ) {
		foreach ( preg_split( '/\r\n|\r|\n/', $rules ) as $line ) {
			$needle = trim( preg_replace( '/#.*$/', '', $line ) );
			if ( strlen( $needle ) >= 3 && false !== stripos( $ua, $needle ) ) {
				return true;
			}
		}
		return false;
	}

	public static function is_any_bot( $ua = null ) {
		$ua = null === $ua ? self::ua() : $ua;
		return '' === trim( $ua ) || (bool) preg_match( self::UA_ANY_BOT, $ua ) || (bool) preg_match( self::UA_TOOLS, $ua ) || (bool) preg_match( self::UA_SEO, $ua );
	}

	/** Shop parameters that people only reach by clicking (AJAX) – in a plain link together with add-to-cart they mean a bot. */
	const CRAWL_PARAMS = '/(^|&)(filter_[a-z0-9_-]+|query_type_[a-z0-9_-]+|orderby|min_price|max_price|stock_status|per_page|shop_view|product_count)=/i';

	/**
	 * ?add-to-cart= in a plain (non-AJAX) link combined with filter/sorting parameters: proxy networks crawl these
	 * combinations (each one is an uncached page that also creates a cart). Refused at once with 403, with no database
	 * write at all – on 04.12.2026 such a flood took the database down.
	 */
	public static function guard_cart_links() {
		if ( empty( $_GET['add-to-cart'] ) || wp_doing_ajax() || is_admin() ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$q = isset( $_SERVER['QUERY_STRING'] ) ? (string) wp_unslash( $_SERVER['QUERY_STRING'] ) : '';
		if ( ! preg_match( self::CRAWL_PARAMS, $q ) ) {
			return;
		}
		if ( is_user_logged_in() && current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$ip = SI_Geo::client_ip();
		if ( $ip && ( SI_Geo::ip_match( $ip, (string) SI_Settings::get( 'allow_ips' ) ) || SI_Bots::match( $ip ) ) ) {
			return;
		}
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		status_header( 403 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo '403 Forbidden';
		exit;
	}

	/** A WooCommerce session cookie = a real shopper who already has a cart; bots following links do not have one. */
	private static function has_shop_session() {
		foreach ( array_keys( $_COOKIE ) as $c ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			if ( 0 === strpos( (string) $c, 'wp_woocommerce_session_' ) ) {
				return true;
			}
		}
		return false;
	}

	/* ---------- Rate limit ---------- */

	private static function key( $what, $ip ) {
		return 'si_g' . $what . '_' . md5( $ip );
	}

	public static function banned( $ip ) {
		return (bool) get_transient( self::key( 'ban', $ip ) );
	}

	/** Counts an action in a time window; true when the limit is exceeded (then the IP is banned for an hour). */
	private static function count_hit( $what, $ip, $limit, $window ) {
		if ( $limit <= 0 || ! $ip ) {
			return false;
		}
		$key = self::key( $what, $ip );
		$now = time();
		$rec = get_transient( $key );
		if ( ! is_array( $rec ) || $now - (int) $rec['t'] >= $window ) {
			$rec = array( 'n' => 0, 't' => $now );
		}
		$rec['n']++;
		set_transient( $key, $rec, max( 60, $window - ( $now - (int) $rec['t'] ) ) );
		if ( $rec['n'] > $limit ) {
			set_transient( self::key( 'ban', $ip ), $now, self::BAN_SECONDS );
			return true;
		}
		return false;
	}

	/* ---------- Guards ---------- */

	public static function guard_page() {
		$ip = SI_Geo::client_ip();
		if ( self::exempt( $ip ) ) {
			return;
		}
		// A temporary ban (rate limit) closes only the cart and the checkout – browsing stays open,
		// so the ban is looked up only there.
		$v = self::verdict( null, $ip, function_exists( 'is_cart' ) && ( is_cart() || is_checkout() ) );
		if ( ! $v ) {
			return;
		}
		if ( 'rate' === $v && ! ( function_exists( 'is_cart' ) && ( is_cart() || is_checkout() ) ) ) {
			return;
		}
		self::refuse( $v, $ip );
	}

	public static function guard_add_to_cart( $passed ) {
		if ( ! $passed ) {
			return $passed;
		}
		$s  = SI_Settings::all();
		$ip = SI_Geo::client_ip();
		if ( self::exempt( $ip ) ) {
			return $passed;
		}
		$reason = self::verdict( null, $ip );
		if ( ! $reason && ! empty( $s['guard_cart_bots'] ) && self::is_any_bot() ) {
			$reason = 'cart_bot'; // also good bots: they follow "add to cart" links and leave fake carts
		}
		if ( ! $reason && ! empty( $s['guard_rate'] ) && self::has_shop_session() && self::count_hit( 'cart', $ip, (int) $s['guard_cart_limit'], 10 * MINUTE_IN_SECONDS ) ) {
			$reason = 'rate';
		}
		if ( ! $reason ) {
			return $passed;
		}
		self::log( $reason, $ip );
		if ( 'cart_bot' !== $reason && function_exists( 'wc_add_notice' ) ) {
			wc_add_notice( self::message(), 'error' );
		}
		return false;
	}

	public static function guard_checkout() {
		$reason = self::checkout_reason();
		if ( $reason && function_exists( 'wc_add_notice' ) ) {
			wc_add_notice( self::message(), 'error' );
		}
	}

	public static function guard_store_api() {
		if ( self::checkout_reason() && class_exists( '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException' ) ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'si_rate_limited', self::message(), 429 );
		}
	}

	private static function checkout_reason() {
		$s  = SI_Settings::all();
		$ip = SI_Geo::client_ip();
		if ( self::exempt( $ip ) ) {
			return null;
		}
		$reason = self::banned( $ip ) ? 'rate' : null;
		if ( ! $reason && self::count_hit( 'checkout', $ip, (int) $s['guard_checkout_limit'], HOUR_IN_SECONDS ) ) {
			$reason = 'rate';
		}
		if ( $reason ) {
			self::log( $reason, $ip );
		}
		return $reason;
	}

	public static function message() {
		return __( 'Too many attempts from your connection. Please try again in an hour or contact us by phone.', 'store-insights' );
	}

	private static function log( $reason, $ip ) {
		$cc = isset( $_SERVER['HTTP_CF_IPCOUNTRY'] ) && SI_Geo::behind_cloudflare() ? strtoupper( substr( sanitize_key( wp_unslash( $_SERVER['HTTP_CF_IPCOUNTRY'] ) ), 0, 2 ) ) : '';
		SI_Block::log( array( $reason, preg_match( '/^[A-Z]{2}$/', $cc ) && 'XX' !== $cc ? $cc : '' ) );
	}

	private static function refuse( $reason, $ip ) {
		self::log( $reason, $ip );
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		status_header( 'rate' === $reason ? 429 : 403 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo 'rate' === $reason ? esc_html( self::message() ) : '403 Forbidden';
		exit;
	}
}
