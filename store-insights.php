<?php
/**
 * Plugin Name:          IZOT Insights – посетители и изоставени колички
 * Description:          Брой посетители, посещавани страници, източници на трафик, съдържание на количките, изоставени колички и автоматична имейл последователност за връщане на клиентите.
 * Version:              3.6.1
 * Requires at least:    6.0
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * WC requires at least: 7.0
 * Author:               IZOT
 * License:              GPL-2.0-or-later
 * Text Domain:          store-insights
 * Domain Path:          /languages
 */

defined( 'ABSPATH' ) || exit;

define( 'SI_VERSION', '3.6.1' );
define( 'SI_FILE', __FILE__ );
define( 'SI_DIR', plugin_dir_path( __FILE__ ) );
define( 'SI_URL', plugin_dir_url( __FILE__ ) );

// Product transfer (from the separate plugin “IZOT Product Transfer” 1.6.0). While that plugin is still active,
// it keeps working on its own and Insights does not load a second copy (same class names).
define( 'SI_TRANSFER', ! class_exists( 'IZOT_PT_Admin' ) );
if ( SI_TRANSFER ) {
	if ( ! defined( 'IZOT_PT_VERSION' ) ) {
		define( 'IZOT_PT_VERSION', '1.6.0' ); // the file format version written into exported files
	}
}

// Reports, admin screens and tools are also used from REST, cron and MCP.
// Load only known classes, on first use, regardless of request type.
spl_autoload_register( static function ( $class ) {
	static $files = array(
		'izot_pt_admin' => 'transfer/class-izot-pt-admin.php',
		'izot_pt_attributes' => 'transfer/class-izot-pt-attributes.php',
		'izot_pt_exporter' => 'transfer/class-izot-pt-exporter.php',
		'izot_pt_importer' => 'transfer/class-izot-pt-importer.php',
		'izot_pt_values' => 'transfer/class-izot-pt-values.php',
		'si_admin' => 'class-si-admin.php',
		'si_analyzer' => 'class-si-analyzer.php',
		'si_app' => 'class-si-app.php',
		'si_mcp' => 'class-si-mcp.php',
		'si_app_api' => 'class-si-app-api.php',
		'si_app_reports' => 'class-si-app-reports.php',
		'si_changelog' => 'class-si-changelog.php',
		'si_customers' => 'class-si-customers.php',
		'si_geo' => 'class-si-geo.php',
		'si_graphs' => 'class-si-graphs.php',
		'si_linked' => 'class-si-linked.php',
		'si_sales' => 'class-si-sales.php',
		'si_seo' => 'class-si-seo.php',
		'si_seo_page' => 'class-si-seo-page.php',
	);
	$key = strtolower( $class );
	if ( isset( $files[ $key ] ) && ( SI_TRANSFER || 0 !== strpos( $key, 'izot_pt_' ) ) ) {
		require_once SI_DIR . 'includes/' . $files[ $key ];
	}
} );

require_once SI_DIR . 'includes/class-si-settings.php';
require_once SI_DIR . 'includes/class-si-cache.php';
require_once SI_DIR . 'includes/class-si-install.php';
require_once SI_DIR . 'includes/class-si-tracker.php';
require_once SI_DIR . 'includes/class-si-cart.php';
require_once SI_DIR . 'includes/class-si-recovery.php';
require_once SI_DIR . 'includes/class-si-gsc.php';
require_once SI_DIR . 'includes/class-si-block.php';
require_once SI_DIR . 'includes/class-si-bots.php';
require_once SI_DIR . 'includes/class-si-guard.php';
require_once SI_DIR . 'includes/class-si-limiter.php';
require_once SI_DIR . 'includes/class-si-cf.php';
require_once SI_DIR . 'includes/class-si-upsell.php';

require_once SI_DIR . 'includes/class-si-profit.php';
require_once SI_DIR . 'includes/class-si-reviews.php';
require_once SI_DIR . 'includes/class-si-digest.php';
require_once SI_DIR . 'includes/class-si-stock-alerts.php';
require_once SI_DIR . 'includes/class-si-feeds.php';
require_once SI_DIR . 'includes/class-si-ai.php';
require_once SI_DIR . 'includes/class-si-faq.php';
require_once SI_DIR . 'includes/class-si-push.php';
require_once SI_DIR . 'includes/class-si-events.php';
require_once SI_DIR . 'includes/class-si-ai-changes.php';
require_once SI_DIR . 'includes/izot-updater.php';

/** Откъде се проверява за нова версия: константата IZOT_INSIGHTS_UPDATE_URL в wp-config.php или настройката. */
function si_update_url() {
	if ( defined( 'IZOT_INSIGHTS_UPDATE_URL' ) ) {
		return (string) IZOT_INSIGHTS_UPDATE_URL;
	}
	$url = (string) SI_Settings::get( 'update_url' );
	return 0 === strpos( $url, 'https://' ) ? $url : '';
}
/** Token for a private GitHub repository: the constant IZOT_INSIGHTS_GITHUB_TOKEN in wp-config.php or the setting. */
function si_update_token() {
	if ( defined( 'IZOT_INSIGHTS_GITHUB_TOKEN' ) ) {
		return (string) IZOT_INSIGHTS_GITHUB_TOKEN;
	}
	return (string) SI_Settings::get( 'update_token' );
}
$GLOBALS['si_updater'] = new IZOT_Plugin_Updater_V2( __FILE__, SI_VERSION, si_update_url(), 'IZOT Insights', si_update_token() );

register_activation_hook( __FILE__, array( 'SI_Install', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'SI_Install', 'deactivate' ) );

// Съвместимост с HPOS и блоковите кошница/каса.
add_action( 'before_woocommerce_init', function () {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
	}
} );

/**
 * Публични функции за другите приложения на IZOT (напр. IZOT Склад).
 * Проверявайте с function_exists() преди да ги ползвате.
 */
if ( ! function_exists( 'izot_insights_sales_velocity' ) ) {
	/** Средно продадени бройки на ден за продукт/вариация за последните $days дни. */
	function izot_insights_sales_velocity( $product_id, $days = 30 ) {
		$map = SI_Sales::velocity_map( $days );
		return isset( $map[ (int) $product_id ] ) ? $map[ (int) $product_id ] : 0.0;
	}
}
if ( ! function_exists( 'izot_insights_days_left' ) ) {
	/** След колко дни ще свърши наличността при сегашните продажби (null = не се продава или наличността не се следи). */
	function izot_insights_days_left( $product_id, $days = 30 ) {
		$per_day = izot_insights_sales_velocity( $product_id, $days );
		$stock   = SI_Sales::stock_of( wc_get_product( $product_id ) );
		if ( $per_day <= 0 || null === $stock ) {
			return null;
		}
		return $stock > 0 ? $stock / $per_day : 0.0;
	}
}

// Преводи: languages/store-insights-{език}.mo (напр. en_US). Без превод интерфейсът е на български.
add_action( 'init', function () {
	load_plugin_textdomain( 'store-insights', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
	if ( SI_TRANSFER ) {
		load_plugin_textdomain( 'izot-product-transfer', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
	}
}, 1 );

add_action( 'plugins_loaded', function () {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', function () {
			echo __( '<div class="notice notice-error"><p><strong>IZOT Insights</strong> requires an active WooCommerce.</p></div>', 'store-insights' );
		} );
		return;
	}

	SI_Install::maybe_upgrade();
	SI_Cache::init();
	// SI_Recovery::run already checks orders by cursor every 15 minutes.
	// Never scan the backlog in a visitor's admin-ajax or dashboard request.
	SI_Bots::init();
	SI_Block::init();
	SI_Guard::init();
	// The request limit and Cloudflare used to be a separate plugin. While it is still active, it keeps working and we do not start a second copy.
	if ( class_exists( 'IZIC' ) ) {
		add_action( 'admin_notices', function () {
			if ( current_user_can( 'activate_plugins' ) ) {
				echo '<div class="notice notice-warning"><p>' . esc_html__( 'IZOT Insights now includes the bot protection with Cloudflare (Settings → Bot protection). Deactivate and delete the separate plugin “IZOT Insights – Bot protection (Cloudflare)” – the settings, the token and the blocked addresses are kept.', 'store-insights' ) . '</p></div>';
			}
		} );
	} else {
		SI_CF::init();
	}
	SI_Tracker::init();
	SI_Cart::init();
	SI_Stock_Alerts::init();
	// The filament offer used to be a separate plugin – while it is still active it keeps working and we do not start a second copy.
	if ( class_exists( 'FU_Frontend' ) ) {
		add_action( 'admin_notices', function () {
			if ( current_user_can( 'activate_plugins' ) ) {
				echo '<div class="notice notice-warning"><p>' . esc_html__( 'IZOT Insights now includes the filament offer at checkout (Settings → Filament offer). Deactivate and delete the separate plugin “Филаменти – предложение при поръчка” – the settings are kept.', 'store-insights' ) . '</p></div>';
			}
		} );
	} else {
		SI_Upsell::init();
	}
	SI_Feeds::init();
	SI_AI::init();
	SI_FAQ::init();
	// Let WordPress autoload REST callbacks. Other pages need only a route check.
	add_action( 'rest_api_init', array( 'SI_App', 'rest' ) );
	add_action( 'init', static function () {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '';
		if ( false !== strpos( $uri, '/izot-app' ) ) {
			SI_App::route();
		}
		if ( false !== strpos( $uri, '/izot-mcp/' ) ) {
			SI_MCP::route();
		}
	}, 99 );
	SI_Push::init();
	SI_Events::init();
	add_action( 'si_ai_change_proposed', array( 'SI_MCP', 'count_proposal' ) );
	add_action( 'shutdown', static function () {
		if ( class_exists( 'SI_MCP', false ) ) {
			SI_MCP::notify_owner();
		}
	} );
	SI_AI_Changes::init();
	SI_Recovery::init();
	SI_Profit::init();
	SI_Reviews::init();
	SI_Digest::init();
	SI_GSC::init();

	if ( is_admin() ) {
		require_once SI_DIR . 'includes/class-si-admin-hooks.php';
		SI_Admin_Hooks::init();
		if ( SI_TRANSFER ) {
			IZOT_PT_Admin::init();
		} else {
			add_action( 'admin_notices', function () {
				if ( current_user_can( 'activate_plugins' ) ) {
					echo '<div class="notice notice-warning"><p>' . esc_html__( 'IZOT Insights now includes the product transfer (the “Transfer” tab). Deactivate and delete the separate plugin “IZOT Product Transfer”.', 'store-insights' ) . '</p></div>';
				}
			} );
		}
	}
} );
