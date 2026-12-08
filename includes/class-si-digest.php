<?php
defined( 'ABSPATH' ) || exit;

/**
 * Weekly report for the owner: three numbers for the last 7 days (vs. the 7 days before) and up to
 * three things worth attention. Sent once a week (default Monday 9:00, site time) as an email and as a
 * phone notification to everyone with “Weekly report” switched on in the app.
 */
class SI_Digest {

	const WEEK = 'si_digest_week';

	public static function init() {
		add_action( 'admin_post_si_digest_test', array( __CLASS__, 'test' ) );
	}

	/** Called from the 15-minute cron. */
	public static function maybe_send() {
		$s    = SI_Settings::all();
		$day  = (int) wp_date( 'N' );
		$hour = (int) wp_date( 'G' );
		$want = min( 7, max( 1, (int) $s['digest_day'] ) );
		// On the chosen day after the hour, or later in the same week if the site had no visits to run the cron.
		if ( $day < $want || $hour < (int) $s['digest_hour'] ) {
			return;
		}
		$week = wp_date( 'o-W' );
		if ( get_option( self::WEEK ) === $week ) {
			return;
		}
		update_option( self::WEEK, $week, false ); // first, so two cron runs at once cannot send it twice
		$d = self::build();
		if ( ! empty( $s['digest_email'] ) ) {
			self::email( $d, self::recipient( $s ) );
		}
		SI_Push::notify( 'digest', $d['push_title'], $d['push_body'], SI_App::url( '#/' ), 'digest-' . $week );
	}

	private static function recipient( $s ) {
		foreach ( array( $s['digest_to'], $s['admin_notify_email'], get_option( 'admin_email' ) ) as $to ) {
			if ( is_email( $to ) ) {
				return $to;
			}
		}
		return '';
	}

	private static function plain( $amount ) {
		return html_entity_decode( wp_strip_all_tags( wc_price( $amount ) ), ENT_QUOTES, 'UTF-8' );
	}

	private static function admin( $tab, $hash = '' ) {
		return admin_url( 'admin.php?page=store-insights&tab=' . $tab . '&days=7' ) . $hash;
	}

	/**
	 * The report for the 7 full days before today (site time).
	 *
	 * @return array { from, to, numbers: [ [label, value, delta|null] ], watch: [ [text, url] ], push_title, push_body }
	 */
	public static function build() {
		global $wpdb;
		$t     = SI_Install::tables();
		$to    = ( new DateTime( 'today', wp_timezone() ) )->getTimestamp();
		$from  = $to - 7 * DAY_IN_SECONDS;
		$pfrom = $from - 7 * DAY_IN_SECONDS;
		$g     = function ( $ts ) {
			return gmdate( 'Y-m-d H:i:s', $ts );
		};
		$delta = function ( $cur, $prev ) {
			return $prev > 0 ? (int) round( ( $cur - $prev ) / $prev * 100 ) : null;
		};

		$cur  = SI_Sales::aggregate( $g( $from ), $g( $to ) );
		$prev = SI_Sales::aggregate( $g( $pfrom ), $g( $from ) );
		$ct   = $cur['totals'];
		$pt   = $prev['totals'];

		$numbers = array(
			array( __( 'Net revenue', 'store-insights' ), self::plain( $ct['revenue'] ), $delta( $ct['revenue'], $pt['revenue'] ) ),
			array( __( 'Orders', 'store-insights' ), number_format_i18n( $ct['orders'] ), $delta( $ct['orders'], $pt['orders'] ) ),
		);
		$pf = null;
		if ( SI_Profit::configured() ) {
			$pf  = SI_Profit::period( $g( $from ), $g( $to ) );
			$ppf = SI_Profit::period( $g( $pfrom ), $g( $from ) );
			$numbers[] = array( __( 'Gross profit', 'store-insights' ), self::plain( $pf['profit'] ), $delta( $pf['profit'], $ppf['profit'] ) );
		} else {
			$v  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT visitor_id) FROM {$t['sessions']} WHERE started_at >= %s AND started_at < %s", $g( $from ), $g( $to ) ) ); // phpcs:ignore
			$pv = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT visitor_id) FROM {$t['sessions']} WHERE started_at >= %s AND started_at < %s", $g( $pfrom ), $g( $from ) ) ); // phpcs:ignore
			$numbers[] = array( __( 'Visitors', 'store-insights' ), number_format_i18n( $v ), $delta( $v, $pv ) );
		}

		$watch = array();
		$name  = function ( $id ) {
			$p = wc_get_product( $id );
			return $p ? wp_strip_all_tags( $p->get_name() ) : '#' . (int) $id;
		};

		// 1) Products running out.
		$out = array_filter( SI_Sales::forecast( 30, (int) SI_Settings::get( 'stock_lead' ), (int) SI_Settings::get( 'stock_cover' ) ), function ( $r ) {
			return in_array( $r['status'], array( 'out', 'now' ), true );
		} );
		if ( $out ) {
			$list    = array_map( function ( $r ) use ( $name ) {
				return $name( $r['id'] );
			}, array_slice( array_values( $out ), 0, 3 ) );
			/* translators: 1: number of products, 2: product names */
			$watch[] = array( sprintf( _n( '%1$d selling product needs restocking: %2$s', '%1$d selling products need restocking: %2$s', count( $out ), 'store-insights' ), count( $out ), implode( ', ', $list ) . ( count( $out ) > 3 ? ' …' : '' ) ), self::admin( 'sales' ) );
		}

		// 2) Products sold at a loss.
		if ( $pf ) {
			$loss = array_filter( $pf['parents'], function ( $p ) {
				return $p[1] < 0 && 0.0 === (float) $p[2];
			} );
			if ( $loss ) {
				uasort( $loss, function ( $a, $b ) {
					return $a[1] <=> $b[1];
				} );
				$id      = (int) key( $loss );
				/* translators: 1: product, 2: amount */
				$watch[] = array( sprintf( __( '%1$s was sold at a loss: %2$s for the week. Check the price or the cost price.', 'store-insights' ), $name( $id ), self::plain( $loss[ $id ][1] ) ), self::admin( 'sales', '&sort=profit' ) );
			}
		}

		// 3) The product whose sales fell the most.
		$drop = null;
		foreach ( (array) $prev['rows'] as $id => $r ) {
			$was = (float) $r->qty;
			$now = isset( $cur['rows'][ $id ] ) ? (float) $cur['rows'][ $id ]->qty : 0;
			$lost = (float) $r->revenue - ( isset( $cur['rows'][ $id ] ) ? (float) $cur['rows'][ $id ]->revenue : 0 );
			if ( $was >= 3 && $now <= $was / 2 && ( ! $drop || $lost > $drop[3] ) ) {
				$drop = array( $id, $was, $now, $lost );
			}
		}
		if ( $drop ) {
			/* translators: 1: product, 2: units this week, 3: units the week before */
			$watch[] = array( sprintf( __( 'Sales of %1$s fell: %2$s pcs this week, %3$s the week before.', 'store-insights' ), $name( $drop[0] ), number_format_i18n( $drop[2] ), number_format_i18n( $drop[1] ) ), self::admin( 'sales' ) );
		}

		// 4) New missing pages (404) that people open.
		$new404 = $wpdb->get_row( $wpdb->prepare(
			"SELECT path, COUNT(*) n FROM {$t['pageviews']} WHERE page_type = '404' AND created_at >= %s AND created_at < %s
			 AND path NOT IN (SELECT path FROM {$t['pageviews']} WHERE page_type = '404' AND created_at >= %s AND created_at < %s)
			 GROUP BY path HAVING n >= 3 ORDER BY n DESC LIMIT 1",
			$g( $from ),
			$g( $to ),
			$g( $from - 28 * DAY_IN_SECONDS ),
			$g( $from )
		) ); // phpcs:ignore
		if ( $new404 ) {
			/* translators: 1: address, 2: number of visits */
			$watch[] = array( sprintf( __( 'A missing page is being opened: %1$s (%2$s times). Redirect it to the right page.', 'store-insights' ), $new404->path, number_format_i18n( $new404->n ) ), self::admin( 'pages' ) );
		}

		// 5) Changes from AI waiting for approval.
		$waiting = SI_AI_Changes::count_pending();
		if ( $waiting ) {
			/* translators: %d: number of changes */
			$watch[] = array( sprintf( _n( '%d change from AI waits for your approval.', '%d changes from AI wait for your approval.', $waiting, 'store-insights' ), $waiting ), self::admin( 'seo', '#si-ai-review' ) );
		}

		// 6) Visits from AI assistants.
		$ai  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t['sessions']} WHERE medium = 'ai' AND started_at >= %s AND started_at < %s", $g( $from ), $g( $to ) ) ); // phpcs:ignore
		$pai = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t['sessions']} WHERE medium = 'ai' AND started_at >= %s AND started_at < %s", $g( $pfrom ), $g( $from ) ) ); // phpcs:ignore
		if ( $ai >= 3 && $ai > $pai * 1.2 ) {
			$d       = $delta( $ai, $pai );
			/* translators: 1: visits, 2: change, e.g. "+40%" */
			$watch[] = array( sprintf( __( 'Visits from AI assistants (ChatGPT, Perplexity…): %1$s %2$s.', 'store-insights' ), number_format_i18n( $ai ), null === $d ? __( '(new)', 'store-insights' ) : '(+' . $d . '%)' ), self::admin( 'ai' ) );
		}

		// 7) Abandoned carts.
		$ab = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) n, COALESCE(SUM(cart_total),0) v FROM {$t['carts']} WHERE status IN ('abandoned','lost') AND created_at >= %s AND created_at < %s", $g( $from ), $g( $to ) ) ); // phpcs:ignore
		if ( $ab && (int) $ab->n > 0 ) {
			/* translators: 1: number of carts, 2: amount */
			$watch[] = array( sprintf( __( '%1$s abandoned carts for %2$s.', 'store-insights' ), number_format_i18n( $ab->n ), self::plain( $ab->v ) ), self::admin( 'carts' ) );
		}

		$watch = array_slice( $watch, 0, 3 );
		$range = wp_date( 'j M', $from ) . ' – ' . wp_date( 'j M', $to - 1 );
		return array(
			'range'      => $range,
			'numbers'    => $numbers,
			'watch'      => $watch,
			/* translators: 1: revenue, 2: number of orders */
			'push_title' => sprintf( __( '📊 Your week: %1$s · %2$s orders', 'store-insights' ), self::plain( $ct['revenue'] ), number_format_i18n( $ct['orders'] ) ),
			'push_body'  => $watch ? $watch[0][0] : __( 'Nothing needs your attention. Have a good week!', 'store-insights' ),
		);
	}

	public static function email( $d, $to ) {
		if ( ! $to ) {
			return false;
		}
		$cells = '';
		foreach ( $d['numbers'] as $n ) {
			$chg    = null === $n[2] ? '' : '<br><span style="font-size:13px;color:' . ( $n[2] >= 0 ? '#1a7f37' : '#cf222e' ) . ';">' . ( $n[2] >= 0 ? '▲ ' : '▼ ' ) . esc_html( number_format_i18n( abs( $n[2] ) ) ) . '%</span>';
			$cells .= '<td style="padding:12px;text-align:center;border:1px solid #eeeeee;width:33%;"><span style="font-size:12px;color:#666666;">' . esc_html( $n[0] ) . '</span><br><strong style="font-size:20px;">' . esc_html( $n[1] ) . '</strong>' . $chg . '</td>';
		}
		$body  = '<p style="color:#666666;">' . esc_html( $d['range'] ) . ' · ' . esc_html__( 'compared with the week before', 'store-insights' ) . '</p>';
		$body .= '<table cellspacing="0" cellpadding="0" style="width:100%;border-collapse:collapse;margin:12px 0 20px;"><tr>' . $cells . '</tr></table>';
		$body .= '<h2>' . esc_html__( 'Worth your attention', 'store-insights' ) . '</h2>';
		if ( $d['watch'] ) {
			$body .= '<ol>';
			foreach ( $d['watch'] as $w ) {
				$body .= '<li style="margin-bottom:10px;">' . esc_html( $w[0] ) . ' <a href="' . esc_url( $w[1] ) . '">' . esc_html__( 'Open', 'store-insights' ) . ' →</a></li>';
			}
			$body .= '</ol>';
		} else {
			$body .= '<p>' . esc_html__( 'Nothing needs your attention. Have a good week!', 'store-insights' ) . '</p>';
		}
		$body .= '<p style="font-size:12px;color:#888888;margin-top:28px;">' . esc_html__( 'IZOT Insights sends this report once a week. Change or stop it in IZOT Insights → Settings → Weekly report.', 'store-insights' ) . '</p>';
		/* translators: %s: date range */
		$subject = sprintf( __( 'Your week in the shop: %s', 'store-insights' ), $d['range'] );
		return SI_Recovery::mail( $to, $subject, __( 'Weekly report', 'store-insights' ), $body );
	}

	/** “Send now” in the settings: to the current user’s email and phone. */
	public static function test() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'store-insights' ) );
		}
		check_admin_referer( 'si_digest_test' );
		$d    = self::build();
		$sent = self::email( $d, wp_get_current_user()->user_email );
		SI_Push::notify_user( get_current_user_id(), $d['push_title'], $d['push_body'], SI_App::url( '#/' ) );
		wp_safe_redirect( admin_url( 'admin.php?page=store-insights&tab=settings&section=digest&test=' . ( $sent ? 1 : 0 ) ) );
		exit;
	}
}
