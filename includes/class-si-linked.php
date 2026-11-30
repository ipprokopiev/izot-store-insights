<?php
defined( 'ABSPATH' ) || exit;

/**
 * Up-sells and cross-sells with an AI assistant:
 *  - batch(): a JSON with products to link, what customers really buy together, and the catalog to choose from;
 *  - import(): reads the AI reply and saves the links (only real products, never the product itself).
 */
class SI_Linked {

	const MAX = 4; // links of each kind per product

	/** Published parent products (no variations). */
	private static function base_query( $extra = array() ) {
		return array_merge( array( 'post_type' => 'product', 'post_status' => 'publish', 'fields' => 'ids', 'posts_per_page' => -1, 'no_found_rows' => true ), $extra );
	}

	/** How many products have / lack up-sells and cross-sells. */
	public static function counts() {
		global $wpdb;
		$all = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status = 'publish'" );
		$has = function ( $key ) use ( $wpdb ) {
			return (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
				 WHERE p.post_type = 'product' AND p.post_status = 'publish' AND m.meta_value NOT IN ('', 'a:0:{}')",
				$key
			) );
		};
		return array( 'all' => $all, 'up' => $has( '_upsell_ids' ), 'cross' => $has( '_crosssell_ids' ) );
	}

	/** Products for the next batch: by default those missing either kind of link; best sellers first. */
	private static function targets( $mode, $limit ) {
		global $wpdb;
		$missing = '';
		if ( 'missing' === $mode ) {
			$missing = "AND ( NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} u WHERE u.post_id = p.ID AND u.meta_key = '_upsell_ids' AND u.meta_value NOT IN ('', 'a:0:{}'))
			              OR NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} c WHERE c.post_id = p.ID AND c.meta_key = '_crosssell_ids' AND c.meta_value NOT IN ('', 'a:0:{}')) )";
		}
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
			"SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = 'total_sales'
			 WHERE p.post_type = 'product' AND p.post_status = 'publish' {$missing}
			 ORDER BY CAST(COALESCE(s.meta_value, 0) AS UNSIGNED) DESC, p.ID DESC LIMIT %d", // phpcs:ignore
			$limit
		) ) );
	}

	/** Products bought in the same order as each target (from WooCommerce Analytics tables). */
	private static function bought_together( $ids ) {
		global $wpdb;
		$out = array();
		if ( ! $ids || ! SI_Sales::has_lookup() ) {
			return $out;
		}
		$in   = implode( ',', array_map( 'intval', $ids ) );
		$rows = $wpdb->get_results(
			"SELECT a.product_id src, b.product_id id, COUNT(DISTINCT a.order_id) n
			 FROM {$wpdb->prefix}wc_order_product_lookup a JOIN {$wpdb->prefix}wc_order_product_lookup b ON b.order_id = a.order_id AND b.product_id <> a.product_id
			 WHERE a.product_id IN ($in) GROUP BY a.product_id, b.product_id ORDER BY n DESC" // phpcs:ignore
		);
		foreach ( $rows as $r ) {
			if ( count( $out[ $r->src ] ?? array() ) < 8 ) {
				$out[ $r->src ][] = array( 'id' => (int) $r->id, 'orders' => (int) $r->n );
			}
		}
		return $out;
	}

	private static function cat( WC_Product $p ) {
		$names = wc_get_product_terms( $p->get_id(), 'product_cat', array( 'fields' => 'names' ) );
		return $names ? implode( ' / ', array_slice( $names, 0, 2 ) ) : '';
	}

	private static function price( WC_Product $p ) {
		return (float) wc_get_price_to_display( $p );
	}

	public static function batch( $mode, $limit ) {
		$ids     = self::targets( $mode, $limit );
		$together = self::bought_together( $ids );
		$items   = array();
		foreach ( $ids as $id ) {
			$p = wc_get_product( $id );
			if ( ! $p ) {
				continue;
			}
			$attrs = array();
			foreach ( $p->get_attributes() as $a ) {
				if ( $a->get_visible() ) {
					$attrs[] = wc_attribute_label( $a->get_name() ) . ': ' . ( $a->is_taxonomy() ? implode( ', ', wc_get_product_terms( $id, $a->get_name(), array( 'fields' => 'names' ) ) ) : implode( ', ', $a->get_options() ) );
				}
			}
			$items[] = array(
				'id'              => $id,
				'name'            => wp_strip_all_tags( $p->get_name() ),
				'category'        => self::cat( $p ),
				'price'           => self::price( $p ),
				'in_stock'        => $p->is_in_stock(),
				'about'           => trim( mb_substr( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $p->get_short_description() ? $p->get_short_description() : $p->get_description() ) ), 0, 400 ) ),
				'attributes'      => $attrs,
				'bought_together' => $together[ $id ] ?? array(),
				'current'         => array( 'upsells' => array_values( array_map( 'intval', $p->get_upsell_ids() ) ), 'cross_sells' => array_values( array_map( 'intval', $p->get_cross_sell_ids() ) ) ),
				'upsells'         => array(),
				'cross_sells'     => array(),
			);
		}
		// The catalog the AI may choose from – short, so even a big shop fits.
		$catalog = array();
		foreach ( get_posts( self::base_query( array( 'posts_per_page' => 1500, 'orderby' => 'ID', 'order' => 'ASC' ) ) ) as $cid ) {
			$p = wc_get_product( $cid );
			if ( $p ) {
				$catalog[] = array( 'id' => (int) $cid, 'name' => wp_strip_all_tags( $p->get_name() ), 'category' => self::cat( $p ), 'price' => self::price( $p ), 'in_stock' => $p->is_in_stock() );
			}
		}
		return array(
			'format'       => 'izot-linked-products',
			'version'      => 1,
			'shop'         => get_bloginfo( 'name' ),
			'currency'     => get_woocommerce_currency(),
			'instructions' => sprintf(
				/* translators: %d: maximum number of links */
				__( 'For EACH product in “items” fill in “upsells” and “cross_sells” with up to %d product ids from “catalog”. Up-sells: a better or more expensive alternative of the same kind that the customer could buy instead (same category, similar use, usually a higher price). Cross-sells: products that complement it and are bought in addition (for a filament – glue, nozzles, a dryer, a build plate, other colours of the same material). Use “bought_together” first – these are real orders of the shop. Never use the product itself, use only ids that exist in “catalog”, prefer products in stock. Keep “id” of every item unchanged. Reply only with this JSON, in the same structure.', 'store-insights' ),
				self::MAX
			),
			'items'        => $items,
			'catalog'      => $catalog,
		);
	}

	/**
	 * Reads the AI reply (also wrapped in ```json or with text around it) WITHOUT saving: returns the plan
	 * [ 'rows' => [ id, name, up_old, up_new, cross_old, cross_new, notes, changed ], 'skipped' => n, 'notes' => [] ] or WP_Error.
	 */
	public static function plan( $text, $replace = false ) {
		$text = preg_replace( '/^\xEF\xBB\xBF|```(?:json)?/i', '', (string) $text );
		$s    = strcspn( $text, '[{' );
		$e    = max( (int) strrpos( $text, '}' ), (int) strrpos( $text, ']' ) );
		$data = $e > $s ? json_decode( substr( $text, $s, $e - $s + 1 ), true ) : null;
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'json', __( 'The file could not be read as JSON.', 'store-insights' ) );
		}
		$items = isset( $data['items'] ) ? $data['items'] : ( array_keys( $data ) === range( 0, count( $data ) - 1 ) ? $data : array() );
		$rows  = array();
		$skip  = 0;
		$notes = array();
		foreach ( (array) $items as $it ) {
			$id = is_array( $it ) ? absint( $it['id'] ?? 0 ) : 0;
			$p  = $id ? wc_get_product( $id ) : null;
			if ( ! $p || ! current_user_can( 'edit_post', $id ) ) {
				if ( $id ) {
					/* translators: %d: product id */
					$notes[] = sprintf( __( 'Product #%d not found – skipped.', 'store-insights' ), $id );
				}
				$skip++;
				continue;
			}
			$bad   = array();
			$valid = function ( $list ) use ( $id, &$bad ) {
				$ok = array();
				foreach ( (array) $list as $v ) {
					$v  = is_array( $v ) ? ( $v['id'] ?? 0 ) : $v;
					$x  = absint( $v );
					$pp = $x ? wc_get_product( $x ) : null;
					if ( ! $pp || $x === $id || 'publish' !== get_post_status( $pp->get_parent_id() ? $pp->get_parent_id() : $x ) ) {
						if ( $x && $x !== $id ) {
							$bad[] = $x;
						}
						continue;
					}
					$ok[] = $pp->get_parent_id() ? $pp->get_parent_id() : $x; // a variation links to its product
				}
				return array_values( array_unique( $ok ) );
			};
			// The AI may fill another spelling of the key and leave the template’s empty one – take the filled one.
			$pick  = function ( $keys ) use ( $it ) {
				foreach ( $keys as $k ) {
					if ( ! empty( $it[ $k ] ) ) {
						return $it[ $k ];
					}
				}
				return array();
			};
			$up      = $valid( $pick( array( 'upsells', 'up_sells', 'upsell_ids', 'upsell' ) ) );
			$cross   = $valid( $pick( array( 'cross_sells', 'crosssells', 'cross_sell_ids', 'crosssell_ids' ) ) );
			$up_old  = array_values( array_map( 'intval', $p->get_upsell_ids() ) );
			$cr_old  = array_values( array_map( 'intval', $p->get_cross_sell_ids() ) );
			if ( ! $up && ! $cross ) {
				$skip++;
				continue;
			}
			// Only the kinds the AI filled in change – an empty list never wipes existing links.
			$up_new = $up ? array_slice( $replace ? $up : array_values( array_unique( array_merge( $up_old, $up ) ) ), 0, 12 ) : $up_old;
			$cr_new = $cross ? array_slice( $replace ? $cross : array_values( array_unique( array_merge( $cr_old, $cross ) ) ), 0, 12 ) : $cr_old;
			$rows[] = array(
				'id'        => $id,
				'name'      => wp_strip_all_tags( $p->get_name() ),
				'up_old'    => $up_old,
				'up_new'    => $up_new,
				'cross_old' => $cr_old,
				'cross_new' => $cr_new,
				'bad'       => array_values( array_unique( $bad ) ),
				'changed'   => $up_new !== $up_old || $cr_new !== $cr_old,
			);
		}
		return array( 'rows' => $rows, 'skipped' => $skip, 'notes' => array_values( array_unique( $notes ) ), 'replace' => (bool) $replace );
	}

	/** Saves the chosen rows of a plan. Returns the number of products changed. */
	public static function apply( $plan, $ids ) {
		$ids = array_map( 'intval', (array) $ids );
		$n   = 0;
		foreach ( $plan['rows'] as $r ) {
			if ( ! in_array( (int) $r['id'], $ids, true ) || ! current_user_can( 'edit_post', $r['id'] ) ) {
				continue;
			}
			$p = wc_get_product( $r['id'] );
			if ( ! $p ) {
				continue;
			}
			$p->set_upsell_ids( $r['up_new'] );
			$p->set_cross_sell_ids( $r['cross_new'] );
			$p->save();
			$n++;
		}
		return $n;
	}
}
