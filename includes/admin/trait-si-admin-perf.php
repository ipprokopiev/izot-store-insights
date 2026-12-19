<?php
defined( 'ABSPATH' ) || exit;

/**
 * Settings → Load: how much IZOT Insights costs the server – visit recording time, table sizes, report times and the cache.
 */
trait SI_Admin_Perf {

	private static function section_perf() {
		global $wpdb;
		$t     = SI_Install::tables();
		$stats = SI_Cache::stats();
		$s     = SI_Settings::all();

		if ( isset( $_GET['si_cache'] ) ) { // phpcs:ignore
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( 'reset' === $_GET['si_cache'] ? __( 'The measurements were reset.', 'store-insights' ) : __( 'The report cache was cleared.', 'store-insights' ) ) . '</p></div>'; // phpcs:ignore
		}

		echo '<p class="si-muted">' . esc_html__( 'How much the plugin loads your server. The numbers come from your own shop: 1 of every 20 visits is timed.', 'store-insights' ) . '</p>';

		// Visits recorded in the last 24 hours.
		$day   = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
		$views = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t['pageviews']} WHERE created_at >= %s", $day ) );

		$sess  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t['sessions']} WHERE started_at >= %s", $day ) );
		$track = $stats['track'] ?? null; // new sessions through admin-ajax.php
		$avg   = $track && $track['n'] ? $track['sum'] / $track['n'] : 0;
		$db    = isset( $stats['track_db'] ) && $stats['track_db']['n'] ? $stats['track_db']['sum'] / $stats['track_db']['n'] : 0;
		// Page views in a known session go through the light track.php; its timing is kept in one row.
		$fast  = explode( ',', (string) $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'si_perf_fast'" ) ); // phpcs:ignore
		$fn    = isset( $fast[2] ) ? (int) $fast[0] : 0;
		$favg  = $fn ? (float) $fast[1] / $fn : 0;
		$day_s = ( $sess * $avg + max( 0, $views - $sess ) * ( $fn ? $favg : $avg ) ) / 1000;

		// Table sizes.
		$names = array();
		foreach ( $t as $name ) {
			$names[] = $wpdb->prepare( '%s', $name );
		}
		$sizes = $wpdb->get_results( 'SELECT TABLE_NAME n, TABLE_ROWS r, DATA_LENGTH + INDEX_LENGTH b FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' . implode( ',', $names ) . ') ORDER BY b DESC' ); // phpcs:ignore
		$total = 0;
		foreach ( $sizes as $r ) {
			$total += (int) $r->b;
		}

		$backend = SI_Cache::backend();
		$ms      = function ( $v ) {
			return sprintf( /* translators: %s: milliseconds */ __( '%s ms', 'store-insights' ), number_format_i18n( $v ) );
		};
		self::cards( array(
			array( __( 'Page views recorded in 24 h', 'store-insights' ), esc_html( self::n( $views ) ), sprintf( /* translators: %s: number of visits */ __( 'of them %s new visits', 'store-insights' ), self::n( $sess ) ) ),
			array(
				__( 'New visit', 'store-insights' ),
				$track ? esc_html( $ms( $avg ) ) : '—',
				$track ? sprintf( /* translators: 1: database ms, 2: number of measurements */ __( 'full recording · %1$s ms database · %2$s measurements', 'store-insights' ), number_format_i18n( $db, 1 ), number_format_i18n( $track['n'] ) ) : __( 'not measured yet – wait for a few visits', 'store-insights' ),
			),
			array(
				__( 'Next page in the visit', 'store-insights' ),
				$fn ? esc_html( $ms( $favg ) ) : '—',
				$fn ? sprintf( /* translators: %s: number of measurements */ __( 'light recording (track.php) · %s measurements', 'store-insights' ), number_format_i18n( $fn ) ) : __( 'not measured yet – wait for a few visits', 'store-insights' ),
			),
			array(
				__( 'Server time per day', 'store-insights' ),
				$track ? esc_html( self::perf_duration( $day_s ) ) : '—',
				__( 'page views × time per visit', 'store-insights' ),
			),
			array( __( 'Report cache', 'store-insights' ), esc_html( $backend ? $backend : __( 'Database', 'store-insights' ) ), __( 'reports are kept for 10 minutes', 'store-insights' ) ),
			array( __( 'Size of the data', 'store-insights' ), esc_html( size_format( $total, 1 ) ), sprintf( /* translators: %d: days */ __( 'visits are kept for %d days', 'store-insights' ), (int) $s['retention_days'] ) ),
		) );

		// Verdict.
		if ( $track ) {
			if ( $avg < 150 ) {
				$cls  = 'is-good';
				$text = __( 'Light. Recording a visit is fast and does not slow the shop down.', 'store-insights' );
			} elseif ( $avg < 400 ) {
				$cls  = 'is-ok';
				$text = __( 'Normal. Most of the time is WordPress itself starting up for the request, not the plugin’s database work.', 'store-insights' );
			} else {
				$cls  = 'is-bad';
				$text = __( 'Heavy. Most of the time is WordPress and the other plugins starting up for the request. Check the server’s PHP workers and whether a plugin does slow work on every request.', 'store-insights' );
			}
			echo '<div class="si-perf-verdict ' . esc_attr( $cls ) . '"><strong>' . esc_html__( 'Verdict:', 'store-insights' ) . '</strong> ' . esc_html( $text ) . '</div>';
		}

		if ( ! $backend ) {
			echo '<div class="si-panel si-perf-tip"><p>' . wp_kses_post( __( '<strong>Tip:</strong> the site has no Redis or Memcached object cache, so the report cache lives in the database. If your hosting offers Redis, turn it on in <em>LiteSpeed Cache → Cache → Object</em> – IZOT Insights will use it on its own.', 'store-insights' ) ) . '</p></div>';
		}

		echo '<h3>' . esc_html__( 'Reports – time to calculate', 'store-insights' ) . '</h3>';
		echo '<p class="si-muted">' . esc_html__( 'Measured each time a report is calculated afresh. Within 10 minutes it is opened from the cache in a few milliseconds.', 'store-insights' ) . '</p>';
		$labels = array();
		foreach ( self::tabs() as $k => $tb ) {
			$labels[ 'calc:tab:' . $k ] = $tb[0];
		}
		$labels['calc:app_report'] = __( 'Phone app – reports', 'store-insights' );
		$rows = array();
		foreach ( $labels as $k => $label ) {
			if ( empty( $stats[ $k ]['n'] ) ) {
				continue;
			}
			$r      = $stats[ $k ];
			$rows[] = array(
				esc_html( $label ),
				esc_html( number_format_i18n( $r['sum'] / $r['n'] ) . ' ms' ),
				esc_html( number_format_i18n( $r['max'] ) . ' ms' ),
				esc_html( number_format_i18n( $r['n'] ) ),
				esc_html( sprintf( /* translators: %s: how long ago */ __( '%s ago', 'store-insights' ), human_time_diff( (int) $r['at'] ) ) ),
			);
		}
		self::table( array( __( 'Report', 'store-insights' ), __( 'Average', 'store-insights' ), __( 'Slowest', 'store-insights' ), __( 'Times', 'store-insights' ), __( 'Last', 'store-insights' ) ), $rows, __( 'No report has been calculated since the measurements started.', 'store-insights' ) );

		echo '<h3>' . esc_html__( 'Tables in the database', 'store-insights' ) . '</h3>';
		$rows = array();
		foreach ( $sizes as $r ) {
			$rows[] = array( '<code>' . esc_html( $r->n ) . '</code>', esc_html( '≈ ' . self::n( (int) $r->r ) ), esc_html( size_format( (int) $r->b, 1 ) ) );
		}
		self::table( array( __( 'Table', 'store-insights' ), __( 'Rows', 'store-insights' ), __( 'Size', 'store-insights' ) ), $rows );
		echo '<p class="si-muted">' . esc_html( sprintf(
			/* translators: %d: days */
			__( 'Visits older than %d days are deleted automatically every night in small portions (Settings → Tracking and geolocation → Keep visits for).', 'store-insights' ),
			(int) $s['retention_days']
		) ) . '</p>';

		echo '<p class="si-perf-actions">';
		foreach ( array( 'si_cache_flush' => __( 'Clear the report cache', 'store-insights' ), 'si_perf_reset' => __( 'Reset the measurements', 'store-insights' ) ) as $action => $label ) {
			printf(
				'<a class="button" href="%s">%s</a> ',
				esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . $action ), $action ) ),
				esc_html( $label )
			);
		}
		echo '</p>';
	}

	private static function perf_duration( $sec ) {
		if ( $sec < 60 ) {
			/* translators: %s: seconds */
			return sprintf( __( '%s s', 'store-insights' ), number_format_i18n( $sec ) );
		}
		/* translators: %s: minutes */
		return sprintf( __( '%s min', 'store-insights' ), number_format_i18n( $sec / 60, 1 ) );
	}

	/** „Clear the report cache“ – every si_ admin action already starts a new cache generation. */
	public static function cache_flush() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'store-insights' ) );
		}
		check_admin_referer( 'si_cache_flush' );
		SI_Cache::flush();
		wp_safe_redirect( self::url( array( 'tab' => 'settings', 'section' => 'perf', 'si_cache' => 'flushed' ) ) );
		exit;
	}

	public static function perf_reset() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'store-insights' ) );
		}
		check_admin_referer( 'si_perf_reset' );
		SI_Cache::reset_stats();
		delete_option( 'si_perf_fast' );
		wp_safe_redirect( self::url( array( 'tab' => 'settings', 'section' => 'perf', 'si_cache' => 'reset' ) ) );
		exit;
	}
}
