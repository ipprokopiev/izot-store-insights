<?php
defined( 'ABSPATH' ) || exit;

/**
 * IZOT Insights admin – Country filter, URLs, periods and the toolbar.
 * Part of class SI_Admin (used as a trait).
 */
trait SI_Admin_Filters {

	private static $cc        = null;  // избрани държави ('--' = неизвестна)

	private static $no_filter = false; // временно изключване (профил на посетител, списъка с държави за филтъра)


	private static function clean_cc_list( $list ) {
		$out = array();
		foreach ( (array) $list as $c ) {
			$c = strtoupper( trim( sanitize_text_field( (string) $c ) ) );
			if ( '--' === $c || preg_match( '/^[A-Z]{2}$/', $c ) ) {
				$out[] = $c;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Избраните държави. Изборът се запомня за всеки администратор (user meta):
	 * ?cc=BG,GR или cc[]=BG задава и запомня нов избор, ?cc=all го изчиства; без cc в адреса се ползва запомненият.
	 */
	private static function cc_codes() {
		if ( null === self::$cc ) {
			$uid = get_current_user_id();
			if ( isset( $_GET['cc'] ) ) {
				$raw      = wp_unslash( $_GET['cc'] );
				self::$cc = self::clean_cc_list( is_array( $raw ) ? $raw : explode( ',', (string) $raw ) );
				if ( $uid && self::$cc !== self::clean_cc_list( get_user_meta( $uid, self::CC_META, true ) ) ) {
					update_user_meta( $uid, self::CC_META, self::$cc );
				}
			} else {
				self::$cc = $uid ? self::clean_cc_list( get_user_meta( $uid, self::CC_META, true ) ) : array();
			}
		}
		return self::$cc;
	}

	/** Стойностите са проверени (две главни букви или „--“), затова могат да се вградят директно в SQL. */
	private static function cc_in() {
		return implode( ',', array_map( function ( $c ) {
			return "'" . ( '--' === $c ? '' : $c ) . "'";
		}, self::cc_codes() ) );
	}

	/** Условие за таблици с колона country (сесии, посетители, колички): „country IN (...) AND “. */
	private static function fc( $alias = '' ) {
		return ( self::$no_filter || ! self::cc_codes() ) ? '' : $alias . 'country IN (' . self::cc_in() . ') AND ';
	}

	/** Условие за прегледаните страници – чрез сесията, от която са. */
	private static function fp( $alias = '' ) {
		if ( self::$no_filter || ! self::cc_codes() ) {
			return '';
		}
		$t = SI_Install::tables();
		return $alias . "session_id IN (SELECT session_id FROM {$t['sessions']} WHERE country IN (" . self::cc_in() . ')) AND ';
	}

	private static function url( $args = array() ) {
		if ( ! array_key_exists( 'cc', $args ) && self::cc_codes() ) {
			$args['cc'] = implode( ',', self::cc_codes() );
		}
		if ( array_key_exists( 'cc', $args ) && '' === $args['cc'] ) {
			$args['cc'] = 'all'; // изрично „всички държави“ – изчиства запомнения избор
		}
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	/** Полунощ днес в часовата зона на сайта (Unix време). */
	private static function midnight() {
		return ( new DateTime( 'today', wp_timezone() ) )->getTimestamp();
	}

	/** Начало на периода в UTC. 0 = днес от полунощ. */
	private static function since( $days ) {
		return gmdate( 'Y-m-d H:i:s', 0 === (int) $days ? self::midnight() : time() - $days * DAY_IN_SECONDS );
	}

	private static function toolbar( $tab, $days ) {
		if ( ! in_array( $tab, array( 'overview', 'graphs', 'live', 'audience', 'pages', 'products', 'sales', 'sources', 'seo', 'ai', 'carts' ), true ) ) {
			return;
		}
		echo '<div class="si-toolbar">';
		if ( 'live' !== $tab && 'graphs' !== $tab ) {
			echo __( '<div class="si-segment" role="group" aria-label="Period">', 'store-insights' );
			$custom = 'sales' === $tab ? self::custom_range() : null;
			foreach ( array( 0 => __( 'Today', 'store-insights' ), 1 => __( '24 hours', 'store-insights' ), 7 => __( '7 days', 'store-insights' ), 30 => __( '30 days', 'store-insights' ), 90 => __( '90 days', 'store-insights' ), 365 => __( 'year', 'store-insights' ) ) as $d => $label ) {
				$args = array( 'tab' => $tab, 'days' => $d );
				if ( 'carts' === $tab && isset( $_GET['status'] ) ) {
					$args['status'] = sanitize_key( $_GET['status'] );
				}
				$on = ! $custom && $d === $days;
				printf(
					'<a href="%s" class="%s"%s>%s</a>',
					esc_url( self::url( $args ) ),
					$on ? 'is-current' : '',
					$on ? ' aria-current="true"' : '',
					esc_html( $label )
				);
			}
			echo '</div>';
			if ( 'sales' === $tab ) {
				$f = $custom ? $custom['from_ymd'] : wp_date( 'Y-m-d', strtotime( self::since( $days ) . ' UTC' ) );
				$t = $custom ? $custom['to_ymd'] : wp_date( 'Y-m-d' );
				echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="si-range' . ( $custom ? ' is-active' : '' ) . '">';
				echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><input type="hidden" name="tab" value="sales">';
				foreach ( array( 'sort', 'by' ) as $keep ) {
					if ( isset( $_GET[ $keep ] ) ) {
						echo '<input type="hidden" name="' . esc_attr( $keep ) . '" value="' . esc_attr( sanitize_key( $_GET[ $keep ] ) ) . '">';
					}
				}
				printf(
					__( '<label><span class="screen-reader-text">From</span><input type="date" name="from" value="%s" max="%s" required></label><span aria-hidden="true">–</span><label><span class="screen-reader-text">To</span><input type="date" name="to" value="%s" max="%s" required></label><button type="submit" class="button">Show</button>', 'store-insights' ),
					esc_attr( $f ),
					esc_attr( wp_date( 'Y-m-d' ) ),
					esc_attr( $t ),
					esc_attr( wp_date( 'Y-m-d' ) )
				);
				echo '</form>';
			}
		}
		self::country_filter( $tab, $days );
		echo '</div>';
	}

	private static function country_filter( $tab, $days ) {
		global $wpdb;
		$t     = SI_Install::tables();
		$codes = self::cc_codes();

		// Държавите с посещения през последната година (без текущия филтър).
		$rows = get_transient( 'si_countries_365' );
		if ( ! is_array( $rows ) ) {
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT country, COUNT(DISTINCT visitor_id) v FROM {$t['sessions']} AS x WHERE x.started_at >= %s GROUP BY country ORDER BY v DESC LIMIT 250",
				self::since( 365 )
			) );
			if ( is_array( $rows ) && ! $wpdb->last_error ) {
				set_transient( 'si_countries_365', $rows, 15 * MINUTE_IN_SECONDS );
			}
		}
		$options = array();
		foreach ( $rows as $r ) {
			$options[ '' === $r->country ? '--' : $r->country ] = (int) $r->v;
		}
		foreach ( $codes as $c ) {
			if ( ! isset( $options[ $c ] ) ) {
				$options[ $c ] = 0;
			}
		}

		$name = function ( $c ) {
			return '--' === $c ? _x( 'Unknown', 'country', 'store-insights' ) : SI_Geo::country_name( $c );
		};
		if ( ! $codes ) {
			$label = __( '<span class="si-cc-globe" aria-hidden="true">&#127757;</span> All countries', 'store-insights' );
		} else {
			$first = $codes[0];
			$label = ( '--' === $first ? '' : '<span class="si-flag">' . SI_Geo::flag( $first ) . '</span> ' ) . esc_html( $name( $first ) )
				. ( count( $codes ) > 1 ? ' <span class="si-cc-more">+' . ( count( $codes ) - 1 ) . '</span>' : '' );
		}

		echo '<details class="si-cc' . ( $codes ? ' is-active' : '' ) . '"><summary class="si-cc-btn">' . $label . ' <span class="si-cc-caret" aria-hidden="true">&#9662;</span></summary>'; // phpcs:ignore
		echo '<div class="si-cc-pop"><form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><input type="hidden" name="tab" value="' . esc_attr( $tab ) . '"><input type="hidden" name="days" value="' . (int) $days . '">';
		if ( 'carts' === $tab && isset( $_GET['status'] ) ) {
			echo '<input type="hidden" name="status" value="' . esc_attr( sanitize_key( $_GET['status'] ) ) . '">';
		}
		echo '<input type="hidden" name="cc[]" value="all">';
		echo __( '<input type="search" class="si-cc-search" placeholder="Search country…" aria-label="Search country">', 'store-insights' );
		echo '<div class="si-cc-list">';
		if ( ! $options ) {
			echo __( '<p class="si-muted">No country data yet.</p>', 'store-insights' );
		}
		foreach ( $options as $c => $v ) {
			printf(
				'<label data-name="%s"><input type="checkbox" name="cc[]" value="%s"%s> <span class="si-flag">%s</span> <span class="si-cc-name">%s</span> <span class="si-cc-num">%s</span></label>',
				esc_attr( mb_strtolower( $name( $c ) . ' ' . $c ) ),
				esc_attr( $c ),
				checked( in_array( $c, $codes, true ), true, false ),
				'--' === $c ? '&#10067;' : SI_Geo::flag( $c ), // phpcs:ignore
				esc_html( $name( $c ) ),
				$v ? esc_html( self::n( $v ) ) : ''
			);
		}
		echo __( '</div><p class="si-muted si-cc-hint">Your choice is remembered until you change it.</p><div class="si-cc-foot">', 'store-insights' );
		printf( __( '<a href="%s" class="button">All</a>', 'store-insights' ), esc_url( self::url( array( 'tab' => $tab, 'days' => $days, 'cc' => '' ) ) ) );
		echo __( '<button type="submit" class="button button-primary">Apply</button></div></form></div></details>', 'store-insights' );

		if ( $codes ) {
			// The flag on the button says which countries are shown; a small × removes the filter.
			printf(
				'<a href="%s" class="si-cc-x" title="%s" aria-label="%s">&times;</a>',
				esc_url( self::url( array( 'tab' => $tab, 'days' => $days, 'cc' => '' ) ) ),
				esc_attr( implode( ', ', array_map( $name, $codes ) ) . ' – ' . __( 'show all countries', 'store-insights' ) ),
				esc_attr__( 'Show all countries', 'store-insights' )
			);
		}
	}
}
