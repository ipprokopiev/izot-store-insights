<?php
defined( 'ABSPATH' ) || exit;

/** Secondary panels are fetched only when opened. */
final class SI_Graphs {
	/** Chart preferences belong to the signed-in user and the current store. */
	public static function preferences() {
		$value = get_user_option( 'si_chart_preferences' );
		return is_array( $value ) ? $value : null;
	}

	public static function save_preferences( WP_REST_Request $request ) {
		$data = $request->get_json_params();
		$groups = array(
			'views' => 5, 'sales' => 3, 'summary' => 3, 'traffic' => 4,
			'audience' => 5, 'funnel' => 5, 'seo' => 2,
		);
		$invalid = new WP_Error( 'invalid_chart_settings', 'Invalid chart settings', array( 'status' => 400 ) );
		if ( ! is_array( $data ) || ! in_array( $data['style'] ?? null, array( 'auto', 'line', 'area', 'bar' ), true ) ) {
			return $invalid;
		}
		$clean = array( 'style' => $data['style'] );
		foreach ( $groups as $key => $limit ) {
			$ids = $data[ $key ] ?? null;
			if ( ! is_array( $ids ) || count( $ids ) > $limit || ( ! $ids && 'summary' !== $key ) ) {
				return $invalid;
			}
			foreach ( $ids as $id ) {
				if ( ! is_int( $id ) || $id < 0 || $id >= $limit ) {
					return $invalid;
				}
			}
			$clean[ $key ] = array_values( array_unique( $ids ) );
		}
		if ( self::preferences() !== $clean && ! update_user_option( get_current_user_id(), 'si_chart_preferences', $clean ) ) {
			return new WP_Error( 'chart_save_failed', 'Could not save chart settings', array( 'status' => 500 ) );
		}
		return rest_ensure_response( $clean );
	}

	public static function extra( $group, $start, $today ) {
		global $wpdb;
		$t = SI_Install::tables();
		$since = gmdate( 'Y-m-d H:i:s', $start->getTimestamp() );
		$filter = SI_App::cc_sql();
		if ( 'seo' === $group ) {
			// Search Console publishes daily data with a delay, for the whole site.
			$days = max( 7, 1 + $start->diff( $today )->days );
			$to = gmdate( 'Y-m-d', time() + DAY_IN_SECONDS );
			$from = gmdate( 'Y-m-d', time() - ( $days - 1 ) * DAY_IN_SECONDS );
			return SI_SEO::daily( $from, $to );
		}
		if ( 'funnel' === $group ) {
			$join = $filter ? " JOIN {$t['sessions']} s ON p.session_id = s.session_id" : '';
			$visits = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT visitor_id) FROM {$t['sessions']} WHERE started_at >= %s{$filter}", $since ) );
			$pages = $wpdb->get_row( $wpdb->prepare(
				"SELECT COUNT(DISTINCT IF(p.page_type='product',p.visitor_id,NULL)) products,
				        COUNT(DISTINCT IF(p.page_type='checkout',p.visitor_id,NULL)) checkout
				 FROM {$t['pageviews']} p{$join} WHERE p.created_at >= %s AND p.page_type IN ('product','checkout')" . SI_App::cc_sql( 's.country' ), $since
			) );
			$carts = $wpdb->get_row( $wpdb->prepare(
				"SELECT COUNT(DISTINCT visitor_id) carts, COUNT(DISTINCT IF(status IN ('converted','recovered'),visitor_id,NULL)) ordered
				 FROM {$t['carts']} WHERE created_at >= %s{$filter}", $since
			) );
			return array( 'steps' => array_map( 'intval', array( $visits, $pages->products, $carts->carts, $pages->checkout, $carts->ordered ) ) );
		}
		$out = array();
		foreach ( array( 'device', 'browser', 'os', 'language', 'medium' ) as $col ) {
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT {$col} k, COUNT(*) c FROM {$t['sessions']} WHERE started_at >= %s{$filter} GROUP BY k ORDER BY c DESC, k", $since
			) );
			$items = array();
			$other = 0;
			foreach ( $rows as $i => $r ) {
				if ( $i >= 5 ) {
					$other += (int) $r->c;
					continue;
				}
				$items[] = array( (string) $r->k, (int) $r->c );
			}
			if ( $other ) {
				$items[] = array( null, $other );
			}
			$out[ $col ] = $items;
		}
		return $out;
	}
}
