<?php
defined( 'ABSPATH' ) || exit;

/**
 * IZOT Insights admin – Visitor profile.
 * Part of class SI_Admin (used as a trait).
 */
trait SI_Admin_Visitor {

	private static function visitor_carts( $vid ) {
		global $wpdb;
		$t = SI_Install::tables();
		$carts = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t['carts']} WHERE " . self::fc() . "visitor_id = %s ORDER BY id DESC LIMIT 20", $vid ) );
		if ( $carts ) {
			$out = array();
			foreach ( $carts as $c ) {
				$items = json_decode( (string) $c->items, true );
				$names = array();
				foreach ( is_array( $items ) ? $items : array() as $it ) {
					$names[] = esc_html( $it['name'] ) . ' &times; ' . (int) $it['qty'];
				}
				$order = '—';
				if ( $c->order_id && ( $o = wc_get_order( $c->order_id ) ) ) {
					$order = '<a href="' . esc_url( $o->get_edit_order_url() ) . '">#' . esc_html( $o->get_order_number() ) . '</a>';
				}
				$out[] = array(
					esc_html( get_date_from_gmt( $c->created_at, 'd.m.Y H:i' ) ),
					implode( '<br>', $names ),
					wc_price( $c->cart_total, array( 'currency' => $c->currency ) ),
					'<span class="si-status si-status-' . esc_attr( $c->status ) . '">' . esc_html( self::statuses()[ $c->status ] ?? $c->status ) . '</span>',
					(int) $c->emails_sent,
					$order,
				);
			}
			echo __( '<h2>Carts</h2>', 'store-insights' );
			self::table( array( __( 'Created', 'store-insights' ), __( 'Products', 'store-insights' ), __( 'Value', 'store-insights' ), __( 'Status', 'store-insights' ), __( 'Emails', 'store-insights' ), __( 'Order', 'store-insights' ) ), $out );
		}

		return $carts;
	}

	/** IP с бутони „Блокирай“ и „Провери“ (HTML). */
	/** Всички IP адреси на посетителя (най-новите първи). */
	private static function visitor_ips( $vid ) {
		global $wpdb;
		$t   = SI_Install::tables();
		$ips = $wpdb->get_col( $wpdb->prepare(
			"SELECT ip FROM {$t['sessions']} AS x WHERE x.visitor_id = %s AND x.ip <> '' GROUP BY ip ORDER BY MAX(x.started_at) DESC LIMIT 5",
			$vid
		) );
		if ( ! $ips ) {
			return '<span class="si-muted">' . ( 'off' === SI_Settings::get( 'ip_mode' ) ? __( 'not recorded (disabled in settings)', 'store-insights' ) : __( 'not recorded – visits from before version 2.3 or older than ', 'store-insights' ) . (int) SI_Settings::get( 'ip_retention_days' ) . __( ' days have no IP', 'store-insights' ) ) . '</span>';
		}
		return implode( '<br>', array_map( array( __CLASS__, 'ip_html' ), $ips ) );
	}

	private static function ip_html( $ip, $actions = true ) {
		if ( ! $ip ) {
			return '';
		}
		$masked = 'masked' === SI_Settings::get( 'ip_mode' ) || preg_match( '/\.0$|::$/', $ip );
		$html   = '<code class="si-ip">' . esc_html( $ip ) . '</code>';
		if ( $actions ) {
			$check = self::url( array( 'tab' => 'block', 'test_ip' => $ip ) );
			$html .= ' <a class="si-ip-act" href="' . esc_url( $check ) . __( '#si-ip-test">Check</a>', 'store-insights' );
			if ( ! $masked ) {
				$html .= ' <a class="si-ip-act si-ip-block" href="' . esc_url( self::block_url( 'block_ip', $ip ) ) . '" onclick="return confirm(' . esc_attr( wp_json_encode( __( 'Block ', 'store-insights' ) . $ip . '?' ) ) . __( ')">Block</a>', 'store-insights' );
			}
		}
		return $html;
	}

	private static function tab_visitor() {
		global $wpdb;
		self::$no_filter = true; // профилът показва цялата история на посетителя
		$t   = SI_Install::tables();
		$vid = SI_Tracker::clean_id( isset( $_GET['vid'] ) ? wp_unslash( $_GET['vid'] ) : '' );
		$v   = $vid ? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t['visitors']} WHERE " . self::fc() . "visitor_id = %s", $vid ) ) : null;

		echo '<p><a href="' . esc_url( wp_get_referer() ? wp_get_referer() : self::url( array( 'tab' => 'carts' ) ) ) . __( '">&larr; Back</a></p>', 'store-insights' );

		$sessions = $vid ? $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$t['sessions']} WHERE " . self::fc() . "visitor_id = %s ORDER BY started_at DESC LIMIT 20",
			$vid
		) ) : array();

		if ( ! $v && ! $sessions ) {
			$days    = (int) SI_Settings::get( 'retention_days' );
			$has_any = $vid ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t['carts']} AS x WHERE x.visitor_id = %s", $vid ) ) : 0;
			echo '<div class="si-callout"><p><strong>' . ( $has_any ? __( 'This customer has a cart, but no viewed pages were recorded.', 'store-insights' ) : __( 'No data for this visitor.', 'store-insights' ) ) . '</strong></p>';
			echo __( '<p>The cart is recorded by the server, the viewed pages by a small script in the customer’s browser. When the script does not run, only the cart remains. The most common reasons:</p><ul class="si-reasons">', 'store-insights' )
				. __( '<li><strong>Cookie banner:</strong> the customer has not consented to statistics. If you use a cookie plugin (Complianz, CookieYes etc.), pages are not counted without consent – as the law requires.</li>', 'store-insights' )
				. __( '<li><strong>Ad blocker</strong> or JavaScript turned off in the browser.</li>', 'store-insights' )
				. __( '<li><strong>Cached page</strong> from before IZOT Insights was installed – clear the site cache (WP Rocket, LiteSpeed, Cloudflare) so the script loads.</li>', 'store-insights' )
				. __( '<li>The visits are older than <strong>', 'store-insights' ) . esc_html( self::n( $days ) ) . __( ' days</strong> and were deleted automatically. The period is changed in <a href="', 'store-insights' ) . esc_url( self::url( array( 'tab' => 'settings', 'section' => 'tracking' ) ) ) . __( '">Settings → Tracking and geolocation</a>.</li>', 'store-insights' )
				. '</ul></div>';
			self::visitor_carts( $vid );
			return;
		}

		$stats = $wpdb->get_row( $wpdb->prepare(
			"SELECT COUNT(*) s, SUM(pageviews) p, SUM(TIMESTAMPDIFF(SECOND, started_at, last_activity)) d FROM {$t['sessions']} WHERE " . self::fc() . "visitor_id = %s",
			$vid
		) );
		$last  = $sessions ? $sessions[0] : null;

		$who = __( 'Anonymous visitor', 'store-insights' );
		if ( $v && $v->user_id ) {
			$user = get_userdata( (int) $v->user_id );
			if ( $user ) {
				$orders = function_exists( 'wc_get_customer_order_count' ) ? wc_get_customer_order_count( $user->ID ) : 0;
				$who    = '<a href="' . esc_url( get_edit_user_link( $user->ID ) ) . '">' . esc_html( $user->display_name ) . '</a> <span class="si-muted">' . esc_html( $user->user_email ) . ' · ' . (int) $orders . __( ' orders in total</span>', 'store-insights' );
			}
		} else {
			$email = $wpdb->get_var( $wpdb->prepare( "SELECT email FROM {$t['carts']} WHERE " . self::fc() . "visitor_id = %s AND email <> '' ORDER BY id DESC LIMIT 1", $vid ) );
			if ( $email ) {
				$who = __( 'Guest <span class="si-muted">', 'store-insights' ) . esc_html( $email ) . '</span>';
			}
		}

		echo '<div class="si-profile"><h2>' . wp_kses_post( $who ) . '</h2>';
		$geo_cc   = $last ? $last->country : ( $v ? $v->country : '' );
		$geo_city = $last ? $last->city : ( $v ? $v->city : '' );
		$facts    = array(
			__( 'Location', 'store-insights' )   => SI_Geo::place_html( $geo_cc, $geo_city, $last ? $last->region : '' ),
			__( 'First visit', 'store-insights' )  => $v ? esc_html( get_date_from_gmt( $v->first_seen, 'd.m.Y H:i' ) ) : '—',
			__( 'Last', 'store-insights' )         => $v ? esc_html( get_date_from_gmt( $v->last_seen, 'd.m.Y H:i' ) ) : '—',
			__( 'Visits', 'store-insights' )        => self::n( $stats->s ) . ' · ' . self::n( $stats->p ) . __( ' pages · ', 'store-insights' ) . esc_html( self::duration( (float) $stats->d ) ) . __( ' in total', 'store-insights' ),
			__( 'Device', 'store-insights' )       => $last ? esc_html( self::device_label( $last->device ) . ', ' . $last->browser . ', ' . $last->os . ( $last->screen ? ', ' . $last->screen : '' ) ) : '—',
			__( 'Language', 'store-insights' )             => $last && $last->language ? esc_html( $last->language ) : '—',
			__( 'IP address', 'store-insights' )         => self::visitor_ips( $vid ),
			__( 'First came from', 'store-insights' ) => $v ? esc_html( ( '(direct)' === $v->source ? __( 'Direct', 'store-insights' ) : $v->source ) . ' / ' . self::medium_label( $v->medium ) ) . ( $v->campaign ? __( ' <span class="si-muted">campaign ', 'store-insights' ) . esc_html( $v->campaign ) . '</span>' : '' ) : '—',
		);
		echo '<dl class="si-facts">';
		foreach ( $facts as $k => $val ) {
			echo '<dt>' . esc_html( $k ) . '</dt><dd>' . $val . '</dd>'; // phpcs:ignore
		}
		echo '</dl></div>';

		self::visitor_carts( $vid );

		// Посещения с пълен път
		$by_session = array();
		if ( $sessions ) {
			$sids = wp_list_pluck( $sessions, 'session_id' );
			$ph   = implode( ',', array_fill( 0, count( $sids ), '%s' ) );
			$pvs  = $wpdb->get_results( $wpdb->prepare(
				"SELECT session_id, path, title, page_type, search, created_at FROM {$t['pageviews']} WHERE " . self::fp() . "session_id IN ($ph) ORDER BY id ASC LIMIT 2000",
				$sids
			) );
			foreach ( $pvs as $pv ) {
				$by_session[ $pv->session_id ][] = $pv;
			}
		}

		echo __( '<h2>Visits</h2>', 'store-insights' );
		foreach ( $sessions as $se ) {
			$dur = self::gmt_ts( $se->last_activity ) - self::gmt_ts( $se->started_at );
			echo '<details class="si-session"' . ( $se === $sessions[0] ? ' open' : '' ) . '><summary>';
			printf(
				__( '<strong>%s</strong> <span class="si-muted">· %s / %s · %s · %s pages · %s</span>', 'store-insights' ),
				esc_html( get_date_from_gmt( $se->started_at, 'd.m.Y H:i' ) ),
				esc_html( '(direct)' === $se->source ? __( 'Direct', 'store-insights' ) : $se->source ),
				esc_html( self::medium_label( $se->medium ) ),
				wp_kses_post( SI_Geo::place_html( $se->country, $se->city ) ),
				esc_html( self::n( $se->pageviews ) ),
				esc_html( self::duration( $dur ) )
			);
			$kw = SI_GSC::keyword_html( $se );
			if ( $kw ) {
				echo '<span class="si-session-kw">' . $kw . '</span>'; // phpcs:ignore
			}
			if ( ! empty( $se->ip ) ) {
				echo ' <span class="si-muted">· IP</span> ' . self::ip_html( $se->ip, false ); // phpcs:ignore
			}
			echo '</summary><ol class="si-timeline">';
			foreach ( $by_session[ $se->session_id ] ?? array() as $pv ) {
				$type = self::type_label( $pv->page_type );
				printf(
					'<li><time>%s</time> %s<a href="%s" target="_blank" rel="noopener">%s</a>%s</li>',
					esc_html( get_date_from_gmt( $pv->created_at, 'H:i:s' ) ),
					$type ? '<span class="si-tag si-tag-' . esc_attr( $pv->page_type ) . '">' . esc_html( $type ) . '</span> ' : '',
					esc_url( home_url( $pv->path ) ),
					esc_html( $pv->title ? $pv->title : $pv->path ),
					$pv->search ? __( ' <span class="si-muted">searches “', 'store-insights' ) . esc_html( $pv->search ) . '“</span>' : ''
				);
			}
			echo '</ol></details>';
		}
	}
}
