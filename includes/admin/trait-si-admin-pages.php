<?php
defined( 'ABSPATH' ) || exit;

/**
 * IZOT Insights admin – “Pages” tab.
 * Part of class SI_Admin (used as a trait).
 */
trait SI_Admin_Pages {

	private static function top_pages_rows( $since, $limit, $offset = 0, $with_today = false ) {
		global $wpdb;
		$t    = SI_Install::tables();
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT path, MAX(title) title, COUNT(*) views, COUNT(DISTINCT visitor_id) uniq
			 FROM {$t['pageviews']} WHERE " . self::fp() . "created_at >= %s
			 GROUP BY path ORDER BY views DESC LIMIT %d OFFSET %d",
			$since,
			$limit,
			$offset
		) );
		$today = array();
		if ( $with_today && $rows ) {
			$paths = wp_list_pluck( $rows, 'path' );
			$ph    = implode( ',', array_fill( 0, count( $paths ), '%s' ) );
			$today = $wpdb->get_results( $wpdb->prepare(
				"SELECT path, COUNT(*) c FROM {$t['pageviews']} WHERE " . self::fp() . "created_at >= %s AND path IN ($ph) GROUP BY path",
				array_merge( array( self::since( 0 ) ), $paths )
			), OBJECT_K );
		}
		$out = array();
		foreach ( $rows as $r ) {
			$row = array(
				'<a href="' . esc_url( home_url( $r->path ) ) . '" target="_blank" rel="noopener">' . esc_html( $r->title ? $r->title : $r->path ) . '</a><br><span class="si-path">' . esc_html( $r->path ) . '</span>',
				self::n( $r->views ),
				self::n( $r->uniq ),
			);
			if ( $with_today ) {
				$n     = isset( $today[ $r->path ] ) ? (int) $today[ $r->path ]->c : 0;
				$row[] = $n ? '<span class="si-today">' . esc_html( self::n( $n ) ) . '</span>' : '<span class="si-muted">0</span>';
			}
			$out[] = $row;
		}
		return $out;
	}

	private static function tab_pages( $days ) {
		global $wpdb;
		$t     = SI_Install::tables();
		$since = self::since( $days );

		$per   = self::per_page( 30 );
		$paged = self::paged();
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT path) FROM {$t['pageviews']} WHERE " . self::fp() . "created_at >= %s", $since ) );
		echo __( '<h2>Visited pages</h2>', 'store-insights' );
		$with_today = 0 !== (int) $days; // при „Днес“ колоната би повторила същото
		$head       = array( __( 'Page', 'store-insights' ), __( 'Views', 'store-insights' ), __( 'Unique visitors', 'store-insights' ) );
		if ( $with_today ) {
			$head[] = __( 'Today', 'store-insights' );
		}
		self::table( $head, self::top_pages_rows( $since, $per, ( $paged - 1 ) * $per, $with_today ) );
		self::pager( $total, $paged, $per );

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT landing_page, COUNT(*) sessions, AVG(pageviews) depth
			 FROM {$t['sessions']} WHERE " . self::fc() . "started_at >= %s
			 GROUP BY landing_page ORDER BY sessions DESC LIMIT 20",
			$since
		) );
		$out = array();
		foreach ( $rows as $r ) {
			$out[] = array(
				'<a href="' . esc_url( home_url( $r->landing_page ) ) . '" target="_blank" rel="noopener">' . esc_html( $r->landing_page ) . '</a>',
				self::n( $r->sessions ),
				number_format_i18n( (float) $r->depth, 1 ),
			);
		}
		echo __( '<h2>Landing pages</h2><p class="si-muted">The first page the visitor opened.</p>', 'store-insights' );
		self::table( array( __( 'Page', 'store-insights' ), __( 'Visits', 'store-insights' ), __( 'Average pages afterwards', 'store-insights' ) ), $out );

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT path, COUNT(*) c FROM {$t['pageviews']} WHERE " . self::fp() . "created_at >= %s AND page_type = '404' GROUP BY path ORDER BY c DESC LIMIT 20",
			$since
		) );
		$out = array();
		foreach ( $rows as $r ) {
			$out[] = array( self::page_link( $r->path ), self::n( $r->c ) );
		}
		echo __( '<h2>Missing pages (404)</h2><p class="si-muted">Addresses people land on where the page does not exist. Redirect them to the right pages.</p>', 'store-insights' );
		self::table( array( __( 'Address', 'store-insights' ), __( 'Attempts', 'store-insights' ) ), $out, __( 'No visits to missing pages.', 'store-insights' ) );
	}
}
