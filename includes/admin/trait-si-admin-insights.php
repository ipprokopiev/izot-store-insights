<?php
defined( 'ABSPATH' ) || exit;

/**
 * IZOT Insights admin – product funnel (Products), cart and checkout errors (Carts), repeat customers (Sales).
 * Part of class SI_Admin (used as a trait).
 */
trait SI_Admin_Insights {

	private static function pct( $a, $b ) {
		return $b > 0 ? $a / $b * 100 : null;
	}

	private static function pct_txt( $v ) {
		return null === $v ? '—' : number_format_i18n( $v, $v < 10 ? 1 : 0 ) . '%';
	}

	/* ---------- Product funnel ---------- */

	private static function product_funnel( $since ) {
		$cc_sql = self::cc_codes() ? ' AND s.country IN (' . self::cc_in() . ')' : '';
		$f      = SI_Events::funnel( $since, $cc_sql, self::cc_codes() );
		$tot    = $f['totals'];
		$cart_r = self::pct( $tot['add'], $tot['vis'] );
		$buy_r  = self::pct( $tot['ord'], $tot['add'] );
		echo '<h2>' . esc_html__( 'Product funnel', 'store-insights' ) . '</h2>';
		echo '<p class="si-muted">' . esc_html__( 'For each product: how many people viewed it, how many added it to the cart and how many orders it got. It shows exactly where a product loses buyers.', 'store-insights' ) . '</p>';
		echo '<div class="si-funnel-strip"><div><b>' . esc_html( self::n( $tot['vis'] ) ) . '</b><span>' . esc_html__( 'viewed a product', 'store-insights' ) . '</span></div><i>→ ' . esc_html( self::pct_txt( $cart_r ) ) . '</i><div><b>' . esc_html( self::n( $tot['add'] ) ) . '</b><span>' . esc_html__( 'added to the cart', 'store-insights' ) . '</span></div><i>→ ' . esc_html( self::pct_txt( $buy_r ) ) . '</i><div><b>' . esc_html( self::n( $tot['ord'] ) ) . '</b><span>' . esc_html__( 'orders', 'store-insights' ) . '</span></div></div>';
		$rows = array();
		foreach ( $f['rows'] as $r ) {
			$p = wc_get_product( $r['id'] );
			if ( ! $p ) {
				continue;
			}
			$cr   = self::pct( $r['add'], $r['vis'] );
			$br   = self::pct( $r['orders'], $r['add'] );
			$note = '';
			if ( $r['vis'] >= 20 && null !== $cart_r && null !== $cr && $cr < $cart_r * 0.5 ) {
				$note = '<span class="si-issue si-issue-warn" title="' . esc_attr__( 'Check the price, photos, description, delivery information and stock on the product page.', 'store-insights' ) . '">' . esc_html__( 'many views, few adds', 'store-insights' ) . '</span>';
			} elseif ( $r['add'] >= 3 && null !== $buy_r && null !== $br && $br < $buy_r * 0.5 ) {
				$note = '<span class="si-issue si-issue-bad" title="' . esc_attr__( 'Check the delivery price and options, the payment methods and the errors at the checkout (tab Carts).', 'store-insights' ) . '">' . esc_html__( 'added, but not bought', 'store-insights' ) . '</span>';
			} elseif ( $r['vis'] >= 10 && null !== $cart_r && null !== $cr && $cr > $cart_r * 1.5 ) {
				$note = '<span class="si-issue si-issue-good" title="' . esc_attr__( 'People who see it want it – show it on the home page, in the category and in ads.', 'store-insights' ) . '">' . esc_html__( 'liked – show it more', 'store-insights' ) . '</span>';
			}
			if ( 'outofstock' === $p->get_stock_status() ) {
				$note .= ' <span class="si-tag">' . esc_html__( 'out of stock', 'store-insights' ) . '</span>';
			}
			$rows[] = array(
				'<a href="' . esc_url( get_edit_post_link( $p->get_id() ) ) . '">' . esc_html( wp_strip_all_tags( $p->get_name() ) ) . '</a>',
				esc_html( self::n( $r['vis'] ) ),
				esc_html( self::n( $r['add'] ) ),
				esc_html( self::n( $r['orders'] ) ),
				esc_html( self::pct_txt( $cr ) ),
				esc_html( self::pct_txt( $br ) ),
				$note,
			);
		}
		self::table( array( __( 'Product', 'store-insights' ), __( 'Viewed (people)', 'store-insights' ), __( 'Added to cart', 'store-insights' ), __( 'Orders', 'store-insights' ), __( 'View → cart', 'store-insights' ), __( 'Cart → order', 'store-insights' ), __( 'Note', 'store-insights' ) ), $rows, __( 'No product views in this period yet. Adds to the cart are counted from this version on.', 'store-insights' ) );
	}

	/* ---------- Cart and checkout errors ---------- */

	private static function errors_panel( $since ) {
		$cc_sql = self::cc_codes() ? ' AND s.country IN (' . self::cc_in() . ')' : '';
		$rows   = SI_Events::errors( $since, $cc_sql );
		$where  = array( 'checkout' => __( 'Checkout', 'store-insights' ), 'cart' => __( 'Cart', 'store-insights' ), 'myaccount' => __( 'My account', 'store-insights' ), 'other' => __( 'Other page', 'store-insights' ) );
		echo '<h2>' . esc_html__( 'Errors in the cart and at the checkout', 'store-insights' ) . '</h2>';
		echo '<p class="si-muted">' . esc_html__( 'Messages customers saw just before leaving – a wrong postcode, a declined card, an invalid coupon. Fixing the most common one usually takes minutes and brings back orders. Emails and phone numbers in the messages are hidden.', 'store-insights' ) . '</p>';
		$out = array();
		foreach ( $rows as $r ) {
			$left   = (int) $r->vis - (int) $r->ordered;
			$tip    = SI_Events::advice( $r->text );
			$out[]  = array(
				'<strong>' . esc_html( $r->text ) . '</strong>' . ( $tip ? '<br><span class="si-muted si-err-tip">💡 ' . esc_html( $tip ) . '</span>' : '' ),
				esc_html( $where[ $r->path ] ?? $where['other'] ),
				esc_html( self::n( $r->n ) ),
				esc_html( self::n( $r->vis ) ),
				'<span class="' . ( $left > 0 ? 'si-error' : 'si-ok' ) . '">' . esc_html( self::pct_txt( self::pct( $left, (int) $r->vis ) ) ) . '</span>',
				esc_html( sprintf( /* translators: %s: time */ __( '%s ago', 'store-insights' ), human_time_diff( self::gmt_ts( $r->last ) ) ) ),
			);
		}
		self::table( array( __( 'Message', 'store-insights' ), __( 'Where', 'store-insights' ), __( 'Times', 'store-insights' ), __( 'People', 'store-insights' ), __( 'Did not order', 'store-insights' ), __( 'Last', 'store-insights' ) ), $out, __( 'No errors in this period – or they are counted from this version on.', 'store-insights' ) );
	}

	/* ---------- Repeat customers ---------- */

	private static function repeat_panel( $since ) {
		$r = SI_Customers::report( self::gmt_ts( $since ), self::cc_codes() );
		echo '<h2>' . esc_html__( 'Repeat customers', 'store-insights' ) . '</h2>';
		echo '<p class="si-muted">' . esc_html__( 'Customers who order again – the cheapest sales. A customer is the account, or the email for guest orders. All orders since the shop opened are used.', 'store-insights' ) . '</p>';
		self::cards( array(
			array( __( 'Orders from returning customers', 'store-insights' ), self::pct_txt( $r['period_share'] ), sprintf( /* translators: %s: number */ __( 'of %s orders in the period', 'store-insights' ), self::n( $r['period_orders'] ) ) ),
			array( __( 'Customers who ordered again', 'store-insights' ), self::pct_txt( $r['repeat_rate'] ), sprintf( /* translators: 1: repeat customers, 2: all */ __( '%1$s of %2$s customers', 'store-insights' ), self::n( $r['repeat'] ), self::n( $r['customers'] ) ) ),
			array( __( 'Usual time to the next order', 'store-insights' ), null === $r['gap'] ? '—' : sprintf( /* translators: %d: days */ _n( '%d day', '%d days', (int) $r['gap'], 'store-insights' ), (int) $r['gap'] ), __( 'median of all repeat orders', 'store-insights' ) ),
			array( __( 'A customer spends in total', 'store-insights' ), wp_strip_all_tags( wc_price( $r['ltv'] ) ), sprintf( /* translators: %s: orders */ __( '%s orders on average', 'store-insights' ), number_format_i18n( $r['per_customer'], 1 ) ) ),
		) );
		$who = function ( $c ) {
			$o    = wc_get_order( $c['order'] );
			$name = $o ? trim( $o->get_billing_first_name() . ' ' . $o->get_billing_last_name() ) : '';
			$mail = $c['email'] ? '<br><a class="si-muted" href="mailto:' . esc_attr( $c['email'] ) . '">' . esc_html( $c['email'] ) . '</a>' : '';
			return '<strong>' . esc_html( $name ? $name : __( 'Customer', 'store-insights' ) ) . '</strong>' . $mail;
		};
		$rows = array();
		foreach ( $r['due'] as $c ) {
			$rows[] = array(
				$who( $c ),
				esc_html( self::n( $c['orders'] ) ),
				esc_html( wp_strip_all_tags( wc_price( $c['total'] ) ) ),
				( wc_get_order( $c['order'] ) ? '<a href="' . esc_url( wc_get_order( $c['order'] )->get_edit_order_url() ) . '">' . esc_html( wp_date( 'j M Y', $c['last'] ) ) . '</a>' : esc_html( wp_date( 'j M Y', $c['last'] ) ) ),
				esc_html( sprintf( /* translators: %d: days */ _n( 'every %d day', 'every %d days', (int) $c['usual'], 'store-insights' ), (int) $c['usual'] ) ),
				'<strong class="si-error">' . esc_html( sprintf( /* translators: %d: days */ _n( '%d day late', '%d days late', (int) $c['late'], 'store-insights' ), (int) $c['late'] ) ) . '</strong>',
			);
		}
		echo '<h3>' . esc_html__( 'Time to order again', 'store-insights' ) . '</h3><p class="si-muted">' . esc_html__( 'Customers who have passed their usual interval between orders – a short email or call now often brings the next order.', 'store-insights' ) . '</p>';
		self::table( array( __( 'Customer', 'store-insights' ), __( 'Orders', 'store-insights' ), __( 'Spent', 'store-insights' ), __( 'Last order', 'store-insights' ), __( 'Usually orders', 'store-insights' ), __( 'Late by', 'store-insights' ) ), $rows, __( 'Nobody is late right now.', 'store-insights' ) );
		$rows = array();
		foreach ( $r['top'] as $c ) {
			$rows[] = array( $who( $c ), esc_html( self::n( $c['orders'] ) ), esc_html( wp_strip_all_tags( wc_price( $c['total'] ) ) ), esc_html( wp_date( 'j M Y', $c['last'] ) ) );
		}
		echo '<h3>' . esc_html__( 'Best customers', 'store-insights' ) . '</h3>';
		self::table( array( __( 'Customer', 'store-insights' ), __( 'Orders', 'store-insights' ), __( 'Spent', 'store-insights' ), __( 'Last order', 'store-insights' ) ), $rows, __( 'No orders yet.', 'store-insights' ) );
	}

	/* ---------- Up-sells and cross-sells with AI ---------- */

	private static function linked_panel() {
		$c    = SI_Linked::counts();
		$raw  = get_user_meta( get_current_user_id(), 'si_linked_batch_size', true );
		$size = '' === $raw ? 20 : (int) $raw;
		$size = in_array( $size, array( 0, 10, 20, 50 ), true ) ? $size : 20;
		$res  = get_transient( 'si_linked_import_' . get_current_user_id() );
		$plan = get_transient( 'si_linked_plan_' . get_current_user_id() );
		echo '<section id="si-linked"><h2>' . esc_html__( 'Up-sells and cross-sells with AI', 'store-insights' ) . '</h2>';
		echo '<p class="si-muted">' . esc_html__( 'Download a batch of products with what your customers really buy together and the whole catalog, give the file to ChatGPT, Claude or Gemini with “fill it in”, and upload the reply – the links are saved in all products at once and shown on the product page and in the cart.', 'store-insights' ) . '</p>';
		if ( is_array( $res ) ) {
			delete_transient( 'si_linked_import_' . get_current_user_id() );
			/* translators: 1: saved products, 2: skipped products */
			echo '<div class="notice ' . ( $res[0] ? 'notice-success' : 'notice-error' ) . ' inline"><p><strong>' . esc_html( sprintf( __( 'Links saved for %1$d products; %2$d skipped.', 'store-insights' ), $res[0], $res[1] ) ) . '</strong></p>';
			foreach ( array_slice( (array) $res[2], 0, 8 ) as $n ) {
				echo '<p>' . esc_html( $n ) . '</p>';
			}
			echo '</div>';
		}
		$bar = function ( $label, $with, $all ) {
			$pct = $all ? round( $with / $all * 100 ) : 0;
			/* translators: 1: with links, 2: all */
			return '<div class="si-panel si-bulk-card"><h3>' . esc_html( $label ) . '</h3><p class="si-bulk-num"><b>' . esc_html( self::n( max( 0, $all - $with ) ) ) . '</b> ' . esc_html__( 'without links', 'store-insights' ) . ' <span class="si-muted">· ' . esc_html( sprintf( __( '%1$s of %2$s done', 'store-insights' ), self::n( $with ), self::n( $all ) ) ) . '</span></p><div class="si-progress"><i style="width:' . (int) $pct . '%"></i></div></div>';
		};
		echo '<div class="si-bulk">' . $bar( __( 'Up-sells', 'store-insights' ), $c['up'], $c['all'] ) . $bar( __( 'Cross-sells', 'store-insights' ), $c['cross'], $c['all'] ) . '</div>'; // phpcs:ignore
		echo '<form method="get" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="si-panel si-bulk-dl si-linked-dl"><input type="hidden" name="action" value="si_linked_batch">';
		wp_nonce_field( 'si_linked_batch', '_wpnonce', false );
		echo '<label>' . esc_html__( 'Batch of', 'store-insights' ) . ' <select name="size">';
		foreach ( array( 10, 20, 50 ) as $n ) {
			echo '<option value="' . (int) $n . '"' . selected( $size, $n, false ) . '>' . (int) $n . '</option>';
		}
		echo '<option value="0"' . selected( $size, 0, false ) . '>' . esc_html__( 'All', 'store-insights' ) . '</option>';
		echo '</select></label> <label><select name="mode"><option value="missing">' . esc_html__( 'products without links', 'store-insights' ) . '</option><option value="all">' . esc_html__( 'all products (to improve)', 'store-insights' ) . '</option></select></label> ';
		echo '<button type="submit" class="button button-primary"><span class="dashicons dashicons-download" aria-hidden="true"></span> ' . esc_html__( 'Download the batch for AI', 'store-insights' ) . '</button></form>';
		if ( is_array( $plan ) ) {
			self::linked_preview( $plan );
			echo '</section>';
			return;
		}
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="si-panel si-bulk-up"><input type="hidden" name="action" value="si_linked_upload">';
		wp_nonce_field( 'si_linked_upload' );
		echo '<h3>' . esc_html__( 'Upload the filled-in JSON', 'store-insights' ) . '</h3><p class="si-muted">' . esc_html__( 'Every product id is checked: only existing products are linked, never the product itself.', 'store-insights' ) . '</p>';
		echo '<p><input type="file" name="si_linked_file" accept=".json,.txt,application/json,text/plain" required></p>';
		echo '<p><label><input type="checkbox" name="replace" value="1"> ' . esc_html__( 'Replace the existing links (otherwise the new ones are added to them)', 'store-insights' ) . '</label></p>';
		echo '<p><button type="submit" class="button button-primary"><span class="dashicons dashicons-upload" aria-hidden="true"></span> ' . esc_html__( 'Upload and review', 'store-insights' ) . '</button> <span class="si-muted">' . esc_html__( 'Nothing is saved before you check the changes.', 'store-insights' ) . '</span></p></form>';
		echo '<p class="si-muted">' . esc_html__( 'Up-sells are shown on the product page (“You may also like…”), cross-sells in the cart (“You may be interested in…”) – where exactly depends on the theme.', 'store-insights' ) . '</p></section>';
	}

	public static function linked_batch() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'store-insights' ) );
		}
		check_admin_referer( 'si_linked_batch' );
		$size = isset( $_GET['size'] ) ? absint( $_GET['size'] ) : 20;
		$size = in_array( $size, array( 0, 10, 20, 50 ), true ) ? $size : 20;
		$mode = isset( $_GET['mode'] ) && 'all' === $_GET['mode'] ? 'all' : 'missing';
		update_user_meta( get_current_user_id(), 'si_linked_batch_size', $size );
		$data = SI_Linked::batch( $mode, $size ? $size : 5000 ); // 0 = all products
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="linked-products-' . count( $data['items'] ) . '-' . gmdate( 'Y-m-d-His' ) . '.json"' );
		echo wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); // phpcs:ignore
		exit;
	}

	public static function linked_upload() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'store-insights' ) );
		}
		check_admin_referer( 'si_linked_upload' );
		$f   = $_FILES['si_linked_file'] ?? null; // phpcs:ignore
		$uid = get_current_user_id();
		if ( ! $f || UPLOAD_ERR_OK !== (int) $f['error'] || ! is_uploaded_file( $f['tmp_name'] ) || $f['size'] > 10 * MB_IN_BYTES ) {
			set_transient( 'si_linked_import_' . $uid, array( 0, 0, array( __( 'Choose a file to upload.', 'store-insights' ) ) ), 10 * MINUTE_IN_SECONDS );
		} else {
			$plan = SI_Linked::plan( file_get_contents( $f['tmp_name'] ), ! empty( $_POST['replace'] ) ); // phpcs:ignore
			if ( is_wp_error( $plan ) ) {
				set_transient( 'si_linked_import_' . $uid, array( 0, 0, array( $plan->get_error_message() ) ), 10 * MINUTE_IN_SECONDS );
			} else {
				set_transient( 'si_linked_plan_' . $uid, $plan, 2 * HOUR_IN_SECONDS ); // shown for review – saved only after “Save”
			}
		}
		wp_safe_redirect( self::url( array( 'tab' => 'products' ) ) . '#si-linked' );
		exit;
	}

	/** The review table: current links → new links for every product, with a checkbox. */
	private static function linked_preview( $plan ) {
		$names = array();
		$name  = function ( $id ) use ( &$names ) {
			if ( ! isset( $names[ $id ] ) ) {
				$p            = wc_get_product( $id );
				$names[ $id ] = $p ? wp_strip_all_tags( $p->get_name() ) : '#' . $id;
			}
			return $names[ $id ];
		};
		$diff = function ( $old, $new ) use ( $name ) {
			$out = array();
			foreach ( $new as $id ) {
				$out[] = in_array( $id, $old, true ) ? '<span class="si-lk-same">' . esc_html( $name( $id ) ) . '</span>' : '<span class="si-lk-add">+ ' . esc_html( $name( $id ) ) . '</span>';
			}
			foreach ( array_diff( $old, $new ) as $id ) {
				$out[] = '<span class="si-lk-del">' . esc_html( $name( $id ) ) . '</span>';
			}
			return $out ? implode( '', $out ) : '<span class="si-muted">—</span>';
		};
		$changed = array_filter( $plan['rows'], function ( $r ) {
			return $r['changed'];
		} );
		echo '<div class="si-panel si-lk-review"><h3>' . esc_html__( 'Check the changes before saving', 'store-insights' ) . '</h3>';
		/* translators: 1: products with changes, 2: skipped */
		echo '<p>' . esc_html( sprintf( _n( '%1$d product will change; %2$d without new links are skipped.', '%1$d products will change; %2$d without new links are skipped.', count( $changed ), 'store-insights' ), count( $changed ), $plan['skipped'] + count( $plan['rows'] ) - count( $changed ) ) ) . ' ' . ( $plan['replace'] ? '<strong>' . esc_html__( 'Mode: replace the existing links.', 'store-insights' ) . '</strong>' : esc_html__( 'Mode: add to the existing links.', 'store-insights' ) ) . '</p>';
		echo '<p class="si-lk-legend"><span class="si-lk-add">+ ' . esc_html__( 'added', 'store-insights' ) . '</span><span class="si-lk-same">' . esc_html__( 'stays', 'store-insights' ) . '</span><span class="si-lk-del">' . esc_html__( 'removed', 'store-insights' ) . '</span></p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="si_linked_apply">';
		wp_nonce_field( 'si_linked_apply' );
		echo '<div class="si-table-wrap"><table class="widefat si-table si-lk-table"><thead><tr><th class="si-lk-chk"><input type="checkbox" checked aria-label="' . esc_attr__( 'Select all', 'store-insights' ) . '" onclick="this.closest(\'table\').querySelectorAll(\'tbody input[type=checkbox]\').forEach(function(c){c.checked=this.checked}.bind(this))"></th><th>' . esc_html__( 'Product', 'store-insights' ) . '</th><th>' . esc_html__( 'Up-sells', 'store-insights' ) . '</th><th>' . esc_html__( 'Cross-sells', 'store-insights' ) . '</th></tr></thead><tbody>';
		foreach ( $changed as $r ) {
			$bad = $r['bad'] ? '<br><span class="si-lk-bad">' . esc_html( sprintf( /* translators: %s: product ids */ __( 'Left out – not in the shop: #%s', 'store-insights' ), implode( ', #', $r['bad'] ) ) ) . '</span>' : '';
			echo '<tr><td class="si-lk-chk"><input type="checkbox" name="ids[]" value="' . (int) $r['id'] . '" checked aria-label="' . esc_attr( $r['name'] ) . '"></td><td><a href="' . esc_url( get_edit_post_link( $r['id'] ) ) . '" target="_blank" rel="noopener"><strong>' . esc_html( $r['name'] ) . '</strong></a>' . $bad . '</td><td>' . $diff( $r['up_old'], $r['up_new'] ) . '</td><td>' . $diff( $r['cross_old'], $r['cross_new'] ) . '</td></tr>'; // phpcs:ignore – escaped above
		}
		if ( ! $changed ) {
			echo '<tr><td colspan="4" class="si-empty">' . esc_html__( 'Nothing to change – the reply has no new links.', 'store-insights' ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
		foreach ( array_slice( $plan['notes'], 0, 8 ) as $n ) {
			echo '<p class="si-muted">' . esc_html( $n ) . '</p>';
		}
		echo '<p class="si-lk-actions">' . ( $changed ? '<button type="submit" class="button button-primary">' . esc_html__( 'Save the selected', 'store-insights' ) . '</button> ' : '' ) . '<a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=si_linked_cancel' ), 'si_linked_cancel' ) ) . '">' . esc_html__( 'Cancel', 'store-insights' ) . '</a></p></form></div>';
	}

	public static function linked_apply() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'store-insights' ) );
		}
		check_admin_referer( 'si_linked_apply' );
		$uid  = get_current_user_id();
		$plan = get_transient( 'si_linked_plan_' . $uid );
		$n    = is_array( $plan ) ? SI_Linked::apply( $plan, (array) ( $_POST['ids'] ?? array() ) ) : 0; // phpcs:ignore
		delete_transient( 'si_linked_plan_' . $uid );
		$total = is_array( $plan ) ? count( $plan['rows'] ) + $plan['skipped'] : 0;
		set_transient( 'si_linked_import_' . $uid, array( $n, max( 0, $total - $n ), array() ), 10 * MINUTE_IN_SECONDS );
		wp_safe_redirect( self::url( array( 'tab' => 'products' ) ) . '#si-linked' );
		exit;
	}

	public static function linked_cancel() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'store-insights' ) );
		}
		check_admin_referer( 'si_linked_cancel' );
		delete_transient( 'si_linked_plan_' . get_current_user_id() );
		wp_safe_redirect( self::url( array( 'tab' => 'products' ) ) . '#si-linked' );
		exit;
	}
}
