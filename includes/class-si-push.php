<?php
defined( 'ABSPATH' ) || exit;

/**
 * Phone and computer notifications (Web Push) for the mobile app.
 *
 * How it works – without sending any shop data through the browser companies:
 *  1. the app subscribes in the browser (Chrome → Google, Safari → Apple push service);
 *  2. on an event a message is queued for every subscribed device of the user, and an EMPTY push
 *     (no payload, signed with this site’s VAPID key) is sent to the push service;
 *  3. the app’s service worker wakes up and fetches its messages directly from this site
 *     with the device’s own secret token, then shows them.
 */
class SI_Push {

	public static function init() {
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_order_status' ), 20, 4 );
		add_action( 'si_carts_abandoned', array( __CLASS__, 'on_abandoned' ) );
		add_action( 'woocommerce_low_stock', array( __CLASS__, 'on_low_stock' ) );
		add_action( 'woocommerce_no_stock', array( __CLASS__, 'on_no_stock' ) );
		// WooCommerce reports low stock only when an order reduces it – also catch manual changes (admin, the app).
		add_action( 'woocommerce_product_set_stock', array( __CLASS__, 'on_set_stock' ) );
		add_action( 'woocommerce_variation_set_stock', array( __CLASS__, 'on_set_stock' ) );
		add_action( 'si_stock_alert_created', array( __CLASS__, 'on_alert' ), 10, 3 );
		add_action( 'shutdown', array( __CLASS__, 'flush' ), 999 ); // last, after WooCommerce has saved the session
		add_action( 'si_push_flush', array( __CLASS__, 'flush' ) );
	}

	/* ---------- Keys (VAPID) ---------- */

	public static function b64u( $bin ) {
		return rtrim( strtr( base64_encode( $bin ), '+/', '-_' ), '=' );
	}

	private static function b64u_dec( $s ) {
		return base64_decode( strtr( $s, '-_', '+/' ) . str_repeat( '=', ( 4 - strlen( $s ) % 4 ) % 4 ) ); // phpcs:ignore
	}

	/** The site’s VAPID key pair (P-256), created once. Returns [private PEM, public key (base64url, 65 bytes)]. */
	public static function keys() {
		$priv = (string) get_option( 'si_vapid_private' );
		$pub  = (string) get_option( 'si_vapid_public' );
		if ( $priv && $pub ) {
			return array( $priv, $pub );
		}
		$key = openssl_pkey_new( array( 'curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC ) );
		if ( ! $key ) {
			return array( '', '' );
		}
		openssl_pkey_export( $key, $priv );
		$d   = openssl_pkey_get_details( $key );
		$pub = self::b64u( "\x04" . str_pad( $d['ec']['x'], 32, "\0", STR_PAD_LEFT ) . str_pad( $d['ec']['y'], 32, "\0", STR_PAD_LEFT ) );
		update_option( 'si_vapid_private', $priv, false );
		update_option( 'si_vapid_public', $pub, false );
		return array( $priv, $pub );
	}

	/** VAPID JWT (ES256) for one push service. */
	public static function jwt( $endpoint ) {
		list( $priv ) = self::keys();
		$p     = wp_parse_url( $endpoint );
		$aud   = $p['scheme'] . '://' . $p['host'] . ( isset( $p['port'] ) ? ':' . $p['port'] : '' );
		$head  = self::b64u( wp_json_encode( array( 'typ' => 'JWT', 'alg' => 'ES256' ) ) );
		$body  = self::b64u( wp_json_encode( array( 'aud' => $aud, 'exp' => time() + 12 * HOUR_IN_SECONDS, 'sub' => 'mailto:' . get_option( 'admin_email' ) ) ) );
		$input = $head . '.' . $body;
		$der   = '';
		if ( ! openssl_sign( $input, $der, $priv, OPENSSL_ALGO_SHA256 ) ) {
			return '';
		}
		return $input . '.' . self::b64u( self::der_to_raw( $der ) );
	}

	/** OpenSSL gives an ECDSA signature in DER; JWT needs r||s (32 + 32 bytes). */
	private static function der_to_raw( $der ) {
		$pos  = 2 + ( ord( $der[1] ) & 0x80 ? ( ord( $der[1] ) & 0x7f ) : 0 );
		$out  = '';
		for ( $i = 0; $i < 2; $i++ ) {
			$len  = ord( $der[ $pos + 1 ] );
			$int  = substr( $der, $pos + 2, $len );
			$out .= str_pad( ltrim( $int, "\0" ), 32, "\0", STR_PAD_LEFT );
			$pos += 2 + $len;
		}
		return $out;
	}

	/* ---------- Preferences ---------- */

	public static function prefs( $user_id ) {
		$p = get_user_meta( $user_id, 'si_push_prefs', true );
		return wp_parse_args( is_array( $p ) ? $p : array(), array( 'order' => 1, 'cart' => 1, 'cart_min' => 50, 'stock' => 1, 'alert' => 1, 'ai' => 1, 'digest' => 1 ) );
	}

	/* ---------- Devices ---------- */

	public static function subscribe( $user_id, $endpoint, $ua ) {
		global $wpdb;
		$t = SI_Install::tables();
		if ( ! wp_http_validate_url( $endpoint ) || 0 !== strpos( $endpoint, 'https://' ) ) {
			return '';
		}
		$hash  = hash( 'sha256', $endpoint );
		$token = (string) $wpdb->get_var( $wpdb->prepare( "SELECT token FROM {$t['push']} WHERE endpoint_hash = %s", $hash ) );
		if ( $token ) {
			$wpdb->update( $t['push'], array( 'user_id' => $user_id, 'ua' => $ua, 'fails' => 0 ), array( 'endpoint_hash' => $hash ) );
			return $token;
		}
		$token = strtolower( wp_generate_password( 32, false, false ) );
		$wpdb->insert( $t['push'], array( 'user_id' => $user_id, 'endpoint' => $endpoint, 'endpoint_hash' => $hash, 'token' => $token, 'ua' => mb_substr( $ua, 0, 120 ), 'created_at' => current_time( 'mysql', true ) ) );
		return $token;
	}

	public static function unsubscribe( $user_id, $endpoint ) {
		global $wpdb;
		$t = SI_Install::tables();
		$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t['push']} WHERE endpoint_hash = %s AND user_id = %d", hash( 'sha256', $endpoint ), $user_id ) );
		if ( $id ) {
			$wpdb->delete( $t['push_msgs'], array( 'sub_id' => $id ) );
			$wpdb->delete( $t['push'], array( 'id' => $id ) );
		}
	}

	public static function devices( $user_id ) {
		global $wpdb;
		$t = SI_Install::tables();
		return $wpdb->get_results( $wpdb->prepare( "SELECT id, ua, created_at, last_ok FROM {$t['push']} WHERE user_id = %d ORDER BY id DESC", $user_id ) );
	}

	/* ---------- Queue and sending ---------- */

	private static $pending = false;

	/**
	 * Queues a notification for every subscribed device of every shop manager who wants this kind of event.
	 * $kind: order | cart | stock | alert | ai | digest. $check (optional) decides per user (e.g. the cart threshold).
	 */
	public static function notify( $kind, $title, $body, $url, $tag = '', $check = null ) {
		global $wpdb;
		$t    = SI_Install::tables();
		$subs = $wpdb->get_results( "SELECT id, user_id FROM {$t['push']} WHERE fails < 5" ); // phpcs:ignore
		$now  = current_time( 'mysql', true );
		$ok   = array();
		foreach ( $subs as $s ) {
			if ( ! isset( $ok[ $s->user_id ] ) ) {
				$prefs              = self::prefs( (int) $s->user_id );
				$ok[ $s->user_id ] = user_can( (int) $s->user_id, 'manage_woocommerce' ) && ! empty( $prefs[ $kind ] ) && ( ! $check || $check( $prefs ) );
			}
			if ( $ok[ $s->user_id ] ) {
				$wpdb->insert( $t['push_msgs'], array( 'sub_id' => $s->id, 'title' => mb_substr( $title, 0, 120 ), 'body' => mb_substr( $body, 0, 240 ), 'url' => mb_substr( $url, 0, 250 ), 'tag' => mb_substr( $tag, 0, 60 ), 'created_at' => $now ) );
				self::$pending = true;
			}
		}
	}

	/** A message to all devices of one user (the “Test” button). Returns the number of devices. */
	public static function notify_user( $user_id, $title, $body, $url ) {
		global $wpdb;
		$t = SI_Install::tables();
		$n = 0;
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$t['push']} WHERE user_id = %d", $user_id ) ) as $sid ) {
			$wpdb->insert( $t['push_msgs'], array( 'sub_id' => $sid, 'title' => $title, 'body' => $body, 'url' => $url, 'tag' => 'test', 'created_at' => current_time( 'mysql', true ) ) );
			$n++;
		}
		self::$pending = $n > 0;
		return $n;
	}

	/** Sends the empty pushes for queued messages (at the end of the request, or from cron). */
	public static function flush() {
		global $wpdb;
		if ( ! self::$pending && 'si_push_flush' !== current_action() ) {
			return;
		}
		self::$pending = false;
		// At the end of a visitor's request (e.g. the checkout) send only after the response has gone out.
		// Direct calls (the app's "Test"), cron and WP-CLI send straight away, as before.
		if ( doing_action( 'shutdown' ) && ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) && ( ! is_admin() || wp_doing_ajax() ) ) {
			if ( function_exists( 'fastcgi_finish_request' ) ) {
				fastcgi_finish_request();
			} elseif ( function_exists( 'litespeed_finish_request' ) ) {
				litespeed_finish_request();
			}
		}
		$t    = SI_Install::tables();
		$subs = $wpdb->get_results( "SELECT DISTINCT p.id, p.endpoint FROM {$t['push']} p JOIN {$t['push_msgs']} m ON m.sub_id = p.id WHERE m.sent = 0 AND p.fails < 5 LIMIT 50" ); // phpcs:ignore
		foreach ( $subs as $s ) {
			$code = self::send( $s->endpoint );
			if ( $code >= 200 && $code < 300 ) {
				$wpdb->query( $wpdb->prepare( "UPDATE {$t['push_msgs']} SET sent = 1 WHERE sub_id = %d", $s->id ) );
				$wpdb->update( $t['push'], array( 'fails' => 0, 'last_ok' => current_time( 'mysql', true ) ), array( 'id' => $s->id ) );
			} elseif ( 404 === $code || 410 === $code ) {
				// The browser has ended this subscription (app removed, permission withdrawn).
				$wpdb->delete( $t['push_msgs'], array( 'sub_id' => $s->id ) );
				$wpdb->delete( $t['push'], array( 'id' => $s->id ) );
			} else {
				$wpdb->query( $wpdb->prepare( "UPDATE {$t['push']} SET fails = fails + 1 WHERE id = %d", $s->id ) );
				if ( ! wp_next_scheduled( 'si_push_flush' ) ) {
					wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, 'si_push_flush' ); // try again later
				}
			}
		}
		// Old, never fetched messages are removed after 3 days.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$t['push_msgs']} WHERE created_at < %s", gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS ) ) );
	}

	/** One empty push (no payload, so nothing about the shop passes through the push service). Returns the HTTP status. */
	public static function send( $endpoint ) {
		list( , $pub ) = self::keys();
		$jwt           = self::jwt( $endpoint );
		if ( ! $jwt ) {
			return 0;
		}
		$r = wp_remote_post( $endpoint, array(
			'timeout' => 5,
			'headers' => array( 'TTL' => '86400', 'Urgency' => 'high', 'Content-Length' => '0', 'Authorization' => 'vapid t=' . $jwt . ', k=' . $pub ),
			'body'    => '',
		) );
		return is_wp_error( $r ) ? 0 : (int) wp_remote_retrieve_response_code( $r );
	}

	/** The service worker fetches its messages with the device token; they are removed once delivered. */
	public static function take( $token ) {
		global $wpdb;
		$t   = SI_Install::tables();
		$sub = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t['push']} WHERE token = %s", $token ) );
		if ( ! $sub ) {
			return array();
		}
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, title, body, url, tag FROM {$t['push_msgs']} WHERE sub_id = %d ORDER BY id ASC LIMIT 10", $sub ) );
		if ( $rows ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$t['push_msgs']} WHERE sub_id = %d AND id <= %d", $sub, (int) end( $rows )->id ) );
		}
		$wpdb->update( $t['push'], array( 'last_ok' => current_time( 'mysql', true ) ), array( 'id' => $sub ) );
		return array_map( function ( $r ) {
			return array( 'title' => $r->title, 'body' => $r->body, 'url' => $r->url, 'tag' => $r->tag );
		}, $rows );
	}

	/* ---------- Events ---------- */

	private static function plain( $amount, $currency = '' ) {
		return html_entity_decode( wp_strip_all_tags( wc_price( $amount, $currency ? array( 'currency' => $currency ) : array() ) ), ENT_QUOTES, 'UTF-8' );
	}

	/** A new paid or confirmed order – once per order. */
	public static function on_order_status( $order_id, $from, $to, $order ) {
		if ( ! in_array( $to, array( 'processing', 'on-hold', 'completed' ), true ) || ! $order instanceof WC_Order || 'shop_order' !== $order->get_type() || $order->get_meta( '_si_push_sent' ) ) {
			return;
		}
		$order->update_meta_data( '_si_push_sent', 1 );
		$order->save_meta_data();
		$name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		/* translators: 1: order number, 2: total */
		$title = sprintf( __( '🛒 New order #%1$s – %2$s', 'store-insights' ), $order->get_order_number(), self::plain( $order->get_total(), $order->get_currency() ) );
		$items = array();
		foreach ( array_slice( $order->get_items(), 0, 2 ) as $it ) {
			$items[] = $it->get_quantity() . '× ' . $it->get_name();
		}
		$body = trim( ( $name ? $name . ' · ' : '' ) . implode( ', ', $items ) . ( count( $order->get_items() ) > 2 ? ' …' : '' ) );
		self::notify( 'order', $title, $body, SI_App::url( '#/order/' . $order->get_id() ), 'order-' . $order->get_id() );
	}

	/** Carts that have just become abandoned – only above each user’s threshold. */
	public static function on_abandoned( $rows ) {
		// WordPress passes a one-item array of objects as the object itself – wrap it back into a list.
		if ( is_object( $rows ) ) {
			$rows = array( $rows );
		}
		foreach ( (array) $rows as $c ) {
			if ( ! is_object( $c ) || ! isset( $c->id ) ) {
				continue;
			}
			$total = (float) $c->cart_total;
			$who   = $c->first_name ? $c->first_name : ( $c->email ? $c->email : __( 'A visitor', 'store-insights' ) );
			/* translators: 1: customer, 2: amount */
			$title = sprintf( __( '🧺 %1$s left %2$s in the cart', 'store-insights' ), $who, self::plain( $total ) );
			$its   = json_decode( (string) $c->items, true );
			$body  = is_array( $its ) ? implode( ', ', array_slice( array_filter( wp_list_pluck( $its, 'name' ) ), 0, 3 ) ) : '';
			self::notify( 'cart', $title, $body, SI_App::url( '#/cart/' . (int) $c->id ), 'cart-' . (int) $c->id, function ( $prefs ) use ( $total ) {
				return $total >= (float) $prefs['cart_min'];
			} );
		}
	}

	public static function on_set_stock( $product ) {
		if ( ! $product instanceof WC_Product || ! $product->managing_stock() ) {
			return;
		}
		$qty = (float) $product->get_stock_quantity();
		if ( $qty <= 0 ) {
			self::on_no_stock( $product );
		} elseif ( $qty <= (float) wc_get_low_stock_amount( $product ) ) {
			self::on_low_stock( $product );
		} else {
			delete_transient( 'si_push_stock_' . $product->get_id() ); // restocked – the next drop notifies again
		}
	}

	/** One notification per product and level (low / out) until it is restocked – also when both WooCommerce and a manual change report it. */
	private static function once( WC_Product $product, $level ) {
		$key  = 'si_push_stock_' . $product->get_id();
		$done = (string) get_transient( $key );
		if ( $done === $level || ( 'low' === $level && 'out' === $done ) ) {
			return false;
		}
		set_transient( $key, $level, 30 * DAY_IN_SECONDS );
		return true;
	}

	public static function on_low_stock( $product ) {
		if ( $product instanceof WC_Product && self::once( $product, 'low' ) ) {
			/* translators: 1: product, 2: quantity */
			self::notify( 'stock', __( '📦 Running low', 'store-insights' ), sprintf( __( '%1$s – %2$s left', 'store-insights' ), wp_strip_all_tags( $product->get_name() ), wc_stock_amount( $product->get_stock_quantity() ) ), SI_App::url( '#/product/' . ( $product->get_parent_id() ? $product->get_parent_id() : $product->get_id() ) ), 'stock-' . $product->get_id() );
		}
	}

	public static function on_no_stock( $product ) {
		if ( $product instanceof WC_Product && self::once( $product, 'out' ) ) {
			self::notify( 'stock', __( '⛔ Out of stock', 'store-insights' ), wp_strip_all_tags( $product->get_name() ), SI_App::url( '#/product/' . ( $product->get_parent_id() ? $product->get_parent_id() : $product->get_id() ) ), 'stock-' . $product->get_id() );
		}
	}

	public static function on_alert( $product_id, $variation_id, $email ) {
		$p = wc_get_product( $variation_id ? $variation_id : $product_id );
		/* translators: %s: product */
		self::notify( 'alert', __( '🔔 New “Notify me” request', 'store-insights' ), sprintf( __( '%1$s is waiting for %2$s', 'store-insights' ), $email, $p ? wp_strip_all_tags( $p->get_name() ) : '#' . $product_id ), SI_App::url( '#/product/' . (int) $product_id ), 'alert-' . (int) $product_id );
	}
}
