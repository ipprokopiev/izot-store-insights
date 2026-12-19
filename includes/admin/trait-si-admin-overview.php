<?php
defined( 'ABSPATH' ) || exit;

/**
 * IZOT Insights admin – “Overview” tab: charts, first steps, funnel.
 * Part of class SI_Admin (used as a trait).
 */
trait SI_Admin_Overview {

	/** Дневни редове за голямата графика: посетители, страници, поръчки, приходи. */
	/** 24 часови точки за последните 24 часа (текущият час е последен). */
	private static function hourly_series( $today = false ) {
		global $wpdb;
		$t     = SI_Install::tables();
		$start = $today ? self::midnight() : (int) ( floor( time() / HOUR_IN_SECONDS ) * HOUR_IN_SECONDS ) - 23 * HOUR_IN_SECONDS;
		$hours = $today ? max( 1, (int) floor( ( time() - $start ) / HOUR_IN_SECONDS ) + 1 ) : 24;
		$from  = gmdate( 'Y-m-d H:i:s', $start );
		$fill  = function ( $rows, $field ) use ( $hours ) {
			$out = array_fill( 0, $hours, 0 );
			foreach ( $rows as $r ) {
				$i = (int) $r->b;
				if ( $i >= 0 && $i < $hours ) {
					$out[ $i ] = (float) $r->$field;
				}
			}
			return $out;
		};

		// Часът се смята като разлика спрямо началото – и двете са в UTC, затова часовата зона на базата не влияе.
		$visits = $wpdb->get_results( $wpdb->prepare(
			"SELECT TIMESTAMPDIFF(HOUR, %s, started_at) b, COUNT(DISTINCT visitor_id) v FROM {$t['sessions']} WHERE " . self::fc() . "started_at >= %s GROUP BY b",
			$from, $from
		) );
		$views  = $wpdb->get_results( $wpdb->prepare(
			"SELECT TIMESTAMPDIFF(HOUR, %s, created_at) b, COUNT(*) v FROM {$t['pageviews']} WHERE " . self::fp() . "created_at >= %s GROUP BY b",
			$from, $from
		) );
		$orders = $wpdb->get_results( $wpdb->prepare(
			"SELECT TIMESTAMPDIFF(HOUR, %s, updated_at) b, COUNT(*) v, SUM(order_total) r FROM {$t['carts']}
			 WHERE " . self::fc() . "status IN ('converted','recovered') AND updated_at >= %s GROUP BY b",
			$from, $from
		) );

		$labels = array();
		for ( $i = 0; $i < $hours; $i++ ) {
			$labels[] = wp_date( 'D, H:00', $start + $i * HOUR_IN_SECONDS );
		}
		return array(
			'unit'   => 'hour',
			'labels' => $labels,
			'series' => array(
				array( 'key' => 'visitors', 'label' => __( 'Visitors', 'store-insights' ), 'values' => $fill( $visits, 'v' ), 'color' => '#d92b21' ),
				array( 'key' => 'views', 'label' => __( 'Viewed pages', 'store-insights' ), 'values' => $fill( $views, 'v' ), 'color' => '#2f6fb3' ),
				array( 'key' => 'orders', 'label' => __( 'Orders', 'store-insights' ), 'values' => $fill( $orders, 'v' ), 'color' => '#1f8a5b' ),
				array( 'key' => 'revenue', 'label' => __( 'Revenue', 'store-insights' ), 'values' => $fill( $orders, 'r' ), 'color' => '#c77700', 'money' => true ),
			),
		);
	}

	private static function daily_series( $days ) {
		if ( $days <= 1 ) {
			return self::hourly_series( 0 === (int) $days );
		}
		global $wpdb;
		$t      = SI_Install::tables();
		$since  = self::since( $days );
		$offset = (int) wp_timezone()->getOffset( new DateTime( 'now', new DateTimeZone( 'UTC' ) ) );

		$keys = array();
		for ( $i = $days - 1; $i >= 0; $i-- ) {
			$keys[] = wp_date( 'Y-m-d', time() - $i * DAY_IN_SECONDS );
		}
		$fill = function ( $rows, $field ) use ( $keys ) {
			$map = array_fill_keys( $keys, 0 );
			foreach ( $rows as $r ) {
				if ( isset( $map[ $r->d ] ) ) {
					$map[ $r->d ] = (float) $r->$field;
				}
			}
			return array_values( $map );
		};

		$visits = $wpdb->get_results( $wpdb->prepare(
			"SELECT DATE(DATE_ADD(started_at, INTERVAL %d SECOND)) d, COUNT(DISTINCT visitor_id) v FROM {$t['sessions']} WHERE " . self::fc() . "started_at >= %s GROUP BY d",
			$offset, $since
		) );
		$views  = $wpdb->get_results( $wpdb->prepare(
			"SELECT DATE(DATE_ADD(created_at, INTERVAL %d SECOND)) d, COUNT(*) v FROM {$t['pageviews']} WHERE " . self::fp() . "created_at >= %s GROUP BY d",
			$offset, $since
		) );
		$orders = $wpdb->get_results( $wpdb->prepare(
			"SELECT DATE(DATE_ADD(updated_at, INTERVAL %d SECOND)) d, COUNT(*) v, SUM(order_total) r FROM {$t['carts']}
			 WHERE " . self::fc() . "status IN ('converted','recovered') AND updated_at >= %s GROUP BY d",
			$offset, $since
		) );

		$labels = array();
		foreach ( $keys as $k ) {
			$labels[] = date_i18n( 'D, j M', strtotime( $k . ' 12:00' ) );
		}
		return array(
			'labels' => $labels,
			'series' => array(
				array( 'key' => 'visitors', 'label' => __( 'Visitors', 'store-insights' ), 'values' => $fill( $visits, 'v' ), 'color' => '#d92b21' ),
				array( 'key' => 'views', 'label' => __( 'Viewed pages', 'store-insights' ), 'values' => $fill( $views, 'v' ), 'color' => '#2f6fb3' ),
				array( 'key' => 'orders', 'label' => __( 'Orders', 'store-insights' ), 'values' => $fill( $orders, 'v' ), 'color' => '#1f8a5b' ),
				array( 'key' => 'revenue', 'label' => __( 'Revenue', 'store-insights' ), 'values' => $fill( $orders, 'r' ), 'color' => '#c77700', 'money' => true ),
			),
		);
	}

	/** „Първи стъпки“: проверява настройката по реални данни; изчезва, когато всичко е готово или е скрита. */
	private static function onboarding() {
		global $wpdb;
		if ( get_user_meta( get_current_user_id(), 'si_onboarding_hidden', true ) ) {
			return;
		}
		$t     = SI_Install::tables();
		$since = gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS );
		$s     = SI_Settings::all();
		$steps = array(
			array(
				__( 'Tracking works', 'store-insights' ),
				(bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$t['pageviews']} AS x WHERE x.created_at >= %s LIMIT 1", $since ) ),
				__( 'No visits recorded yet. Open the site in another browser (not as an administrator). If you use a cache, clear it.', 'store-insights' ),
				array( __( 'Open the site', 'store-insights' ), home_url( '/' ), true ),
			),
			array(
				__( 'Visitor countries are detected', 'store-insights' ),
				(bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$t['sessions']} AS x WHERE x.started_at >= %s AND x.country <> '' LIMIT 1", $since ) ),
				__( 'Choose where the location comes from – Cloudflare, ipinfo.io or WooCommerce.', 'store-insights' ),
				array( __( 'Set up geolocation', 'store-insights' ), self::url( array( 'tab' => 'settings', 'section' => 'tracking' ) ) ),
			),
			array(
				__( 'Abandoned cart emails have been checked', 'store-insights' ),
				(bool) get_option( 'si_test_sent' ) && (bool) array_filter( array_column( $s['steps'], 'enabled' ) ),
				__( 'Review the texts and send yourself a test email to see how they look.', 'store-insights' ),
				array( __( 'Go to emails', 'store-insights' ), self::url( array( 'tab' => 'settings', 'section' => 'emails' ) ) ),
			),
			array(
				__( 'Google Search Console is connected', 'store-insights' ),
				SI_GSC::is_connected(),
				__( 'Required for the keywords and the tips on ranking higher in Google.', 'store-insights' ),
				array( __( 'Connect', 'store-insights' ), self::url( array( 'tab' => 'settings', 'section' => 'search' ) ) ),
			),
			array(
				__( 'The lists of good bots are downloaded', 'store-insights' ),
				(bool) SI_Bots::status(),
				__( 'They protect Google and Bing from blocking and exclude them from the statistics. They download automatically within a minute.', 'store-insights' ),
				array( __( 'View', 'store-insights' ), self::url( array( 'tab' => 'block' ) ) ),
			),
		);
		$done = count( array_filter( array_column( $steps, 1 ) ) );
		if ( count( $steps ) === $done ) {
			return;
		}
		$pct = round( $done / count( $steps ) * 100 );
		echo __( '<section class="si-panel si-onboard" aria-label="First steps">', 'store-insights' );
		echo __( '<div class="si-onboard-head"><div><h2>First steps</h2><p class="si-muted">', 'store-insights' ) . (int) $done . __( ' of ', 'store-insights' ) . count( $steps ) . __( ' done</p></div>', 'store-insights' );
		echo '<div class="si-onboard-bar" role="progressbar" aria-valuenow="' . (int) $pct . '" aria-valuemin="0" aria-valuemax="100"><span style="width:' . (int) $pct . '%"></span></div>';
		echo '<a class="si-onboard-hide" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=si_dismiss&what=onboarding' ), 'si_dismiss' ) ) . __( '">Hide</a></div><ol class="si-onboard-steps">', 'store-insights' );
		$next = true;
		foreach ( $steps as $st ) {
			$cls = $st[1] ? 'is-done' : ( $next ? 'is-next' : '' );
			if ( ! $st[1] ) {
				$next = false;
			}
			echo '<li class="' . esc_attr( $cls ) . '"><span class="si-step-mark" aria-hidden="true">' . ( $st[1] ? '&#10003;' : '' ) . '</span><div class="si-step-body"><strong>' . esc_html( $st[0] ) . '</strong>';
			if ( ! $st[1] ) {
				echo '<span class="si-muted">' . esc_html( $st[2] ) . '</span>';
			}
			echo '</div>';
			if ( ! $st[1] ) {
				printf(
					'<a class="button%s" href="%s"%s>%s</a>',
					'is-next' === $cls ? ' button-primary' : '',
					esc_url( $st[3][1] ),
					! empty( $st[3][2] ) ? ' target="_blank" rel="noopener"' : '',
					esc_html( $st[3][0] )
				);
			}
			echo '</li>';
		}
		echo '</ol></section>';
	}

	private static function tab_overview( $days ) {
		global $wpdb;
		$t     = SI_Install::tables();
		$since = self::since( $days );

		self::onboarding();

		if ( 0 === (int) $days ) {
			$prev     = gmdate( 'Y-m-d H:i:s', self::midnight() - DAY_IN_SECONDS );
			$prev_end = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ); // вчера до този час
		} else {
			$prev     = self::since( 2 * $days );
			$prev_end = $since;
		}
		$count    = function ( $sql, $from, $to = null ) use ( $wpdb ) {
			return (int) ( null === $to
				? $wpdb->get_var( $wpdb->prepare( $sql . ' >= %s', $from ) )
				: $wpdb->get_var( $wpdb->prepare( $sql . ' >= %s AND ' . ( false !== strpos( $sql, 'pageviews' ) ? 'created_at' : 'started_at' ) . ' < %s', $from, $to ) ) );
		};
		$q_vis    = "SELECT COUNT(DISTINCT visitor_id) FROM {$t['sessions']} WHERE " . self::fc() . "started_at";
		$q_ses    = "SELECT COUNT(*) FROM {$t['sessions']} WHERE " . self::fc() . "started_at";
		$q_pv     = "SELECT COUNT(*) FROM {$t['pageviews']} WHERE " . self::fp() . "created_at";
		$online   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT visitor_id) FROM {$t['sessions']} WHERE " . self::fc() . "last_activity >= %s", gmdate( 'Y-m-d H:i:s', time() - 5 * MINUTE_IN_SECONDS ) ) );
		$visitors = $count( $q_vis, $since );
		$sessions = $count( $q_ses, $since );
		$views    = $count( $q_pv, $since );
		$new      = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t['visitors']} WHERE " . self::fc() . "first_seen >= %s", $since ) );
		$all      = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['visitors']}" );
		$users    = count_users();
		$customers = isset( $users['avail_roles']['customer'] ) ? $users['avail_roles']['customer'] : 0;
		$series   = self::daily_series( $days );

		self::cards( array(
			array( __( 'Online now', 'store-insights' ), '<span class="si-online-now">' . self::n( $online ) . '</span>', __( 'active in the last 5 minutes', 'store-insights' ), null, null, __( 'Visitors active in the last 5 minutes.', 'store-insights' ) ),
			array( __( 'Unique visitors', 'store-insights' ), self::n( $visitors ), self::n( $new ) . __( ' new', 'store-insights' ), self::delta( $visitors, $count( $q_vis, $prev, $prev_end ) ), $series['series'][0]['values'], __( 'Different people (browsers) in the period. One person on a phone and a computer counts twice.', 'store-insights' ) ),
			array( __( 'Visits', 'store-insights' ), self::n( $sessions ), $sessions ? number_format_i18n( $views / $sessions, 1 ) . __( ' pages per visit', 'store-insights' ) : '', self::delta( $sessions, $count( $q_ses, $prev, $prev_end ) ), null, __( 'A visit ends after 30 minutes without activity.', 'store-insights' ) ),
			array( __( 'Viewed pages', 'store-insights' ), self::n( $views ), '', self::delta( $views, $count( $q_pv, $prev, $prev_end ) ), $series['series'][1]['values'], __( 'Every page opening, including repeated ones.', 'store-insights' ) ),
			array( __( 'Registered users', 'store-insights' ), self::n( $users['total_users'] ), self::n( $customers ) . __( ' customers, ', 'store-insights' ) . self::n( $all ) . __( ' visitors in total', 'store-insights' ) ),
		) );

		// Обобщени стойности за бутоните над графиката.
		$sum_orders = array_sum( $series['series'][2]['values'] );
		$sum_rev    = array_sum( $series['series'][3]['values'] );
		$series['series'][0]['total'] = self::n( $visitors );
		$series['series'][1]['total'] = self::n( array_sum( $series['series'][1]['values'] ) );
		$series['series'][2]['total'] = self::n( $sum_orders );
		$series['series'][3]['total'] = SI_Recovery::plain_price( $sum_rev );
		$series['currency']           = html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' );
		echo '<div class="si-panel si-chart-panel"><div class="si-area" data-combo data-chart="' . esc_attr( wp_json_encode( $series ) ) . __( '" aria-label="Visitors, viewed pages and orders by day"></div></div>', 'store-insights' );

		$eng = $wpdb->get_row( $wpdb->prepare(
			"SELECT AVG(TIMESTAMPDIFF(SECOND, started_at, last_activity)) dur,
			        SUM(pageviews <= 1) bounces, SUM(is_returning = 1) ret_sessions
			 FROM {$t['sessions']} WHERE " . self::fc() . "started_at >= %s",
			$since
		) );
		$top_cc = $wpdb->get_row( $wpdb->prepare(
			"SELECT country, COUNT(DISTINCT visitor_id) v FROM {$t['sessions']} WHERE " . self::fc() . "started_at >= %s AND country <> '' GROUP BY country ORDER BY v DESC LIMIT 1",
			$since
		) );
		self::cards( array(
			array( __( 'Average time on site', 'store-insights' ), self::duration( (float) $eng->dur ), '', null, null, __( 'From the first to the last page opened in the visit. Single-page visits count as 0 sec.', 'store-insights' ) ),
			array( __( 'Left after 1 page', 'store-insights' ), ( $sessions ? round( $eng->bounces / $sessions * 100 ) : 0 ) . '%', __( 'bounce rate', 'store-insights' ), null, null, __( 'Share of visits in which only one page was opened.', 'store-insights' ) ),
			array( __( 'Returning visitors', 'store-insights' ), ( $sessions ? round( $eng->ret_sessions / $sessions * 100 ) : 0 ) . '%', __( 'of visits', 'store-insights' ), null, null, __( 'Visits from people who have been on the site before.', 'store-insights' ) ),
			array( __( 'Most visitors from', 'store-insights' ), $top_cc ? SI_Geo::flag( $top_cc->country ) . ' ' . esc_html( SI_Geo::country_name( $top_cc->country ) ) : '—', $top_cc ? self::n( $top_cc->v ) . __( ' visitors', 'store-insights' ) : '' ),
		) );

		echo __( '<h2>Path to purchase</h2>', 'store-insights' );
		self::funnel( $since, $visitors );

		$c = self::cart_stats( $since );
		echo __( '<h2>Carts</h2>', 'store-insights' );
		self::cards( array(
			array( __( 'Carts created', 'store-insights' ), self::n( $c['created'] ), self::n( $c['ordered'] ) . __( ' completed with an order', 'store-insights' ) ),
			array( __( 'Abandoned', 'store-insights' ), self::n( $c['abandoned'] ), $c['abandon_rate'] . __( '% of carts', 'store-insights' ), null, null, __( 'Carts without an order after the set time without activity (60 min by default).', 'store-insights' ) ),
			array( __( 'Recovered customers', 'store-insights' ), self::n( $c['recovered'] ), $c['recovery_rate'] . __( '% of abandoned', 'store-insights' ), null, null, __( 'Abandoned carts completed with an order after an email or a recovery link.', 'store-insights' ) ),
			array( __( 'Recovered revenue', 'store-insights' ), wc_price( $c['recovered_revenue'] ) ),
			array( __( 'Value in abandoned carts', 'store-insights' ), wc_price( $c['open_value'] ) ),
		) );

		echo '<div class="si-grid"><div>';
		echo __( '<h2>Most visited pages</h2>', 'store-insights' );
		self::table( array( __( 'Page', 'store-insights' ), __( 'Views', 'store-insights' ), __( 'Visitors', 'store-insights' ) ), self::top_pages_rows( $since, 10 ) );
		echo '</div><div>';
		echo __( '<h2>Where they come from</h2>', 'store-insights' );
		self::table( array( __( 'Source', 'store-insights' ), __( 'Channel', 'store-insights' ), __( 'Visits', 'store-insights' ) ), self::source_rows( $since, 10, false ) );
		echo '</div></div>';
		echo __( '<h2>Countries</h2>', 'store-insights' );
		self::table( array( __( 'Country', 'store-insights' ), __( 'Visitors', 'store-insights' ), __( 'Orders', 'store-insights' ), __( 'Revenue', 'store-insights' ) ), self::country_rows( $since, 8 ) );
	}

	private static function funnel( $since, $visitors ) {
		global $wpdb;
		$t     = SI_Install::tables();
		$pv    = function ( $type ) use ( $wpdb, $t, $since ) {
			return (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(DISTINCT visitor_id) FROM {$t['pageviews']} WHERE " . self::fp() . "created_at >= %s AND page_type = %s",
				$since,
				$type
			) );
		};
		$steps = array(
			array( __( 'Visitors', 'store-insights' ), $visitors ),
			array( __( 'Viewed a product', 'store-insights' ), $pv( 'product' ) ),
			array( __( 'Added to cart', 'store-insights' ), (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT visitor_id) FROM {$t['carts']} WHERE " . self::fc() . "created_at >= %s", $since ) ) ),
			array( __( 'Reached checkout', 'store-insights' ), $pv( 'checkout' ) ),
			array( _x( 'Ordered', 'funnel step', 'store-insights' ), (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT visitor_id) FROM {$t['carts']} WHERE " . self::fc() . "created_at >= %s AND status IN ('converted','recovered')", $since ) ) ),
		);
		$top  = max( 1, $steps[0][1] );
		$prev = null;
		echo '<div class="si-funnel">';
		foreach ( $steps as $st ) {
			$w    = round( $st[1] / $top * 100, 1 );
			$note = null === $prev ? '' : ( $prev ? round( $st[1] / $prev * 100 ) . __( '% of the previous step', 'store-insights' ) : '' );
			printf(
				'<div class="si-funnel-row"><span class="si-funnel-label">%s</span><span class="si-funnel-track"><span class="si-funnel-bar" style="width:%s%%"></span></span><span class="si-funnel-num">%s</span><span class="si-funnel-note">%s</span></div>',
				esc_html( $st[0] ),
				esc_attr( max( $st[1] ? 0.5 : 0, $w ) ),
				esc_html( self::n( $st[1] ) ),
				esc_html( $note )
			);
			$prev = $st[1];
		}
		echo __( '</div><p class="si-muted">The steps “Viewed a product” and “Reached checkout” are counted from version 1.3 onwards.</p>', 'store-insights' );
	}

	private static function cart_stats( $since ) {
		global $wpdb;
		$t = SI_Install::tables();
		$r = $wpdb->get_row( $wpdb->prepare(
			"SELECT COUNT(*) created,
			        SUM(abandoned_at IS NOT NULL) abandoned,
			        SUM(status = 'recovered') recovered,
			        SUM(status IN ('converted','recovered')) ordered,
			        SUM(CASE WHEN status = 'recovered' THEN order_total ELSE 0 END) recovered_revenue,
			        SUM(CASE WHEN status IN ('abandoned','lost') THEN cart_total ELSE 0 END) open_value
			 FROM {$t['carts']} WHERE " . self::fc() . "created_at >= %s",
			$since
		) );
		$created   = (int) $r->created;
		$abandoned = (int) $r->abandoned;
		$recovered = (int) $r->recovered;
		return array(
			'created'           => $created,
			'abandoned'         => $abandoned,
			'recovered'         => $recovered,
			'ordered'           => (int) $r->ordered,
			'recovered_revenue' => (float) $r->recovered_revenue,
			'open_value'        => (float) $r->open_value,
			'abandon_rate'      => $created ? round( $abandoned / $created * 100 ) : 0,
			'recovery_rate'     => $abandoned ? round( $recovered / $abandoned * 100 ) : 0,
		);
	}
}
