<?php
defined( 'ABSPATH' ) || exit;

/**
 * Repeat customers: who comes back, after how long, how much a customer spends in total,
 * and who is “due” for the next order (has passed their usual interval).
 * A customer = the WordPress account, or the billing email for guests.
 */
class SI_Customers {

	/** All counted orders: [id, customer key, email, country, total, time]. HPOS or the older storage. */
	private static function orders() {
		global $wpdb;
		$st = implode( ',', array_map( function ( $s ) {
			return "'" . esc_sql( 'wc-' . $s ) . "'";
		}, SI_Sales::statuses() ) );
		if ( SI_Sales::hpos() ) {
			return $wpdb->get_results(
				"SELECT o.id, o.customer_id cid, LOWER(o.billing_email) email, a.country, o.total_amount total, UNIX_TIMESTAMP(o.date_created_gmt) ts
				 FROM {$wpdb->prefix}wc_orders o LEFT JOIN {$wpdb->prefix}wc_order_addresses a ON a.order_id = o.id AND a.address_type = 'billing'
				 WHERE o.type = 'shop_order' AND o.status IN ($st) ORDER BY o.date_created_gmt ASC" // phpcs:ignore
			);
		}
		return $wpdb->get_results(
			"SELECT p.ID id, MAX(CASE WHEN m.meta_key = '_customer_user' THEN m.meta_value END) cid,
			        LOWER(MAX(CASE WHEN m.meta_key = '_billing_email' THEN m.meta_value END)) email,
			        MAX(CASE WHEN m.meta_key = '_billing_country' THEN m.meta_value END) country,
			        MAX(CASE WHEN m.meta_key = '_order_total' THEN m.meta_value END) total,
			        UNIX_TIMESTAMP(p.post_date_gmt) ts
			 FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key IN ('_customer_user','_billing_email','_billing_country','_order_total')
			 WHERE p.post_type = 'shop_order' AND p.post_status IN ($st) GROUP BY p.ID ORDER BY p.post_date_gmt ASC" // phpcs:ignore
		);
	}

	private static function median( $a ) {
		if ( ! $a ) {
			return null;
		}
		sort( $a );
		$n = count( $a );
		return $n % 2 ? $a[ intdiv( $n, 2 ) ] : ( $a[ $n / 2 - 1 ] + $a[ $n / 2 ] ) / 2;
	}

	/**
	 * @param int   $since  Start of the selected period (timestamp) – for “share of orders from returning customers”.
	 * @param array $cc     Billing countries to include (empty = all).
	 */
	public static function report( $since, $cc = array() ) {
		$key    = 'si_customers_' . md5( wp_json_encode( array( (int) ( $since / 3600 ), $cc, SI_Sales::statuses() ) ) );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$cc    = array_map( function ( $c ) {
			return '--' === $c ? '' : $c;
		}, (array) $cc );
		$cust  = array();
		$in_p  = 0;
		$rep_p = 0;
		foreach ( self::orders() as $o ) {
			if ( $cc && ! in_array( (string) $o->country, $cc, true ) ) {
				continue;
			}
			$k = (int) $o->cid > 0 ? 'u' . (int) $o->cid : ( $o->email ? 'e' . $o->email : '' );
			if ( '' === $k ) {
				continue;
			}
			if ( ! isset( $cust[ $k ] ) ) {
				$cust[ $k ] = array( 'orders' => 0, 'total' => 0.0, 'times' => array(), 'last_id' => 0, 'email' => $o->email );
			}
			if ( (int) $o->ts >= $since ) {
				$in_p++;
				if ( $cust[ $k ]['orders'] > 0 ) {
					$rep_p++; // this customer had ordered before this order
				}
			}
			$cust[ $k ]['orders']++;
			$cust[ $k ]['total']  += (float) $o->total;
			$cust[ $k ]['times'][] = (int) $o->ts;
			$cust[ $k ]['last_id'] = (int) $o->id;
		}
		$gaps   = array();
		$repeat = 0;
		$due    = array();
		$now    = time();
		foreach ( $cust as $k => $c ) {
			if ( $c['orders'] < 2 ) {
				continue;
			}
			$repeat++;
			$own = array();
			for ( $i = 1; $i < count( $c['times'] ); $i++ ) {
				$d      = ( $c['times'][ $i ] - $c['times'][ $i - 1 ] ) / DAY_IN_SECONDS;
				$own[]  = $d;
				$gaps[] = $d;
			}
			$usual = max( 7, (float) self::median( $own ) );
			$since_last = ( $now - end( $c['times'] ) ) / DAY_IN_SECONDS;
			// “Due”: past the usual interval, but not so long ago that they are probably lost.
			if ( $since_last > $usual * 1.15 && $since_last < $usual * 4 ) {
				$due[] = array( 'key' => $k, 'orders' => $c['orders'], 'total' => $c['total'], 'last' => end( $c['times'] ), 'usual' => round( $usual ), 'late' => round( $since_last - $usual ), 'order' => $c['last_id'], 'email' => $c['email'] );
			}
		}
		usort( $due, function ( $a, $b ) {
			return $b['total'] <=> $a['total'];
		} );
		uasort( $cust, function ( $a, $b ) {
			return $b['total'] <=> $a['total'];
		} );
		$top = array();
		foreach ( array_slice( $cust, 0, 10, true ) as $k => $c ) {
			$top[] = array( 'orders' => $c['orders'], 'total' => $c['total'], 'last' => end( $c['times'] ), 'order' => $c['last_id'], 'email' => $c['email'] );
		}
		$n   = count( $cust );
		$sum = array_sum( array_column( $cust, 'total' ) );
		$out = array(
			'customers'    => $n,
			'repeat'       => $repeat,
			'repeat_rate'  => $n ? round( $repeat / $n * 100, 1 ) : 0,
			'per_customer' => $n ? round( array_sum( array_column( $cust, 'orders' ) ) / $n, 2 ) : 0,
			'ltv'          => $n ? $sum / $n : 0,
			'gap'          => $gaps ? round( self::median( $gaps ) ) : null,
			'period_orders'=> $in_p,
			'period_share' => $in_p ? round( $rep_p / $in_p * 100, 1 ) : 0,
			'due'          => array_slice( $due, 0, 15 ),
			'top'          => $top,
		);
		set_transient( $key, $out, 30 * MINUTE_IN_SECONDS );
		return $out;
	}
}
