<?php
defined( 'ABSPATH' ) || exit;

/**
 * Reports for the mobile app – the same data as the admin tabs (Sales, Products, Audience, Pages, Sources,
 * Keywords, AI, Blocking), as a list of generic sections the app renders: kpis, bars, list, toggles, note.
 * All strings are plain text (the app escapes them); numbers and money are formatted here.
 * GET  /app/report/<name>?period=today|7|30|month|year
 * POST /app/security {op, value, key, on} – quick blocking actions and protection switches.
 */
class SI_App_Reports {

	const NAMES = array( 'sales', 'products', 'audience', 'pages', 'sources', 'seo', 'ai', 'security' );

	/** SI_Settings flags that can be switched from the app. */
	const SI_KEYS = array( 'block_enabled', 'guard_enabled', 'guard_fake_bots', 'guard_tools', 'guard_seo', 'guard_cart_bots', 'guard_rate' );

	/** SI_CF (request limit) flags – administrators only. */
	const CF_KEYS = array( 'monitor_only', 'count_enabled' );

	public static function routes() {
		$can = function () {
			return current_user_can( 'manage_woocommerce' );
		};
		register_rest_route( SI_App_API::NS, '/app/report/(?P<name>[a-z]+)', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'report' ),
			'permission_callback' => $can,
			'args'                => array( 'period' => array( 'default' => 'today', 'enum' => SI_App::PERIODS ) ),
		) );
		register_rest_route( SI_App_API::NS, '/app/security', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'security_action' ),
			'permission_callback' => $can,
		) );
	}

	/* ---------- Helpers ---------- */

	private static function money( $v ) {
		return html_entity_decode( wp_strip_all_tags( wc_price( (float) $v ) ), ENT_QUOTES, 'UTF-8' );
	}

	private static function n( $v, $dec = 0 ) {
		return number_format_i18n( (float) $v, $dec );
	}

	private static function txt( $s ) {
		return trim( html_entity_decode( wp_strip_all_tags( (string) $s ), ENT_QUOTES, 'UTF-8' ) );
	}

	private static function flag( $cc ) {
		return $cc ? html_entity_decode( SI_Geo::flag( $cc ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '';
	}

	private static function g( $ts ) {
		return gmdate( 'Y-m-d H:i:s', (int) $ts );
	}

	private static function ts( $mysql_gmt ) {
		return $mysql_gmt ? (int) strtotime( $mysql_gmt . ' UTC' ) : 0;
	}

	private static function ago( $ts ) {
		/* translators: %s: time, e.g. “3 hours” */
		return $ts ? sprintf( __( '%s ago', 'store-insights' ), human_time_diff( (int) $ts ) ) : '';
	}

	private static function delta( $cur, $old ) {
		return $old > 0 ? (int) round( ( $cur - $old ) / $old * 100 ) : null;
	}

	private static function pct( $a, $b ) {
		return $b > 0 ? $a / $b * 100 : null;
	}

	private static function pct_txt( $v ) {
		return null === $v ? '—' : number_format_i18n( $v, $v < 10 ? 1 : 0 ) . '%';
	}

	private static function ucfirst( $s ) {
		return mb_strtoupper( mb_substr( (string) $s, 0, 1 ) ) . mb_substr( (string) $s, 1 );
	}

	private static function country( $cc ) {
		return '' === (string) $cc ? _x( 'Unknown', 'country', 'store-insights' ) : SI_Geo::country_name( $cc );
	}

	private static function source_name( $source, $medium = '' ) {
		if ( 'ai' === $medium ) {
			return SI_AI::assistant_name( $source );
		}
		return '(direct)' === $source || '' === (string) $source ? __( 'Direct', 'store-insights' ) : $source;
	}

	private static function channel( $medium ) {
		return self::ucfirst( SI_Admin::medium_label( '' === (string) $medium ? '(none)' : $medium ) );
	}

	/** Page name: the recorded title without the “– Shop name” suffix, or a name made from the address. */
	private static function page_title( $path, $title = '' ) {
		$title = self::txt( $title );
		if ( '' !== $title ) {
			$title = trim( preg_replace( '/\s+[–|\-]\s+' . preg_quote( self::txt( get_bloginfo( 'name' ) ), '/' ) . '.*$/u', '', $title ) );
		}
		return '' !== $title ? $title : self::txt( SI_Admin::page_name( $path ) );
	}

	private static function product_id( $id ) {
		$p = wc_get_product( (int) $id );
		if ( ! $p ) {
			return array( 0, __( 'Deleted product #', 'store-insights' ) . (int) $id, null );
		}
		return array( $p->get_parent_id() ? $p->get_parent_id() : $p->get_id(), self::txt( $p->get_name() ), $p );
	}

	/** The app’s country filter for pageviews / events (through their session): “ AND {alias}session_id IN (…)”. */
	private static function pv_cc( $alias = '' ) {
		$cc = SI_App::cc_sql();
		if ( '' === $cc ) {
			return '';
		}
		$t = SI_Install::tables();
		return " AND {$alias}session_id IN (SELECT session_id FROM {$t['sessions']} WHERE 1=1{$cc})";
	}

	/** Same periods as SI_App::data(): start, previous comparable period (up to the same moment) and title. */
	private static function period( $period ) {
		$now   = time();
		$tz    = wp_timezone();
		$today = new DateTimeImmutable( 'today', $tz );
		$nowdt = new DateTimeImmutable( 'now', $tz );
		switch ( $period ) {
			case 'year':
				$start  = $today->setDate( (int) $today->format( 'Y' ), 1, 1 );
				$pstart = $start->modify( '-1 year' );
				/* translators: %s: year */
				$title  = sprintf( __( 'This year %s', 'store-insights' ), $nowdt->format( 'Y' ) );
				break;
			case 'month':
				$start  = $today->setDate( (int) $today->format( 'Y' ), (int) $today->format( 'n' ), 1 );
				$pstart = $start->modify( '-1 month' );
				$title  = wp_date( 'F Y', $now );
				break;
			case '24h':
				$start = $nowdt->setTime( (int) $nowdt->format( 'G' ), 0 )->sub( new DateInterval( 'PT23H' ) );
				$pstart = $start->sub( new DateInterval( 'PT24H' ) );
				$title = __( '24 hours', 'store-insights' );
				break;
			case '90':
			case '365':
			case '7':
			case '30':
				$days   = (int) $period;
				$start  = $today->modify( '-' . ( $days - 1 ) . ' days' );
				$pstart = $start->modify( '-' . $days . ' days' );
				/* translators: %d: number of days */
				$title  = sprintf( __( 'Last %d days', 'store-insights' ), $days );
				break;
			default:
				$period = 'today';
				$start  = $today;
				$pstart = $today->modify( '-1 day' );
				$title  = __( 'Today', 'store-insights' );
		}
		$from = $start->getTimestamp();
		return array(
			'key'   => $period,
			'from'  => $from,
			'now'   => $now,
			'since' => self::g( $from ),
			'prev'  => array( $pstart->getTimestamp(), $pstart->getTimestamp() + ( $now - $from ) ),
			'days'  => max( 1, (int) ceil( ( $now - $from ) / DAY_IN_SECONDS ) ),
			'title' => $title,
		);
	}

	/* ---------- Section builders ---------- */

	private static function kpis( $items, $title = '' ) {
		$s = array( 'type' => 'kpis', 'items' => array_values( $items ) );
		if ( '' !== $title ) {
			$s['title'] = $title;
		}
		return $s;
	}

	private static function kpi( $label, $value, $note = '', $delta = false ) {
		$k = array( 'label' => $label, 'value' => (string) $value );
		if ( '' !== (string) $note ) {
			$k['note'] = (string) $note;
		}
		if ( false !== $delta ) {
			$k['delta'] = null === $delta ? null : (int) $delta;
		}
		return $k;
	}

	/** Bars; without data it becomes an empty list, so the section is still visible with its message. */
	private static function bars( $title, $items, $empty = '', $note = '' ) {
		if ( ! $items ) {
			return self::listing( $title, array(), $empty, $note );
		}
		$s = array( 'type' => 'bars', 'title' => $title, 'items' => array_values( $items ) );
		if ( '' !== $note ) {
			$s['note'] = $note;
		}
		return $s;
	}

	private static function bar( $label, $value, $n, $sub = '', $flag = '', $href = '' ) {
		$b = array( 'label' => (string) $label, 'value' => (string) $value, 'n' => (float) $n );
		if ( '' !== (string) $sub ) {
			$b['sub'] = (string) $sub;
		}
		if ( '' !== (string) $flag ) {
			$b['flag'] = (string) $flag;
		}
		if ( '' !== (string) $href ) {
			$b['href'] = (string) $href;
		}
		return $b;
	}

	private static function listing( $title, $items, $empty = '', $note = '' ) {
		$s = array( 'type' => 'list', 'title' => $title, 'items' => array_values( $items ) );
		if ( '' !== $note ) {
			$s['note'] = $note;
		}
		$s['empty'] = '' !== $empty ? $empty : __( 'No data for the selected period.', 'store-insights' );
		return $s;
	}

	private static function item( $title, $sub = '', $value = '', $tag = null, $href = '', $actions = array() ) {
		$i = array( 'title' => (string) $title );
		if ( '' !== (string) $sub ) {
			$i['sub'] = (string) $sub;
		}
		if ( '' !== (string) $value ) {
			$i['value'] = (string) $value;
		}
		if ( $tag ) {
			$i['tag'] = array( 'text' => (string) $tag[0], 'tone' => $tag[1] );
		}
		if ( '' !== (string) $href ) {
			$i['href'] = (string) $href;
		}
		if ( $actions ) {
			$i['actions'] = $actions;
		}
		return $i;
	}

	private static function note( $text, $tone = 'info' ) {
		return array( 'type' => 'note', 'text' => (string) $text, 'tone' => $tone );
	}

	/** Top N of a [label => count] map plus “Other”, as bars. */
	private static function share_bars( $rows, $label_cb, $limit = 6 ) {
		$total = 0;
		foreach ( $rows as $r ) {
			$total += (int) $r->c;
		}
		$out   = array();
		$other = 0;
		foreach ( $rows as $i => $r ) {
			if ( $i < $limit ) {
				$label = '' === (string) $r->k ? __( 'Unknown', 'store-insights' ) : call_user_func( $label_cb, $r->k );
				$out[] = self::bar( $label, self::n( $r->c ) . ' (' . self::pct_txt( self::pct( (int) $r->c, $total ) ) . ')', (int) $r->c );
			} else {
				$other += (int) $r->c;
			}
		}
		if ( $other ) {
			$out[] = self::bar( __( 'Other', 'store-insights' ), self::n( $other ) . ' (' . self::pct_txt( self::pct( $other, $total ) ) . ')', $other );
		}
		return $out;
	}

	/* ---------- GET /app/report/<name> ---------- */

	public static function report( WP_REST_Request $req ) {
		$name = sanitize_key( (string) $req['name'] );
		if ( ! in_array( $name, self::NAMES, true ) ) {
			return new WP_Error( 'not_found', __( 'Not found.', 'store-insights' ), array( 'status' => 404 ) );
		}
		$period = (string) $req->get_param( 'period' );
		// Kept for 10 minutes (today – 2 minutes); a new order or a change from the plugin clears it.
		$out = SI_Cache::remember( array( 'app_report', $name, $period, get_current_user_id(), SI_App::cc() ), in_array( $period, array( '', 'today' ), true ) ? 2 * MINUTE_IN_SECONDS : SI_Cache::REPORT, function () use ( $name, $period ) {
			$p        = self::period( $period );
			$sections = call_user_func( array( __CLASS__, 'r_' . $name ), $p );
			return array(
				'title'     => $p['title'],
				'generated' => wp_date( 'H:i' ),
				'sections'  => array_values( array_filter( $sections ) ),
			);
		}, false );
		return rest_ensure_response( $out );
	}

	/* ---------- Sales ---------- */

	private static function r_sales( $p ) {
		$cc   = SI_App::cc();
		$cur  = SI_Sales::aggregate( self::g( $p['from'] ), self::g( $p['now'] + 60 ), 'product', $cc );
		$prev = SI_Sales::aggregate( self::g( $p['prev'][0] ), self::g( $p['prev'][1] ), 'product', $cc );
		$ct   = $cur['totals'];
		$pt   = $prev['totals'];
		$out  = array();

		$out[] = self::kpis( array(
			self::kpi( __( 'Net revenue', 'store-insights' ), self::money( $ct['revenue'] ), __( 'Excluding VAT and shipping, after discounts. Excluded products are not counted.', 'store-insights' ), self::delta( $ct['revenue'], $pt['revenue'] ) ),
			self::kpi( __( 'Orders', 'store-insights' ), self::n( $ct['orders'] ), '', self::delta( $ct['orders'], $pt['orders'] ) ),
			self::kpi( __( 'Units sold', 'store-insights' ), self::n( $ct['qty'] ), '', self::delta( $ct['qty'], $pt['qty'] ) ),
			self::kpi( __( 'Products sold', 'store-insights' ), self::n( $ct['products'] ), __( 'different products', 'store-insights' ) ),
		) );

		// Best-selling products.
		$rows = array_values( (array) $cur['rows'] );
		usort( $rows, function ( $a, $b ) {
			return ( (float) $b->qty <=> (float) $a->qty ) ?: ( (float) $b->revenue <=> (float) $a->revenue );
		} );
		$bars = array();
		foreach ( array_slice( $rows, 0, 15 ) as $r ) {
			list( $pid, $name ) = self::product_id( $r->id );
			/* translators: %s: number of orders */
			$bars[] = self::bar( $name, self::n( $r->qty ) . ' ' . __( 'pcs', 'store-insights' ), (float) $r->qty, self::money( $r->revenue ) . ' · ' . sprintf( __( 'orders: %s', 'store-insights' ), self::n( $r->orders ) ), '', $pid ? '#/product/' . $pid : '' );
		}
		$out[] = self::bars( __( 'Best-selling products', 'store-insights' ), $bars, __( 'No sales in this period.', 'store-insights' ) );

		// When they will run out.
		$s     = SI_Settings::all();
		$tags  = array(
			'out'  => array( __( 'Out of stock', 'store-insights' ), 'bad' ),
			'now'  => array( __( 'Order now', 'store-insights' ), 'bad' ),
			'soon' => array( __( 'Soon', 'store-insights' ), 'warn' ),
		);
		$items = array();
		foreach ( SI_Sales::forecast( (int) $s['stock_days'], (int) $s['stock_lead'], (int) $s['stock_cover'] ) as $f ) {
			if ( 'ok' === $f['status'] ) {
				continue;
			}
			$pr    = $f['product'];
			$pid   = $pr->get_parent_id() ? $pr->get_parent_id() : $pr->get_id();
			$items[] = self::item(
				self::txt( $pr->get_name() ),
				/* translators: 1: stock, 2: sales per week, 3: suggested restock */
				sprintf( __( 'Stock: %1$s · %2$s per week · restock %3$s pcs', 'store-insights' ), self::n( $f['stock'] ), self::n( $f['per_day'] * 7, 1 ), self::n( $f['reorder'] ) ),
				$f['stock'] > 0 ? self::n( floor( $f['days'] ) ) . ' ' . __( 'days left', 'store-insights' ) : __( 'losing sales', 'store-insights' ),
				$tags[ $f['status'] ],
				'#/product/' . $pid
			);
			if ( count( $items ) >= 15 ) {
				break;
			}
		}
		/* translators: 1: days of sales, 2: delivery days */
		$out[] = self::listing( __( 'When they will run out', 'store-insights' ), $items, __( 'No products running out soon.', 'store-insights' ), sprintf( __( 'Based on average sales over the last %1$d days and %2$d days for delivery.', 'store-insights' ), (int) $s['stock_days'], (int) $s['stock_lead'] ) );

		// Repeat customers.
		$r     = SI_Customers::report( $p['from'], $cc );
		$out[] = self::kpis( array(
			/* translators: %s: number */
			self::kpi( __( 'Orders from returning customers', 'store-insights' ), self::pct_txt( $r['period_share'] ), sprintf( __( 'of %s orders in the period', 'store-insights' ), self::n( $r['period_orders'] ) ) ),
			/* translators: 1: repeat customers, 2: all */
			self::kpi( __( 'Customers who ordered again', 'store-insights' ), self::pct_txt( $r['repeat_rate'] ), sprintf( __( '%1$s of %2$s customers', 'store-insights' ), self::n( $r['repeat'] ), self::n( $r['customers'] ) ) ),
			/* translators: %d: days */
			self::kpi( __( 'Usual time to the next order', 'store-insights' ), null === $r['gap'] ? '—' : sprintf( _n( '%d day', '%d days', (int) $r['gap'], 'store-insights' ), (int) $r['gap'] ), __( 'median of all repeat orders', 'store-insights' ) ),
			/* translators: %s: orders */
			self::kpi( __( 'A customer spends in total', 'store-insights' ), self::money( $r['ltv'] ), sprintf( __( '%s orders on average', 'store-insights' ), number_format_i18n( $r['per_customer'], 1 ) ) ),
		), __( 'Repeat customers', 'store-insights' ) );

		$items = array();
		foreach ( array_slice( (array) $r['due'], 0, 10 ) as $c ) {
			$o    = wc_get_order( $c['order'] );
			$name = $o ? trim( $o->get_billing_first_name() . ' ' . $o->get_billing_last_name() ) : '';
			$items[] = self::item(
				$name ? $name : ( $c['email'] ? $c['email'] : __( 'Customer', 'store-insights' ) ),
				/* translators: %d: days */
				sprintf( _n( 'every %d day', 'every %d days', (int) $c['usual'], 'store-insights' ), (int) $c['usual'] ) . ' · ' . self::money( $c['total'] ),
				'',
				/* translators: %d: days */
				array( sprintf( _n( '%d day late', '%d days late', (int) $c['late'], 'store-insights' ), (int) $c['late'] ), 'warn' ),
				$o ? '#/order/' . $o->get_id() : ''
			);
		}
		$out[] = self::listing( __( 'Time to order again', 'store-insights' ), $items, __( 'Nobody is late right now.', 'store-insights' ), __( 'Customers who have passed their usual interval between orders – a short email or call now often brings the next order.', 'store-insights' ) );
		return $out;
	}

	/* ---------- Products ---------- */

	private static function r_products( $p ) {
		global $wpdb;
		$t     = SI_Install::tables();
		$since = $p['since'];
		$out   = array();

		// Product funnel: viewed → added to the cart → ordered.
		$f      = SI_Events::funnel( $since, SI_App::cc_sql( 's.country' ), SI_App::cc(), 40 );
		$tot    = $f['totals'];
		$cart_r = self::pct( $tot['add'], $tot['vis'] );
		$buy_r  = self::pct( $tot['ord'], $tot['add'] );
		$out[]  = self::kpis( array(
			self::kpi( self::ucfirst( __( 'viewed a product', 'store-insights' ) ), self::n( $tot['vis'] ) ),
			self::kpi( self::ucfirst( __( 'added to the cart', 'store-insights' ) ), self::n( $tot['add'] ), __( 'View → cart', 'store-insights' ) . ' ' . self::pct_txt( $cart_r ) ),
			self::kpi( self::ucfirst( __( 'orders', 'store-insights' ) ), self::n( $tot['ord'] ), __( 'Cart → order', 'store-insights' ) . ' ' . self::pct_txt( $buy_r ) ),
		), __( 'Product funnel', 'store-insights' ) );

		$items = array();
		foreach ( $f['rows'] as $r ) {
			$pr = wc_get_product( $r['id'] );
			if ( ! $pr ) {
				continue;
			}
			$cr  = self::pct( $r['add'], $r['vis'] );
			$br  = self::pct( $r['orders'], $r['add'] );
			$tag = null;
			if ( $r['vis'] >= 20 && null !== $cart_r && null !== $cr && $cr < $cart_r * 0.5 ) {
				$tag = array( __( 'many views, few adds', 'store-insights' ), 'warn' );
			} elseif ( $r['add'] >= 3 && null !== $buy_r && null !== $br && $br < $buy_r * 0.5 ) {
				$tag = array( __( 'added, but not bought', 'store-insights' ), 'bad' );
			} elseif ( $r['vis'] >= 10 && null !== $cart_r && null !== $cr && $cr > $cart_r * 1.5 ) {
				$tag = array( __( 'liked – show it more', 'store-insights' ), 'ok' );
			} elseif ( 'outofstock' === $pr->get_stock_status() ) {
				$tag = array( __( 'out of stock', 'store-insights' ), 'neutral' );
			}
			$items[] = self::item(
				self::txt( $pr->get_name() ),
				/* translators: 1: people who viewed, 2: people who added to cart, 3: orders */
				sprintf( __( '%1$s viewed · %2$s added · %3$s orders', 'store-insights' ), self::n( $r['vis'] ), self::n( $r['add'] ), self::n( $r['orders'] ) ),
				self::pct_txt( $cr ),
				$tag,
				'#/product/' . ( $pr->get_parent_id() ? $pr->get_parent_id() : $pr->get_id() )
			);
			if ( count( $items ) >= 20 ) {
				break;
			}
		}
		$out[] = self::listing( __( 'Most viewed products', 'store-insights' ), $items, __( 'No product views in this period yet. Adds to the cart are counted from this version on.', 'store-insights' ), __( 'The percentage is View → cart: what share of the viewers added the product to the cart.', 'store-insights' ) );

		// Viewed but out of stock + back-in-stock requests.
		$views   = $wpdb->get_results( $wpdb->prepare(
			"SELECT object_id id, COUNT(*) v, COUNT(DISTINCT visitor_id) u FROM {$t['pageviews']}
			 WHERE created_at >= %s AND page_type = 'product' AND object_id > 0" . self::pv_cc() . ' GROUP BY object_id ORDER BY v DESC LIMIT 300',
			$since
		), OBJECT_K );
		$waiting = SI_Stock_Alerts::waiting_by_product();
		$excl    = array_flip( SI_Sales::excluded() );
		$rows    = array();
		foreach ( array_unique( array_merge( array_keys( $views ), array_keys( $waiting ) ) ) as $id ) {
			$id = (int) $id;
			if ( isset( $excl[ $id ] ) ) {
				continue;
			}
			$pr = wc_get_product( $id );
			if ( ! $pr || $pr->is_in_stock() && empty( $waiting[ $id ] ) ) {
				continue;
			}
			$rows[] = array( 'id' => $id, 'p' => $pr, 'views' => isset( $views[ $id ] ) ? (int) $views[ $id ]->v : 0, 'uniq' => isset( $views[ $id ] ) ? (int) $views[ $id ]->u : 0, 'waiting' => (int) ( $waiting[ $id ] ?? 0 ) );
		}
		usort( $rows, function ( $a, $b ) {
			return ( $b['waiting'] * 5 + $b['views'] ) <=> ( $a['waiting'] * 5 + $a['views'] );
		} );
		$items = array();
		foreach ( array_slice( $rows, 0, 15 ) as $r ) {
			$items[] = self::item(
				self::txt( $r['p']->get_name() ),
				/* translators: 1: views, 2: visitors */
				sprintf( __( '%1$s views · %2$s visitors', 'store-insights' ), self::n( $r['views'] ), self::n( $r['uniq'] ) ),
				'',
				/* translators: %s: number of customers */
				$r['waiting'] ? array( sprintf( __( '%s waiting', 'store-insights' ), self::n( $r['waiting'] ) ), 'warn' ) : array( __( 'Out of stock', 'store-insights' ), 'neutral' ),
				'#/product/' . ( $r['p']->get_parent_id() ? $r['p']->get_parent_id() : $r['id'] )
			);
		}
		$out[] = self::listing( __( 'Viewed but out of stock', 'store-insights' ), $items, __( 'No out-of-stock products are being viewed or awaited in this period.', 'store-insights' ), __( 'Out-of-stock products that people look at or are waiting for. Restock the top ones first – the demand is already there.', 'store-insights' ) );

		// “Notify me” requests.
		$waiting_total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['alerts']} WHERE status = 'waiting'" ); // phpcs:ignore
		$sent          = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t['alerts']} WHERE status = 'sent' AND notified_at >= %s", $since ) );
		$conv          = $wpdb->get_row( $wpdb->prepare(
			"SELECT COUNT(DISTINCT a.id) n, COALESCE(SUM(c.order_total), 0) v FROM {$t['alerts']} a
			 JOIN {$t['carts']} c ON c.email = a.email AND c.status IN ('converted','recovered')
			  AND c.updated_at >= a.notified_at AND c.updated_at < DATE_ADD(a.notified_at, INTERVAL 14 DAY)
			 WHERE a.status = 'sent' AND a.notified_at >= %s",
			$since
		) );
		$out[] = self::kpis( array(
			self::kpi( __( 'Waiting for a notification', 'store-insights' ), self::n( $waiting_total ), __( 'customers in total', 'store-insights' ) ),
			self::kpi( __( 'Notifications sent', 'store-insights' ), self::n( $sent ), __( 'in the period', 'store-insights' ) ),
			self::kpi( __( 'Orders after a notification', 'store-insights' ), self::n( $conv ? $conv->n : 0 ), self::money( $conv ? $conv->v : 0 ) . ' ' . __( 'within 14 days', 'store-insights' ) ),
		), __( '“Notify me” requests', 'store-insights' ) );
		$items = array();
		foreach ( $wpdb->get_results( "SELECT product_id, variation_id, email, country, created_at FROM {$t['alerts']} WHERE status = 'waiting' ORDER BY created_at DESC LIMIT 10" ) as $a ) { // phpcs:ignore
			list( $pid, $name, $prod ) = self::product_id( $a->product_id );
			$var     = $a->variation_id ? wc_get_product( (int) $a->variation_id ) : null;
			$stock   = $var ? $var : $prod;
			$items[] = self::item(
				$name . ( $var ? ' – ' . self::txt( wc_get_formatted_variation( $var, true, false, false ) ) : '' ),
				trim( self::flag( $a->country ) . ' ' . $a->email ) . ' · ' . self::ago( self::ts( $a->created_at ) ),
				'',
				$stock && $stock->is_in_stock() ? array( __( 'back in stock – the email goes out within minutes', 'store-insights' ), 'ok' ) : null,
				$pid ? '#/product/' . $pid : ''
			);
		}
		$out[] = self::listing( __( 'Waiting', 'store-insights' ), $items, __( 'No requests here.', 'store-insights' ) );

		// Categories.
		$bars = array();
		foreach ( $wpdb->get_results( $wpdb->prepare(
			"SELECT object_id, COUNT(*) views, COUNT(DISTINCT visitor_id) uniq FROM {$t['pageviews']}
			 WHERE created_at >= %s AND page_type = 'category' AND object_id > 0" . self::pv_cc() . ' GROUP BY object_id ORDER BY views DESC LIMIT 15',
			$since
		) ) as $r ) {
			$term = get_term( (int) $r->object_id );
			/* translators: %s: number of visitors */
			$bars[] = self::bar( $term && ! is_wp_error( $term ) ? self::txt( $term->name ) : '#' . (int) $r->object_id, self::n( $r->views ), (int) $r->views, sprintf( __( '%s visitors', 'store-insights' ), self::n( $r->uniq ) ) );
		}
		$out[] = self::bars( __( 'Categories', 'store-insights' ), $bars );

		// Site search.
		$items = array();
		foreach ( $wpdb->get_results( $wpdb->prepare(
			"SELECT LOWER(search) q, COUNT(*) c, COUNT(DISTINCT visitor_id) v,
			        SUBSTRING_INDEX(GROUP_CONCAT(search_results ORDER BY created_at DESC), ',', 1) found FROM {$t['pageviews']}
			 WHERE created_at >= %s AND search <> ''" . self::pv_cc() . ' GROUP BY q ORDER BY c DESC LIMIT 15',
			$since
		) ) as $r ) {
			$zero    = '0' === (string) $r->found;
			/* translators: 1: number of visitors, 2: number of results */
			$items[] = self::item( $r->q, sprintf( __( '%s visitors', 'store-insights' ), self::n( $r->v ) ) . ( '-1' === (string) $r->found || null === $r->found || $zero ? '' : ' · ' . sprintf( __( 'results: %s', 'store-insights' ), self::n( $r->found ) ) ), self::n( $r->c ) . '×', $zero ? array( __( 'no results', 'store-insights' ), 'bad' ) : null );
		}
		$out[] = self::listing( __( 'What people search for on the site', 'store-insights' ), $items, __( 'No searches for the period.', 'store-insights' ) );

		$items = array();
		foreach ( $wpdb->get_results( $wpdb->prepare(
			"SELECT LOWER(search) q, COUNT(*) c, COUNT(DISTINCT visitor_id) v, MAX(created_at) last FROM {$t['pageviews']}
			 WHERE created_at >= %s AND search <> '' AND search_results = 0" . self::pv_cc() . ' GROUP BY q ORDER BY c DESC, last DESC LIMIT 15',
			$since
		) ) as $r ) {
			/* translators: %s: number of visitors */
			$items[] = self::item( $r->q, sprintf( __( '%s visitors', 'store-insights' ), self::n( $r->v ) ) . ' · ' . self::ago( self::ts( $r->last ) ), self::n( $r->c ) . '×' );
		}
		$out[] = self::listing( __( 'Searches without results', 'store-insights' ), $items, __( 'No searches without results for the period – or no data yet (the number of results is recorded from version 2.6).', 'store-insights' ), __( 'People searched for this on the site and found nothing. Add the product, put the word (or a synonym) in the title or description of a related product, or redirect to a suitable category.', 'store-insights' ) );
		return $out;
	}

	/* ---------- Audience ---------- */

	private static function r_audience( $p ) {
		global $wpdb;
		$t     = SI_Install::tables();
		$since = $p['since'];
		$cc    = SI_App::cc_sql();
		$out   = array();

		$nr  = $wpdb->get_row( $wpdb->prepare(
			"SELECT COUNT(DISTINCT visitor_id) v, COUNT(*) n,
			        COUNT(DISTINCT CASE WHEN is_returning = 0 THEN visitor_id END) new_v,
			        COUNT(DISTINCT CASE WHEN is_returning = 1 THEN visitor_id END) ret_v,
			        COUNT(DISTINCT CASE WHEN country <> '' THEN country END) countries,
			        COUNT(DISTINCT CASE WHEN city <> '' THEN CONCAT(country, city) END) cities,
			        AVG(pageviews) depth, SUM(pageviews <= 1) single,
			        AVG(LEAST(TIMESTAMPDIFF(SECOND, started_at, last_activity), 7200)) dur
			 FROM {$t['sessions']} WHERE started_at >= %s" . $cc,
			$since
		) );
		$old = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT visitor_id) FROM {$t['sessions']} WHERE started_at >= %s AND started_at < %s" . $cc, self::g( $p['prev'][0] ), self::g( $p['prev'][1] ) ) );
		$out[] = self::kpis( array(
			self::kpi( __( 'Visitors', 'store-insights' ), self::n( $nr->v ), '', self::delta( (int) $nr->v, $old ) ),
			self::kpi( __( 'New visitors', 'store-insights' ), self::n( $nr->new_v ) ),
			self::kpi( __( 'Returning', 'store-insights' ), self::n( $nr->ret_v ) ),
			self::kpi( __( 'Countries', 'store-insights' ), self::n( $nr->countries ), self::n( $nr->cities ) . ' ' . mb_strtolower( __( 'Cities', 'store-insights' ) ) ),
		) );
		$dur   = (int) round( (float) $nr->dur );
		$out[] = self::kpis( array(
			self::kpi( __( 'Visits', 'store-insights' ), self::n( $nr->n ) ),
			self::kpi( __( 'Pages per visit', 'store-insights' ), self::n( (float) $nr->depth, 1 ) ),
			/* translators: 1: minutes, 2: seconds */
			self::kpi( __( 'Average time on the site', 'store-insights' ), $dur >= 60 ? sprintf( __( '%1$d min %2$02d s', 'store-insights' ), intdiv( $dur, 60 ), $dur % 60 ) : sprintf( /* translators: %d: seconds */ __( '%d s', 'store-insights' ), $dur ) ),
			self::kpi( __( 'Left after one page', 'store-insights' ), self::pct_txt( self::pct( (int) $nr->single, (int) $nr->n ) ), __( 'visits with a single page view', 'store-insights' ) ),
		), __( 'Engagement', 'store-insights' ) );

		// Countries with orders and revenue (from the tracked carts).
		$total = max( 1, (int) $nr->v );
		$money = $wpdb->get_results( $wpdb->prepare(
			"SELECT country, SUM(status IN ('converted','recovered')) orders, SUM(CASE WHEN status IN ('converted','recovered') THEN order_total ELSE 0 END) revenue
			 FROM {$t['carts']} WHERE created_at >= %s" . $cc . ' GROUP BY country',
			$since
		), OBJECT_K );
		$bars = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT country, COUNT(DISTINCT visitor_id) v FROM {$t['sessions']} WHERE started_at >= %s" . $cc . ' GROUP BY country ORDER BY v DESC LIMIT 15', $since ) ) as $r ) {
			$m      = $money[ $r->country ] ?? null;
			/* translators: %s: number of orders */
			$bars[] = self::bar( self::country( $r->country ), self::n( $r->v ) . ' (' . round( $r->v / $total * 100 ) . '%)', (int) $r->v, $m && $m->orders ? sprintf( __( 'orders: %s', 'store-insights' ), self::n( $m->orders ) ) . ' · ' . self::money( $m->revenue ) : '', self::flag( $r->country ) );
		}
		$out[] = self::bars( __( 'Countries', 'store-insights' ), $bars );

		$bars = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT country, region, city, COUNT(DISTINCT visitor_id) v FROM {$t['sessions']} WHERE started_at >= %s AND city <> ''" . $cc . ' GROUP BY country, region, city ORDER BY v DESC LIMIT 15', $since ) ) as $r ) {
			$bars[] = self::bar( $r->city, self::n( $r->v ), (int) $r->v, trim( implode( ', ', array_filter( array( $r->region !== $r->city ? $r->region : '', SI_Geo::country_name( $r->country ) ) ) ) ), self::flag( $r->country ) );
		}
		$out[] = self::bars( __( 'Cities', 'store-insights' ), $bars, __( 'No city data yet. Cities come from ipinfo.io or Cloudflare – see Settings → Tracking and geolocation.', 'store-insights' ) );

		$dims = array(
			'device'   => array( __( 'Device', 'store-insights' ), array( 'SI_Admin', 'device_label' ) ),
			'browser'  => array( __( 'Browser', 'store-insights' ), 'strval' ),
			'os'       => array( __( 'Operating system', 'store-insights' ), 'strval' ),
			'language' => array( __( 'Browser language', 'store-insights' ), 'strval' ),
		);
		foreach ( $dims as $col => $d ) {
			$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT {$col} k, COUNT(*) c FROM {$t['sessions']} WHERE started_at >= %s" . $cc . " GROUP BY {$col} ORDER BY c DESC LIMIT 50", $since ) ); // phpcs:ignore
			$out[] = self::bars( $d[0], self::share_bars( $rows, $d[1] ) );
		}

		// When they visit: by day of the week, plus the busiest hour.
		$off  = (int) wp_timezone()->getOffset( new DateTime( 'now', new DateTimeZone( 'UTC' ) ) );
		$dw   = array();
		$hour = array();
		foreach ( $wpdb->get_results( $wpdb->prepare(
			"SELECT DAYOFWEEK(DATE_ADD(started_at, INTERVAL %d SECOND)) dw, HOUR(DATE_ADD(started_at, INTERVAL %d SECOND)) h, COUNT(*) c
			 FROM {$t['sessions']} WHERE started_at >= %s" . $cc . ' GROUP BY dw, h',
			$off,
			$off,
			$since
		) ) as $r ) {
			$dw[ (int) $r->dw ]  = ( $dw[ (int) $r->dw ] ?? 0 ) + (int) $r->c;
			$hour[ (int) $r->h ] = ( $hour[ (int) $r->h ] ?? 0 ) + (int) $r->c;
		}
		$bars = array();
		if ( $dw ) {
			foreach ( array( 2 => __( 'Mon', 'store-insights' ), 3 => __( 'Tue', 'store-insights' ), 4 => __( 'Wed', 'store-insights' ), 5 => __( 'Thu', 'store-insights' ), 6 => __( 'Fri', 'store-insights' ), 7 => __( 'Sat', 'store-insights' ), 1 => __( 'Sun', 'store-insights' ) ) as $k => $label ) {
				$bars[] = self::bar( $label, self::n( $dw[ $k ] ?? 0 ), $dw[ $k ] ?? 0 );
			}
		}
		$note = '';
		if ( $hour ) {
			arsort( $hour );
			$h = (int) key( $hour );
			/* translators: %s: hour range, e.g. 20:00–21:00 */
			$note = sprintf( __( 'Busiest hour: %s', 'store-insights' ), sprintf( '%02d:00–%02d:00', $h, ( $h + 1 ) % 24 ) ) . ' (' . wp_timezone_string() . ')';
		}
		$out[] = self::bars( __( 'When they visit', 'store-insights' ), $bars, '', $note );
		return $out;
	}

	/* ---------- Pages ---------- */

	private static function r_pages( $p ) {
		global $wpdb;
		$t     = SI_Install::tables();
		$since = $p['since'];
		$cc    = SI_App::cc_sql();
		$pv    = self::pv_cc();
		$out   = array();

		$cur  = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) n, COUNT(DISTINCT path) paths FROM {$t['pageviews']} WHERE created_at >= %s" . $pv, $since ) );
		$old  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t['pageviews']} WHERE created_at >= %s AND created_at < %s" . $pv, self::g( $p['prev'][0] ), self::g( $p['prev'][1] ) ) );
		$ses  = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) n, AVG(pageviews) depth FROM {$t['sessions']} WHERE started_at >= %s" . $cc, $since ) );
		$e404 = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t['pageviews']} WHERE created_at >= %s AND page_type = '404'" . $pv, $since ) );
		$out[] = self::kpis( array(
			self::kpi( __( 'Page views', 'store-insights' ), self::n( $cur->n ), '', self::delta( (int) $cur->n, $old ) ),
			self::kpi( __( 'Pages per visit', 'store-insights' ), self::n( (float) $ses->depth, 1 ), self::n( $ses->n ) . ' ' . mb_strtolower( __( 'Visits', 'store-insights' ) ) ),
			self::kpi( __( 'Different pages', 'store-insights' ), self::n( $cur->paths ) ),
			self::kpi( __( 'Missing pages (404)', 'store-insights' ), self::n( $e404 ) ),
		) );

		$bars = array();
		foreach ( $wpdb->get_results( $wpdb->prepare(
			"SELECT path, MAX(title) title, COUNT(*) views, COUNT(DISTINCT visitor_id) uniq, MAX(CASE WHEN page_type = 'product' THEN object_id ELSE 0 END) pid
			 FROM {$t['pageviews']} WHERE created_at >= %s" . $pv . ' GROUP BY path ORDER BY views DESC LIMIT 20',
			$since
		) ) as $r ) {
			$pid = (int) $r->pid;
			if ( $pid ) {
				$pr  = wc_get_product( $pid );
				$pid = $pr ? ( $pr->get_parent_id() ? $pr->get_parent_id() : $pid ) : 0;
			}
			/* translators: %s: number of visitors */
			$bars[] = self::bar( self::page_title( $r->path, $r->title ), self::n( $r->views ), (int) $r->views, rawurldecode( $r->path ) . ' · ' . sprintf( __( '%s visitors', 'store-insights' ), self::n( $r->uniq ) ), '', $pid ? '#/product/' . $pid : '' );
		}
		$out[] = self::bars( __( 'Visited pages', 'store-insights' ), $bars );

		$bars = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT landing_page path, COUNT(*) n, AVG(pageviews) depth FROM {$t['sessions']} WHERE started_at >= %s" . $cc . ' GROUP BY landing_page ORDER BY n DESC LIMIT 15', $since ) ) as $r ) {
			$bars[] = self::bar( self::page_title( $r->path ), self::n( $r->n ), (int) $r->n, rawurldecode( $r->path ) . ' · ' . __( 'Average pages afterwards', 'store-insights' ) . ': ' . self::n( (float) $r->depth, 1 ) );
		}
		$out[] = self::bars( __( 'Landing pages', 'store-insights' ), $bars, '', __( 'The first page the visitor opened.', 'store-insights' ) );

		$total = max( 1, (int) $ses->n );
		$bars  = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT current_path path, COUNT(*) n FROM {$t['sessions']} WHERE started_at >= %s AND current_path <> ''" . $cc . ' GROUP BY current_path ORDER BY n DESC LIMIT 15', $since ) ) as $r ) {
			$bars[] = self::bar( self::page_title( $r->path ), self::n( $r->n ) . ' (' . self::pct_txt( $r->n / $total * 100 ) . ')', (int) $r->n, rawurldecode( $r->path ) );
		}
		$out[] = self::bars( __( 'Exit pages', 'store-insights' ), $bars, '', __( 'The last page people saw before they left the site.', 'store-insights' ) );

		$items = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT path, COUNT(*) c, MAX(created_at) last FROM {$t['pageviews']} WHERE created_at >= %s AND page_type = '404'" . $pv . ' GROUP BY path ORDER BY c DESC LIMIT 15', $since ) ) as $r ) {
			$items[] = self::item( rawurldecode( $r->path ), self::ago( self::ts( $r->last ) ), self::n( $r->c ) . '×' );
		}
		$out[] = self::listing( __( 'Missing pages (404)', 'store-insights' ), $items, __( 'No visits to missing pages.', 'store-insights' ), __( 'Addresses people land on where the page does not exist. Redirect them to the right pages.', 'store-insights' ) );
		return $out;
	}

	/* ---------- Sources ---------- */

	private static function r_sources( $p ) {
		global $wpdb;
		$t     = SI_Install::tables();
		$since = $p['since'];
		$cc    = SI_App::cc_sql();
		$ccs   = SI_App::cc_sql( 's.country' );
		$out   = array();

		$cur  = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) n, COUNT(DISTINCT visitor_id) v FROM {$t['sessions']} WHERE started_at >= %s" . $cc, $since ) );
		$old  = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) n, COUNT(DISTINCT visitor_id) v FROM {$t['sessions']} WHERE started_at >= %s AND started_at < %s" . $cc, self::g( $p['prev'][0] ), self::g( $p['prev'][1] ) ) );
		$ord  = $wpdb->get_row( $wpdb->prepare( "SELECT SUM(status IN ('converted','recovered')) n, SUM(CASE WHEN status IN ('converted','recovered') THEN order_total ELSE 0 END) v FROM {$t['carts']} WHERE created_at >= %s" . $cc, $since ) );
		$out[] = self::kpis( array(
			self::kpi( __( 'Visits', 'store-insights' ), self::n( $cur->n ), '', self::delta( (int) $cur->n, (int) $old->n ) ),
			self::kpi( __( 'Visitors', 'store-insights' ), self::n( $cur->v ), '', self::delta( (int) $cur->v, (int) $old->v ) ),
			self::kpi( __( 'Orders', 'store-insights' ), self::n( (int) $ord->n ), __( 'with a known source', 'store-insights' ) ),
			self::kpi( __( 'Revenue', 'store-insights' ), self::money( (float) $ord->v ) ),
		) );

		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT medium k, COUNT(*) c FROM {$t['sessions']} WHERE started_at >= %s" . $cc . ' GROUP BY medium ORDER BY c DESC LIMIT 20', $since ) );
		$out[] = self::bars( __( 'Channels', 'store-insights' ), self::share_bars( $rows, array( __CLASS__, 'channel' ), 8 ) );

		$total = max( 1, (int) $cur->n );
		$bars  = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT source, medium, COUNT(*) n, COUNT(DISTINCT visitor_id) v FROM {$t['sessions']} WHERE started_at >= %s" . $cc . ' GROUP BY source, medium ORDER BY n DESC LIMIT 15', $since ) ) as $r ) {
			/* translators: %s: number of visitors */
			$bars[] = self::bar( self::source_name( $r->source, $r->medium ), self::n( $r->n ) . ' (' . round( $r->n / $total * 100 ) . '%)', (int) $r->n, self::channel( $r->medium ) . ' · ' . sprintf( __( '%s visitors', 'store-insights' ), self::n( $r->v ) ) );
		}
		$out[] = self::bars( __( 'Top sources', 'store-insights' ), $bars );

		$items = array();
		foreach ( $wpdb->get_results( $wpdb->prepare(
			"SELECT source, medium, COUNT(*) carts, SUM(status IN ('converted','recovered')) orders,
			        SUM(CASE WHEN status IN ('converted','recovered') THEN order_total ELSE 0 END) revenue
			 FROM {$t['carts']} WHERE created_at >= %s" . $cc . ' GROUP BY source, medium HAVING orders > 0 ORDER BY revenue DESC, carts DESC LIMIT 12',
			$since
		) ) as $r ) {
			/* translators: 1: carts, 2: orders */
			$items[] = self::item( self::source_name( $r->source, $r->medium ), self::channel( $r->medium ) . ' · ' . sprintf( __( 'carts: %1$s · orders: %2$s', 'store-insights' ), self::n( $r->carts ), self::n( $r->orders ) ), self::money( $r->revenue ) );
		}
		$out[] = self::listing( __( 'Which source brings orders', 'store-insights' ), $items, __( 'No orders in this period yet.', 'store-insights' ) );

		$bars = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT campaign, source, COUNT(*) n FROM {$t['sessions']} WHERE started_at >= %s AND campaign <> ''" . $cc . ' GROUP BY campaign, source ORDER BY n DESC LIMIT 12', $since ) ) as $r ) {
			$bars[] = self::bar( $r->campaign, self::n( $r->n ), (int) $r->n, self::source_name( $r->source ) );
		}
		$out[] = self::bars( __( 'Campaigns (UTM)', 'store-insights' ), $bars, __( 'No visits with utm_campaign for the period.', 'store-insights' ) );

		$bars = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT referrer, COUNT(*) n FROM {$t['sessions']} WHERE started_at >= %s AND referrer <> ''" . $cc . ' GROUP BY referrer ORDER BY n DESC LIMIT 15', $since ) ) as $r ) {
			$bars[] = self::bar( rawurldecode( preg_replace( '#^https?://(www\.)?#i', '', untrailingslashit( $r->referrer ) ) ), self::n( $r->n ), (int) $r->n );
		}
		$out[] = self::bars( __( 'Referring addresses', 'store-insights' ), $bars );

		$items = array();
		foreach ( $wpdb->get_results( $wpdb->prepare(
			"SELECT s.keyword, s.source, s.medium, COUNT(DISTINCT s.session_id) sess,
			        COUNT(DISTINCT CASE WHEN c.status IN ('converted','recovered') THEN c.id END) orders,
			        SUM(CASE WHEN c.status IN ('converted','recovered') THEN c.order_total ELSE 0 END) revenue
			 FROM {$t['sessions']} s LEFT JOIN {$t['carts']} c ON c.session_id = s.session_id
			 WHERE s.started_at >= %s AND s.keyword <> ''" . $ccs . ' GROUP BY s.keyword, s.source, s.medium ORDER BY sess DESC LIMIT 12',
			$since
		) ) as $r ) {
			/* translators: 1: visits, 2: orders */
			$items[] = self::item( $r->keyword, self::source_name( $r->source, $r->medium ) . ' · ' . self::channel( $r->medium ) . ' · ' . sprintf( __( 'visits: %1$s · orders: %2$s', 'store-insights' ), self::n( $r->sess ), self::n( $r->orders ) ), self::money( (float) $r->revenue ) );
		}
		$out[] = self::listing( __( 'Exact keywords from ads', 'store-insights' ), $items, __( 'No visits with a keyword in the address yet.', 'store-insights' ) );
		return $out;
	}

	/* ---------- Keywords (Google Search Console) ---------- */

	private static function r_seo( $p ) {
		global $wpdb;
		$t     = SI_Install::tables();
		$since = $p['since'];
		$out   = array();
		$gsc   = SI_GSC::is_connected();

		if ( ! $gsc ) {
			$out[] = self::note( __( 'Google does not pass the search words with the visit. Search Console is the only place that shows which words people find you by, how many clicks each brings and your position. Without it this page shows only what people search for on your site.', 'store-insights' ) . ' ' . __( 'Connect it from the computer: IZOT Insights → Settings → Google Search Console.', 'store-insights' ), 'warn' );
		} else {
			// Day range: at least 7 days (Google publishes the data 2–3 days late).
			$len  = max( 7, (int) $p['days'] );
			$to   = gmdate( 'Y-m-d', time() + DAY_IN_SECONDS );
			$from = gmdate( 'Y-m-d', strtotime( $to . ' UTC' ) - $len * DAY_IN_SECONDS );
			$prev = gmdate( 'Y-m-d', strtotime( $from . ' UTC' ) - $len * DAY_IN_SECONDS );
			$cur  = SI_SEO::totals( $from, $to );
			$old  = SI_SEO::totals( $prev, $from );

			$pos      = null === $cur['pos'] ? '—' : number_format_i18n( $cur['pos'], 1 );
			$pos_note = __( 'Lower is better. 1–10 is the first page.', 'store-insights' );
			if ( null !== $cur['pos'] && null !== $old['pos'] && abs( $cur['pos'] - $old['pos'] ) >= 0.1 ) {
				$diff = number_format_i18n( abs( $cur['pos'] - $old['pos'] ), 1 );
				/* translators: %s: number of positions */
				$pos_note = $cur['pos'] < $old['pos'] ? sprintf( __( '%s places higher than before', 'store-insights' ), $diff ) : sprintf( __( '%s places lower than before', 'store-insights' ), $diff );
			}
			$out[] = self::kpis( array(
				self::kpi( __( 'Clicks from Google', 'store-insights' ), self::n( $cur['clicks'] ), '', self::delta( $cur['clicks'], $old['clicks'] ) ),
				self::kpi( __( 'Impressions', 'store-insights' ), self::n( $cur['impressions'] ), '', self::delta( $cur['impressions'], $old['impressions'] ) ),
				self::kpi( 'CTR', number_format_i18n( $cur['ctr'], 1 ) . '%', __( 'Share of impressions that became clicks.', 'store-insights' ) ),
				self::kpi( __( 'Average position', 'store-insights' ), $pos, $pos_note ),
			), __( 'Google search in numbers', 'store-insights' ) );

			$status = get_option( 'si_gsc_status', array() );
			/* translators: %d: number of days */
			$info   = sprintf( __( 'Last %1$d days compared with the %1$d days before.', 'store-insights' ), $len ) . ' ' . __( 'Google publishes the data with a 2–3 day delay.', 'store-insights' );
			if ( ! empty( $status['time'] ) ) {
				/* translators: %s: time ago */
				$info .= ' ' . sprintf( __( 'Updated %s ago.', 'store-insights' ), human_time_diff( (int) $status['time'] ) );
			}
			if ( SI_App::cc() ) {
				$info .= ' ' . __( 'The country filter does not apply here – Search Console data is for all countries.', 'store-insights' );
			}
			$out[] = self::note( $info, 'info' );

			$data  = SI_SEO::keywords( $from, $to, $prev, 20 );
			$items = array();
			foreach ( $data['rows'] as $r ) {
				$ctr = $r->i ? $r->c / $r->i * 100 : 0;
				if ( null === $r->prev_c ) {
					$chg = __( 'new', 'store-insights' );
				} else {
					$d   = (int) $r->c - (int) $r->prev_c;
					$chg = 0 === $d ? '' : ( $d > 0 ? '+' : '−' ) . self::n( abs( $d ) );
				}
				$sub = array();
				if ( $r->page ) {
					$sub[] = self::page_title( $r->page );
				}
				/* translators: 1: impressions, 2: CTR */
				$sub[]   = sprintf( __( '%1$s impr. · CTR %2$s', 'store-insights' ), self::n( $r->i ), self::n( $ctr, 1 ) . '%' ) . ( '' !== $chg ? ' · ' . $chg : '' );
				/* translators: %s: position in Google */
				$items[] = self::item( $r->query, implode( ' · ', $sub ), self::n( $r->c ), array( sprintf( __( 'pos. %s', 'store-insights' ), number_format_i18n( (float) $r->pos, 1 ) ), $r->pos <= 3 ? 'ok' : ( $r->pos <= 10 ? 'info' : 'neutral' ) ) );
			}
			$out[] = self::listing( __( 'Keywords', 'store-insights' ), $items, __( 'No data yet – the first download happens a few minutes after connecting.', 'store-insights' ), __( 'The value is the clicks. Positions up to 3 are green, up to 10 (first page) blue.', 'store-insights' ) );

			$m     = SI_SEO::movers( $from, $to, $prev );
			$items = array();
			foreach ( array_slice( (array) $m['up'], 0, 10 ) as $r ) {
				$items[] = self::item( $r['query'], '', '+' . self::n( $r['delta'] ), null );
			}
			$out[] = self::listing( __( 'Rising', 'store-insights' ), $items, __( 'No keywords with more clicks yet.', 'store-insights' ) );
			$items = array();
			foreach ( array_slice( (array) $m['down'], 0, 10 ) as $r ) {
				$items[] = self::item( $r['query'], '', '−' . self::n( abs( $r['delta'] ) ), array( __( 'Falling', 'store-insights' ), 'bad' ) );
			}
			$out[] = self::listing( __( 'Falling', 'store-insights' ), $items, __( 'Nothing is falling – good.', 'store-insights' ), __( 'Change in clicks compared with the previous period. Falling words often mean a competitor has overtaken you or the page has changed – check them first.', 'store-insights' ) );
			$items = array();
			foreach ( array_slice( (array) $m['new'], 0, 10 ) as $r ) {
				/* translators: %s: number of impressions */
				$items[] = self::item( $r['query'], sprintf( __( '%s impr.', 'store-insights' ), self::n( $r['i'] ) ), self::n( $r['c'] ), array( __( 'new', 'store-insights' ), 'info' ) );
			}
			$out[] = self::listing( __( 'New keywords', 'store-insights' ), $items, __( 'No new keywords in this period.', 'store-insights' ) );

			$items = array();
			foreach ( array_slice( (array) SI_SEO::striking( gmdate( 'Y-m-d', time() - max( 28, $len ) * DAY_IN_SECONDS ), 10 ), 0, 10 ) as $r ) {
				/* translators: %s: number of impressions */
				$items[] = self::item( $r->query, self::page_title( $r->page ) . ' · ' . sprintf( __( '%s impr.', 'store-insights' ), self::n( $r->i ) ), '', array( sprintf( __( 'pos. %s', 'store-insights' ), number_format_i18n( (float) $r->pos, 1 ) ), $r->pos <= 10 ? 'info' : 'neutral' ) );
			}
			$out[] = self::listing( __( 'Almost at the top – the quickest win', 'store-insights' ), $items, __( 'Not enough data yet (at least 20 impressions per keyword are needed).', 'store-insights' ), __( 'Keywords for which you are in positions 4–20. A small improvement to the page puts them in the top results, where most clicks go.', 'store-insights' ) );
		}

		// Pages people enter from search engines (visits, not Search Console – the country filter applies).
		$items = array();
		foreach ( $wpdb->get_results( $wpdb->prepare(
			"SELECT s.landing_page, COUNT(DISTINCT s.session_id) sess,
			        COUNT(DISTINCT CASE WHEN c.status IN ('converted','recovered') THEN c.id END) orders,
			        SUM(CASE WHEN c.status IN ('converted','recovered') THEN c.order_total ELSE 0 END) revenue
			 FROM {$t['sessions']} s LEFT JOIN {$t['carts']} c ON c.session_id = s.session_id
			 WHERE s.started_at >= %s AND s.medium = 'organic'" . SI_App::cc_sql( 's.country' ) . ' GROUP BY s.landing_page ORDER BY sess DESC LIMIT 12',
			$since
		) ) as $r ) {
			$kws = $gsc ? SI_GSC::probable_keywords( $r->landing_page, 3 ) : array();
			/* translators: 1: visits, 2: orders */
			$sub = sprintf( __( 'visits: %1$s · orders: %2$s', 'store-insights' ), self::n( $r->sess ), self::n( $r->orders ) ) . ( $kws ? ' · ' . implode( ', ', $kws ) : '' );
			$items[] = self::item( self::page_title( $r->landing_page ), $sub, self::money( (float) $r->revenue ) );
		}
		$out[] = self::listing( __( 'Pages people enter from search engines', 'store-insights' ), $items, __( 'No visits from search engines for the period.', 'store-insights' ) );
		return $out;
	}

	/* ---------- AI ---------- */

	private static function r_ai( $p ) {
		global $wpdb;
		$t     = SI_Install::tables();
		$since = $p['since'];
		$cc    = SI_App::cc_sql();
		$out   = array();

		$by = array();
		foreach ( $wpdb->get_results( $wpdb->prepare(
			"SELECT s.source, COUNT(DISTINCT s.visitor_id) v, COUNT(DISTINCT s.session_id) n,
			        COUNT(DISTINCT CASE WHEN c.status IN ('converted','recovered') THEN c.id END) orders,
			        COALESCE(SUM(CASE WHEN c.status IN ('converted','recovered') THEN c.order_total END),0) revenue
			 FROM {$t['sessions']} s LEFT JOIN {$t['carts']} c ON c.session_id = s.session_id
			 WHERE s.medium = 'ai' AND s.started_at >= %s" . SI_App::cc_sql( 's.country' ) . ' GROUP BY s.source LIMIT 100',
			$since
		) ) as $r ) {
			$name = SI_AI::assistant_name( $r->source );
			if ( ! isset( $by[ $name ] ) ) {
				$by[ $name ] = array( 'v' => 0, 'n' => 0, 'orders' => 0, 'revenue' => 0.0 );
			}
			$by[ $name ]['v']       += (int) $r->v;
			$by[ $name ]['n']       += (int) $r->n;
			$by[ $name ]['orders']  += (int) $r->orders;
			$by[ $name ]['revenue'] += (float) $r->revenue;
		}
		uasort( $by, function ( $a, $b ) {
			return $b['n'] <=> $a['n'];
		} );
		$tot = array( 0, 0, 0, 0.0 );
		foreach ( $by as $x ) {
			$tot = array( $tot[0] + $x['v'], $tot[1] + $x['n'], $tot[2] + $x['orders'], $tot[3] + $x['revenue'] );
		}
		$all   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t['sessions']} WHERE started_at >= %s" . $cc, $since ) );
		$out[] = self::kpis( array(
			/* translators: %s: percent */
			self::kpi( __( 'Visitors from AI', 'store-insights' ), self::n( $tot[0] ), $all ? sprintf( __( '%s of all visits', 'store-insights' ), number_format_i18n( $tot[1] / $all * 100, 1 ) . '%' ) : '' ),
			/* translators: %s: percent */
			self::kpi( __( 'Orders', 'store-insights' ), self::n( $tot[2] ), $tot[1] ? sprintf( __( '%s conversion', 'store-insights' ), number_format_i18n( $tot[2] / $tot[1] * 100, 1 ) . '%' ) : '' ),
			self::kpi( __( 'Revenue', 'store-insights' ), self::money( $tot[3] ) ),
		) );

		$bars = array();
		foreach ( $by as $name => $x ) {
			/* translators: 1: visitors, 2: orders */
			$bars[] = self::bar( $name, self::n( $x['n'] ), $x['n'], sprintf( __( '%1$s visitors · orders: %2$s', 'store-insights' ), self::n( $x['v'] ), self::n( $x['orders'] ) ) . ( $x['revenue'] > 0 ? ' · ' . self::money( $x['revenue'] ) : '' ) );
		}
		$out[] = self::bars( __( 'Traffic from AI assistants', 'store-insights' ), $bars, __( 'No visits from AI assistants in this period yet. That is normal at the start – the tools below help the shop get recommended. Visits are counted from now on, including links ChatGPT marks with utm_source=chatgpt.com.', 'store-insights' ), __( 'Visits that came from a link in ChatGPT, Perplexity, Gemini, Copilot, Claude and other assistants. This is how you see whether AI recommends the shop.', 'store-insights' ) );

		$bars = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT landing_page p, COUNT(*) n FROM {$t['sessions']} WHERE medium = 'ai' AND started_at >= %s" . $cc . ' GROUP BY landing_page ORDER BY n DESC LIMIT 10', $since ) ) as $r ) {
			$bars[] = self::bar( self::page_title( $r->p ), self::n( $r->n ), (int) $r->n, rawurldecode( $r->p ) );
		}
		$out[] = self::bars( __( 'Pages AI sends people to', 'store-insights' ), $bars, '', __( 'These pages AI already trusts – keep them accurate and link from them to related products.', 'store-insights' ) );

		// Which AI bots read the shop (the bot log is not per country).
		$period = min( 30, max( 7, (int) $p['days'] ) );
		$from   = gmdate( 'Y-m-d', time() - $period * DAY_IN_SECONDS );
		$hits   = $wpdb->get_results( $wpdb->prepare( "SELECT source, SUM(hits) h, MAX(last_at) last FROM {$t['botlog']} WHERE day >= %s GROUP BY source", $from ), OBJECT_K );
		list( $robots ) = SI_AI::robots_txt();
		$groups = array( 'ai' => __( 'AI search and assistants', 'store-insights' ), 'ua' => __( 'Other AI bots (recognised by name)', 'store-insights' ), 'search' => __( 'Search engines', 'store-insights' ), 'training' => __( 'AI training', 'store-insights' ) );
		$status = array( 'allowed' => array( __( 'allowed', 'store-insights' ), 'ok' ), 'partly' => array( __( 'partly blocked', 'store-insights' ), 'warn' ), 'blocked' => array( __( 'blocked', 'store-insights' ), 'bad' ) );
		$rows   = array();
		$warn   = array();
		foreach ( SI_AI::bot_catalog() as $id => $b ) {
			if ( ! isset( $groups[ $b[1] ] ) || ( 'search' === $b[1] && 0 === strpos( $id, 'google_' ) && 'google_common' !== $id ) ) {
				continue;
			}
			$rs = $b[2] ? SI_AI::robots_status( $b[2], $robots ) : 'allowed';
			if ( 'allowed' !== $rs && in_array( $b[1], array( 'ai', 'search' ), true ) ) {
				$warn[] = $b[0];
			}
			$h      = isset( $hits[ $id ] ) ? (int) $hits[ $id ]->h : 0;
			$rows[] = array( $h, self::item(
				$b[0],
				$groups[ $b[1] ] . ( isset( $hits[ $id ] ) ? ' · ' . __( 'Last visit', 'store-insights' ) . ': ' . self::ago( self::ts( $hits[ $id ]->last ) ) : '' ),
				self::n( $h ),
				$status[ $rs ] ?? null
			) );
		}
		usort( $rows, function ( $a, $b ) {
			return $b[0] <=> $a[0];
		} );
		if ( $warn ) {
			/* translators: %s: list of bots */
			$out[] = self::note( sprintf( __( 'robots.txt blocks: %s. These bots cannot read the shop, so their assistants and search engines cannot recommend it. Remove the rule from robots.txt (or from the SEO plugin that writes it).', 'store-insights' ), implode( ', ', array_unique( $warn ) ) ), 'bad' );
		}
		/* translators: %d: number of days */
		$out[] = self::listing( __( 'Which AI bots read the shop', 'store-insights' ), array_slice( array_column( $rows, 1 ), 0, 20 ), '', sprintf( __( 'Pages read in the last %d days and whether robots.txt lets the bot in.', 'store-insights' ), $period ) );
		return $out;
	}

	/* ---------- Security ---------- */

	private static function reason_label( $reason ) {
		$map = array(
			'ip'       => __( 'blocked IP', 'store-insights' ),
			'country'  => __( 'country', 'store-insights' ),
			'unknown'  => __( 'unknown country', 'store-insights' ),
			'fake_bot' => __( 'fake crawler', 'store-insights' ),
			'tool'     => __( 'script / tool', 'store-insights' ),
			'seo'      => __( 'SEO crawler', 'store-insights' ),
			'custom'   => __( 'own User-Agent rule', 'store-insights' ),
			'cart_bot' => __( 'bot adding to cart', 'store-insights' ),
			'rate'     => __( 'too many attempts', 'store-insights' ),
			'flood'    => __( 'too many requests', 'store-insights' ),
		);
		return $map[ $reason ] ?? (string) $reason;
	}

	private static function r_security( $p ) {
		global $wpdb;
		$t     = SI_Install::tables();
		$s     = SI_Settings::all();
		$admin = current_user_can( 'manage_options' );
		$out   = array();
		$d1    = self::g( time() - DAY_IN_SECONDS );
		$d7    = self::g( time() - 7 * DAY_IN_SECONDS );

		if ( defined( 'IZOT_DISABLE_BLOCKING' ) && IZOT_DISABLE_BLOCKING ) {
			$out[] = self::note( __( 'Blocking is switched off as an emergency in wp-config.php (IZOT_DISABLE_BLOCKING).', 'store-insights' ), 'bad' );
		}

		$stat = $wpdb->get_row( $wpdb->prepare( "SELECT SUM(CASE WHEN last_at >= %s THEN hits ELSE 0 END) day, SUM(hits) week, COUNT(DISTINCT ip) ips FROM {$t['blocklog']} WHERE last_at >= %s", $d1, $d7 ) );
		$topc = $wpdb->get_row( $wpdb->prepare( "SELECT country, SUM(hits) h FROM {$t['blocklog']} WHERE last_at >= %s AND country <> '' GROUP BY country ORDER BY h DESC LIMIT 1", $d7 ) );
		$out[] = self::kpis( array(
			self::kpi( __( 'Blocked requests (24 h)', 'store-insights' ), self::n( $stat ? $stat->day : 0 ) ),
			/* translators: %s: number of IP addresses */
			self::kpi( __( 'Blocked requests (7 days)', 'store-insights' ), self::n( $stat ? $stat->week : 0 ), sprintf( __( '%s different IP addresses', 'store-insights' ), self::n( $stat ? $stat->ips : 0 ) ) ),
			/* translators: %s: number of requests */
			self::kpi( __( 'Most blocked country', 'store-insights' ), $topc ? trim( self::flag( $topc->country ) . ' ' . SI_Geo::country_name( $topc->country ) ) : '—', $topc ? sprintf( __( '%s requests', 'store-insights' ), self::n( $topc->h ) ) : '' ),
			self::kpi( __( 'Blocking by country and IP', 'store-insights' ), $s['block_enabled'] ? __( 'On', 'store-insights' ) : __( 'Off', 'store-insights' ), 'shop' === $s['block_scope'] ? __( 'applies to purchases only', 'store-insights' ) : __( 'applies to the whole site', 'store-insights' ) ),
		) );

		// Switches: blocking, bot protection and its parts, request limit.
		$by_reason = $wpdb->get_results( $wpdb->prepare( "SELECT reason, SUM(hits) h, COUNT(DISTINCT ip) ips FROM {$t['blocklog']} WHERE last_at >= %s GROUP BY reason ORDER BY h DESC LIMIT 20", $d7 ), OBJECT_K );
		$stopped   = function ( $reason ) use ( $by_reason ) {
			return isset( $by_reason[ $reason ] ) ? self::n( $by_reason[ $reason ]->h ) . ' ' . __( 'stopped in 7 days', 'store-insights' ) : '';
		};
		$o         = SI_CF::settings();
		$cf_locked = ! $admin || class_exists( 'IZIC' );
		$toggles   = array(
			array( 'guard_enabled', __( 'Enable bot protection', 'store-insights' ), __( 'Works on its own – also when blocking by country and IP is off.', 'store-insights' ), ! empty( $s['guard_enabled'] ), false ),
			array( 'guard_fake_bots', __( 'Fake crawlers', 'store-insights' ), $stopped( 'fake_bot' ), ! empty( $s['guard_fake_bots'] ), false ),
			array( 'guard_tools', __( 'Scripts and attack tools', 'store-insights' ), $stopped( 'tool' ), ! empty( $s['guard_tools'] ), false ),
			array( 'guard_seo', __( 'SEO and data crawlers', 'store-insights' ), $stopped( 'seo' ), ! empty( $s['guard_seo'] ), false ),
			array( 'guard_cart_bots', __( 'Bots cannot add to cart', 'store-insights' ), $stopped( 'cart_bot' ), ! empty( $s['guard_cart_bots'] ), false ),
			array( 'guard_rate', __( 'Limit attempts per IP', 'store-insights' ), $stopped( 'rate' ), ! empty( $s['guard_rate'] ), false ),
			array( 'block_enabled', __( 'Enable blocking', 'store-insights' ), __( 'By country and IP address – the rules are set in the admin, tab Blocking.', 'store-insights' ), ! empty( $s['block_enabled'] ), false ),
			array( 'count_enabled', __( 'Count the requests per IP address', 'store-insights' ), $cf_locked ? __( 'Only administrators can change the bot protection.', 'store-insights' ) : '', ! empty( $o['count_enabled'] ), $cf_locked ),
			array( 'monitor_only', __( 'Monitoring only', 'store-insights' ), preg_replace( '/^–\s*/u', '', __( '– mark the offenders, but do not block', 'store-insights' ) ), ! empty( $o['monitor_only'] ), $cf_locked ),
		);
		$items = array();
		foreach ( $toggles as $tg ) {
			$it = array( 'key' => $tg[0], 'label' => $tg[1], 'on' => (bool) $tg[3] );
			if ( '' !== $tg[2] ) {
				$it['sub'] = $tg[2];
			}
			if ( $tg[4] ) {
				$it['disabled'] = true;
			}
			$items[] = $it;
		}
		$out[] = array( 'type' => 'toggles', 'title' => __( 'Bot protection', 'store-insights' ), 'items' => $items );

		$bars = array();
		foreach ( $by_reason as $reason => $r ) {
			/* translators: %s: number of IP addresses */
			$bars[] = self::bar( self::ucfirst( self::reason_label( $reason ) ), self::n( $r->h ), (int) $r->h, sprintf( __( '%s different IP addresses', 'store-insights' ), self::n( $r->ips ) ) );
		}
		$out[] = self::bars( __( 'Blocked by reason (7 days)', 'store-insights' ), $bars, __( 'No blocked attempts.', 'store-insights' ) );

		// Blocked attempts log.
		$items = array();
		foreach ( $wpdb->get_results( $wpdb->prepare(
			"SELECT ip, country, reason, SUM(hits) hits, MAX(last_at) last_at,
			        SUBSTRING_INDEX(GROUP_CONCAT(path ORDER BY last_at DESC SEPARATOR '\n'), '\n', 1) path
			 FROM {$t['blocklog']} WHERE last_at >= %s GROUP BY ip, country, reason ORDER BY last_at DESC LIMIT 30",
			$d7
		) ) as $r ) {
			$blocked = SI_Geo::ip_match( $r->ip, $s['block_ips'] );
			$allowed = SI_Geo::ip_match( $r->ip, $s['allow_ips'] );
			$actions = array();
			if ( $blocked ) {
				$actions[] = array( 'label' => __( 'Remove from blocked', 'store-insights' ), 'op' => 'unblock_ip', 'value' => $r->ip );
			} else {
				$actions[] = array( 'label' => __( 'Block IP', 'store-insights' ), 'op' => 'block_ip', 'value' => $r->ip, 'tone' => 'danger' );
			}
			if ( ! $allowed ) {
				$actions[] = array( 'label' => __( 'Allow', 'store-insights' ), 'op' => 'allow_ip', 'value' => $r->ip );
			}
			$items[] = self::item(
				trim( self::flag( $r->country ) . ' ' . $r->ip ),
				implode( ' · ', array_filter( array( self::country( $r->country ), self::reason_label( $r->reason ), $r->path, get_date_from_gmt( $r->last_at, 'd.m H:i' ) ) ) ),
				self::n( $r->hits ) . '×',
				$blocked ? array( __( 'blocked IP', 'store-insights' ), 'bad' ) : ( $allowed ? array( __( 'Always allowed', 'store-insights' ), 'ok' ) : null ),
				'',
				$actions
			);
		}
		$out[] = self::listing( __( 'Blocked attempts (last 7 days)', 'store-insights' ), $items, __( 'No blocked attempts.', 'store-insights' ), __( 'IP addresses are kept here for 30 days only – to protect the site.', 'store-insights' ) );

		// Request limit (SI_Limiter) and Cloudflare.
		if ( class_exists( 'IZIC' ) ) {
			$out[] = self::note( __( 'The separate plugin “IZOT Insights – Bot protection (Cloudflare)” is still active. Its features are now part of IZOT Insights: deactivate and delete it in Plugins – the settings, the token and the blocked addresses are kept.', 'store-insights' ), 'warn' );
			return $out;
		}
		SI_Limiter::maybe_install();
		$now    = time();
		$active = SI_Limiter::active();
		$t1     = SI_Limiter::totals( 60 );
		$t24    = SI_Limiter::totals( 1440 );
		$cf_on  = $o['enabled'] && '' !== $o['token'];
		if ( ! empty( $o['monitor_only'] ) && ! empty( $o['count_enabled'] ) ) {
			$out[] = self::note( __( 'Monitoring only.', 'store-insights' ) . ' ' . __( 'Requests are counted and offenders are marked, but nobody is blocked automatically. When the limits look right for your traffic, turn off “Monitoring only” below.', 'store-insights' ), 'info' );
		}
		$out[] = self::kpis( array(
			/* translators: %s: number */
			self::kpi( __( 'Requests in the last hour', 'store-insights' ), self::n( $t1 ? $t1->hits : 0 ), sprintf( __( 'from %s addresses', 'store-insights' ), self::n( $t1 ? $t1->ips : 0 ) ) ),
			/* translators: %s: number */
			self::kpi( __( 'Requests in 24 hours', 'store-insights' ), self::n( $t24 ? $t24->hits : 0 ), sprintf( __( 'from %s addresses', 'store-insights' ), self::n( $t24 ? $t24->ips : 0 ) ) ),
			self::kpi( __( 'Blocked now', 'store-insights' ), self::n( SI_Limiter::active_count() ), empty( $o['monitor_only'] ) ? __( 'automatic blocks', 'store-insights' ) : __( 'monitoring – nobody is blocked', 'store-insights' ) ),
			/* translators: %s: time */
			self::kpi( 'Cloudflare', $cf_on ? __( 'On', 'store-insights' ) : __( 'Off', 'store-insights' ), $cf_on ? ( $o['last_error'] ? __( 'last sending failed', 'store-insights' ) : ( $o['last_sync'] ? sprintf( __( 'sent %s ago', 'store-insights' ), human_time_diff( (int) $o['last_sync'] ) ) : __( 'not sent yet', 'store-insights' ) ) ) : __( 'blocking is done by the site (code 429)', 'store-insights' ) ),
		), __( 'Request limit per IP', 'store-insights' ) );

		$items = array();
		foreach ( (array) SI_Limiter::top( 1440, 15 ) as $r ) {
			$ip      = $r->ip;
			$white   = SI_Limiter::whitelisted( $ip, $o );
			$blocked = isset( $active[ $ip ] ) && $active[ $ip ] > $now;
			$actions = array();
			if ( $admin ) {
				if ( $blocked ) {
					$actions[] = array( 'label' => __( 'Unblock', 'store-insights' ), 'op' => 'limiter_unblock', 'value' => $ip );
				} elseif ( ! $white ) {
					$actions[] = array( 'label' => __( 'Block', 'store-insights' ), 'op' => 'limiter_block', 'value' => $ip, 'tone' => 'danger' );
				}
			}
			$items[] = self::item(
				$ip,
				/* translators: 1: requests in the last hour, 2: time of the last request */
				sprintf( __( 'last hour: %1$s · last request %2$s', 'store-insights' ), self::n( SI_Limiter::count_since( $ip, 60 ) ), wp_date( 'd.m H:i', (int) $r->last_bucket * 60 ) ),
				self::n( $r->hits ),
				/* translators: %s: date */
				$blocked ? array( sprintf( __( 'blocked until %s', 'store-insights' ), wp_date( 'd.m H:i', $active[ $ip ] ) ), 'bad' ) : ( $white ? array( __( 'allowed / verified bot', 'store-insights' ), 'ok' ) : null ),
				'',
				$actions
			);
		}
		$out[] = self::listing( __( 'Most active addresses (24 h)', 'store-insights' ), $items, __( 'No data yet – the counting starts with the next visits.', 'store-insights' ) );

		$ladder = SI_Limiter::ladder( $o );
		$items  = array();
		foreach ( (array) SI_Limiter::blocks( 20 ) as $b ) {
			$is_on   = (int) $b->blocked_until > $now;
			$actions = array();
			if ( $admin ) {
				if ( $is_on ) {
					$actions[] = array( 'label' => __( 'Unblock', 'store-insights' ), 'op' => 'limiter_unblock', 'value' => $b->ip );
				}
				$actions[] = array( 'label' => __( 'Forget', 'store-insights' ), 'op' => 'limiter_forget', 'value' => $b->ip );
			}
			$items[] = self::item(
				$b->ip,
				/* translators: 1: reason, 2: number of offences, 3: block duration */
				sprintf( __( '%1$s · offences: %2$s · level %3$s', 'store-insights' ), $b->reason, self::n( $b->offenses ), isset( $ladder[ (int) $b->level ] ) ? SI_Limiter::human( $ladder[ (int) $b->level ] ) : '—' ) . ' · ' . wp_date( 'd.m H:i', (int) $b->last_offense ),
				'',
				/* translators: %s: date */
				$is_on ? array( sprintf( __( 'blocked until %s', 'store-insights' ), wp_date( 'd.m H:i', (int) $b->blocked_until ) ), 'bad' ) : null,
				'',
				$actions
			);
		}
		$out[] = self::listing( __( 'Offenders and blocks', 'store-insights' ), $items, __( 'No offenders.', 'store-insights' ) );
		return $out;
	}

	/* ---------- POST /app/security ---------- */

	public static function security_action( WP_REST_Request $req ) {
		$op    = sanitize_key( (string) $req->get_param( 'op' ) );
		$value = trim( sanitize_text_field( (string) $req->get_param( 'value' ) ) );
		$bad   = function ( $msg, $code = 400 ) {
			return new WP_Error( 400 === $code ? 'bad_request' : 'forbidden', $msg, array( 'status' => $code ) );
		};
		$ok    = function ( $msg ) {
			return rest_ensure_response( array( 'ok' => true, 'message' => $msg ) );
		};

		// Manual lists in Blocking (same as SI_Admin::block_action()).
		if ( in_array( $op, array( 'block_ip', 'allow_ip', 'unblock_ip' ), true ) ) {
			if ( ! SI_Geo::valid_ip( $value ) ) {
				return $bad( __( 'This is not a valid IP address.', 'store-insights' ) );
			}
			$s         = SI_Settings::all();
			$add_line  = function ( $text, $line ) {
				return trim( trim( (string) $text ) . "\n" . $line );
			};
			$remove_ip = function ( $text, $ip ) {
				$keep = array();
				foreach ( preg_split( '/\r\n|\r|\n/', (string) $text ) as $line ) {
					if ( trim( preg_replace( '/#.*$/', '', $line ) ) !== $ip ) {
						$keep[] = $line;
					}
				}
				return trim( implode( "\n", $keep ) );
			};
			if ( 'block_ip' === $op ) {
				if ( ! SI_Geo::ip_match( $value, $s['block_ips'] ) ) {
					$s['block_ips'] = $add_line( $s['block_ips'], $value . ' # ' . wp_date( 'd.m.Y' ) );
				}
				$s['allow_ips'] = $remove_ip( $s['allow_ips'], $value );
				/* translators: %s: IP address */
				$msg = sprintf( __( '%s is blocked.', 'store-insights' ), $value ) . ( $s['block_enabled'] ? '' : ' ' . __( 'Blocking is off – turn it on so that the list applies.', 'store-insights' ) );
			} elseif ( 'allow_ip' === $op ) {
				$s['block_ips'] = $remove_ip( $s['block_ips'], $value );
				if ( ! SI_Geo::ip_match( $value, $s['allow_ips'] ) ) {
					$s['allow_ips'] = $add_line( $s['allow_ips'], $value . ' # ' . wp_date( 'd.m.Y' ) );
				}
				/* translators: %s: IP address */
				$msg = sprintf( __( '%s is always allowed now.', 'store-insights' ), $value );
			} else {
				$s['block_ips'] = $remove_ip( $s['block_ips'], $value );
				/* translators: %s: IP address */
				$msg = sprintf( __( '%s was removed from the blocked addresses.', 'store-insights' ), $value );
			}
			SI_Settings::update( $s );
			return $ok( $msg );
		}

		// Request limit (same as SI_CF::ip_action()) – administrators only.
		if ( in_array( $op, array( 'limiter_block', 'limiter_unblock', 'limiter_forget' ), true ) ) {
			if ( ! current_user_can( 'manage_options' ) ) {
				return $bad( __( 'Only administrators can change the bot protection.', 'store-insights' ), 403 );
			}
			if ( ! filter_var( $value, FILTER_VALIDATE_IP ) ) {
				return $bad( __( 'This is not a valid IP address.', 'store-insights' ) );
			}
			SI_Limiter::maybe_install();
			if ( 'limiter_block' === $op ) {
				$o                 = SI_CF::settings();
				$o['monitor_only'] = 0; // a manual block also applies in monitor mode
				SI_Limiter::punish( $value, __( 'manually from the dashboard', 'store-insights' ), $o );
				/* translators: %s: IP address */
				return $ok( sprintf( __( '%s is blocked.', 'store-insights' ), $value ) );
			}
			SI_Limiter::unblock( $value, 'limiter_forget' === $op );
			/* translators: %s: IP address */
			return $ok( 'limiter_forget' === $op ? sprintf( __( '%s was forgotten – its offences start again from zero.', 'store-insights' ), $value ) : sprintf( __( '%s is unblocked.', 'store-insights' ), $value ) );
		}

		if ( 'toggle' === $op ) {
			$key = sanitize_key( (string) $req->get_param( 'key' ) );
			$on  = rest_sanitize_boolean( $req->get_param( 'on' ) ) ? 1 : 0;
			$msg = $on ? __( 'Turned on.', 'store-insights' ) : __( 'Turned off.', 'store-insights' );
			if ( in_array( $key, self::SI_KEYS, true ) ) {
				$s         = SI_Settings::all();
				$s[ $key ] = $on;
				SI_Settings::update( $s );
				return $ok( $msg );
			}
			if ( in_array( $key, self::CF_KEYS, true ) ) {
				if ( ! current_user_can( 'manage_options' ) || class_exists( 'IZIC' ) ) {
					return $bad( __( 'Only administrators can change the bot protection.', 'store-insights' ), 403 );
				}
				$o   = SI_CF::settings();
				$was = (int) $o[ $key ];
				update_option( SI_CF::OPT, array_merge( $o, array( $key => $on ) ), false );
				if ( 'monitor_only' === $key && $was !== $on ) {
					SI_Limiter::rebuild_active();
					// Cloudflare is updated in the background, like after an automatic block.
					if ( $o['enabled'] && '' !== $o['token'] && ! wp_next_scheduled( 'izic_sync_event' ) ) {
						wp_schedule_single_event( time(), 'izic_sync_event' );
					}
				}
				return $ok( $msg );
			}
			return $bad( __( 'This setting cannot be changed from the app.', 'store-insights' ) );
		}

		return $bad( __( 'Unknown action.', 'store-insights' ) );
	}
}
