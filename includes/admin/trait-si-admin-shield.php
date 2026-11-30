<?php
defined( 'ABSPATH' ) || exit;

/**
 * IZOT Insights admin – Settings → “Bot protection”: request limit per IP, automatic blocking and Cloudflare.
 * Part of class SI_Admin (used as a trait). The logic is in SI_Limiter and SI_CF.
 */
trait SI_Admin_Shield {

	private static function shield_button( $ip, $do, $label, $class = '' ) {
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="si-inline-form">'
			. '<input type="hidden" name="action" value="izic_ip">'
			. wp_nonce_field( 'izic_ip', '_wpnonce', true, false )
			. '<input type="hidden" name="ip" value="' . esc_attr( $ip ) . '">'
			. '<input type="hidden" name="do" value="' . esc_attr( $do ) . '">'
			. '<button type="submit" class="button button-small ' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></form>';
	}

	private static function section_shield() {
		if ( class_exists( 'IZIC' ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The separate plugin “IZOT Insights – Bot protection (Cloudflare)” is still active. Its features are now part of IZOT Insights: deactivate and delete it in Plugins – the settings, the token and the blocked addresses are kept.', 'store-insights' ) . '</p></div>';
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			echo '<p class="si-muted">' . esc_html__( 'Only administrators can change the bot protection.', 'store-insights' ) . '</p>';
			return;
		}
		SI_Limiter::maybe_install();
		$o      = SI_CF::settings();
		$ladder = SI_Limiter::ladder( $o );
		list( $expr, $info, $counts ) = SI_CF::build_expression( null, $o );
		$has_token = '' !== $o['token'];
		$active    = SI_Limiter::active();
		$now       = time();
		$t1        = SI_Limiter::totals( 60 );
		$t24       = SI_Limiter::totals( 1440 );
		$top       = SI_Limiter::top( 1440, 30 );
		$blocks    = SI_Limiter::blocks( 100 );
		$n_active  = SI_Limiter::active_count();
		$cf_on     = $o['enabled'] && $has_token;
		$msg       = isset( $_GET['izic'] ) ? sanitize_key( $_GET['izic'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification

		if ( 'ok' === $msg ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Saved.', 'store-insights' ) . ' ' . esc_html( $o['last_info'] ) . '</p></div>';
		} elseif ( 'done' === $msg ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Done.', 'store-insights' ) . '</p></div>';
		} elseif ( 'err' === $msg ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $o['last_error'] ) . '</p></div>';
		}

		echo '<p class="si-shield-intro">' . esc_html__( 'Counts the requests that reach WordPress from every IP address and blocks the ones above a limit – first for a short time, then for longer. The blocked addresses can also be sent to Cloudflare, so the bot is stopped before it reaches the server.', 'store-insights' ) . ' <a href="' . esc_url( self::url( array( 'tab' => 'block' ) ) ) . '">' . esc_html__( 'Bad bots and countries: Blocking tab', 'store-insights' ) . '</a></p>';

		if ( ! empty( $o['monitor_only'] ) && ! empty( $o['count_enabled'] ) ) {
			echo '<div class="si-callout si-shield-monitor"><span class="dashicons dashicons-visibility" aria-hidden="true"></span><p><strong>' . esc_html__( 'Monitoring only.', 'store-insights' ) . '</strong> ' . esc_html__( 'Requests are counted and offenders are marked, but nobody is blocked automatically. When the limits look right for your traffic, turn off “Monitoring only” below.', 'store-insights' ) . '</p></div>';
		}

		self::cards( array(
			array( __( 'Requests in the last hour', 'store-insights' ), self::n( $t1->hits ), sprintf( /* translators: %s: number */ __( 'from %s addresses', 'store-insights' ), self::n( $t1->ips ) ) ),
			array( __( 'Requests in 24 hours', 'store-insights' ), self::n( $t24->hits ), sprintf( /* translators: %s: number */ __( 'from %s addresses', 'store-insights' ), self::n( $t24->ips ) ) ),
			array( __( 'Blocked now', 'store-insights' ), self::n( $n_active ), empty( $o['monitor_only'] ) ? __( 'automatic blocks', 'store-insights' ) : __( 'monitoring – nobody is blocked', 'store-insights' ) ),
			array( 'Cloudflare', $cf_on ? '<span class="si-on">' . esc_html__( 'On', 'store-insights' ) . '</span>' : '<span class="si-off">' . esc_html__( 'Off', 'store-insights' ) . '</span>', $cf_on ? ( $o['last_error'] ? __( 'last sending failed', 'store-insights' ) : ( $o['last_sync'] ? sprintf( /* translators: %s: time */ __( 'sent %s ago', 'store-insights' ), human_time_diff( (int) $o['last_sync'] ) ) : __( 'not sent yet', 'store-insights' ) ) ) : __( 'blocking is done by the site (code 429)', 'store-insights' ) ),
		) );

		// The most active addresses.
		$rows = array();
		foreach ( (array) $top as $r ) {
			$ip      = $r->ip;
			$white   = SI_Limiter::whitelisted( $ip, $o );
			$blocked = isset( $active[ $ip ] ) && $active[ $ip ] > $now;
			$state   = $blocked
				? '<span class="si-shield-tag is-blocked">' . esc_html( sprintf( /* translators: %s: date */ __( 'blocked until %s', 'store-insights' ), wp_date( 'd.m H:i', $active[ $ip ] ) ) ) . '</span>'
				: ( $white ? '<span class="si-shield-tag is-safe">' . esc_html__( 'allowed / verified bot', 'store-insights' ) . '</span>' : '<span class="si-muted">—</span>' );
			$rows[]  = array(
				'<code>' . esc_html( $ip ) . '</code>',
				self::n( $r->hits ),
				self::n( SI_Limiter::count_since( $ip, 60 ) ),
				esc_html( wp_date( 'd.m H:i', (int) $r->last_bucket * 60 ) ),
				$state,
				$blocked ? self::shield_button( $ip, 'unblock', __( 'Unblock', 'store-insights' ) ) : ( $white ? '' : self::shield_button( $ip, 'block', __( 'Block', 'store-insights' ), 'si-btn-danger' ) ),
			);
		}
		echo '<h3 class="si-shield-h">' . esc_html__( 'Most active addresses (24 h)', 'store-insights' ) . '</h3>';
		echo '<p class="si-muted si-shield-sub">' . esc_html__( 'Pages served from the cache (LiteSpeed, Cloudflare) do not reach WordPress and are not counted – they hardly load the server. Everything else is counted: pages without cache, cart, search, AJAX, login.', 'store-insights' ) . '</p>';
		self::table( array( 'IP', __( '24 h', 'store-insights' ), __( 'Last hour', 'store-insights' ), __( 'Last request', 'store-insights' ), __( 'State', 'store-insights' ), '' ), $rows, __( 'No data yet – the counting starts with the next visits.', 'store-insights' ) );

		// Offenders and blocks.
		$rows = array();
		foreach ( (array) $blocks as $b ) {
			$is_on  = (int) $b->blocked_until > $now;
			$lvl    = isset( $ladder[ (int) $b->level ] ) ? SI_Limiter::human( $ladder[ (int) $b->level ] ) : '—';
			$rows[] = array(
				'<code>' . esc_html( $b->ip ) . '</code>',
				esc_html( $b->reason ) . ' <span class="si-muted">' . esc_html( wp_date( 'd.m H:i', (int) $b->last_offense ) ) . '</span>',
				self::n( $b->offenses ),
				esc_html( $lvl ),
				$is_on ? '<span class="si-shield-tag is-blocked">' . esc_html( wp_date( 'd.m.Y H:i', (int) $b->blocked_until ) ) . '</span>' : '<span class="si-muted">—</span>',
				( $is_on ? self::shield_button( $b->ip, 'unblock', __( 'Unblock', 'store-insights' ) ) : '' ) . self::shield_button( $b->ip, 'forget', __( 'Forget', 'store-insights' ) ),
			);
		}
		echo '<h3 class="si-shield-h">' . esc_html__( 'Offenders and blocks', 'store-insights' ) . '</h3>';
		self::table( array( 'IP', __( 'Reason', 'store-insights' ), __( 'Offences', 'store-insights' ), __( 'Level', 'store-insights' ), __( 'Blocked until', 'store-insights' ), '' ), $rows, __( 'No offenders.', 'store-insights' ) );

		$ladder_human = implode( ' → ', array_map( array( 'SI_Limiter', 'human' ), $ladder ) );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="si-settings si-track-dirty si-shield-form">
			<input type="hidden" name="action" value="izic_save">
			<?php wp_nonce_field( 'izic_save' ); ?>

			<div class="si-panel">
				<h3 class="si-panel-title"><?php esc_html_e( 'Automatic blocking', 'store-insights' ); ?></h3>
				<label class="si-switch"><input type="checkbox" name="izic_count_enabled" value="1" <?php checked( $o['count_enabled'] ); ?>> <strong><?php esc_html_e( 'Count the requests per IP address', 'store-insights' ); ?></strong></label>
				<label class="si-switch"><input type="checkbox" name="izic_monitor_only" value="1" <?php checked( $o['monitor_only'] ); ?>> <strong><?php esc_html_e( 'Monitoring only', 'store-insights' ); ?></strong> <span class="si-muted"><?php esc_html_e( '– mark the offenders, but do not block', 'store-insights' ); ?></span></label>

				<div class="si-shield-limits">
					<div class="si-shield-limit">
						<span class="si-shield-limit-label"><?php esc_html_e( 'Short limit', 'store-insights' ); ?></span>
						<span><?php esc_html_e( 'over', 'store-insights' ); ?> <input type="number" name="izic_short_limit" value="<?php echo esc_attr( $o['short_limit'] ); ?>" min="0" class="small-text si-w90"> <?php esc_html_e( 'requests in', 'store-insights' ); ?> <input type="number" name="izic_short_minutes" value="<?php echo esc_attr( $o['short_minutes'] ); ?>" min="1" max="120" class="small-text"> <?php esc_html_e( 'minutes', 'store-insights' ); ?></span>
						<small class="si-muted"><?php esc_html_e( 'Catches fast bots. 0 = off.', 'store-insights' ); ?></small>
					</div>
					<div class="si-shield-limit">
						<span class="si-shield-limit-label"><?php esc_html_e( 'Long limit', 'store-insights' ); ?></span>
						<span><?php esc_html_e( 'over', 'store-insights' ); ?> <input type="number" name="izic_long_limit" value="<?php echo esc_attr( $o['long_limit'] ); ?>" min="0" class="small-text si-w90"> <?php esc_html_e( 'requests in', 'store-insights' ); ?> <input type="number" name="izic_long_hours" value="<?php echo esc_attr( $o['long_hours'] ); ?>" min="1" max="24" class="small-text"> <?php esc_html_e( 'hours', 'store-insights' ); ?></span>
						<small class="si-muted"><?php esc_html_e( 'Catches slow bots that stay under the short limit. 0 = off.', 'store-insights' ); ?></small>
					</div>
				</div>

				<p><label for="izic_ladder"><strong><?php esc_html_e( 'Block durations', 'store-insights' ); ?></strong></label><br>
					<input type="text" id="izic_ladder" name="izic_ladder" value="<?php echo esc_attr( $o['ladder'] ); ?>" class="regular-text"></p>
				<ol class="si-shield-ladder" aria-label="<?php esc_attr_e( 'Block durations', 'store-insights' ); ?>">
					<?php foreach ( $ladder as $i => $sec ) : ?>
						<li><span><?php echo esc_html( sprintf( /* translators: %d: offence number */ __( 'offence %d', 'store-insights' ), $i + 1 ) ); ?></span><b><?php echo esc_html( SI_Limiter::human( $sec ) ); ?></b></li>
					<?php endforeach; ?>
				</ol>
				<p class="description"><?php esc_html_e( 'First offence – the first duration, second – the second, and so on. Example: 1h, 1d, 7d, 30d (m = minutes, h = hours, d = days, w = weeks; ч, д, с also work).', 'store-insights' ); ?></p>
				<p><?php esc_html_e( 'If the address has no offence for', 'store-insights' ); ?> <input type="number" name="izic_reset_days" value="<?php echo esc_attr( $o['reset_days'] ); ?>" min="1" max="365" class="small-text"> <?php esc_html_e( 'days, the next one starts again from the first duration.', 'store-insights' ); ?></p>

				<h4 class="si-shield-sub-h"><?php esc_html_e( 'Never block', 'store-insights' ); ?></h4>
				<label class="si-switch"><input type="checkbox" name="izic_allow_bots" value="1" <?php checked( $o['allow_bots'] ); ?>> <strong><?php esc_html_e( 'Verified search engines', 'store-insights' ); ?></strong> <span class="si-muted"><?php esc_html_e( '(Google, Bing and the other good bots)', 'store-insights' ); ?></span></label>
				<textarea name="izic_whitelist" rows="3" class="large-text code" placeholder="87.126.79.56 # office"><?php echo esc_textarea( $o['whitelist'] ); ?></textarea>
				<p class="description"><?php esc_html_e( 'One IP or network per line. Also always allowed: “Always allowed” from the Blocking tab, logged-in administrators and managers, and the server itself.', 'store-insights' ); ?></p>
			</div>

			<div class="si-panel">
				<h3 class="si-panel-title">Cloudflare</h3>
				<p class="description"><?php esc_html_e( 'The blocked addresses (the automatic ones from here and the manual ones from Blocking) are sent as one Cloudflare WAF rule and the bot is stopped there. Without Cloudflare the blocking still works – from the site, with code 429.', 'store-insights' ); ?></p>
				<label class="si-switch"><input type="checkbox" name="izic_enabled" value="1" <?php checked( $o['enabled'] ); ?>> <strong><?php esc_html_e( 'Send the blocks to Cloudflare', 'store-insights' ); ?></strong></label>
				<p><label for="izic_token"><strong><?php esc_html_e( 'API token', 'store-insights' ); ?></strong></label><br>
					<input type="password" id="izic_token" name="izic_token" class="regular-text" autocomplete="off" placeholder="<?php echo esc_attr( $has_token ? __( '•••••••• (saved)', 'store-insights' ) : __( 'paste the token here', 'store-insights' ) ); ?>">
					<?php if ( $has_token ) : ?>
						<label class="si-shield-clear"><input type="checkbox" name="izic_clear_token" value="1"> <?php esc_html_e( 'Delete the saved token', 'store-insights' ); ?></label>
					<?php endif; ?>
				</p>
				<p class="description">
					<?php
					/* translators: %s: domain */
					echo wp_kses( sprintf( __( 'Cloudflare → My Profile → API Tokens → Create Token → Custom token. Permissions: <b>Zone → Zone → Read</b> and <b>Zone → Zone WAF → Edit</b>, only for <b>%s</b>. The token is kept only in the site database and is not shown after saving.', 'store-insights' ), esc_html( wp_parse_url( home_url(), PHP_URL_HOST ) ) ), array( 'b' => array() ) );
					?>
					<?php if ( $o['zone_id'] ) : ?><br><?php esc_html_e( 'Zone:', 'store-insights' ); ?> <code><?php echo esc_html( $o['zone_id'] ); ?></code><?php endif; ?>
				</p>
				<div class="si-choice">
					<label><input type="radio" name="izic_action" value="block" <?php checked( 'block', $o['action'] ); ?>> <strong><?php esc_html_e( 'Block', 'store-insights' ); ?></strong><span><?php esc_html_e( 'The address gets an error page from Cloudflare.', 'store-insights' ); ?></span></label>
					<label><input type="radio" name="izic_action" value="managed_challenge" <?php checked( 'managed_challenge', $o['action'] ); ?>> <strong><?php esc_html_e( 'Check (Managed Challenge)', 'store-insights' ); ?></strong><span><?php esc_html_e( 'People pass with one click, bots do not. Safer if a real customer gets caught.', 'store-insights' ); ?></span></label>
				</div>
				<label class="si-switch"><input type="checkbox" name="izic_countries" value="1" <?php checked( $o['countries'] ); ?>> <strong><?php esc_html_e( 'Also send the country blocking from the Blocking tab', 'store-insights' ); ?></strong></label>
			</div>

			<div class="si-savebar"><span class="si-dirty-note" aria-live="polite"></span><?php submit_button( __( 'Save changes', 'store-insights' ), 'primary', 'submit', false ); ?></div>
		</form>

		<div class="si-panel si-shield-status">
			<h3 class="si-panel-title"><?php esc_html_e( 'Cloudflare rule', 'store-insights' ); ?></h3>
			<dl class="si-shield-dl">
				<dt><?php esc_html_e( 'What will be sent', 'store-insights' ); ?></dt>
				<dd><?php echo esc_html( sprintf( /* translators: 1: IPs, 2: countries, 3: automatic IPs */ __( '%1$s manual IPs/networks · %2$s countries · %3$s automatic IPs', 'store-insights' ), self::n( $counts['manual'] ), self::n( $counts['countries'] ), self::n( $counts['auto'] ) ) ); ?>
					<?php if ( $counts['dropped'] ) : ?><br><span class="si-muted"><?php echo esc_html( sprintf( /* translators: %d: number of IPs */ __( '(%d more do not fit in Cloudflare – the site stops them)', 'store-insights' ), $counts['dropped'] ) ); ?></span><?php endif; ?></dd>
				<dt><?php esc_html_e( 'Last sending', 'store-insights' ); ?></dt>
				<dd><?php echo $o['last_sync'] ? esc_html( wp_date( 'd.m.Y H:i', (int) $o['last_sync'] ) ) : '—'; ?></dd>
				<?php if ( $o['last_error'] ) : ?>
					<dt><?php esc_html_e( 'Last error', 'store-insights' ); ?></dt>
					<dd class="si-error"><?php echo esc_html( $o['last_error'] ); ?></dd>
				<?php endif; ?>
			</dl>
			<details class="si-shield-expr"><summary><?php esc_html_e( 'Show the rule expression', 'store-insights' ); ?></summary><code><?php echo esc_html( $expr ? $expr : __( '— (no blocked addresses or countries)', 'store-insights' ) ); ?></code></details>
			<?php if ( $cf_on ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="si-shield-sync">
					<input type="hidden" name="action" value="izic_sync">
					<?php wp_nonce_field( 'izic_sync' ); ?>
					<?php submit_button( __( 'Send now', 'store-insights' ), 'secondary', 'submit', false ); ?>
				</form>
			<?php endif; ?>
		</div>
		<p class="description"><?php esc_html_e( 'The login (/wp-login.php) and the dashboard (/wp-admin) are never blocked. Emergency switch-off of all blocking:', 'store-insights' ); ?> <code>define( 'IZOT_DISABLE_BLOCKING', true );</code></p>
		<?php
	}
}
