<?php
defined( 'ABSPATH' ) || exit;

/**
 * REST endpoints for the screens of the mobile app: live, orders, order, carts, cart, stock, product, visitor.
 * All require manage_woocommerce; changes (order status, stock) use the REST nonce sent by the app.
 */
class SI_App_API {

	const NS = 'izot-insights/v1';

	public static function routes() {
		$can = function () {
			return current_user_can( 'manage_woocommerce' );
		};
		$get = function ( $path, $cb, $args = array() ) use ( $can ) {
			register_rest_route( self::NS, $path, array( 'methods' => 'GET', 'callback' => array( __CLASS__, $cb ), 'permission_callback' => $can, 'args' => $args ) );
		};
		$get( '/app/live', 'live' );
		register_rest_route( self::NS, '/app/product-groups', array(
			'methods' => 'GET, POST', 'callback' => array( __CLASS__, 'traffic_groups' ), 'permission_callback' => $can,
			'args' => array( 'name' => array( 'type' => 'string' ), 'ids' => array( 'type' => 'string' ), 'op' => array( 'type' => 'string' ) ),
		) );
		$get( '/app/product-traffic', 'product_traffic', array(
			'mode' => array( 'enum' => array( 'search', 'resolve', 'options' ) ),
			'category' => array( 'type' => 'string' ),
			'brand' => array( 'type' => 'string' ),
			'q' => array( 'type' => 'string', 'maxLength' => 150 ),
			'ids' => array( 'type' => 'string', 'maxLength' => 500 ),
			'from' => array( 'type' => 'string', 'pattern' => '^[0-9]{4}-[0-9]{2}-[0-9]{2}$' ),
			'to' => array( 'type' => 'string', 'pattern' => '^[0-9]{4}-[0-9]{2}-[0-9]{2}$' ),
		) );
		$get( '/app/push', 'push_state' );
		foreach ( array( 'subscribe', 'unsubscribe', 'prefs', 'test' ) as $act ) {
			register_rest_route( self::NS, '/app/push/' . $act, array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'push_' . $act ), 'permission_callback' => $can ) );
		}
		$get( '/app/countries', 'countries' );
		register_rest_route( self::NS, '/app/countries', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'set_countries' ), 'permission_callback' => $can ) );
		$get( '/app/orders', 'orders', array( 'status' => array( 'default' => 'any' ), 'page' => array( 'default' => 1 ) ) );
		$get( '/app/order/(?P<id>\d+)', 'order' );
		$get( '/app/carts', 'carts', array( 'status' => array( 'default' => 'abandoned' ), 'page' => array( 'default' => 1 ) ) );
		$get( '/app/cart/(?P<id>\d+)', 'cart' );
		$get( '/app/stock', 'stock' );
		$get( '/app/product/(?P<id>\d+)', 'product' );
		$get( '/app/visitor/(?P<vid>[a-zA-Z0-9]{8,64})', 'visitor' );
		register_rest_route( self::NS, '/app/order/(?P<id>\d+)/status', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'order_status' ), 'permission_callback' => function () {
			return current_user_can( 'edit_shop_orders' );
		} ) );
		register_rest_route( self::NS, '/app/stock/(?P<id>\d+)', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'set_stock' ), 'permission_callback' => function () {
			return current_user_can( 'edit_products' );
		} ) );
		SI_App_Reports::routes();
	}

	private static function money( $v, $currency = '' ) {
		return html_entity_decode( wp_strip_all_tags( wc_price( $v, $currency ? array( 'currency' => $currency ) : array() ) ), ENT_QUOTES, 'UTF-8' );
	}

	private static function ts( $mysql_gmt ) {
		return $mysql_gmt ? strtotime( $mysql_gmt . ' UTC' ) : 0;
	}

	private static function ago( $ts ) {
		return $ts ? human_time_diff( (int) $ts ) : '';
	}

	/** Flag as a real emoji (the admin version is an HTML entity). */
	private static function flag( $cc ) {
		return $cc ? html_entity_decode( SI_Geo::flag( $cc ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '';
	}

	private static function img( $id, $size = 'thumbnail' ) {
		return $id ? (string) wp_get_attachment_image_url( (int) $id, $size ) : '';
	}

	private static function source( $source, $medium ) {
		if ( 'ai' === $medium ) {
			return SI_AI::assistant_name( $source );
		}
		$s = '(direct)' === $source ? __( 'Direct', 'store-insights' ) : $source;
		return '(none)' === $medium || '' === (string) $medium ? $s : $s . ' · ' . SI_Admin::medium_label( $medium );
	}

	/* ---------- Notifications ---------- */

	public static function push_state() {
		list( , $pub ) = SI_Push::keys();
		$uid = get_current_user_id();
		return rest_ensure_response( array( 'key' => $pub, 'prefs' => SI_Push::prefs( $uid ), 'devices' => count( SI_Push::devices( $uid ) ), 'currency' => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ) ) );
	}

	public static function push_subscribe( WP_REST_Request $req ) {
		$token = SI_Push::subscribe( get_current_user_id(), esc_url_raw( (string) $req->get_param( 'endpoint' ) ), sanitize_text_field( (string) $req->get_param( 'ua' ) ) );
		return $token ? rest_ensure_response( array( 'token' => $token ) ) : new WP_Error( 'bad_request', __( 'This browser’s notification address was not accepted.', 'store-insights' ), array( 'status' => 400 ) );
	}

	public static function push_unsubscribe( WP_REST_Request $req ) {
		SI_Push::unsubscribe( get_current_user_id(), esc_url_raw( (string) $req->get_param( 'endpoint' ) ) );
		return self::push_state();
	}

	public static function push_prefs( WP_REST_Request $req ) {
		$in  = (array) $req->get_param( 'prefs' );
		$out = array();
		foreach ( array( 'order', 'cart', 'stock', 'alert', 'digest' ) as $k ) {
			$out[ $k ] = empty( $in[ $k ] ) ? 0 : 1;
		}
		$out['ai'] = SI_Push::prefs( get_current_user_id() )['ai']; // not in the app yet – keep it
		$out['cart_min'] = max( 0, (float) ( $in['cart_min'] ?? 50 ) );
		update_user_meta( get_current_user_id(), 'si_push_prefs', $out );
		return self::push_state();
	}

	public static function push_test() {
		$n = SI_Push::notify_user( get_current_user_id(), __( '✅ Notifications work', 'store-insights' ), __( 'This is how new orders will arrive.', 'store-insights' ), SI_App::url() );
		SI_Push::flush();
		return rest_ensure_response( array( 'devices' => $n ) );
	}

	/* ---------- Countries ---------- */

	public static function countries() {
		return rest_ensure_response( array( 'list' => SI_App::countries(), 'cc' => SI_App::cc_info() ) );
	}

	/** Saves the choice – the same one the admin uses, so phone and computer show the same countries. */
	public static function set_countries( WP_REST_Request $req ) {
		$codes = array();
		foreach ( (array) $req->get_param( 'codes' ) as $c ) {
			$c = strtoupper( sanitize_text_field( (string) $c ) );
			if ( '--' === $c || preg_match( '/^[A-Z]{2}$/', $c ) ) {
				$codes[] = $c;
			}
		}
		update_user_meta( get_current_user_id(), 'si_cc_filter', array_values( array_unique( $codes ) ) );
		return self::countries();
	}

	/* ---------- Live ---------- */

	public static function live() {
		global $wpdb;
		$t    = SI_Install::tables();
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT visitor_id, country, city, current_title, current_path, source, medium, device, browser, pageviews, started_at, last_activity, is_returning FROM {$t['sessions']} WHERE last_activity >= %s" . SI_App::cc_sql() . " ORDER BY last_activity DESC LIMIT 60", gmdate( 'Y-m-d H:i:s', time() - 5 * MINUTE_IN_SECONDS ) ) );
		$vids = array_unique( wp_list_pluck( $rows, 'visitor_id' ) );
		$cart = array();
		if ( $vids ) {
			$ph = implode( ',', array_fill( 0, count( $vids ), '%s' ) );
			foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT visitor_id, item_count, cart_total, id FROM {$t['carts']} WHERE status = 'active' AND visitor_id IN ($ph)", $vids ) ) as $c ) { // phpcs:ignore
				$cart[ $c->visitor_id ] = $c;
			}
		}
		$out = array();
		foreach ( $rows as $r ) {
			$c     = $cart[ $r->visitor_id ] ?? null;
			$out[] = array(
				'vid'      => $r->visitor_id,
				'country'  => $r->country,
				'place'    => trim( implode( ', ', array_filter( array( $r->city, SI_Geo::country_name( $r->country ) ) ) ) ),
				'flag'     => self::flag( $r->country ),
				'page'     => $r->current_title ? $r->current_title : $r->current_path,
				'path'     => $r->current_path,
				'source'   => self::source( $r->source, $r->medium ),
				'device'   => SI_Admin::device_label( $r->device ) . ( $r->browser ? ' · ' . $r->browser : '' ),
				'pages'    => (int) $r->pageviews,
				'for'      => human_time_diff( self::ts( $r->started_at ), self::ts( $r->last_activity ) + 1 ),
				'seen'     => self::ago( self::ts( $r->last_activity ) ),
				'returning'=> (bool) $r->is_returning,
				'cart'     => $c ? array( 'items' => (int) $c->item_count, 'value' => self::money( $c->cart_total ) ) : null,
			);
		}
		return rest_ensure_response( array( 'online' => count( $vids ), 'list' => $out, 'generated' => wp_date( 'H:i:s' ), 'cc' => SI_App::cc_info() ) );
	}

	/* ---------- Orders ---------- */

	private static function order_row( WC_Order $o ) {
		return array(
			'id'     => $o->get_id(),
			'number' => $o->get_order_number(),
			'name'   => trim( $o->get_billing_first_name() . ' ' . $o->get_billing_last_name() ),
			'total'  => self::money( $o->get_total(), $o->get_currency() ),
			'status' => $o->get_status(),
			'label'  => wc_get_order_status_name( $o->get_status() ),
			'ago'    => $o->get_date_created() ? self::ago( $o->get_date_created()->getTimestamp() ) : '',
			'items'  => (int) $o->get_item_count(),
			'pay'    => $o->get_payment_method_title(),
		);
	}

	public static function orders( WP_REST_Request $req ) {
		$st     = sanitize_key( $req->get_param( 'status' ) );
		$valid  = array_map( function ( $k ) {
			return substr( $k, 3 );
		}, array_keys( wc_get_order_statuses() ) );
		$status = in_array( $st, $valid, true ) ? array( $st ) : array_diff( $valid, array( 'checkout-draft', 'trash' ) );
		$page   = max( 1, absint( $req->get_param( 'page' ) ) );
		$orders = SI_App::orders( array( 'type' => 'shop_order', 'status' => $status, 'limit' => 25, 'paged' => $page, 'orderby' => 'date', 'order' => 'DESC' ) );
		return rest_ensure_response( array( 'list' => array_map( array( __CLASS__, 'order_row' ), $orders ), 'more' => count( $orders ) === 25, 'cc' => SI_App::cc_info() ) );
	}

	public static function order( WP_REST_Request $req ) {
		global $wpdb;
		$o = wc_get_order( absint( $req['id'] ) );
		if ( ! $o || 'shop_order' !== $o->get_type() ) {
			return new WP_Error( 'not_found', __( 'Not found.', 'store-insights' ), array( 'status' => 404 ) );
		}
		$items = array();
		foreach ( $o->get_items() as $item ) {
			$p       = $item->get_product();
			$items[] = array(
				'name'  => $item->get_name(),
				'qty'   => (int) $item->get_quantity(),
				'total' => self::money( (float) $item->get_total() + (float) $item->get_total_tax(), $o->get_currency() ),
				'sku'   => $p ? $p->get_sku() : '',
				'img'   => $p ? self::img( $p->get_image_id() ? $p->get_image_id() : ( $p->get_parent_id() ? wc_get_product( $p->get_parent_id() )->get_image_id() : 0 ) ) : '',
				'pid'   => $p ? ( $p->get_parent_id() ? $p->get_parent_id() : $p->get_id() ) : 0,
			);
		}
		$t   = SI_Install::tables();
		$src = $wpdb->get_row( $wpdb->prepare( "SELECT source, medium, visitor_id FROM {$t['carts']} WHERE order_id = %d ORDER BY id DESC LIMIT 1", $o->get_id() ) );
		$statuses = array();
		foreach ( array( 'processing', 'completed', 'on-hold', 'cancelled' ) as $s ) {
			if ( $s !== $o->get_status() ) {
				$statuses[] = array( 'key' => $s, 'label' => wc_get_order_status_name( $s ) );
			}
		}
		return rest_ensure_response( self::order_row( $o ) + array(
			'date'      => $o->get_date_created() ? wp_date( 'j M Y, H:i', $o->get_date_created()->getTimestamp() ) : '',
			'phone'     => $o->get_billing_phone(),
			'email'     => $o->get_billing_email(),
			'billing'   => wp_strip_all_tags( str_replace( '<br/>', "\n", $o->get_formatted_billing_address() ) ),
			'shipping'  => wp_strip_all_tags( str_replace( '<br/>', "\n", $o->get_formatted_shipping_address() ) ),
			'ship_method' => $o->get_shipping_method(),
			'note'      => $o->get_customer_note(),
			'lines'     => $items,
			'subtotal'  => self::money( (float) $o->get_subtotal() + (float) $o->get_cart_tax(), $o->get_currency() ),
			'shipping_total' => self::money( (float) $o->get_shipping_total() + (float) $o->get_shipping_tax(), $o->get_currency() ),
			'discount'  => (float) $o->get_discount_total() > 0 ? '−' . self::money( (float) $o->get_discount_total() + (float) $o->get_discount_tax(), $o->get_currency() ) : '',
			'coupons'   => implode( ', ', $o->get_coupon_codes() ),
			'source'    => $src ? self::source( $src->source, $src->medium ) : '',
			'vid'       => $src ? $src->visitor_id : '',
			'statuses'  => $statuses,
			'admin'     => $o->get_edit_order_url(),
		) );
	}

	public static function order_status( WP_REST_Request $req ) {
		$o  = wc_get_order( absint( $req['id'] ) );
		$st = sanitize_key( (string) $req->get_param( 'status' ) );
		if ( ! $o || ! in_array( 'wc-' . $st, array_keys( wc_get_order_statuses() ), true ) ) {
			return new WP_Error( 'bad_request', __( 'Not found.', 'store-insights' ), array( 'status' => 400 ) );
		}
		$o->update_status( $st, __( 'Status changed from the IZOT Insights mobile app.', 'store-insights' ), true );
		return self::order( $req );
	}

	/* ---------- Carts ---------- */

	private static function cart_row( $c ) {
		$its   = json_decode( (string) $c->items, true );
		$names = is_array( $its ) ? array_slice( array_filter( wp_list_pluck( $its, 'name' ) ), 0, 2 ) : array();
		$when  = self::ts( $c->abandoned_at ? $c->abandoned_at : $c->updated_at );
		return array(
			'id'      => (int) $c->id,
			'name'    => $c->first_name,
			'email'   => $c->email,
			'phone'   => $c->phone ?? '',
			'value'   => self::money( 'recovered' === $c->status && $c->order_total > 0 ? $c->order_total : $c->cart_total ),
			'items'   => implode( ', ', $names ) . ( is_array( $its ) && count( $its ) > 2 ? ' +' . ( count( $its ) - 2 ) : '' ),
			'status'  => $c->status,
			'ago'     => self::ago( $when ),
			'emails'  => (int) $c->emails_sent,
			'flag'    => self::flag( $c->country ),
		);
	}

	public static function carts( WP_REST_Request $req ) {
		global $wpdb;
		$t      = SI_Install::tables();
		$st     = sanitize_key( $req->get_param( 'status' ) );
		$map    = array( 'abandoned' => "status = 'abandoned'", 'recovered' => "status = 'recovered'", 'lost' => "status = 'lost'", 'all' => "status IN ('abandoned','recovered','lost','converted')" );
		$where  = $map[ $st ] ?? $map['abandoned'];
		$page   = max( 1, absint( $req->get_param( 'page' ) ) );
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t['carts']} WHERE $where" . SI_App::cc_sql() . " ORDER BY COALESCE(abandoned_at, updated_at) DESC LIMIT 25 OFFSET %d", ( $page - 1 ) * 25 ) ); // phpcs:ignore
		return rest_ensure_response( array( 'list' => array_map( array( __CLASS__, 'cart_row' ), $rows ), 'more' => count( $rows ) === 25, 'cc' => SI_App::cc_info() ) );
	}

	/** Pages a visitor opened between two moments (for the journey). */
	private static function pages( $vid, $from, $to, $limit = 60 ) {
		global $wpdb;
		$t   = SI_Install::tables();
		$out = array();
		foreach ( $wpdb->get_results( $wpdb->prepare(
			"SELECT path, title, page_type, search, created_at FROM {$t['pageviews']} WHERE visitor_id = %s AND created_at BETWEEN %s AND %s ORDER BY created_at ASC, id ASC LIMIT %d",
			$vid, gmdate( 'Y-m-d H:i:s', $from ), gmdate( 'Y-m-d H:i:s', $to ), $limit
		) ) as $p ) {
			$out[] = array( 'time' => wp_date( 'H:i', self::ts( $p->created_at ) ), 'title' => $p->title ? $p->title : $p->path, 'path' => $p->path, 'type' => $p->page_type, 'search' => $p->search, 'ts' => self::ts( $p->created_at ) );
		}
		return $out;
	}

	public static function cart( WP_REST_Request $req ) {
		global $wpdb;
		$t = SI_Install::tables();
		$c = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t['carts']} WHERE id = %d", absint( $req['id'] ) ) );
		if ( ! $c ) {
			return new WP_Error( 'not_found', __( 'Not found.', 'store-insights' ), array( 'status' => 404 ) );
		}
		$lines = array();
		foreach ( (array) json_decode( (string) $c->items, true ) as $it ) {
			$p       = wc_get_product( (int) ( $it['variation_id'] ?? 0 ) ? (int) $it['variation_id'] : (int) ( $it['product_id'] ?? 0 ) );
			$lines[] = array(
				'name'  => (string) ( $it['name'] ?? '' ),
				'qty'   => (int) ( $it['qty'] ?? 1 ),
				'total' => self::money( (float) ( $it['price'] ?? 0 ) * (int) ( $it['qty'] ?? 1 ) ),
				'img'   => $p ? self::img( $p->get_image_id() ? $p->get_image_id() : ( $p->get_parent_id() && wc_get_product( $p->get_parent_id() ) ? wc_get_product( $p->get_parent_id() )->get_image_id() : 0 ) ) : '',
				'pid'   => $p ? ( $p->get_parent_id() ? $p->get_parent_id() : $p->get_id() ) : 0,
			);
		}
		$end   = self::ts( $c->abandoned_at ? $c->abandoned_at : $c->updated_at ) + 30 * MINUTE_IN_SECONDS;
		$steps = self::pages( $c->visitor_id, self::ts( $c->created_at ) - 6 * HOUR_IN_SECONDS, $end );
		$added = self::ts( $c->created_at );
		$journey = array();
		$done    = false;
		foreach ( $steps as $s ) {
			if ( ! $done && $s['ts'] > $added ) {
				$journey[] = array( 'time' => wp_date( 'H:i', $added ), 'event' => 'cart' );
				$done      = true;
			}
			$journey[] = $s;
		}
		if ( ! $done ) {
			$journey[] = array( 'time' => wp_date( 'H:i', $added ), 'event' => 'cart' );
		}
		$labels = array( 'abandoned' => _x( 'Abandoned', 'cart status', 'store-insights' ), 'recovered' => _x( 'Recovered', 'one cart', 'store-insights' ), 'lost' => _x( 'Lost', 'one cart', 'store-insights' ), 'converted' => _x( 'Ordered', 'cart status', 'store-insights' ), 'active' => _x( 'Active', 'one cart', 'store-insights' ) );
		return rest_ensure_response( self::cart_row( $c ) + array(
			'label'   => $labels[ $c->status ] ?? $c->status,
			'lines'   => $lines,
			'source'  => self::source( $c->source, $c->medium ),
			'place'   => trim( implode( ', ', array_filter( array( $c->city, SI_Geo::country_name( $c->country ) ) ) ) ),
			'coupon'  => strtoupper( (string) $c->coupon_code ),
			'date'    => wp_date( 'j M Y, H:i', self::ts( $c->created_at ) ),
			'journey' => $journey,
			'vid'     => $c->visitor_id,
			'order'   => (int) $c->order_id,
		) );
	}

	/** Private, site-specific groups. Store IDs only, never prices or customer data. */
	public static function traffic_groups( WP_REST_Request $req ) {
		$groups = (array) get_user_option( 'si_traffic_groups' );
		$groups = array_filter( $groups, 'is_array' );
		if ( 'POST' === $req->get_method() ) {
			$name = sanitize_text_field( (string) $req->get_param( 'name' ) );
			$ids = array_values( array_filter( wp_parse_id_list( (string) $req->get_param( 'ids' ) ) ) );
			$key = md5( $name );
			if ( '' === $name || strlen( $name ) > 180 || count( $ids ) > 25 ) {
				return new WP_Error( 'invalid_group', 'Invalid group', array( 'status' => 400 ) );
			}
			$before = $groups;
			if ( 'delete' === $req->get_param( 'op' ) ) {
				unset( $groups[ $key ] );
			} elseif ( $ids && ( isset( $groups[ $key ] ) || count( $groups ) < 50 ) ) {
				$groups[ $key ] = array( 'name' => $name, 'ids' => $ids );
			} else {
				return new WP_Error( 'group_limit', 'Choose 1–25 products, up to 50 groups.', array( 'status' => 400 ) );
			}
			if ( $before !== $groups && ! update_user_option( get_current_user_id(), 'si_traffic_groups', $groups ) ) {
				return new WP_Error( 'save_failed', 'Could not save group', array( 'status' => 500 ) );
			}
		}
		return array_values( $groups );
	}

	private static function traffic_taxonomies() {
		$taxes = array( 'product_cat', 'product_brand', 'pwb-brand', 'yith_product_brand', 'pa_brand', 'pa_marka', 'pa_manufacturer', 'pa_proizvoditel' );
		return array_filter( $taxes, 'taxonomy_exists' );
	}

	private static function traffic_options() {
		$options = array( 'categories' => array(), 'brands' => array() );
		foreach ( self::traffic_taxonomies() as $tax ) {
			$terms = get_terms( array( 'taxonomy' => $tax, 'hide_empty' => true ) );
			if ( is_wp_error( $terms ) ) {
				continue;
			}
			foreach ( $terms as $term ) {
				$options[ 'product_cat' === $tax ? 'categories' : 'brands' ][] = array(
					'value' => $tax . ':' . $term->term_id, 'label' => $term->name,
				);
			}
		}
		return $options;
	}

	/** Up to 31 equal calendar intervals, calculated in the shop timezone (including DST). */
	private static function traffic_buckets( $bounds ) {
		$length = $bounds[0]->diff( $bounds[1] )->days + 1;
		$step = (int) ceil( $length / 31 );
		$labels = array();
		$sql = '';
		for ( $i = 0; $i < $length; $i += $step ) {
			$start = $bounds[0]->modify( "+$i days" );
			if ( $i ) {
				$sql .= " WHEN @date < '" . gmdate( 'Y-m-d H:i:s', $start->getTimestamp() ) . "' THEN " . ( count( $labels ) - 1 );
			}
			$labels[] = $start->format( 'Y-m-d' );
		}
		return array( $labels, $sql ? 'CASE' . $sql . ' ELSE ' . ( count( $labels ) - 1 ) . ' END' : '0' );
	}

	/** Search returns parent products because the tracker records product pages. */
	public static function product_traffic( WP_REST_Request $req ) {
		global $wpdb;
		$mode = $req->get_param( 'mode' );
		if ( 'options' === $mode ) {
			return self::traffic_options();
		}
		$term = trim( (string) $req->get_param( 'q' ) );
		$search = '' !== $term || 'search' === $mode;
		if ( $search ) {
			$tax_query = array();
			foreach ( array( 'category', 'brand' ) as $filter ) {
				$raw = (string) $req->get_param( $filter );
				if ( '' === $raw ) {
					continue;
				}
				$parts = explode( ':', $raw );
				if ( 2 !== count( $parts ) || ! in_array( $parts[0], self::traffic_taxonomies(), true ) || ! absint( $parts[1] ) ) {
					return new WP_Error( 'invalid_filter', 'Invalid filter', array( 'status' => 400 ) );
				}
				$tax_query[] = array( 'taxonomy' => $parts[0], 'terms' => array( absint( $parts[1] ) ) );
			}
			$ids = array();
			if ( '' !== $term ) {
				$found = WC_Data_Store::load( 'product' )->search_products( $term, '', true, false, $tax_query ? 250 : 25 );
				foreach ( $found as $id ) {
					$parent = 'product_variation' === get_post_type( $id ) ? wp_get_post_parent_id( $id ) : $id;
					$ids[ $parent ] = $parent;
				}
				if ( ! $ids ) {
					return array();
				}
			}
			if ( $tax_query ) {
				$query = array( 'post_type' => 'product', 'post_status' => 'publish', 'fields' => 'ids', 'numberposts' => 25,
					'orderby' => 'title', 'order' => 'ASC', 'tax_query' => $tax_query );
				if ( $ids ) {
					$query['post__in'] = array_values( $ids );
				}
				$ids = get_posts( $query );
			}
		} else {
			$ids = wp_parse_id_list( (string) $req->get_param( 'ids' ) );
		}
		if ( ! $ids || count( $ids ) > 25 ) {
			return array();
		}
		$products = array();
		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );
			if ( $product && $product->is_type( 'variation' ) ) {
				$product = wc_get_product( $product->get_parent_id() );
			}
			if ( ! $product || 'trash' === $product->get_status() || ( 'publish' !== $product->get_status() && ! current_user_can( 'read_post', $product->get_id() ) ) ) {
				continue;
			}
			$id = $product->get_id();
			$products[ $id ] = array( 'id' => $id, 'name' => $product->get_name(), 'sku' => $product->get_sku(), 'views' => 0, 'entries' => 0, 'adds' => 0, 'orders' => 0 );
		}
		if ( $search || 'resolve' === $mode || ! $products ) {
			return array_values( $products );
		}
		$bounds = array();
		foreach ( array( 'from', 'to' ) as $key ) {
			$value = (string) $req->get_param( $key );
			$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $value, wp_timezone() );
			if ( ! $date || $date->format( 'Y-m-d' ) !== $value ) {
				return new WP_Error( 'invalid_date', 'Invalid date', array( 'status' => 400 ) );
			}
			$bounds[] = $date;
		}
		if ( $bounds[0] > $bounds[1] ) {
			return new WP_Error( 'invalid_period', 'Invalid period', array( 'status' => 400 ) );
		}
		$t = SI_Install::tables();
		$in = implode( ',', array_fill( 0, count( $products ), '%d' ) );
		$args = array_merge( array_keys( $products ), array(
			gmdate( 'Y-m-d H:i:s', $bounds[0]->getTimestamp() ),
			gmdate( 'Y-m-d H:i:s', $bounds[1]->modify( '+1 day' )->getTimestamp() ),
		) );
		list( $labels, $bucket ) = self::traffic_buckets( $bounds );
		$currency = get_woocommerce_currency();
		$empty = array_fill_keys( $labels, array( 'views' => 0, 'entries' => 0, 'adds' => 0, 'orders' => 0, 'revenue' => 0 ) );
		foreach ( $products as &$product ) {
			$product += array( 'currency' => $currency, 'series' => $empty, 'revenue' => 0.0, 'buyers' => 0, 'adders' => 0 );
		}
		unset( $product );
		$view_bin = str_replace( '@date', 'p.created_at', $bucket );
		$event_bin = str_replace( '@date', 'e.created_at', $bucket );
		// Check the first hit across the entire session, even outside the selected period.
		$sql = "SELECT p.object_id, $view_bin AS bucket_no, COUNT(*) AS views,
			SUM(CASE WHEN s.medium='organic' AND s.landing_page=p.path
				AND p.id=(SELECT MIN(first_hit.id) FROM {$t['pageviews']} first_hit WHERE first_hit.session_id=p.session_id)
				THEN 1 ELSE 0 END) AS entries
			FROM {$t['pageviews']} p LEFT JOIN {$t['sessions']} s ON s.session_id=p.session_id
			WHERE p.page_type='product' AND p.object_id IN ($in) AND p.created_at >= %s AND p.created_at < %s"
			. SI_App::cc_sql( 's.country' ) . ' GROUP BY p.object_id, bucket_no';
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ) );
		if ( $wpdb->last_error ) {
			return new WP_Error( 'traffic_failed', 'Report unavailable', array( 'status' => 500 ) );
		}
		foreach ( $rows as $row ) {
			$products[ $row->object_id ]['views'] += (int) $row->views;
			$products[ $row->object_id ]['series'][ $labels[ $row->bucket_no ] ]['views'] = (int) $row->views;
			$products[ $row->object_id ]['entries'] += (int) $row->entries;
			$products[ $row->object_id ]['series'][ $labels[ $row->bucket_no ] ]['entries'] = (int) $row->entries;
		}
		// One cart event per action, regardless of quantity. Keep events without a session when unfiltered.
		$country = SI_App::cc_sql( 's.country' );
		$event_join = $join = $country ? " JOIN {$t['sessions']} s ON s.session_id=e.session_id" : '';
		$adds = $wpdb->get_results( $wpdb->prepare(
			"SELECT e.object_id, $event_bin AS bucket_no, COUNT(*) AS adds FROM {$t['events']} e $join
			 WHERE e.type='cart' AND e.object_id IN ($in) AND e.created_at >= %s AND e.created_at < %s $country
			 GROUP BY e.object_id, bucket_no", $args
		) );
		if ( $wpdb->last_error ) {
			return new WP_Error( 'traffic_failed', 'Report unavailable', array( 'status' => 500 ) );
		}
		foreach ( $adds as $row ) {
			$products[ $row->object_id ]['adds'] += (int) $row->adds;
			$products[ $row->object_id ]['series'][ $labels[ $row->bucket_no ] ]['adds'] = (int) $row->adds;
		}

		// Both order stores use _product_id for the parent, including variation line items.
		$p = $wpdb->prefix;
		$status = array_map( static function ( $s ) { return 'wc-' . $s; }, SI_Sales::statuses() );
		$marks = implode( ',', array_fill( 0, count( $status ), '%s' ) );
		$join = '';
		if ( SI_Sales::hpos() ) {
			$orders = "{$p}wc_orders o";
			$where = "o.type='shop_order' AND o.date_created_gmt >= %s AND o.date_created_gmt < %s AND o.status IN ($marks)";
			if ( $country ) {
				$join = " LEFT JOIN {$p}wc_order_addresses a ON a.order_id=o.id AND a.address_type='billing'";
				$where .= SI_App::cc_sql( "COALESCE(a.country,'')" );
			}
		} else {
			$orders = "{$p}posts o";
			$where = "o.post_type='shop_order' AND o.post_date_gmt >= %s AND o.post_date_gmt < %s AND o.post_status IN ($marks)";
			if ( $country ) {
				$join = " LEFT JOIN {$p}postmeta a ON a.post_id=o.ID AND a.meta_key='_billing_country'";
				$where .= SI_App::cc_sql( "COALESCE(a.meta_value,'')" );
			}
		}
		$date_col = SI_Sales::hpos() ? 'o.date_created_gmt' : 'o.post_date_gmt';
		$currency_col = SI_Sales::hpos() ? 'o.currency' : 'cur.meta_value';
		$currency_join = SI_Sales::hpos() ? '' : " LEFT JOIN {$p}postmeta cur ON cur.post_id=o.ID AND cur.meta_key='_order_currency'";
		$order_bin = str_replace( '@date', $date_col, $bucket );
		$items = "FROM $orders JOIN {$p}woocommerce_order_items i ON i.order_id=o.id AND i.order_item_type='line_item'
			 JOIN {$p}woocommerce_order_itemmeta m ON m.order_item_id=i.order_item_id AND m.meta_key='_product_id'
			 $join";
		$order_args = array_merge( $args, $status );
		$counts = $wpdb->get_results( $wpdb->prepare(
			"SELECT m.meta_value AS product_id, $order_bin AS bucket_no, COUNT(DISTINCT i.order_id) AS order_count,
			 SUM(CASE WHEN $currency_col=%s THEN COALESCE(amount.meta_value,0) ELSE 0 END) AS revenue
			 $items $currency_join
			 LEFT JOIN {$p}woocommerce_order_itemmeta amount ON amount.order_item_id=i.order_item_id AND amount.meta_key='_line_total'
			 WHERE m.meta_value IN ($in) AND $where GROUP BY m.meta_value, bucket_no",
			array_merge( array( $currency ), $order_args )
		) );
		if ( $wpdb->last_error ) {
			return new WP_Error( 'traffic_failed', 'Report unavailable', array( 'status' => 500 ) );
		}
		foreach ( $counts as $row ) {
			$id = (int) $row->product_id;
			$day = $labels[ $row->bucket_no ];
			$products[ $id ]['orders'] += (int) $row->order_count;
			$products[ $id ]['revenue'] += (float) $row->revenue;
			$products[ $id ]['series'][ $day ]['orders'] = (int) $row->order_count;
			$products[ $id ]['series'][ $day ]['revenue'] = (float) $row->revenue;
		}

		// Earliest addition and latest linked purchase handle repeated actions without double counting.
		$funnel = $wpdb->get_results( $wpdb->prepare(
			"SELECT x.object_id, COUNT(*) AS adders,
			 SUM(CASE WHEN y.purchased >= x.added THEN 1 ELSE 0 END) AS buyers
			 FROM (SELECT e.object_id,e.visitor_id,MIN(e.created_at) AS added
			 FROM {$t['events']} e $event_join
			 WHERE e.type='cart' AND e.visitor_id<>'' AND e.object_id IN ($in) AND e.created_at >= %s AND e.created_at < %s $country
			 GROUP BY e.object_id,e.visitor_id) x
			 LEFT JOIN (SELECT m.meta_value AS product_id,c.visitor_id,MAX($date_col) AS purchased
			 $items JOIN {$t['carts']} c ON c.order_id=o.id
			 WHERE m.meta_value IN ($in) AND $where GROUP BY m.meta_value,c.visitor_id) y
			 ON y.product_id=x.object_id AND y.visitor_id=x.visitor_id GROUP BY x.object_id",
			array_merge( $args, $order_args )
		) );
		if ( $wpdb->last_error ) {
			return new WP_Error( 'traffic_failed', 'Report unavailable', array( 'status' => 500 ) );
		}
		foreach ( $funnel as $row ) {
			$products[ $row->object_id ]['adders'] = (int) $row->adders;
			$products[ $row->object_id ]['buyers'] = (int) $row->buyers;
		}
		return array_values( $products );
	}

	public static function stock() {
		$s   = SI_Settings::all();
		$out = array();
		foreach ( SI_Sales::forecast( (int) $s['stock_days'], (int) $s['stock_lead'], (int) $s['stock_cover'] ) as $f ) {
			$p     = $f['product'];
			$out[] = array(
				'id'      => $p->get_parent_id() ? $p->get_parent_id() : $p->get_id(),
				'name'    => wp_strip_all_tags( $p->get_name() ),
				'stock'   => (float) $f['stock'],
				'days'    => $f['stock'] > 0 ? (int) floor( $f['days'] ) : 0,
				'week'    => round( $f['per_day'] * 7, 1 ),
				'status'  => $f['status'],
				'reorder' => (int) $f['reorder'],
				'img'     => self::img( $p->get_image_id() ? $p->get_image_id() : ( $p->get_parent_id() && wc_get_product( $p->get_parent_id() ) ? wc_get_product( $p->get_parent_id() )->get_image_id() : 0 ) ),
			);
		}
		// Out-of-stock products that do not sell (so are not in the forecast) – still worth seeing.
		$known = wp_list_pluck( $out, 'id' );
		foreach ( wc_get_products( array( 'status' => 'publish', 'stock_status' => 'outofstock', 'limit' => 30, 'return' => 'objects' ) ) as $p ) {
			if ( ! in_array( $p->get_id(), $known, true ) ) {
				$out[] = array( 'id' => $p->get_id(), 'name' => wp_strip_all_tags( $p->get_name() ), 'stock' => 0, 'days' => 0, 'week' => 0, 'status' => 'out', 'reorder' => 0, 'img' => self::img( $p->get_image_id() ) );
			}
		}
		return rest_ensure_response( array( 'list' => $out ) );
	}

	private static function stock_item( WC_Product $p, $velocity ) {
		$managed = true === $p->managing_stock() || ( $p->is_type( 'variation' ) && 'parent' !== $p->managing_stock() && $p->get_manage_stock() );
		$per_day = $velocity[ $p->get_id() ] ?? 0;
		$stock   = $p->get_stock_quantity();
		return array(
			'id'      => $p->get_id(),
			'name'    => $p->is_type( 'variation' ) ? wc_get_formatted_variation( $p, true, false, false ) : wp_strip_all_tags( $p->get_name() ),
			'sku'     => $p->get_sku(),
			'price'   => self::money( wc_get_price_to_display( $p ) ),
			'stock'   => null === $stock ? null : (float) $stock,
			'status'  => $p->get_stock_status(),
			'managed' => (bool) $managed,
			'week'    => round( $per_day * 7, 1 ),
			'days'    => $per_day > 0 && $stock > 0 ? (int) floor( $stock / $per_day ) : null,
		);
	}

	public static function product( WP_REST_Request $req ) {
		$p = wc_get_product( absint( $req['id'] ) );
		if ( ! $p || $p->is_type( 'variation' ) ) {
			return new WP_Error( 'not_found', __( 'Not found.', 'store-insights' ), array( 'status' => 404 ) );
		}
		$vel   = SI_Sales::velocity_map( 30 );
		$items = array();
		if ( $p->is_type( 'variable' ) ) {
			foreach ( $p->get_children() as $vid ) {
				$v = wc_get_product( $vid );
				if ( $v ) {
					$items[] = self::stock_item( $v, $vel );
				}
			}
		}
		$sold30 = 0;
		foreach ( $vel as $id => $per_day ) {
			$x = wc_get_product( $id );
			if ( $x && ( $x->get_id() === $p->get_id() || $x->get_parent_id() === $p->get_id() ) ) {
				$sold30 += $per_day * 30;
			}
		}
		return rest_ensure_response( self::stock_item( $p, $vel ) + array(
			'name'      => wp_strip_all_tags( $p->get_name() ),
			'img'       => self::img( $p->get_image_id(), 'medium' ),
			'sold30'    => round( $sold30 ),
			'variable'  => $p->is_type( 'variable' ),
			'variations'=> $items,
			'url'       => $p->get_permalink(),
			'admin'     => get_edit_post_link( $p->get_id(), 'raw' ),
		) );
	}

	/** Sets the stock quantity of a product or a variation (only when its stock is tracked). */
	public static function set_stock( WP_REST_Request $req ) {
		$p   = wc_get_product( absint( $req['id'] ) );
		$qty = $req->get_param( 'qty' );
		if ( ! $p || ! is_numeric( $qty ) || ! $p->get_manage_stock() || 'parent' === $p->managing_stock() ) {
			return new WP_Error( 'bad_request', __( 'The stock of this product is not tracked.', 'store-insights' ), array( 'status' => 400 ) );
		}
		wc_update_product_stock( $p, wc_stock_amount( $qty ), 'set' );
		SI_Cache::flush();
		delete_transient( 'si_velocity_30_' . md5( implode( ',', SI_Sales::excluded() ) . '|' . implode( ',', SI_Sales::statuses() ) ) );
		$req['id'] = $p->get_parent_id() ? $p->get_parent_id() : $p->get_id();
		return self::product( $req );
	}

	/* ---------- Visitor ---------- */

	public static function visitor( WP_REST_Request $req ) {
		global $wpdb;
		$t        = SI_Install::tables();
		$vid      = sanitize_text_field( $req['vid'] );
		$sessions = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t['sessions']} WHERE visitor_id = %s ORDER BY started_at DESC LIMIT 5", $vid ) );
		if ( ! $sessions ) {
			return new WP_Error( 'not_found', __( 'No data for this visitor.', 'store-insights' ), array( 'status' => 404 ) );
		}
		$last = $sessions[0];
		$out  = array();
		foreach ( $sessions as $s ) {
			$out[] = array(
				'date'   => wp_date( 'j M, H:i', self::ts( $s->started_at ) ),
				'source' => self::source( $s->source, $s->medium ),
				'pages'  => self::pages( $vid, self::ts( $s->started_at ) - 1, self::ts( $s->last_activity ) + 1, 40 ),
			);
		}
		$cart = $wpdb->get_row( $wpdb->prepare( "SELECT id FROM {$t['carts']} WHERE visitor_id = %s ORDER BY id DESC LIMIT 1", $vid ) );
		return rest_ensure_response( array(
			'flag'     => self::flag( $last->country ),
			'place'    => trim( implode( ', ', array_filter( array( $last->city, SI_Geo::country_name( $last->country ) ) ) ) ),
			'device'   => SI_Admin::device_label( $last->device ) . ( $last->browser ? ' · ' . $last->browser : '' ) . ( $last->os ? ' · ' . $last->os : '' ),
			'sessions' => $out,
			'cart'     => $cart ? (int) $cart->id : 0,
		) );
	}
}
