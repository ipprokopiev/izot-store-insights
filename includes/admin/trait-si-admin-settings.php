<?php
defined( 'ABSPATH' ) || exit;

/**
 * IZOT Insights admin – “Settings” tab: all sections, saving, email preview and test.
 * Part of class SI_Admin (used as a trait).
 */
trait SI_Admin_Settings {

	private static function step_name( $i ) {
		$names = array( 1 => __( 'Reminder', 'store-insights' ), 2 => __( 'Gift', 'store-insights' ), 3 => __( 'Last chance', 'store-insights' ), 4 => __( 'Free delivery', 'store-insights' ), 5 => __( 'Feedback', 'store-insights' ) );
		return __( 'Step ', 'store-insights' ) . $i . ' – ' . ( isset( $names[ $i ] ) ? $names[ $i ] : '' );
	}

	private static function hours_label( $h ) {
		$h = (float) $h;
		if ( $h >= 24 && 0.0 === fmod( $h, 24 ) ) {
			$d = (int) ( $h / 24 );
			return $d . ( 1 === $d ? __( ' day', 'store-insights' ) : __( ' days', 'store-insights' ) );
		}
		return number_format_i18n( $h, floor( $h ) === $h ? 0 : 2 ) . __( ' h', 'store-insights' );
	}

	private static function coupon_types() {
		return array(
			'none'          => __( 'No coupon', 'store-insights' ),
			'percent'       => __( 'Percentage discount', 'store-insights' ),
			'fixed_cart'    => __( 'Fixed amount', 'store-insights' ),
			'free_shipping' => __( 'Free delivery', 'store-insights' ),
		);
	}

	private static function policy_box( $s ) {
		echo __( '<div class="si-policy"><h2>How the recovery policy works</h2><ol>', 'store-insights' );
		printf( __( '<li>A cart with no activity for more than <strong>%d min</strong> is marked as abandoned.</li>', 'store-insights' ), (int) $s['abandon_minutes'] );
		$any = false;
		foreach ( $s['steps'] as $i => $st ) {
			if ( empty( $st['enabled'] ) ) {
				continue;
			}
			$any    = true;
			$coupon = 'none' !== $st['coupon_type']
				? __( ', with a coupon for ', 'store-insights' ) . SI_Recovery::coupon_label( $st['coupon_type'], $st['coupon_amount'] ) . __( ', valid ', 'store-insights' ) . (int) $st['coupon_days'] . __( ' days', 'store-insights' )
				: '';
			printf(
				__( '<li>%s: email %s after the last activity%s.</li>', 'store-insights' ),
				esc_html( self::step_name( $i ) ),
				esc_html( self::hours_label( $st['delay_hours'] ) ),
				esc_html( $coupon )
			);
		}
		if ( ! $any ) {
			echo __( '<li><strong>All emails are switched off.</strong> Enable at least one step in “Emails”.</li>', 'store-insights' );
		}
		$rules = array();
		if ( (float) $s['min_cart_total'] > 0 ) {
			$rules[] = __( 'emails only for carts over ', 'store-insights' ) . SI_Recovery::plain_price( $s['min_cart_total'] );
		}
		if ( (int) $s['quiet_start'] !== (int) $s['quiet_end'] ) {
			$rules[] = sprintf( __( 'no sending between %02d:00 and %02d:00', 'store-insights' ), $s['quiet_start'], $s['quiet_end'] );
		}
		if ( (int) $s['frequency_days'] > 0 ) {
			$rules[] = __( 'at most one series per customer per ', 'store-insights' ) . (int) $s['frequency_days'] . __( ' days', 'store-insights' );
		}
		if ( $s['exclude_roles'] ) {
			$rules[] = __( 'no emails to roles: ', 'store-insights' ) . implode( ', ', array_map( 'translate_user_role', array_intersect_key( wp_roles()->get_names(), array_flip( $s['exclude_roles'] ) ) ) );
		}
		if ( $rules ) {
			printf( __( '<li>Rules: %s.</li>', 'store-insights' ), esc_html( implode( '; ', $rules ) ) );
		}
		printf( __( '<li>Emails stop if the customer orders, unsubscribes or buys on another device. After %d days the cart is lost.</li>', 'store-insights' ), (int) $s['lost_after_days'] );
		echo '</ol></div>';
	}

	private static function tab_settings() {
		$s        = SI_Settings::all();
		$sections = array(
			'rules'     => array( __( 'Rules and coupons', 'store-insights' ), 'dashicons-tickets-alt', __( 'When a cart is abandoned and who gets a coupon', 'store-insights' ) ),
			'emails'    => array( __( 'Emails', 'store-insights' ), 'dashicons-email-alt', __( 'The texts of the recovery emails', 'store-insights' ) ),
			'sending'   => array( __( 'Sender and design', 'store-insights' ), 'dashicons-art', __( 'Who the emails come from and how they look', 'store-insights' ) ),
			'tracking'  => array( __( 'Tracking and geolocation', 'store-insights' ), 'dashicons-location', __( 'How the country is determined', 'store-insights' ) ),
			'shield'    => array( __( 'Bot protection', 'store-insights' ), 'dashicons-shield-alt', __( 'Request limit and Cloudflare', 'store-insights' ) ),
			'search'    => array( 'Google Search Console', 'dashicons-google', __( 'Keywords from Google', 'store-insights' ) ),
			'mcp'       => array( __( 'Connect AI', 'store-insights' ), 'dashicons-admin-links', __( 'Claude or ChatGPT improves the SEO directly', 'store-insights' ) ),
			'perf'      => array( __( 'Load on the server', 'store-insights' ), 'dashicons-performance', __( 'How much the plugin costs the server', 'store-insights' ) ),
			'phone'     => array( __( 'Pair with a phone', 'store-insights' ), 'dashicons-smartphone', __( 'Open the app by scanning a QR code', 'store-insights' ) ),
			'feeds'     => array( __( 'Product feeds', 'store-insights' ), 'dashicons-rss', __( 'Pazaruvaj, Google Shopping, Facebook', 'store-insights' ) ),
			'upsell'    => array( __( 'Filament offer', 'store-insights' ), 'dashicons-cart', __( 'Suggest filament at checkout', 'store-insights' ) ),
			'stock'     => array( __( 'Back-in-stock alerts', 'store-insights' ), 'dashicons-bell', __( 'Notify customers when a product is back', 'store-insights' ) ),
			'reviews'   => array( __( 'Review requests', 'store-insights' ), 'dashicons-star-filled', __( 'Ask customers to rate what they bought', 'store-insights' ) ),
			'digest'    => array( __( 'Weekly report', 'store-insights' ), 'dashicons-chart-bar', __( 'The week in numbers, every Monday', 'store-insights' ) ),
			'updates'   => array( __( 'Updates', 'store-insights' ), 'dashicons-update', __( 'New versions without manual uploads', 'store-insights' ) ),
			'changelog' => array( __( 'What’s new', 'store-insights' ), 'dashicons-megaphone', __( 'Changelog', 'store-insights' ) ),
		);
		$section = isset( $_GET['section'] ) ? sanitize_key( $_GET['section'] ) : 'rules';
		$section = isset( $sections[ $section ] ) ? $section : 'rules';

		if ( ! empty( $_GET['saved'] ) ) {
			echo __( '<div class="notice notice-success is-dismissible"><p>Changes saved.</p></div>', 'store-insights' );
		}
		if ( isset( $_GET['test'] ) ) {
			echo '1' === $_GET['test']
				? __( '<div class="notice notice-success is-dismissible"><p>The test email was sent to your address.</p></div>', 'store-insights' )
				: __( '<div class="notice notice-error is-dismissible"><p>The email was not sent. Check the site’s mail settings (we recommend an SMTP plugin).</p></div>', 'store-insights' );
		}

		if ( isset( $_GET['gsc'] ) ) {
			$st = get_option( 'si_gsc_status', array() );
			echo empty( $st['error'] )
				? __( '<div class="notice notice-success is-dismissible"><p>Downloaded ', 'store-insights' ) . esc_html( self::n( $st['rows'] ?? 0 ) ) . __( ' rows from Google Search Console.</p></div>', 'store-insights' )
				: '<div class="notice notice-error is-dismissible"><p>' . esc_html( $st['error'] ) . '</p></div>';
		}
		if ( isset( $_GET['gsc_key'] ) && 'bad' === $_GET['gsc_key'] ) {
			echo __( '<div class="notice notice-error is-dismissible"><p>The file is not a valid service account JSON key. Download it again from Google Cloud (Keys → Add key → Create new key → JSON) and upload it here.</p></div>', 'store-insights' );
		}
		if ( isset( $_GET['gsc_key'] ) && 'ok' === $_GET['gsc_key'] && ( $c = SI_GSC::credentials() ) ) {
			echo __( '<div class="notice notice-success is-dismissible"><p>Key accepted: <code>', 'store-insights' ) . esc_html( $c['client_email'] ) . __( '</code>. Now choose the Search Console property and press “Save changes”.</p></div>', 'store-insights' );
		}

		echo __( '<div class="si-settings-layout"><nav class="si-side-nav" aria-label="Settings sections"><ul>', 'store-insights' );
		foreach ( $sections as $key => $sec ) {
			printf(
				'<li><a href="%s" class="%s"%s><span class="dashicons %s" aria-hidden="true"></span><span><strong>%s</strong><small>%s</small></span>%s</a></li>',
				esc_url( self::url( array( 'tab' => 'settings', 'section' => $key ) ) ),
				$key === $section ? 'is-current' : '',
				$key === $section ? ' aria-current="page"' : '',
				esc_attr( $sec[1] ),
				esc_html( $sec[0] ),
				esc_html( $sec[2] ),
				( 'changelog' === $key && get_user_meta( get_current_user_id(), 'si_seen_version', true ) !== SI_VERSION ) ? __( '<span class="si-news-dot" aria-label="new"></span>', 'store-insights' ) : ''
			);
		}
		echo '</ul></nav><div class="si-settings-main">';
		echo '<h2 class="si-section-title"><span class="dashicons ' . esc_attr( $sections[ $section ][1] ) . '" aria-hidden="true"></span>' . esc_html( $sections[ $section ][0] ) . '</h2>';

		if ( 'upsell' === $section ) {
			self::section_upsell();
			echo '</div></div>';
			return;
		}
		if ( 'shield' === $section ) {
			self::section_shield();
			echo '</div></div>';
			return;
		}
		if ( 'mcp' === $section ) {
			self::section_mcp();
			echo '</div></div>';
			return;
		}
		if ( 'perf' === $section ) {
			self::section_perf();
			echo '</div></div>';
			return;
		}
		if ( 'phone' === $section ) {
			self::section_phone();
			echo '</div></div>';
			return;
		}
		if ( 'changelog' === $section ) {
			update_user_meta( get_current_user_id(), 'si_seen_version', SI_VERSION );
			self::section_changelog();
			echo '</div></div>';
			return;
		}

		if ( in_array( $section, array( 'rules', 'emails', 'sending' ), true ) ) {
			self::policy_box( $s );
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="si-settings si-track-dirty" enctype="multipart/form-data">';
		echo '<input type="hidden" name="action" value="si_save_settings">';
		echo '<input type="hidden" name="section" value="' . esc_attr( $section ) . '">';
		wp_nonce_field( 'si_settings' );
		call_user_func( array( __CLASS__, 'section_' . $section ), $s );
		echo '<div class="si-savebar"><span class="si-dirty-note" aria-live="polite"></span>';
		submit_button( ( 'search' === $section && ! SI_GSC::credentials() ) ? __( 'Connect', 'store-insights' ) : __( 'Save changes', 'store-insights' ), 'primary', 'submit', false );
		echo '</div></form>';

		if ( 'emails' === $section ) {
			self::test_form( $s );
		}
		if ( 'reviews' === $section || 'digest' === $section ) {
			$act = 'reviews' === $section ? 'si_review_test' : 'si_digest_test';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="si-test"><input type="hidden" name="action" value="' . esc_attr( $act ) . '">';
			wp_nonce_field( $act );
			echo '<p>' . esc_html( 'reviews' === $section ? __( 'Sends the email for your latest order to your address.', 'store-insights' ) : __( 'Sends this week’s report to your email and phone now.', 'store-insights' ) ) . ' ';
			submit_button( __( 'Send a test', 'store-insights' ), 'secondary', 'submit', false );
			echo '</p></form>';
		}
		if ( 'updates' === $section ) {
			self::update_check_form( 'updates' );
		}
		if ( 'search' === $section && SI_GSC::is_connected() ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="si-test"><input type="hidden" name="action" value="si_gsc_sync">';
			wp_nonce_field( 'si_gsc_sync' );
			echo __( '<h2>Data download</h2><p>The data updates automatically once a day. ', 'store-insights' );
			submit_button( __( 'Download now', 'store-insights' ), 'secondary', 'submit', false );
			echo '</p></form>';
		}
		echo '</div></div>';
	}

	/** Дневник на промените. */
	private static function update_check_form( $section ) {
		if ( current_user_can( 'update_plugins' ) && si_update_url() ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="si-test"><input type="hidden" name="action" value="si_check_updates">';
			echo '<input type="hidden" name="si_return" value="' . esc_attr( $section ) . '">';
			wp_nonce_field( 'si_check_updates' );
			submit_button( __( 'Check now', 'store-insights' ), 'secondary', 'submit', false );
			echo '</form>';
		}
	}

	private static function update_status_panel() {
		$up     = $GLOBALS['si_updater'] ?? null;
		$url    = si_update_url();
		$m      = $up && $url ? get_transient( 'izot_upd_' . md5( plugin_basename( SI_FILE ) . '|' . $url ) ) : null;
		$err    = $up ? $up->last_error() : null;
		$auto   = in_array( plugin_basename( SI_FILE ), (array) get_site_option( 'auto_update_plugins', array() ), true );
		?>
		<div class="si-panel si-upd">
			<h3 class="si-panel-title"><?php echo esc_html( _x( 'Status', 'stock state', 'store-insights' ) ); ?></h3>
			<dl class="si-shield-dl">
				<dt><?php esc_html_e( 'Installed version', 'store-insights' ); ?></dt>
				<dd><strong><?php echo esc_html( SI_VERSION ); ?></strong></dd>
				<dt><?php esc_html_e( 'Newest version', 'store-insights' ); ?></dt>
				<dd>
					<?php
					if ( ! $url ) {
						echo '<span class="si-muted">' . esc_html__( 'Updates are off.', 'store-insights' ) . '</span>';
					} elseif ( $err && ( ! is_array( $m ) || ! $m ) ) {
						echo '<span class="si-error">' . esc_html__( 'The check failed:', 'store-insights' ) . ' ' . esc_html( $err['msg'] ) . '</span>';
					} elseif ( is_array( $m ) && ! empty( $m['version'] ) ) {
						if ( version_compare( $m['version'], SI_VERSION, '>' ) ) {
							echo '<span class="si-shield-tag is-blocked">' . esc_html( $m['version'] ) . '</span> ';
							if ( current_user_can( 'update_plugins' ) ) {
								$file = plugin_basename( SI_FILE );
								$bg = 0 === strpos( get_user_locale(), 'bg' );
								$return = self::url( array( 'tab' => 'settings', 'section' => 'changelog' ) );
								$fallback = wp_nonce_url( self_admin_url( 'update.php?action=upgrade-plugin&plugin=' . rawurlencode( $file ) ), 'upgrade-plugin_' . $file );
								?>
								<button type="button" class="button button-primary si-install-update"
									data-plugin="<?php echo esc_attr( $file ); ?>"
									data-slug="<?php echo esc_attr( dirname( $file ) ); ?>"
									data-nonce="<?php echo esc_attr( wp_create_nonce( 'updates' ) ); ?>"
									data-return="<?php echo esc_url( $return ); ?>"
									data-progress="<?php echo esc_attr( $bg ? 'Обновяване…' : 'Updating…' ); ?>"
									data-failed="<?php echo esc_attr( $bg ? 'Обновяването не е потвърдено. Провери версията отново.' : 'Update not confirmed. Check the version again.' ); ?>"
								><?php echo esc_html( $bg ? 'Обнови сега' : 'Update now' ); ?></button>
								<span class="si-update-feedback" role="status"></span>
								<a class="si-update-fallback" hidden href="<?php echo esc_url( $fallback ); ?>"><?php echo esc_html( $bg ? 'Продължи през WordPress' : 'Continue with WordPress' ); ?></a>
								<?php
							}
						} else {
							echo '<span class="si-shield-tag is-safe">✓ ' . esc_html__( 'You have the latest version', 'store-insights' ) . '</span>';
						}
						echo ' <span class="si-muted">· ' . esc_html( sprintf( /* translators: %s: time */ __( 'checked %s ago', 'store-insights' ), human_time_diff( (int) $m['checked'] ) ) ) . '</span>';
					} else {
						echo '<span class="si-muted">' . esc_html__( 'Not checked yet – press “Check now”.', 'store-insights' ) . '</span>';
					}
					?>
				</dd>
				<dt><?php esc_html_e( 'Automatic updates', 'store-insights' ); ?></dt>
				<dd><?php echo $auto ? '<span class="si-shield-tag is-safe">' . esc_html__( 'On', 'store-insights' ) . '</span>' : esc_html__( 'Off', 'store-insights' ) . ' – <a href="' . esc_url( admin_url( 'plugins.php' ) ) . '">' . esc_html__( 'turn on in “Plugins” → “Enable auto-updates”', 'store-insights' ) . '</a>'; ?></dd>
			</dl>
		</div>
		<?php
	}

	private static function section_changelog() {
		self::update_status_panel();
		self::update_check_form( 'changelog' );
		$labels = SI_Changelog::labels();
		echo __( '<p class="si-muted">All changes by version. The newest is at the top.</p><div class="si-changelog">', 'store-insights' );
		foreach ( SI_Changelog::entries() as $ver => $e ) {
			$current = SI_VERSION === $ver;
			echo '<article class="si-release' . ( $current ? ' is-current' : '' ) . '"><header><span class="si-release-ver">v' . esc_html( $ver ) . '</span><h3>' . esc_html( $e['title'] ) . '</h3>' . ( $current ? __( '<span class="si-release-badge">installed</span>', 'store-insights' ) : '' ) . '</header><ul>';
			foreach ( $e['items'] as $it ) {
				printf(
					'<li><span class="si-cl-tag si-cl-%s">%s</span>%s</li>',
					esc_attr( $it[0] ),
					esc_html( $labels[ $it[0] ] ?? $it[0] ),
					esc_html( $it[1] )
				);
			}
			echo '</ul></article>';
		}
		echo '</div>';
	}

	private static function hour_select( $name, $value ) {
		$out = '<select name="' . esc_attr( $name ) . '">';
		for ( $h = 0; $h < 24; $h++ ) {
			$out .= sprintf( '<option value="%d"%s>%02d:00</option>', $h, selected( (int) $value, $h, false ), $h );
		}
		return $out . '</select>';
	}

	private static function section_rules( $s ) {
		$currency = get_woocommerce_currency_symbol();
		?>
		<h2><?php echo wp_kses_post( __( 'Abandonment and recovery', 'store-insights' ) ); ?></h2>
		<table class="form-table" role="presentation">
			<tr><th scope="row"><label for="si-abandon"><?php echo wp_kses_post( __( 'Abandoned after', 'store-insights' ) ); ?></label></th><td><input id="si-abandon" type="number" min="5" name="si[abandon_minutes]" value="<?php echo (int) $s['abandon_minutes']; ?>" class="small-text"> <?php echo wp_kses_post( __( 'minutes without activity', 'store-insights' ) ); ?></td></tr>
			<tr><th scope="row"><label for="si-lost"><?php echo wp_kses_post( __( 'Lost after', 'store-insights' ) ); ?></label></th><td><input id="si-lost" type="number" min="1" name="si[lost_after_days]" value="<?php echo (int) $s['lost_after_days']; ?>" class="small-text"> <?php echo wp_kses_post( __( 'days', 'store-insights' ) ); ?></td></tr>
			<tr><th scope="row"><label for="si-restore"><?php echo wp_kses_post( __( 'The button in the email leads to', 'store-insights' ) ); ?></label></th><td>
				<select id="si-restore" name="si[restore_to]">
					<option value="checkout" <?php selected( $s['restore_to'], 'checkout' ); ?>><?php echo wp_kses_post( __( 'Checkout (faster completion)', 'store-insights' ) ); ?></option>
					<option value="cart" <?php selected( $s['restore_to'], 'cart' ); ?>><?php echo wp_kses_post( __( 'Cart (the customer can change the products)', 'store-insights' ) ); ?></option>
				</select>
			</td></tr>
		</table>

		<h2><?php echo wp_kses_post( __( 'Whom and when to email', 'store-insights' ) ); ?></h2>
		<table class="form-table" role="presentation">
			<tr><th scope="row"><label for="si-min"><?php echo wp_kses_post( __( 'Minimum cart value', 'store-insights' ) ); ?></label></th><td><input id="si-min" type="number" min="0" step="0.01" name="si[min_cart_total]" value="<?php echo esc_attr( $s['min_cart_total'] ); ?>" class="small-text"> <?php echo esc_html( $currency ); ?><p class="description"><?php echo wp_kses_post( __( 'Below this amount we do not send emails. 0 = all carts.', 'store-insights' ) ); ?></p></td></tr>
			<tr><th scope="row"><label for="si-freq"><?php echo wp_kses_post( __( 'Frequency', 'store-insights' ) ); ?></label></th><td><?php echo wp_kses_post( __( 'At most one series per customer per', 'store-insights' ) ); ?> <input id="si-freq" type="number" min="0" name="si[frequency_days]" value="<?php echo (int) $s['frequency_days']; ?>" class="small-text"> <?php echo wp_kses_post( __( 'days', 'store-insights' ) ); ?><p class="description"><?php echo wp_kses_post( __( 'Protects regular visitors from too many emails. 0 = no limit.', 'store-insights' ) ); ?></p></td></tr>
			<tr><th scope="row"><?php echo wp_kses_post( __( 'Quiet hours', 'store-insights' ) ); ?></th><td><?php echo wp_kses_post( __( 'Do not send from', 'store-insights' ) ); ?> <?php echo self::hour_select( 'si[quiet_start]', $s['quiet_start'] ); // phpcs:ignore ?> <?php echo wp_kses_post( __( 'to', 'store-insights' ) ); ?> <?php echo self::hour_select( 'si[quiet_end]', $s['quiet_end'] ); // phpcs:ignore ?><p class="description"><?php echo wp_kses_post( __( 'Emails wait until the window ends. Same hours = off. Time zone:', 'store-insights' ) ); ?> <?php echo esc_html( wp_timezone_string() ); ?>.</p></td></tr>
			<tr><th scope="row"><?php echo wp_kses_post( __( 'No emails to roles', 'store-insights' ) ); ?></th><td>
				<?php foreach ( wp_roles()->get_names() as $role => $name ) : ?>
					<label class="si-inline"><input type="checkbox" name="si[exclude_roles][]" value="<?php echo esc_attr( $role ); ?>" <?php checked( in_array( $role, $s['exclude_roles'], true ) ); ?>> <?php echo esc_html( translate_user_role( $name ) ); ?></label>
				<?php endforeach; ?>
				<p class="description"><?php echo wp_kses_post( __( 'E.g. wholesalers or staff. Applies to registered customers.', 'store-insights' ) ); ?></p>
			</td></tr>
		</table>

		<h2><?php echo wp_kses_post( __( 'Coupons', 'store-insights' ) ); ?></h2>
		<p class="description"><?php echo wp_kses_post( __( 'The type and size of the discount are chosen for each step in “Emails”. Here are the general conditions for all coupons.', 'store-insights' ) ); ?></p>
		<table class="form-table" role="presentation">
			<tr><th scope="row"><label for="si-prefix"><?php echo wp_kses_post( __( 'Code prefix', 'store-insights' ) ); ?></label></th><td><input id="si-prefix" type="text" name="si[coupon_prefix]" value="<?php echo esc_attr( $s['coupon_prefix'] ); ?>" class="regular-text" maxlength="20"><p class="description"><?php echo wp_kses_post( __( 'For example', 'store-insights' ) ); ?> <code>izot-</code> <?php echo wp_kses_post( __( 'gives codes like IZOT-K7M2QX9A.', 'store-insights' ) ); ?></p></td></tr>
			<tr><th scope="row"><label for="si-cmin"><?php echo wp_kses_post( __( 'Coupon only over', 'store-insights' ) ); ?></label></th><td><input id="si-cmin" type="number" min="0" step="0.01" name="si[coupon_min_total]" value="<?php echo esc_attr( $s['coupon_min_total'] ); ?>" class="small-text"> <?php echo esc_html( $currency ); ?><p class="description"><?php echo wp_kses_post( __( 'Below this value the emails go without a coupon.', 'store-insights' ) ); ?></p></td></tr>
			<tr><th scope="row"><?php echo wp_kses_post( __( 'Conditions', 'store-insights' ) ); ?></th><td>
				<label><input type="checkbox" name="si[coupon_individual]" value="1" <?php checked( $s['coupon_individual'] ); ?>> <?php echo wp_kses_post( __( 'Cannot be combined with other coupons', 'store-insights' ) ); ?></label><br>
				<label><input type="checkbox" name="si[coupon_exclude_sale]" value="1" <?php checked( $s['coupon_exclude_sale'] ); ?>> <?php echo wp_kses_post( __( 'Not valid for products on sale', 'store-insights' ) ); ?></label>
				<p class="description"><?php echo wp_kses_post( __( 'Each coupon is single-use and valid only for the customer’s email.', 'store-insights' ) ); ?></p>
			</td></tr>
		</table>

		<h2><?php echo wp_kses_post( __( 'Notification to the shop', 'store-insights' ) ); ?></h2>
		<table class="form-table" role="presentation">
			<tr><th scope="row"><label for="si-nmin"><?php echo wp_kses_post( __( 'Notify me about carts over', 'store-insights' ) ); ?></label></th><td><input id="si-nmin" type="number" min="0" step="0.01" name="si[admin_notify_min]" value="<?php echo esc_attr( $s['admin_notify_min'] ); ?>" class="small-text"> <?php echo esc_html( $currency ); ?><p class="description"><?php echo wp_kses_post( __( 'Useful for calling personally about a big order. 0 = off.', 'store-insights' ) ); ?></p></td></tr>
			<tr><th scope="row"><label for="si-nmail"><?php echo wp_kses_post( __( 'Send to', 'store-insights' ) ); ?></label></th><td><input id="si-nmail" type="email" name="si[admin_notify_email]" value="<?php echo esc_attr( $s['admin_notify_email'] ); ?>" class="regular-text" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>"></td></tr>
		</table>
		<?php
	}

	private static function section_emails( $s ) {
		$chips = array(
			'{greeting}'       => __( 'Greeting', 'store-insights' ),
			'{first_name}'     => __( 'Name', 'store-insights' ),
			'{site_name}'      => __( 'Shop', 'store-insights' ),
			'{cart_items}'     => __( 'Products', 'store-insights' ),
			'{cart_total}'     => __( 'Amount', 'store-insights' ),
			'{recover_button}' => __( 'Button', 'store-insights' ),
			'{recover_url}'    => __( 'Link to the cart', 'store-insights' ),
			'{coupon_block}'   => __( 'Coupon', 'store-insights' ),
			'{coupon_code}'    => __( 'Code', 'store-insights' ),
			'{coupon_amount}'  => __( 'Discount', 'store-insights' ),
			'{coupon_expires}' => __( 'Valid until', 'store-insights' ),
		);
		echo __( '<p class="description si-lead">Write the emails as in the post editor: formatting, colours, images and links. The buttons above the editor insert data for the specific customer. “Preview” shows the email exactly as the customer will receive it. The unsubscribe link is added automatically.</p>', 'store-insights' );

		foreach ( $s['steps'] as $i => $st ) {
			$p  = 'si[steps][' . (int) $i . ']';
			$id = 'si_body_' . (int) $i;
			echo '<section class="si-step' . ( $st['enabled'] ? '' : ' is-off' ) . '">';
			echo '<header class="si-step-head"><h3>' . esc_html( self::step_name( $i ) ) . '</h3>';
			echo '<label><input type="checkbox" class="si-step-toggle" name="' . esc_attr( $p . '[enabled]' ) . '" value="1" ' . checked( $st['enabled'], 1, false ) . __( '> Enabled</label></header>', 'store-insights' );

			echo '<div class="si-step-grid">';
			echo __( '<label>Send after<span><input type="number" min="0.25" step="0.25" name="', 'store-insights' ) . esc_attr( $p . '[delay_hours]' ) . '" value="' . esc_attr( $st['delay_hours'] ) . __( '" class="small-text"> hours</span></label>', 'store-insights' );
			echo __( '<label>Coupon<span><select data-field="coupon_type" name="', 'store-insights' ) . esc_attr( $p . '[coupon_type]' ) . '">';
			foreach ( self::coupon_types() as $k => $label ) {
				echo '<option value="' . esc_attr( $k ) . '"' . selected( $st['coupon_type'], $k, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select></span></label>';
			echo __( '<label class="si-amount">Size<span><input type="number" min="0" step="0.01" data-field="coupon_amount" name="', 'store-insights' ) . esc_attr( $p . '[coupon_amount]' ) . '" value="' . esc_attr( $st['coupon_amount'] ) . '" class="small-text"> <em class="si-unit"></em></span></label>';
			echo __( '<label class="si-days">Valid<span><input type="number" min="1" data-field="coupon_days" name="', 'store-insights' ) . esc_attr( $p . '[coupon_days]' ) . '" value="' . esc_attr( $st['coupon_days'] ) . __( '" class="small-text"> days</span></label>', 'store-insights' );
			echo '</div>';

			echo __( '<p><label>Email subject<input type="text" class="large-text" data-field="subject" name="', 'store-insights' ) . esc_attr( $p . '[subject]' ) . '" value="' . esc_attr( $st['subject'] ) . '"></label></p>';
			echo __( '<p><label>Heading in the email<input type="text" class="large-text" data-field="heading" name="', 'store-insights' ) . esc_attr( $p . '[heading]' ) . '" value="' . esc_attr( $st['heading'] ) . '"></label></p>';

			echo __( '<div class="si-chips" role="group" aria-label="Insert data"><span>Insert:</span>', 'store-insights' );
			foreach ( $chips as $token => $label ) {
				printf( '<button type="button" class="button button-small" data-si-insert="%s" data-target="%s" title="%s">%s</button>', esc_attr( $token ), esc_attr( $id ), esc_attr( $token ), esc_html( $label ) );
			}
			echo '</div>';

			wp_editor( $st['body'], $id, array(
				'textarea_name' => $p . '[body]',
				'textarea_rows' => 14,
				'media_buttons' => true,
				'teeny'         => false,
				'quicktags'     => true,
				'tinymce'       => array(
					'toolbar1'      => 'formatselect,fontsizeselect,bold,italic,underline,forecolor,backcolor,alignleft,aligncenter,alignright,bullist,numlist,link,unlink,hr,removeformat,undo,redo',
					'toolbar2'      => '',
					'fontsize_formats' => '12px 14px 16px 18px 22px 28px',
				),
			) );

			echo '<p class="si-step-actions"><button type="button" class="button si-preview" data-step="' . (int) $i . __( '">Email preview</button></p>', 'store-insights' );
			echo '</section>';
		}

		echo __( '<div class="si-modal" hidden><div class="si-modal-box" role="dialog" aria-modal="true" aria-label="Email preview">', 'store-insights' )
			. __( '<div class="si-modal-head"><span class="si-modal-subject"></span><button type="button" class="button si-modal-close">Close</button></div>', 'store-insights' )
			. __( '<iframe class="si-modal-frame" title="Email preview"></iframe></div></div>', 'store-insights' );
	}

	private static function section_sending( $s ) {
		$base = get_option( 'woocommerce_email_base_color', '#7f54b3' );
		?>
		<h2><?php echo wp_kses_post( __( 'Sender', 'store-insights' ) ); ?></h2>
		<table class="form-table" role="presentation">
			<tr><th scope="row"><label for="si-fname"><?php echo wp_kses_post( __( 'Sender name', 'store-insights' ) ); ?></label></th><td><input id="si-fname" type="text" name="si[from_name]" value="<?php echo esc_attr( $s['from_name'] ); ?>" class="regular-text" placeholder="<?php echo esc_attr( get_option( 'woocommerce_email_from_name' ) ); ?>"><p class="description"><?php echo wp_kses_post( __( 'Empty = as in the WooCommerce settings. A personal name (“Maria from IZOT”) is often opened more.', 'store-insights' ) ); ?></p></td></tr>
			<tr><th scope="row"><label for="si-fmail"><?php echo wp_kses_post( __( 'Sender email', 'store-insights' ) ); ?></label></th><td><input id="si-fmail" type="email" name="si[from_email]" value="<?php echo esc_attr( $s['from_email'] ); ?>" class="regular-text" placeholder="<?php echo esc_attr( get_option( 'woocommerce_email_from_address' ) ); ?>"><p class="description"><?php echo wp_kses_post( __( 'Must be from the site’s domain, otherwise emails go to spam.', 'store-insights' ) ); ?></p></td></tr>
			<tr><th scope="row"><label for="si-reply"><?php echo wp_kses_post( __( 'Replies go to', 'store-insights' ) ); ?></label></th><td><input id="si-reply" type="email" name="si[reply_to]" value="<?php echo esc_attr( $s['reply_to'] ); ?>" class="regular-text"><p class="description"><?php echo wp_kses_post( __( 'Where you will receive customer replies. Empty = the sender address.', 'store-insights' ) ); ?></p></td></tr>
		</table>

		<h2><?php echo wp_kses_post( __( 'Design', 'store-insights' ) ); ?></h2>
		<table class="form-table" role="presentation">
			<tr><th scope="row"><label for="si-btext"><?php echo wp_kses_post( __( 'Button text', 'store-insights' ) ); ?></label></th><td><input id="si-btext" type="text" name="si[button_text]" value="<?php echo esc_attr( $s['button_text'] ); ?>" class="regular-text"></td></tr>
			<tr><th scope="row"><label for="si-bcolor"><?php echo wp_kses_post( __( 'Button colour', 'store-insights' ) ); ?></label></th><td><input id="si-bcolor" type="color" name="si[button_color]" value="<?php echo esc_attr( $s['button_color'] ? $s['button_color'] : $base ); ?>"> <label><input type="checkbox" name="si[button_color_default]" value="1" <?php checked( '' === $s['button_color'] ); ?>> <?php echo wp_kses_post( __( 'like the main colour of WooCommerce emails', 'store-insights' ) ); ?></label></td></tr>
			<tr><th scope="row"><label for="si-footer"><?php echo wp_kses_post( __( 'Text below the email', 'store-insights' ) ); ?></label></th><td><input id="si-footer" type="text" name="si[footer_note]" value="<?php echo esc_attr( $s['footer_note'] ); ?>" class="large-text"><p class="description"><?php echo wp_kses_post( __( 'The unsubscribe link is added after it automatically. You can use', 'store-insights' ) ); ?> <code>{site_name}</code>.</p></td></tr>
		</table>
		<p><?php echo wp_kses_post( __( 'The logo, background colours and font come from', 'store-insights' ) ); ?> <a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-settings&tab=email' ) ); ?>"><?php echo wp_kses_post( __( 'WooCommerce → Settings → Emails', 'store-insights' ) ); ?></a><?php echo wp_kses_post( __( ', so the emails look like the rest of the shop’s emails.', 'store-insights' ) ); ?></p>
		<?php
	}

	private static function section_tracking( $s ) {
		$cf = ! empty( $_SERVER['HTTP_CF_IPCOUNTRY'] );
		$mm = (bool) get_option( 'woocommerce_maxmind_geolocation_settings' ) && ! empty( get_option( 'woocommerce_maxmind_geolocation_settings' )['license_key'] );
		?>
		<h2><?php echo wp_kses_post( __( 'Geolocation', 'store-insights' ) ); ?></h2>
		<table class="form-table" role="presentation">
			<tr><th scope="row"><?php echo wp_kses_post( __( 'Determining the location', 'store-insights' ) ); ?></th><td>
				<label class="si-radio"><input type="radio" name="si[geo_provider]" value="auto" <?php checked( $s['geo_provider'], 'auto' ); ?>> <strong><?php echo wp_kses_post( __( 'Automatic', 'store-insights' ) ); ?></strong> <?php echo wp_kses_post( __( '– Cloudflare if the site is behind it, otherwise WooCommerce geolocation. Gives the country; the city only with Cloudflare “visitor location headers”.', 'store-insights' ) ); ?></label>
				<label class="si-radio"><input type="radio" name="si[geo_provider]" value="ipinfo" <?php checked( $s['geo_provider'], 'ipinfo' ); ?>> <strong>ipinfo.io</strong> <?php echo wp_kses_post( __( '– with the free account (IPinfo Lite) gives the country without limits; city and region with a paid plan. One request per visit.', 'store-insights' ) ); ?></label>
				<label class="si-radio"><input type="radio" name="si[geo_provider]" value="off" <?php checked( $s['geo_provider'], 'off' ); ?>> <?php echo wp_kses_post( __( 'Off', 'store-insights' ) ); ?></label>
			</td></tr>
			<tr><th scope="row"><label for="si-geo-token"><?php echo wp_kses_post( __( 'ipinfo.io token', 'store-insights' ) ); ?></label></th><td><input id="si-geo-token" type="text" name="si[geo_token]" value="<?php echo esc_attr( $s['geo_token'] ); ?>" class="regular-text" autocomplete="off" spellcheck="false">
				<p class="description"><?php echo wp_kses_post( __( 'Paste the token or the whole address from the ipinfo dashboard (e.g.', 'store-insights' ) ); ?> <code>https://api.ipinfo.io/lite/8.8.8.8?token=…</code><?php echo wp_kses_post( __( ') – the plugin will take the token itself.', 'store-insights' ) ); ?></p>
				<?php
				$ii = get_option( 'si_ipinfo_mode', array() );
				if ( $s['geo_token'] && 'ipinfo' === $s['geo_provider'] && $ii ) {
					if ( ! empty( $ii['error'] ) ) {
						echo '<p class="si-error">' . esc_html( $ii['error'] ) . '</p>';
					} elseif ( ! empty( $ii['mode'] ) ) {
						echo __( '<p class="si-ok">✓ The token works: ', 'store-insights' ) . esc_html( SI_Geo::ipinfo_modes()[ $ii['mode'] ] ?? $ii['mode'] ) . '.</p>';
						if ( 'lite' === $ii['mode'] ) {
							echo __( '<p class="description">For cities: a paid ipinfo plan or Cloudflare with “visitor location headers”. The IPinfo Lite terms require mentioning IPinfo on the site (e.g. in the privacy policy: “IP address data by IPinfo”).</p>', 'store-insights' );
						}
					}
				}
				?>
			</td></tr>
			<tr><th scope="row"><?php echo wp_kses_post( _x( 'Status', 'stock state', 'store-insights' ) ); ?></th><td>
				<p><?php echo $cf ? __( '✅ The site is behind Cloudflare – the country comes directly from it.', 'store-insights' ) : __( '— The site is not behind Cloudflare.', 'store-insights' ); ?></p>
				<p><?php echo $mm ? __( '✅ MaxMind is configured in WooCommerce.', 'store-insights' ) : __( '— MaxMind is not configured in WooCommerce (optional: WooCommerce → Settings → Integrations).', 'store-insights' ); ?></p>
			</td></tr>
		</table>
		<h2><?php echo wp_kses_post( __( 'IP addresses', 'store-insights' ) ); ?></h2>
		<table class="form-table" role="presentation">
			<tr><th scope="row"><?php echo wp_kses_post( __( 'Storing the IP address', 'store-insights' ) ); ?></th><td>
				<label class="si-radio"><input type="radio" name="si[ip_mode]" value="full" <?php checked( $s['ip_mode'], 'full' ); ?>> <strong><?php echo wp_kses_post( __( 'The full address', 'store-insights' ) ); ?></strong> <?php echo wp_kses_post( __( '– visible in the profile and in “Live”, and can be blocked with one click.', 'store-insights' ) ); ?></label>
				<label class="si-radio"><input type="radio" name="si[ip_mode]" value="masked" <?php checked( $s['ip_mode'], 'masked' ); ?>> <strong><?php echo wp_kses_post( __( 'Masked', 'store-insights' ) ); ?></strong> <?php echo wp_kses_post( __( '– without the last part (95.87.10.0). Better for privacy, but does not allow blocking the exact address.', 'store-insights' ) ); ?></label>
				<label class="si-radio"><input type="radio" name="si[ip_mode]" value="off" <?php checked( $s['ip_mode'], 'off' ); ?>> <?php echo wp_kses_post( __( 'Do not store IP addresses', 'store-insights' ) ); ?></label>
			</td></tr>
			<tr><th scope="row"><label for="si-ip-days"><?php echo wp_kses_post( __( 'Keep IP addresses for', 'store-insights' ) ); ?></label></th><td><input id="si-ip-days" type="number" min="1" name="si[ip_retention_days]" value="<?php echo (int) $s['ip_retention_days']; ?>" class="small-text"> <?php echo wp_kses_post( __( 'days', 'store-insights' ) ); ?><p class="description"><?php echo wp_kses_post( __( 'After that the IP address is deleted automatically, while the visit stays in the statistics.', 'store-insights' ) ); ?></p></td></tr>
		</table>
		<p class="description si-lead"><?php echo wp_kses_post( __( 'The IP address is personal data under the GDPR. State in your privacy policy that you keep it for statistics and site protection, and for how long.', 'store-insights' ) ); ?></p>

		<p class="description si-lead"><?php echo wp_kses_post( __( 'Geolocation: country, region and city are kept. With ipinfo.io the IP address is sent to them for the lookup, so list them as a data processor in your privacy policy.', 'store-insights' ) ); ?></p>

		<h2><?php echo wp_kses_post( __( 'Statistics', 'store-insights' ) ); ?></h2>
		<table class="form-table" role="presentation">
			<tr><th scope="row"><?php echo wp_kses_post( __( 'Administrators', 'store-insights' ) ); ?></th><td><label><input type="checkbox" name="si[exclude_admins]" value="1" <?php checked( $s['exclude_admins'] ); ?>> <?php echo wp_kses_post( __( 'Do not count visits by administrators and shop managers', 'store-insights' ) ); ?></label></td></tr>
			<tr><th scope="row"><label for="si-ret"><?php echo wp_kses_post( __( 'Keep visits for', 'store-insights' ) ); ?></label></th><td><input id="si-ret" type="number" min="30" name="si[retention_days]" value="<?php echo (int) $s['retention_days']; ?>" class="small-text"> <?php echo wp_kses_post( __( 'days', 'store-insights' ) ); ?></td></tr>
		</table>
		<?php
	}

	private static function section_search( $s ) {
		$cred  = SI_GSC::credentials();
		$st    = get_option( 'si_gsc_status', array() );
		$sites = $cred ? SI_GSC::sites() : array();
		?>
		<div class="si-callout">
			<p><strong><?php echo wp_kses_post( __( 'Why it is needed:', 'store-insights' ) ); ?></strong> <?php echo wp_kses_post( __( 'Google does not pass the keyword with the visit itself. Search Console is the only place where Google shows which words people find you by. After connecting, the keywords appear in “Sources”, and for each visitor from Google – the likely words they came with.', 'store-insights' ) ); ?></p>
		</div>

		<?php if ( ! $cred ) : ?>
			<h2><?php echo wp_kses_post( __( 'Connecting (about 10 minutes, one-time)', 'store-insights' ) ); ?></h2>
			<ol class="si-steps">
				<li><?php echo wp_kses_post( __( 'Open', 'store-insights' ) ); ?> <a href="https://console.cloud.google.com/" target="_blank" rel="noopener">Google Cloud Console</a> <?php echo wp_kses_post( __( 'and create a project (e.g. “IZOT Insights”).', 'store-insights' ) ); ?></li>
				<li><?php echo wp_kses_post( __( 'In “APIs &amp; Services → Library” search for', 'store-insights' ) ); ?> <strong>Google Search Console API</strong> <?php echo wp_kses_post( __( 'and press “Enable”.', 'store-insights' ) ); ?></li>
				<li><?php echo wp_kses_post( __( 'In “IAM &amp; Admin → Service Accounts” create a service account. No role is needed.', 'store-insights' ) ); ?></li>
				<li><?php echo wp_kses_post( __( 'Open it → “Keys” → “Add key” → “Create new key” →', 'store-insights' ) ); ?> <strong>JSON</strong><?php echo wp_kses_post( __( '. The file downloads to your computer.', 'store-insights' ) ); ?></li>
				<li><?php echo wp_kses_post( __( 'In', 'store-insights' ) ); ?> <a href="https://search.google.com/search-console" target="_blank" rel="noopener">Search Console</a> <?php echo wp_kses_post( __( '→ “Settings → Users and permissions” add the service account email (ending in', 'store-insights' ) ); ?> <code>iam.gserviceaccount.com</code><?php echo wp_kses_post( __( ') with “Restricted” permission.', 'store-insights' ) ); ?></li>
				<li><?php echo wp_kses_post( __( 'Upload the downloaded JSON file below and press “Connect”.', 'store-insights' ) ); ?></li>
			</ol>
			<table class="form-table" role="presentation">
				<tr><th scope="row"><label for="si-gsc-file"><?php echo wp_kses_post( __( 'JSON key', 'store-insights' ) ); ?></label></th><td>
					<?php self::key_drop_zone(); ?>
				</td></tr>
			</table>
		<?php else : ?>
			<h2><?php echo wp_kses_post( __( 'Connection', 'store-insights' ) ); ?></h2>
			<table class="form-table" role="presentation">
				<tr><th scope="row">Service account</th><td><code><?php echo esc_html( $cred['client_email'] ); ?></code><br><label><input type="checkbox" name="si[gsc_disconnect]" value="1"> <?php echo wp_kses_post( __( 'Disconnect and delete the key', 'store-insights' ) ); ?></label>
					<details class="si-paste"><summary><?php echo wp_kses_post( __( 'Replace the key with a new JSON file', 'store-insights' ) ); ?></summary><?php self::key_drop_zone( false ); ?></details>
				</td></tr>
				<tr><th scope="row"><label for="si-gsc-prop"><?php echo wp_kses_post( __( 'Search Console property', 'store-insights' ) ); ?></label></th><td>
					<?php if ( is_wp_error( $sites ) ) : ?>
						<p class="si-error"><?php echo esc_html( $sites->get_error_message() ); ?></p>
						<input id="si-gsc-prop" type="text" name="si[gsc_property]" value="<?php echo esc_attr( $s['gsc_property'] ); ?>" class="regular-text" placeholder="sc-domain:izot.bg">
					<?php elseif ( ! $sites ) : ?>
						<p class="si-error"><?php echo wp_kses_post( __( 'The key works, but has no access to any property. Add', 'store-insights' ) ); ?> <code><?php echo esc_html( $cred['client_email'] ); ?></code> <?php echo wp_kses_post( __( 'as a user in Search Console and reload the page in a minute.', 'store-insights' ) ); ?></p>
						<input type="hidden" name="si[gsc_property]" value="">
					<?php else : ?>
						<select id="si-gsc-prop" name="si[gsc_property]">
							<option value=""><?php echo wp_kses_post( __( '— choose —', 'store-insights' ) ); ?></option>
							<?php foreach ( $sites as $site ) : ?>
								<option value="<?php echo esc_attr( $site ); ?>" <?php selected( $s['gsc_property'], $site ); ?>><?php echo esc_html( 0 === strpos( $site, 'sc-domain:' ) ? substr( $site, 10 ) . __( ' (the whole domain)', 'store-insights' ) : $site ); ?></option>
							<?php endforeach; ?>
						</select>
					<?php endif; ?>
				</td></tr>
				<tr><th scope="row"><?php echo wp_kses_post( _x( 'Status', 'stock state', 'store-insights' ) ); ?></th><td>
					<?php
					if ( ! empty( $st['error'] ) ) {
						echo '<span class="si-error">' . esc_html( $st['error'] ) . '</span>';
					} elseif ( ! empty( $st['time'] ) ) {
						echo __( '✅ Last download ', 'store-insights' ) . esc_html( human_time_diff( $st['time'] ) ) . ' – ' . esc_html( self::n( $st['rows'] ) ) . __( ' rows.', 'store-insights' );
					} else {
						echo $s['gsc_property'] ? __( 'The first download will happen within a few minutes (or press “Download now”).', 'store-insights' ) : __( 'Choose a property and save.', 'store-insights' );
					}
					?>
				</td></tr>
			</table>
		<?php endif; ?>
		<?php
		?>
		<table class="form-table" role="presentation">
			<tr><th scope="row"><label for="si-gsc-brand"><?php esc_html_e( 'Brand words', 'store-insights' ); ?></label></th>
			<td><input id="si-gsc-brand" type="text" name="si[gsc_brand]" value="<?php echo esc_attr( $s['gsc_brand'] ); ?>" class="regular-text" placeholder="izot, изот">
			<p class="description"><?php esc_html_e( 'Separated by commas. Searches containing them come from people who already know the shop – “Keywords” shows them separately from the searches that bring new people.', 'store-insights' ); ?></p></td></tr>
		</table>
		<?php
	}

	/** Поле за качване на JSON ключа: избор или влачене на файл, проверка в браузъра, ръчно поставяне като резервен вариант. */
	private static function key_drop_zone( $with_paste = true ) {
		?>
		<label class="si-drop" for="si-gsc-file">
			<input type="file" id="si-gsc-file" name="si_gsc_file" accept=".json,application/json" class="si-drop-input">
			<span class="dashicons dashicons-upload si-drop-icon" aria-hidden="true"></span>
			<span class="si-drop-title"><?php echo wp_kses_post( __( 'Choose the JSON file or drop it here', 'store-insights' ) ); ?></span>
			<span class="si-drop-sub"><?php echo wp_kses_post( __( 'The file Google downloaded in step 4 – e.g.', 'store-insights' ) ); ?> <code>izot-insights-1a2b3c4d5e6f.json</code></span>
			<span class="si-drop-status" aria-live="polite"></span>
		</label>
		<?php if ( $with_paste ) : ?>
			<details class="si-paste">
				<summary><?php echo wp_kses_post( __( 'or paste the contents manually', 'store-insights' ) ); ?></summary>
				<textarea id="si-gsc-key" name="si[gsc_key]" rows="6" class="large-text code" placeholder='{"type": "service_account", "client_email": "...", "private_key": "..."}' autocomplete="off"></textarea>
			</details>
		<?php endif; ?>
		<p class="description"><?php echo wp_kses_post( __( 'The key only gives read access to the Search Console data. The file is not saved on the server and does not go to the media library – it is read once and the contents are kept in the site database.', 'store-insights' ) ); ?></p>
		<?php
	}

	/**
	 * Чете качения JSON ключ. Връща съдържанието, '' ако няма файл, или false при проблем.
	 * Нарочно не ползваме wp_handle_upload – ключът не бива да остава като публичен файл в uploads.
	 */
	private static function read_uploaded_key() {
		if ( empty( $_FILES['si_gsc_file'] ) || ! is_array( $_FILES['si_gsc_file'] ) ) {
			return '';
		}
		$f = $_FILES['si_gsc_file']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( UPLOAD_ERR_NO_FILE === (int) $f['error'] ) {
			return '';
		}
		if ( UPLOAD_ERR_OK !== (int) $f['error'] || (int) $f['size'] > 20 * KB_IN_BYTES || ! is_uploaded_file( $f['tmp_name'] ) ) {
			return false;
		}
		$content = file_get_contents( $f['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return is_string( $content ) ? $content : false;
	}

	/** Pair with a phone: a one-time QR code that opens the mobile app already logged in. */
	private static function section_phone() {
		$uid     = get_current_user_id();
		$devices = SI_App::devices( $uid );
		if ( isset( $_GET['si_revoked'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'The phone was disconnected.', 'store-insights' ) . '</p></div>';
		}
		?>
		<div class="si-pair">
			<div class="si-pair-steps">
				<ol>
					<li><?php esc_html_e( 'Open the camera on your phone (or Google Lens) and point it at the code.', 'store-insights' ); ?></li>
					<li><?php esc_html_e( 'Tap the link that appears – the app opens already logged in, no password needed.', 'store-insights' ); ?></li>
					<li><?php esc_html_e( 'In Chrome choose “Install app” (or the button in the app) – the IZOT icon appears on the home screen.', 'store-insights' ); ?></li>
				</ol>
				<p class="si-pair-warn"><span class="dashicons dashicons-lock" aria-hidden="true"></span> <?php esc_html_e( 'The code logs in as you. It works once and only for 10 minutes – do not show it to others or send a photo of it.', 'store-insights' ); ?></p>
				<p class="description">
					<?php
					/* translators: %d: number of days */
					echo esc_html( sprintf( __( 'A paired phone stays logged in for %d days. You can disconnect it at any time below.', 'store-insights' ), SI_App::PAIR_DAYS ) );
					?>
					<?php esc_html_e( 'Without a code:', 'store-insights' ); ?> <code><?php echo esc_html( SI_App::url() ); ?></code>
				</p>
			</div>
			<div class="si-pair-card" data-si-pair data-nonce="<?php echo esc_attr( wp_create_nonce( 'si_pair' ) ); ?>" data-ajax="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>">
				<div class="si-pair-qr" aria-live="polite"><span class="si-muted"><?php esc_html_e( 'Creating the code…', 'store-insights' ); ?></span></div>
				<p class="si-pair-state" aria-live="polite"></p>
				<p><button type="button" class="button si-pair-new"><?php esc_html_e( 'New code', 'store-insights' ); ?></button></p>
			</div>
		</div>

		<h2><?php esc_html_e( 'Paired phones', 'store-insights' ); ?></h2>
		<?php
		$rows = array();
		foreach ( array_reverse( $devices ) as $d ) {
			$rows[] = array(
				'<span class="dashicons dashicons-smartphone" aria-hidden="true"></span> ' . esc_html( $d['ua'] ? $d['ua'] : __( 'Phone', 'store-insights' ) ),
				esc_html( wp_date( 'j M Y, H:i', (int) $d['at'] ) ),
				esc_html( wp_date( 'j M Y', (int) $d['exp'] ) ),
				'<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(' . esc_attr( wp_json_encode( __( 'Disconnect this phone? It will have to be paired again.', 'store-insights' ) ) ) . ')"><input type="hidden" name="action" value="si_pair_revoke"><input type="hidden" name="v" value="' . esc_attr( $d['v'] ) . '">' . wp_nonce_field( 'si_pair_revoke', '_wpnonce', true, false ) . '<button type="submit" class="button-link si-error">' . esc_html__( 'Disconnect', 'store-insights' ) . '</button></form>',
			);
		}
		self::table( array( __( 'Device', 'store-insights' ), __( 'Paired', 'store-insights' ), __( 'Logged in until', 'store-insights' ), '' ), $rows, __( 'No paired phones yet.', 'store-insights' ) );
		$t = array(
			'valid'   => __( 'Valid for %s', 'store-insights' ),
			'expired' => __( 'The code has expired.', 'store-insights' ),
			'waiting' => __( 'Waiting for the phone…', 'store-insights' ),
			'done'    => __( '✓ The phone is paired! You can close this page.', 'store-insights' ),
			'error'   => __( 'Could not create a code. Reload the page.', 'store-insights' ),
		);
		?>
		<script>
		(function () {
			var box = document.querySelector('[data-si-pair]'); if (!box || typeof qrcode !== 'function') return;
			var T = <?php echo wp_json_encode( $t, JSON_UNESCAPED_UNICODE ); ?>;
			var qrEl = box.querySelector('.si-pair-qr'), st = box.querySelector('.si-pair-state'), until = 0, tick = null, poll = null;
			function post(action) { var d = new FormData(); d.append('action', action); d.append('_ajax_nonce', box.dataset.nonce); return fetch(box.dataset.ajax, { method: 'POST', body: d, credentials: 'same-origin' }).then(function (r) { return r.json(); }); }
			function stop() { clearInterval(tick); clearInterval(poll); }
			function show() {
				var left = Math.max(0, Math.round((until - Date.now()) / 1000));
				if (!left) { stop(); qrEl.classList.add('is-expired'); st.textContent = T.expired; return; }
				st.textContent = T.valid.replace('%s', Math.floor(left / 60) + ':' + ('0' + left % 60).slice(-2)) + ' · ' + T.waiting;
			}
			function create() {
				stop(); qrEl.classList.remove('is-expired', 'is-done');
				post('si_pair_new').then(function (r) {
					if (!r || !r.success) throw 0;
					var q = qrcode(0, 'M'); q.addData(r.data.url); q.make();
					qrEl.innerHTML = q.createSvgTag({ cellSize: 6, margin: 2, scalable: true });
					qrEl.querySelector('svg').setAttribute('role', 'img');
					until = Date.now() + r.data.expires * 1000; show();
					tick = setInterval(show, 1000);
					poll = setInterval(function () {
						post('si_pair_status').then(function (s) {
							if (s && s.success && s.data.used) { stop(); qrEl.classList.add('is-done'); st.textContent = T.done; setTimeout(function () { location.reload(); }, 2500); }
						}).catch(function () {});
					}, 3000);
				}).catch(function () { st.textContent = T.error; });
			}
			box.querySelector('.si-pair-new').addEventListener('click', create);
			create();
		})();
		</script>
		<?php
	}

	public static function pair_ajax_new() {
		check_ajax_referer( 'si_pair' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error();
		}
		wp_send_json_success( SI_App::pair_new( get_current_user_id() ) );
	}

	public static function pair_ajax_status() {
		check_ajax_referer( 'si_pair' );
		wp_send_json_success( array( 'used' => current_user_can( 'manage_woocommerce' ) && SI_App::pair_status( get_current_user_id() ) ) );
	}

	public static function pair_revoke() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'store-insights' ) );
		}
		check_admin_referer( 'si_pair_revoke' );
		SI_App::revoke( get_current_user_id(), sanitize_text_field( wp_unslash( $_POST['v'] ?? '' ) ) );
		wp_safe_redirect( self::url( array( 'tab' => 'settings', 'section' => 'phone', 'si_revoked' => 1 ) ) );
		exit;
	}

	private static function section_feeds( $s ) {
		$feeds = array(
			'pazaruvaj' => array(
				'Pazaruvaj.com',
				__( 'The largest Bulgarian price-comparison site (format of the Árukereső / Compari / Pazaruvaj group).', 'store-insights' ),
				__( 'Register at pazaruvaj.com/admin, and in “Product file” paste the address above. Pazaruvaj reads it once a day.', 'store-insights' ),
			),
			'google'    => array(
				__( 'Google Shopping and Facebook/Instagram', 'store-insights' ),
				__( 'Google Merchant Center format – free listings in Google Shopping and Images, Google Ads, and catalogs for Facebook and Instagram.', 'store-insights' ),
				__( 'Google: Merchant Center → Products → Add products → “Add from a file” → enter a link → paste the address, daily. Facebook: Commerce Manager → Catalog → Data sources → Data feed → scheduled feed → paste the address.', 'store-insights' ),
			),
			'reviews'   => array(
				__( 'Product reviews for Google', 'store-insights' ),
				__( 'The approved reviews of your products with their stars, for the star ratings under your products in Google Shopping and ads. Matched to the products by the same SKU, barcode and brand as the Google feed. Only reviews with stars and text; the name is shortened to first name and initial.', 'store-insights' ),
				__( 'Merchant Center → Marketing → Product reviews → Add product reviews → “Add product reviews from a file” → “Enter a link to your file” → paste the address, every 24 hours, no username or password. Google shows stars once there are about 50 reviews in total.', 'store-insights' ),
			),
		);
		?>
		<div class="si-callout"><p><?php esc_html_e( 'A feed is a file at a fixed address on your site that comparison sites read by themselves – prices and stock are always current, with nothing to upload by hand. Each variation (e.g. every colour) is a separate offer. The links carry UTM tags, so in “Sources” you will see how many visitors and orders each site brings.', 'store-insights' ); ?></p></div>
		<div class="si-feeds">
		<?php foreach ( $feeds as $type => $f ) : $st = SI_Feeds::status( $type ); $on = in_array( $type, (array) $s['feeds_enabled'], true ); ?>
			<div class="si-feed<?php echo $on ? ' is-on' : ''; ?>">
				<label class="si-feed-head"><input type="checkbox" name="si[feeds_enabled][]" value="<?php echo esc_attr( $type ); ?>" <?php checked( $on ); ?>> <strong><?php echo esc_html( $f[0] ); ?></strong></label>
				<p class="description"><?php echo esc_html( $f[1] ); ?></p>
				<?php if ( $on ) : ?>
					<div class="si-feed-url"><input type="text" readonly value="<?php echo esc_attr( SI_Feeds::url( $type ) ); ?>" onclick="this.select()" aria-label="<?php esc_attr_e( 'Feed address', 'store-insights' ); ?>"><button type="button" class="button" onclick="navigator.clipboard&&navigator.clipboard.writeText(this.previousElementSibling.value);this.textContent='<?php echo esc_js( __( 'Copied', 'store-insights' ) ); ?>'"><?php esc_html_e( 'Copy', 'store-insights' ); ?></button> <a class="button" href="<?php echo esc_url( SI_Feeds::url( $type ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open', 'store-insights' ); ?></a></div>
					<?php if ( ! empty( $st['time'] ) ) : ?>
						<p class="si-feed-stat">
							<?php
							echo esc_html( 'reviews' === $type
								/* translators: 1: number of reviews, 2: time ago, 3: file size */
								? sprintf( __( '%1$s reviews · updated %2$s ago · %3$s', 'store-insights' ), self::n( $st['offers'] ), human_time_diff( $st['time'] ), size_format( (int) $st['size'] ) )
								/* translators: 1: number of offers, 2: time ago, 3: file size */
								: sprintf( __( '%1$s offers · updated %2$s ago · %3$s', 'store-insights' ), self::n( $st['offers'] ), human_time_diff( $st['time'] ), size_format( (int) $st['size'] ) ) );
							if ( 'google' === $type && ! empty( $st['no_gtin'] ) ) {
								/* translators: %s: number of offers */
								echo '<br><span class="si-muted">' . esc_html( sprintf( __( '%s offers without a GTIN/EAN barcode – Google shows products with a barcode more often. Fill it in on the product (Inventory → GTIN).', 'store-insights' ), self::n( $st['no_gtin'] ) ) ) . '</span>';
							}
							?>
						</p>
						<?php if ( ! empty( $st['skipped_count'] ) ) : ?>
							<details class="si-feed-skipped"><summary>
								<?php
								/* translators: %s: number of products */
								echo esc_html( sprintf( _n( '%s product is not in the feed – see why', '%s products are not in the feed – see why', (int) $st['skipped_count'], 'store-insights' ), self::n( $st['skipped_count'] ) ) );
								?>
							</summary><ul>
							<?php foreach ( array_slice( (array) $st['skipped'], 0, 50 ) as $sk ) : ?>
								<li><a href="<?php echo esc_url( get_edit_post_link( wp_get_post_parent_id( $sk[0] ) ? wp_get_post_parent_id( $sk[0] ) : $sk[0] ) ); ?>"><?php echo esc_html( $sk[1] ); ?></a> – <?php echo esc_html( SI_Feeds::skip_reason( $sk[2] ) ); ?></li>
							<?php endforeach; ?>
							</ul></details>
						<?php endif; ?>
					<?php endif; ?>
					<p class="si-feed-how"><strong><?php esc_html_e( 'Where to paste it:', 'store-insights' ); ?></strong> <?php echo esc_html( $f[2] ); ?></p>
				<?php endif; ?>
			</div>
		<?php endforeach; ?>
		</div>

		<h2><?php esc_html_e( 'What goes into the feeds', 'store-insights' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr><th scope="row"><?php esc_html_e( 'Out-of-stock products', 'store-insights' ); ?></th><td><label><input type="checkbox" name="si[feeds_out_of_stock]" value="1" <?php checked( $s['feeds_out_of_stock'] ); ?>> <?php esc_html_e( 'Include them, marked as out of stock', 'store-insights' ); ?></label><p class="description"><?php esc_html_e( 'Off: only products that can be ordered. Pazaruvaj does not show out-of-stock offers anyway.', 'store-insights' ); ?></p></td></tr>
			<tr><th scope="row"><label for="si-feeds-brand"><?php esc_html_e( 'Brand when none is set', 'store-insights' ); ?></label></th><td><input id="si-feeds-brand" type="text" name="si[feeds_brand]" value="<?php echo esc_attr( $s['feeds_brand'] ); ?>" class="regular-text" placeholder="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>"><p class="description"><?php esc_html_e( 'Taken from the product “Brand” first (or an attribute “Brand”); this is used only when the product has none.', 'store-insights' ); ?></p></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'Delivery time', 'store-insights' ); ?></th><td>
				<label><?php esc_html_e( 'In stock:', 'store-insights' ); ?> <input type="number" min="1" max="30" name="si[feeds_delivery_days]" value="<?php echo (int) $s['feeds_delivery_days']; ?>" class="small-text"> <?php esc_html_e( 'working days', 'store-insights' ); ?></label>
				&nbsp; <label><?php esc_html_e( 'On backorder:', 'store-insights' ); ?> <input type="number" min="1" max="60" name="si[feeds_backorder_days]" value="<?php echo (int) $s['feeds_backorder_days']; ?>" class="small-text"> <?php esc_html_e( 'working days', 'store-insights' ); ?></label>
				<p class="description"><?php esc_html_e( 'Shown on Pazaruvaj as “In stock” (1 day) or “Delivery: max N days”. It must match what your product page says.', 'store-insights' ); ?></p></td></tr>
			<tr><th scope="row"><label for="si-feeds-cost"><?php esc_html_e( 'Delivery cost', 'store-insights' ); ?></label></th><td><input id="si-feeds-cost" type="text" name="si[feeds_delivery_cost]" value="<?php echo esc_attr( $s['feeds_delivery_cost'] ); ?>" class="small-text" placeholder="4.99"><p class="description"><?php esc_html_e( 'For Pazaruvaj: one price for delivery to a home address, or FREE. Empty = not shown. Google takes delivery from the Merchant Center settings.', 'store-insights' ); ?></p></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'Leave out categories', 'store-insights' ); ?></th><td><div class="si-feed-cats">
				<?php foreach ( get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false ) ) as $cat ) : ?>
					<label><input type="checkbox" name="si[feeds_excluded_cats][]" value="<?php echo (int) $cat->term_id; ?>" <?php checked( in_array( (int) $cat->term_id, array_map( 'intval', (array) $s['feeds_excluded_cats'] ), true ) ); ?>> <?php echo esc_html( $cat->name ); ?></label>
				<?php endforeach; ?>
				</div><p class="description"><?php esc_html_e( 'Products excluded in “Sales” are also left out.', 'store-insights' ); ?></p></td></tr>
		</table>
		<?php
	}

	private static function section_stock( $s ) {
		?>
		<div class="si-callout"><p><?php esc_html_e( 'On the page of an out-of-stock product (or of the chosen variation, e.g. a colour) customers can leave their email. When the product is back in stock, they automatically get an email with a “Buy now” button. Each request is sent once; the customer can cancel it from the email.', 'store-insights' ); ?></p></div>
		<table class="form-table" role="presentation">
			<tr><th scope="row"><?php esc_html_e( 'Form on the product page', 'store-insights' ); ?></th><td><label><input type="checkbox" name="si[bis_enabled]" value="1" <?php checked( $s['bis_enabled'] ); ?>> <?php esc_html_e( 'Show “Notify me when available” for out-of-stock products', 'store-insights' ); ?></label></td></tr>
			<tr><th scope="row"><label for="si-bis-h"><?php esc_html_e( 'Text above the form', 'store-insights' ); ?></label></th><td><input id="si-bis-h" type="text" data-live-src="bis_heading" name="si[bis_heading]" value="<?php echo esc_attr( $s['bis_heading'] ); ?>" class="large-text"></td></tr>
			<tr><th scope="row"><label for="si-bis-b"><?php esc_html_e( 'Button text', 'store-insights' ); ?></label></th><td><input id="si-bis-b" type="text" data-live-src="bis_button" name="si[bis_button]" value="<?php echo esc_attr( $s['bis_button'] ); ?>" class="regular-text"></td></tr>
			<tr><th scope="row"><label for="si-bis-n"><?php esc_html_e( 'Small text below', 'store-insights' ); ?></label></th><td><input id="si-bis-n" type="text" data-live-src="bis_note" name="si[bis_note]" value="<?php echo esc_attr( $s['bis_note'] ); ?>" class="large-text"><p class="description"><?php esc_html_e( 'For example how you will use the email. Leave empty to hide it.', 'store-insights' ); ?></p></td></tr>
		</table>
		<h2><?php esc_html_e( 'Look', 'store-insights' ); ?></h2>
		<?php
		$presets = array(
			'theme' => array( __( 'Like the shipping banner', 'store-insights' ), array( 'bis_bg' => '', 'bis_border' => '', 'bis_text' => '', 'bis_btn_bg' => '', 'bis_btn_text' => '' ) ),
			'light' => array( __( 'Light', 'store-insights' ), array( 'bis_bg' => '#f8f9fa', 'bis_border' => '#e4e6ea', 'bis_text' => '#1d2327', 'bis_btn_bg' => '#1d2327', 'bis_btn_text' => '#ffffff' ) ),
			'izot'  => array( __( 'IZOT red', 'store-insights' ), array( 'bis_bg' => '#fff4f3', 'bis_border' => '#f3c1bc', 'bis_text' => '#3a1214', 'bis_btn_bg' => '#d92b21', 'bis_btn_text' => '#ffffff' ) ),
			'dark'  => array( __( 'Dark', 'store-insights' ), array( 'bis_bg' => '#1d2327', 'bis_border' => '#1d2327', 'bis_text' => '#ffffff', 'bis_btn_bg' => '#ffffff', 'bis_btn_text' => '#1d2327' ) ),
		);
		$box_fields = array(
			'bis_bg'     => array( __( 'Background', 'store-insights' ), '#eef4fb' ),
			'bis_border' => array( __( 'Border', 'store-insights' ), '#e4e6ea' ),
			'bis_text'   => array( __( 'Text', 'store-insights' ), '#1d1d1f' ),
		);
		$btn_fields = array(
			'bis_btn_bg'   => array( __( 'Background', 'store-insights' ), '#275ba7' ),
			'bis_btn_text' => array( __( 'Text', 'store-insights' ), '#ffffff' ),
		);
		$field = function ( $key, $c ) use ( $s ) {
			printf(
				'<div class="si-color-field"><label for="si-%1$s">%2$s</label><input type="text" id="si-%1$s" class="si-color" name="si[%1$s]" value="%3$s" data-var="%4$s" data-default-color="%5$s" maxlength="7" placeholder="%6$s"></div>',
				esc_attr( $key ),
				esc_html( $c[0] ),
				esc_attr( $s[ $key ] ),
				esc_attr( '--si-' . str_replace( array( 'bis_', '_' ), array( 'bis-', '-' ), $key ) ),
				esc_attr( $c[1] ),
				esc_attr__( 'default', 'store-insights' )
			);
		};
		?>
		<div class="si-bis-design">
			<div class="si-bis-controls">
				<div class="si-presets" role="group" aria-label="<?php esc_attr_e( 'Ready-made styles', 'store-insights' ); ?>">
					<span class="si-presets-label"><?php esc_html_e( 'Ready-made styles', 'store-insights' ); ?></span>
					<?php foreach ( $presets as $key => $pr ) : ?>
						<button type="button" class="si-preset" data-preset="<?php echo esc_attr( wp_json_encode( $pr[1] ) ); ?>">
							<span class="si-preset-swatch" style="<?php echo esc_attr( 'background:' . ( $pr[1]['bis_bg'] ? $pr[1]['bis_bg'] : '#eef4fb' ) . ';border-color:' . ( $pr[1]['bis_border'] ? $pr[1]['bis_border'] : '#dbe5f3' ) ); ?>"><i style="<?php echo esc_attr( 'background:' . ( $pr[1]['bis_btn_bg'] ? $pr[1]['bis_btn_bg'] : '#c3c4c7' ) ); ?>"></i></span>
							<?php echo esc_html( $pr[0] ); ?>
						</button>
					<?php endforeach; ?>
				</div>

				<fieldset class="si-color-group">
					<legend><?php esc_html_e( 'Box', 'store-insights' ); ?></legend>
					<div class="si-color-grid"><?php foreach ( $box_fields as $k => $c ) { $field( $k, $c ); } ?></div>
				</fieldset>

				<fieldset class="si-color-group">
					<legend><?php esc_html_e( 'Button', 'store-insights' ); ?></legend>
					<div class="si-color-grid"><?php foreach ( $btn_fields as $k => $c ) { $field( $k, $c ); } ?></div>
					<p class="si-contrast" hidden><?php esc_html_e( 'The button text may be hard to read on this background – choose a lighter or darker colour.', 'store-insights' ); ?></p>
				</fieldset>

				<fieldset class="si-color-group">
					<legend><?php esc_html_e( 'Shape', 'store-insights' ); ?></legend>
					<label class="si-radius-field" for="si-bis-radius"><span><?php esc_html_e( 'Rounded corners', 'store-insights' ); ?></span>
						<input type="range" id="si-bis-radius" name="si[bis_radius]" min="0" max="30" value="<?php echo (int) $s['bis_radius']; ?>" class="si-bis-radius">
						<output class="si-bis-radius-val" for="si-bis-radius"><?php echo (int) $s['bis_radius']; ?> px</output>
					</label>
				</fieldset>
				<p class="description"><?php esc_html_e( 'An empty colour uses the look of the shipping banner (soft blue). The button keeps the theme font; only its colours change.', 'store-insights' ); ?></p>
			</div>

			<div class="si-bis-preview">
				<p class="si-bis-preview-label"><?php esc_html_e( 'Preview', 'store-insights' ); ?> <span class="si-muted"><?php esc_html_e( '– changes as you edit', 'store-insights' ); ?></span></p>
				<div class="<?php echo esc_attr( SI_Stock_Alerts::box_class( $s ) ); ?>" style="<?php echo esc_attr( SI_Stock_Alerts::style_vars( $s ) ); ?>" id="si-bis-preview">
					<span class="si-bis-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M6 16V11a6 6 0 0 1 12 0v5l1.5 2h-15z"></path><path d="M10 20.5a2 2 0 0 0 4 0"></path></svg></span>
					<div class="si-bis-form">
						<p class="si-bis-title" data-live="bis_heading"><?php echo esc_html( $s['bis_heading'] ); ?></p>
						<p class="si-bis-note" data-live="bis_note"<?php echo '' === trim( (string) $s['bis_note'] ) ? ' hidden' : ''; ?>><?php echo esc_html( $s['bis_note'] ); ?></p>
						<div class="si-bis-row"><input type="email" placeholder="<?php esc_attr_e( 'Your email', 'store-insights' ); ?>" tabindex="-1" readonly><button type="button" class="button alt si-bis-btn" data-live="bis_button" tabindex="-1"><?php echo esc_html( $s['bis_button'] ); ?></button></div>
					</div>
				</div>
			</div>
		</div>
		<p class="description si-lead"><?php esc_html_e( 'The email uses the sender and button colour from “Sender and design”. The texts above are shown to customers – write them in the language of the shop. Results are in “Products” → “Viewed but out of stock”.', 'store-insights' ); ?></p>
		<?php
	}

	private static function section_reviews( $s ) {
		if ( ! SI_Reviews::wc_reviews_on() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Product reviews are switched off in WooCommerce. Switch them on in WooCommerce → Settings → Products → “Enable product reviews”, otherwise no requests are sent.', 'store-insights' ) . '</p></div>';
		}
		echo '<div class="si-callout"><p>' . esc_html__( 'Some days after an order is marked “Completed”, the customer gets one email with the products and a button to rate each of them. More reviews mean more trust and star ratings in Google.', 'store-insights' ) . '</p></div>';
		printf(
			'<p class="si-muted">%s</p>',
			esc_html( sprintf( /* translators: 1: emails sent, 2: reviews received */ __( 'Last 30 days: %1$s requests sent, %2$s product reviews received.', 'store-insights' ), number_format_i18n( SI_Reviews::sent_count() ), number_format_i18n( SI_Reviews::received_count() ) ) )
		);
		?>
		<table class="form-table" role="presentation">
			<tr><th scope="row"><?php esc_html_e( 'Review requests', 'store-insights' ); ?></th><td><label><input type="checkbox" name="si[review_enabled]" value="1" <?php checked( $s['review_enabled'] ); ?>> <?php esc_html_e( 'Send a review request after a completed order', 'store-insights' ); ?></label><p class="description"><?php esc_html_e( 'Only orders completed after you switch it on. Once per order, at most once every 14 days per customer, never for products the customer has already reviewed or to customers who unsubscribed.', 'store-insights' ); ?></p></td></tr>
			<tr><th scope="row"><label for="si-rv-days"><?php esc_html_e( 'Send after', 'store-insights' ); ?></label></th><td><input id="si-rv-days" type="number" min="1" max="60" name="si[review_days]" value="<?php echo (int) $s['review_days']; ?>" class="small-text"> <?php esc_html_e( 'days from “Completed”', 'store-insights' ); ?><p class="description"><?php esc_html_e( 'Give the customer time to receive and try the product. Emails are not sent in the quiet hours of the cart reminders.', 'store-insights' ); ?></p></td></tr>
			<tr><th scope="row"><label for="si-rv-subj"><?php esc_html_e( 'Email subject', 'store-insights' ); ?></label></th><td><input id="si-rv-subj" type="text" name="si[review_subject]" value="<?php echo esc_attr( $s['review_subject'] ); ?>" class="large-text"></td></tr>
			<tr><th scope="row"><label for="si-rv-head"><?php esc_html_e( 'Heading in the email', 'store-insights' ); ?></label></th><td><input id="si-rv-head" type="text" name="si[review_heading]" value="<?php echo esc_attr( $s['review_heading'] ); ?>" class="large-text"></td></tr>
			<tr><th scope="row"><label for="si-rv-body"><?php esc_html_e( 'Text', 'store-insights' ); ?></label></th><td><textarea id="si-rv-body" name="si[review_body]" rows="9" class="large-text"><?php echo esc_textarea( $s['review_body'] ); ?></textarea><p class="description"><?php esc_html_e( 'You can use:', 'store-insights' ); ?> <code>{greeting}</code> <code>{first_name}</code> <code>{site_name}</code> <code>{order_number}</code> <code>{product_name}</code> <code>{review_items}</code> – <?php esc_html_e( 'the products with a button for each. The unsubscribe link is added automatically.', 'store-insights' ); ?></p></td></tr>
			<tr><th scope="row"><label for="si-rv-btn"><?php esc_html_e( 'Button text', 'store-insights' ); ?></label></th><td><input id="si-rv-btn" type="text" name="si[review_button]" value="<?php echo esc_attr( $s['review_button'] ); ?>" class="regular-text"><p class="description"><?php esc_html_e( 'The sender and the button colour come from “Sender and design”.', 'store-insights' ); ?></p></td></tr>
		</table>
		<?php
	}

	private static function section_digest( $s ) {
		echo '<div class="si-callout"><p>' . esc_html__( 'Once a week you get the most important numbers for the last 7 days (revenue, orders, profit – or visitors while no cost prices are entered) compared with the week before, and up to three things worth your attention: products running out or sold at a loss, falling sales, new missing pages, changes from AI waiting for approval, more visits from AI assistants, abandoned carts.', 'store-insights' ) . '</p></div>';
		$days = array( 1 => __( 'Monday', 'store-insights' ), 2 => __( 'Tuesday', 'store-insights' ), 3 => __( 'Wednesday', 'store-insights' ), 4 => __( 'Thursday', 'store-insights' ), 5 => __( 'Friday', 'store-insights' ), 6 => __( 'Saturday', 'store-insights' ), 7 => __( 'Sunday', 'store-insights' ) );
		?>
		<table class="form-table" role="presentation">
			<tr><th scope="row"><?php esc_html_e( 'By email', 'store-insights' ); ?></th><td><label><input type="checkbox" name="si[digest_email]" value="1" <?php checked( $s['digest_email'] ); ?>> <?php esc_html_e( 'Send the weekly report by email', 'store-insights' ); ?></label></td></tr>
			<tr><th scope="row"><label for="si-dg-to"><?php esc_html_e( 'To', 'store-insights' ); ?></label></th><td><input id="si-dg-to" type="email" name="si[digest_to]" value="<?php echo esc_attr( $s['digest_to'] ); ?>" class="regular-text" placeholder="<?php echo esc_attr( is_email( $s['admin_notify_email'] ) ? $s['admin_notify_email'] : get_option( 'admin_email' ) ); ?>"></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'When', 'store-insights' ); ?></th><td><select name="si[digest_day]" aria-label="<?php esc_attr_e( 'Day', 'store-insights' ); ?>"><?php foreach ( $days as $k => $label ) { echo '<option value="' . (int) $k . '"' . selected( (int) $s['digest_day'], $k, false ) . '>' . esc_html( $label ) . '</option>'; } ?></select> <?php echo self::hour_select( 'si[digest_hour]', (int) $s['digest_hour'] ); // phpcs:ignore ?><p class="description"><?php esc_html_e( 'Site time. The report covers the 7 full days before that day.', 'store-insights' ); ?></p></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'On the phone', 'store-insights' ); ?></th><td><p class="description"><?php esc_html_e( 'A short notification goes to every phone with notifications on in the IZOT Insights app. Each person switches it off in the app: Notifications → “Weekly report”.', 'store-insights' ); ?></p></td></tr>
		</table>
		<?php
	}

	private static function section_updates( $s ) {
		$up     = $GLOBALS['si_updater'] ?? null;
		$url    = si_update_url();
		$gh     = $up ? $up->github() : null;
		$has_tk = '' !== si_update_token();
		?>
		<div class="si-callout"><p><?php esc_html_e( 'IZOT Insights checks for a new version by itself, and WordPress shows an “Update” button as for any other plugin – no manual ZIP upload. The source can be a GitHub repository (recommended) or your own JSON file.', 'store-insights' ); ?></p></div>

		<div class="si-panel si-upd">
			<h3 class="si-panel-title"><?php esc_html_e( 'Where the new versions come from', 'store-insights' ); ?></h3>
			<p><label for="si-upd-url"><strong><?php esc_html_e( 'GitHub repository or address of the information file', 'store-insights' ); ?></strong></label><br>
				<input id="si-upd-url" type="url" name="si[update_url]" value="<?php echo esc_attr( $s['update_url'] ); ?>" class="large-text code" placeholder="https://github.com/owner/store-insights" <?php disabled( defined( 'IZOT_INSIGHTS_UPDATE_URL' ) ); ?>></p>
			<p class="description"><?php echo defined( 'IZOT_INSIGHTS_UPDATE_URL' ) ? esc_html__( 'Set in wp-config.php via IZOT_INSIGHTS_UPDATE_URL.', 'store-insights' ) : esc_html__( 'E.g. https://github.com/owner/store-insights – the newest GitHub release with an attached .zip is installed. Empty = no automatic updates.', 'store-insights' ); ?></p>
			<?php if ( $gh ) : ?>
				<p class="si-upd-source"><span class="dashicons dashicons-admin-site-alt3" aria-hidden="true"></span> <?php echo esc_html( sprintf( /* translators: %s: owner/repository */ __( 'GitHub: %s', 'store-insights' ), $gh[0] . '/' . $gh[1] ) ); ?></p>
			<?php endif; ?>
			<p><label for="si-upd-token"><strong><?php esc_html_e( 'Token for a private repository', 'store-insights' ); ?></strong> <span class="si-muted"><?php esc_html_e( '(not needed for a public one)', 'store-insights' ); ?></span></label><br>
				<input id="si-upd-token" type="password" name="si[update_token]" class="regular-text code" autocomplete="off" placeholder="<?php echo esc_attr( $has_tk ? __( '•••••••• (saved)', 'store-insights' ) : 'github_pat_…' ); ?>" <?php disabled( defined( 'IZOT_INSIGHTS_GITHUB_TOKEN' ) ); ?>>
				<?php if ( $has_tk && ! defined( 'IZOT_INSIGHTS_GITHUB_TOKEN' ) ) : ?>
					<label class="si-shield-clear"><input type="checkbox" name="si[update_token_clear]" value="1"> <?php esc_html_e( 'Delete the saved token', 'store-insights' ); ?></label>
				<?php endif; ?>
			</p>
			<p class="description"><?php esc_html_e( 'GitHub → Settings → Developer settings → Fine-grained tokens: only this repository, permission “Contents: Read-only”. It is kept only in the site database and is not shown after saving. It can also be set in wp-config.php as IZOT_INSIGHTS_GITHUB_TOKEN.', 'store-insights' ); ?></p>
		</div>

		<?php self::update_status_panel(); ?>

		<h3 class="si-shield-h"><?php esc_html_e( 'How to publish a new version on GitHub', 'store-insights' ); ?></h3>
		<ol class="si-steps">
			<li><?php esc_html_e( 'Raise the version in store-insights.php and push the changes to GitHub.', 'store-insights' ); ?></li>
			<li><?php echo wp_kses( __( 'Create a tag with the version, e.g. <code>v2.30.0</code>, and push it. The GitHub workflow in the repository builds <code>store-insights.zip</code> and publishes the release by itself.', 'store-insights' ), array( 'code' => array() ) ); ?></li>
			<li><?php esc_html_e( 'Within a few hours every site sees “Update” (or updates itself if enabled). “Check now” checks immediately.', 'store-insights' ); ?></li>
		</ol>
		<?php
	}

	private static function test_form( $s ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="si-test">
			<input type="hidden" name="action" value="si_test_email">
			<?php wp_nonce_field( 'si_test' ); ?>
			<h2><?php echo wp_kses_post( __( 'Test email', 'store-insights' ) ); ?></h2>
			<p>
				<select name="step">
					<?php foreach ( $s['steps'] as $i => $st ) : ?>
						<option value="<?php echo (int) $i; ?>"><?php echo esc_html( self::step_name( $i ) ); ?></option>
					<?php endforeach; ?>
				</select>
				<?php submit_button( __( 'Send a test to ', 'store-insights' ) . wp_get_current_user()->user_email, 'secondary', 'submit', false ); ?>
			</p>
			<p class="description"><?php echo wp_kses_post( __( 'Sends the saved version of the email with two products from the shop. The coupon in the test is a sample and is not created. Save your changes before testing.', 'store-insights' ) ); ?></p>
		</form>
		<?php
	}

	private static function clean_coupon_type( $type ) {
		return array_key_exists( $type, self::coupon_types() ) ? $type : 'none';
	}

	private static function clean_step( $st, $def ) {
		$type   = self::clean_coupon_type( isset( $st['coupon_type'] ) ? $st['coupon_type'] : $def['coupon_type'] );
		$amount = max( 0, (float) ( isset( $st['coupon_amount'] ) ? $st['coupon_amount'] : $def['coupon_amount'] ) );
		if ( 'percent' === $type ) {
			$amount = min( 100, $amount );
		}
		return array(
			'enabled'       => empty( $st['enabled'] ) ? 0 : 1,
			'delay_hours'   => max( 0.25, (float) ( isset( $st['delay_hours'] ) ? $st['delay_hours'] : $def['delay_hours'] ) ),
			'coupon_type'   => $type,
			'coupon_amount' => $amount,
			'coupon_days'   => max( 1, absint( isset( $st['coupon_days'] ) ? $st['coupon_days'] : $def['coupon_days'] ) ),
			'subject'       => sanitize_text_field( isset( $st['subject'] ) ? $st['subject'] : $def['subject'] ),
			'heading'       => sanitize_text_field( isset( $st['heading'] ) ? $st['heading'] : $def['heading'] ),
			'body'          => wp_kses_post( isset( $st['body'] ) ? $st['body'] : $def['body'] ),
		);
	}

	public static function save_settings() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( __( 'You do not have permission.', 'store-insights' ) );
		}
		check_admin_referer( 'si_settings' );

		$section = isset( $_POST['section'] ) ? sanitize_key( $_POST['section'] ) : 'rules';
		$in      = isset( $_POST['si'] ) && is_array( $_POST['si'] ) ? wp_unslash( $_POST['si'] ) : array();
		$out     = SI_Settings::all(); // запазваме останалите секции непроменени
		$d       = SI_Settings::defaults();

		if ( 'rules' === $section ) {
			$roles = isset( $in['exclude_roles'] ) && is_array( $in['exclude_roles'] ) ? array_map( 'sanitize_key', $in['exclude_roles'] ) : array();

			$out['abandon_minutes']     = max( 5, absint( $in['abandon_minutes'] ?? $d['abandon_minutes'] ) );
			$out['lost_after_days']     = max( 1, absint( $in['lost_after_days'] ?? $d['lost_after_days'] ) );
			$out['restore_to']          = ( isset( $in['restore_to'] ) && 'cart' === $in['restore_to'] ) ? 'cart' : 'checkout';
			$out['min_cart_total']      = max( 0, (float) ( $in['min_cart_total'] ?? 0 ) );
			$out['frequency_days']      = absint( $in['frequency_days'] ?? $d['frequency_days'] );
			$out['quiet_start']         = min( 23, absint( $in['quiet_start'] ?? $d['quiet_start'] ) );
			$out['quiet_end']           = min( 23, absint( $in['quiet_end'] ?? $d['quiet_end'] ) );
			$out['exclude_roles']       = array_values( array_intersect( $roles, array_keys( wp_roles()->get_names() ) ) );
			$out['coupon_prefix']       = substr( preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) ( $in['coupon_prefix'] ?? '' ) ) ), 0, 20 );
			$out['coupon_min_total']    = max( 0, (float) ( $in['coupon_min_total'] ?? 0 ) );
			$out['coupon_individual']   = empty( $in['coupon_individual'] ) ? 0 : 1;
			$out['coupon_exclude_sale'] = empty( $in['coupon_exclude_sale'] ) ? 0 : 1;
			$out['admin_notify_min']    = max( 0, (float) ( $in['admin_notify_min'] ?? 0 ) );
			$out['admin_notify_email']  = sanitize_email( $in['admin_notify_email'] ?? '' );
		} elseif ( 'emails' === $section ) {
			foreach ( $d['steps'] as $i => $def ) {
				$st                 = isset( $in['steps'][ $i ] ) && is_array( $in['steps'][ $i ] ) ? $in['steps'][ $i ] : array();
				$out['steps'][ $i ] = self::clean_step( $st, $def );
			}
		} elseif ( 'tracking' === $section ) {
			$provider              = isset( $in['geo_provider'] ) ? sanitize_key( $in['geo_provider'] ) : 'auto';
			$out['geo_provider']   = in_array( $provider, array( 'auto', 'ipinfo', 'off' ), true ) ? $provider : 'auto';
			$out['geo_token']      = SI_Geo::clean_token( $in['geo_token'] ?? '' );
			if ( 'ipinfo' === $out['geo_provider'] && $out['geo_token'] ) {
				SI_Settings::update( $out );
				SI_Geo::ipinfo_test( $out['geo_token'] ); // открива плана веднага, за да го покажем
			}
			$out['exclude_admins'] = empty( $in['exclude_admins'] ) ? 0 : 1;
			$out['retention_days'] = max( 30, absint( $in['retention_days'] ?? $d['retention_days'] ) );
			$out['ip_mode']           = in_array( $in['ip_mode'] ?? '', array( 'full', 'masked', 'off' ), true ) ? $in['ip_mode'] : 'full';
			$out['ip_retention_days'] = max( 1, absint( $in['ip_retention_days'] ?? $d['ip_retention_days'] ) );
		} elseif ( 'search' === $section ) {
			if ( isset( $in['gsc_brand'] ) ) {
				$out['gsc_brand'] = implode( ', ', array_filter( array_map( 'trim', explode( ',', sanitize_text_field( $in['gsc_brand'] ) ) ) ) );
			}
			if ( ! empty( $in['gsc_disconnect'] ) ) {
				delete_option( 'si_gsc_key' );
				delete_option( 'si_gsc_status' );
				delete_transient( 'si_gsc_token' );
				delete_transient( 'si_gsc_sites' );
				$out['gsc_property'] = '';
			} elseif ( false !== ( $file = self::read_uploaded_key() ) && ( '' !== $file || ! empty( $in['gsc_key'] ) ) ) {
				$json = '' !== $file ? $file : $in['gsc_key'];
				$key  = SI_GSC::parse_key( $json );
				if ( ! $key ) {
					wp_safe_redirect( self::url( array( 'tab' => 'settings', 'section' => 'search', 'gsc_key' => 'bad' ) ) );
					exit;
				}
				update_option( 'si_gsc_key', trim( $json ), false );
				delete_transient( 'si_gsc_token' );
				delete_transient( 'si_gsc_sites' );
				wp_safe_redirect( self::url( array( 'tab' => 'settings', 'section' => 'search', 'gsc_key' => 'ok' ) ) );
				exit;
			} elseif ( false === self::read_uploaded_key() ) {
				wp_safe_redirect( self::url( array( 'tab' => 'settings', 'section' => 'search', 'gsc_key' => 'bad' ) ) );
				exit;
			} elseif ( isset( $in['gsc_property'] ) ) {
				$prop                = sanitize_text_field( $in['gsc_property'] );
				$changed             = $prop !== $out['gsc_property'];
				$out['gsc_property'] = $prop;
				if ( $changed ) {
					delete_option( 'si_gsc_status' ); // ново свойство – изтегляме 90 дни назад
				}
			}
		} elseif ( 'feeds' === $section ) {
			$out['feeds_enabled']        = array_values( array_intersect( SI_Feeds::TYPES, array_map( 'sanitize_key', (array) ( $in['feeds_enabled'] ?? array() ) ) ) );
			$out['feeds_out_of_stock']   = empty( $in['feeds_out_of_stock'] ) ? 0 : 1;
			$out['feeds_brand']          = sanitize_text_field( $in['feeds_brand'] ?? '' );
			$out['feeds_delivery_days']  = min( 30, max( 1, absint( $in['feeds_delivery_days'] ?? 1 ) ) );
			$out['feeds_backorder_days'] = min( 60, max( 1, absint( $in['feeds_backorder_days'] ?? 5 ) ) );
			$out['feeds_delivery_cost']  = sanitize_text_field( $in['feeds_delivery_cost'] ?? '' );
			$out['feeds_excluded_cats']  = array_values( array_filter( array_map( 'absint', (array) ( $in['feeds_excluded_cats'] ?? array() ) ) ) );
		} elseif ( 'stock' === $section ) {
			$out['bis_enabled'] = empty( $in['bis_enabled'] ) ? 0 : 1;
			$out['bis_heading'] = sanitize_text_field( $in['bis_heading'] ?? $d['bis_heading'] );
			$out['bis_button']  = sanitize_text_field( $in['bis_button'] ?? $d['bis_button'] );
			$out['bis_note']    = sanitize_text_field( $in['bis_note'] ?? '' );
			foreach ( array( 'bis_bg', 'bis_border', 'bis_text', 'bis_btn_bg', 'bis_btn_text' ) as $ck ) {
				$out[ $ck ] = (string) sanitize_hex_color( $in[ $ck ] ?? '' );
			}
			$out['bis_radius'] = min( 30, absint( $in['bis_radius'] ?? 8 ) );
		} elseif ( 'updates' === $section ) {
			$u                 = esc_url_raw( trim( (string) ( $in['update_url'] ?? '' ) ) );
			$out['update_url'] = 0 === strpos( $u, 'https://' ) ? $u : '';
			if ( ! empty( $in['update_token_clear'] ) ) {
				$out['update_token'] = '';
			} elseif ( '' !== trim( (string) ( $in['update_token'] ?? '' ) ) ) {
				$out['update_token'] = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $in['update_token'] );
			}
			if ( ! empty( $GLOBALS['si_updater'] ) ) {
				delete_transient( 'izot_upd_' . md5( plugin_basename( SI_FILE ) . '|' . $out['update_url'] ) );
			}
		} elseif ( 'reviews' === $section ) {
			$on = empty( $in['review_enabled'] ) ? 0 : 1;
			if ( $on && ! $out['review_enabled'] ) {
				$out['review_enabled_at'] = time();
			}
			$out['review_enabled'] = $on;
			$out['review_days']    = min( 60, max( 1, absint( $in['review_days'] ?? $d['review_days'] ) ) );
			$out['review_subject'] = sanitize_text_field( $in['review_subject'] ?? $d['review_subject'] );
			$out['review_heading'] = sanitize_text_field( $in['review_heading'] ?? $d['review_heading'] );
			$out['review_body']    = wp_kses_post( $in['review_body'] ?? $d['review_body'] );
			$out['review_button']  = sanitize_text_field( $in['review_button'] ?? $d['review_button'] );
		} elseif ( 'digest' === $section ) {
			$out['digest_email'] = empty( $in['digest_email'] ) ? 0 : 1;
			$out['digest_to']    = sanitize_email( $in['digest_to'] ?? '' );
			$out['digest_day']   = min( 7, max( 1, absint( $in['digest_day'] ?? 1 ) ) );
			$out['digest_hour']  = min( 23, absint( $in['digest_hour'] ?? 9 ) );
		} elseif ( 'sending' === $section ) {
			$out['from_name']    = sanitize_text_field( $in['from_name'] ?? '' );
			$out['from_email']   = sanitize_email( $in['from_email'] ?? '' );
			$out['reply_to']     = sanitize_email( $in['reply_to'] ?? '' );
			$out['button_text']  = sanitize_text_field( $in['button_text'] ?? $d['button_text'] );
			$out['button_color'] = empty( $in['button_color_default'] ) ? (string) sanitize_hex_color( $in['button_color'] ?? '' ) : '';
			$out['footer_note']  = sanitize_text_field( $in['footer_note'] ?? $d['footer_note'] );
		}

		SI_Settings::update( $out );
		if ( 'feeds' === $section ) {
			SI_Feeds::regenerate_all();
		}
		wp_safe_redirect( self::url( array( 'tab' => 'settings', 'section' => $section, 'saved' => 1 ) ) );
		exit;
	}

	/** Примерна количка с текущия администратор и два продукта от магазина. */
	private static function sample_row() {
		$user  = wp_get_current_user();
		$items = array();
		$total = 0.0;
		foreach ( wc_get_products( array( 'status' => 'publish', 'limit' => 2 ) ) as $p ) {
			$price   = (float) wc_get_price_to_display( $p );
			$items[] = array( 'product_id' => $p->get_id(), 'variation_id' => 0, 'variation' => array(), 'qty' => 1, 'name' => $p->get_name(), 'price' => $price );
			$total  += $price;
		}
		return (object) array(
			'email'      => $user->user_email,
			'first_name' => $user->first_name,
			'items'      => wp_json_encode( $items ),
			'cart_total' => $total,
			'currency'   => get_woocommerce_currency(),
			'token'      => str_repeat( '0', 32 ),
		);
	}

	/** AJAX: преглед на писмото с незапазеното съдържание от редактора. */
	public static function preview() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( null, 403 );
		}
		check_ajax_referer( 'si_preview' );

		$in   = wp_unslash( $_POST );
		$step = self::clean_step( $in, SI_Settings::defaults()['steps'][1] );
		$step['subject'] = sanitize_text_field( $in['subject'] ?? '' );
		$step['heading'] = sanitize_text_field( $in['heading'] ?? '' );
		$step['body']    = wp_kses_post( $in['body'] ?? '' );

		list( $subject, $html ) = SI_Recovery::render_email( self::sample_row(), $step, 'none' !== $step['coupon_type'] ? 'primer-kod' : '' );
		if ( class_exists( 'WC_Email' ) ) {
			$html = ( new WC_Email() )->style_inline( $html ); // същите стилове като при реалното изпращане
		}
		wp_send_json_success( array( 'subject' => $subject, 'html' => $html ) );
	}

	public static function test_email() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( __( 'You do not have permission.', 'store-insights' ) );
		}
		check_admin_referer( 'si_test' );

		$s    = SI_Settings::all();
		$i    = isset( $_POST['step'] ) ? absint( $_POST['step'] ) : 1;
		$step = isset( $s['steps'][ $i ] ) ? $s['steps'][ $i ] : $s['steps'][1];

		$sent = SI_Recovery::send( self::sample_row(), $step, 'none' !== $step['coupon_type'] ? 'primer-kod' : '' );
		if ( $sent ) {
			update_option( 'si_test_sent', time(), false );
		}
		wp_safe_redirect( self::url( array( 'tab' => 'settings', 'section' => 'emails', 'test' => $sent ? 1 : 0 ) ) );
		exit;
	}

	public static function gsc_sync() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( __( 'You do not have permission.', 'store-insights' ) );
		}
		check_admin_referer( 'si_gsc_sync' );
		SI_GSC::sync();
		wp_safe_redirect( self::url( array( 'tab' => 'settings', 'section' => 'search', 'gsc' => 1 ) ) );
		exit;
	}

	public static function check_updates() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( __( 'You do not have permission.', 'store-insights' ) );
		}
		check_admin_referer( 'si_check_updates' );
		if ( ! empty( $GLOBALS['si_updater'] ) ) {
			$GLOBALS['si_updater']->check_now();
		}
		$section = 'changelog' === ( $_POST['si_return'] ?? '' ) ? 'changelog' : 'updates';
		wp_safe_redirect( self::url( array( 'tab' => 'settings', 'section' => $section ) ) );
		exit;
	}
}
