<?php
defined( 'ABSPATH' ) || exit;

/**
 * IZOT Insights admin – “Live” and “Audience” tabs.
 * Part of class SI_Admin (used as a trait).
 */
trait SI_Admin_Audience {

	private static function tab_live() {
		global $wpdb;
		$t    = SI_Install::tables();
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$t['sessions']} WHERE " . self::fc() . "last_activity >= %s ORDER BY last_activity DESC LIMIT 100",
			gmdate( 'Y-m-d H:i:s', time() - 5 * MINUTE_IN_SECONDS )
		) );

		$carts = array();
		if ( $rows ) {
			$vids  = array_values( array_unique( wp_list_pluck( $rows, 'visitor_id' ) ) );
			$ph    = implode( ',', array_fill( 0, count( $vids ), '%s' ) );
			$carts = $wpdb->get_results( $wpdb->prepare(
				"SELECT visitor_id, cart_total, currency, item_count FROM {$t['carts']} WHERE " . self::fc() . "status = 'active' AND visitor_id IN ($ph)",
				$vids
			), OBJECT_K );
		}

		$people = count( array_unique( wp_list_pluck( $rows, 'visitor_id' ) ) );
		echo '<div class="si-live" data-refresh="30">';
		printf(
			__( '<p class="si-live-head"><span class="si-live-dot" aria-hidden="true"></span><strong>%s</strong> %s on the site right now <span class="si-muted">– active in the last 5 minutes, refreshes every 30 seconds</span></p>', 'store-insights' ),
			esc_html( self::n( $people ) ),
			1 === $people ? __( 'person', 'store-insights' ) : __( 'people', 'store-insights' )
		);

		$out = array();
		foreach ( $rows as $r ) {
			$cart = isset( $carts[ $r->visitor_id ] ) ? $carts[ $r->visitor_id ] : null;
			$out[] = array(
				SI_Geo::place_html( $r->country, $r->city, $r->region ) . '<br><span class="si-muted">' . ( $r->is_returning ? __( 'returning', 'store-insights' ) : __( 'new visitor', 'store-insights' ) ) . '</span>' . ( $r->ip ? '<br>' . self::ip_html( $r->ip ) : '' ),
				'<a href="' . esc_url( home_url( $r->current_path ) ) . '" target="_blank" rel="noopener">' . esc_html( $r->current_title ? $r->current_title : $r->current_path ) . '</a><br><span class="si-path">' . esc_html( $r->current_path ) . '</span>',
				esc_html( '(direct)' === $r->source ? __( 'Direct', 'store-insights' ) : $r->source ) . '<br><span class="si-muted">' . esc_html( self::medium_label( $r->medium ) ) . '</span>' . ( ( $kw = SI_GSC::keyword_html( $r ) ) ? '<br>' . $kw : '' ),
				esc_html( self::device_label( $r->device ) ) . '<br><span class="si-muted">' . esc_html( trim( $r->browser . ', ' . $r->os, ', ' ) ) . '</span>',
				self::n( $r->pageviews ),
				esc_html( human_time_diff( self::gmt_ts( $r->started_at ) ) ),
				$cart ? wc_price( $cart->cart_total, array( 'currency' => $cart->currency ) ) . '<br><span class="si-muted">' . (int) $cart->item_count . __( ' pcs</span>', 'store-insights' ) : '—',
				self::visitor_link( $r->visitor_id ),
			);
		}
		self::table( array( __( 'Visitor', 'store-insights' ), __( 'Viewing now', 'store-insights' ), __( 'Came from', 'store-insights' ), __( 'Device', 'store-insights' ), __( 'Pages', 'store-insights' ), __( 'On the site for', 'store-insights' ), __( 'Cart', 'store-insights' ), '' ), $out, __( 'No active visitors at the moment.', 'store-insights' ) );
		echo '</div>';
	}

	private static function tab_audience( $days ) {
		global $wpdb;
		$t     = SI_Install::tables();
		$since = self::since( $days );

		$nr = $wpdb->get_row( $wpdb->prepare(
			"SELECT COUNT(DISTINCT CASE WHEN is_returning = 0 THEN visitor_id END) new_v,
			        COUNT(DISTINCT CASE WHEN is_returning = 1 THEN visitor_id END) ret_v,
			        COUNT(DISTINCT CASE WHEN country <> '' THEN country END) countries,
			        COUNT(DISTINCT CASE WHEN city <> '' THEN CONCAT(country, city) END) cities
			 FROM {$t['sessions']} WHERE " . self::fc() . "started_at >= %s",
			$since
		) );
		self::cards( array(
			array( __( 'New visitors', 'store-insights' ), self::n( $nr->new_v ) ),
			array( __( 'Returning', 'store-insights' ), self::n( $nr->ret_v ) ),
			array( __( 'Countries', 'store-insights' ), self::n( $nr->countries ) ),
			array( __( 'Cities', 'store-insights' ), self::n( $nr->cities ) ),
		) );

		echo '<div class="si-grid"><div>';
		echo __( '<h2>Countries</h2>', 'store-insights' );
		self::table( array( __( 'Country', 'store-insights' ), __( 'Visitors', 'store-insights' ), __( 'Orders', 'store-insights' ), __( 'Revenue', 'store-insights' ), '' ), self::country_rows( $since, 50, true ) );
		echo '</div><div>';

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT country, region, city, COUNT(DISTINCT visitor_id) v FROM {$t['sessions']}
			 WHERE started_at >= %s AND city <> '' GROUP BY country, region, city ORDER BY v DESC LIMIT 30",
			$since
		) );
		$out = array();
		foreach ( $rows as $r ) {
			$out[] = array( SI_Geo::place_html( $r->country, $r->city, $r->region ), self::n( $r->v ) );
		}
		echo __( '<h2>Cities</h2>', 'store-insights' );
		$hint = __( 'No city data yet. Cities come from ipinfo.io or Cloudflare – see Settings → Tracking and geolocation.', 'store-insights' );
		self::table( array( __( 'City', 'store-insights' ), __( 'Visitors', 'store-insights' ) ), $out, $hint );
		echo '</div></div>';

		echo '<div class="si-grid si-grid-4">';
		self::dimension_donut( $since, 'device', __( 'Device', 'store-insights' ), array( __CLASS__, 'device_label' ) );
		self::dimension_donut( $since, 'browser', __( 'Browser', 'store-insights' ) );
		self::dimension_donut( $since, 'os', __( 'Operating system', 'store-insights' ) );
		self::dimension_donut( $since, 'language', __( 'Browser language', 'store-insights' ) );
		echo '</div>';

		self::heatmap( $since );
	}

	private static function heatmap( $since ) {
		global $wpdb;
		$t      = SI_Install::tables();
		$offset = (int) wp_timezone()->getOffset( new DateTime( 'now', new DateTimeZone( 'UTC' ) ) );
		$rows   = $wpdb->get_results( $wpdb->prepare(
			"SELECT DAYOFWEEK(DATE_ADD(started_at, INTERVAL %d SECOND)) dw, HOUR(DATE_ADD(started_at, INTERVAL %d SECOND)) h, COUNT(*) c
			 FROM {$t['sessions']} WHERE " . self::fc() . "started_at >= %s GROUP BY dw, h",
			$offset,
			$offset,
			$since
		) );
		$grid = array();
		$max  = 1;
		foreach ( $rows as $r ) {
			$grid[ (int) $r->dw ][ (int) $r->h ] = (int) $r->c;
			$max                                 = max( $max, (int) $r->c );
		}
		$days = array( 2 => __( 'Mon', 'store-insights' ), 3 => __( 'Tue', 'store-insights' ), 4 => __( 'Wed', 'store-insights' ), 5 => __( 'Thu', 'store-insights' ), 6 => __( 'Fri', 'store-insights' ), 7 => __( 'Sat', 'store-insights' ), 1 => __( 'Sun', 'store-insights' ) );

		echo __( '<h2>When they visit</h2><p class="si-muted si-heat-intro">Visits by day and hour (', 'store-insights' ) . esc_html( wp_timezone_string() ) . __( '). A good guide for timing campaigns and emails.</p>', 'store-insights' );
		echo '<div class="si-scroll"><table class="si-heat"><thead><tr><th></th>';
		for ( $h = 0; $h < 24; $h++ ) {
			echo '<th>' . ( 0 === $h % 3 ? sprintf( '%02d', $h ) : '' ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $days as $dw => $label ) {
			echo '<tr><th>' . esc_html( $label ) . '</th>';
			for ( $h = 0; $h < 24; $h++ ) {
				$c = isset( $grid[ $dw ][ $h ] ) ? $grid[ $dw ][ $h ] : 0;
				$a = $c ? 0.08 + 0.92 * $c / $max : 0;
				printf(
					__( '<td style="background:rgba(217,43,33,%s)" title="%s %02d:00 – %s visits"></td>', 'store-insights' ),
					esc_attr( round( $a, 3 ) ),
					esc_attr( $label ),
					$h,
					esc_attr( self::n( $c ) )
				);
			}
			echo '</tr>';
		}
		echo '</tbody></table></div>';
		echo __( '<div class="si-heat-legend" aria-hidden="true">less <i style="opacity:.15"></i><i style="opacity:.35"></i><i style="opacity:.6"></i><i style="opacity:.85"></i><i></i> more</div>', 'store-insights' );
	}
}
