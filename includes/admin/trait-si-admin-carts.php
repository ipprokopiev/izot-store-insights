<?php
defined( 'ABSPATH' ) || exit;

/**
 * IZOT Insights admin – “Carts” tab and the customer journey.
 * Part of class SI_Admin (used as a trait).
 */
trait SI_Admin_Carts {

	private static function journey_countries() {
		return array_values( array_filter( (array) SI_Settings::get( 'journey_countries' ), function ( $c ) {
			return '--' === $c || preg_match( '/^[A-Z]{2}$/', $c );
		} ) );
	}

	private static function journey_allowed( $cc ) {
		$list = self::journey_countries();
		return ! $list || in_array( '' === (string) $cc ? '--' : $cc, $list, true );
	}

	/** SQL условие за държавите с видим път (проверени стойности). */
	private static function journey_sql( $alias = '' ) {
		$list = self::journey_countries();
		if ( ! $list ) {
			return '';
		}
		return $alias . 'country IN (' . implode( ',', array_map( function ( $c ) {
			return "'" . ( '--' === $c ? '' : $c ) . "'";
		}, $list ) ) . ') AND ';
	}

	/** Зарежда наведнъж страниците и сесиите за показаните колички. Връща [id на количка => [views, session]]. */
	private static function load_journeys( $carts ) {
		global $wpdb;
		$t     = SI_Install::tables();
		$wins  = array();
		$vids  = array();
		$sids  = array();
		foreach ( $carts as $c ) {
			if ( ! self::journey_allowed( $c->country ) ) {
				continue;
			}
			$end            = self::gmt_ts( in_array( $c->status, array( 'converted', 'recovered' ), true ) ? $c->updated_at : ( $c->abandoned_at ? $c->abandoned_at : $c->updated_at ) ) + 30 * MINUTE_IN_SECONDS;
			$wins[ $c->id ] = array( self::gmt_ts( $c->created_at ) - 6 * HOUR_IN_SECONDS, $end );
			$vids[]         = $c->visitor_id;
			if ( $c->session_id ) {
				$sids[] = $c->session_id;
			}
		}
		if ( ! $wins ) {
			return array();
		}
		$sessions = array();
		if ( $sids ) {
			$ph       = implode( ',', array_fill( 0, count( $sids ), '%s' ) );
			$sessions = $wpdb->get_results( $wpdb->prepare( "SELECT session_id, started_at, source, medium, keyword, landing_page, device, browser FROM {$t['sessions']} AS x WHERE x.session_id IN ($ph)", array_values( array_unique( $sids ) ) ), OBJECT_K );
		}
		$min   = min( array_column( $wins, 0 ) );
		$max   = max( array_column( $wins, 1 ) );
		$vids  = array_values( array_unique( $vids ) );
		$ph    = implode( ',', array_fill( 0, count( $vids ), '%s' ) );
		$views = $wpdb->get_results( $wpdb->prepare(
			"SELECT visitor_id, session_id, path, title, page_type, search, created_at FROM {$t['pageviews']} AS x
			 WHERE x.visitor_id IN ($ph) AND x.created_at BETWEEN %s AND %s ORDER BY x.created_at ASC, x.id ASC LIMIT 6000",
			array_merge( $vids, array( gmdate( 'Y-m-d H:i:s', $min ), gmdate( 'Y-m-d H:i:s', $max ) ) )
		) );
		$by_v = array();
		foreach ( $views as $v ) {
			$by_v[ $v->visitor_id ][] = $v;
		}
		$out = array();
		foreach ( $carts as $c ) {
			if ( ! isset( $wins[ $c->id ] ) ) {
				continue;
			}
			$se    = $c->session_id && isset( $sessions[ $c->session_id ] ) ? $sessions[ $c->session_id ] : null;
			$start = $se ? min( self::gmt_ts( $se->started_at ), self::gmt_ts( $c->created_at ) ) : $wins[ $c->id ][0];
			$list  = array();
			foreach ( isset( $by_v[ $c->visitor_id ] ) ? $by_v[ $c->visitor_id ] : array() as $v ) {
				$ts = self::gmt_ts( $v->created_at );
				if ( $ts >= $start && $ts <= $wins[ $c->id ][1] ) {
					$list[] = $v;
				}
			}
			$out[ $c->id ] = array( 'views' => array_slice( $list, -80 ), 'session' => $se );
		}
		return $out;
	}

	private static function journey_summary( $j ) {
		$views = $j['views'];
		if ( ! $views ) {
			return __( 'no pages recorded', 'store-insights' );
		}
		$first = self::gmt_ts( $views[0]->created_at );
		$last  = self::gmt_ts( end( $views )->created_at );
		$exit  = self::type_label( end( $views )->page_type );
		return count( $views ) . _x( ' pages · ', 'abbreviated', 'store-insights' ) . self::duration( $last - $first ) . ( $exit ? __( ' · last: ', 'store-insights' ) . $exit : '' );
	}

	private static function journey_html( $cart, $j ) {
		$items = array();
		foreach ( $j['views'] as $i => $v ) {
			$items[] = array( self::gmt_ts( $v->created_at ), 'view', $v, isset( $j['views'][ $i + 1 ] ) ? self::gmt_ts( $j['views'][ $i + 1 ]->created_at ) - self::gmt_ts( $v->created_at ) : null );
		}
		$items[] = array( self::gmt_ts( $cart->created_at ), 'cart', null, null );
		usort( $items, function ( $a, $b ) {
			return $a[0] <=> $b[0] ?: ( 'cart' === $a[1] ? 1 : -1 );
		} );

		$html = '<div class="si-journey">';
		$se   = $j['session'];
		if ( $se ) {
			$kw    = SI_GSC::keyword_html( $se );
			$html .= __( '<p class="si-journey-src">Came from <strong>', 'store-insights' ) . esc_html( '(direct)' === $se->source ? __( 'direct', 'store-insights' ) : $se->source ) . '</strong> <span class="si-muted">(' . esc_html( self::medium_label( $se->medium ) ) . ')</span>' . ( $kw ? ' ' . $kw : '' )
				. ' · ' . esc_html( self::device_label( $se->device ) . ( $se->browser ? ', ' . $se->browser : '' ) ) . '</p>';
		}
		$html .= '<ol class="si-timeline si-journey-list">';
		foreach ( $items as $it ) {
			$time = esc_html( wp_date( 'H:i', $it[0] ) );
			if ( 'cart' === $it[1] ) {
				$html .= '<li class="si-j-event si-j-cart"><time>' . $time . __( '</time> 🛒 <strong>Added to cart</strong></li>', 'store-insights' );
				continue;
			}
			$v     = $it[2];
			$type  = self::type_label( $v->page_type );
			$stay  = null !== $it[3] && $it[3] < 30 * MINUTE_IN_SECONDS ? ' <span class="si-muted">· ' . esc_html( self::duration( $it[3] ) ) . '</span>' : '';
			$html .= sprintf(
				'<li><time>%s</time> %s<a href="%s" target="_blank" rel="noopener">%s</a>%s%s</li>',
				$time,
				$type ? '<span class="si-tag si-tag-' . esc_attr( $v->page_type ) . '">' . esc_html( $type ) . '</span> ' : '',
				esc_url( home_url( $v->path ) ),
				esc_html( $v->title ? $v->title : $v->path ),
				$v->search ? __( ' <span class="si-muted">searches “', 'store-insights' ) . esc_html( $v->search ) . '“</span>' : '',
				$stay
			);
		}
		if ( in_array( $cart->status, array( 'converted', 'recovered' ), true ) ) {
			$html .= __( '<li class="si-j-event si-j-done">✓ <strong>Ordered</strong></li>', 'store-insights' );
		} elseif ( in_array( $cart->status, array( 'abandoned', 'lost' ), true ) ) {
			$html .= __( '<li class="si-j-event si-j-left">✕ <strong>Left</strong> <span class="si-muted">– the cart stayed abandoned</span></li>', 'store-insights' );
		}
		$html .= '</ol><p><a href="' . esc_url( self::url( array( 'tab' => 'visitor', 'vid' => $cart->visitor_id ) ) ) . __( '">All visits of this customer &rarr;</a></p></div>', 'store-insights' );
		return $html;
	}

	/** Къде си тръгват клиентите с изоставени колички (последната страница преди изоставянето). */
	private static function exit_panel( $since ) {
		global $wpdb;
		$t    = SI_Install::tables();
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT c.id, (SELECT CONCAT(p.page_type, '|', p.path) FROM {$t['pageviews']} p
			                WHERE p.visitor_id = c.visitor_id AND p.created_at <= DATE_ADD(COALESCE(c.abandoned_at, c.updated_at), INTERVAL 30 MINUTE)
			                ORDER BY p.created_at DESC, p.id DESC LIMIT 1) ex
			 FROM {$t['carts']} c WHERE " . self::fc( 'c.' ) . self::journey_sql( 'c.' ) . "c.status IN ('abandoned','lost') AND c.created_at >= %s
			 ORDER BY c.id DESC LIMIT 1000",
			$since
		) );
		$groups = array( 'checkout' => 0, 'cart' => 0, 'product' => 0, 'browse' => 0, 'other' => 0 );
		$pages  = array();
		foreach ( $rows as $r ) {
			if ( ! $r->ex ) {
				$groups['other']++;
				continue;
			}
			list( $type, $path ) = explode( '|', $r->ex, 2 );
			$g = in_array( $type, array( 'checkout', 'cart', 'product' ), true ) ? $type : ( in_array( $type, array( 'category', 'shop', 'search', 'home' ), true ) ? 'browse' : 'other' );
			$groups[ $g ]++;
			$pages[ $path ] = ( $pages[ $path ] ?? 0 ) + 1;
		}
		$total = array_sum( $groups );
		if ( ! $total ) {
			return;
		}
		$labels = array( 'checkout' => __( 'At checkout', 'store-insights' ), 'cart' => __( 'In the cart', 'store-insights' ), 'product' => __( 'On a product', 'store-insights' ), 'browse' => __( 'In a category, search or the home page', 'store-insights' ), 'other' => __( 'Another page', 'store-insights' ) );
		arsort( $pages );

		echo __( '<div class="si-panel si-exit"><h3 class="si-panel-title">Where customers with abandoned carts leave</h3><div class="si-grid si-grid-split"><ul class="si-bars">', 'store-insights' );
		foreach ( $groups as $g => $n ) {
			if ( ! $n ) {
				continue;
			}
			printf(
				'<li><span class="si-bars-label">%s</span><span class="si-bars-track"><span style="width:%s%%"></span></span><span class="si-bars-num">%s%%</span></li>',
				esc_html( $labels[ $g ] ),
				esc_attr( round( $n / $total * 100, 1 ) ),
				esc_html( round( $n / $total * 100 ) )
			);
		}
		echo __( '</ul><div><p class="si-muted">Most common last page:</p><ol class="si-exit-pages">', 'store-insights' );
		foreach ( array_slice( $pages, 0, 5, true ) as $path => $n ) {
			echo '<li>' . self::page_link( $path ) . ' <span class="si-muted">' . (int) $n . '</span></li>';
		}
		echo '</ol></div></div>';

		arsort( $groups );
		$top  = key( $groups );
		$tips = array(
			'checkout' => __( 'Most reach the checkout and give up. Check: do you show the delivery price already in the cart, are there too many required fields, do you offer cash on delivery and card payment, do errors appear when filling in (test on a phone).', 'store-insights' ),
			'cart'     => __( 'Most give up in the cart. The most common reason is unexpected delivery cost – show the free delivery threshold (“€12 more for free delivery”), delivery times and a “Checkout” button without scrolling.', 'store-insights' ),
			'product'  => __( 'Most add a product and keep browsing without returning. What helps: a visible cart icon with a counter, “Added – go to cart?” after adding, and the reminder emails.', 'store-insights' ),
			'browse'   => __( 'Many leave while still browsing. Check whether the site search finds the products and whether the categories are too long without filters.', 'store-insights' ),
			'other'    => '',
		);
		if ( ! empty( $tips[ $top ] ) && $groups[ $top ] / $total >= 0.3 ) {
			echo '<p class="si-tip">💡 ' . esc_html( $tips[ $top ] ) . '</p>';
		}
		echo '</div>';
	}

	/** Избор на държавите, за които се показва пътят. */
	private static function journey_picker() {
		global $wpdb;
		$t     = SI_Install::tables();
		$codes = self::journey_countries();
		$rows  = $wpdb->get_results( $wpdb->prepare(
			"SELECT country, COUNT(*) c FROM {$t['carts']} AS x WHERE x.created_at >= %s GROUP BY country ORDER BY c DESC LIMIT 200",
			self::since( 365 )
		) );
		$opts = array();
		foreach ( $rows as $r ) {
			$opts[ '' === $r->country ? '--' : $r->country ] = (int) $r->c;
		}
		foreach ( $codes as $c ) {
			$opts[ $c ] = $opts[ $c ] ?? 0;
		}
		$name  = function ( $c ) {
			return '--' === $c ? _x( 'Unknown', 'country', 'store-insights' ) : SI_Geo::country_name( $c );
		};
		$label = $codes ? implode( ', ', array_map( $name, array_slice( $codes, 0, 3 ) ) ) . ( count( $codes ) > 3 ? ' +' . ( count( $codes ) - 3 ) : '' ) : __( 'all countries', 'store-insights' );

		echo '<div class="si-journey-bar" data-si-tab="' . esc_attr__( 'Where they leave', 'store-insights' ) . '">' . __( '<span>The customer journey is shown for:</span> ', 'store-insights' ); // phpcs:ignore
		echo '<details class="si-cc"><summary class="si-cc-btn">' . esc_html( $label ) . ' <span class="si-cc-caret" aria-hidden="true">&#9662;</span></summary><div class="si-cc-pop">';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="si_save_journey">';
		wp_nonce_field( 'si_save_journey' );
		echo __( '<input type="search" class="si-cc-search" placeholder="Search country…" aria-label="Search country"><div class="si-cc-list">', 'store-insights' );
		foreach ( $opts as $c => $n ) {
			printf(
				'<label data-name="%s"><input type="checkbox" name="journey_cc[]" value="%s"%s> <span class="si-flag">%s</span> <span class="si-cc-name">%s</span> <span class="si-cc-num">%s</span></label>',
				esc_attr( mb_strtolower( $name( $c ) . ' ' . $c ) ),
				esc_attr( $c ),
				checked( in_array( $c, $codes, true ), true, false ),
				'--' === $c ? '&#10067;' : SI_Geo::flag( $c ), // phpcs:ignore
				esc_html( $name( $c ) ),
				$n ? esc_html( self::n( $n ) ) . __( ' carts', 'store-insights' ) : ''
			);
		}
		echo __( '</div><p class="si-muted si-cc-hint">With no countries selected, the journey is shown for all.</p><div class="si-cc-foot"><span></span><button type="submit" class="button button-primary">Save</button></div></form></div></details></div>', 'store-insights' );
	}

	public static function save_journey() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( __( 'You do not have permission.', 'store-insights' ) );
		}
		check_admin_referer( 'si_save_journey' );
		$list = array();
		foreach ( (array) ( $_POST['journey_cc'] ?? array() ) as $c ) {
			$c = strtoupper( sanitize_text_field( wp_unslash( $c ) ) );
			if ( '--' === $c || preg_match( '/^[A-Z]{2}$/', $c ) ) {
				$list[] = $c;
			}
		}
		$s                      = SI_Settings::all();
		$s['journey_countries'] = array_values( array_unique( $list ) );
		SI_Settings::update( $s );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : self::url( array( 'tab' => 'carts' ) ) );
		exit;
	}

	/** Fake carts from bots: how many, their value, and a clean-up button. */
	private static function junk_panel() {
		$st   = SI_Cart::junk_stats();
		$auto = (bool) SI_Settings::get( 'bot_carts_auto' );
		$last = get_option( 'si_junk_cleaned' );
		if ( isset( $_GET['si_junk'] ) && is_array( $last ) ) {
			/* translators: %s: number of carts */
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( sprintf( _n( '%s fake cart was deleted.', '%s fake carts were deleted.', (int) $last['n'], 'store-insights' ), self::n( $last['n'] ) ) ) . '</p></div>';
		}
		echo '<section class="si-panel si-junk' . ( $st['n'] ? ' has-junk' : '' ) . '" data-si-tab="' . esc_attr__( 'Fake carts', 'store-insights' ) . '"><div class="si-junk-main">';
		if ( $st['n'] ) {
			/* translators: %s: number of carts */
			echo '<h3><span class="dashicons dashicons-warning" aria-hidden="true"></span> ' . esc_html( sprintf( _n( '%s cart probably made by a bot', '%s carts probably made by bots', $st['n'], 'store-insights' ), self::n( $st['n'] ) ) ) . '</h3>';
			echo '<p>' . esc_html__( 'No email, no logged-in customer, no order – and not a single page was viewed. Bots that open “Add to cart” links leave such carts; they inflate the abandoned carts and the value in them.', 'store-insights' ) . '</p>';
			/* translators: 1: value, 2: first date, 3: last date */
			echo '<p class="si-muted">' . esc_html( sprintf( __( 'Value in them: %1$s · from %2$s to %3$s', 'store-insights' ), SI_Recovery::plain_price( $st['value'] ), wp_date( 'j M Y', self::gmt_ts( $st['first'] ) ), wp_date( 'j M Y', self::gmt_ts( $st['last'] ) ) ) ) . '</p>';
		} else {
			echo '<h3><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span> ' . esc_html__( 'No fake carts', 'store-insights' ) . '</h3>';
		}
		echo '</div><div class="si-junk-actions">';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="si_clean_junk">';
		wp_nonce_field( 'si_clean_junk' );
		if ( $st['n'] ) {
			/* translators: %s: number of carts */
			$confirm = sprintf( __( 'Delete %s fake carts? Real carts (with an email, a customer, an order or viewed pages) are not touched.', 'store-insights' ), self::n( $st['n'] ) );
			echo '<button type="submit" name="do" value="clean" class="button button-primary" onclick="return confirm(' . esc_attr( wp_json_encode( $confirm ) ) . ')">' . esc_html( sprintf( __( 'Clean %s', 'store-insights' ), self::n( $st['n'] ) ) ) . '</button>';
		}
		echo '<label class="si-junk-auto"><input type="checkbox" name="auto" value="1" ' . checked( $auto, true, false ) . ' onchange="this.form.querySelector(\'[name=do][value=auto]\').click()"> ' . esc_html__( 'Clean automatically every day', 'store-insights' ) . '</label>';
		echo '<button type="submit" name="do" value="auto" class="screen-reader-text">' . esc_html__( 'Save', 'store-insights' ) . '</button>';
		if ( is_array( $last ) && empty( $_GET['si_junk'] ) ) {
			/* translators: 1: number, 2: time ago */
			echo '<span class="si-muted si-junk-last">' . esc_html( sprintf( __( 'Last clean-up: %1$s carts, %2$s ago', 'store-insights' ), self::n( $last['n'] ), human_time_diff( (int) $last['time'] ) ) ) . '</span>';
		}
		echo '</form></div></section>';
	}

	public static function clean_junk() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'store-insights' ) );
		}
		check_admin_referer( 'si_clean_junk' );
		$args = array( 'tab' => 'carts' );
		if ( isset( $_POST['do'] ) && 'clean' === $_POST['do'] ) {
			SI_Cart::clean_junk();
			$args['si_junk'] = 1;
		} else {
			$s                   = SI_Settings::all();
			$s['bot_carts_auto'] = empty( $_POST['auto'] ) ? 0 : 1;
			SI_Settings::update( $s );
		}
		wp_safe_redirect( self::url( $args ) );
		exit;
	}

	private static function tab_carts( $days ) {
		global $wpdb;
		$t      = SI_Install::tables();
		$since  = self::since( $days );
		$status = isset( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : 'abandoned';
		$status = ( 'all' === $status || isset( self::statuses()[ $status ] ) ) ? $status : 'abandoned';
		$paged  = self::paged();
		$per    = self::per_page( 30 );

		// Най-често изоставяни продукти.
		$blobs = $wpdb->get_col( $wpdb->prepare(
			"SELECT items FROM {$t['carts']} WHERE " . self::fc() . "status IN ('abandoned','lost') AND created_at >= %s ORDER BY id DESC LIMIT 2000",
			$since
		) );
		$agg = array();
		foreach ( $blobs as $blob ) {
			$items = json_decode( (string) $blob, true );
			foreach ( is_array( $items ) ? $items : array() as $it ) {
				if ( in_array( (int) $it['product_id'], SI_Sales::excluded(), true ) || in_array( (int) $it['variation_id'], SI_Sales::excluded(), true ) ) {
					continue;
				}
				$key = (int) $it['product_id'] . ':' . (int) $it['variation_id'];
				if ( ! isset( $agg[ $key ] ) ) {
					$agg[ $key ] = array( 'name' => $it['name'], 'id' => (int) $it['product_id'], 'carts' => 0, 'qty' => 0, 'value' => 0 );
				}
				$agg[ $key ]['carts']++;
				$agg[ $key ]['qty']   += (int) $it['qty'];
				$agg[ $key ]['value'] += (float) $it['price'] * (int) $it['qty'];
			}
		}
		uasort( $agg, function ( $a, $b ) {
			return $b['carts'] <=> $a['carts'];
		} );
		$out = array();
		foreach ( array_slice( $agg, 0, 10 ) as $p ) {
			$link  = get_edit_post_link( $p['id'] );
			$out[] = array(
				$link ? '<a href="' . esc_url( $link ) . '">' . esc_html( $p['name'] ) . '</a>' : esc_html( $p['name'] ),
				self::n( $p['carts'] ),
				self::n( $p['qty'] ),
				wc_price( $p['value'] ),
			);
		}
		echo __( '<h2>Most abandoned products</h2>', 'store-insights' );
		self::table( array( __( 'Product', 'store-insights' ), __( 'In how many carts', 'store-insights' ), __( 'Units', 'store-insights' ), __( 'Value', 'store-insights' ) ), $out, __( 'No abandoned carts for the period.', 'store-insights' ) );

		// Изоставени колички по държави (без текущия филтър, за да се вижда изборът).
		self::$no_filter = true;
		$by_cc = $wpdb->get_results( $wpdb->prepare(
			"SELECT country, COUNT(*) c, SUM(cart_total) v FROM {$t['carts']} WHERE status IN ('abandoned','lost') AND created_at >= %s GROUP BY country ORDER BY c DESC LIMIT 14",
			$since
		) );
		self::$no_filter = false;
		if ( $by_cc ) {
			$codes = self::cc_codes();
			echo __( '<h2>Abandoned carts by country</h2><div class="si-chips" role="group" aria-label="Filter by country">', 'store-insights' );
			printf(
				__( '<a href="%s" class="si-chip%s">All countries</a>', 'store-insights' ),
				esc_url( self::url( array( 'tab' => 'carts', 'days' => $days, 'status' => 'abandoned', 'cc' => '' ) ) ),
				$codes ? '' : ' is-on'
			);
			foreach ( $by_cc as $r ) {
				$code = '' === $r->country ? '--' : $r->country;
				printf(
					__( '<a href="%s" class="si-chip%s" title="%s in abandoned carts">%s %s <span class="si-chip-num">%s</span></a>', 'store-insights' ),
					esc_url( self::url( array( 'tab' => 'carts', 'days' => $days, 'status' => 'abandoned', 'cc' => $code ) ) ),
					in_array( $code, $codes, true ) ? ' is-on' : '',
					esc_attr( SI_Recovery::plain_price( $r->v ) ),
					'--' === $code ? '' : '<span class="si-flag">' . SI_Geo::flag( $code ) . '</span>', // phpcs:ignore
					esc_html( '--' === $code ? _x( 'Unknown', 'country', 'store-insights' ) : SI_Geo::country_name( $code ) ),
					esc_html( self::n( $r->c ) )
				);
			}
			echo '</div>';
		}

		self::junk_panel();
		self::journey_picker();
		self::exit_panel( $since );
		self::errors_panel( $since );

		// Филтър по статус.
		$counts = $wpdb->get_results( $wpdb->prepare(
			"SELECT status, COUNT(*) c FROM {$t['carts']} WHERE " . self::fc() . "created_at >= %s GROUP BY status",
			$since
		), OBJECT_K );
		$sum = 0;
		foreach ( $counts as $c ) {
			$sum += (int) $c->c;
		}
		echo '<h2 data-si-default="1">' . esc_html__( 'Carts', 'store-insights' ) . '</h2><nav class="si-pills" aria-label="' . esc_attr__( 'Status', 'store-insights' ) . '">';
		$links = array( 'all' => array( __( 'All', 'store-insights' ), $sum ) );
		foreach ( self::statuses() as $key => $label ) {
			$links[ $key ] = array( $label, isset( $counts[ $key ] ) ? (int) $counts[ $key ]->c : 0 );
		}
		foreach ( $links as $key => $l ) {
			printf(
				'<a href="%s" class="si-pill si-pill-%s%s"%s>%s <span class="si-pill-num">%s</span></a>',
				esc_url( self::url( array( 'tab' => 'carts', 'days' => $days, 'status' => $key ) ) ),
				esc_attr( $key ),
				$key === $status ? ' is-current' : '',
				$key === $status ? ' aria-current="page"' : '',
				esc_html( $l[0] ),
				esc_html( self::n( $l[1] ) )
			);
		}
		echo '</nav>';

		$where = 'created_at >= %s';
		$args  = array( $since );
		if ( 'all' !== $status ) {
			$where .= ' AND status = %s';
			$args[] = $status;
		}
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t['carts']} WHERE " . self::fc() . "$where", $args ) );
		$rows  = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$t['carts']} WHERE " . self::fc() . "$where ORDER BY updated_at DESC LIMIT %d OFFSET %d",
			array_merge( $args, array( $per, ( $paged - 1 ) * $per ) )
		) );

		$steps_on = count( array_filter( SI_Settings::get( 'steps' ), function ( $s ) {
			return ! empty( $s['enabled'] );
		} ) );

		$sess = array();
		$sids = array_filter( wp_list_pluck( $rows, 'session_id' ) );
		if ( $sids ) {
			$ph   = implode( ',', array_fill( 0, count( $sids ), '%s' ) );
			$sess = $wpdb->get_results( $wpdb->prepare(
				"SELECT session_id, source, medium, keyword, landing_page FROM {$t['sessions']} WHERE " . self::fc() . "session_id IN ($ph)",
				array_values( $sids )
			), OBJECT_K );
		}

		$journeys = self::load_journeys( $rows );

		$out = array();
		foreach ( $rows as $r ) {
			$kw    = isset( $sess[ $r->session_id ] ) ? SI_GSC::keyword_html( $sess[ $r->session_id ] ) : '';
			$items = json_decode( (string) $r->items, true );
			$list  = '<ul class="si-items">';
			foreach ( is_array( $items ) ? $items : array() as $it ) {
				$list .= '<li>' . esc_html( $it['name'] ) . ' <span class="si-muted">&times; ' . (int) $it['qty'] . '</span></li>';
			}
			$list .= '</ul>';

			if ( $r->email ) {
				$client = esc_html( $r->email ) . ( $r->first_name ? '<br><span class="si-muted">' . esc_html( $r->first_name ) . '</span>' : '' );
			} else {
				$client = __( '<span class="si-muted">Guest without email</span>', 'store-insights' );
			}
			if ( $r->user_id ) {
				$client .= '<br><a href="' . esc_url( get_edit_user_link( $r->user_id ) ) . __( '">account</a>', 'store-insights' );
			}

			$emails = (int) $r->emails_sent . ' / ' . $steps_on;
			if ( $r->unsubscribed ) {
				$emails .= __( '<br><span class="si-muted">unsubscribed</span>', 'store-insights' );
			} elseif ( $r->skip_reason ) {
				$labels  = SI_Recovery::skip_labels();
				$emails .= __( '<br><span class="si-muted">no emails: ', 'store-insights' ) . esc_html( isset( $labels[ $r->skip_reason ] ) ? $labels[ $r->skip_reason ] : $r->skip_reason ) . '</span>';
			}

			$order_cell = '—';
			if ( $r->order_id ) {
				$order      = wc_get_order( $r->order_id );
				$order_cell = $order
					? '<a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( $order->get_order_number() ) . '</a><br>' . wc_price( $r->order_total, array( 'currency' => $r->currency ) )
					: '#' . (int) $r->order_id;
			}

			$client .= '<br><a href="' . esc_url( self::url( array( 'tab' => 'visitor', 'vid' => $r->visitor_id ) ) ) . __( '">journey on the site</a>', 'store-insights' );

			$out[] = array(
				esc_html( get_date_from_gmt( $r->updated_at, 'd.m.Y H:i' ) ),
				$client,
				SI_Geo::place_html( $r->country, $r->city ),
				$list,
				wc_price( $r->cart_total, array( 'currency' => $r->currency ) ),
				esc_html( '(direct)' === $r->source ? __( 'Direct', 'store-insights' ) : $r->source ) . '<br><span class="si-muted">' . esc_html( self::medium_label( $r->medium ) ) . '</span>' . ( $kw ? '<br>' . $kw : '' ),
				'<span class="si-status si-status-' . esc_attr( $r->status ) . '">' . esc_html( isset( self::statuses()[ $r->status ] ) ? self::statuses()[ $r->status ] : $r->status ) . '</span>',
				$emails,
				$r->coupon_code ? '<code>' . esc_html( strtoupper( $r->coupon_code ) ) . '</code>' : '—',
				$order_cell,
			);
			$last = count( $out ) - 1;
			if ( isset( $journeys[ $r->id ] ) ) {
				$jid            = 'si-j-' . (int) $r->id;
				$out[ $last ][] = '<button type="button" class="si-journey-btn" aria-expanded="false" aria-controls="' . esc_attr( $jid ) . __( '"><span class="si-journey-caret" aria-hidden="true">&#9656;</span> Journey<br><span class="si-muted">', 'store-insights' ) . esc_html( self::journey_summary( $journeys[ $r->id ] ) ) . '</span></button>';
				$out[ $last ]['__after'] = array( $jid, self::journey_html( $r, $journeys[ $r->id ] ) );
			} else {
				$out[ $last ][] = __( '<span class="si-muted" title="The journey is shown only for the selected countries">—</span>', 'store-insights' );
			}
		}
		self::table( array( __( 'Last activity', 'store-insights' ), __( 'Customer', 'store-insights' ), __( 'Location', 'store-insights' ), __( 'Products', 'store-insights' ), __( 'Value', 'store-insights' ), __( 'Source', 'store-insights' ), __( 'Status', 'store-insights' ), __( 'Emails', 'store-insights' ), __( 'Coupon', 'store-insights' ), __( 'Order', 'store-insights' ), __( 'Journey', 'store-insights' ) ), $out, __( 'No carts with this status for the period.', 'store-insights' ) );

		self::pager( $total, $paged, $per );
	}
}
