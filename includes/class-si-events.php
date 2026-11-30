<?php
defined( 'ABSPATH' ) || exit;

/**
 * Small events table:
 *  - “cart”  – a product added to the cart (for the product funnel: views → cart → purchase);
 *  - “error” – an error message shown in the cart or at the checkout (wrong postcode, card declined, invalid coupon…).
 * Emails and long numbers in messages are blanked out before saving.
 */
class SI_Events {

	public static function init() {
		add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'on_add' ), 20, 6 );
		add_filter( 'woocommerce_add_error', array( __CLASS__, 'on_notice' ), 99 );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'on_store_api' ), 99, 3 );
	}

	private static function ids() {
		$vid = isset( $_COOKIE['si_vid'] ) ? SI_Tracker::clean_id( wp_unslash( $_COOKIE['si_vid'] ) ) : ''; // phpcs:ignore
		$sid = isset( $_COOKIE['si_sid'] ) ? SI_Tracker::clean_id( wp_unslash( $_COOKIE['si_sid'] ) ) : ''; // phpcs:ignore
		return array( $vid, $sid );
	}

	/** Bots open “add to cart” links without cookies – such adds are not counted (like the carts). */
	private static function is_person( $vid ) {
		return '' !== $vid || is_user_logged_in();
	}

	private static function insert( $data ) {
		global $wpdb;
		$wpdb->insert( SI_Install::tables()['events'], $data + array( 'created_at' => current_time( 'mysql', true ) ) );
	}

	public static function on_add( $key, $product_id, $qty, $variation_id = 0, $variation = array(), $cart_item_data = array() ) {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return;
		}
		list( $vid, $sid ) = self::ids();
		if ( ! self::is_person( $vid ) ) {
			return;
		}
		self::insert( array( 'type' => 'cart', 'object_id' => absint( $product_id ), 'variation_id' => absint( $variation_id ), 'qty' => max( 1, (int) $qty ), 'visitor_id' => $vid, 'session_id' => $sid ) );
	}

	/** Blanks out personal data and long numbers; the “key” groups the same message with different numbers. */
	public static function clean( $msg ) {
		$msg = html_entity_decode( wp_strip_all_tags( (string) $msg ), ENT_QUOTES, 'UTF-8' );
		$msg = preg_replace( '/[^\s@]+@[^\s@]+\.[A-Za-z]{2,}/u', '[email]', $msg );
		$msg = preg_replace( '/\+?\d[\d\s\-]{6,}\d/u', '[number]', $msg );
		return trim( preg_replace( '/\s+/u', ' ', mb_substr( $msg, 0, 250 ) ) );
	}

	public static function key( $msg ) {
		return md5( mb_strtolower( preg_replace( '/\d+([.,]\d+)?/u', '#', $msg ) ) );
	}

	private static function record_error( $msg, $where ) {
		static $seen = array();
		$text = self::clean( $msg );
		list( $vid, $sid ) = self::ids();
		if ( '' === $text || isset( $seen[ $vid . '|' . $text ] ) ) {
			return;
		}
		$seen[ $vid . '|' . $text ] = 1;
		if ( ! self::is_person( $vid ) ) {
			return;
		}
		global $wpdb;
		$t = SI_Install::tables();
		// The same message for the same visitor within 2 minutes is counted once (double submits, AJAX repeats).
		$dup = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t['events']} WHERE type = 'error' AND visitor_id = %s AND text = %s AND created_at > %s LIMIT 1", $vid, $text, gmdate( 'Y-m-d H:i:s', time() - 120 ) ) );
		if ( $dup ) {
			return;
		}
		self::insert( array( 'type' => 'error', 'visitor_id' => $vid, 'session_id' => $sid, 'text' => $text, 'grp' => self::key( $text ), 'path' => $where ) );
	}

	/** Where the message was shown: checkout, cart, my account or another page. */
	private static function where() {
		$ref = wp_get_referer();
		$uri = $ref ? $ref : ( isset( $_SERVER['REQUEST_URI'] ) ? home_url( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '' ); // phpcs:ignore
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		foreach ( array( 'checkout', 'cart', 'myaccount' ) as $page ) {
			$id = function_exists( 'wc_get_page_id' ) ? wc_get_page_id( $page ) : 0;
			if ( $id > 0 && 0 === strpos( $path, (string) wp_parse_url( get_permalink( $id ), PHP_URL_PATH ) ) ) {
				return $page;
			}
		}
		return ( isset( $_REQUEST['wc-ajax'] ) && 'checkout' === $_REQUEST['wc-ajax'] ) ? 'checkout' : 'other'; // phpcs:ignore
	}

	/** Every WooCommerce error notice (classic cart and checkout, coupons, payment gateways). */
	public static function on_notice( $message ) {
		if ( ! is_admin() || wp_doing_ajax() ) {
			self::record_error( $message, self::where() );
		}
		return $message;
	}

	/** Errors of the block cart and checkout (Store API). */
	public static function on_store_api( $response, $server, $request ) {
		if ( $response instanceof WP_REST_Response && $response->is_error() && 0 === strpos( (string) $request->get_route(), '/wc/store' ) ) {
			$d = $response->get_data();
			if ( ! empty( $d['message'] ) ) {
				$route = (string) $request->get_route();
				self::record_error( $d['message'], false !== strpos( $route, 'checkout' ) ? 'checkout' : 'cart' );
			}
		}
		return $response;
	}

	public static function cleanup() {
		global $wpdb;
		$t = SI_Install::tables();
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$t['events']} WHERE created_at < %s", gmdate( 'Y-m-d H:i:s', time() - 400 * DAY_IN_SECONDS ) ) );
	}

	/* ---------- Reports ---------- */

	/**
	 * Product funnel for the period: views (visitors) → added to the cart (visitors) → orders.
	 * $cc_sql: “ AND s.country IN (…)” or ''.
	 */
	public static function funnel( $since, $cc_sql, $cc_codes, $limit = 40 ) {
		global $wpdb;
		$t     = SI_Install::tables();
		$join  = $cc_sql ? " JOIN {$t['sessions']} s ON s.session_id = x.session_id" : '';
		$views = $wpdb->get_results( $wpdb->prepare( "SELECT x.object_id id, COUNT(*) views, COUNT(DISTINCT x.visitor_id) vis FROM {$t['pageviews']} x{$join} WHERE x.page_type = 'product' AND x.object_id > 0 AND x.created_at >= %s{$cc_sql} GROUP BY x.object_id", $since ), OBJECT_K ); // phpcs:ignore
		$adds  = $wpdb->get_results( $wpdb->prepare( "SELECT x.object_id id, COUNT(*) adds, COUNT(DISTINCT x.visitor_id) vis FROM {$t['events']} x{$join} WHERE x.type = 'cart' AND x.created_at >= %s{$cc_sql} GROUP BY x.object_id", $since ), OBJECT_K ); // phpcs:ignore
		$sales = SI_Sales::aggregate( $since, gmdate( 'Y-m-d H:i:s', time() + 60 ), 'product', $cc_codes );
		$ids   = array_unique( array_merge( array_keys( $views ), array_keys( $adds ), array_keys( (array) $sales['rows'] ) ) );
		$rows  = array();
		$tot   = array( 'vis' => 0, 'add' => 0, 'ord' => 0 );
		foreach ( $ids as $id ) {
			$r = array(
				'id'     => (int) $id,
				'views'  => isset( $views[ $id ] ) ? (int) $views[ $id ]->views : 0,
				'vis'    => isset( $views[ $id ] ) ? (int) $views[ $id ]->vis : 0,
				'add'    => isset( $adds[ $id ] ) ? (int) $adds[ $id ]->vis : 0,
				'orders' => isset( $sales['rows'][ $id ] ) ? (int) $sales['rows'][ $id ]->orders : 0,
			);
			$tot['vis'] += $r['vis'];
			$tot['add'] += $r['add'];
			$tot['ord'] += $r['orders'];
			$rows[]      = $r;
		}
		usort( $rows, function ( $a, $b ) {
			return array( $b['vis'], $b['add'] ) <=> array( $a['vis'], $a['add'] );
		} );
		return array( 'rows' => array_slice( $rows, 0, $limit ), 'totals' => $tot );
	}

	/** Error messages grouped, with how many of those visitors ordered afterwards. */
	public static function errors( $since, $cc_sql ) {
		global $wpdb;
		$t    = SI_Install::tables();
		$join = $cc_sql ? " JOIN {$t['sessions']} s ON s.session_id = x.session_id" : '';
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT x.grp, MAX(x.text) text, MAX(x.path) path, COUNT(*) n, COUNT(DISTINCT x.visitor_id) vis, MAX(x.created_at) last,
			        COUNT(DISTINCT CASE WHEN EXISTS (SELECT 1 FROM {$t['carts']} c WHERE c.visitor_id = x.visitor_id AND c.status IN ('converted','recovered') AND c.updated_at >= x.created_at) THEN x.visitor_id END) ordered
			 FROM {$t['events']} x{$join} WHERE x.type = 'error' AND x.created_at >= %s{$cc_sql} GROUP BY x.grp ORDER BY vis DESC, n DESC LIMIT 30",
			$since
		) );
	}

	/** A short, practical tip for the most common kinds of checkout errors. */
	public static function advice( $text ) {
		$t   = mb_strtolower( $text );
		$map = array(
			'/postcode|zip|пощенски/u'                    => __( 'Check the postcode field: is it required, and does it accept the Bulgarian format (4 digits)? Many customers do not know their postcode – consider making it optional.', 'store-insights' ),
			'/phone|телефон/u'                            => __( 'Accept the phone in any common format (+359, 0888, with spaces) and show an example in the field.', 'store-insights' ),
			'/card|declin|payment|плащан|карта|отказан/u' => __( 'Payment problems: check the gateway settings and 3-D Secure, and offer an alternative (cash on delivery, bank transfer) in the same message.', 'store-insights' ),
			'/coupon|купон|код за отстъпка/u'             => __( 'People try coupons that do not work – check for expired codes that are still advertised, and consider hiding the coupon field until a code is entered.', 'store-insights' ),
			'/stock|наличност|наличн/u'                   => __( 'Customers try to buy more than you have – update the stock or allow backorders with a clear delivery time.', 'store-insights' ),
			'/shipping|доставка|офис|office|courier|куриер/u' => __( 'A delivery problem: check that every region has a shipping method and that office selection works on mobile.', 'store-insights' ),
			'/account|registered|профил|регистриран|log in|влезте/u' => __( 'The email already has an account: allow ordering as a guest or show a clear “Log in” link in the message.', 'store-insights' ),
			'/terms|условия/u'                            => __( 'The terms checkbox is missed: make it more visible, or tick it with the order button (“By ordering you accept…”).', 'store-insights' ),
			'/required|задължително|is a required/u'      => __( 'A required field is missed: ask yourself whether it is really needed – every extra field loses customers.', 'store-insights' ),
		);
		foreach ( $map as $re => $tip ) {
			if ( preg_match( $re, $t ) ) {
				return $tip;
			}
		}
		return '';
	}
}
