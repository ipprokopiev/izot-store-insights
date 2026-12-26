<?php
defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/admin/trait-si-admin-menu.php';
require_once __DIR__ . '/admin/trait-si-admin-filters.php';
require_once __DIR__ . '/admin/trait-si-admin-ui.php';
require_once __DIR__ . '/admin/trait-si-admin-widget.php';
require_once __DIR__ . '/admin/trait-si-admin-overview.php';
require_once __DIR__ . '/admin/trait-si-admin-pages.php';
require_once __DIR__ . '/admin/trait-si-admin-sources.php';
require_once __DIR__ . '/admin/trait-si-admin-audience.php';
require_once __DIR__ . '/admin/trait-si-admin-products.php';
require_once __DIR__ . '/admin/trait-si-admin-visitor.php';
require_once __DIR__ . '/admin/trait-si-admin-block.php';
require_once __DIR__ . '/admin/trait-si-admin-carts.php';
require_once __DIR__ . '/admin/trait-si-admin-sales.php';
require_once __DIR__ . '/admin/trait-si-admin-settings.php';
require_once __DIR__ . '/admin/trait-si-admin-seo.php';
require_once __DIR__ . '/admin/trait-si-admin-ai.php';
require_once __DIR__ . '/admin/trait-si-admin-insights.php';
require_once __DIR__ . '/admin/trait-si-admin-shield.php';
require_once __DIR__ . '/admin/trait-si-admin-upsell.php';
require_once __DIR__ . '/admin/trait-si-admin-transfer.php';
require_once __DIR__ . '/admin/trait-si-admin-mcp.php';
require_once __DIR__ . '/admin/trait-si-admin-perf.php';

/**
 * IZOT Insights admin. The tabs and helpers live in includes/admin/trait-si-admin-*.php.
 */
class SI_Admin {

	use SI_Admin_Menu;
	use SI_Admin_Filters;
	use SI_Admin_UI;
	use SI_Admin_Widget;
	use SI_Admin_Overview;
	use SI_Admin_Pages;
	use SI_Admin_Sources;
	use SI_Admin_Audience;
	use SI_Admin_Products;
	use SI_Admin_Visitor;
	use SI_Admin_Block;
	use SI_Admin_Carts;
	use SI_Admin_Sales;
	use SI_Admin_Settings;
	use SI_Admin_Seo;
	use SI_Admin_Ai;
	use SI_Admin_Insights;
	use SI_Admin_Shield;
	use SI_Admin_Upsell;
	use SI_Admin_Transfer;
	use SI_Admin_Mcp;
	use SI_Admin_Perf;

	const SLUG = 'store-insights';


	private static function statuses() {
		return array(
		'active'    => __( 'Active', 'store-insights' ),
		'abandoned' => _x( 'Abandoned', 'cart status', 'store-insights' ),
		'recovered' => __( 'Recovered', 'store-insights' ),
		'converted' => _x( 'Ordered', 'cart status', 'store-insights' ),
		'lost'      => __( 'Lost', 'store-insights' ),
		'closed'    => __( 'Ordered separately', 'store-insights' ),
		'void'      => __( 'Deleted/cancelled order', 'store-insights' ),
		);
	}

	public static function init() {
		require_once __DIR__ . '/class-si-admin-hooks.php';
		SI_Admin_Hooks::init();
	}

	const CC_META = 'si_cc_filter';


	/** Раздели: етикет и иконка (dashicons). */
	private static function tabs() {
		return array(
			'overview' => array( __( 'Overview', 'store-insights' ), 'dashicons-chart-area' ),
			'graphs'   => array( 0 === strpos( get_user_locale(), 'bg' ) ? 'Графики' : 'Charts', 'dashicons-chart-line' ),
			'live'     => array( __( 'Live', 'store-insights' ), 'dashicons-visibility' ),
			'sales'    => array( __( 'Sales', 'store-insights' ), 'dashicons-chart-bar' ),
			'carts'    => array( __( 'Carts', 'store-insights' ), 'dashicons-cart' ),
			'products' => array( __( 'Products', 'store-insights' ), 'dashicons-products' ),
			'audience' => array( __( 'Audience', 'store-insights' ), 'dashicons-groups' ),
			'pages'    => array( __( 'Pages', 'store-insights' ), 'dashicons-media-document' ),
			'sources'  => array( __( 'Sources', 'store-insights' ), 'dashicons-share' ),
			'seo'      => array( __( 'Keywords', 'store-insights' ), 'dashicons-search' ),
			'ai'       => array( __( 'AI visibility', 'store-insights' ), 'dashicons-lightbulb' ),
			'block'    => array( __( 'Blocking', 'store-insights' ), 'dashicons-shield' ),
			'transfer' => array( __( 'Transfer', 'store-insights' ), 'dashicons-migrate' ),
			'settings' => array( __( 'Settings', 'store-insights' ), 'dashicons-admin-generic' ),
		);
	}

	private static function tab_graphs( $days ) {
		echo '<div class="si-panel"><div class="iz-graphs" id="iz-graphs"></div></div>';
	}

	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		global $wpdb;
		$t    = SI_Install::tables();
		$tabs = self::tabs();
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'overview';
		$tab  = ( isset( $tabs[ $tab ] ) || 'visitor' === $tab ) ? $tab : 'overview';
		$days = isset( $_GET['days'] ) ? absint( $_GET['days'] ) : 30;
		$days = in_array( $days, array( 0, 1, 7, 30, 90, 365 ), true ) ? $days : 30;

		// Броячи за горната лента – спазват филтъра по държави като всичко останало.
		$online    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT visitor_id) FROM {$t['sessions']} WHERE " . self::fc() . 'last_activity >= %s', gmdate( 'Y-m-d H:i:s', time() - 5 * MINUTE_IN_SECONDS ) ) );
		$abandoned = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t['carts']} WHERE " . self::fc() . "status = 'abandoned' AND abandoned_at >= %s", gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) );
		$cc_flags  = '';
		foreach ( array_slice( self::cc_codes(), 0, 2 ) as $c ) {
			$cc_flags .= '--' === $c ? '' : SI_Geo::flag( $c );
		}
		if ( 'settings' === $tab && isset( $_GET['section'] ) && 'changelog' === $_GET['section'] ) {
			update_user_meta( get_current_user_id(), 'si_seen_version', SI_VERSION );
		}
		$news      = get_user_meta( get_current_user_id(), 'si_seen_version', true ) !== SI_VERSION;

		echo '<div class="wrap si-wrap si-app">';
		// h1 остава за известията на WordPress, които се показват след него.
		echo '<header class="si-header"><h1 class="si-brand"><span class="dashicons dashicons-chart-area" aria-hidden="true"></span><span><b>IZOT</b> Insights</span><span class="si-version">v' . esc_html( SI_VERSION ) . '</span></h1>';
		echo '<div class="si-header-actions">';
		printf(
			__( '<a class="si-pill-link si-online%s" href="%s"%s><span class="si-live-dot" aria-hidden="true"></span>%s%s online</a>', 'store-insights' ),
			$online ? '' : ' is-zero',
			esc_url( self::url( array( 'tab' => 'live' ) ) ),
			self::cc_codes() ? __( ' title="Only from the selected countries"', 'store-insights' ) : '',
			$cc_flags ? '<span class="si-flag">' . $cc_flags . '</span> ' : '', // phpcs:ignore
			esc_html( self::n( $online ) )
		);
		printf(
			__( '<a class="si-pill-link%s" href="%s">%sWhat’s new</a>', 'store-insights' ),
			$news ? ' has-news' : '',
			esc_url( self::url( array( 'tab' => 'settings', 'section' => 'changelog' ) ) ),
			$news ? __( '<span class="si-news-dot" aria-label="new"></span>', 'store-insights' ) : ''
		);
		printf(
			'<a class="si-pill-link" href="%s" target="_blank" rel="noopener" title="%s"><span class="dashicons dashicons-smartphone" aria-hidden="true"></span> %s</a>',
			esc_url( SI_App::url() ),
			esc_attr__( 'Open on your phone and choose “Install app” in Chrome', 'store-insights' ),
			esc_html__( 'App', 'store-insights' )
		);
		echo '</div></header>';

		printf( '<nav class="si-nav" aria-label="%s" data-more="%s"><ul>', esc_attr__( 'IZOT Insights sections', 'store-insights' ), 0 === strpos( get_user_locale(), 'bg' ) ? 'Още' : 'More' );
		foreach ( $tabs as $key => $tb ) {
			$badge = '';
			if ( 'carts' === $key && $abandoned ) {
				$badge = __( '<span class="si-nav-badge" title="Abandoned in the last 24 hours">', 'store-insights' ) . esc_html( self::n( $abandoned ) ) . '</span>';
			} elseif ( 'live' === $key && $online ) {
				$badge = __( '<span class="si-nav-badge is-live" title="Online now">', 'store-insights' ) . esc_html( self::n( $online ) ) . '</span>';
			}
			printf(
				'<li><a href="%s" class="%s"%s><span class="dashicons %s" aria-hidden="true"></span><span class="si-nav-label">%s</span>%s</a></li>',
				esc_url( self::url( array( 'tab' => $key, 'days' => $days ) ) ),
				$key === $tab ? 'is-current' : '',
				$key === $tab ? ' aria-current="page"' : '',
				esc_attr( $tb[1] ),
				esc_html( $tb[0] ),
				$badge // phpcs:ignore
			);
		}
		echo '</ul></nav><hr class="wp-header-end">';

		if ( $news && ! ( 'settings' === $tab && isset( $_GET['section'] ) && 'changelog' === $_GET['section'] ) ) {
			$entry = SI_Changelog::entries()[ SI_VERSION ] ?? null;
			printf(
				__( '<div class="si-update-banner"><span class="dashicons dashicons-megaphone" aria-hidden="true"></span><div><strong>IZOT Insights has been updated to %s%s.</strong> <a href="%s">See what’s new</a></div><a class="si-banner-close" href="%s" aria-label="Hide">&times;</a></div>', 'store-insights' ),
				esc_html( SI_VERSION ),
				$entry ? ' – ' . esc_html( $entry['title'] ) : '',
				esc_url( self::url( array( 'tab' => 'settings', 'section' => 'changelog' ) ) ),
				esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=si_dismiss&what=news' ), 'si_dismiss' ) )
			);
		}

		echo '<div class="si-report-head"><h2>' . esc_html( $tabs[ $tab ][0] ?? __( 'Visitor', 'store-insights' ) ) . '</h2>';
		self::toolbar( $tab, $days );
		echo '</div>';

		echo '<main class="si-main">';
		if ( self::cacheable( $tab ) ) {
			$html = SI_Cache::html( self::cache_parts( $tab, $days ), SI_Cache::REPORT, function () use ( $tab, $days ) {
				call_user_func( array( __CLASS__, 'tab_' . $tab ), $days );
			} );
			self::cache_note();
			if ( SI_Cache::$from ) { // the "online now" number must stay live inside a kept report
				$html = preg_replace( '#(<span class="si-online-now">)[^<]*(</span>)#', '${1}' . esc_html( self::n( $online ) ) . '${2}', $html );
			}
			echo $html; // phpcs:ignore -- built by the tab itself
		} else {
			call_user_func( array( __CLASS__, 'tab_' . $tab ), $days );
		}
		echo '</main></div>';
	}

	/** Report tabs are kept for 10 minutes; tabs with forms and „Live“ are always fresh. */
	private static function cacheable( $tab ) {
		if ( ! in_array( $tab, array( 'overview', 'audience', 'pages', 'products', 'sources', 'sales', 'ai' ), true ) || SI_Cache::skip_for_user() ) {
			return false;
		}
		// Pages shown right after an action carry a message in the address – show them fresh.
		foreach ( array( 'si_ai', 'si_alert_deleted', 'recheck', 'msg', 'done', 'saved', 'updated', 'notice', 'error', 'si_msg' ) as $k ) {
			if ( isset( $_GET[ $k ] ) ) { // phpcs:ignore
				return false;
			}
		}
		return (bool) apply_filters( 'si_cache_reports', true, $tab );
	}

	private static function cache_parts( $tab, $days ) {
		$get = wp_unslash( $_GET ); // phpcs:ignore
		unset( $get['page'], $get['fresh'], $get['tab'], $get['days'], $get['cc'] );
		ksort( $get );
		return array( 'tab:' . $tab, get_current_user_id(), $days, self::cc_codes(), $get );
	}

	/** „Data from 17:42 · Refresh“ above a cached report. */
	private static function cache_note() {
		$from = SI_Cache::$from;
		$url  = add_query_arg( 'fresh', 1, remove_query_arg( 'fresh' ) );
		if ( $from ) {
			$text = sprintf(
				/* translators: 1: time, e.g. 17:42; 2: how long ago, e.g. 3 mins */
				__( 'Data from %1$s (%2$s ago) – kept for up to 10 minutes so the shop stays fast.', 'store-insights' ),
				wp_date( 'H:i', $from ),
				human_time_diff( $from )
			);
		} else {
			$text = __( 'Data calculated just now.', 'store-insights' );
		}
		printf(
			'<p class="si-cache-note"><span class="dashicons dashicons-clock" aria-hidden="true"></span> %s %s</p>',
			esc_html( $text ),
			$from ? '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Refresh now', 'store-insights' ) . '</a>' : ''
		);
	}


	/** Скриване на известие „Какво ново“ или на картата „Първи стъпки“. */
	public static function dismiss() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( __( 'You do not have permission.', 'store-insights' ) );
		}
		check_admin_referer( 'si_dismiss' );
		$what = isset( $_GET['what'] ) ? sanitize_key( $_GET['what'] ) : '';
		if ( 'news' === $what ) {
			update_user_meta( get_current_user_id(), 'si_seen_version', SI_VERSION );
		} elseif ( 'onboarding' === $what ) {
			update_user_meta( get_current_user_id(), 'si_onboarding_hidden', 1 );
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : self::url() );
		exit;
	}
}
