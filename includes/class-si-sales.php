<?php
defined( 'ABSPATH' ) || exit;

/**
 * Най-продавани продукти от истинските поръчки в WooCommerce.
 *
 * Източник: таблиците на WooCommerce Analytics (wc_order_product_lookup + wc_order_stats) – бързо и съвместимо с HPOS.
 * Ако ги няма, поръчките се четат директно (по-бавно, до 5000 поръчки).
 * Приходите са нетни: без ДДС и доставка, след отстъпките. Възстановените суми по частично върнати поръчки не се изваждат.
 */
class SI_Sales {

	const EXCLUDED = 'si_sales_excluded';

	/** Изключените продукти/вариации (ID). */
	public static function excluded() {
		return array_values( array_filter( array_map( 'absint', (array) get_option( self::EXCLUDED, array() ) ) ) );
	}

	public static function set_excluded( $ids ) {
		update_option( self::EXCLUDED, array_values( array_unique( array_filter( array_map( 'absint', (array) $ids ) ) ) ), false );
	}

	/** Статусите, които се броят за продажба. */
	public static function statuses() {
		$list = array( 'processing', 'completed' );
		if ( SI_Settings::get( 'sales_onhold' ) ) {
			$list[] = 'on-hold';
		}
		return $list;
	}

	/** Дали WooCommerce пази поръчките в собствените си таблици (HPOS). */
	public static function hpos() {
		return class_exists( 'Automattic\\WooCommerce\\Utilities\\OrderUtil' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	/* ---------- Наличност: колко дни остават ---------- */

	/**
	 * Средно продадени бройки на ден за последните $days дни, по продукт/вариация (ID => бр./ден).
	 * Кешира се за 1 час. Изключените продукти не се броят.
	 */
	public static function velocity_map( $days = 30 ) {
		$days = max( 7, (int) $days );
		$key  = 'si_velocity_' . $days . '_' . md5( implode( ',', self::excluded() ) . '|' . implode( ',', self::statuses() ) );
		$map  = get_transient( $key );
		if ( is_array( $map ) ) {
			return $map;
		}
		$now  = time();
		$data = self::aggregate( gmdate( 'Y-m-d H:i:s', $now - $days * DAY_IN_SECONDS ), gmdate( 'Y-m-d H:i:s', $now + 60 ), 'variation' );
		$map  = array();
		foreach ( $data['rows'] as $id => $r ) {
			$map[ (int) $id ] = (float) $r->qty / $days;
		}
		set_transient( $key, $map, HOUR_IN_SECONDS );
		return $map;
	}

	/** Наличност на продукт/вариация. IZOT Склад (или друг плъгин) може да я подаде чрез филтъра izot_insights_stock. */
	public static function stock_of( $product ) {
		if ( ! $product ) {
			return null;
		}
		$stock = $product->managing_stock() ? $product->get_stock_quantity() : null;
		return apply_filters( 'izot_insights_stock', null === $stock ? null : (float) $stock, $product->get_id(), $product );
	}

	/**
	 * Прогноза за продуктите, които се продават: наличност, продажби на ден, дни до изчерпване, препоръчано количество.
	 *
	 * @param int $days  Период за средните продажби.
	 * @param int $lead  Дни за доставка от доставчика.
	 * @param int $cover За колко дни напред да стигне новото зареждане.
	 */
	public static function forecast( $days = 30, $lead = 7, $cover = 30 ) {
		// Вариациите, чиято наличност се следи от основния продукт, се събират към него.
		$merged = array();
		$managed = array();
		$stocks = array();
		foreach ( self::velocity_map( $days ) as $id => $per_day ) {
			$p = wc_get_product( $id );
			if ( $p && $p->is_type( 'variation' ) && 'parent' === $p->managing_stock() ) {
				$id = $p->get_parent_id();
			} else {
				// Reuse the product we just loaded. Retain objects only for tracked stock.
				$stocks[ $id ] = self::stock_of( $p );
				if ( null !== $stocks[ $id ] ) {
					$managed[ $id ] = $p;
				}
			}
			$merged[ $id ] = ( $merged[ $id ] ?? 0 ) + $per_day;
		}
		$out = array();
		foreach ( $merged as $id => $per_day ) {
			if ( $per_day <= 0 ) {
				continue;
			}
			if ( array_key_exists( $id, $stocks ) ) {
				$stock = $stocks[ $id ];
				$p = $managed[ $id ] ?? null;
			} else {
				// Parent with sales only through its variations.
				$p = wc_get_product( $id );
				$stock = self::stock_of( $p );
			}
			if ( null === $stock ) {
				continue; // без следена наличност няма как да се прогнозира
			}
			$left    = $stock > 0 ? $stock / $per_day : 0;
			$need    = (int) ceil( $per_day * ( $lead + $cover ) - max( 0, $stock ) );
			$out[]   = array(
				'id'       => $id,
				'product'  => $p,
				'stock'    => $stock,
				'per_day'  => $per_day,
				'days'     => $left,
				'reorder'  => max( 0, $need ),
				'status'   => $stock <= 0 ? 'out' : ( $left <= $lead ? 'now' : ( $left <= $lead + 7 ? 'soon' : 'ok' ) ),
			);
		}
		usort( $out, function ( $a, $b ) {
			return $a['days'] <=> $b['days'] ?: $b['per_day'] <=> $a['per_day'];
		} );
		return $out;
	}

	public static function has_lookup() {
		global $wpdb;
		static $ok = null;
		if ( null === $ok ) {
			$ok = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'wc_order_product_lookup' ) ) === $wpdb->prefix . 'wc_order_product_lookup'
				&& $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'wc_order_stats' ) ) === $wpdb->prefix . 'wc_order_stats';
		}
		return $ok;
	}

	/**
	 * Обобщение за периода [$from, $to) в UTC.
	 *
	 * @param string $by   'product' – вариациите се събират към основния продукт; 'variation' – поотделно.
	 * @param array  $cc   Държави по адреса за фактуриране ('--' = неизвестна); празно = всички.
	 * @return array { rows: [id => {qty, orders, revenue}], totals: {qty, orders, revenue, products}, source }
	 */
	public static function aggregate( $from, $to, $by = 'product', $cc = array() ) {
		return self::has_lookup() ? self::from_lookup( $from, $to, $by, $cc ) : self::from_orders( $from, $to, $by, $cc );
	}

	private static function in_list( $values ) {
		return implode( ',', array_map( function ( $v ) {
			return "'" . esc_sql( $v ) . "'";
		}, $values ) );
	}

	private static function from_lookup( $from, $to, $by, $cc ) {
		global $wpdb;
		$p        = $wpdb->prefix;
		$key      = 'variation' === $by ? 'IF(l.variation_id > 0, l.variation_id, l.product_id)' : 'l.product_id';
		$statuses = self::in_list( array_map( function ( $s ) {
			return 'wc-' . $s;
		}, self::statuses() ) );
		$join     = '';
		$where    = '';
		if ( $cc ) {
			$join   = "JOIN {$p}wc_customer_lookup cl ON cl.customer_id = os.customer_id";
			$where .= ' AND cl.country IN (' . self::in_list( array_map( function ( $c ) {
				return '--' === $c ? '' : $c;
			}, $cc ) ) . ')';
		}
		$ex = self::excluded();
		if ( $ex ) {
			$ids    = implode( ',', $ex );
			$where .= " AND l.product_id NOT IN ($ids) AND l.variation_id NOT IN ($ids)";
		}
		// Поръчката трябва да съществува и сега да е с броен статус – изтрита или преместена в кошчето отпада веднага,
		// без да чакаме WooCommerce Analytics да обнови своите таблици.
		if ( self::hpos() ) {
			$join .= " JOIN {$p}wc_orders o ON o.id = os.order_id AND o.type = 'shop_order' AND o.status IN ($statuses)";
		} else {
			$join .= " JOIN {$p}posts po ON po.ID = os.order_id AND po.post_type = 'shop_order' AND po.post_status IN ($statuses)";
		}
		$base = "FROM {$p}wc_order_product_lookup l JOIN {$p}wc_order_stats os ON os.order_id = l.order_id {$join}
			WHERE os.parent_id = 0 AND os.date_created_gmt >= %s AND os.date_created_gmt < %s {$where}";

		$rows = $wpdb->get_results( $wpdb->prepare(
			// GROUP BY the expression, not the alias “id”: MySQL would take the joined orders table’s ID column first
			// and group by order instead of by product.
			"SELECT {$key} id, MAX(l.product_id) parent, SUM(l.product_qty) qty, COUNT(DISTINCT l.order_id) orders, SUM(l.product_net_revenue) revenue {$base} GROUP BY {$key}", // phpcs:ignore
			$from,
			$to
		), OBJECT_K );
		$tot  = $wpdb->get_row( $wpdb->prepare(
			"SELECT COALESCE(SUM(l.product_qty),0) qty, COUNT(DISTINCT l.order_id) orders, COALESCE(SUM(l.product_net_revenue),0) revenue {$base}", // phpcs:ignore
			$from,
			$to
		) );
		return array(
			'rows'   => $rows,
			'totals' => array( 'qty' => (float) $tot->qty, 'orders' => (int) $tot->orders, 'revenue' => (float) $tot->revenue, 'products' => count( $rows ) ),
			'source' => 'lookup',
		);
	}

	/** Резервен вариант без таблиците на Analytics. */
	private static function from_orders( $from, $to, $by, $cc ) {
		$ex     = array_flip( self::excluded() );
		$orders = wc_get_orders( array(
			'type'         => 'shop_order',
			'status'       => self::statuses(),
			'date_created' => strtotime( $from . ' UTC' ) . '...' . ( strtotime( $to . ' UTC' ) - 1 ),
			'limit'        => 5000,
		) );
		$rows   = array();
		$ids    = array();
		$qty    = 0;
		$rev    = 0.0;
		foreach ( $orders as $o ) {
			if ( $cc ) {
				$country = (string) $o->get_billing_country();
				if ( ! in_array( '' === $country ? '--' : $country, $cc, true ) ) {
					continue;
				}
			}
			$counted = false;
			foreach ( $o->get_items() as $item ) {
				$pid = (int) $item->get_product_id();
				$vid = (int) $item->get_variation_id();
				if ( isset( $ex[ $pid ] ) || ( $vid && isset( $ex[ $vid ] ) ) ) {
					continue;
				}
				$id = 'variation' === $by && $vid ? $vid : $pid;
				if ( ! isset( $rows[ $id ] ) ) {
					$rows[ $id ] = (object) array( 'id' => $id, 'parent' => $pid, 'qty' => 0, 'orders' => 0, 'revenue' => 0.0, '_o' => array() );
				}
				$rows[ $id ]->qty     += (float) $item->get_quantity();
				$rows[ $id ]->revenue += (float) $item->get_total();
				$rows[ $id ]->_o[ $o->get_id() ] = 1;
				$qty += (float) $item->get_quantity();
				$rev += (float) $item->get_total();
				$counted = true;
			}
			if ( $counted ) {
				$ids[ $o->get_id() ] = 1;
			}
		}
		foreach ( $rows as $r ) {
			$r->orders = count( $r->_o );
			unset( $r->_o );
		}
		return array(
			'rows'   => $rows,
			'totals' => array( 'qty' => $qty, 'orders' => count( $ids ), 'revenue' => $rev, 'products' => count( $rows ) ),
			'source' => 'orders',
		);
	}
}
