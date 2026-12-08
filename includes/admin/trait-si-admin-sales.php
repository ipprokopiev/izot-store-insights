<?php
defined( 'ABSPATH' ) || exit;

/**
 * IZOT Insights admin – “Sales” tab, stock forecast and excluded products.
 * Part of class SI_Admin (used as a trait).
 */
trait SI_Admin_Sales {

	/** Собствен период от адреса (?from=2026-10-01&to=2026-10-31) – в часовата зона на сайта. */
	private static function custom_range() {
		$from = isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '';
		$to   = isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : '';
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) ) {
			return null;
		}
		try {
			$a = new DateTime( $from . ' 00:00:00', wp_timezone() );
			$b = new DateTime( $to . ' 00:00:00', wp_timezone() );
		} catch ( Exception $e ) {
			return null;
		}
		if ( $a > $b ) {
			list( $a, $b ) = array( $b, $a );
		}
		$b->modify( '+1 day' ); // „до“ включва целия ден
		return array(
			'from'     => $a->getTimestamp(),
			'to'       => min( $b->getTimestamp(), time() + DAY_IN_SECONDS ),
			'from_ymd' => $a->format( 'Y-m-d' ),
			'to_ymd'   => ( clone $b )->modify( '-1 day' )->format( 'Y-m-d' ),
		);
	}

	private static function product_label( $id ) {
		$p = wc_get_product( $id );
		if ( ! $p ) {
			return array( __( 'Deleted product #', 'store-insights' ) . (int) $id, '', '' );
		}
		$img = $p->get_image_id() ? wp_get_attachment_image_url( $p->get_image_id(), 'thumbnail' ) : '';
		if ( ! $img && $p->get_parent_id() ) {
			$parent = wc_get_product( $p->get_parent_id() );
			$img    = $parent && $parent->get_image_id() ? wp_get_attachment_image_url( $parent->get_image_id(), 'thumbnail' ) : '';
		}
		return array( wp_strip_all_tags( $p->get_name() ), $img, get_edit_post_link( $p->get_parent_id() ? $p->get_parent_id() : $p->get_id() ) );
	}

	private static function tab_sales( $days ) {
		$custom = self::custom_range();
		if ( $custom ) {
			$from = $custom['from'];
			$to   = $custom['to'];
		} else {
			$from = strtotime( self::since( $days ) . ' UTC' );
			$to   = time() + 60;
		}
		$len   = max( HOUR_IN_SECONDS, $to - $from );
		$g     = function ( $ts ) {
			return gmdate( 'Y-m-d H:i:s', $ts );
		};
		$by    = isset( $_GET['by'] ) && 'variation' === $_GET['by'] ? 'variation' : 'product';
		$sort  = isset( $_GET['sort'] ) && in_array( $_GET['sort'], array( 'revenue', 'profit' ), true ) ? sanitize_key( $_GET['sort'] ) : 'qty';
		$cc    = self::cc_codes();
		$cur   = SI_Sales::aggregate( $g( $from ), $g( $to ), $by, $cc );
		$prev  = SI_Sales::aggregate( $g( $from - $len ), $g( $from ), $by, $cc );
		$ct    = $cur['totals'];
		$pt    = $prev['totals'];
		$cost  = SI_Profit::configured();
		$same  = 'variation' === $by; // the rows are already per variation – no second query
		$pf    = $cost ? SI_Profit::period( $g( $from ), $g( $to ), $cc, $same ? $cur : null ) : null;
		$ppf   = $cost ? SI_Profit::period( $g( $from - $len ), $g( $from ), $cc, $same ? $prev : null ) : null;
		$prof  = $pf ? ( 'variation' === $by ? $pf['rows'] : $pf['parents'] ) : array();
		if ( ! $cost && 'profit' === $sort ) {
			$sort = 'revenue';
		}

		if ( 'orders' === $cur['source'] ) {
			echo __( '<p class="si-note">The WooCommerce Analytics tables are missing, so orders are read directly (up to 5000 for the period). For faster work enable WooCommerce → Analytics.</p>', 'store-insights' );
		}

		$range_label = wp_date( 'j M Y', $from ) . ' – ' . wp_date( 'j M Y', min( $to, time() ) );
		echo __( '<p class="si-sales-range">Period: <strong>', 'store-insights' ) . esc_html( $range_label ) . __( '</strong> <span class="si-muted">· compared with ', 'store-insights' ) . esc_html( wp_date( 'j M', $from - $len ) . ' – ' . wp_date( 'j M Y', $from - 1 ) ) . '</span></p>';

		self::cards( array(
			array( __( 'Units sold', 'store-insights' ), self::n( $ct['qty'] ), '', self::delta( $ct['qty'], $pt['qty'] ), null, __( 'Sum of the quantities in orders with status “Processing” and “Completed”', 'store-insights' ) . ( SI_Settings::get( 'sales_onhold' ) ? __( ' and “On hold”', 'store-insights' ) : '' ) . '.' ),
			array( __( 'Orders', 'store-insights' ), self::n( $ct['orders'] ), '', self::delta( $ct['orders'], $pt['orders'] ), null, __( 'Orders that contain at least one of the shown (not excluded) products.', 'store-insights' ) ),
			array( __( 'Net revenue', 'store-insights' ), wc_price( $ct['revenue'] ), '', self::delta( $ct['revenue'], $pt['revenue'] ), null, __( 'Excluding VAT and shipping, after discounts. Excluded products are not counted.', 'store-insights' ) ),
			$pf
				? array( __( 'Gross profit', 'store-insights' ), wc_price( $pf['profit'] ), $pf['revenue_known'] > 0 ? sprintf( /* translators: %s: margin in percent */ __( 'margin %s%%', 'store-insights' ), number_format_i18n( $pf['profit'] / $pf['revenue_known'] * 100, 1 ) ) : '', self::delta( $pf['profit'], $ppf['profit'] ), null, sprintf( /* translators: %s: percent */ __( 'Net revenue minus the cost price of the products. Shipping, payment fees and ads are not subtracted. Cost price is known for %s%% of the revenue.', 'store-insights' ), number_format_i18n( SI_Profit::coverage( $pf ) ) ) )
				: array( __( 'Products sold', 'store-insights' ), self::n( $ct['products'] ), 'variation' === $by ? __( 'variations', 'store-insights' ) : __( 'different products', 'store-insights' ) ),
		) );

		// Управление: подредба, групиране, изключени.
		$link = function ( $args ) {
			return esc_url( add_query_arg( array_merge( $args, array( 'paged' => false ) ) ) );
		};
		echo '<div class="si-sales-controls">';
		echo __( '<div class="si-segment si-segment-sm" role="group" aria-label="Sorting"><span class="si-seg-label">Sort by</span>', 'store-insights' );
		printf( __( '<a href="%s" class="%s">units</a>', 'store-insights' ), $link( array( 'sort' => 'qty' ) ), 'qty' === $sort ? 'is-current' : '' ); // phpcs:ignore
		printf( __( '<a href="%s" class="%s">revenue</a>', 'store-insights' ), $link( array( 'sort' => 'revenue' ) ), 'revenue' === $sort ? 'is-current' : '' ); // phpcs:ignore
		if ( $cost ) {
			printf( __( '<a href="%s" class="%s">profit</a>', 'store-insights' ), $link( array( 'sort' => 'profit' ) ), 'profit' === $sort ? 'is-current' : '' ); // phpcs:ignore
		}
		echo __( '</div><div class="si-segment si-segment-sm" role="group" aria-label="Grouping"><span class="si-seg-label">Show</span>', 'store-insights' );
		printf( __( '<a href="%s" class="%s">products</a>', 'store-insights' ), $link( array( 'by' => 'product' ) ), 'product' === $by ? 'is-current' : '' ); // phpcs:ignore
		printf( __( '<a href="%s" class="%s">variations separately</a>', 'store-insights' ), $link( array( 'by' => 'variation' ) ), 'variation' === $by ? 'is-current' : '' ); // phpcs:ignore
		echo '</div></div>';

		self::exclusions_panel();
		self::cost_panel( $pf, $by );

		// Таблица
		$rows = array_values( (array) $cur['rows'] );
		usort( $rows, function ( $a, $b ) use ( $sort, $prof ) {
			if ( 'profit' === $sort ) {
				$pa = isset( $prof[ $a->id ] ) && empty( $prof[ $a->id ][2] ) ? $prof[ $a->id ][1] : -INF; // unknown cost goes last
				$pb = isset( $prof[ $b->id ] ) && empty( $prof[ $b->id ][2] ) ? $prof[ $b->id ][1] : -INF;
				return $pb <=> $pa ?: (float) $b->revenue <=> (float) $a->revenue;
			}
			return 'revenue' === $sort ? ( (float) $b->revenue <=> (float) $a->revenue ) : ( (float) $b->qty <=> (float) $a->qty ?: (float) $b->revenue <=> (float) $a->revenue );
		} );
		$per   = self::per_page( 30 );
		$paged = self::paged();
		$total = count( $rows );
		$top   = $rows ? max( 0.01, (float) $ct['revenue'] ) : 1;
		$out   = array();
		foreach ( array_slice( $rows, ( $paged - 1 ) * $per, $per ) as $i => $r ) {
			list( $name, $img, $edit ) = self::product_label( $r->id );
			$was   = isset( $prev['rows'][ $r->id ] ) ? (float) $prev['rows'][ $r->id ]->qty : 0;
			$d     = self::delta( (float) $r->qty, $was );
			$share = $ct['revenue'] > 0 ? (float) $r->revenue / $top * 100 : 0;
			$money = '';
			if ( $cost ) {
				$pr    = $prof[ $r->id ] ?? null;
				$full  = $pr && empty( $pr[2] ); // every variation of the product has a cost price
				$money = $full
					? '<span class="' . ( $pr[1] < 0 ? 'si-error' : '' ) . '">' . wc_price( $pr[1] ) . '</span><br><span class="si-muted">' . esc_html( (float) $r->revenue > 0 ? number_format_i18n( $pr[1] / (float) $r->revenue * 100, 1 ) . '%' : '' ) . '</span>'
					: '<a class="si-muted" href="' . esc_url( (string) get_edit_post_link( (int) ( wp_get_post_parent_id( $r->id ) ? wp_get_post_parent_id( $r->id ) : $r->id ) ) ) . '" title="' . esc_attr__( 'Add the cost price in the product', 'store-insights' ) . '">' . esc_html__( 'no cost price', 'store-insights' ) . '</a>';
			}
			$out[] = array(
				'<span class="si-rank">' . ( ( $paged - 1 ) * $per + $i + 1 ) . '</span>',
				'<span class="si-prod">' . ( $img ? '<img src="' . esc_url( $img ) . '" alt="" width="36" height="36" loading="lazy">' : '<span class="si-prod-noimg" aria-hidden="true"></span>' )
					. ( $edit ? '<a href="' . esc_url( $edit ) . '">' . esc_html( $name ) . '</a>' : esc_html( $name ) ) . '</span>',
				'<strong>' . esc_html( self::n( $r->qty ) ) . '</strong>',
				esc_html( self::n( $r->orders ) ),
				wc_price( $r->revenue ),
				$money,
				'<span class="si-nowrap"><span class="si-meter"><span style="width:' . esc_attr( min( 100, round( $share, 1 ) ) ) . '%"></span></span> ' . esc_html( number_format_i18n( $share, 1 ) ) . '%</span>',
				null === $d ? ( $was ? '' : __( '<span class="si-new-tag">new</span>', 'store-insights' ) ) : sprintf( '<span class="si-delta %s">%s %s%%</span>', $d >= 0 ? 'is-up' : 'is-down', $d >= 0 ? '&#9650;' : '&#9660;', esc_html( number_format_i18n( abs( $d ) ) ) ),
				'<a class="si-hide-prod" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=si_sales_exclude&op=add&id=' . (int) $r->id ), 'si_sales_exclude' ) ) . __( '" title="Exclude from statistics"><span class="dashicons dashicons-hidden" aria-hidden="true"></span><span class="screen-reader-text">Exclude ', 'store-insights' ) . esc_html( $name ) . '</span></a>',
			);
		}
		self::stock_panel();

		echo __( '<h2>Best-selling ', 'store-insights' ) . ( 'variation' === $by ? __( 'products and variations', 'store-insights' ) : __( 'products', 'store-insights' ) ) . '</h2>';
		$head = array( '#', __( 'Product', 'store-insights' ), __( 'Sold', 'store-insights' ), __( 'Orders', 'store-insights' ), __( 'Net revenue', 'store-insights' ), __( 'Profit and margin', 'store-insights' ), __( 'Share of revenue', 'store-insights' ), __( 'Units vs. the previous period', 'store-insights' ), '' );
		if ( ! $cost ) {
			unset( $head[5] );
			$head = array_values( $head );
			foreach ( $out as $k => $row ) {
				unset( $row[5] );
				$out[ $k ] = array_values( $row );
			}
		}
		self::table( $head, $out, __( 'No sales in this period.', 'store-insights' ) );
		self::pager( $total, $paged, $per );
		self::repeat_panel( gmdate( 'Y-m-d H:i:s', $from ) );
	}

	/** „Кога ще свършат“: наличност спрямо темпото на продажбите. */
	private static function stock_panel() {
		$s    = SI_Settings::all();
		$rows = SI_Sales::forecast( (int) $s['stock_days'], (int) $s['stock_lead'], (int) $s['stock_cover'] );
		$warn = array_filter( $rows, function ( $r ) {
			return 'ok' !== $r['status'];
		} );
		$show_all = ! empty( $_GET['stock_all'] );
		$list     = $show_all ? $rows : $warn;
		$labels   = array(
			'out'  => array( __( 'Out of stock', 'store-insights' ), 'is-out' ),
			'now'  => array( __( 'Order now', 'store-insights' ), 'is-now' ),
			'soon' => array( __( 'Soon', 'store-insights' ), 'is-soon' ),
			'ok'   => array( __( 'Enough', 'store-insights' ), 'is-ok' ),
		);

		echo __( '<section class="si-panel si-stock"><div class="si-stock-head"><div><h2>When they will run out</h2>', 'store-insights' );
		printf(
			__( '<p class="si-muted">Based on average sales over the last %d days. Supplier delivery: %d days, restock for %d days ahead.</p>', 'store-insights' ),
			(int) $s['stock_days'],
			(int) $s['stock_lead'],
			(int) $s['stock_cover']
		);
		echo __( '</div><details class="si-stock-settings"><summary class="button">Settings</summary><form method="post" action="', 'store-insights' ) . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="si_stock_settings">';
		wp_nonce_field( 'si_stock_settings' );
		printf(
			__( '<label>Average sales over the last <input type="number" min="7" max="365" name="stock_days" value="%d" class="small-text"> days</label><label>Supplier delivery <input type="number" min="0" max="180" name="stock_lead" value="%d" class="small-text"> days</label><label>Restock for <input type="number" min="1" max="365" name="stock_cover" value="%d" class="small-text"> days ahead</label><button type="submit" class="button button-primary">Save</button>', 'store-insights' ),
			(int) $s['stock_days'],
			(int) $s['stock_lead'],
			(int) $s['stock_cover']
		);
		echo '</form></details></div>';

		if ( ! $rows ) {
			echo __( '<p class="si-muted">No selling products with tracked stock. Enable “Track stock” in the product (or in IZOT Склад) to see the forecast.</p></section>', 'store-insights' );
			return;
		}
		$out = array();
		foreach ( $list as $r ) {
			list( $name, $img, $edit ) = self::product_label( $r['id'] );
			$lab   = $labels[ $r['status'] ];
			$eta   = $r['stock'] > 0 ? wp_date( 'j M', time() + (int) round( $r['days'] * DAY_IN_SECONDS ) ) : '';
			$out[] = array(
				'<span class="si-prod">' . ( $img ? '<img src="' . esc_url( $img ) . '" alt="" width="36" height="36" loading="lazy">' : '<span class="si-prod-noimg" aria-hidden="true"></span>' )
					. ( $edit ? '<a href="' . esc_url( $edit ) . '">' . esc_html( $name ) . '</a>' : esc_html( $name ) ) . '</span>',
				'<span class="si-stock-tag ' . esc_attr( $lab[1] ) . '">' . esc_html( $lab[0] ) . '</span>',
				esc_html( self::n( $r['stock'] ) ),
				esc_html( number_format_i18n( $r['per_day'] * 7, 1 ) ),
				$r['stock'] > 0 ? '<strong>' . esc_html( self::n( floor( $r['days'] ) ) ) . __( ' days</strong><br><span class="si-muted">around ', 'store-insights' ) . esc_html( $eta ) . '</span>' : __( '<strong class="si-error">losing sales</strong>', 'store-insights' ),
				$r['reorder'] ? '<strong>' . esc_html( self::n( $r['reorder'] ) ) . __( ' pcs</strong>', 'store-insights' ) : '<span class="si-muted">—</span>',
			);
		}
		self::table( array( __( 'Product', 'store-insights' ), _x( 'Status', 'stock state', 'store-insights' ), __( 'Stock', 'store-insights' ), __( 'Sales/week', 'store-insights' ), __( 'Will last', 'store-insights' ), __( 'Suggested restock', 'store-insights' ) ), $out, __( 'No products running out soon.', 'store-insights' ) );
		printf(
			'<p class="si-stock-foot"><a href="%s">%s</a></p>',
			esc_url( add_query_arg( 'stock_all', $show_all ? false : 1 ) ),
			$show_all ? __( 'Show only those running out', 'store-insights' ) : esc_html( sprintf( __( 'Show all selling products (%d)', 'store-insights' ), count( $rows ) ) )
		);
		echo '</section>';
	}

	public static function stock_settings() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( __( 'You do not have permission.', 'store-insights' ) );
		}
		check_admin_referer( 'si_stock_settings' );
		$s                = SI_Settings::all();
		$s['stock_days']  = min( 365, max( 7, absint( $_POST['stock_days'] ?? 30 ) ) );
		$s['stock_lead']  = min( 180, absint( $_POST['stock_lead'] ?? 7 ) );
		$s['stock_cover'] = min( 365, max( 1, absint( $_POST['stock_cover'] ?? 30 ) ) );
		SI_Settings::update( $s );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : self::url( array( 'tab' => 'sales' ) ) );
		exit;
	}

	/** Cost prices: what is missing and the “cost = X% of the price” rules. */
	private static function cost_panel( $pf, $by ) {
		$rules = SI_Profit::rules();
		$open  = ! empty( $_GET['cost'] );
		echo '<details class="si-panel si-excl si-cost"' . ( $open ? ' open' : '' ) . '><summary><span class="dashicons dashicons-money-alt" aria-hidden="true"></span> ' . esc_html__( 'Cost prices and profit', 'store-insights' );
		if ( $pf ) {
			echo ' <span class="si-chip-num">' . esc_html( number_format_i18n( SI_Profit::coverage( $pf ) ) ) . '%</span><span class="si-muted"> ' . esc_html__( '– share of the revenue with a known cost price', 'store-insights' ) . '</span>';
		} else {
			echo '<span class="si-muted"> ' . esc_html__( '– enter what the products cost you to see the profit', 'store-insights' ) . '</span>';
		}
		echo '</summary>';
		echo '<p>' . ( SI_Profit::native()
			? esc_html__( 'The cost price is taken from the WooCommerce field “Cost of goods” in each product.', 'store-insights' )
			: esc_html__( 'Enter the exact cost price in each product: Product data → General → “Cost price” (for variations – in each variation). Without VAT.', 'store-insights' ) )
			. ' ' . esc_html__( 'For products without it, a rule below can estimate it as a percent of the price.', 'store-insights' ) . '</p>';

		// The best sellers without a cost price – where to start.
		if ( $pf ) {
			$missing = array_filter( $pf['parents'], function ( $p ) {
				return $p[2] > 0;
			} );
			uasort( $missing, function ( $a, $b ) {
				return $b[2] <=> $a[2];
			} );
			if ( $missing ) {
				echo '<h3>' . esc_html__( 'Selling products without a cost price', 'store-insights' ) . '</h3><ul class="si-excl-list">';
				foreach ( array_slice( $missing, 0, 10, true ) as $id => $p ) {
					list( $name, , $edit ) = self::product_label( $id );
					printf( '<li><span>%s <span class="si-muted">%s</span></span><a href="%s">%s</a></li>', esc_html( $name ), wp_kses_post( wc_price( $p[2] ) ), esc_url( (string) $edit ), esc_html__( 'Add the cost price', 'store-insights' ) );
				}
				echo '</ul>';
			}
			if ( $pf['by_rule'] > 0 ) {
				echo '<p class="si-muted">' . esc_html( sprintf( /* translators: %s: amount */ __( '%s of the revenue uses an estimated cost price from a rule.', 'store-insights' ), html_entity_decode( wp_strip_all_tags( wc_price( $pf['by_rule'] ) ) ) ) ) . '</p>';
			}
		}

		echo '<h3>' . esc_html__( 'Estimate: cost = percent of the price', 'store-insights' ) . '</h3>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="si_cost_rules">';
		wp_nonce_field( 'si_cost_rules' );
		echo '<table class="si-cost-rules"><tbody>';
		printf(
			'<tr><th scope="row">%s</th><td><input type="number" name="rules[0]" min="0" max="99" step="0.1" value="%s" class="small-text"> %%</td></tr>',
			esc_html__( 'Whole shop', 'store-insights' ),
			esc_attr( isset( $rules[0] ) ? $rules[0] : '' )
		);
		foreach ( $rules as $term => $pct ) {
			if ( ! $term ) {
				continue;
			}
			$tm = get_term( $term, 'product_cat' );
			if ( ! $tm || is_wp_error( $tm ) ) {
				continue;
			}
			printf( '<tr><th scope="row">%s</th><td><input type="number" name="rules[%d]" min="0" max="99" step="0.1" value="%s" class="small-text"> %%</td></tr>', esc_html( $tm->name ), (int) $term, esc_attr( $pct ) );
		}
		echo '<tr><th scope="row">';
		wp_dropdown_categories( array(
			'taxonomy'         => 'product_cat',
			'name'             => 'new_cat',
			'hide_empty'       => false,
			'hierarchical'     => true,
			'show_option_none' => __( '+ Category…', 'store-insights' ),
			'option_none_value' => 0,
		) );
		echo '</th><td><input type="number" name="new_pct" min="0" max="99" step="0.1" class="small-text"> %</td></tr>';
		echo '</tbody></table>';
		echo '<p class="si-muted">' . esc_html__( 'Example: 60 = a product sold for 10 (without VAT) cost you 6. The category closest to the product wins; empty or 0 removes a rule. The exact cost price in the product always comes first.', 'store-insights' ) . '</p>';
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Save', 'store-insights' ) . '</button></p></form></details>';
	}

	public static function cost_rules() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'store-insights' ) );
		}
		check_admin_referer( 'si_cost_rules' );
		$rules = array();
		foreach ( (array) ( $_POST['rules'] ?? array() ) as $term => $pct ) {
			$rules[ absint( $term ) ] = (float) wc_format_decimal( sanitize_text_field( wp_unslash( $pct ) ) );
		}
		$new = absint( $_POST['new_cat'] ?? 0 );
		if ( $new > 0 && term_exists( $new, 'product_cat' ) ) {
			$rules[ $new ] = (float) wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['new_pct'] ?? '' ) ) );
		}
		SI_Profit::set_rules( array_filter( $rules, function ( $p ) {
			return $p > 0 && $p < 100;
		} ) );
		$back = wp_get_referer() ? wp_get_referer() : self::url( array( 'tab' => 'sales' ) );
		wp_safe_redirect( add_query_arg( 'cost', 1, $back ) );
		exit;
	}

	private static function exclusions_panel() {
		$ex   = SI_Sales::excluded();
		$open = ! empty( $_GET['excl'] );
		echo '<details class="si-panel si-excl"' . ( $open ? ' open' : '' ) . __( '><summary><span class="dashicons dashicons-hidden" aria-hidden="true"></span> Excluded from statistics <span class="si-chip-num">', 'store-insights' ) . count( $ex ) . __( '</span><span class="si-muted"> – e.g. shipping, gift wrapping, test products</span></summary>', 'store-insights' );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="si_sales_settings">';
		wp_nonce_field( 'si_sales_settings' );
		echo __( '<div class="si-excl-add"><select class="wc-product-search" multiple="multiple" style="width:100%" name="exclude_add[]" data-placeholder="Search for a product to exclude…" data-action="woocommerce_json_search_products_and_variations"></select></div>', 'store-insights' );
		echo '<p><label><input type="checkbox" name="sales_onhold" value="1" ' . checked( SI_Settings::get( 'sales_onhold' ), 1, false ) . __( '> Also count orders with status “On hold” (e.g. a bank transfer not yet received)</label></p>', 'store-insights' );
		echo __( '<p><button type="submit" class="button button-primary">Save</button></p></form>', 'store-insights' );
		if ( $ex ) {
			echo '<ul class="si-excl-list">';
			foreach ( $ex as $id ) {
				list( $name ) = self::product_label( $id );
				printf(
					__( '<li><span>%s</span><a href="%s">Return to statistics</a></li>', 'store-insights' ),
					esc_html( $name ),
					esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=si_sales_exclude&op=remove&id=' . (int) $id ), 'si_sales_exclude' ) )
				);
			}
			echo '</ul>';
		} else {
			echo __( '<p class="si-muted">No excluded products. You can also exclude a product with the icon <span class="dashicons dashicons-hidden" aria-hidden="true"></span> in the table.</p>', 'store-insights' );
		}
		echo __( '<p class="si-muted">Excluded products are not counted in “Sales”, “Products” and the most abandoned products.</p></details>', 'store-insights' );
	}

	public static function sales_exclude() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( __( 'You do not have permission.', 'store-insights' ) );
		}
		check_admin_referer( 'si_sales_exclude' );
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		$ex = SI_Sales::excluded();
		if ( $id && isset( $_GET['op'] ) && 'add' === $_GET['op'] ) {
			$ex[] = $id;
		} elseif ( $id ) {
			$ex = array_diff( $ex, array( $id ) );
		}
		SI_Sales::set_excluded( $ex );
		$back = wp_get_referer() ? wp_get_referer() : self::url( array( 'tab' => 'sales' ) );
		wp_safe_redirect( add_query_arg( 'excl', isset( $_GET['op'] ) && 'remove' === $_GET['op'] ? 1 : false, $back ) );
		exit;
	}

	public static function sales_settings() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( __( 'You do not have permission.', 'store-insights' ) );
		}
		check_admin_referer( 'si_sales_settings' );
		SI_Sales::set_excluded( array_merge( SI_Sales::excluded(), array_map( 'absint', (array) ( $_POST['exclude_add'] ?? array() ) ) ) );
		$s                 = SI_Settings::all();
		$s['sales_onhold'] = empty( $_POST['sales_onhold'] ) ? 0 : 1;
		SI_Settings::update( $s );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : self::url( array( 'tab' => 'sales' ) ) );
		exit;
	}
}
