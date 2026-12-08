<?php
defined( 'ABSPATH' ) || exit;

/**
 * На всеки 15 минути:
 *  1) маркира неактивните колички като изоставени (и известява магазина за големите);
 *  2) изпраща стъпките от имейл поредицата, спазвайки правилата;
 *  3) маркира старите изоставени колички като загубени и чисти стари посещения.
 */
class SI_Recovery {

	public static function skip_labels() {
		return array(
		'below_min' => __( 'below the minimum value', 'store-insights' ),
		'role'      => __( 'excluded user role', 'store-insights' ),
		'frequency' => __( 'recently received a series', 'store-insights' ),
		);
	}

	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) );
		add_action( 'si_cron', array( __CLASS__, 'run' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	public static function schedules( $schedules ) {
		$schedules['si_quarter_hour'] = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 15 minutes (IZOT Insights)', 'store-insights' ),
		);
		return $schedules;
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( 'si_cron' ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'si_quarter_hour', 'si_cron' );
		}
	}

	private static function gmt( $timestamp ) {
		return gmdate( 'Y-m-d H:i:s', $timestamp );
	}

	public static function is_quiet_time( $s ) {
		$start = (int) $s['quiet_start'];
		$end   = (int) $s['quiet_end'];
		if ( $start === $end ) {
			return false;
		}
		$hour = (int) wp_date( 'G' );
		return $start < $end ? ( $hour >= $start && $hour < $end ) : ( $hour >= $start || $hour < $end );
	}

	public static function run() {
		global $wpdb;
		$t   = SI_Install::tables();
		$s   = SI_Settings::all();
		$now = time();

		// 1) Изоставени колички.
		$cut   = self::gmt( $now - max( 5, (int) $s['abandon_minutes'] ) * MINUTE_IN_SECONDS );
		$fresh = array();
		if ( (float) $s['admin_notify_min'] > 0 ) {
			$fresh = $wpdb->get_results( $wpdb->prepare(
				"SELECT * FROM {$t['carts']} WHERE status = 'active' AND item_count > 0 AND updated_at < %s AND cart_total >= %f LIMIT 20",
				$cut,
				(float) $s['admin_notify_min']
			) );
		}
		// Carts about to become abandoned – for the phone notifications.
		$just = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t['carts']} WHERE status = 'active' AND item_count > 0 AND updated_at < %s ORDER BY cart_total DESC LIMIT 50", $cut ) );
		$wpdb->query( $wpdb->prepare(
			"UPDATE {$t['carts']} SET status = 'abandoned', abandoned_at = updated_at
			 WHERE status = 'active' AND item_count > 0 AND updated_at < %s",
			$cut
		) );
		if ( $just ) {
			do_action( 'si_carts_abandoned', $just, count( $just ) ); // a second argument stops WordPress from unwrapping a one-item list
		}
		foreach ( $fresh as $row ) {
			self::notify_admin( $row, $s );
		}

		// 2) Имейли (не и в „тихите часове“).
		if ( ! self::is_quiet_time( $s ) ) {
			self::send_due_emails( $s, $now );
		}

		// 3) Загубени колички и почистване.
		$wpdb->query( $wpdb->prepare(
			"UPDATE {$t['carts']} SET status = 'lost' WHERE status = 'abandoned' AND abandoned_at < %s",
			self::gmt( $now - max( 1, (int) $s['lost_after_days'] ) * DAY_IN_SECONDS )
		) );

		$keep = self::gmt( $now - max( 30, (int) $s['retention_days'] ) * DAY_IN_SECONDS );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$t['pageviews']} WHERE created_at < %s LIMIT 5000", $keep ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$t['sessions']} WHERE started_at < %s LIMIT 5000", $keep ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$t['visitors']} WHERE last_seen < %s LIMIT 5000", $keep ) );
		SI_Block::cleanup();
		SI_Cart::sync_orders( 300 );
		SI_AI::cleanup();
		SI_Events::cleanup();
		SI_AI_Changes::cleanup();
		if ( SI_Settings::get( 'bot_carts_auto' ) && (int) get_option( 'si_junk_auto_last', 0 ) < time() - DAY_IN_SECONDS ) {
			update_option( 'si_junk_auto_last', time(), false );
			SI_Cart::clean_junk();
		}
		SI_Stock_Alerts::process();
		SI_Reviews::process();
		SI_Digest::maybe_send();
		$ip_days = max( 1, (int) SI_Settings::get( 'ip_retention_days' ) );
		$wpdb->query( $wpdb->prepare(
			"UPDATE {$t['sessions']} SET ip = '' WHERE ip <> '' AND started_at < %s LIMIT 5000",
			self::gmt( $now - $ip_days * DAY_IN_SECONDS )
		) );
		if ( 'off' === SI_Settings::get( 'ip_mode' ) ) {
			$wpdb->query( "UPDATE {$t['sessions']} SET ip = '' WHERE ip <> '' LIMIT 5000" ); // phpcs:ignore
		}
		SI_Bots::cleanup();
	}

	private static function send_due_emails( $s, $now ) {
		global $wpdb;
		$t       = SI_Install::tables();
		$unsub   = (array) get_option( 'si_unsubscribed', array() );
		$min_gap = self::gmt( $now - 12 * HOUR_IN_SECONDS ); // никога два имейла в рамките на 12 часа

		foreach ( $s['steps'] as $i => $step ) {
			if ( empty( $step['enabled'] ) ) {
				continue;
			}
			$due  = self::gmt( $now - (int) round( (float) $step['delay_hours'] * HOUR_IN_SECONDS ) );
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT * FROM {$t['carts']}
				 WHERE status = 'abandoned' AND email <> '' AND unsubscribed = 0 AND skip_reason = ''
				   AND emails_sent < %d AND abandoned_at <= %s
				   AND (last_email_at IS NULL OR last_email_at <= %s)
				 ORDER BY id ASC LIMIT 50",
				$i, $due, $min_gap
			) );

			foreach ( $rows as $row ) {
				if ( in_array( md5( strtolower( $row->email ) ), $unsub, true ) ) {
					$wpdb->update( $t['carts'], array( 'unsubscribed' => 1 ), array( 'id' => $row->id ) );
					continue;
				}
				if ( self::has_ordered_since( $row ) ) {
					$wpdb->update( $t['carts'], array( 'status' => 'closed' ), array( 'id' => $row->id ) );
					continue;
				}
				$skip = self::skip_reason( $row, $s, $now );
				if ( $skip ) {
					$wpdb->update( $t['carts'], array( 'skip_reason' => $skip ), array( 'id' => $row->id ) );
					continue;
				}

				$coupon = '';
				if ( 'none' !== $step['coupon_type'] && (float) $row->cart_total >= (float) $s['coupon_min_total'] ) {
					$coupon = self::ensure_coupon( $row, $step, $s );
				}

				self::send( $row, $step, $coupon );

				$wpdb->update( $t['carts'], array(
					'emails_sent'   => $i,
					'last_email_at' => self::gmt( time() ),
					'coupon_code'   => $coupon ? $coupon : $row->coupon_code,
				), array( 'id' => $row->id ) );
			}
		}
	}

	private static function skip_reason( $row, $s, $now ) {
		if ( (float) $s['min_cart_total'] > 0 && (float) $row->cart_total < (float) $s['min_cart_total'] ) {
			return 'below_min';
		}
		if ( $row->user_id && $s['exclude_roles'] ) {
			$user = get_userdata( (int) $row->user_id );
			if ( $user && array_intersect( (array) $user->roles, $s['exclude_roles'] ) ) {
				return 'role';
			}
		}
		// Ограничение на честотата: нова поредица само ако клиентът не е получавал писма скоро.
		if ( 0 === (int) $row->emails_sent && (int) $s['frequency_days'] > 0 ) {
			global $wpdb;
			$t      = SI_Install::tables();
			$recent = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM {$t['carts']} WHERE email = %s AND id <> %d AND last_email_at >= %s",
				$row->email,
				$row->id,
				self::gmt( $now - (int) $s['frequency_days'] * DAY_IN_SECONDS )
			) );
			if ( $recent ) {
				return 'frequency';
			}
		}
		return '';
	}

	/** Клиентът вече е поръчал (напр. от друго устройство) – не му пишем. */
	private static function has_ordered_since( $row ) {
		$ids = wc_get_orders( array(
			'billing_email' => $row->email,
			'date_created'  => '>' . strtotime( $row->abandoned_at . ' UTC' ),
			'status'        => array( 'processing', 'completed', 'on-hold' ),
			'limit'         => 1,
			'return'        => 'ids',
		) );
		return ! empty( $ids );
	}

	/* ---------- Купони ---------- */

	public static function coupon_label( $type, $amount, $currency = '' ) {
		if ( 'free_shipping' === $type ) {
			return __( 'free delivery', 'store-insights' );
		}
		if ( 'fixed_cart' === $type ) {
			return self::plain_price( $amount, $currency ) . __( ' discount', 'store-insights' );
		}
		return rtrim( rtrim( number_format( (float) $amount, 2, '.', '' ), '0' ), '.' ) . __( '% discount', 'store-insights' );
	}

	public static function plain_price( $amount, $currency = '' ) {
		$args = $currency ? array( 'currency' => $currency ) : array();
		return html_entity_decode( wp_strip_all_tags( wc_price( $amount, $args ) ), ENT_QUOTES, 'UTF-8' );
	}

	private static function ensure_coupon( $row, $step, $s ) {
		$want_fs   = 'free_shipping' === $step['coupon_type'];
		$want_type = $want_fs ? 'fixed_cart' : $step['coupon_type'];
		$want_amt  = $want_fs ? 0.0 : (float) $step['coupon_amount'];

		// Ако от предишна стъпка има активен купон със същите условия – ползваме него.
		if ( $row->coupon_code ) {
			$old = new WC_Coupon( $row->coupon_code );
			if ( $old->get_id() && 0 === (int) $old->get_usage_count() ) {
				$exp   = $old->get_date_expires();
				$valid = ! $exp || $exp->getTimestamp() > time();
				$same  = $old->get_discount_type() === $want_type
					&& abs( (float) $old->get_amount() - $want_amt ) < 0.001
					&& (bool) $old->get_free_shipping() === $want_fs;
				if ( $valid && $same ) {
					return $row->coupon_code;
				}
			}
		}

		if ( ! $want_fs && $want_amt <= 0 ) {
			return '';
		}

		$prefix = $s['coupon_prefix'] ? $s['coupon_prefix'] : 'back-';
		$code   = strtolower( $prefix . wp_generate_password( 8, false, false ) );
		$coupon = new WC_Coupon();
		$coupon->set_code( $code );
		$coupon->set_discount_type( $want_type );
		$coupon->set_amount( $want_amt );
		$coupon->set_free_shipping( $want_fs );
		$coupon->set_individual_use( (bool) $s['coupon_individual'] );
		$coupon->set_exclude_sale_items( (bool) $s['coupon_exclude_sale'] );
		$coupon->set_usage_limit( 1 );
		$coupon->set_usage_limit_per_user( 1 );
		$coupon->set_date_expires( time() + max( 1, (int) $step['coupon_days'] ) * DAY_IN_SECONDS );
		$coupon->set_email_restrictions( array( $row->email ) );
		$coupon->set_description( __( 'IZOT Insights – abandoned cart #', 'store-insights' ) . $row->id );
		$coupon->save();

		return $coupon->get_id() ? $code : '';
	}

	/* ---------- Изпращане ---------- */

	/** Sends an HTML email in the WooCommerce template, with the sender settings of IZOT Insights. */
	public static function mail( $to, $subject, $heading, $body ) {
		$s          = SI_Settings::all();
		$from_name  = trim( (string) $s['from_name'] );
		$from_email = sanitize_email( $s['from_email'] );
		$name_cb    = function ( $value ) use ( $from_name ) {
			return '' !== $from_name ? $from_name : $value;
		};
		$email_cb   = function ( $value ) use ( $from_email ) {
			return is_email( $from_email ) ? $from_email : $value;
		};
		add_filter( 'woocommerce_email_from_name', $name_cb, 99 );
		add_filter( 'woocommerce_email_from_address', $email_cb, 99 );
		$headers = "Content-Type: text/html\r\n";
		if ( is_email( $s['reply_to'] ) ) {
			$headers .= 'Reply-To: ' . sanitize_email( $s['reply_to'] ) . "\r\n";
		}
		$sent = WC()->mailer()->send( $to, $subject, WC()->mailer()->wrap_message( $heading, $body ), $headers );
		remove_filter( 'woocommerce_email_from_name', $name_cb, 99 );
		remove_filter( 'woocommerce_email_from_address', $email_cb, 99 );
		return $sent;
	}

	public static function send( $row, $step, $coupon_code ) {
		$s = SI_Settings::all();
		list( $subject, $html ) = self::render_email( $row, $step, $coupon_code );

		$from_name  = trim( (string) $s['from_name'] );
		$from_email = sanitize_email( $s['from_email'] );
		$name_cb    = function ( $value ) use ( $from_name ) {
			return '' !== $from_name ? $from_name : $value;
		};
		$email_cb   = function ( $value ) use ( $from_email ) {
			return is_email( $from_email ) ? $from_email : $value;
		};
		add_filter( 'woocommerce_email_from_name', $name_cb, 99 );
		add_filter( 'woocommerce_email_from_address', $email_cb, 99 );

		$headers = "Content-Type: text/html\r\n";
		if ( is_email( $s['reply_to'] ) ) {
			$headers .= 'Reply-To: ' . sanitize_email( $s['reply_to'] ) . "\r\n";
		}
		$sent = WC()->mailer()->send( $row->email, $subject, $html, $headers );

		remove_filter( 'woocommerce_email_from_name', $name_cb, 99 );
		remove_filter( 'woocommerce_email_from_address', $email_cb, 99 );
		return $sent;
	}

	private static function notify_admin( $row, $s ) {
		$to    = is_email( $s['admin_notify_email'] ) ? $s['admin_notify_email'] : get_option( 'admin_email' );
		$items = json_decode( (string) $row->items, true );
		$body  = __( '<p>Customer: ', 'store-insights' ) . ( $row->email ? esc_html( $row->email ) : __( 'guest without an email', 'store-insights' ) ) . __( '<br>Source: ', 'store-insights' ) . esc_html( $row->source . ' / ' . $row->medium ) . '</p>'
			. self::items_html( is_array( $items ) ? $items : array(), $row->currency )
			. '<p><a href="' . esc_url( admin_url( 'admin.php?page=store-insights&tab=carts&status=abandoned' ) ) . __( '">Open in IZOT Insights</a></p>', 'store-insights' );
		$subject = __( 'Abandoned cart for ', 'store-insights' ) . self::plain_price( $row->cart_total, $row->currency );
		WC()->mailer()->send( $to, $subject, WC()->mailer()->wrap_message( __( 'Abandoned cart', 'store-insights' ), $body ) );
	}

	/**
	 * Сглобява писмото. $step е масив с subject, heading, body, coupon_type, coupon_amount, coupon_days.
	 * Връща array( тема, HTML ).
	 */
	public static function render_email( $row, $step, $coupon_code ) {
		$s        = SI_Settings::all();
		$items    = json_decode( (string) $row->items, true );
		$items    = is_array( $items ) ? $items : array();
		$currency = ! empty( $row->currency ) ? $row->currency : get_woocommerce_currency();
		$recover  = add_query_arg( 'si_recover', $row->token, home_url( '/' ) );
		$unsub    = add_query_arg( 'si_unsub', $row->token, home_url( '/' ) );
		$first    = trim( (string) $row->first_name );
		$site     = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );

		$label   = '';
		$expires = '';
		if ( $coupon_code ) {
			$c = new WC_Coupon( $coupon_code );
			if ( $c->get_id() ) {
				$label = self::coupon_label( $c->get_free_shipping() ? 'free_shipping' : $c->get_discount_type(), $c->get_amount(), $currency );
				$exp   = $c->get_date_expires();
				$ts    = $exp ? $exp->getTimestamp() : 0;
			} else { // преглед / тест
				$label = self::coupon_label( $step['coupon_type'], $step['coupon_amount'], $currency );
				$ts    = time() + max( 1, (int) $step['coupon_days'] ) * DAY_IN_SECONDS;
			}
			$expires = $ts ? date_i18n( get_option( 'date_format' ), $ts ) : '';
		}

		$text = array(
			'{first_name}'     => esc_html( $first ),
			'{greeting}'       => $first ? __( 'Hello, ', 'store-insights' ) . esc_html( $first ) . '!' : __( 'Hello!', 'store-insights' ),
			'{site_name}'      => esc_html( $site ),
			'{cart_total}'     => esc_html( self::plain_price( $row->cart_total, $currency ) ),
			'{coupon_code}'    => esc_html( strtoupper( $coupon_code ) ),
			'{coupon_amount}'  => esc_html( $label ),
			'{coupon_expires}' => esc_html( $expires ),
		);
		// Линковете може да са минали през визуалния редактор като http://{recover_url} или %7Brecover_url%7D.
		foreach ( array( 'recover_url' => $recover, 'unsubscribe_url' => $unsub ) as $key => $url ) {
			foreach ( array( '{' . $key . '}', '%7B' . $key . '%7D' ) as $token ) {
				$text[ 'https://' . $token ] = esc_url( $url );
				$text[ 'http://' . $token ]  = esc_url( $url );
				$text[ $token ]              = esc_url( $url );
			}
		}

		$subject = html_entity_decode( strtr( $step['subject'], $text ), ENT_QUOTES, 'UTF-8' );
		$heading = html_entity_decode( strtr( $step['heading'], $text ), ENT_QUOTES, 'UTF-8' );

		$blocks = array(
			'{cart_items}'     => self::items_html( $items, $currency ),
			'{recover_button}' => self::button_html( $recover, $s ),
			'{coupon_block}'   => $coupon_code ? self::coupon_html( $coupon_code, $label, $expires ) : '',
		);

		$body = wpautop( wp_kses_post( $step['body'] ) );
		// Блоковете, стоящи сами в абзац, заменят целия абзац (валиден HTML, без празни редове).
		$body = preg_replace_callback(
			'#<p[^>]*>\s*(\{(?:cart_items|recover_button|coupon_block)\})\s*</p>#',
			function ( $m ) use ( $blocks ) {
				return $blocks[ $m[1] ];
			},
			$body
		);
		$body = strtr( $body, $text + $blocks );

		$note  = strtr( esc_html( (string) $s['footer_note'] ), $text );
		$body .= '<p style="font-size:12px;color:#888888;margin-top:28px;">' . $note . ' <a href="' . esc_url( $unsub ) . __( '" style="color:#888888;">No more reminders, please</a>.</p>', 'store-insights' );

		return array( $subject, WC()->mailer()->wrap_message( $heading, $body ) );
	}

	public static function items_html( $items, $currency ) {
		$rows  = '';
		$total = 0.0;
		foreach ( $items as $it ) {
			$pid     = ! empty( $it['variation_id'] ) ? (int) $it['variation_id'] : (int) $it['product_id'];
			$product = wc_get_product( $pid );
			$img     = '';
			if ( $product && $product->get_image_id() ) {
				$src = wp_get_attachment_image_url( $product->get_image_id(), 'thumbnail' );
				if ( $src ) {
					$img = '<img src="' . esc_url( $src ) . '" width="56" height="56" alt="" style="display:block;border-radius:4px;">';
				}
			}
			$line   = (float) $it['price'] * (int) $it['qty'];
			$total += $line;
			$rows  .= '<tr>'
				. '<td style="padding:8px 8px 8px 0;width:56px;border-bottom:1px solid #eeeeee;">' . $img . '</td>'
				. '<td style="padding:8px;border-bottom:1px solid #eeeeee;">' . esc_html( $it['name'] ) . ' &times; ' . (int) $it['qty'] . '</td>'
				. '<td style="padding:8px 0;text-align:right;white-space:nowrap;border-bottom:1px solid #eeeeee;">' . wc_price( $line, array( 'currency' => $currency ) ) . '</td>'
				. '</tr>';
		}
		$rows .= __( '<tr><td></td><td style="padding:8px;"><strong>Total</strong></td><td style="padding:8px 0;text-align:right;white-space:nowrap;"><strong>', 'store-insights' ) . wc_price( $total, array( 'currency' => $currency ) ) . '</strong></td></tr>';

		return '<table cellspacing="0" cellpadding="0" style="width:100%;border-collapse:collapse;margin:12px 0;">' . $rows . '</table>';
	}

	private static function button_html( $url, $s ) {
		$color = sanitize_hex_color( $s['button_color'] );
		$color = $color ? $color : get_option( 'woocommerce_email_base_color', '#7f54b3' );
		$text  = trim( (string) $s['button_text'] ) ? $s['button_text'] : __( 'Complete your order', 'store-insights' );
		return '<p style="text-align:center;margin:24px 0;"><a href="' . esc_url( $url ) . '" style="background:' . esc_attr( $color ) . ';color:#ffffff;padding:13px 26px;border-radius:4px;text-decoration:none;font-weight:bold;display:inline-block;">' . esc_html( $text ) . '</a></p>';
	}

	private static function coupon_html( $code, $label, $expires ) {
		return '<div style="border:2px dashed #cccccc;border-radius:6px;padding:14px;text-align:center;margin:16px 0;">'
			. __( 'Your code for <strong>', 'store-insights' ) . esc_html( $label ) . '</strong>: '
			. '<span style="font-size:18px;font-weight:bold;letter-spacing:1px;">' . esc_html( strtoupper( $code ) ) . '</span><br>'
			. '<span style="font-size:13px;color:#666666;">' . ( $expires ? __( 'Valid until ', 'store-insights' ) . esc_html( $expires ) . '. ' : '' ) . __( 'Applied automatically when you continue from the button.</span>', 'store-insights' )
			. '</div>';
	}
}
