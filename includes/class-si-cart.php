<?php
defined( 'ABSPATH' ) || exit;

/**
 * Записва съдържанието на количката, имейла от касата и дали е завършена поръчка.
 * Статуси: active, abandoned, recovered, converted, lost, closed.
 */
class SI_Cart {

	private static $dirty = false;

	public static function init() {
		$hooks = array(
			'woocommerce_add_to_cart',
			'woocommerce_cart_item_removed',
			'woocommerce_after_cart_item_quantity_update',
			'woocommerce_cart_item_restored',
			'woocommerce_cart_emptied',
			'woocommerce_applied_coupon',
		);
		foreach ( $hooks as $hook ) {
			add_action( $hook, array( __CLASS__, 'mark_dirty' ) );
		}
		add_action( 'shutdown', array( __CLASS__, 'maybe_snapshot' ), 5 );

		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'wp_ajax_si_capture', array( __CLASS__, 'capture' ) );
		add_action( 'wp_ajax_nopriv_si_capture', array( __CLASS__, 'capture' ) );
		add_action( 'woocommerce_checkout_update_order_review', array( __CLASS__, 'capture_from_review' ) );

		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'order_classic' ), 10, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'order_blocks' ) );

		add_action( 'template_redirect', array( __CLASS__, 'handle_links' ), 5 );

		// Изтрита, в кошчето, отказана, възстановена сума или неуспешна поръчка не се брои в статистиката.
		add_action( 'woocommerce_trash_order', array( __CLASS__, 'void_order' ) );
		add_action( 'woocommerce_before_delete_order', array( __CLASS__, 'void_order' ) );
		add_action( 'woocommerce_delete_order', array( __CLASS__, 'void_order' ) );
		add_action( 'woocommerce_untrash_order', array( __CLASS__, 'maybe_restore_order' ) );
		add_action( 'trashed_post', array( __CLASS__, 'post_trashed' ) );
		add_action( 'before_delete_post', array( __CLASS__, 'post_trashed' ) );
		add_action( 'untrashed_post', array( __CLASS__, 'post_untrashed' ) );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'order_status_changed' ), 10, 3 );
	}

	public static function mark_dirty() {
		if ( SI_Tracker::is_bot() || SI_Tracker::is_listed_bot() || ! SI_Tracker::should_track_user() ) {
			return;
		}
		// Ботовете обхождат линковете „?add-to-cart=“ без JavaScript и без бисквитки – истинските хора идват с бисквитката на тракера.
		if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'GET' === $_SERVER['REQUEST_METHOD'] && isset( $_GET['add-to-cart'] ) && empty( $_COOKIE['si_vid'] ) && ! is_user_logged_in() ) {
			return;
		}
		self::$dirty = true;
	}

	public static function maybe_snapshot() {
		if ( ! self::$dirty ) {
			return;
		}
		self::$dirty = false;
		if ( function_exists( 'WC' ) && WC()->cart ) {
			self::snapshot();
		}
	}

	/** Последната незавършена количка на посетителя. */
	public static function open_row( $vid ) {
		global $wpdb;
		$t = SI_Install::tables();
		return $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$t['carts']} WHERE visitor_id = %s AND status IN ('active','abandoned') ORDER BY id DESC LIMIT 1",
			$vid
		) );
	}

	public static function snapshot() {
		global $wpdb;
		$t   = SI_Install::tables();
		$vid = SI_Tracker::visitor_id( true );

		$items = array();
		$total = 0.0;
		$count = 0;
		foreach ( WC()->cart->get_cart() as $ci ) {
			if ( empty( $ci['data'] ) || ! is_a( $ci['data'], 'WC_Product' ) ) {
				continue;
			}
			$product = $ci['data'];
			$qty     = (int) $ci['quantity'];
			$price   = (float) wc_get_price_to_display( $product );
			$items[] = array(
				'product_id'   => (int) $ci['product_id'],
				'variation_id' => isset( $ci['variation_id'] ) ? (int) $ci['variation_id'] : 0,
				'variation'    => isset( $ci['variation'] ) && is_array( $ci['variation'] ) ? $ci['variation'] : array(),
				'qty'          => $qty,
				'name'         => wp_strip_all_tags( $product->get_name() ),
				'price'        => $price,
				'sku'          => $product->get_sku(),
			);
			$total += $price * $qty;
			$count += $qty;
		}

		$row = self::open_row( $vid );
		$now = current_time( 'mysql', true );

		if ( ! $items ) {
			// Изпразнена количка без поръчка – не я пазим като активна.
			if ( $row && 'active' === $row->status ) {
				$wpdb->delete( $t['carts'], array( 'id' => $row->id ), array( '%d' ) );
			}
			return;
		}

		$data = array(
			'user_id'    => get_current_user_id(),
			'items'      => wp_json_encode( $items ),
			'item_count' => $count,
			'cart_total' => round( $total, 4 ),
			'currency'   => get_woocommerce_currency(),
			'status'      => 'active',
			'updated_at'  => $now,
			'skip_reason' => '', // клиентът е активен отново – правилата се проверяват наново
		);

		$user = wp_get_current_user();
		if ( $user && $user->exists() ) {
			$data['email'] = $user->user_email;
			if ( $user->first_name ) {
				$data['first_name'] = mb_substr( $user->first_name, 0, 100 );
			}
		}

		if ( $row ) {
			$wpdb->update( $t['carts'], $data, array( 'id' => $row->id ) );
			return;
		}

		$sid = isset( $_COOKIE['si_sid'] ) ? SI_Tracker::clean_id( wp_unslash( $_COOKIE['si_sid'] ) ) : '';
		$src = self::session_source( $sid, $vid );

		$wpdb->insert( $t['carts'], array_merge( $data, array(
			'visitor_id' => $vid,
			'session_id' => $sid,
			'token'      => bin2hex( random_bytes( 16 ) ),
			'source'     => $src['source'],
			'medium'     => $src['medium'],
			'country'    => $src['country'],
			'city'       => $src['city'],
			'created_at' => $now,
		) ) );
	}

	private static function session_source( $sid, $vid ) {
		global $wpdb;
		$t   = SI_Install::tables();
		$row = null;
		if ( $sid ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT source, medium, country, city FROM {$t['sessions']} WHERE session_id = %s", $sid ) );
		}
		if ( ! $row ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT source, medium, country, city FROM {$t['visitors']} WHERE visitor_id = %s", $vid ) );
		}
		if ( $row ) {
			return array( 'source' => $row->source, 'medium' => $row->medium, 'country' => $row->country, 'city' => $row->city );
		}
		$geo = SI_Geo::locate();
		return array( 'source' => '(unknown)', 'medium' => '(none)', 'country' => $geo['country'], 'city' => $geo['city'] );
	}

	/* ---------- Имейл от касата ---------- */

	public static function enqueue() {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_order_received_page() || ! SI_Tracker::should_track_user() ) {
			return;
		}
		wp_enqueue_script( 'si-checkout', SI_URL . 'assets/checkout.js', array(), SI_VERSION, true );
		wp_localize_script( 'si-checkout', 'SI_CHECKOUT', array( 'ajax' => admin_url( 'admin-ajax.php' ) ) );
	}

	public static function capture() {
		$email = sanitize_email( isset( $_POST['email'] ) ? wp_unslash( $_POST['email'] ) : '' );
		if ( ! is_email( $email ) ) {
			wp_send_json_error();
		}
		$first = sanitize_text_field( isset( $_POST['first_name'] ) ? wp_unslash( $_POST['first_name'] ) : '' );
		$phone = isset( $_POST['phone'] ) ? self::clean_phone( wp_unslash( $_POST['phone'] ) ) : '';
		self::set_contact( $email, $first, $phone );
		wp_send_json_success();
	}

	public static function capture_from_review( $post_data ) {
		parse_str( (string) $post_data, $d );
		if ( ! empty( $d['billing_email'] ) && is_email( $d['billing_email'] ) ) {
			self::set_contact( sanitize_email( $d['billing_email'] ), sanitize_text_field( isset( $d['billing_first_name'] ) ? $d['billing_first_name'] : '' ), self::clean_phone( $d['billing_phone'] ?? '' ) );
		}
	}

	/** Phone: digits, a leading + and spaces only. */
	public static function clean_phone( $phone ) {
		$phone = trim( preg_replace( '/[^0-9+ ]/', '', (string) $phone ) );
		return strlen( preg_replace( '/\D/', '', $phone ) ) >= 6 ? mb_substr( $phone, 0, 40 ) : '';
	}

	private static function set_contact( $email, $first = '', $phone = '' ) {
		$vid = SI_Tracker::visitor_id( false );
		if ( ! $vid ) {
			return;
		}
		global $wpdb;
		$table = SI_Install::tables()['carts'];
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, email, first_name, phone FROM {$table} WHERE visitor_id = %s AND status IN ('active','abandoned') ORDER BY id DESC LIMIT 1",
			$vid
		) );
		if ( ! $row ) {
			return;
		}
		$data = array( 'email' => mb_substr( $email, 0, 191 ) );
		if ( $first ) {
			$data['first_name'] = mb_substr( $first, 0, 100 );
		}
		if ( $phone ) {
			$data['phone'] = $phone;
		}
		$changes = array_diff_assoc( $data, (array) $row );
		if ( $changes ) {
			$wpdb->update( $table, $changes, array( 'id' => $row->id ) );
		}
	}

	/* ---------- Поръчки ---------- */

	public static function order_classic( $order_id, $posted = null, $order = null ) {
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
		if ( $order ) {
			self::mark_order( $order );
		}
	}

	public static function order_blocks( $order ) {
		if ( $order instanceof WC_Order ) {
			self::mark_order( $order );
		}
	}

	private static function mark_order( WC_Order $order ) {
		global $wpdb;
		$t   = SI_Install::tables();
		$row = null;

		// 1) По купон от имейл за връщане (работи и от друго устройство).
		foreach ( $order->get_coupon_codes() as $code ) {
			$row = $wpdb->get_row( $wpdb->prepare(
				"SELECT * FROM {$t['carts']} WHERE coupon_code <> '' AND LOWER(coupon_code) = %s AND order_id = 0 ORDER BY id DESC LIMIT 1",
				strtolower( $code )
			) );
			if ( $row ) {
				break;
			}
		}
		// 2) По бисквитката на посетителя.
		if ( ! $row ) {
			$vid = SI_Tracker::visitor_id( false );
			$row = $vid ? self::open_row( $vid ) : null;
		}
		if ( ! $row || (int) $row->order_id ) {
			return;
		}

		$recovered = 'abandoned' === $row->status || (int) $row->emails_sent > 0 || ! empty( $row->clicked_at );

		$wpdb->update( $t['carts'], array(
			'status'      => $recovered ? 'recovered' : 'converted',
			'order_id'    => $order->get_id(),
			'order_total' => (float) $order->get_total(),
			'email'       => $row->email ? $row->email : $order->get_billing_email(),
			'updated_at'  => current_time( 'mysql', true ),
		), array( 'id' => $row->id ) );

		$order->update_meta_data( '_si_source', $row->source . ' / ' . $row->medium );
		if ( $recovered ) {
			$order->update_meta_data( '_si_recovered', 'yes' );
		}
		$order->save();
	}

	/* ---------- Fake carts from bots ---------- */

	/**
	 * A cart is treated as made by a bot when it has no email, no logged-in customer and no order,
	 * is older than 2 hours, and not a single page view was recorded for that visitor
	 * (real people browse before they add to the cart; bots that open “add to cart” links do not).
	 */
	private static function junk_sql( $alias = 'c' ) {
		global $wpdb;
		$t = SI_Install::tables();
		return $wpdb->prepare(
			"{$alias}.status IN ('active','abandoned','lost') AND {$alias}.email = '' AND {$alias}.user_id = 0 AND {$alias}.order_id = 0
			 AND {$alias}.created_at < %s AND NOT EXISTS (SELECT 1 FROM {$t['pageviews']} p WHERE p.visitor_id = {$alias}.visitor_id)",
			gmdate( 'Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS )
		);
	}

	/** Count, value and date range of the fake carts (cached for 10 minutes). */
	public static function junk_stats( $fresh = false ) {
		$cached = $fresh ? false : get_transient( 'si_junk_carts' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		global $wpdb;
		$t   = SI_Install::tables();
		$row = $wpdb->get_row( "SELECT COUNT(*) n, COALESCE(SUM(c.cart_total),0) v, MIN(c.created_at) first_at, MAX(c.created_at) last_at FROM {$t['carts']} c WHERE " . self::junk_sql() ); // phpcs:ignore
		$out = array( 'n' => (int) $row->n, 'value' => (float) $row->v, 'first' => $row->first_at, 'last' => $row->last_at );
		set_transient( 'si_junk_carts', $out, 10 * MINUTE_IN_SECONDS );
		return $out;
	}

	/** Deletes the fake carts in batches. Returns how many were deleted. */
	public static function clean_junk( $max = 50000 ) {
		global $wpdb;
		$t       = SI_Install::tables();
		$deleted = 0;
		while ( $deleted < $max ) {
			$ids = $wpdb->get_col( "SELECT c.id FROM {$t['carts']} c WHERE " . self::junk_sql() . ' LIMIT 1000' ); // phpcs:ignore
			if ( ! $ids ) {
				break;
			}
			$wpdb->query( "DELETE FROM {$t['carts']} WHERE id IN (" . implode( ',', array_map( 'intval', $ids ) ) . ')' ); // phpcs:ignore
			$deleted += count( $ids );
		}
		delete_transient( 'si_junk_carts' );
		if ( $deleted ) {
			update_option( 'si_junk_cleaned', array( 'n' => $deleted, 'time' => time() ), false );
		}
		return $deleted;
	}

	/* ---------- Изтрити и отказани поръчки ---------- */

	const DEAD_STATUSES = array( 'trash', 'cancelled', 'refunded', 'failed' );

	/** Поръчката отпада от статистиката (количката се маркира „void“; order_id се пази за възстановяване). */
	public static function void_order( $order_id ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare(
			"UPDATE {$wpdb->prefix}si_carts SET status = 'void' WHERE order_id = %d AND status IN ('converted','recovered')",
			(int) $order_id
		) );
	}

	/** Връща поръчката в статистиката като „поръчана“ или „възстановена“ (по същото правило като при поръчване). */
	public static function restore_order( $order_id ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare(
			"UPDATE {$wpdb->prefix}si_carts
			 SET status = IF(abandoned_at IS NOT NULL OR emails_sent > 0 OR clicked_at IS NOT NULL, 'recovered', 'converted')
			 WHERE order_id = %d AND status = 'void'",
			(int) $order_id
		) );
	}

	public static function maybe_restore_order( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( $order && ! in_array( $order->get_status(), self::DEAD_STATUSES, true ) ) {
			self::restore_order( $order_id );
		}
	}

	/** Поръчки, пазени като публикации (без HPOS) и изтрити/преместени директно. */
	public static function post_trashed( $post_id ) {
		if ( in_array( get_post_type( $post_id ), array( 'shop_order', 'shop_order_placehold' ), true ) ) {
			self::void_order( $post_id );
		}
	}

	public static function post_untrashed( $post_id ) {
		if ( 'shop_order' === get_post_type( $post_id ) ) {
			self::maybe_restore_order( $post_id );
		}
	}

	public static function order_status_changed( $order_id, $from, $to ) {
		if ( in_array( $to, self::DEAD_STATUSES, true ) ) {
			self::void_order( $order_id );
		} else {
			self::restore_order( $order_id );
		}
	}

	/** Read only the statuses. Always confirm changes and missing orders through WooCommerce. */
	private static function stored_statuses( $rows ) {
		global $wpdb;
		if ( has_filter( 'woocommerce_order_get_status' ) || ! apply_filters( 'si_bulk_order_check', true ) ) {
			return array();
		}
		$ids = array_unique( array_map( 'intval', wp_list_pluck( $rows, 'order_id' ) ) );
		$list = implode( ',', $ids );
		$sql = SI_Sales::hpos()
			? "SELECT id, status FROM {$wpdb->prefix}wc_orders WHERE type = 'shop_order' AND id IN ({$list})"
			: "SELECT ID AS id, post_status AS status FROM {$wpdb->posts} WHERE post_type = 'shop_order' AND ID IN ({$list})";
		$found = $wpdb->get_results( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- integer IDs only.
		$out = array();
		foreach ( (array) $found as $item ) {
			$out[ (int) $item->id ] = preg_replace( '/^wc-/', '', (string) $item->status );
		}
		return $out;
	}

	/**
	 * Проверява на порции поръчките, свързани с колички (за изтрити преди обновяването или директно от базата).
	 * Помни докъде е стигнала и продължава при следващото пускане.
	 */
	public static function sync_orders( $limit = 300 ) {
		global $wpdb;
		$t      = SI_Install::tables();
		$cursor = (int) get_option( 'si_order_sync_cursor', 0 );
		$rows   = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, order_id, status FROM {$t['carts']} WHERE order_id > 0 AND status IN ('converted','recovered','void') AND id > %d ORDER BY id ASC LIMIT %d",
			$cursor,
			$limit
		) );
		if ( ! $rows ) {
			update_option( 'si_order_sync_cursor', 0, false ); // следващия път – отначало
			return 0;
		}
		$statuses = self::stored_statuses( $rows );
		foreach ( $rows as $r ) {
			$id = (int) $r->order_id;
			if ( isset( $statuses[ $id ] ) && '' !== $statuses[ $id ] &&
				( 'void' === $r->status ) === in_array( $statuses[ $id ], self::DEAD_STATUSES, true ) ) {
				continue;
			}
			$order = wc_get_order( (int) $r->order_id );
			$dead  = ! $order || in_array( $order->get_status(), self::DEAD_STATUSES, true );
			if ( $dead && in_array( $r->status, array( 'converted', 'recovered' ), true ) ) {
				self::void_order( (int) $r->order_id );
			} elseif ( ! $dead && 'void' === $r->status ) {
				self::restore_order( (int) $r->order_id );
			}
		}
		update_option( 'si_order_sync_cursor', (int) end( $rows )->id, false );
		return count( $rows );
	}

	/* ---------- Линкове от имейлите ---------- */

	public static function handle_links() {
		if ( ! empty( $_GET['si_recover'] ) ) {
			self::recover( SI_Tracker::clean_id( wp_unslash( $_GET['si_recover'] ) ) );
		}
		if ( ! empty( $_GET['si_unsub'] ) ) {
			self::unsubscribe( SI_Tracker::clean_id( wp_unslash( $_GET['si_unsub'] ) ) );
		}
	}

	private static function get_by_token( $token ) {
		if ( ! $token ) {
			return null;
		}
		global $wpdb;
		$t = SI_Install::tables();
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t['carts']} WHERE token = %s", $token ) );
	}

	private static function recover( $token ) {
		global $wpdb;
		$row = self::get_by_token( $token );

		if ( ! $row || in_array( $row->status, array( 'converted', 'recovered', 'closed' ), true ) || ! WC()->cart ) {
			wp_safe_redirect( wc_get_cart_url() );
			exit;
		}

		if ( WC()->session && ! WC()->session->has_session() ) {
			WC()->session->set_customer_session_cookie( true );
		}
		// Свързваме това устройство със същата количка.
		SI_Tracker::set_cookie( 'si_vid', $row->visitor_id, 2 * YEAR_IN_SECONDS );
		self::$dirty = true;

		WC()->cart->empty_cart();
		$items = json_decode( (string) $row->items, true );
		foreach ( is_array( $items ) ? $items : array() as $it ) {
			$pid     = (int) $it['product_id'];
			$vid     = (int) $it['variation_id'];
			$product = wc_get_product( $vid ? $vid : $pid );
			if ( ! $product || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
				continue;
			}
			WC()->cart->add_to_cart( $pid, max( 1, (int) $it['qty'] ), $vid, (array) $it['variation'] );
		}

		if ( $row->coupon_code && ! WC()->cart->has_discount( $row->coupon_code ) ) {
			WC()->cart->apply_coupon( $row->coupon_code );
		}

		if ( $row->email && WC()->customer ) {
			WC()->customer->set_billing_email( $row->email );
			if ( $row->first_name ) {
				WC()->customer->set_billing_first_name( $row->first_name );
			}
			WC()->customer->save();
		}

		$wpdb->update( SI_Install::tables()['carts'], array( 'clicked_at' => current_time( 'mysql', true ) ), array( 'id' => $row->id ) );

		wc_add_notice( __( 'We restored your cart. You can complete your order.', 'store-insights' ), 'success' );
		wp_safe_redirect( 'cart' === SI_Settings::get( 'restore_to' ) ? wc_get_cart_url() : wc_get_checkout_url() );
		exit;
	}

	private static function unsubscribe( $token ) {
		global $wpdb;
		$row = self::get_by_token( $token );
		if ( $row && $row->email ) {
			$wpdb->update( SI_Install::tables()['carts'], array( 'unsubscribed' => 1 ), array( 'email' => $row->email ) );
			$list   = (array) get_option( 'si_unsubscribed', array() );
			$list[] = md5( strtolower( $row->email ) );
			update_option( 'si_unsubscribed', array_values( array_unique( $list ) ), false );
		}
		wc_add_notice( __( 'You will not receive any more reminders about your cart.', 'store-insights' ), 'success' );
		wp_safe_redirect( wc_get_page_permalink( 'shop' ) );
		exit;
	}
}
