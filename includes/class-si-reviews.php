<?php
defined( 'ABSPATH' ) || exit;

/**
 * Review requests: X days after an order is completed, the customer gets one email with the products of the order
 * and a “Rate” button for each – it opens the reviews of the product.
 *
 * Rules: once per order; at most one request per customer every 14 days; only orders completed after the feature
 * was switched on; never for products the customer has already reviewed, fully refunded orders or customers who
 * unsubscribed (the same list as the cart reminders). Sent from the 15-minute cron, not in the quiet hours.
 */
class SI_Reviews {

	const META = '_si_review'; // time sent, or a reason it was skipped
	const LOG  = 'si_review_log'; // timestamps of the sent emails (last 500)

	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'handle_unsubscribe' ), 5 );
		add_action( 'admin_post_si_review_test', array( __CLASS__, 'test' ) );
	}

	/** “Send a test” in the settings: the latest order, to the current user. */
	public static function test() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'store-insights' ) );
		}
		check_admin_referer( 'si_review_test' );
		$sent   = false;
		$orders = wc_get_orders( array( 'type' => 'shop_order', 'status' => array( 'completed', 'processing' ), 'limit' => 1, 'orderby' => 'date', 'order' => 'DESC' ) );
		if ( $orders ) {
			$o        = $orders[0];
			$products = array();
			foreach ( $o->get_items() as $item ) {
				$p = wc_get_product( $item->get_product_id() );
				if ( $p && count( $products ) < 4 ) {
					$products[ $p->get_id() ] = $p;
				}
			}
			$sent = $products && self::send( $o, wp_get_current_user()->user_email, $products );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=store-insights&tab=settings&section=reviews&test=' . ( $sent ? 1 : 0 ) ) );
		exit;
	}

	/** Reviews are switched on in WooCommerce → Settings → Products. */
	public static function wc_reviews_on() {
		return 'yes' === get_option( 'woocommerce_enable_reviews', 'yes' );
	}

	public static function process() {
		$s = SI_Settings::all();
		if ( empty( $s['review_enabled'] ) || ! self::wc_reviews_on() || SI_Recovery::is_quiet_time( $s ) ) {
			return;
		}
		$days = max( 1, (int) $s['review_days'] );
		$to   = time() - $days * DAY_IN_SECONDS;
		$from = max( (int) $s['review_enabled_at'], $to - 14 * DAY_IN_SECONDS );
		if ( $from >= $to ) {
			return;
		}
		$orders = wc_get_orders( array(
			'type'           => 'shop_order',
			'status'         => array( 'completed' ),
			'date_completed' => $from . '...' . $to,
			'limit'          => 100,
			'orderby'        => 'date',
			'order'          => 'ASC',
			// Only orders not handled yet (or waiting for a second try after a failed send).
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery
				'relation' => 'OR',
				array( 'key' => self::META, 'compare' => 'NOT EXISTS' ),
				array( 'key' => self::META, 'value' => 'retry' ),
			),
		) );
		$sent = 0;
		foreach ( $orders as $o ) {
			if ( $sent >= 20 ) {
				break;
			}
			$was = (string) $o->get_meta( self::META );
			if ( '' !== $was && 'retry' !== $was ) {
				continue;
			}
			$why = self::skip_reason( $o );
			if ( '' === $why ) {
				$why = self::send( $o ) ? (string) time() : ( 'retry' === $was ? 'failed' : 'retry' ); // one more try on the next run
				if ( is_numeric( $why ) ) {
					$sent++;
					set_transient( 'si_rv_' . md5( strtolower( $o->get_billing_email() ) ), 1, 14 * DAY_IN_SECONDS );
					$log   = (array) get_option( self::LOG, array() );
					$log[] = time();
					update_option( self::LOG, array_slice( $log, -500 ), false );
				}
			}
			$o->update_meta_data( self::META, $why );
			$o->save_meta_data();
		}
	}

	/** Empty string = send; otherwise why not. */
	private static function skip_reason( WC_Order $o ) {
		$email = (string) $o->get_billing_email();
		if ( ! is_email( $email ) ) {
			return 'no_email';
		}
		if ( in_array( md5( strtolower( $email ) ), (array) get_option( 'si_unsubscribed', array() ), true ) ) {
			return 'unsubscribed';
		}
		if ( (float) $o->get_total_refunded() > 0 ) {
			return 'refunded';
		}
		if ( get_transient( 'si_rv_' . md5( strtolower( $email ) ) ) ) {
			return 'recent';
		}
		return self::products( $o ) ? '' : 'nothing';
	}

	/** Products of the order the customer can still review (max 4). */
	public static function products( WC_Order $o ) {
		$email = strtolower( (string) $o->get_billing_email() );
		$out   = array();
		foreach ( $o->get_items() as $item ) {
			$pid = (int) $item->get_product_id();
			if ( isset( $out[ $pid ] ) || count( $out ) >= 4 ) {
				continue;
			}
			$p = wc_get_product( $pid );
			if ( ! $p || 'publish' !== $p->get_status() || ! $p->get_reviews_allowed() || ! comments_open( $pid ) ) {
				continue;
			}
			if ( $email && get_comments( array( 'post_id' => $pid, 'author_email' => $email, 'count' => true, 'status' => 'all' ) ) ) {
				continue; // already reviewed
			}
			if ( $o->get_customer_id() && get_comments( array( 'post_id' => $pid, 'user_id' => $o->get_customer_id(), 'count' => true, 'status' => 'all' ) ) ) {
				continue; // reviewed from the account with another email
			}
			$out[ $pid ] = $p;
		}
		return $out;
	}

	private static function unsub_url( WC_Order $o ) {
		$id = $o->get_id();
		return add_query_arg( array( 'si_rv_unsub' => $id, 'k' => self::sig( $id, $o->get_billing_email() ) ), home_url( '/' ) );
	}

	private static function sig( $id, $email ) {
		return substr( hash_hmac( 'sha256', $id . '|' . strtolower( (string) $email ), wp_salt( 'auth' ) ), 0, 20 );
	}

	public static function handle_unsubscribe() {
		if ( empty( $_GET['si_rv_unsub'] ) || empty( $_GET['k'] ) ) {
			return;
		}
		$o = wc_get_order( absint( $_GET['si_rv_unsub'] ) );
		if ( $o && hash_equals( self::sig( $o->get_id(), $o->get_billing_email() ), sanitize_key( wp_unslash( $_GET['k'] ) ) ) ) {
			$list   = (array) get_option( 'si_unsubscribed', array() );
			$list[] = md5( strtolower( $o->get_billing_email() ) );
			update_option( 'si_unsubscribed', array_values( array_unique( $list ) ), false );
			wc_add_notice( __( 'You will not receive such emails from us any more.', 'store-insights' ), 'success' );
		}
		wp_safe_redirect( wc_get_page_permalink( 'shop' ) );
		exit;
	}

	/** Builds the email: array( subject, heading, body HTML ). */
	public static function render( WC_Order $o, $products = null, $test = false ) {
		$s        = SI_Settings::all();
		$products = null === $products ? self::products( $o ) : $products;
		$first    = trim( (string) $o->get_billing_first_name() );
		$names    = array_map( function ( $p ) {
			return wp_strip_all_tags( $p->get_name() );
		}, array_values( $products ) );
		$text     = array(
			'{greeting}'     => $first ? __( 'Hello, ', 'store-insights' ) . esc_html( $first ) . '!' : __( 'Hello!', 'store-insights' ),
			'{first_name}'   => esc_html( $first ),
			'{site_name}'    => esc_html( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
			'{order_number}' => esc_html( $o->get_order_number() ),
			'{product_name}' => esc_html( 1 === count( $names ) ? $names[0] : ( $names ? __( 'your order', 'store-insights' ) : '' ) ),
		);
		$subject = html_entity_decode( strtr( (string) $s['review_subject'], $text ), ENT_QUOTES, 'UTF-8' );
		$heading = html_entity_decode( strtr( (string) $s['review_heading'], $text ), ENT_QUOTES, 'UTF-8' );
		$items   = self::items_html( $products, $s );
		$body    = wpautop( wp_kses_post( (string) $s['review_body'] ) );
		$body    = preg_replace_callback( '#<p[^>]*>\s*\{review_items\}\s*</p>#', function () use ( $items ) {
			return $items;
		}, $body );
		$body    = strtr( $body, $text + array( '{review_items}' => $items ) );
		$body   .= '<p style="font-size:12px;color:#888888;margin-top:28px;"><a href="' . esc_url( $test ? home_url( '/' ) : self::unsub_url( $o ) ) . '" style="color:#888888;">' . esc_html__( 'No more emails like this, please', 'store-insights' ) . '</a>.</p>';
		return array( $subject, $heading, $body );
	}

	private static function items_html( $products, $s ) {
		$color = sanitize_hex_color( (string) $s['button_color'] );
		$color = $color ? $color : get_option( 'woocommerce_email_base_color', '#7f54b3' );
		$label = trim( (string) $s['review_button'] ) ? $s['review_button'] : __( 'Rate', 'store-insights' );
		$rows  = '';
		foreach ( $products as $p ) {
			$url = get_permalink( $p->get_id() ) . '#reviews';
			$src = $p->get_image_id() ? wp_get_attachment_image_url( $p->get_image_id(), 'thumbnail' ) : '';
			$rows .= '<tr>'
				. '<td style="padding:10px 10px 10px 0;width:64px;border-bottom:1px solid #eeeeee;">' . ( $src ? '<img src="' . esc_url( $src ) . '" width="64" height="64" alt="" style="display:block;border-radius:6px;">' : '' ) . '</td>'
				. '<td style="padding:10px;border-bottom:1px solid #eeeeee;">' . esc_html( wp_strip_all_tags( $p->get_name() ) ) . '<br><span style="color:#f5a623;font-size:18px;letter-spacing:2px;">&#9733;&#9733;&#9733;&#9733;&#9733;</span></td>'
				. '<td style="padding:10px 0;text-align:right;border-bottom:1px solid #eeeeee;"><a href="' . esc_url( $url ) . '" style="background:' . esc_attr( $color ) . ';color:#ffffff;padding:10px 18px;border-radius:4px;text-decoration:none;font-weight:bold;display:inline-block;white-space:nowrap;">' . esc_html( $label ) . '</a></td>'
				. '</tr>';
		}
		return '<table cellspacing="0" cellpadding="0" style="width:100%;border-collapse:collapse;margin:12px 0;">' . $rows . '</table>';
	}

	public static function send( WC_Order $o, $to = '', $products = null ) {
		list( $subject, $heading, $body ) = self::render( $o, $products, '' !== $to ); // a test: no real unsubscribe link
		return SI_Recovery::mail( $to ? $to : $o->get_billing_email(), $subject, $heading, $body );
	}

	/** Emails sent in the last N days. */
	public static function sent_count( $days = 30 ) {
		$cut = time() - $days * DAY_IN_SECONDS;
		return count( array_filter( (array) get_option( self::LOG, array() ), function ( $t ) use ( $cut ) {
			return (int) $t >= $cut;
		} ) );
	}

	/** Product reviews received in the last N days. */
	public static function received_count( $days = 30 ) {
		return (int) get_comments( array(
			'post_type'  => 'product',
			'type'       => 'review',
			'count'      => true,
			'status'     => 'approve',
			'date_query' => array( array( 'after' => gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ), 'column' => 'comment_date_gmt' ) ),
		) );
	}
}
