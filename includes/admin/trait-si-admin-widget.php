<?php
defined( 'ABSPATH' ) || exit;

/**
 * IZOT Insights admin – The WordPress dashboard widget.
 * Part of class SI_Admin (used as a trait).
 */
trait SI_Admin_Widget {

	public static function dashboard_setup() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		wp_add_dashboard_widget( 'izot_insights_widget', 'IZOT Insights', array( __CLASS__, 'dashboard_widget' ) );

		// Първия път джаджата застава най-горе в първата колона; после остава там, където я преместите.
		if ( ! get_user_option( 'meta-box-order_dashboard' ) ) {
			global $wp_meta_boxes;
			$normal = $wp_meta_boxes['dashboard']['normal']['core'] ?? array();
			if ( isset( $normal['izot_insights_widget'] ) ) {
				$mine                                          = array( 'izot_insights_widget' => $normal['izot_insights_widget'] );
				$wp_meta_boxes['dashboard']['normal']['core'] = array_merge( $mine, $normal );
			}
		}
	}

	/** Данни за един период: 'today' (от полунощ) или брой дни. */
	private static function widget_period( $p ) {
		// Scope by the effective filter and local day, including the midnight boundary.
		$key = 'si_widget_' . md5( SI_VERSION . '|' . $p . '|' . self::fc() . '|' . self::midnight() );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		global $wpdb;
		$t   = SI_Install::tables();
		$now = time();
		if ( 'today' === $p ) {
			$midnight = ( new DateTime( 'today', wp_timezone() ) )->getTimestamp();
			$from     = $midnight;
			$prev     = array( $midnight - DAY_IN_SECONDS, $now - DAY_IN_SECONDS ); // вчера до този час
		} else {
			$from = $now - (int) $p * DAY_IN_SECONDS;
			$prev = array( $now - 2 * (int) $p * DAY_IN_SECONDS, $from );
		}
		$g     = function ( $ts ) {
			return gmdate( 'Y-m-d H:i:s', $ts );
		};
		$since = $g( $from );

		$range = function ( $sql, $col, $a, $b = null ) use ( $wpdb, $g ) {
			return null === $b
				? $wpdb->get_row( $wpdb->prepare( $sql . " AND {$col} >= %s", $g( $a ) ) )
				: $wpdb->get_row( $wpdb->prepare( $sql . " AND {$col} >= %s AND {$col} < %s", $g( $a ), $g( $b ) ) );
		};
		$q_vis = "SELECT COUNT(DISTINCT visitor_id) n FROM {$t['sessions']} WHERE " . self::fc() . '1=1';
		$q_pv  = "SELECT COUNT(*) n FROM {$t['pageviews']} WHERE " . self::fp() . '1=1';
		$q_ab  = "SELECT COUNT(*) n, COALESCE(SUM(cart_total),0) v FROM {$t['carts']} WHERE " . self::fc() . "status IN ('abandoned','lost')";
		$q_rec = "SELECT COUNT(*) n, COALESCE(SUM(order_total),0) v FROM {$t['carts']} WHERE " . self::fc() . "status = 'recovered'";

		$cur = array(
			'vis' => $range( $q_vis, 'started_at', $from ),
			'pv'  => $range( $q_pv, 'created_at', $from ),
			'ab'  => $range( $q_ab, 'abandoned_at', $from ),
			'rec' => $range( $q_rec, 'updated_at', $from ),
		);
		$old = array(
			'vis' => $range( $q_vis, 'started_at', $prev[0], $prev[1] ),
			'pv'  => $range( $q_pv, 'created_at', $prev[0], $prev[1] ),
		);

		// Мини-тенденция: по часове за „днес“, по дни иначе.
		if ( 'today' === $p ) {
			$n    = max( 1, (int) floor( ( $now - $from ) / HOUR_IN_SECONDS ) + 1 );
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT TIMESTAMPDIFF(HOUR, %s, started_at) b, COUNT(DISTINCT visitor_id) v FROM {$t['sessions']} WHERE " . self::fc() . 'started_at >= %s GROUP BY b',
				$since, $since
			) );
		} else {
			$n    = (int) $p;
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT TIMESTAMPDIFF(DAY, %s, started_at) b, COUNT(DISTINCT visitor_id) v FROM {$t['sessions']} WHERE " . self::fc() . 'started_at >= %s GROUP BY b',
				$since, $since
			) );
		}
		$spark = array_fill( 0, $n, 0 );
		foreach ( $rows as $r ) {
			if ( (int) $r->b >= 0 && (int) $r->b < $n ) {
				$spark[ (int) $r->b ] = (int) $r->v;
			}
		}

		$sources = $wpdb->get_results( $wpdb->prepare(
			"SELECT source, medium, COUNT(*) c FROM {$t['sessions']} WHERE " . self::fc() . 'started_at >= %s GROUP BY source, medium ORDER BY c DESC LIMIT 4',
			$since
		) );
		$countries = $wpdb->get_results( $wpdb->prepare(
			"SELECT country, COUNT(DISTINCT visitor_id) c FROM {$t['sessions']} WHERE " . self::fc() . 'started_at >= %s GROUP BY country ORDER BY c DESC LIMIT 4',
			$since
		) );
		$data = compact( 'cur', 'old', 'spark', 'sources', 'countries' );
		if ( ! in_array( null, $cur, true ) && ! in_array( null, $old, true ) && is_array( $rows ) && is_array( $sources ) && is_array( $countries ) && ! $wpdb->last_error ) {
			set_transient( $key, $data, MINUTE_IN_SECONDS );
		}
		return $data;
	}

	private static function widget_delta( $cur, $old, $label ) {
		$d = self::delta( (int) $cur, (int) $old );
		if ( null === $d ) {
			return '';
		}
		return sprintf(
			'<span class="si-w-delta %s" title="%s">%s %s%%</span>',
			$d >= 0 ? 'is-up' : 'is-down',
			esc_attr( $label ),
			$d >= 0 ? '&#9650;' : '&#9660;',
			esc_html( number_format_i18n( abs( $d ) ) )
		);
	}

	public static function dashboard_widget() {
		global $wpdb;
		$t      = SI_Install::tables();
		$online = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT visitor_id) FROM {$t['sessions']} WHERE " . self::fc() . 'last_activity >= %s', gmdate( 'Y-m-d H:i:s', time() - 5 * MINUTE_IN_SECONDS ) ) );
		$codes  = self::cc_codes();
		$base   = admin_url( 'admin.php?page=' . self::SLUG );

		echo '<div class="si-w">';
		echo '<div class="si-w-top">';
		printf(
			__( '<a class="si-w-online%s" href="%s"><span class="si-w-dot" aria-hidden="true"></span>%s online now</a>', 'store-insights' ),
			$online ? '' : ' is-zero',
			esc_url( self::url( array( 'tab' => 'live' ) ) ),
			esc_html( self::n( $online ) )
		);
		echo __( '<div class="si-w-seg" role="tablist" aria-label="Period">', 'store-insights' );
		foreach ( array( 'today' => __( 'Today', 'store-insights' ), '7' => __( '7 days', 'store-insights' ), '30' => __( '30 days', 'store-insights' ) ) as $k => $label ) {
			printf( '<button type="button" role="tab" data-p="%s" aria-selected="%s">%s</button>', esc_attr( $k ), 'today' === $k ? 'true' : 'false', esc_html( $label ) );
		}
		echo '</div></div>';

		if ( $codes ) {
			$names = array_map( function ( $c ) {
				return '--' === $c ? _x( 'Unknown', 'country', 'store-insights' ) : SI_Geo::country_name( $c );
			}, $codes );
			echo __( '<p class="si-w-filter">Only: ', 'store-insights' ) . esc_html( implode( ', ', $names ) ) . ' · <a href="' . esc_url( self::url( array( 'cc' => '' ) ) ) . __( '">show all</a></p>', 'store-insights' );
		}

		$compare = array( 'today' => __( 'compared with yesterday at this time', 'store-insights' ), '7' => __( 'compared with the previous 7 days', 'store-insights' ), '30' => __( 'compared with the previous 30 days', 'store-insights' ) );
		foreach ( array( 'today', '7', '30' ) as $p ) {
			$d    = self::widget_period( $p );
			$days = 'today' === $p ? 0 : (int) $p;
			echo '<div class="si-w-panel" data-p="' . esc_attr( $p ) . '" role="tabpanel"' . ( 'today' === $p ? '' : ' hidden' ) . '>';
			echo '<div class="si-w-kpis">';
			printf(
				__( '<a class="si-w-kpi si-w-kpi-main" href="%s"><span class="si-w-label">Visitors</span><span class="si-w-value">%s %s</span><span class="si-w-spark" data-spark="%s"></span></a>', 'store-insights' ),
				esc_url( self::url( array( 'tab' => 'overview', 'days' => $days ) ) ),
				esc_html( self::n( $d['cur']['vis']->n ) ),
				self::widget_delta( $d['cur']['vis']->n, $d['old']['vis']->n, $compare[ $p ] ), // phpcs:ignore
				esc_attr( wp_json_encode( $d['spark'] ) )
			);
			printf(
				__( '<a class="si-w-kpi" href="%s"><span class="si-w-label">Viewed pages</span><span class="si-w-value">%s %s</span></a>', 'store-insights' ),
				esc_url( self::url( array( 'tab' => 'pages', 'days' => $days ) ) ),
				esc_html( self::n( $d['cur']['pv']->n ) ),
				self::widget_delta( $d['cur']['pv']->n, $d['old']['pv']->n, $compare[ $p ] ) // phpcs:ignore
			);
			printf(
				__( '<a class="si-w-kpi" href="%s"><span class="si-w-label">Abandoned carts</span><span class="si-w-value">%s</span><span class="si-w-sub">%s</span></a>', 'store-insights' ),
				esc_url( self::url( array( 'tab' => 'carts', 'days' => $days, 'status' => 'abandoned' ) ) ),
				esc_html( self::n( $d['cur']['ab']->n ) ),
				esc_html( (float) $d['cur']['ab']->v > 0 ? SI_Recovery::plain_price( $d['cur']['ab']->v ) . __( ' not recovered', 'store-insights' ) : __( 'none', 'store-insights' ) )
			);
			printf(
				__( '<a class="si-w-kpi" href="%s"><span class="si-w-label">Recovered customers</span><span class="si-w-value">%s</span><span class="si-w-sub">%s</span></a>', 'store-insights' ),
				esc_url( self::url( array( 'tab' => 'carts', 'days' => $days, 'status' => 'recovered' ) ) ),
				esc_html( self::n( $d['cur']['rec']->n ) ),
				esc_html( (float) $d['cur']['rec']->v > 0 ? SI_Recovery::plain_price( $d['cur']['rec']->v ) . __( ' revenue', 'store-insights' ) : __( 'none yet', 'store-insights' ) )
			);
			echo __( '</div><div class="si-w-cols"><div><h4>Sources</h4>', 'store-insights' );
			if ( ! $d['sources'] ) {
				echo __( '<p class="si-w-empty">No visits.</p>', 'store-insights' );
			} else {
				$max = max( 1, (int) $d['sources'][0]->c );
				echo '<ul class="si-w-bars">';
				foreach ( $d['sources'] as $r ) {
					printf(
						'<li><span class="si-w-bar-label" title="%2$s">%1$s</span><span class="si-w-bar"><span style="width:%3$s%%"></span></span><span class="si-w-bar-num">%4$s</span></li>',
						esc_html( '(direct)' === $r->source ? __( 'Direct', 'store-insights' ) : $r->source ),
						esc_attr( self::medium_label( $r->medium ) ),
						esc_attr( round( $r->c / $max * 100 ) ),
						esc_html( self::n( $r->c ) )
					);
				}
				echo '</ul>';
			}
			echo __( '</div><div><h4>Countries</h4>', 'store-insights' );
			if ( ! $d['countries'] ) {
				echo __( '<p class="si-w-empty">No visits.</p>', 'store-insights' );
			} else {
				echo '<ul class="si-w-list">';
				foreach ( $d['countries'] as $r ) {
					printf(
						'<li><span class="si-w-flag">%s</span>%s<span class="si-w-num">%s</span></li>',
						$r->country ? SI_Geo::flag( $r->country ) : '&#10067;', // phpcs:ignore
						esc_html( SI_Geo::country_name( $r->country ) ),
						esc_html( self::n( $r->c ) )
					);
				}
				echo '</ul>';
			}
			echo '</div></div></div>';
		}

		// Последни изоставени колички (независимо от периода).
		$carts = $wpdb->get_results( "SELECT country, cart_total, currency, items, abandoned_at, visitor_id FROM {$t['carts']} WHERE " . self::fc() . "status = 'abandoned' ORDER BY abandoned_at DESC LIMIT 4" ); // phpcs:ignore
		echo __( '<h4 class="si-w-h">Latest abandoned carts</h4>', 'store-insights' );
		if ( ! $carts ) {
			echo __( '<p class="si-w-empty">No abandoned carts. 🎉</p>', 'store-insights' );
		} else {
			echo '<ul class="si-w-carts">';
			foreach ( $carts as $c ) {
				$items = json_decode( (string) $c->items, true );
				$first = is_array( $items ) && $items ? $items[0]['name'] : '';
				$more  = is_array( $items ) && count( $items ) > 1 ? ' +' . ( count( $items ) - 1 ) : '';
				printf(
					__( '<li><span class="si-w-flag">%s</span><span class="si-w-cart-main"><strong>%s</strong><span>%s%s</span></span><span class="si-w-cart-side"><span>%s</span><a href="%s">journey &rarr;</a></span></li>', 'store-insights' ),
					$c->country ? SI_Geo::flag( $c->country ) : '&#10067;', // phpcs:ignore
					esc_html( SI_Recovery::plain_price( $c->cart_total, $c->currency ) ),
					esc_html( $first ),
					esc_html( $more ),
					esc_html( __( 'ago ', 'store-insights' ) . human_time_diff( self::gmt_ts( $c->abandoned_at ) ) ),
					esc_url( self::url( array( 'tab' => 'visitor', 'vid' => $c->visitor_id ) ) )
				);
			}
			echo '</ul>';
		}

		printf(
			__( '<div class="si-w-foot"><a class="button button-primary" href="%s">Open IZOT Insights</a><a href="%s">Carts</a><a href="%s">Keywords</a></div>', 'store-insights' ),
			esc_url( $base ),
			esc_url( self::url( array( 'tab' => 'carts' ) ) ),
			esc_url( self::url( array( 'tab' => 'seo' ) ) )
		);
		echo '</div>';
	}
}
