<?php
defined( 'ABSPATH' ) || exit;

class SI_Install {

	const DB_VERSION = '3.5.3';

	/** Options read on every request – loaded together with the other WordPress options instead of one query each. */
	const AUTOLOAD = array( 'si_settings', 'si_db_version', 'izic_settings', 'fu_settings', 'si_bot_ranges' );

	public static function tables() {
		global $wpdb;
		return array(
			'visitors'  => $wpdb->prefix . 'si_visitors',
			'sessions'  => $wpdb->prefix . 'si_sessions',
			'pageviews' => $wpdb->prefix . 'si_pageviews',
			'carts'     => $wpdb->prefix . 'si_carts',
			'keywords'  => $wpdb->prefix . 'si_keywords',
			'blocklog'  => $wpdb->prefix . 'si_blocklog',
			'botlog'    => $wpdb->prefix . 'si_botlog',
			'alerts'    => $wpdb->prefix . 'si_stock_alerts',
			'botpages'  => $wpdb->prefix . 'si_botpages',
			'push'      => $wpdb->prefix . 'si_push',
			'push_msgs' => $wpdb->prefix . 'si_push_msgs',
			'events'    => $wpdb->prefix . 'si_events',
			'ai_changes' => $wpdb->prefix . 'si_ai_changes',
		);
	}

	public static function activate() {
		self::create_tables();
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( 'si_cron' );
		wp_clear_scheduled_hook( 'izic_cron' );
		wp_clear_scheduled_hook( 'izic_sync_event' );
		if ( defined( 'SI_TRANSFER' ) && SI_TRANSFER && class_exists( 'IZOT_PT_Admin' ) ) {
			IZOT_PT_Admin::cleanup( true ); // uploaded files that were previewed but never imported
		}
	}

	/**
	 * Table changes after an update. Not in visitors' requests (adding an index to a big table takes time),
	 * only in the admin, cron or WP-CLI – and only one request at a time.
	 */
	public static function maybe_upgrade() {
		if ( get_option( 'si_db_version' ) === self::DB_VERSION ) {
			return;
		}
		if ( ! is_admin() && ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		$lock = (int) get_option( 'si_upgrading', 0 );
		if ( $lock && $lock > time() - 10 * MINUTE_IN_SECONDS ) {
			return; // another request is upgrading
		}
		if ( $lock ) {
			delete_option( 'si_upgrading' ); // a stale lock from a request that died
		}
		if ( ! add_option( 'si_upgrading', time(), '', false ) ) {
			return;
		}
		self::create_tables();
		delete_option( 'si_upgrading' );
	}

	public static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$t       = self::tables();
		$charset = $wpdb->get_charset_collate();

		dbDelta( "CREATE TABLE {$t['visitors']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  visitor_id char(32) NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  first_seen datetime NOT NULL,
  last_seen datetime NOT NULL,
  source varchar(100) NOT NULL DEFAULT '',
  medium varchar(100) NOT NULL DEFAULT '',
  campaign varchar(191) NOT NULL DEFAULT '',
  referrer varchar(500) NOT NULL DEFAULT '',
  landing_page varchar(500) NOT NULL DEFAULT '',
  device varchar(20) NOT NULL DEFAULT '',
  country char(2) NOT NULL DEFAULT '',
  city varchar(100) NOT NULL DEFAULT '',
  browser varchar(50) NOT NULL DEFAULT '',
  os varchar(50) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  UNIQUE KEY visitor_id (visitor_id),
  KEY first_seen (first_seen),
  KEY last_seen (last_seen)
) $charset;" );

		dbDelta( "CREATE TABLE {$t['sessions']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  session_id char(32) NOT NULL,
  visitor_id char(32) NOT NULL,
  started_at datetime NOT NULL,
  last_activity datetime NOT NULL,
  pageviews int(10) unsigned NOT NULL DEFAULT 0,
  source varchar(100) NOT NULL DEFAULT '',
  medium varchar(100) NOT NULL DEFAULT '',
  campaign varchar(191) NOT NULL DEFAULT '',
  keyword varchar(191) NOT NULL DEFAULT '',
  referrer varchar(500) NOT NULL DEFAULT '',
  landing_page varchar(500) NOT NULL DEFAULT '',
  device varchar(20) NOT NULL DEFAULT '',
  country char(2) NOT NULL DEFAULT '',
  region varchar(100) NOT NULL DEFAULT '',
  city varchar(100) NOT NULL DEFAULT '',
  browser varchar(50) NOT NULL DEFAULT '',
  os varchar(50) NOT NULL DEFAULT '',
  language varchar(20) NOT NULL DEFAULT '',
  screen varchar(20) NOT NULL DEFAULT '',
  is_returning tinyint(1) NOT NULL DEFAULT 0,
  current_path varchar(500) NOT NULL DEFAULT '',
  current_title varchar(255) NOT NULL DEFAULT '',
  ip varchar(45) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  UNIQUE KEY session_id (session_id),
  KEY country (country),
  KEY visitor_id (visitor_id),
  KEY started_at (started_at),
  KEY last_activity (last_activity)
) $charset;" );

		dbDelta( "CREATE TABLE {$t['pageviews']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  visitor_id char(32) NOT NULL,
  session_id char(32) NOT NULL,
  path varchar(500) NOT NULL DEFAULT '',
  title varchar(255) NOT NULL DEFAULT '',
  page_type varchar(20) NOT NULL DEFAULT '',
  object_id bigint(20) unsigned NOT NULL DEFAULT 0,
  search varchar(191) NOT NULL DEFAULT '',
  search_results int(11) NOT NULL DEFAULT -1,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY created_at (created_at),
  KEY type_time (page_type,created_at,object_id),
  KEY visitor_id (visitor_id),
  KEY path (path(191)),
  KEY session_id (session_id)
) $charset;" );

		dbDelta( "CREATE TABLE {$t['carts']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  visitor_id char(32) NOT NULL,
  session_id char(32) NOT NULL DEFAULT '',
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  email varchar(191) NOT NULL DEFAULT '',
  first_name varchar(100) NOT NULL DEFAULT '',
  phone varchar(40) NOT NULL DEFAULT '',
  items longtext NOT NULL,
  item_count int(10) unsigned NOT NULL DEFAULT 0,
  cart_total decimal(18,4) NOT NULL DEFAULT 0,
  currency char(3) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'active',
  token char(32) NOT NULL,
  source varchar(100) NOT NULL DEFAULT '',
  medium varchar(100) NOT NULL DEFAULT '',
  country char(2) NOT NULL DEFAULT '',
  city varchar(100) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  abandoned_at datetime DEFAULT NULL,
  clicked_at datetime DEFAULT NULL,
  emails_sent tinyint(3) unsigned NOT NULL DEFAULT 0,
  last_email_at datetime DEFAULT NULL,
  coupon_code varchar(50) NOT NULL DEFAULT '',
  unsubscribed tinyint(1) NOT NULL DEFAULT 0,
  skip_reason varchar(30) NOT NULL DEFAULT '',
  order_id bigint(20) unsigned NOT NULL DEFAULT 0,
  order_total decimal(18,4) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY token (token),
  KEY visitor_id (visitor_id),
  KEY status_updated (status,updated_at),
  KEY status_abandoned (status,abandoned_at),
  KEY order_id (order_id),
  KEY email (email),
  KEY created_at (created_at)
) $charset;" );

		// Ключови думи от Google Search Console (ден × страница × заявка).
		dbDelta( "CREATE TABLE {$t['keywords']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  day date NOT NULL,
  page varchar(500) NOT NULL DEFAULT '',
  query varchar(191) NOT NULL DEFAULT '',
  clicks int(10) unsigned NOT NULL DEFAULT 0,
  impressions int(10) unsigned NOT NULL DEFAULT 0,
  position float NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY day (day),
  KEY page (page(191)),
  KEY query (query)
) $charset;" );

		// Блокирани опити: по един ред на IP за час.
		dbDelta( "CREATE TABLE {$t['blocklog']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  hour datetime NOT NULL,
  ip varchar(45) NOT NULL DEFAULT '',
  country char(2) NOT NULL DEFAULT '',
  reason varchar(10) NOT NULL DEFAULT '',
  path varchar(255) NOT NULL DEFAULT '',
  hits int(10) unsigned NOT NULL DEFAULT 0,
  last_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY ip_hour (ip,hour),
  KEY hour (hour),
  KEY last_at (last_at)
) $charset;" );

		// Обхождане от полезни ботове: по ред на ден и източник.
		dbDelta( "CREATE TABLE {$t['botlog']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  day date NOT NULL,
  source varchar(30) NOT NULL DEFAULT '',
  hits int(10) unsigned NOT NULL DEFAULT 0,
  last_path varchar(255) NOT NULL DEFAULT '',
  last_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY day_source (day,source)
) $charset;" );

		// Back-in-stock notifications: one row per product/variation and email.
		dbDelta( "CREATE TABLE {$t['alerts']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  product_id bigint(20) unsigned NOT NULL DEFAULT 0,
  variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
  email varchar(191) NOT NULL DEFAULT '',
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  country char(2) NOT NULL DEFAULT '',
  token char(32) NOT NULL,
  status varchar(10) NOT NULL DEFAULT 'waiting',
  created_at datetime NOT NULL,
  notified_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY product_email (product_id,variation_id,email),
  UNIQUE KEY token (token),
  KEY status (status)
) $charset;" );

		// Pages read by bots (per day, bot and page; 30 days).
		dbDelta( "CREATE TABLE {$t['botpages']} (
  day date NOT NULL,
  bot varchar(30) NOT NULL DEFAULT '',
  path varchar(190) NOT NULL DEFAULT '',
  hits int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (day,bot,path)
) $charset;" );

		// Phone / computer notifications: devices and queued messages.
		dbDelta( "CREATE TABLE {$t['push']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  endpoint text NOT NULL,
  endpoint_hash char(64) NOT NULL DEFAULT '',
  token char(32) NOT NULL DEFAULT '',
  ua varchar(120) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  last_ok datetime DEFAULT NULL,
  fails tinyint(3) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY endpoint_hash (endpoint_hash),
  UNIQUE KEY token (token),
  KEY user_id (user_id)
) $charset;" );
		dbDelta( "CREATE TABLE {$t['push_msgs']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  sub_id bigint(20) unsigned NOT NULL DEFAULT 0,
  title varchar(120) NOT NULL DEFAULT '',
  body varchar(240) NOT NULL DEFAULT '',
  url varchar(250) NOT NULL DEFAULT '',
  tag varchar(60) NOT NULL DEFAULT '',
  sent tinyint(1) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY sub_id (sub_id)
) $charset;" );

		// Events: products added to the cart, error messages in the cart and at the checkout.
		dbDelta( "CREATE TABLE {$t['events']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  type varchar(10) NOT NULL DEFAULT '',
  object_id bigint(20) unsigned NOT NULL DEFAULT 0,
  variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
  qty int(10) unsigned NOT NULL DEFAULT 0,
  visitor_id varchar(64) NOT NULL DEFAULT '',
  session_id varchar(64) NOT NULL DEFAULT '',
  text varchar(255) NOT NULL DEFAULT '',
  grp char(32) NOT NULL DEFAULT '',
  path varchar(20) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY type_time (type,created_at),
  KEY created_at (created_at),
  KEY object_id (object_id),
  KEY visitor_id (visitor_id)
) $charset;" );

		// Changes proposed by an AI assistant (MCP connection) – applied only after approval.
		dbDelta( "CREATE TABLE {$t['ai_changes']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  kind varchar(12) NOT NULL DEFAULT '',
  object_type varchar(12) NOT NULL DEFAULT '',
  object_id bigint(20) unsigned NOT NULL DEFAULT 0,
  field varchar(20) NOT NULL DEFAULT '',
  old_value longtext NULL,
  new_value longtext NULL,
  note text NULL,
  key_id varchar(12) NOT NULL DEFAULT '',
  status varchar(10) NOT NULL DEFAULT 'pending',
  created_at datetime NOT NULL,
  decided_at datetime DEFAULT NULL,
  decided_by bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY status (status),
  KEY object (object_type,object_id)
) $charset;" );

		// pageviews: the old (page_type, object_id) index could not use the date – replaced by type_time.
		if ( $wpdb->get_var( "SHOW INDEX FROM {$t['pageviews']} WHERE Key_name = 'page_type'" ) ) { // phpcs:ignore
			$wpdb->query( "ALTER TABLE {$t['pageviews']} DROP INDEX page_type" ); // phpcs:ignore
		}
		self::autoload_fix();
		update_option( 'si_db_version', self::DB_VERSION, true );
	}

	/** Older versions saved these options with autoload off; switch them on once. */
	private static function autoload_fix() {
		if ( function_exists( 'wp_set_options_autoload' ) ) { // WordPress 6.4+
			wp_set_options_autoload( self::AUTOLOAD, true );
			return;
		}
		global $wpdb;
		foreach ( self::AUTOLOAD as $name ) {
			$wpdb->update( $wpdb->options, array( 'autoload' => 'yes' ), array( 'option_name' => $name ) );
		}
		wp_cache_delete( 'alloptions', 'options' );
	}
}
