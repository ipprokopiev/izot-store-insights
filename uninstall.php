<?php
// Изтрива всички данни на плъгина при премахване от „Разширения“.
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;
foreach ( array( 'si_visitors', 'si_sessions', 'si_pageviews', 'si_carts', 'si_keywords', 'si_blocklog', 'si_botlog', 'si_stock_alerts', 'si_botpages', 'si_push', 'si_push_msgs', 'si_events', 'si_ai_changes' ) as $table ) {
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}{$table}" ); // phpcs:ignore
}
delete_option( 'si_settings' );
delete_option( 'si_upsell_stats' );
delete_option( 'si_db_version' );
delete_option( 'si_unsubscribed' );
delete_option( 'si_gsc_key' );
delete_option( 'si_bot_ranges' );
delete_metadata( 'user', 0, 'si_cc_filter', '', true );
delete_metadata( 'user', 0, 'si_seen_version', '', true );
delete_metadata( 'user', 0, 'si_onboarding_hidden', '', true );
delete_option( 'si_test_sent' );
delete_option( 'si_sales_excluded' );
delete_option( 'si_junk_cleaned' );
delete_option( 'si_feed_key' );
delete_option( 'si_vapid_private' );
delete_option( 'si_mcp_keys' );
delete_option( 'si_cache_gen' );
delete_option( 'si_perf' );
delete_option( 'si_perf_fast' );
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_si\_c\_%' OR option_name LIKE '\_transient\_timeout\_si\_c\_%'" ); // phpcs:ignore
delete_option( 'si_vapid_public' );
delete_metadata( 'user', 0, 'si_push_prefs', '', true );
delete_metadata( 'user', 0, '_si_pair', '', true );
delete_metadata( 'user', 0, '_si_paired', '', true );
delete_transient( 'si_llms_txt' );
delete_metadata( 'post', 0, '_si_faq', '', true );
delete_metadata( 'term', 0, '_si_faq', '', true );
delete_option( 'si_feed_status_pazaruvaj' );
delete_option( 'si_feed_status_google' );
wp_clear_scheduled_hook( 'si_feeds_cron' );
delete_option( 'si_junk_auto_last' );
delete_transient( 'si_junk_carts' );
delete_transient( 'si_countries_365' );
delete_transient( 'si_countries_90' );
delete_option( 'si_order_sync_cursor' );
delete_option( 'si_orders_checked' );
delete_transient( 'izot_upd_' . md5( 'store-insights/store-insights.php|https://webgdesign.net/updates/izot-insights.json' ) );
delete_option( 'si_ipinfo_mode' );
delete_option( 'si_bot_raw' );
wp_clear_scheduled_hook( 'si_bots_cron' );
delete_option( 'si_gsc_status' );
delete_transient( 'si_gsc_token' );
wp_clear_scheduled_hook( 'si_gsc_cron' );
wp_clear_scheduled_hook( 'si_cron' );
