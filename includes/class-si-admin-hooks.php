<?php
defined( 'ABSPATH' ) || exit;

// Register callbacks without compiling every screen for admin-ajax.php.
final class SI_Admin_Hooks {
	public static function init() {
		add_action( 'admin_menu', array( SI_Admin::class, 'menu' ) );
		add_filter( 'custom_menu_order', '__return_true' );
		add_filter( 'menu_order', array( SI_Admin::class, 'menu_order' ), 99 );
		add_action( 'admin_footer', array( SI_Admin::class, 'menu_font_script' ) );
		add_action( 'admin_head', array( SI_Admin::class, 'menu_style' ) );
		add_action( 'admin_enqueue_scripts', array( SI_Admin::class, 'assets' ) );
		add_action( 'admin_post_si_save_settings', array( SI_Admin::class, 'save_settings' ) );
		add_action( 'admin_post_si_test_email', array( SI_Admin::class, 'test_email' ) );
		add_action( 'wp_ajax_si_preview', array( SI_Admin::class, 'preview' ) );
		add_action( 'admin_post_si_gsc_sync', array( SI_Admin::class, 'gsc_sync' ) );
		add_action( 'admin_post_si_save_block', array( SI_Admin::class, 'save_block' ) );
		add_action( 'admin_post_si_block_action', array( SI_Admin::class, 'block_action' ) );
		add_action( 'admin_post_si_bots_refresh', array( SI_Admin::class, 'bots_refresh' ) );
		add_action( 'admin_post_si_save_journey', array( SI_Admin::class, 'save_journey' ) );
		add_action( 'admin_post_si_dismiss', array( SI_Admin::class, 'dismiss' ) );
		add_action( 'admin_post_si_seo_draft', array( SI_Admin::class, 'seo_draft' ) );
		add_action( 'admin_post_si_clean_junk', array( SI_Admin::class, 'clean_junk' ) );
		add_action( 'admin_post_si_save_ai', array( SI_Admin::class, 'save_ai' ) );
		add_action( 'admin_post_si_alert_delete', array( SI_Admin::class, 'alert_delete' ) );
		add_action( 'admin_post_si_faq_batch', array( SI_Admin::class, 'faq_batch' ) );
		add_action( 'admin_post_si_faq_batch_upload', array( SI_Admin::class, 'faq_batch_upload' ) );
		add_action( 'admin_post_si_seo_brief', array( SI_Admin::class, 'seo_brief' ) );
		add_action( 'admin_post_si_seo_brief_upload', array( SI_Admin::class, 'seo_brief_upload' ) );
		add_action( 'admin_post_si_linked_batch', array( SI_Admin::class, 'linked_batch' ) );
		add_action( 'admin_post_si_linked_upload', array( SI_Admin::class, 'linked_upload' ) );
		add_action( 'admin_post_si_linked_apply', array( SI_Admin::class, 'linked_apply' ) );
		add_action( 'admin_post_si_linked_cancel', array( SI_Admin::class, 'linked_cancel' ) );
		add_action( 'wp_ajax_si_pair_new', array( SI_Admin::class, 'pair_ajax_new' ) );
		add_action( 'wp_ajax_si_pair_status', array( SI_Admin::class, 'pair_ajax_status' ) );
		add_action( 'admin_post_si_pair_revoke', array( SI_Admin::class, 'pair_revoke' ) );
		add_action( 'admin_post_si_mcp_create', array( SI_Admin::class, 'mcp_create' ) );
		add_action( 'admin_post_si_mcp_revoke', array( SI_Admin::class, 'mcp_revoke' ) );
		add_action( 'admin_post_si_cache_flush', array( SI_Admin::class, 'cache_flush' ) );
		add_action( 'admin_post_si_perf_reset', array( SI_Admin::class, 'perf_reset' ) );
		add_action( 'admin_post_si_ai_decide', array( SI_Admin::class, 'ai_decide' ) );
		add_action( 'admin_post_si_sales_exclude', array( SI_Admin::class, 'sales_exclude' ) );
		add_action( 'admin_post_si_sales_settings', array( SI_Admin::class, 'sales_settings' ) );
		add_action( 'admin_post_si_cost_rules', array( SI_Admin::class, 'cost_rules' ) );
		add_action( 'admin_post_si_stock_settings', array( SI_Admin::class, 'stock_settings' ) );
		add_action( 'admin_post_si_check_updates', array( SI_Admin::class, 'check_updates' ) );
		add_action( 'wp_dashboard_setup', array( SI_Admin::class, 'dashboard_setup' ) );
	}
}
