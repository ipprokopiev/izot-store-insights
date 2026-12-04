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

	private static function shield_post_button( $action, $nonce, $fields, $label, $class = '' ) {
		$h = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="si-inline-form"><input type="hidden" name="action" value="' . esc_attr( $action ) . '">' . wp_nonce_field( $nonce, '_wpnonce', true, false );
		foreach ( $fields as $k => $v ) {
			$h .= '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}
		return $h . '<button type="submit" class="button ' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/** “Traffic analysis”: the latest access-log report, the suggested Cloudflare rules and the busiest addresses. */
	private static function shield_analysis( $o ) {
		$rep       = SI_Analyzer::report();
		$log       = SI_Analyzer::find_log();
		$applied   = SI_CF::applied();
		$has_token = '' !== $o['token'] && '' !== $o['zone_id'];
		$labels    = array( 'block' => __( 'Block', 'store-insights' ), 'managed_challenge' => __( 'Check (Managed Challenge)', 'store-insights' ), 'js_challenge' => __( 'JS check', 'store-insights' ) );
		$high      = array( 'high', 'висока' );
		echo '<h3 class="si-shield-h">' . esc_html__( 'Traffic analysis (server log)', 'store-insights' ) . '</h3>';
		echo '<div class="si-panel si-an-run"><p class="si-muted">' . esc_html__( 'Reads the access log of the server – every request, also the ones served from the cache – and finds what bots do: crawling filters and “add to cart” links, scripts, fake search engines, heavy addresses. Then it suggests up to 3 Cloudflare rules (the free plan allows 5).', 'store-insights' ) . '</p><div class="si-an-actions">';
		if ( $log ) {
			echo self::shield_post_button( 'izic_analyze', 'izic_analyze', array(), __( 'Analyse the log now', 'store-insights' ), 'button-primary' ); // phpcs:ignore
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" enctype="multipart/form-data" class="si-inline-form si-an-upload"><input type="hidden" name="action" value="izic_upload">' . wp_nonce_field( 'izic_upload', '_wpnonce', true, false ) . '<label>' . esc_html__( 'or upload an access log (cPanel → Raw Access, .gz too):', 'store-insights' ) . ' <input type="file" name="izic_log" accept=".gz,.log,text/plain,application/gzip"></label> <button type="submit" class="button">' . esc_html__( 'Analyse the file', 'store-insights' ) . '</button></form>'; // phpcs:ignore
		echo '</div></div>';
		if ( ! $rep ) {
			echo '<p class="si-muted">' . esc_html( $log ? __( 'No analysis yet – press “Analyse the log now”.', 'store-insights' ) : __( 'The server log was not found – upload the file or enter its path below.', 'store-insights' ) ) . '</p>';
			return;
		}
		/* translators: 1: source, 2: from, 3: to, 4: analysed at */
		echo '<p class="si-muted si-shield-sub">' . esc_html( sprintf( __( 'Source: %1$s · period %2$s – %3$s · analysed %4$s', 'store-insights' ), $rep['source'], wp_date( 'd.m H:i', $rep['from'] ), wp_date( 'd.m H:i', $rep['to'] ), wp_date( 'd.m.Y H:i', $rep['generated'] ) ) ) . '</p>';
		self::cards( array(
			array( __( 'Requests', 'store-insights' ), self::n( $rep['total'] ), sprintf( /* translators: %s: number */ __( '%s for pages', 'store-insights' ), self::n( $rep['html'] ) ) ),
			array( __( 'Different addresses', 'store-insights' ), self::n( $rep['unique'] ) ),
			array( __( 'Errors 500/503', 'store-insights' ), '<span class="' . ( $rep['e5'] ? 'si-error' : '' ) . '">' . esc_html( self::n( $rep['e5'] ) ) . '</span>', $rep['total'] ? round( 100 * $rep['e5'] / $rep['total'], 1 ) . '%' : '' ),
			array( __( 'Suggestions', 'store-insights' ), self::n( count( $rep['suggestions'] ) ) ),
		) );
		$max = max( 1, max( $rep['hours'] ) );
		echo '<div class="si-an-hours" role="img" aria-label="' . esc_attr__( 'Requests by hour (red – errors 500/503)', 'store-insights' ) . '">';
		foreach ( $rep['hours'] as $h => $n ) {
			$e = isset( $rep['err_hours'][ $h ] ) ? $rep['err_hours'][ $h ] : 0;
			/* translators: 1: hour, 2: requests, 3: errors */
			echo '<div style="height:' . esc_attr( round( 100 * $n / $max ) ) . '%" title="' . esc_attr( sprintf( __( '%1$02d:00 – %2$s requests, %3$s errors', 'store-insights' ), $h, number_format_i18n( $n ), number_format_i18n( $e ) ) ) . '"><i style="height:' . esc_attr( $n ? round( 100 * $e / $n ) : 0 ) . '%"></i><span>' . esc_html( $h ) . '</span></div>';
		}
		echo '</div>';

		echo '<h3 class="si-shield-h">' . esc_html__( 'Suggested Cloudflare rules', 'store-insights' ) . '</h3>';
		if ( ! $rep['suggestions'] ) {
			echo '<p class="si-muted">' . esc_html__( 'No clear bot patterns in this period.', 'store-insights' ) . '</p>';
		}
		foreach ( $rep['suggestions'] as $sg ) {
			$is_applied = isset( $applied[ $sg['key'] ] );
			$changed    = $is_applied && $applied[ $sg['key'] ]['expr'] !== $sg['expr'];
			$cls        = $is_applied && ! $changed ? 'is-ok' : ( in_array( $sg['confidence'], $high, true ) ? 'is-high' : 'is-mid' );
			echo '<div class="si-panel si-an-sug ' . esc_attr( $cls ) . '"><h4>' . esc_html( $sg['title'] ) . '</h4><p class="si-an-tags">';
			echo '<span class="si-shield-tag ' . ( in_array( $sg['confidence'], $high, true ) ? 'is-blocked' : 'is-warn' ) . '">' . esc_html( in_array( $sg['confidence'], $high, true ) ? __( 'high confidence', 'store-insights' ) : __( 'medium confidence', 'store-insights' ) ) . '</span> ';
			echo '<span class="si-shield-tag">' . esc_html( isset( $labels[ $sg['action'] ] ) ? $labels[ $sg['action'] ] : $sg['action'] ) . '</span>';
			/* translators: %s: date */
			echo $is_applied ? ' <span class="si-shield-tag is-safe">' . esc_html( sprintf( __( 'in Cloudflare since %s', 'store-insights' ), wp_date( 'd.m H:i', $applied[ $sg['key'] ]['at'] ) ) ) . '</span>' : ''; // phpcs:ignore
			echo '</p><p class="si-an-why">' . nl2br( esc_html( $sg['why'] ) ) . '</p>'; // phpcs:ignore
			if ( ! empty( $sg['safe'] ) ) {
				echo '<p class="si-an-safe">✓ ' . esc_html( $sg['safe'] ) . '</p>';
			}
			if ( ! empty( $sg['samples'] ) ) {
				echo '<ul class="si-an-samples">';
				foreach ( $sg['samples'] as $u ) {
					echo '<li>' . esc_html( $u ) . '</li>';
				}
				echo '</ul>';
			}
			echo '<textarea readonly rows="2" class="large-text code si-an-expr" onclick="this.select()">' . esc_textarea( $sg['expr'] ) . '</textarea><div class="si-an-actions">';
			if ( $has_token && current_user_can( 'manage_options' ) ) {
				if ( ! $is_applied || $changed ) {
					echo self::shield_post_button( 'izic_apply', 'izic_apply', array( 'key' => $sg['key'] ), $changed ? __( 'Update in Cloudflare (it changed)', 'store-insights' ) : __( 'Add to Cloudflare', 'store-insights' ), 'button-primary' ); // phpcs:ignore
				}
				if ( $is_applied ) {
					echo self::shield_post_button( 'izic_unapply', 'izic_apply', array( 'key' => $sg['key'] ), __( 'Remove from Cloudflare', 'store-insights' ), 'si-btn-danger' ); // phpcs:ignore
				}
			} else {
				/* translators: %s: action name */
				echo '<span class="si-muted">' . esc_html( sprintf( __( 'Without a token: copy the expression → Cloudflare → Security → WAF → Custom rules → Create rule → Edit expression → action “%s” → Deploy.', 'store-insights' ), isset( $labels[ $sg['action'] ] ) ? $labels[ $sg['action'] ] : $sg['action'] ) ) . '</span>';
			}
			echo '</div></div>';
		}
		// Applied rules that are no longer suggested.
		$keys_now = wp_list_pluck( $rep['suggestions'], 'key' );
		foreach ( $applied as $k => $a ) {
			if ( in_array( $k, $keys_now, true ) ) {
				continue;
			}
			/* translators: %s: date */
			echo '<div class="si-panel si-an-sug is-ok"><h4>' . esc_html( $a['title'] ) . '</h4><p class="si-an-tags"><span class="si-shield-tag is-safe">' . esc_html( sprintf( __( 'in Cloudflare since %s', 'store-insights' ), wp_date( 'd.m H:i', $a['at'] ) ) ) . '</span></p><p class="si-an-why">' . esc_html__( 'This pattern is no longer seen in the latest analysis – the rule probably works. You can keep it.', 'store-insights' ) . '</p><textarea readonly rows="2" class="large-text code si-an-expr">' . esc_textarea( $a['expr'] ) . '</textarea>';
			if ( $has_token && current_user_can( 'manage_options' ) ) {
				echo '<div class="si-an-actions">' . self::shield_post_button( 'izic_unapply', 'izic_apply', array( 'key' => $k ), __( 'Remove from Cloudflare', 'store-insights' ), 'si-btn-danger' ) . '</div>'; // phpcs:ignore
			}
			echo '</div>';
		}

		$rows = array();
		foreach ( $rep['patterns'] as $p ) {
			$rows[] = array( esc_html( $p['label'] ), self::n( $p['n'] ), self::n( $p['ips'] ), esc_html( $p['few_pct'] . '%' ), esc_html( self::n( $p['e5'] ) . ' (' . $p['e5_pct'] . '%)' ), esc_html( sprintf( '%02d:00', $p['peak'] ) ) );
		}
		echo '<h3 class="si-shield-h">' . esc_html__( 'Kinds of addresses that bots crawl', 'store-insights' ) . '</h3>';
		self::table( array( __( 'Kind', 'store-insights' ), __( 'Requests', 'store-insights' ), __( 'Addresses', 'store-insights' ), __( 'with 1–2 requests', 'store-insights' ), __( 'Errors 5xx', 'store-insights' ), __( 'Peak', 'store-insights' ) ), $rows, '—' );

		$rows = array();
		foreach ( array_slice( $rep['top_ips'], 0, 25 ) as $I ) {
			$who    = $I['own'] ? '<br><span class="si-shield-tag is-safe">' . esc_html( $I['own'] ) . '</span>' : ( $I['verified'] ? '<br><span class="si-shield-tag is-safe">' . esc_html__( 'verified bot', 'store-insights' ) . '</span>' : '' );
			$rows[] = array(
				'<code>' . esc_html( $I['ip'] ) . '</code>' . $who,
				self::n( $I['html'] ),
				self::n( $I['n'] ),
				self::n( $I['e5'] ),
				'<span class="si-an-ua">' . esc_html( substr( $I['ua'], 0, 110 ) ) . '</span><br><span class="si-muted si-an-ua">' . esc_html( $I['sample'] ) . '</span>',
				( ! $I['own'] && ! $I['verified'] && current_user_can( 'manage_options' ) ) ? self::shield_button( $I['ip'], 'block', __( 'Block', 'store-insights' ), 'si-btn-danger' ) : '',
			);
		}
		echo '<h3 class="si-shield-h">' . esc_html__( 'Busiest addresses in the log', 'store-insights' ) . '</h3>';
		self::table( array( 'IP', __( 'Pages', 'store-insights' ), __( 'All', 'store-insights' ), '5xx', __( 'User-Agent / example', 'store-insights' ), '' ), $rows, '—' );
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
		} elseif ( 'analyzed' === $msg ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'The log was analysed.', 'store-insights' ) . '</p></div>';
		} elseif ( 'applied' === $msg ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'The rule was added to Cloudflare.', 'store-insights' ) . '</p></div>';
		} elseif ( 'done' === $msg ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Done.', 'store-insights' ) . '</p></div>';
		} elseif ( 'err' === $msg ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $o['last_error'] ) . '</p></div>';
		}

		echo '<p class="si-shield-intro">' . esc_html__( 'Counts the requests that reach WordPress from every IP address and blocks the ones above a limit – first for a short time, then for longer. The blocked addresses can also be sent to Cloudflare, so the bot is stopped before it reaches the server.', 'store-insights' ) . ' <a href="' . esc_url( self::url( array( 'tab' => 'block' ) ) ) . '">' . esc_html__( 'Bad bots and countries: Blocking tab', 'store-insights' ) . '</a></p>';

		if ( ! empty( $o['monitor_only'] ) && ! empty( $o['count_enabled'] ) ) {
			echo '<div class="si-callout si-shield-monitor"><span class="dashicons dashicons-visibility" aria-hidden="true"></span><p><strong>' . esc_html__( 'Monitoring only.', 'store-insights' ) . '</strong> ' . esc_html__( 'Requests are counted and offenders are marked, but nobody is blocked automatically. When the limits look right for your traffic, turn off “Monitoring only” below.', 'store-insights' ) . '</p></div>';
		}

		$by_log = 'php' !== $o['count_source'];
		$rep    = $by_log ? SI_Analyzer::report() : null;
		self::cards( array(
			$by_log
				? array( __( 'Requests in the log', 'store-insights' ), $rep ? self::n( $rep['total'] ) : '—', $rep ? sprintf( /* translators: %s: number */ __( 'from %s addresses', 'store-insights' ), self::n( $rep['unique'] ) ) : __( 'no analysis yet', 'store-insights' ) )
				: array( __( 'Requests in the last hour', 'store-insights' ), self::n( $t1->hits ), sprintf( /* translators: %s: number */ __( 'from %s addresses', 'store-insights' ), self::n( $t1->ips ) ) ),
			$by_log
				? array( __( 'Errors 500/503', 'store-insights' ), $rep ? self::n( $rep['e5'] ) : '—', $rep ? sprintf( /* translators: %s: time */ __( 'analysed %s ago', 'store-insights' ), human_time_diff( (int) $rep['generated'] ) ) : '' )
				: array( __( 'Requests in 24 hours', 'store-insights' ), self::n( $t24->hits ), sprintf( /* translators: %s: number */ __( 'from %s addresses', 'store-insights' ), self::n( $t24->ips ) ) ),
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
		if ( ! $by_log ) { // with counting from the log the busiest addresses are in “Traffic analysis” below
			echo '<h3 class="si-shield-h">' . esc_html__( 'Most active addresses (24 h)', 'store-insights' ) . '</h3>';
			echo '<p class="si-muted si-shield-sub">' . esc_html__( 'Pages served from the cache (LiteSpeed, Cloudflare) do not reach WordPress and are not counted – they hardly load the server. Everything else is counted: pages without cache, cart, search, AJAX, login.', 'store-insights' ) . '</p>';
			self::table( array( 'IP', __( '24 h', 'store-insights' ), __( 'Last hour', 'store-insights' ), __( 'Last request', 'store-insights' ), __( 'State', 'store-insights' ), '' ), $rows, __( 'No data yet – the counting starts with the next visits.', 'store-insights' ) );
		}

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

		self::shield_analysis( $o );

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
				<h3 class="si-panel-title"><?php esc_html_e( 'Server log', 'store-insights' ); ?></h3>
				<div class="si-choice">
					<label><input type="radio" name="izic_count_source" value="log" <?php checked( 'php' !== $o['count_source'] ); ?>> <strong><?php esc_html_e( 'Count from the server log (recommended)', 'store-insights' ); ?></strong><span><?php esc_html_e( 'Every 15 minutes the access log is read and the limits are checked from it. Nothing is written to the database on a visitor request – safe during an attack.', 'store-insights' ); ?></span></label>
					<label><input type="radio" name="izic_count_source" value="php" <?php checked( 'php', $o['count_source'] ); ?>> <strong><?php esc_html_e( 'Count on every request (in the database)', 'store-insights' ); ?></strong><span><?php esc_html_e( 'Reacts within seconds, but every request writes to the database. Only if the server log cannot be read.', 'store-insights' ); ?></span></label>
				</div>
				<label class="si-switch"><input type="checkbox" name="izic_analyze_enabled" value="1" <?php checked( $o['analyze_enabled'] ); ?>> <strong><?php esc_html_e( 'Analyse the log automatically every 15 minutes', 'store-insights' ); ?></strong></label>
				<div class="si-shield-limits">
					<div class="si-shield-limit">
						<span class="si-shield-limit-label"><?php esc_html_e( 'Period of the analysis', 'store-insights' ); ?></span>
						<span><?php esc_html_e( 'the last', 'store-insights' ); ?> <input type="number" name="izic_analyze_hours" value="<?php echo esc_attr( $o['analyze_hours'] ); ?>" min="1" max="168" class="small-text"> <?php esc_html_e( 'hours', 'store-insights' ); ?></span>
					</div>
					<div class="si-shield-limit">
						<span class="si-shield-limit-label"><?php esc_html_e( 'Suggest a rule from', 'store-insights' ); ?></span>
						<span><input type="number" name="izic_min_pattern" value="<?php echo esc_attr( $o['min_pattern'] ); ?>" min="20" class="small-text si-w90"> <?php esc_html_e( 'requests of one kind', 'store-insights' ); ?></span>
					</div>
					<div class="si-shield-limit">
						<span class="si-shield-limit-label"><?php esc_html_e( 'Heavy address', 'store-insights' ); ?></span>
						<span><?php esc_html_e( 'over', 'store-insights' ); ?> <input type="number" name="izic_ip_threshold" value="<?php echo esc_attr( $o['ip_threshold'] ); ?>" min="50" class="small-text si-w90"> <?php esc_html_e( 'page requests in the period', 'store-insights' ); ?></span>
					</div>
				</div>
				<p><label for="izic_log_path"><strong><?php esc_html_e( 'Path to the log', 'store-insights' ); ?></strong> <span class="si-muted"><?php esc_html_e( '(empty = find it automatically)', 'store-insights' ); ?></span></label><br>
					<input type="text" id="izic_log_path" name="izic_log_path" value="<?php echo esc_attr( $o['log_path'] ); ?>" class="large-text code" placeholder="/home/…/access-logs/<?php echo esc_attr( preg_replace( '/^www\./', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) ); ?>-ssl_log"></p>
				<?php $found = SI_Analyzer::find_log(); ?>
				<p class="description"><?php echo $found ? esc_html__( 'Found:', 'store-insights' ) . ' <code>' . esc_html( $found ) . '</code>' : esc_html__( 'The log was not found – enter the path or upload the file in “Traffic analysis” above.', 'store-insights' ); // phpcs:ignore ?></p>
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
