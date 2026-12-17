<?php
defined( 'ABSPATH' ) || exit;

/**
 * IZOT Insights admin – Shared UI pieces: cards, tables, pagination, labels.
 * Part of class SI_Admin (used as a trait).
 */
trait SI_Admin_UI {

	private static function n( $v ) {
		return number_format_i18n( (float) $v );
	}

	public static function medium_label( $m ) {
		$map = array(
			'(none)'   => __( 'direct', 'store-insights' ),
			'organic'  => __( 'search engine', 'store-insights' ),
			'cpc'      => __( 'paid ads', 'store-insights' ),
			'social'   => __( 'social network', 'store-insights' ),
			'referral' => __( 'other website', 'store-insights' ),
			'email'    => __( 'email', 'store-insights' ),
			'campaign' => __( 'campaign', 'store-insights' ),
			'ai'       => __( 'AI assistant', 'store-insights' ),
		);
		return isset( $map[ $m ] ) ? $map[ $m ] : $m;
	}

	private static function per_page( $default = 30 ) {
		$per = isset( $_GET['per'] ) ? absint( $_GET['per'] ) : $default;
		return in_array( $per, array( 10, 30, 50, 100 ), true ) ? $per : $default;
	}

	private static function paged() {
		return isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
	}

	private static function pager( $total, $paged, $per ) {
		if ( $total <= 10 ) {
			return;
		}
		$pages = max( 1, (int) ceil( $total / $per ) );
		$paged = min( $paged, $pages );
		$from  = ( $paged - 1 ) * $per + 1;
		$to    = min( $total, $paged * $per );
		$link  = function ( $p ) {
			return esc_url( add_query_arg( 'paged', $p ) );
		};

		echo __( '<nav class="si-pager" aria-label="Pages">', 'store-insights' );
		printf( __( '<span class="si-pager-info"><strong>%s–%s</strong> of %s</span>', 'store-insights' ), esc_html( self::n( $from ) ), esc_html( self::n( $to ) ), esc_html( self::n( $total ) ) );

		if ( $pages > 1 ) {
			echo '<div class="si-pager-links">';
			echo $paged > 1
				? '<a class="si-pg si-pg-step" href="' . $link( $paged - 1 ) . __( '" rel="prev">&lsaquo; <span>Previous</span></a>', 'store-insights' ) // phpcs:ignore
				: __( '<span class="si-pg si-pg-step is-disabled" aria-disabled="true">&lsaquo; <span>Previous</span></span>', 'store-insights' );

			$show = array( 1, $pages, $paged - 1, $paged, $paged + 1 );
			if ( $paged <= 4 ) {
				$show = array_merge( $show, range( 1, min( 5, $pages ) ) );
			}
			if ( $paged >= $pages - 3 ) {
				$show = array_merge( $show, range( max( 1, $pages - 4 ), $pages ) );
			}
			$show = array_unique( array_filter( $show, function ( $p ) use ( $pages ) {
				return $p >= 1 && $p <= $pages;
			} ) );
			sort( $show );
			$prev = 0;
			foreach ( $show as $p ) {
				if ( $p - $prev > 1 ) {
					echo '<span class="si-pg-gap" aria-hidden="true">&hellip;</span>';
				}
				echo $p === $paged
					? '<span class="si-pg is-current" aria-current="page">' . (int) $p . '</span>'
					: '<a class="si-pg" href="' . $link( $p ) . __( '" aria-label="Page ', 'store-insights' ) . (int) $p . '">' . (int) $p . '</a>'; // phpcs:ignore
				$prev = $p;
			}

			echo $paged < $pages
				? '<a class="si-pg si-pg-step" href="' . $link( $paged + 1 ) . __( '" rel="next"><span>Next</span> &rsaquo;</a>', 'store-insights' ) // phpcs:ignore
				: __( '<span class="si-pg si-pg-step is-disabled" aria-disabled="true"><span>Next</span> &rsaquo;</span>', 'store-insights' );
			echo '</div>';
		}

		echo __( '<label class="si-pager-per">Per page <select class="si-per-select">', 'store-insights' );
		foreach ( array( 10, 30, 50, 100 ) as $n ) {
			printf( '<option value="%s"%s>%d</option>', esc_url( add_query_arg( array( 'per' => $n, 'paged' => false ) ) ), selected( $per, $n, false ), (int) $n );
		}
		echo '</select></label></nav>';
	}

	private static function cards( $cards ) {
		echo '<div class="si-cards" style="--si-n:' . (int) count( $cards ) . '">';
		foreach ( $cards as $c ) {
			$delta = isset( $c[3] ) ? $c[3] : null;
			$badge = '';
			if ( null !== $delta ) {
				$badge = sprintf(
					__( '<span class="si-delta %s" title="compared with the previous period of the same length">%s %s%%</span>', 'store-insights' ),
					$delta >= 0 ? 'is-up' : 'is-down',
					$delta >= 0 ? '&#9650;' : '&#9660;',
					esc_html( number_format_i18n( abs( $delta ) ) )
				);
			}
			$spark = ! empty( $c[4] ) ? '<span class="si-spark" data-spark="' . esc_attr( wp_json_encode( array_values( $c[4] ) ) ) . '"></span>' : '';
			$hint = ! empty( $c[5] ) ? ' <span class="si-hint" tabindex="0" role="note" aria-label="' . esc_attr( $c[5] ) . '" data-tip="' . esc_attr( $c[5] ) . '">i</span>' : '';
			printf(
				'<div class="si-card"><span class="si-card-label">%s%s</span><span class="si-card-row"><span class="si-card-value">%s</span>%s</span>%s%s</div>',
				esc_html( $c[0] ),
				$hint, // phpcs:ignore
				wp_kses_post( $c[1] ),
				$badge, // phpcs:ignore
				! empty( $c[2] ) ? '<span class="si-card-note">' . esc_html( $c[2] ) . '</span>' : '',
				$spark // phpcs:ignore
			);
		}
		echo '</div>';
	}

	private static function delta( $current, $previous ) {
		return $previous > 0 ? (int) round( ( $current - $previous ) / $previous * 100 ) : null;
	}

	/** Клетките трябва да са вече escape-нати. */
	/**
	 * A human name for a page address: the product, category, article or page title – instead of
	 * “/produkt-kategoriya/3d-pechat/…”. Cached for a day.
	 */
	public static function page_name( $path ) {
		static $mem = null;
		static $pending = array();
		static $scheduled = false;
		$path = (string) $path;
		if ( null === $mem ) {
			$mem = (array) get_transient( 'si_page_names' );
		}
		if ( isset( $mem[ $path ] ) ) {
			return $mem[ $path ];
		}
		$clean = (string) wp_parse_url( $path, PHP_URL_PATH );
		$name  = '';
		$wc    = function_exists( 'wc_get_page_id' ) ? array( 'shop' => __( 'Shop', 'store-insights' ), 'cart' => __( 'Cart', 'store-insights' ), 'checkout' => __( 'Checkout', 'store-insights' ), 'myaccount' => __( 'My account', 'store-insights' ) ) : array();
		if ( '' === $clean || '/' === $clean ) {
			$name = false !== strpos( $path, 's=' ) ? __( 'Search', 'store-insights' ) : __( 'Home page', 'store-insights' );
		} elseif ( preg_match( '/\.(pdf|jpe?g|png|webp|docx?|xlsx?|zip)$/i', $clean ) ) {
			$name = rawurldecode( wp_basename( $clean ) );
		} else {
			foreach ( $wc as $page => $label ) {
				$pid = wc_get_page_id( $page );
				if ( $pid > 0 && untrailingslashit( (string) wp_parse_url( get_permalink( $pid ), PHP_URL_PATH ) ) === untrailingslashit( $clean ) ) {
					$name = $label;
				}
			}
			if ( '' === $name && 0 === strpos( $clean, '/checkout/order-received' ) ) {
				$name = __( 'Order received', 'store-insights' );
			}
			if ( '' === $name ) {
				$pid = url_to_postid( home_url( $clean ) );
				if ( $pid ) {
					$name = wp_strip_all_tags( get_the_title( $pid ) );
				}
			}
			if ( '' === $name ) {
				$t = SI_FAQ::target( $clean );
				if ( $t ) {
					$name = $t[2];
				}
			}
			if ( '' === $name ) {
				global $wpdb;
				$t     = SI_Install::tables();
				$title = (string) $wpdb->get_var( $wpdb->prepare( "SELECT title FROM {$t['pageviews']} WHERE path = %s AND title <> '' ORDER BY id DESC LIMIT 1", $clean ) );
				$name  = trim( preg_replace( '/\s+[–|\-]\s+' . preg_quote( get_bloginfo( 'name' ), '/' ) . '.*$/u', '', html_entity_decode( $title, ENT_QUOTES, 'UTF-8' ) ) );
			}
			if ( '' === $name ) {
				$seg  = rawurldecode( basename( untrailingslashit( $clean ) ) );
				$name = mb_strtoupper( mb_substr( $seg, 0, 1 ) ) . str_replace( '-', ' ', mb_substr( $seg, 1 ) );
			}
		}
		$mem[ $path ] = $name;
		if ( count( $mem ) > 3000 ) {
			$mem = array_slice( $mem, -2000, null, true );
		}
		// Serialize the dictionary once even when a report resolves hundreds of paths.
		$pending[ $path ] = $name;
		if ( ! $scheduled ) {
			$scheduled = true;
			$site = get_current_blog_id();
			add_action( 'shutdown', static function () use ( &$pending, $site ) {
				if ( $site !== get_current_blog_id() ) {
					return;
				}
				$names = array_replace( (array) get_transient( 'si_page_names' ), $pending );
				if ( count( $names ) > 3000 ) {
					$names = array_slice( $names, -2000, null, true );
				}
				set_transient( 'si_page_names', $names, DAY_IN_SECONDS );
			} );
		}
		return $name;
	}

	/** Page as name (link) with its address in small letters below. */
	public static function page_link( $path, $title = '' ) {
		$name = '' !== trim( (string) $title ) ? $title : self::page_name( $path );
		return '<a class="si-pl" href="' . esc_url( home_url( $path ) ) . '" target="_blank" rel="noopener" title="' . esc_attr( $path ) . '">' . esc_html( $name ) . '</a><span class="si-path si-path-sub">' . esc_html( rawurldecode( $path ) ) . '</span>';
	}

	private static function table( $head, $rows, $empty = null ) {
		if ( null === $empty ) {
			$empty = __( 'No data for the selected period.', 'store-insights' );
		}
		// Columns where every value is a number (counts, money, %) are right-aligned and kept narrow,
		// so the first column (a name) gets the room and the numbers line up.
		$num = array();
		foreach ( array_keys( $head ) as $i ) {
			$num[ $i ] = (bool) $rows;
			foreach ( $rows as $r ) {
				unset( $r['__after'] );
				$v = trim( html_entity_decode( wp_strip_all_tags( (string) ( array_values( $r )[ $i ] ?? '' ) ), ENT_QUOTES, 'UTF-8' ) );
				if ( '' !== $v && '—' !== $v && ! preg_match( '/^[≈~+\-−▲▼]?\s*[\d\s.,\x{00A0}\x{202F}]+\s*(%|€|лв\.?|\$|£|бр\.?|pcs)?\s*$/u', $v ) && ! preg_match( '/^(€|\$|£)\s*[\d\s.,]+$/u', $v ) ) {
					$num[ $i ] = false;
					break;
				}
			}
		}
		$num[0] = false;
		echo '<div class="si-table-wrap"><table class="widefat striped si-table"><thead><tr>';
		foreach ( $head as $i => $h ) {
			echo '<th' . ( $num[ $i ] ? ' class="si-num"' : '' ) . '>' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="' . count( $head ) . '" class="si-empty"><span class="dashicons dashicons-info-outline" aria-hidden="true"></span>' . esc_html( $empty ) . '</td></tr>';
		}
		foreach ( $rows as $r ) {
			$after = isset( $r['__after'] ) ? $r['__after'] : null;
			unset( $r['__after'] );
			echo '<tr>';
			foreach ( array_values( $r ) as $i => $cell ) {
				echo '<td' . ( ! empty( $num[ $i ] ) ? ' class="si-num"' : '' ) . '>' . $cell . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput
			}
			echo '</tr>';
			if ( $after ) {
				echo '<tr class="si-subrow" id="' . esc_attr( $after[0] ) . '" hidden><td colspan="' . count( $head ) . '">' . $after[1] . '</td></tr>'; // phpcs:ignore
			}
		}
		echo '</tbody></table></div>';
	}

	private static function duration( $sec ) {
		$sec = (int) round( $sec );
		if ( $sec < 60 ) {
			return $sec . __( ' sec', 'store-insights' );
		}
		$m = intdiv( $sec, 60 );
		if ( $m < 60 ) {
			return $m . __( ' min', 'store-insights' ) . ( $sec % 60 ? ' ' . ( $sec % 60 ) . __( ' sec', 'store-insights' ) : '' );
		}
		return intdiv( $m, 60 ) . __( ' h ', 'store-insights' ) . ( $m % 60 ) . __( ' min', 'store-insights' );
	}

	public static function device_label( $d ) {
		$labels = array( 'mobile' => __( 'Phone', 'store-insights' ), 'tablet' => __( 'Tablet', 'store-insights' ), 'desktop' => __( 'Computer', 'store-insights' ), 'unknown' => __( 'Unknown', 'store-insights' ) );
		return isset( $labels[ $d ] ) ? $labels[ $d ] : (string) $d;
	}

	private static function type_label( $type ) {
		$labels = array(
			'home'     => __( 'home', 'store-insights' ),
			'search'   => __( 'search', 'store-insights' ),
			'shop'     => __( 'shop', 'store-insights' ),
			'category' => __( 'category', 'store-insights' ),
			'product'  => __( 'product', 'store-insights' ),
			'cart'     => __( 'cart', 'store-insights' ),
			'checkout' => __( 'checkout', 'store-insights' ),
			'thankyou' => __( 'order', 'store-insights' ),
			'account'  => __( 'account', 'store-insights' ),
			'post'     => __( 'post', 'store-insights' ),
			'page'     => __( 'page', 'store-insights' ),
			'404'      => '404',
		);
		return isset( $labels[ $type ] ) ? $labels[ $type ] : '';
	}

	private static function gmt_ts( $mysql ) {
		return strtotime( $mysql . ' UTC' );
	}

	private static function visitor_link( $vid, $text = null ) {
		if ( null === $text ) {
			$text = __( 'account', 'store-insights' );
		}
		return '<a href="' . esc_url( self::url( array( 'tab' => 'visitor', 'vid' => $vid ) ) ) . '">' . esc_html( $text ) . '</a>';
	}

	private static function country_rows( $since, $limit, $actions = false ) {
		global $wpdb;
		$t     = SI_Install::tables();
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT visitor_id) FROM {$t['sessions']} WHERE " . self::fc() . "started_at >= %s", $since ) );
		$rows  = $wpdb->get_results( $wpdb->prepare(
			"SELECT country, COUNT(DISTINCT visitor_id) v FROM {$t['sessions']} WHERE " . self::fc() . "started_at >= %s GROUP BY country ORDER BY v DESC LIMIT %d",
			$since,
			$limit
		) );
		$money = $wpdb->get_results( $wpdb->prepare(
			"SELECT country, SUM(status IN ('converted','recovered')) orders,
			        SUM(CASE WHEN status IN ('converted','recovered') THEN order_total ELSE 0 END) revenue
			 FROM {$t['carts']} WHERE " . self::fc() . "created_at >= %s GROUP BY country",
			$since
		), OBJECT_K );
		$out = array();
		foreach ( $rows as $r ) {
			$m     = isset( $money[ $r->country ] ) ? $money[ $r->country ] : null;
			$out[] = array(
				SI_Geo::place_html( $r->country ),
				self::n( $r->v ) . ' <span class="si-muted">(' . ( $total ? round( $r->v / $total * 100 ) : 0 ) . '%)</span>',
				self::n( $m ? $m->orders : 0 ),
				wc_price( $m ? $m->revenue : 0 ),
			);
			if ( $actions ) {
				$out[ count( $out ) - 1 ][] = $r->country ? '<a class="si-row-action" href="' . esc_url( self::block_url( 'block_country', $r->country ) ) . '" onclick="return confirm(' . esc_attr( wp_json_encode( __( 'Block ', 'store-insights' ) . SI_Geo::country_name( $r->country ) . '?' ) ) . __( ')">Block</a>', 'store-insights' ) : '';
			}
		}
		return $out;
	}

	/** Кръгова диаграма: разбивка на посещенията по една колона (устройство, браузър, ОС, език). */
	private static function dimension_donut( $since, $col, $title, $label_cb = null ) {
		global $wpdb;
		if ( ! in_array( $col, array( 'device', 'browser', 'os', 'language', 'medium' ), true ) ) {
			return;
		}
		$t    = SI_Install::tables();
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT {$col} k, COUNT(*) c FROM {$t['sessions']} WHERE " . self::fc() . "started_at >= %s GROUP BY k ORDER BY c DESC",
			$since
		) );
		$items = array();
		$other = 0;
		foreach ( $rows as $i => $r ) {
			if ( $i < 5 ) {
				$label   = '' === $r->k ? __( 'Unknown', 'store-insights' ) : ( $label_cb ? call_user_func( $label_cb, $r->k ) : $r->k );
				$items[] = array( 'label' => $label, 'value' => (int) $r->c );
			} else {
				$other += (int) $r->c;
			}
		}
		if ( $other ) {
			$items[] = array( 'label' => __( 'Other', 'store-insights' ), 'value' => $other );
		}
		echo '<div class="si-panel"><h3 class="si-panel-title">' . esc_html( $title ) . '</h3>';
		echo $items
			? '<div class="si-donut" data-donut="' . esc_attr( wp_json_encode( $items ) ) . __( '" data-unit="visits"></div>', 'store-insights' )
			: __( '<p class="si-muted">No data for the period.</p>', 'store-insights' );
		echo '</div>';
	}
}
