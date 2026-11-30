<?php
defined( 'ABSPATH' ) || exit;

/**
 * IZOT Insights admin – “Blocking” tab and good bots.
 * Part of class SI_Admin (used as a trait).
 */
trait SI_Admin_Block {

	private static function block_url( $op, $value ) {
		return wp_nonce_url( add_query_arg( array( 'action' => 'si_block_action', 'op' => $op, 'value' => rawurlencode( $value ) ), admin_url( 'admin-post.php' ) ), 'si_block_action' );
	}

	private static function reason_label( $reason, $cc = '' ) {
		switch ( $reason ) {
			case 'ip':
				return __( 'blocked IP', 'store-insights' );
			case 'country':
				return __( 'country', 'store-insights' );
			case 'unknown':
				return __( 'unknown country', 'store-insights' );
		}
		return $reason;
	}

	private static function tab_block() {
		global $wpdb;
		$t   = SI_Install::tables();
		$s   = SI_Settings::all();
		$ip  = SI_Geo::client_ip();
		$geo = SI_Geo::locate( true );

		if ( ! empty( $_GET['saved'] ) ) {
			echo __( '<div class="notice notice-success is-dismissible"><p>Blocking settings saved.</p></div>', 'store-insights' );
		}
		$invalid = get_transient( 'si_block_invalid_' . get_current_user_id() );
		if ( $invalid ) {
			delete_transient( 'si_block_invalid_' . get_current_user_id() );
			echo __( '<div class="notice notice-warning is-dismissible"><p>These lines are not valid IP addresses or ranges and were skipped: <code>', 'store-insights' ) . esc_html( implode( '</code>, <code>', $invalid ) ) . '</code></p></div>';
		}
		if ( ! empty( $_GET['done'] ) ) {
			echo __( '<div class="notice notice-success is-dismissible"><p>Done.</p></div>', 'store-insights' );
		}
		if ( ! empty( $_GET['bots'] ) ) {
			$errors = array_filter( wp_list_pluck( SI_Bots::status(), 'error' ) );
			echo $errors
				? __( '<div class="notice notice-warning is-dismissible"><p>The lists were updated, but some could not be downloaded – the previous version is used for them. See “Good bots”.</p></div>', 'store-insights' )
				: __( '<div class="notice notice-success is-dismissible"><p>The IP lists of the good bots have been updated.</p></div>', 'store-insights' );
		}
		if ( defined( 'IZOT_DISABLE_BLOCKING' ) && IZOT_DISABLE_BLOCKING ) {
			echo __( '<div class="notice notice-warning"><p>Blocking is disabled as an emergency via <code>IZOT_DISABLE_BLOCKING</code> in wp-config.php.</p></div>', 'store-insights' );
		}

		// Статистика
		$d1   = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
		$d7   = gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS );
		$stat = $wpdb->get_row( $wpdb->prepare(
			"SELECT SUM(CASE WHEN last_at >= %s THEN hits ELSE 0 END) day, SUM(hits) week, COUNT(DISTINCT ip) ips FROM {$t['blocklog']} WHERE last_at >= %s",
			$d1, $d7
		) );
		$topc = $wpdb->get_row( $wpdb->prepare(
			"SELECT country, SUM(hits) h FROM {$t['blocklog']} WHERE last_at >= %s AND country <> '' GROUP BY country ORDER BY h DESC LIMIT 1",
			$d7
		) );
		self::cards( array(
			array( _x( 'Status', 'stock state', 'store-insights' ), $s['block_enabled'] ? __( '<span class="si-on">On</span>', 'store-insights' ) : __( '<span class="si-off">Off</span>', 'store-insights' ), 'shop' === $s['block_scope'] ? __( 'applies to purchases only', 'store-insights' ) : __( 'applies to the whole site', 'store-insights' ) ),
			array( __( 'Blocked requests (24 h)', 'store-insights' ), self::n( $stat->day ) ),
			array( __( 'Blocked requests (7 days)', 'store-insights' ), self::n( $stat->week ), self::n( $stat->ips ) . __( ' different IP addresses', 'store-insights' ) ),
			array( __( 'Most blocked country', 'store-insights' ), $topc ? SI_Geo::flag( $topc->country ) . ' ' . esc_html( SI_Geo::country_name( $topc->country ) ) : '—', $topc ? self::n( $topc->h ) . __( ' requests', 'store-insights' ) : '' ),
		) );

		// Вашият достъп
		$me = SI_Block::verdict( null );
		echo __( '<div class="si-callout si-me"><p><strong>You:</strong> IP <code>', 'store-insights' ) . esc_html( $ip ? $ip : __( 'unknown', 'store-insights' ) ) . '</code> · ' . SI_Geo::place_html( $geo['country'], $geo['city'] ) . ( SI_Geo::behind_cloudflare() ? __( ' · via Cloudflare', 'store-insights' ) : '' ) . '</p>'; // phpcs:ignore
		echo '<p>' . ( $me
			? __( '⚠️ If you log out, the rules <strong>would block</strong> you too (', 'store-insights' ) . esc_html( self::reason_label( $me[0] ) ) . __( '). As a logged-in administrator you are not affected, and the login page always stays accessible. Add your IP to “Always allowed” to see the site as a customer.', 'store-insights' )
			: __( '✅ The rules do not block your address.', 'store-insights' ) ) . '</p></div>';

		$countries = WC()->countries->get_countries();
		$selected  = array_flip( $s['block_countries'] );
		uasort( $countries, function ( $a, $b ) {
			return strcoll( html_entity_decode( $a ), html_entity_decode( $b ) );
		} );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="si-block-form si-track-dirty" data-si-tab="<?php esc_attr_e( 'Rules', 'store-insights' ); ?>">
			<input type="hidden" name="action" value="si_save_block">
			<?php wp_nonce_field( 'si_save_block' ); ?>

			<div class="si-panel">
				<label class="si-switch"><input type="checkbox" name="si[block_enabled]" value="1" <?php checked( $s['block_enabled'] ); ?>> <strong><?php echo wp_kses_post( __( 'Enable blocking', 'store-insights' ) ); ?></strong></label>
				<div class="si-choice">
					<label><input type="radio" name="si[block_scope]" value="site" <?php checked( $s['block_scope'], 'site' ); ?>> <strong><?php echo wp_kses_post( __( 'The whole site', 'store-insights' ) ); ?></strong><span><?php echo wp_kses_post( __( 'Blocked visitors only see a message and cannot browse the shop.', 'store-insights' ) ); ?></span></label>
					<label><input type="radio" name="si[block_scope]" value="shop" <?php checked( $s['block_scope'], 'shop' ); ?>> <strong><?php echo wp_kses_post( __( 'Purchases only', 'store-insights' ) ); ?></strong><span><?php echo wp_kses_post( __( 'They can browse, but cannot add to cart or order. Suitable if you do not deliver to certain countries.', 'store-insights' ) ); ?></span></label>
				</div>
			</div>

			<div class="si-panel">
				<h3 class="si-panel-title"><?php echo wp_kses_post( __( 'Countries', 'store-insights' ) ); ?></h3>
				<div class="si-choice">
					<label><input type="radio" name="si[country_mode]" value="block" <?php checked( $s['country_mode'], 'block' ); ?>> <strong><?php echo wp_kses_post( __( 'Block the selected countries', 'store-insights' ) ); ?></strong></label>
					<label><input type="radio" name="si[country_mode]" value="allow" <?php checked( $s['country_mode'], 'allow' ); ?>> <strong><?php echo wp_kses_post( __( 'Allow only the selected countries', 'store-insights' ) ); ?></strong><span><?php echo wp_kses_post( __( 'All others are blocked. E.g. only Bulgaria for a shop that delivers only within the country.', 'store-insights' ) ); ?></span></label>
				</div>
				<div class="si-country-tools">
					<input type="search" class="regular-text si-country-search" placeholder="<?php echo esc_attr__( 'Search country…', 'store-insights' ); ?>" aria-label="<?php echo esc_attr__( 'Search country', 'store-insights' ); ?>">
					<label><input type="checkbox" class="si-country-only"> <?php echo wp_kses_post( __( 'Show only selected', 'store-insights' ) ); ?></label>
					<span class="si-country-count" aria-live="polite"></span>
				</div>
				<div class="si-countries">
					<?php foreach ( $countries as $code => $name ) : ?>
						<label data-name="<?php echo esc_attr( mb_strtolower( html_entity_decode( $name ) . ' ' . $code ) ); ?>"><input type="checkbox" name="si[block_countries][]" value="<?php echo esc_attr( $code ); ?>" <?php checked( isset( $selected[ $code ] ) ); ?>> <span class="si-flag"><?php echo SI_Geo::flag( $code ); // phpcs:ignore ?></span> <?php echo esc_html( html_entity_decode( $name ) ); ?></label>
					<?php endforeach; ?>
				</div>
				<p><label><input type="checkbox" name="si[block_unknown]" value="1" <?php checked( $s['block_unknown'] ); ?>> <?php echo wp_kses_post( __( 'Also block visitors whose country cannot be determined', 'store-insights' ) ); ?></label><br>
				<span class="description"><?php echo wp_kses_post( __( 'Good bots (Google, Bing etc.) are always let through – see the “Good bots” panel below.', 'store-insights' ) ); ?></span></p>
				<?php if ( 'off' === $s['geo_provider'] ) : ?>
					<p class="description"><?php echo wp_kses_post( __( 'Geolocation for statistics is off, but the country is still determined for blocking.', 'store-insights' ) ); ?></p>
				<?php endif; ?>
			</div>

			<div class="si-grid">
				<div class="si-panel">
					<h3 class="si-panel-title"><?php echo wp_kses_post( __( 'Blocked IP addresses', 'store-insights' ) ); ?></h3>
					<textarea name="si[block_ips]" rows="9" class="large-text code" placeholder="185.220.101.5&#10;45.12.0.0/16&#10;91.92.*.*&#10;10.0.0.1 - 10.0.0.50"><?php echo esc_textarea( $s['block_ips'] ); ?></textarea>
					<p class="description"><?php echo wp_kses_post( __( 'One per line: address, network (', 'store-insights' ) ); ?><code>45.12.0.0/16</code><?php echo wp_kses_post( __( '), range (', 'store-insights' ) ); ?><code>1.2.3.4 - 1.2.3.90</code><?php echo wp_kses_post( __( ') or', 'store-insights' ) ); ?> <code>91.92.*.*</code><?php echo wp_kses_post( __( '. Works with IPv6 too. After', 'store-insights' ) ); ?> <code>#</code> <?php echo wp_kses_post( __( 'you can write a note.', 'store-insights' ) ); ?></p>
				</div>
				<div class="si-panel">
					<h3 class="si-panel-title"><?php echo wp_kses_post( __( 'Always allowed IP addresses', 'store-insights' ) ); ?></h3>
					<textarea name="si[allow_ips]" rows="9" class="large-text code si-allow-ips"><?php echo esc_textarea( $s['allow_ips'] ); ?></textarea>
					<p class="description"><?php echo wp_kses_post( __( 'These addresses always pass, before all other rules – office, warehouse, courier systems.', 'store-insights' ) ); ?>
					<?php if ( $ip ) : ?><button type="button" class="button button-small si-add-my-ip" data-ip="<?php echo esc_attr( $ip ); ?>"><?php echo wp_kses_post( __( 'Add my IP', 'store-insights' ) ); ?></button><?php endif; ?></p>
				</div>
			</div>

			<?php self::bots_panel( $s ); ?>

			<div class="si-panel">
				<h3 class="si-panel-title"><?php echo wp_kses_post( __( 'What blocked visitors see', 'store-insights' ) ); ?></h3>
				<p><label><?php echo wp_kses_post( __( 'Message', 'store-insights' ) ); ?><textarea name="si[block_message]" rows="3" class="large-text"><?php echo esc_textarea( $s['block_message'] ); ?></textarea></label></p>
				<p><label><?php echo wp_kses_post( __( 'Or redirect them to another site', 'store-insights' ) ); ?><input type="url" name="si[block_redirect]" value="<?php echo esc_attr( $s['block_redirect'] ); ?>" class="large-text" placeholder="https://"></label></p>
				<p class="description"><?php echo wp_kses_post( __( 'Redirecting works only to an external address, to avoid an endless loop. If empty, we show the message with code 403.', 'store-insights' ) ); ?></p>
			</div>

			<div class="si-panel">
				<h3 class="si-panel-title"><?php echo wp_kses_post( __( 'Where the IP address comes from', 'store-insights' ) ); ?></h3>
				<select name="si[ip_source]">
					<option value="auto" <?php selected( $s['ip_source'], 'auto' ); ?>><?php echo wp_kses_post( __( 'Automatic (recommended)', 'store-insights' ) ); ?></option>
					<option value="cloudflare" <?php selected( $s['ip_source'], 'cloudflare' ); ?>><?php echo wp_kses_post( __( 'Cloudflare – always', 'store-insights' ) ); ?></option>
					<option value="xff" <?php selected( $s['ip_source'], 'xff' ); ?>><?php echo wp_kses_post( __( 'X-Forwarded-For – behind a load balancer/proxy', 'store-insights' ) ); ?></option>
					<option value="remote" <?php selected( $s['ip_source'], 'remote' ); ?>><?php echo wp_kses_post( __( 'Direct connection only (REMOTE_ADDR)', 'store-insights' ) ); ?></option>
				</select>
				<p class="description"><?php echo wp_kses_post( __( '“Automatic” trusts Cloudflare only if the request really comes from the Cloudflare network – otherwise anyone could fake their country.
				Now: REMOTE_ADDR', 'store-insights' ) ); ?> <code><?php echo esc_html( SI_Geo::remote_addr() ); ?></code><?php echo ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ? __( ', there is a Cloudflare header', 'store-insights' ) . ( SI_Geo::behind_cloudflare() ? __( ' (accepted)', 'store-insights' ) : __( ' (<strong>not accepted</strong> – if the site is behind Cloudflare and a hosting proxy, choose “Cloudflare – always”)', 'store-insights' ) ) : ''; ?><?php echo ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ? __( ', there is X-Forwarded-For', 'store-insights' ) : ''; ?>.</p>
			</div>

			<p class="description"><?php echo wp_kses_post( __( 'Emergency switch-off if something goes wrong: add', 'store-insights' ) ); ?> <code>define( 'IZOT_DISABLE_BLOCKING', true );</code> <?php echo wp_kses_post( __( 'in wp-config.php.', 'store-insights' ) ); ?></p>
			<div class="si-savebar"><span class="si-dirty-note" aria-live="polite"></span><?php submit_button( __( 'Save', 'store-insights' ), 'primary', 'submit', false ); ?></div>
		</form>

		<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="si-panel si-ip-test" id="si-ip-test" data-si-tab="<?php esc_attr_e( 'Check an IP', 'store-insights' ); ?>">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
			<input type="hidden" name="tab" value="block">
			<h3 class="si-panel-title"><?php echo wp_kses_post( __( 'Check an IP address', 'store-insights' ) ); ?></h3>
			<input type="text" name="test_ip" value="<?php echo esc_attr( isset( $_GET['test_ip'] ) ? sanitize_text_field( wp_unslash( $_GET['test_ip'] ) ) : '' ); ?>" class="regular-text" placeholder="<?php echo esc_attr__( 'e.g. 95.87.10.20', 'store-insights' ); ?>">
			<?php submit_button( __( 'Check', 'store-insights' ), 'secondary', '', false ); ?>
			<?php
			if ( ! empty( $_GET['test_ip'] ) ) {
				$tip = sanitize_text_field( wp_unslash( $_GET['test_ip'] ) );
				if ( ! SI_Geo::valid_ip( $tip ) ) {
					echo __( '<p class="si-error">This is not a valid IP address.</p>', 'store-insights' );
				} else {
					$tg = SI_Geo::locate( true, $tip );
					$tv = SI_Block::verdict( $tip );
					echo '<p>' . SI_Geo::place_html( $tg['country'], $tg['city'] ) . ' → ' . ( $tv ? __( '<strong class="si-error">blocked</strong> (', 'store-insights' ) . esc_html( self::reason_label( $tv[0] ) ) . ')' : __( '<strong class="si-ok">allowed</strong>', 'store-insights' ) ) . ( $s['block_enabled'] ? '' : __( ' <span class="si-muted">– blocking is off, this only checks the rules</span>', 'store-insights' ) ) . '</p>'; // phpcs:ignore
				}
			}
			?>
		</form>
		<?php

		// Дневник
		$per   = self::per_page( 30 );
		$paged = self::paged();
		$total = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM (SELECT 1 FROM {$t['blocklog']} WHERE last_at >= %s GROUP BY ip, country, reason) g",
			$d7
		) );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT ip, country, reason, SUM(hits) hits, MAX(last_at) last_at,
			        SUBSTRING_INDEX(GROUP_CONCAT(path ORDER BY last_at DESC SEPARATOR '\n'), '\n', 1) path
			 FROM {$t['blocklog']} WHERE last_at >= %s GROUP BY ip, country, reason ORDER BY last_at DESC LIMIT %d OFFSET %d",
			$d7,
			$per,
			( $paged - 1 ) * $per
		) );
		$block_list = $s['block_ips'];
		$out        = array();
		foreach ( $rows as $r ) {
			$actions = array( '<a href="' . esc_url( self::block_url( 'allow_ip', $r->ip ) ) . __( '">Allow</a>', 'store-insights' ) );
			if ( SI_Geo::ip_match( $r->ip, $block_list ) ) {
				$actions[] = '<a href="' . esc_url( self::block_url( 'unblock_ip', $r->ip ) ) . __( '">Remove from blocked</a>', 'store-insights' );
			} else {
				$actions[] = '<a href="' . esc_url( self::block_url( 'block_ip', $r->ip ) ) . __( '">Block IP</a>', 'store-insights' );
			}
			$out[] = array(
				esc_html( get_date_from_gmt( $r->last_at, 'd.m.Y H:i' ) ),
				'<code>' . esc_html( $r->ip ) . '</code>',
				SI_Geo::place_html( $r->country ),
				esc_html( self::reason_label( $r->reason ) ),
				'<span class="si-path">' . esc_html( $r->path ) . '</span>',
				self::n( $r->hits ),
				implode( ' · ', $actions ),
			);
		}
		echo __( '<h2>Blocked attempts (last 7 days)</h2><p class="si-muted">IP addresses are kept here for 30 days only – to protect the site.</p>', 'store-insights' );
		self::table( array( __( 'Last', 'store-insights' ), 'IP', __( 'Country', 'store-insights' ), __( 'Reason', 'store-insights' ), __( 'Page', 'store-insights' ), __( 'Attempts', 'store-insights' ), '' ), $out, __( 'No blocked attempts.', 'store-insights' ) );
		self::pager( $total, $paged, $per );
	}

	/** Панел „Полезни ботове“: източници, състояние на списъците и колко обхождат сайта. */
	private static function bots_panel( $s ) {
		global $wpdb;
		$t       = SI_Install::tables();
		$status  = SI_Bots::status();
		$enabled = (array) $s['bot_sources'];
		$hits    = $wpdb->get_results( $wpdb->prepare(
			"SELECT source, SUM(hits) h, MAX(last_at) last FROM {$t['botlog']} WHERE day >= %s GROUP BY source",
			gmdate( 'Y-m-d', time() - 7 * DAY_IN_SECONDS )
		), OBJECT_K );
		$total_ranges = array_sum( wp_list_pluck( array_intersect_key( $status, array_flip( $enabled ) ), 'count' ) );
		?>
		<div class="si-panel si-bots">
			<h3 class="si-panel-title"><?php echo wp_kses_post( __( 'Good bots', 'store-insights' ) ); ?></h3>
			<p class="description"><?php echo wp_kses_post( __( 'The official IP lists published by Google, Bing, Apple, DuckDuckGo, OpenAI and Perplexity. They update automatically every day. Nobody can pretend to be Googlebot by IP address, as is possible with the User-Agent.', 'store-insights' ) ); ?></p>
			<p>
				<label><input type="checkbox" name="si[block_allow_bots]" value="1" <?php checked( $s['block_allow_bots'] ); ?>> <strong><?php echo wp_kses_post( __( 'Never block the selected bots', 'store-insights' ) ); ?></strong> <?php echo wp_kses_post( __( '– neither by country nor by IP', 'store-insights' ) ); ?></label><br>
				<label><input type="checkbox" name="si[bots_exclude_stats]" value="1" <?php checked( $s['bots_exclude_stats'] ); ?>> <strong><?php echo wp_kses_post( __( 'Do not count them in the statistics', 'store-insights' ) ); ?></strong> <?php echo wp_kses_post( __( '– their visits are not included in visitors, pages and carts', 'store-insights' ) ); ?></label>
			</p>
			<?php foreach ( SI_Bots::groups() as $group => $g ) : ?>
				<h4 class="si-bots-group"><?php echo esc_html( $g[0] ); ?> <span><?php echo esc_html( $g[1] ); ?></span></h4>
				<table class="si-bots-table">
					<?php
					foreach ( SI_Bots::sources() as $id => $src ) :
						if ( $src['group'] !== $group ) {
							continue;
						}
						$st = isset( $status[ $id ] ) ? $status[ $id ] : null;
						$h  = isset( $hits[ $id ] ) ? $hits[ $id ] : null;
						?>
						<tr>
							<td><label><input type="checkbox" name="si[bot_sources][]" value="<?php echo esc_attr( $id ); ?>" <?php checked( in_array( $id, $enabled, true ) ); ?>> <?php echo esc_html( $src['name'] ); ?></label></td>
							<td class="si-bots-state">
								<?php
								if ( ! in_array( $id, $enabled, true ) ) {
									echo __( '<span class="si-muted">off</span>', 'store-insights' );
								} elseif ( ! $st ) {
									echo __( '<span class="si-muted">will download within a minute</span>', 'store-insights' );
								} else {
									echo esc_html( self::n( $st['count'] ) ) . __( ' ranges', 'store-insights' );
									if ( ! empty( $st['error'] ) ) {
										echo ' <span class="si-error" title="' . esc_attr( $st['error'] ) . __( '">⚠ the last download failed</span>', 'store-insights' );
									} elseif ( ! empty( $st['updated'] ) ) {
										echo __( ' <span class="si-muted">· updated ', 'store-insights' ) . esc_html( human_time_diff( $st['updated'] ) ) . '</span>';
									}
								}
								?>
							</td>
							<td class="si-bots-hits"><?php echo $h ? esc_html( self::n( $h->h ) ) . __( ' <span class="si-muted">pages in 7 days</span>', 'store-insights' ) : '<span class="si-muted">—</span>'; ?></td>
						</tr>
					<?php endforeach; ?>
				</table>
			<?php endforeach; ?>
			<p class="si-bots-foot">
				<span class="si-muted"><?php echo esc_html( self::n( $total_ranges ) ); ?> <?php echo wp_kses_post( __( 'ranges in total. Yandex and Facebook do not publish lists – Yandex is recognised with a DNS check; link previews from Facebook and Messenger are excluded from statistics by User-Agent.', 'store-insights' ) ); ?></span>
				<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=si_bots_refresh' ), 'si_bots_refresh' ) ); ?>"><?php echo wp_kses_post( __( 'Download the lists now', 'store-insights' ) ); ?></a>
			</p>
		</div>
		<?php
	}

	public static function bots_refresh() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( __( 'You do not have permission.', 'store-insights' ) );
		}
		check_admin_referer( 'si_bots_refresh' );
		SI_Bots::refresh();
		wp_safe_redirect( self::url( array( 'tab' => 'block', 'bots' => 1 ) ) );
		exit;
	}

	public static function save_block() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( __( 'You do not have permission.', 'store-insights' ) );
		}
		check_admin_referer( 'si_save_block' );
		$in  = isset( $_POST['si'] ) && is_array( $_POST['si'] ) ? wp_unslash( $_POST['si'] ) : array();
		$out = SI_Settings::all();

		$valid_cc = array_keys( WC()->countries->get_countries() );
		$invalid  = array();
		$clean    = function ( $text ) use ( &$invalid ) {
			$keep = array();
			foreach ( preg_split( '/\r\n|\r|\n/', (string) $text ) as $line ) {
				$rule = trim( preg_replace( '/#.*$/', '', $line ) );
				if ( '' === $rule || SI_Geo::valid_rule( $rule ) ) {
					$keep[] = sanitize_text_field( $line );
				} else {
					$invalid[] = $rule;
				}
			}
			return trim( implode( "\n", $keep ) );
		};
		$redirect = esc_url_raw( trim( (string) ( $in['block_redirect'] ?? '' ) ) );
		if ( $redirect && wp_parse_url( $redirect, PHP_URL_HOST ) === wp_parse_url( home_url(), PHP_URL_HOST ) ) {
			$redirect = ''; // към собствения сайт би предизвикало цикъл
		}

		$out['block_enabled']    = empty( $in['block_enabled'] ) ? 0 : 1;
		$out['block_scope']      = ( isset( $in['block_scope'] ) && 'shop' === $in['block_scope'] ) ? 'shop' : 'site';
		$out['country_mode']     = ( isset( $in['country_mode'] ) && 'allow' === $in['country_mode'] ) ? 'allow' : 'block';
		$out['block_countries']  = array_values( array_intersect( array_map( 'strtoupper', (array) ( $in['block_countries'] ?? array() ) ), $valid_cc ) );
		$out['block_unknown']    = empty( $in['block_unknown'] ) ? 0 : 1;
		$out['block_allow_bots'] = empty( $in['block_allow_bots'] ) ? 0 : 1;
		$out['block_ips']        = $clean( $in['block_ips'] ?? '' );
		$out['allow_ips']        = $clean( $in['allow_ips'] ?? '' );
		$out['block_message']    = sanitize_textarea_field( $in['block_message'] ?? '' );
		$out['block_redirect']   = $redirect;
		$out['ip_source']        = in_array( $in['ip_source'] ?? '', array( 'auto', 'cloudflare', 'xff', 'remote' ), true ) ? $in['ip_source'] : 'auto';
		$out['bots_exclude_stats'] = empty( $in['bots_exclude_stats'] ) ? 0 : 1;
		$before                    = (array) $out['bot_sources'];
		$out['bot_sources']        = array_values( array_intersect( (array) ( $in['bot_sources'] ?? array() ), array_keys( SI_Bots::sources() ) ) );

		SI_Settings::update( $out );

		// Новоизбраните източници без изтеглен списък се изтеглят веднага; останалото се сглобява без мрежа.
		$raw     = (array) get_option( SI_Bots::RAW, array() );
		$missing = array_values( array_diff( $out['bot_sources'], array_keys( $raw ) ) );
		if ( $missing ) {
			SI_Bots::refresh( $missing );
		} elseif ( $before !== $out['bot_sources'] ) {
			SI_Bots::build();
		}
		if ( $invalid ) {
			set_transient( 'si_block_invalid_' . get_current_user_id(), array_slice( $invalid, 0, 20 ), 5 * MINUTE_IN_SECONDS );
		}
		wp_safe_redirect( self::url( array( 'tab' => 'block', 'saved' => 1 ) ) );
		exit;
	}

	/** Бързи действия от дневника и от таблицата с държави. */
	public static function block_action() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( __( 'You do not have permission.', 'store-insights' ) );
		}
		check_admin_referer( 'si_block_action' );
		$op    = isset( $_GET['op'] ) ? sanitize_key( $_GET['op'] ) : '';
		$value = isset( $_GET['value'] ) ? sanitize_text_field( rawurldecode( wp_unslash( $_GET['value'] ) ) ) : '';
		$s     = SI_Settings::all();
		$back  = array( 'tab' => 'block', 'done' => 1 );

		$add_line = function ( $text, $line ) {
			return trim( trim( (string) $text ) . "\n" . $line );
		};
		$remove_ip = function ( $text, $ip ) {
			$keep = array();
			foreach ( preg_split( '/\r\n|\r|\n/', (string) $text ) as $line ) {
				if ( trim( preg_replace( '/#.*$/', '', $line ) ) !== $ip ) {
					$keep[] = $line;
				}
			}
			return trim( implode( "\n", $keep ) );
		};

		if ( in_array( $op, array( 'block_ip', 'allow_ip', 'unblock_ip' ), true ) && SI_Geo::valid_ip( $value ) ) {
			if ( 'block_ip' === $op && ! SI_Geo::ip_match( $value, $s['block_ips'] ) ) {
				$s['block_ips'] = $add_line( $s['block_ips'], $value . ' # ' . wp_date( 'd.m.Y' ) );
				$s['allow_ips'] = $remove_ip( $s['allow_ips'], $value );
			} elseif ( 'allow_ip' === $op ) {
				$s['block_ips'] = $remove_ip( $s['block_ips'], $value );
				if ( ! SI_Geo::ip_match( $value, $s['allow_ips'] ) ) {
					$s['allow_ips'] = $add_line( $s['allow_ips'], $value . ' # ' . wp_date( 'd.m.Y' ) );
				}
			} elseif ( 'unblock_ip' === $op ) {
				$s['block_ips'] = $remove_ip( $s['block_ips'], $value );
			}
		} elseif ( 'block_country' === $op && preg_match( '/^[A-Z]{2}$/', $value ) ) {
			if ( 'allow' === $s['country_mode'] ) {
				$s['block_countries'] = array_values( array_diff( $s['block_countries'], array( $value ) ) );
			} elseif ( ! in_array( $value, $s['block_countries'], true ) ) {
				$s['block_countries'][] = $value;
			}
		}
		SI_Settings::update( $s );
		wp_safe_redirect( self::url( $back ) );
		exit;
	}
}
