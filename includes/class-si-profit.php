<?php
defined( 'ABSPATH' ) || exit;

/**
 * Profit: what a product cost the shop (cost price) and what is left after the sale.
 *
 * Where the cost price comes from, in order:
 *  1) the “Cost price” field of IZOT Insights on the product or variation;
 *  2) WooCommerce’s own “Cost of goods” (WooCommerce 9.5+, when enabled);
 *  3) the cost fields of the common cost-of-goods plugins;
 *  4) the variation’s main product;
 *  5) a rule “cost = X% of the price” for the product’s category, or for the whole shop.
 * All amounts are without VAT, like the net revenue in the reports. The current cost price is used for past orders too.
 * Gross profit = net revenue − cost price. Shipping, payment fees and ads are not subtracted.
 */
class SI_Profit {

	const META  = '_si_cost';
	const RULES = 'si_cost_rules'; // term_id => percent; 0 = the whole shop

	private static $mem = array();

	public static function init() {
		if ( self::native() ) {
			return; // WooCommerce shows its own cost field – no second one
		}
		add_action( 'woocommerce_product_options_general_product_data', array( __CLASS__, 'field' ) ); // visible for simple and variable products
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'save' ) );
		add_action( 'woocommerce_variation_options_pricing', array( __CLASS__, 'variation_field' ), 10, 3 );
		add_action( 'woocommerce_admin_process_variation_object', array( __CLASS__, 'save_variation' ), 10, 2 );
	}

	/** WooCommerce’s own “Cost of goods sold” is switched on. */
	public static function native() {
		return 'yes' === get_option( 'woocommerce_feature_cost_of_goods_sold_enabled' ) && method_exists( 'WC_Product', 'get_cogs_value' );
	}

	/* ---------- Product edit screen ---------- */

	public static function field() {
		echo '<div class="options_group show_if_simple show_if_variable show_if_external">';
		woocommerce_wp_text_input( array(
			'id'          => self::META,
			'label'       => __( 'Cost price', 'store-insights' ) . ' (' . get_woocommerce_currency_symbol() . ')',
			'data_type'   => 'price',
			'desc_tip'    => true,
			'description' => __( 'What one piece costs you, without VAT. IZOT Insights uses it to show the profit. Customers do not see it.', 'store-insights' ),
		) );
		echo '</div>';
	}

	public static function save( $product ) {
		if ( isset( $_POST[ self::META ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- WooCommerce checks the nonce of the product form
			self::store( $product, wp_unslash( $_POST[ self::META ] ) ); // phpcs:ignore
		}
	}

	public static function variation_field( $loop, $data, $variation ) {
		woocommerce_wp_text_input( array(
			'id'            => 'si_cost_' . $loop,
			'name'          => 'si_cost[' . $loop . ']',
			'value'         => wc_format_localized_price( get_post_meta( $variation->ID, self::META, true ) ),
			'label'         => __( 'Cost price', 'store-insights' ) . ' (' . get_woocommerce_currency_symbol() . ')',
			'data_type'     => 'price',
			'wrapper_class' => 'form-row form-row-full',
			'placeholder'   => __( 'as the main product', 'store-insights' ),
		) );
	}

	public static function save_variation( $variation, $i ) {
		if ( isset( $_POST['si_cost'][ $i ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- checked by WooCommerce
			self::store( $variation, wp_unslash( $_POST['si_cost'][ $i ] ) ); // phpcs:ignore
		}
	}

	private static function store( $product, $raw ) {
		$v = wc_format_decimal( sanitize_text_field( (string) $raw ) );
		if ( '' === $v || (float) $v < 0 ) {
			$product->delete_meta_data( self::META );
		} else {
			$product->update_meta_data( self::META, $v );
		}
	}

	/* ---------- Category rules ---------- */

	public static function rules() {
		$r   = get_option( self::RULES, array() );
		$out = array();
		foreach ( is_array( $r ) ? $r : array() as $term => $pct ) {
			$pct = (float) $pct;
			if ( $pct > 0 && $pct < 100 ) {
				$out[ (int) $term ] = $pct;
			}
		}
		return $out;
	}

	public static function set_rules( $rules ) {
		update_option( self::RULES, $rules, false );
		self::$mem = array();
	}

	/* ---------- Cost of one piece ---------- */

	/**
	 * Cost of one piece of a product or variation, without VAT, or null when unknown.
	 *
	 * @return array|null [ cost, 'exact'|'rule' ]
	 */
	public static function unit( $id ) {
		$id = (int) $id;
		if ( array_key_exists( $id, self::$mem ) ) {
			return self::$mem[ $id ];
		}
		$p   = $id ? wc_get_product( $id ) : null;
		$out = null;
		if ( $p ) {
			$cost = self::own( $p );
			if ( null === $cost && $p->get_parent_id() ) {
				$parent = wc_get_product( $p->get_parent_id() );
				$cost   = $parent ? self::own( $parent ) : null;
			}
			if ( null !== $cost ) {
				$out = array( $cost, 'exact' );
			} else {
				$pct = self::rule_for( $p );
				if ( $pct ) {
					$price = (float) $p->get_regular_price();
					$price = $price > 0 ? $price : (float) $p->get_price();
					if ( $price > 0 ) {
						$net = (float) wc_get_price_excluding_tax( $p, array( 'qty' => 1, 'price' => $price ) );
						$out = array( round( $net * $pct / 100, 4 ), 'rule' );
					}
				}
			}
		}
		/** Lets another plugin (e.g. a warehouse plugin) give the cost price. */
		$out = apply_filters( 'izot_insights_cost', $out, $id, $p );
		if ( count( self::$mem ) > 2000 ) {
			self::$mem = array();
		}
		self::$mem[ $id ] = $out;
		return $out;
	}

	/** Cost entered on this very product (not inherited). */
	private static function own( $p ) {
		if ( self::native() ) { // WooCommerce's own field is the one the owner sees and edits
			$v = (float) $p->get_cogs_value();
			if ( $v > 0 ) {
				return $v;
			}
		}
		foreach ( array( self::META, '_wc_cog_cost', '_alg_wc_cog_cost', '_purchase_price' ) as $key ) {
			$v = $p->get_meta( $key, true );
			if ( '' !== $v && null !== $v && is_numeric( $v ) && (float) $v >= 0 ) {
				return (float) $v;
			}
		}
		return null;
	}

	private static function rule_for( $p ) {
		$rules = self::rules();
		if ( ! $rules ) {
			return 0;
		}
		$pid  = $p->get_parent_id() ? $p->get_parent_id() : $p->get_id();
		$best = 0;
		foreach ( wc_get_product_term_ids( $pid, 'product_cat' ) as $term ) {
			// The closest category wins; its parents are checked when it has no rule.
			foreach ( array_merge( array( $term ), get_ancestors( $term, 'product_cat', 'taxonomy' ) ) as $depth => $t ) {
				if ( isset( $rules[ $t ] ) ) {
					if ( ! $best || $depth < $best[1] ) {
						$best = array( $rules[ $t ], $depth );
					}
					break;
				}
			}
		}
		return $best ? $best[0] : ( $rules[0] ?? 0 );
	}

	/* ---------- Profit for a period ---------- */

	/**
	 * Profit of the rows of SI_Sales::aggregate() (grouped by variation).
	 *
	 * @return array {
	 *   rows:    [ id => [cost, profit] ] for the ids with a known cost,
	 *   parents: [ product_id => [cost, profit, unknown_revenue] ] (variations added to their product),
	 *   cost, profit, revenue_known, revenue_unknown, by_rule (revenue whose cost comes from a rule)
	 * }
	 */
	public static function of( $variation_rows ) {
		$out = array( 'rows' => array(), 'parents' => array(), 'cost' => 0.0, 'profit' => 0.0, 'revenue_known' => 0.0, 'revenue_unknown' => 0.0, 'by_rule' => 0.0 );
		foreach ( $variation_rows as $id => $r ) {
			$id     = (int) $id;
			$parent = isset( $r->parent ) ? (int) $r->parent : $id; // the product the order line belongs to
			$rev    = (float) $r->revenue;
			$out['parents'][ $parent ] = $out['parents'][ $parent ] ?? array( 0.0, 0.0, 0.0 );
			$u = self::unit( $id );
			if ( null === $u ) {
				$out['revenue_unknown']            += $rev;
				$out['parents'][ $parent ][2]      += $rev;
				continue;
			}
			$cost                          = $u[0] * (float) $r->qty;
			$out['rows'][ $id ]            = array( $cost, $rev - $cost );
			$out['parents'][ $parent ][0] += $cost;
			$out['parents'][ $parent ][1] += $rev - $cost;
			$out['cost']                  += $cost;
			$out['profit']                += $rev - $cost;
			$out['revenue_known']         += $rev;
			if ( 'rule' === $u[1] ) {
				$out['by_rule'] += $rev;
			}
		}
		return $out;
	}

	/** Profit for [$from, $to) in UTC, with the same filters as the sales report. */
	public static function period( $from, $to, $cc = array(), $agg = null ) {
		$agg = $agg ? $agg : SI_Sales::aggregate( $from, $to, 'variation', $cc );
		$p   = self::of( $agg['rows'] );
		$p['revenue'] = (float) $agg['totals']['revenue'];
		return $p;
	}

	/** Share of the revenue with a known cost, 0–100. */
	public static function coverage( $p ) {
		$all = $p['revenue_known'] + $p['revenue_unknown'];
		return $all > 0 ? $p['revenue_known'] / $all * 100 : 0;
	}

	/** Has the owner entered any cost price or rule at all? */
	public static function configured() {
		static $yes = null;
		if ( null === $yes ) {
			global $wpdb;
			$yes = (bool) self::rules()
				|| self::native()
				|| (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s, %s, %s) AND meta_value <> '' LIMIT 1", self::META, '_wc_cog_cost', '_alg_wc_cog_cost', '_purchase_price' ) )
				|| has_filter( 'izot_insights_cost' );
		}
		return $yes;
	}

	/**
	 * Profit per order (net revenue of the products − their cost). Orders with a product without cost price
	 * count only the products with a known cost; they are listed in “partial”.
	 *
	 * @return array [ profit => [order_id => profit], partial => [order_id => 1] ]
	 */
	public static function orders( $order_ids ) {
		global $wpdb;
		$order_ids = array_values( array_filter( array_map( 'absint', (array) $order_ids ) ) );
		$out       = array( 'profit' => array(), 'partial' => array() );
		foreach ( array_chunk( $order_ids, 500 ) as $chunk ) {
			$lines = array();
			if ( SI_Sales::has_lookup() ) {
				$in    = implode( ',', $chunk );
				$lines = $wpdb->get_results( "SELECT order_id, IF(variation_id > 0, variation_id, product_id) id, product_qty qty, product_net_revenue revenue FROM {$wpdb->prefix}wc_order_product_lookup WHERE order_id IN ($in)" ); // phpcs:ignore
			} elseif ( count( $out['profit'] ) < 1000 ) { // without the Analytics tables: read at most ~1000 orders
				foreach ( $chunk as $oid ) {
					$o = wc_get_order( $oid );
					if ( ! $o ) {
						continue;
					}
					foreach ( $o->get_items() as $it ) {
						$lines[] = (object) array( 'order_id' => $oid, 'id' => $it->get_variation_id() ? $it->get_variation_id() : $it->get_product_id(), 'qty' => $it->get_quantity(), 'revenue' => $it->get_total() );
					}
				}
			}
			foreach ( $lines as $l ) {
				$oid = (int) $l->order_id;
				$u   = self::unit( (int) $l->id );
				$out['profit'][ $oid ] = $out['profit'][ $oid ] ?? 0.0;
				if ( null === $u ) {
					$out['partial'][ $oid ] = 1;
					continue;
				}
				$out['profit'][ $oid ] += (float) $l->revenue - $u[0] * (float) $l->qty;
			}
		}
		return $out;
	}

	/**
	 * Profit per traffic source for the orders of carts created since $since (UTC).
	 *
	 * @return array [ "source|medium" => [profit, partial_orders] ]
	 */
	public static function by_source( $since, $where = '' ) {
		global $wpdb;
		$t    = SI_Install::tables();
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT source, medium, order_id FROM {$t['carts']} WHERE {$where}created_at >= %s AND status IN ('converted','recovered') AND order_id > 0", $since ) ); // phpcs:ignore
		if ( ! $rows ) {
			return array();
		}
		$p   = self::orders( wp_list_pluck( $rows, 'order_id' ) );
		$out = array();
		foreach ( $rows as $r ) {
			$k        = $r->source . '|' . $r->medium;
			$out[ $k ] = $out[ $k ] ?? array( 0.0, 0 );
			$out[ $k ][0] += $p['profit'][ (int) $r->order_id ] ?? 0;
			$out[ $k ][1] += isset( $p['partial'][ (int) $r->order_id ] ) ? 1 : 0;
		}
		return $out;
	}
}
