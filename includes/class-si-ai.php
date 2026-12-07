<?php
defined( 'ABSPATH' ) || exit;

/**
 * AI visibility (AEO / GEO):
 *  - which AI assistants send visitors (ChatGPT, Perplexity, Gemini, Copilot, Claude…);
 *  - which AI bots read which pages, and whether robots.txt lets them in;
 *  - /llms.txt – a short description of the shop for AI;
 *  - richer product data for Google and AI (brand, GTIN, delivery, returns).
 */
class SI_AI {

	/** AI assistants: referrer host (or utm_source) => [id, name]. */
	public static function assistants() {
		return array(
			'chatgpt.com'             => array( 'chatgpt', 'ChatGPT' ),
			'chat.openai.com'         => array( 'chatgpt', 'ChatGPT' ),
			'perplexity.ai'           => array( 'perplexity', 'Perplexity' ),
			'gemini.google.com'       => array( 'gemini', 'Gemini' ),
			'bard.google.com'         => array( 'gemini', 'Gemini' ),
			'copilot.microsoft.com'   => array( 'copilot', 'Microsoft Copilot' ),
			'copilot.cloud.microsoft' => array( 'copilot', 'Microsoft Copilot' ),
			'claude.ai'               => array( 'claude', 'Claude' ),
			'chat.deepseek.com'       => array( 'deepseek', 'DeepSeek' ),
			'grok.com'                => array( 'grok', 'Grok' ),
			'meta.ai'                 => array( 'meta-ai', 'Meta AI' ),
			'chat.mistral.ai'         => array( 'mistral', 'Mistral' ),
			'you.com'                 => array( 'you', 'You.com' ),
			'phind.com'               => array( 'phind', 'Phind' ),
			'poe.com'                 => array( 'poe', 'Poe' ),
		);
	}

	/** [id, name] for a referrer host or utm_source value, or null. */
	public static function assistant( $host_or_source ) {
		$h = preg_replace( '/^www\./', '', strtolower( trim( (string) $host_or_source ) ) );
		foreach ( self::assistants() as $domain => $a ) {
			if ( $h === $domain || substr( $h, -strlen( '.' . $domain ) ) === '.' . $domain || $h === $a[0] ) {
				return $a;
			}
		}
		return null;
	}

	/** Human name for a stored source (host or id). */
	public static function assistant_name( $source ) {
		$a = self::assistant( $source );
		return $a ? $a[1] : $source;
	}

	/* ---------- AI bots ---------- */

	/**
	 * AI bots recognised by their User-Agent (no official IP list – the name could be faked,
	 * so these are only counted, never trusted for blocking decisions).
	 */
	public static function ua_bots() {
		return array(
			'ua_claudebot'      => array( 'ClaudeBot', 'Anthropic – Claude (training)' ),
			'ua_claude_search'  => array( 'Claude-SearchBot', 'Anthropic – Claude search' ),
			'ua_claude_user'    => array( 'Claude-User', 'Anthropic – Claude (user request)' ),
			'ua_meta'           => array( 'meta-externalagent', 'Meta AI' ),
			'ua_amazonbot'      => array( 'Amazonbot', 'Amazon (Alexa, Rufus)' ),
			'ua_duckassist'     => array( 'DuckAssistBot', 'DuckDuckGo AI' ),
			'ua_mistral'        => array( 'MistralAI-User', 'Mistral' ),
			'ua_bytespider'     => array( 'Bytespider', 'ByteDance (training)' ),
			'ua_ccbot'          => array( 'CCBot', 'Common Crawl (used to train many models)' ),
		);
	}

	/** Every bot we report on: id => [name, kind, robots token]. */
	public static function bot_catalog() {
		$out = array();
		foreach ( SI_Bots::sources() as $id => $b ) {
			$out[ $id ] = array( $b['name'], $b['group'], self::robots_token( $id ) );
		}
		foreach ( self::ua_bots() as $id => $b ) {
			$out[ $id ] = array( $b[1], 'ua', $b[0] );
		}
		return $out;
	}

	private static function robots_token( $id ) {
		$map = array(
			'openai_search' => 'OAI-SearchBot', 'openai_user' => 'ChatGPT-User', 'gptbot' => 'GPTBot',
			'perplexity' => 'PerplexityBot', 'perplexity_user' => 'Perplexity-User', 'bing' => 'Bingbot',
			'apple' => 'Applebot', 'duckduckgo' => 'DuckDuckBot',
		);
		if ( isset( $map[ $id ] ) ) {
			return $map[ $id ];
		}
		return 0 === strpos( $id, 'google' ) ? 'Googlebot' : '';
	}

	/** Bot id by User-Agent (only the AI bots without IP lists). */
	public static function ua_bot_id( $ua ) {
		foreach ( self::ua_bots() as $id => $b ) {
			if ( false !== stripos( (string) $ua, $b[0] ) ) {
				return $id;
			}
		}
		return '';
	}

	/** Counts a page read by a bot (per day, bot and page; kept 30 days). */
	public static function log_page( $bot_id ) {
		global $wpdb;
		$t    = SI_Install::tables();
		$path = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) : '/';
		$path = mb_substr( $path ? $path : '/', 0, 190 );
		$wpdb->query( $wpdb->prepare(
			"INSERT INTO {$t['botpages']} (day,bot,path,hits) VALUES (%s,%s,%s,1) ON DUPLICATE KEY UPDATE hits = hits + 1",
			gmdate( 'Y-m-d' ),
			$bot_id,
			$path
		) );
	}

	public static function cleanup() {
		global $wpdb;
		$t = SI_Install::tables();
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$t['botpages']} WHERE day < %s", gmdate( 'Y-m-d', time() - 30 * DAY_IN_SECONDS ) ) );
	}

	/** Bots identified only by User-Agent are counted here (the IP-listed ones are counted by SI_Bots). */
	public static function log_ua_bot() {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}
		$id = self::ua_bot_id( $_SERVER['HTTP_USER_AGENT'] ?? '' ); // phpcs:ignore
		if ( $id ) {
			global $wpdb;
			$t = SI_Install::tables();
			$wpdb->query( $wpdb->prepare(
				"INSERT INTO {$t['botlog']} (day,source,hits,last_path,last_at) VALUES (%s,%s,1,%s,%s)
				 ON DUPLICATE KEY UPDATE hits = hits + 1, last_path = VALUES(last_path), last_at = VALUES(last_at)",
				gmdate( 'Y-m-d' ),
				$id,
				mb_substr( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ?? '/' ) ), 0, 255 ),
				current_time( 'mysql', true )
			) );
			self::log_page( $id );
		}
	}

	/* ---------- robots.txt check ---------- */

	/** The robots.txt the site serves: the physical file, or the one WordPress generates. */
	public static function robots_txt() {
		$file = ABSPATH . 'robots.txt';
		if ( is_readable( $file ) ) {
			return array( (string) file_get_contents( $file ), 'file' ); // phpcs:ignore
		}
		$public = (string) get_option( 'blog_public' );
		$out    = "User-agent: *\n";
		if ( '0' === $public ) {
			$out .= "Disallow: /\n";
		} else {
			$path = (string) wp_parse_url( site_url(), PHP_URL_PATH );
			$out .= "Disallow: $path/wp-admin/\nAllow: $path/wp-admin/admin-ajax.php\n";
		}
		return array( (string) apply_filters( 'robots_txt', $out, $public ), 'wordpress' );
	}

	/**
	 * Is the token allowed to read the home page and the shop? Returns 'allowed', 'blocked' or 'partly'.
	 * Simple parser: the group for the exact token wins over “*”; the longest matching rule decides.
	 */
	public static function robots_status( $token, $robots ) {
		// Groups: consecutive User-agent lines followed by their Allow/Disallow rules.
		$groups = array();
		$g      = -1;
		$prev   = '';
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $robots ) as $line ) {
			$line = trim( preg_replace( '/#.*$/', '', $line ) );
			if ( '' === $line || false === strpos( $line, ':' ) ) {
				continue;
			}
			list( $k, $v ) = array_map( 'trim', explode( ':', $line, 2 ) );
			$k             = strtolower( $k );
			if ( 'user-agent' === $k ) {
				if ( 'user-agent' !== $prev ) {
					$groups[] = array( 'agents' => array(), 'rules' => array() );
					$g        = count( $groups ) - 1;
				}
				$groups[ $g ]['agents'][] = strtolower( $v );
			} elseif ( ( 'allow' === $k || 'disallow' === $k ) && $g >= 0 ) {
				$groups[ $g ]['rules'][] = array( $k, $v );
			}
			$prev = $k;
		}
		$pick = null;
		foreach ( array( strtolower( $token ), '*' ) as $want ) {
			foreach ( $groups as $grp ) {
				if ( in_array( $want, $grp['agents'], true ) ) {
					$pick = $grp;
					break 2;
				}
			}
		}
		if ( ! $pick ) {
			return 'allowed';
		}
		$shop    = function_exists( 'wc_get_page_permalink' ) ? (string) wp_parse_url( wc_get_page_permalink( 'shop' ), PHP_URL_PATH ) : '';
		$paths   = array_values( array_unique( array( '/', $shop ? $shop : '/', '/product/' ) ) );
		$blocked = 0;
		foreach ( $paths as $p ) {
			if ( ! self::robots_allows( $pick['rules'], $p ) ) {
				$blocked++;
			}
		}
		return 0 === $blocked ? 'allowed' : ( count( $paths ) === $blocked ? 'blocked' : 'partly' );
	}

	/** Longest matching rule wins; on a tie “Allow” wins (as Google reads robots.txt). */
	public static function robots_allows( $rules, $path ) {
		$best = -1;
		$ok   = true;
		foreach ( $rules as $r ) {
			if ( '' === $r[1] ) {
				continue; // “Disallow:” with nothing = no restriction
			}
			$re = '#^' . str_replace( array( '\*', '\$' ), array( '.*', '$' ), preg_quote( $r[1], '#' ) ) . '#';
			if ( ! preg_match( $re, $path ) ) {
				continue;
			}
			$len = strlen( $r[1] );
			if ( $len > $best || ( $len === $best && 'allow' === $r[0] ) ) {
				$ok   = 'allow' === $r[0];
				$best = $len;
			}
		}
		return $ok;
	}

	/* ---------- llms.txt ---------- */

	public static function serve_llms() {
		if ( ! SI_Settings::get( 'llms_enabled' ) ) {
			return;
		}
		$path = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ) : ''; // phpcs:ignore
		$home = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		if ( $path !== $home . '/llms.txt' ) {
			return;
		}
		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo self::llms(); // phpcs:ignore – plain text
		exit;
	}

	/** Markdown text of /llms.txt (https://llmstxt.org): the shop, its categories, main products and policies. */
	public static function llms() {
		$cached = get_transient( 'si_llms_txt' );
		if ( is_string( $cached ) ) {
			return $cached;
		}
		$s     = SI_Settings::all();
		$name  = get_bloginfo( 'name' );
		$intro = trim( (string) $s['llms_intro'] );
		$out   = '# ' . $name . "\n\n> " . ( '' !== $intro ? preg_replace( '/\s+/u', ' ', $intro ) : get_bloginfo( 'description' ) ) . "\n\n";

		$cats = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => true, 'orderby' => 'count', 'order' => 'DESC', 'number' => 40 ) );
		if ( $cats && ! is_wp_error( $cats ) ) {
			$out .= '## ' . __( 'Categories', 'store-insights' ) . "\n\n";
			foreach ( $cats as $c ) {
				if ( 'uncategorized' === $c->slug ) {
					continue;
				}
				$desc = trim( wp_strip_all_tags( $c->description ) );
				$out .= '- [' . $c->name . '](' . get_term_link( $c ) . ')' . ( $desc ? ': ' . mb_substr( preg_replace( '/\s+/u', ' ', $desc ), 0, 200 ) : '' ) . "\n";
			}
			$out .= "\n";
		}

		// Main products: best sellers of the last 90 days, then the newest.
		$ids = array();
		foreach ( SI_Sales::velocity_map( 90 ) as $id => $per_day ) {
			$p   = wc_get_product( $id );
			$pid = $p && $p->get_parent_id() ? $p->get_parent_id() : $id;
			$ids[ $pid ] = ( $ids[ $pid ] ?? 0 ) + $per_day;
		}
		arsort( $ids );
		$ids = array_keys( $ids );
		if ( count( $ids ) < (int) $s['llms_products'] ) {
			$ids = array_unique( array_merge( $ids, wc_get_products( array( 'status' => 'publish', 'limit' => (int) $s['llms_products'], 'return' => 'ids', 'orderby' => 'date', 'order' => 'DESC' ) ) ) );
		}
		$lines = array();
		foreach ( $ids as $id ) {
			$p = wc_get_product( $id );
			if ( ! $p || 'publish' !== $p->get_status() || 'hidden' === $p->get_catalog_visibility() ) {
				continue;
			}
			$short   = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $p->get_short_description() ? $p->get_short_description() : $p->get_description() ) ) );
			$price   = html_entity_decode( wp_strip_all_tags( wc_price( wc_get_price_to_display( $p ) ) ), ENT_QUOTES, 'UTF-8' );
			if ( $p->is_type( 'variable' ) && (float) $p->get_variation_price( 'min', true ) !== (float) $p->get_variation_price( 'max', true ) ) {
				/* translators: %s: lowest price */
				$price = sprintf( __( 'from %s', 'store-insights' ), $price );
			}
			$lines[] = '- [' . wp_strip_all_tags( $p->get_name() ) . '](' . $p->get_permalink() . '): ' . $price . ( $p->is_in_stock() ? '' : ' (' . __( 'out of stock', 'store-insights' ) . ')' ) . ( $short ? ' – ' . mb_substr( $short, 0, 160 ) : '' );
			if ( count( $lines ) >= (int) $s['llms_products'] ) {
				break;
			}
		}
		if ( $lines ) {
			$out .= '## ' . __( 'Main products', 'store-insights' ) . "\n\n" . implode( "\n", $lines ) . "\n\n";
		}

		$pages = array();
		foreach ( array( wc_terms_and_conditions_page_id(), (int) get_option( 'wp_page_for_privacy_policy' ) ) as $pid ) {
			if ( $pid && 'publish' === get_post_status( $pid ) ) {
				$pages[ $pid ] = 1;
			}
		}
		foreach ( (array) $s['llms_pages'] as $pid ) {
			if ( 'publish' === get_post_status( (int) $pid ) ) {
				$pages[ (int) $pid ] = 1;
			}
		}
		if ( $pages ) {
			$out .= '## ' . __( 'Shopping information', 'store-insights' ) . "\n\n";
			foreach ( array_keys( $pages ) as $pid ) {
				$out .= '- [' . get_the_title( $pid ) . '](' . get_permalink( $pid ) . ")\n";
			}
			$out .= "\n";
		}
		$addr = array_filter( array( get_option( 'woocommerce_store_address' ), get_option( 'woocommerce_store_city' ) ) );
		$out .= '## ' . __( 'Contact', 'store-insights' ) . "\n\n- " . __( 'Website', 'store-insights' ) . ': ' . home_url( '/' ) . "\n";
		if ( $addr ) {
			$out .= '- ' . __( 'Address', 'store-insights' ) . ': ' . implode( ', ', $addr ) . "\n";
		}
		if ( is_email( (string) $s['llms_email'] ) ) {
			$out .= '- ' . __( 'Email', 'store-insights' ) . ': ' . $s['llms_email'] . "\n";
		}
		set_transient( 'si_llms_txt', $out, 6 * HOUR_IN_SECONDS );
		return $out;
	}

	/* ---------- Product data for Google and AI ---------- */

	/** Adds brand, GTIN, condition, delivery and return policy to WooCommerce’s product data (JSON-LD). */
	public static function product_schema( $markup, $product ) {
		if ( ! $product instanceof WC_Product ) {
			return $markup;
		}
		$s  = SI_Settings::all();
		$on = (bool) $s['schema_enabled'];
		if ( $on && empty( $markup['brand'] ) ) {
			$brand = SI_Feeds::brand_of( $product );
			if ( '' !== $brand ) {
				$markup['brand'] = array( '@type' => 'Brand', 'name' => $brand );
			}
		}
		if ( $on && empty( $markup['gtin'] ) && method_exists( $product, 'get_global_unique_id' ) && $product->get_global_unique_id() ) {
			$markup['gtin'] = (string) $product->get_global_unique_id();
		}
		if ( empty( $markup['offers'] ) || ! is_array( $markup['offers'] ) ) {
			return $markup;
		}
		$country  = substr( (string) get_option( 'woocommerce_default_country', 'BG' ), 0, 2 );
		$currency = get_woocommerce_currency();
		// One shop-wide policy: the offers only point to it (Google reads it from the Organization).
		$policy = $s['schema_shipping'] && 'policy' === $s['schema_ship_mode'] && $product->needs_shipping();
		if ( $policy ) {
			self::$ship_used = true;
		}
		$ship     = $policy ? array( '@type' => 'OfferShippingDetails', 'hasShippingService' => array( '@id' => self::ship_policy_id() ) ) : array(
			'@type'               => 'OfferShippingDetails',
			'shippingRate'        => array( '@type' => 'MonetaryAmount', 'value' => (float) $s['schema_ship_cost'], 'currency' => $currency ),
			'shippingDestination' => array( '@type' => 'DefinedRegion', 'addressCountry' => $country ),
			'deliveryTime'        => array(
				'@type'        => 'ShippingDeliveryTime',
				'handlingTime' => array( '@type' => 'QuantitativeValue', 'minValue' => 0, 'maxValue' => (int) $s['schema_handling_days'], 'unitCode' => 'DAY' ),
				'transitTime'  => array( '@type' => 'QuantitativeValue', 'minValue' => 1, 'maxValue' => (int) $s['schema_transit_days'], 'unitCode' => 'DAY' ),
			),
		);
		$returns = array(
			'@type'                => 'MerchantReturnPolicy',
			'applicableCountry'    => $country,
			'returnPolicyCategory' => 'https://schema.org/MerchantReturnFiniteReturnWindow',
			'merchantReturnDays'   => (int) $s['schema_return_days'],
			'returnMethod'         => 'https://schema.org/ReturnByMail',
			'returnFees'           => 'free' === $s['schema_return_fees'] ? 'https://schema.org/FreeReturn' : 'https://schema.org/ReturnFeesCustomerResponsibility',
		);
		$single = isset( $markup['offers']['@type'] );
		if ( $single ) {
			$markup['offers'] = array( $markup['offers'] );
		}
		foreach ( $markup['offers'] as $i => $offer ) {
			if ( ! is_array( $offer ) ) {
				continue;
			}
			if ( $on ) {
				$markup['offers'][ $i ]['itemCondition'] = 'https://schema.org/NewCondition';
			}
			$same_cur = empty( $offer['priceCurrency'] ) || $offer['priceCurrency'] === $currency;
			if ( $s['schema_shipping'] && ( $policy || 'policy' !== $s['schema_ship_mode'] ) && $same_cur && empty( $offer['shippingDetails'] ) ) {
				$markup['offers'][ $i ]['shippingDetails'] = $ship;
			}
			if ( $s['schema_returns'] && empty( $offer['hasMerchantReturnPolicy'] ) ) {
				$markup['offers'][ $i ]['hasMerchantReturnPolicy'] = $returns;
			}
		}
		if ( $single ) {
			$markup['offers'] = $markup['offers'][0];
		}
		return $markup;
	}

	/* ---------- Shop-wide delivery policy (Organization → hasShippingService) ---------- */

	/** A product on this page points to the policy; set while WooCommerce builds the product data. */
	private static $ship_used = false;
	/** The policy was already put inside the Organization of the SEO plugin. */
	private static $ship_done = false;

	public static function ship_policy_id() {
		return home_url( '/#shipping-policy' );
	}

	private static function ship_policy_on() {
		return SI_Settings::get( 'schema_shipping' ) && 'policy' === SI_Settings::get( 'schema_ship_mode' );
	}

	/** The delivery policy as schema.org ShippingService – name, country, price (exact or “up to”), free from, times. */
	public static function ship_policy() {
		$s        = SI_Settings::all();
		$country  = substr( (string) get_option( 'woocommerce_default_country', 'BG' ), 0, 2 );
		$currency = get_woocommerce_currency();
		$dest     = array( '@type' => 'DefinedRegion', 'addressCountry' => $country );
		$period   = function ( $min, $max ) {
			return array( '@type' => 'ServicePeriod', 'duration' => array( '@type' => 'QuantitativeValue', 'minValue' => (int) $min, 'maxValue' => (int) $max, 'unitCode' => 'DAY' ) );
		};
		$rate     = array( '@type' => 'MonetaryAmount', 'currency' => $currency );
		$rate[ 'max' === $s['schema_ship_rate'] ? 'maxValue' : 'value' ] = (float) $s['schema_ship_cost'];
		$cond     = array(
			'@type'               => 'ShippingConditions',
			'shippingDestination' => $dest,
			'shippingRate'        => $rate,
			'transitTime'         => $period( 1, max( 1, (int) $s['schema_transit_days'] ) ),
		);
		$free     = (float) $s['schema_ship_free_from'];
		if ( $free > 0 ) {
			$cond['orderValue'] = array( '@type' => 'MonetaryAmount', 'currency' => $currency, 'minValue' => 0, 'maxValue' => $free );
			$conds              = array(
				$cond,
				array_merge( $cond, array(
					'orderValue'   => array( '@type' => 'MonetaryAmount', 'currency' => $currency, 'minValue' => $free ),
					'shippingRate' => array( '@type' => 'MonetaryAmount', 'currency' => $currency, 'value' => 0 ),
				) ),
			);
		} else {
			$conds = $cond;
		}
		$name = trim( (string) $s['schema_ship_name'] );
		if ( '' === $name ) {
			/* translators: %s: country */
			$name = sprintf( __( 'Delivery in %s', 'store-insights' ), WC()->countries->countries[ $country ] ?? $country );
		}
		return array(
			'@type'              => 'ShippingService',
			'@id'                => self::ship_policy_id(),
			'name'               => $name,
			'handlingTime'       => $period( 0, (int) $s['schema_handling_days'] ),
			'shippingConditions' => $conds,
		);
	}

	/** Yoast SEO: the policy goes inside the shop’s Organization. */
	public static function ship_policy_yoast( $org ) {
		if ( ! self::ship_policy_on() || ! is_array( $org ) || ! empty( $org['hasShippingService'] ) ) {
			return $org;
		}
		$org['hasShippingService'] = self::ship_policy();
		self::$ship_done           = true;
		return $org;
	}

	/** Without Yoast's Organization: the policy as its own node on the page, so the products' reference resolves. */
	public static function ship_policy_footer() {
		if ( self::$ship_done || ! self::$ship_used || ! self::ship_policy_on() ) {
			return;
		}
		echo '<script type="application/ld+json">' . wp_json_encode( array( '@context' => 'https://schema.org' ) + self::ship_policy(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . '</script>' . "\n";
	}

	/** What the product data (for Google and AI) is missing – for the check in the “AI visibility” tab. */
	public static function schema_gaps( WC_Product $p ) {
		$gaps = array();
		if ( '' === SI_Feeds::brand_of( $p ) ) {
			$gaps[] = __( 'no brand', 'store-insights' );
		}
		if ( method_exists( $p, 'get_global_unique_id' ) && ! $p->is_type( 'variable' ) && '' === (string) $p->get_global_unique_id() ) {
			$gaps[] = __( 'no GTIN/EAN', 'store-insights' );
		}
		if ( ! $p->get_image_id() ) {
			$gaps[] = __( 'no image', 'store-insights' );
		}
		if ( mb_strlen( trim( wp_strip_all_tags( $p->get_description() . ' ' . $p->get_short_description() ) ) ) < 120 ) {
			$gaps[] = __( 'short description', 'store-insights' );
		}
		if ( ! $p->get_review_count() ) {
			$gaps[] = __( 'no reviews', 'store-insights' );
		}
		if ( ! SI_FAQ::get( 'product', $p->get_id() ) ) {
			$gaps[] = __( 'no questions and answers', 'store-insights' );
		}
		return $gaps;
	}

	public static function init() {
		add_action( 'init', array( __CLASS__, 'serve_llms' ), 99 ); // after WooCommerce has registered products and categories
		add_action( 'template_redirect', array( __CLASS__, 'log_ua_bot' ), 0 );
		add_filter( 'woocommerce_structured_data_product', array( __CLASS__, 'product_schema' ), 20, 2 );
		add_filter( 'wpseo_schema_organization', array( __CLASS__, 'ship_policy_yoast' ), 20 );
		add_action( 'wp_footer', array( __CLASS__, 'ship_policy_footer' ), 20 ); // after WooCommerce prints the product data (priority 10)
		foreach ( array( 'save_post_product', 'edited_product_cat', 'created_product_cat', 'update_option_si_settings' ) as $hook ) {
			add_action( $hook, function () {
				delete_transient( 'si_llms_txt' );
			} );
		}
	}
}
