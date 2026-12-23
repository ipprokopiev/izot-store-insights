<?php
defined( 'ABSPATH' ) || exit;

/**
 * IZOT Insights admin – “Products” tab, incl. “Viewed but out of stock”.
 * Part of class SI_Admin (used as a trait).
 */
trait SI_Admin_Products {

	/** “Viewed but out of stock” + back-in-stock notifications. */
	private static function out_of_stock_panel( $since ) {
		global $wpdb;
		$t = SI_Install::tables();

		$waiting_total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['alerts']} WHERE status = 'waiting'" ); // phpcs:ignore
		$sent          = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t['alerts']} WHERE status = 'sent' AND notified_at >= %s", $since ) );
		$conv          = $wpdb->get_row( $wpdb->prepare(
			"SELECT COUNT(DISTINCT a.id) n, COALESCE(SUM(c.order_total), 0) v FROM {$t['alerts']} a
			 JOIN {$t['carts']} c ON c.email = a.email AND c.status IN ('converted','recovered')
			  AND c.updated_at >= a.notified_at AND c.updated_at < DATE_ADD(a.notified_at, INTERVAL 14 DAY)
			 WHERE a.status = 'sent' AND a.notified_at >= %s",
			$since
		) );

		// Candidates: viewed products in the period + products someone is waiting for.
		$views = $wpdb->get_results( $wpdb->prepare(
			"SELECT object_id id, COUNT(*) v, COUNT(DISTINCT visitor_id) u FROM {$t['pageviews']}
			 WHERE " . self::fp() . "created_at >= %s AND page_type = 'product' AND object_id > 0 GROUP BY object_id ORDER BY v DESC LIMIT 300",
			$since
		), OBJECT_K );
		$waiting = SI_Stock_Alerts::waiting_by_product();
		$ids     = array_unique( array_merge( array_keys( $views ), array_keys( $waiting ) ) );

		// Sales per month over the last 90 days (variations added to their product).
		$per_month = array();
		foreach ( SI_Sales::velocity_map( 90 ) as $id => $per_day ) {
			$vp  = wc_get_product( $id );
			$key = $vp && $vp->get_parent_id() ? $vp->get_parent_id() : $id;
			$per_month[ $key ] = ( $per_month[ $key ] ?? 0 ) + $per_day * 30;
		}

		// Which variations are people waiting for.
		$var_rows = $wpdb->get_results( "SELECT product_id, variation_id, COUNT(*) c FROM {$t['alerts']} WHERE status = 'waiting' AND variation_id > 0 GROUP BY product_id, variation_id ORDER BY c DESC" ); // phpcs:ignore
		$by_var   = array();
		foreach ( $var_rows as $vr ) {
			$v = wc_get_product( (int) $vr->variation_id );
			$by_var[ (int) $vr->product_id ][] = ( $v ? wc_get_formatted_variation( $v, true, false, false ) : '#' . (int) $vr->variation_id ) . ' – ' . (int) $vr->c;
		}

		$rows     = array();
		$excluded = array_flip( SI_Sales::excluded() );
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( isset( $excluded[ $id ] ) ) {
				continue;
			}
			$p = wc_get_product( $id );
			if ( ! $p || $p->is_in_stock() && empty( $by_var[ $id ] ) ) {
				continue; // in stock (and no variation is awaited)
			}
			$rows[] = array(
				'id'      => $id,
				'p'       => $p,
				'views'   => isset( $views[ $id ] ) ? (int) $views[ $id ]->v : 0,
				'uniq'    => isset( $views[ $id ] ) ? (int) $views[ $id ]->u : 0,
				'waiting' => $waiting[ $id ] ?? 0,
				'month'   => $per_month[ $id ] ?? 0,
			);
		}
		usort( $rows, function ( $a, $b ) {
			return ( $b['waiting'] * 5 + $b['views'] ) <=> ( $a['waiting'] * 5 + $a['views'] );
		} );

		echo '<h2>' . esc_html__( 'Viewed but out of stock', 'store-insights' ) . '</h2>';
		echo '<p class="si-muted">' . esc_html__( 'Out-of-stock products that people look at or are waiting for. Restock the top ones first – the demand is already there.', 'store-insights' ) . '</p>';
		self::cards( array(
			array( __( 'Waiting for a notification', 'store-insights' ), self::n( $waiting_total ), __( 'customers in total', 'store-insights' ) ),
			array( __( 'Notifications sent', 'store-insights' ), self::n( $sent ), __( 'in the period', 'store-insights' ) ),
			array( __( 'Orders after a notification', 'store-insights' ), self::n( $conv->n ), SI_Recovery::plain_price( $conv->v ) . ' ' . __( 'within 14 days', 'store-insights' ), null, null, __( 'Orders by the same email within 14 days of the notification.', 'store-insights' ) ),
		) );

		$out = array();
		foreach ( array_slice( $rows, 0, 30 ) as $r ) {
			list( $name, $img, $edit ) = self::product_label( $r['id'] );
			$vars  = ! empty( $by_var[ $r['id'] ] ) ? '<br><span class="si-muted">' . esc_html( implode( ' · ', array_slice( $by_var[ $r['id'] ], 0, 4 ) ) ) . '</span>' : '';
			$out[] = array(
				'<span class="si-prod">' . ( $img ? '<img src="' . esc_url( $img ) . '" alt="" width="36" height="36" loading="lazy">' : '<span class="si-prod-noimg" aria-hidden="true"></span>' )
					. '<span>' . ( $edit ? '<a href="' . esc_url( $edit ) . '">' . esc_html( $name ) . '</a>' : esc_html( $name ) ) . $vars . '</span></span>',
				self::n( $r['views'] ),
				self::n( $r['uniq'] ),
				$r['waiting'] ? '<a class="si-wait" href="' . esc_url( self::url( array( 'tab' => 'products', 'alert_product' => $r['id'] ) ) . '#si-alerts' ) . '">' . esc_html( self::n( $r['waiting'] ) ) . '</a>' : '<span class="si-muted">0</span>',
				$r['month'] > 0 ? esc_html( number_format_i18n( $r['month'], $r['month'] < 10 ? 1 : 0 ) ) : '<span class="si-muted">—</span>',
			);
		}
		self::table(
			array( __( 'Product', 'store-insights' ), __( 'Views', 'store-insights' ), __( 'Visitors', 'store-insights' ), __( 'Waiting for a notification', 'store-insights' ), __( 'Sales/month (last 90 days)', 'store-insights' ) ),
			$out,
			__( 'No out-of-stock products are being viewed or awaited in this period.', 'store-insights' )
		);
		if ( ! SI_Settings::get( 'bis_enabled' ) ) {
			echo '<p class="si-note">' . esc_html__( 'The “Notify me when available” form is turned off.', 'store-insights' ) . ' <a href="' . esc_url( self::url( array( 'tab' => 'settings', 'section' => 'stock' ) ) ) . '">' . esc_html__( 'Turn it on', 'store-insights' ) . '</a></p>';
		}
	}

	/** All “Notify me” requests: who, which product (and variation), when, status, and whether they ordered after the email. */
	private static function alerts_list() {
		global $wpdb;
		$t      = SI_Install::tables();
		$status = isset( $_GET['alerts'] ) ? sanitize_key( $_GET['alerts'] ) : 'waiting';
		$status = in_array( $status, array( 'waiting', 'sent', 'cancelled', 'all' ), true ) ? $status : 'waiting';
		$q      = isset( $_GET['alert_q'] ) ? sanitize_text_field( wp_unslash( $_GET['alert_q'] ) ) : '';
		$pid    = isset( $_GET['alert_product'] ) ? absint( $_GET['alert_product'] ) : 0;
		$page   = isset( $_GET['apage'] ) ? max( 1, absint( $_GET['apage'] ) ) : 1;
		$per    = 30;

		$counts = wp_list_pluck( $wpdb->get_results( "SELECT status, COUNT(*) n FROM {$t['alerts']} GROUP BY status", OBJECT_K ), 'n' ); // phpcs:ignore
		$where  = array( '1=1' );
		$args   = array();
		if ( 'all' !== $status ) {
			$where[] = 'a.status = %s';
			$args[]  = $status;
		}
		if ( $pid ) {
			$where[] = 'a.product_id = %d';
			$args[]  = $pid;
		}
		if ( '' !== $q ) {
			$ids     = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product' AND post_title LIKE %s LIMIT 200", '%' . $wpdb->esc_like( $q ) . '%' ) );
			$where[] = '( a.email LIKE %s' . ( $ids ? ' OR a.product_id IN (' . implode( ',', array_map( 'intval', $ids ) ) . ')' : '' ) . ' )';
			$args[]  = '%' . $wpdb->esc_like( $q ) . '%';
		}
		$sql_where = implode( ' AND ', $where );
		$total     = (int) $wpdb->get_var( $args ? $wpdb->prepare( "SELECT COUNT(*) FROM {$t['alerts']} a WHERE $sql_where", $args ) : "SELECT COUNT(*) FROM {$t['alerts']} a WHERE $sql_where" ); // phpcs:ignore
		$rows      = $wpdb->get_results( $wpdb->prepare(
			"SELECT a.*, EXISTS (SELECT 1 FROM {$t['carts']} c WHERE c.email = a.email AND a.email <> '' AND c.status IN ('converted','recovered')
			   AND a.notified_at IS NOT NULL AND c.updated_at >= a.notified_at AND c.updated_at < DATE_ADD(a.notified_at, INTERVAL 14 DAY)) ordered
			 FROM {$t['alerts']} a WHERE $sql_where ORDER BY a.created_at DESC LIMIT %d OFFSET %d", // phpcs:ignore
			array_merge( $args, array( $per, ( $page - 1 ) * $per ) )
		) );

		$base = array( 'tab' => 'products', 'alerts' => $status, 'alert_product' => $pid ?: null, 'alert_q' => $q ?: null );
		echo '<section id="si-alerts" class="si-alerts"><h2>' . esc_html__( '“Notify me” requests', 'store-insights' ) . '</h2>';
		echo '<p class="si-muted">' . esc_html__( 'Customers who left their email on an out-of-stock product. When the product is back in stock they get an email automatically.', 'store-insights' ) . '</p>';
		if ( isset( $_GET['si_alert_deleted'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'The request was deleted.', 'store-insights' ) . '</p></div>';
		}
		$labels = array( 'waiting' => __( 'Waiting', 'store-insights' ), 'sent' => __( 'Sent', 'store-insights' ), 'cancelled' => __( 'Cancelled', 'store-insights' ), 'all' => __( 'All', 'store-insights' ) );
		echo '<div class="si-alerts-tools"><div class="si-status-pills">';
		foreach ( $labels as $k => $label ) {
			$n = 'all' === $k ? array_sum( array_map( 'intval', $counts ) ) : (int) ( $counts[ $k ] ?? 0 );
			printf( '<a href="%s" class="si-pill%s">%s <span class="si-pill-num">%s</span></a>', esc_url( self::url( array_merge( $base, array( 'alerts' => $k ) ) ) . '#si-alerts' ), $k === $status ? ' is-current' : '', esc_html( $label ), esc_html( self::n( $n ) ) );
		}
		echo '</div><form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '#si-alerts" class="si-alerts-search"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><input type="hidden" name="tab" value="products"><input type="hidden" name="alerts" value="' . esc_attr( $status ) . '">';
		echo '<input type="search" name="alert_q" value="' . esc_attr( $q ) . '" placeholder="' . esc_attr__( 'Email or product…', 'store-insights' ) . '" aria-label="' . esc_attr__( 'Email or product…', 'store-insights' ) . '"><button class="button">' . esc_html__( 'Search', 'store-insights' ) . '</button></form></div>';
		if ( $pid ) {
			$pp = wc_get_product( $pid );
			/* translators: %s: product name */
			echo '<p class="si-cc-note">' . esc_html( sprintf( __( 'Only: %s', 'store-insights' ), $pp ? wp_strip_all_tags( $pp->get_name() ) : '#' . $pid ) ) . ' <a class="si-cc-clear" href="' . esc_url( self::url( array_merge( $base, array( 'alert_product' => null ) ) ) . '#si-alerts' ) . '" aria-label="' . esc_attr__( 'Show all', 'store-insights' ) . '">&times;</a></p>';
		}

		$out = array();
		foreach ( $rows as $r ) {
			$prod  = wc_get_product( (int) $r->product_id );
			$name  = $prod ? wp_strip_all_tags( $prod->get_name() ) : '#' . (int) $r->product_id;
			$var   = $r->variation_id ? wc_get_product( (int) $r->variation_id ) : null;
			$vname = $var ? wc_get_formatted_variation( $var, true, false, false ) : '';
			$stock = $var ? $var : $prod;
			if ( 'sent' === $r->status ) {
				$st = '<span class="si-status si-status-recovered">' . esc_html__( 'Sent', 'store-insights' ) . '</span><br><span class="si-muted">' . esc_html( wp_date( 'j M Y, H:i', self::gmt_ts( $r->notified_at ) ) ) . '</span>' . ( $r->ordered ? '<br><strong class="si-ok">✓ ' . esc_html__( 'ordered after it', 'store-insights' ) . '</strong>' : '' );
			} elseif ( 'cancelled' === $r->status ) {
				$st = '<span class="si-status si-status-lost">' . esc_html__( 'Cancelled', 'store-insights' ) . '</span>';
			} else {
				$st = '<span class="si-status si-status-active">' . esc_html__( 'Waiting', 'store-insights' ) . '</span>' . ( $stock && $stock->is_in_stock() ? '<br><span class="si-muted">' . esc_html__( 'back in stock – the email goes out within minutes', 'store-insights' ) . '</span>' : '' );
			}
			$del   = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(' . esc_attr( wp_json_encode( __( 'Delete this request? The customer will not get an email.', 'store-insights' ) ) ) . ')"><input type="hidden" name="action" value="si_alert_delete"><input type="hidden" name="id" value="' . (int) $r->id . '">' . wp_nonce_field( 'si_alert_delete', '_wpnonce', true, false ) . '<button type="submit" class="button-link si-error">' . esc_html__( 'Delete', 'store-insights' ) . '</button></form>';
			$out[] = array(
				( $r->country ? SI_Geo::flag( $r->country ) . ' ' : '' ) . '<a href="mailto:' . esc_attr( $r->email ) . '">' . esc_html( $r->email ) . '</a>' . ( $r->user_id ? ' <span class="si-tag">' . esc_html__( 'customer', 'store-insights' ) . '</span>' : '' ),
				( $prod ? '<a href="' . esc_url( get_edit_post_link( $prod->get_id() ) ) . '">' . esc_html( $name ) . '</a>' : esc_html( $name ) ) . ( $vname ? '<br><span class="si-muted">' . esc_html( $vname ) . '</span>' : '' ),
				esc_html( wp_date( 'j M Y, H:i', self::gmt_ts( $r->created_at ) ) ) . '<br><span class="si-muted">' . esc_html( sprintf( /* translators: %s: time */ __( '%s ago', 'store-insights' ), human_time_diff( self::gmt_ts( $r->created_at ) ) ) ) . '</span>',
				$st,
				$del,
			);
		}
		self::table( array( __( 'Email', 'store-insights' ), __( 'Product', 'store-insights' ), __( 'Requested', 'store-insights' ), __( 'Status', 'store-insights' ), '' ), $out, __( 'No requests here.', 'store-insights' ) );
		$pages = (int) ceil( $total / $per );
		if ( $pages > 1 ) {
			echo '<p class="si-alerts-pager">';
			if ( $page > 1 ) {
				echo '<a class="button" href="' . esc_url( self::url( array_merge( $base, array( 'apage' => $page - 1 ) ) ) . '#si-alerts' ) . '">&larr; ' . esc_html__( 'Previous', 'store-insights' ) . '</a> ';
			}
			/* translators: 1: page, 2: pages */
			echo '<span class="si-muted">' . esc_html( sprintf( __( 'Page %1$d of %2$d', 'store-insights' ), $page, $pages ) ) . '</span>';
			if ( $page < $pages ) {
				echo ' <a class="button" href="' . esc_url( self::url( array_merge( $base, array( 'apage' => $page + 1 ) ) ) . '#si-alerts' ) . '">' . esc_html__( 'Next', 'store-insights' ) . ' &rarr;</a>';
			}
			echo '</p>';
		}
		echo '</section>';
	}

	public static function alert_delete() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'store-insights' ) );
		}
		check_admin_referer( 'si_alert_delete' );
		global $wpdb;
		$wpdb->delete( SI_Install::tables()['alerts'], array( 'id' => absint( $_POST['id'] ?? 0 ) ) );
		$back = wp_get_referer() ? wp_get_referer() : self::url( array( 'tab' => 'products' ) );
		wp_safe_redirect( add_query_arg( 'si_alert_deleted', 1, remove_query_arg( 'si_alert_deleted', $back ) ) . '#si-alerts' );
		exit;
	}

	private static function tab_products( $days ) {
		global $wpdb;
		$t     = SI_Install::tables();
		$since = self::since( $days );

		echo '<section class="si-panel" id="si-product-traffic"></section>';
		self::product_funnel( $since );
		self::out_of_stock_panel( $since );
		self::alerts_list();
		self::linked_panel();

		// Колко пъти продуктът е бил в количка и в поръчка.
		$blobs = $wpdb->get_results( $wpdb->prepare(
			"SELECT items, status FROM {$t['carts']} WHERE " . self::fc() . "created_at >= %s ORDER BY id DESC LIMIT 5000",
			$since
		) );
		$in_cart = array();
		$ordered = array();
		foreach ( $blobs as $b ) {
			$items = json_decode( (string) $b->items, true );
			$seen  = array();
			foreach ( is_array( $items ) ? $items : array() as $it ) {
				$pid = (int) $it['product_id'];
				if ( isset( $seen[ $pid ] ) ) {
					continue;
				}
				$seen[ $pid ]      = true;
				$in_cart[ $pid ]   = ( $in_cart[ $pid ] ?? 0 ) + 1;
				if ( in_array( $b->status, array( 'converted', 'recovered' ), true ) ) {
					$ordered[ $pid ] = ( $ordered[ $pid ] ?? 0 ) + 1;
				}
			}
		}

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT object_id, COUNT(*) views, COUNT(DISTINCT visitor_id) uniq FROM {$t['pageviews']}
			 WHERE created_at >= %s AND page_type = 'product' AND object_id > 0
			 GROUP BY object_id ORDER BY views DESC LIMIT 50",
			$since
		) );
		$out = array();
		$excluded = array_flip( SI_Sales::excluded() );
		foreach ( $rows as $r ) {
			$pid   = (int) $r->object_id;
			if ( isset( $excluded[ $pid ] ) ) {
				continue;
			}
			$carts = $in_cart[ $pid ] ?? 0;
			$rate  = $r->uniq ? round( $carts / $r->uniq * 100, 1 ) : 0;
			$out[] = array(
				'<a href="' . esc_url( get_permalink( $pid ) ) . '" target="_blank" rel="noopener">' . esc_html( get_the_title( $pid ) ) . '</a>',
				self::n( $r->views ),
				self::n( $r->uniq ),
				self::n( $carts ),
				self::n( $ordered[ $pid ] ?? 0 ),
				'<span class="si-meter"><span style="width:' . esc_attr( min( 100, $rate ) ) . '%"></span></span> ' . esc_html( number_format_i18n( $rate, 1 ) ) . '%',
			);
		}
		echo __( '<h2>Most viewed products</h2><p class="si-muted">“Add to cart” shows what share of viewers put the product in the cart. A low share with many views often means a problem with the price, photos or stock.</p>', 'store-insights' );
		self::table( array( __( 'Product', 'store-insights' ), __( 'Views', 'store-insights' ), __( 'Visitors', 'store-insights' ), __( 'In cart', 'store-insights' ), __( 'Ordered', 'store-insights' ), __( 'Add to cart', 'store-insights' ) ), $out, __( 'No data yet. Product views are recorded from version 1.3.', 'store-insights' ) );

		echo '<div class="si-grid"><div>';
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT object_id, COUNT(*) views, COUNT(DISTINCT visitor_id) uniq FROM {$t['pageviews']}
			 WHERE created_at >= %s AND page_type = 'category' AND object_id > 0
			 GROUP BY object_id ORDER BY views DESC LIMIT 20",
			$since
		) );
		$out = array();
		foreach ( $rows as $r ) {
			$term  = get_term( (int) $r->object_id );
			$name  = $term && ! is_wp_error( $term ) ? $term->name : '#' . (int) $r->object_id;
			$link  = $term && ! is_wp_error( $term ) ? get_term_link( $term ) : '';
			$out[] = array(
				$link && ! is_wp_error( $link ) ? '<a href="' . esc_url( $link ) . '" target="_blank" rel="noopener">' . esc_html( $name ) . '</a>' : esc_html( $name ),
				self::n( $r->views ),
				self::n( $r->uniq ),
			);
		}
		echo __( '<h2>Categories</h2>', 'store-insights' );
		self::table( array( __( 'Category', 'store-insights' ), __( 'Views', 'store-insights' ), __( 'Visitors', 'store-insights' ) ), $out );
		echo '</div><div>';

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT LOWER(search) q, COUNT(*) c, COUNT(DISTINCT visitor_id) v,
			        SUBSTRING_INDEX(GROUP_CONCAT(search_results ORDER BY created_at DESC), ',', 1) found FROM {$t['pageviews']}
			 WHERE created_at >= %s AND search <> '' GROUP BY q ORDER BY c DESC LIMIT 30",
			$since
		) );
		$out = array();
		foreach ( $rows as $r ) {
			$out[] = array(
				'<a href="' . esc_url( add_query_arg( array( 's' => $r->q, 'post_type' => 'product' ), home_url( '/' ) ) ) . '" target="_blank" rel="noopener">' . esc_html( $r->q ) . '</a>',
				self::n( $r->c ),
				self::n( $r->v ),
				'-1' === (string) $r->found || null === $r->found ? '<span class="si-muted">—</span>' : ( '0' === (string) $r->found ? '<span class="si-zero">0</span>' : self::n( $r->found ) ),
			);
		}
		echo __( '<h2>What people search for on the site</h2>', 'store-insights' );
		self::table( array( __( 'Search', 'store-insights' ), __( 'Times', 'store-insights' ), __( 'Visitors', 'store-insights' ), __( 'Results', 'store-insights' ) ), $out, __( 'No searches for the period.', 'store-insights' ) );
		echo '</div></div>';

		// Търсения без резултат – директни идеи за продукти, синоними и пренасочвания.
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT LOWER(search) q, COUNT(*) c, COUNT(DISTINCT visitor_id) v, MAX(created_at) last FROM {$t['pageviews']}
			 WHERE " . self::fp() . "created_at >= %s AND search <> '' AND search_results = 0 GROUP BY q ORDER BY c DESC, last DESC LIMIT 40",
			$since
		) );
		$out = array();
		foreach ( $rows as $r ) {
			$out[] = array(
				'<strong>' . esc_html( $r->q ) . '</strong>',
				self::n( $r->c ),
				self::n( $r->v ),
				esc_html( __( 'ago ', 'store-insights' ) . human_time_diff( self::gmt_ts( $r->last ) ) ),
				'<a href="' . esc_url( add_query_arg( array( 's' => $r->q, 'post_type' => 'product' ), home_url( '/' ) ) ) . __( '" target="_blank" rel="noopener">check</a>', 'store-insights' ),
			);
		}
		echo __( '<h2>Searches without results</h2><p class="si-muted">People searched for this on the site and found nothing. Options: add the product, put the word (or a synonym or Latin spelling) in the title or description of the related product, or create a redirect to a suitable category.</p>', 'store-insights' );
		self::table( array( __( 'Search', 'store-insights' ), __( 'Times', 'store-insights' ), __( 'Visitors', 'store-insights' ), __( 'Last', 'store-insights' ), '' ), $out, __( 'No searches without results for the period – or no data yet (the number of results is recorded from version 2.6).', 'store-insights' ) );
	}
}
