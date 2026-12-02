<?php
defined( 'ABSPATH' ) || exit;

/**
 * Back-in-stock notifications.
 *
 * On the page of an out-of-stock product (or variation) the customer leaves an email.
 * When the product is back in stock, they get an email with a link to buy it.
 * The form works with cached pages (no nonce; a hidden field and a per-IP limit protect it from bots).
 */
class SI_Stock_Alerts {

	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'handle_cancel' ), 6 );
		add_action( 'si_stock_alerts_send', array( __CLASS__, 'process' ) );
		add_action( 'woocommerce_product_set_stock_status', array( __CLASS__, 'stock_changed' ), 10, 2 );
		add_action( 'woocommerce_variation_set_stock_status', array( __CLASS__, 'stock_changed' ), 10, 2 );
		add_action( 'wp_ajax_si_bis_subscribe', array( __CLASS__, 'subscribe' ) );
		add_action( 'wp_ajax_nopriv_si_bis_subscribe', array( __CLASS__, 'subscribe' ) );
		if ( SI_Settings::get( 'bis_enabled' ) ) {
			add_action( 'woocommerce_single_product_summary', array( __CLASS__, 'form' ), 35 );
		}
	}

	/* ---------- Form on the product page ---------- */

	public static function form() {
		global $product;
		if ( ! $product instanceof WC_Product ) {
			return;
		}
		$variable = $product->is_type( 'variable' );
		if ( ! $variable && $product->is_in_stock() ) {
			return;
		}
		$s     = SI_Settings::all();
		$email = is_user_logged_in() ? wp_get_current_user()->user_email : '';

		wp_enqueue_style( 'si-stock-alerts', SI_URL . 'assets/stock-alerts.css', array(), SI_VERSION );
		wp_enqueue_script( 'si-stock-alerts', SI_URL . 'assets/stock-alerts.js', array( 'jquery' ), SI_VERSION, true );
		wp_localize_script( 'si-stock-alerts', 'SI_BIS', array(
			'ajax'    => admin_url( 'admin-ajax.php' ),
			'sending' => __( 'Sending…', 'store-insights' ),
			'error'   => __( 'Something went wrong. Please try again.', 'store-insights' ),
			'invalid' => __( 'Please enter a valid email address.', 'store-insights' ),
		) );
		?>
		<?php // Variable product: shown when the chosen variation is out of stock (or straight away if all variations are). ?>
		<div class="<?php echo esc_attr( self::box_class() ); ?>" style="<?php echo esc_attr( self::style_vars() ); ?>" data-product="<?php echo (int) $product->get_id(); ?>"<?php echo ( $variable && $product->is_in_stock() ) ? ' hidden' : ''; ?>>
			<span class="si-bis-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M6 16V11a6 6 0 0 1 12 0v5l1.5 2h-15z"></path><path d="M10 20.5a2 2 0 0 0 4 0"></path></svg></span>
			<form class="si-bis-form" novalidate>
				<p class="si-bis-title"><?php echo esc_html( $s['bis_heading'] ); ?></p>
				<?php if ( '' !== trim( (string) $s['bis_note'] ) ) : ?>
					<p class="si-bis-note"><?php echo esc_html( $s['bis_note'] ); ?></p>
				<?php endif; ?>
				<div class="si-bis-row">
					<label class="screen-reader-text" for="si-bis-email-<?php echo (int) $product->get_id(); ?>"><?php esc_html_e( 'Email', 'store-insights' ); ?></label>
					<input type="email" id="si-bis-email-<?php echo (int) $product->get_id(); ?>" name="email" value="<?php echo esc_attr( $email ); ?>" placeholder="<?php esc_attr_e( 'Your email', 'store-insights' ); ?>" autocomplete="email" required>
					<button type="submit" class="button alt si-bis-btn"><?php echo esc_html( $s['bis_button'] ); ?></button>
				</div>
				<input type="hidden" name="product_id" value="<?php echo (int) $product->get_id(); ?>">
				<input type="hidden" name="variation_id" value="0">
				<p class="si-bis-hp" aria-hidden="true"><input type="text" name="website" tabindex="-1" autocomplete="off"></p>
				<p class="si-bis-msg" role="status" aria-live="polite"></p>
			</form>
		</div>
		<?php
	}

	/** CSS variables with the colours chosen in the settings (empty = theme/default). */
	public static function style_vars( $s = null ) {
		$s    = $s ? $s : SI_Settings::all();
		$map  = array( 'bis_bg' => '--si-bis-bg', 'bis_border' => '--si-bis-border', 'bis_text' => '--si-bis-text', 'bis_btn_bg' => '--si-bis-btn-bg', 'bis_btn_text' => '--si-bis-btn-text' );
		$vars = array();
		foreach ( $map as $key => $var ) {
			$c = sanitize_hex_color( (string) ( $s[ $key ] ?? '' ) );
			if ( $c ) {
				$vars[] = $var . ':' . $c;
			}
		}
		$radius = absint( $s['bis_radius'] ?? 14 );
		$vars[] = '--si-bis-radius:' . min( 30, 8 === $radius ? 14 : $radius ) . 'px'; // 8 was the old default – now like the shipping banner
		return implode( ';', $vars );
	}

	/** has-btn = own button colours (otherwise the button keeps the theme style). */
	public static function box_class( $s = null ) {
		$s = $s ? $s : SI_Settings::all();
		return 'si-bis' . ( sanitize_hex_color( (string) ( $s['bis_btn_bg'] ?? '' ) ) || sanitize_hex_color( (string) ( $s['bis_btn_text'] ?? '' ) ) ? ' has-btn' : '' );
	}

	/** AJAX: saves the request. */
	public static function subscribe() {
		$fail = function ( $msg ) {
			wp_send_json_error( array( 'message' => $msg ) );
		};
		if ( ! empty( $_POST['website'] ) ) { // hidden field filled = bot
			wp_send_json_success( array( 'message' => __( 'Done! We will email you as soon as it is back in stock.', 'store-insights' ) ) );
		}
		$email = sanitize_email( wp_unslash( $_POST['email'] ?? '' ) );
		if ( ! is_email( $email ) ) {
			$fail( __( 'Please enter a valid email address.', 'store-insights' ) );
		}
		// Limit: up to 10 requests per hour from one IP.
		$key  = 'si_bis_' . md5( SI_Geo::client_ip() . wp_salt( 'nonce' ) );
		$hits = (int) get_transient( $key );
		if ( $hits >= 10 ) {
			$fail( __( 'Too many requests. Please try again later.', 'store-insights' ) );
		}
		set_transient( $key, $hits + 1, HOUR_IN_SECONDS );

		$pid = absint( $_POST['product_id'] ?? 0 );
		$vid = absint( $_POST['variation_id'] ?? 0 );
		$p   = wc_get_product( $vid ? $vid : $pid );
		if ( ! $p || ( $vid && (int) $p->get_parent_id() !== $pid ) || 'publish' !== get_post_status( $pid ) ) {
			$fail( __( 'This product was not found.', 'store-insights' ) );
		}
		if ( $p->is_in_stock() ) {
			$fail( __( 'Good news – it is in stock right now, you can order it.', 'store-insights' ) );
		}

		global $wpdb;
		$t   = SI_Install::tables();
		$geo = SI_Geo::locate();
		$wpdb->query( $wpdb->prepare(
			"INSERT INTO {$t['alerts']} (product_id, variation_id, email, user_id, country, token, status, created_at)
			 VALUES (%d, %d, %s, %d, %s, %s, 'waiting', %s)
			 ON DUPLICATE KEY UPDATE status = 'waiting', notified_at = NULL, created_at = VALUES(created_at)",
			$pid, $vid, $email, get_current_user_id(), $geo['country'], bin2hex( random_bytes( 16 ) ), current_time( 'mysql', true )
		) );
		do_action( 'si_stock_alert_created', $pid, $vid, $email );
		wp_send_json_success( array( 'message' => __( 'Done! We will email you as soon as it is back in stock.', 'store-insights' ) ) );
	}

	/* ---------- Sending ---------- */

	/** When a product/variation is back in stock, send within a minute (and the 15-minute cron as a fallback). */
	public static function stock_changed( $product_id, $status ) {
		if ( 'instock' === $status && ! wp_next_scheduled( 'si_stock_alerts_send' ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'si_stock_alerts_send' );
		}
	}

	public static function process() {
		global $wpdb;
		$t    = SI_Install::tables();
		$rows = $wpdb->get_results( "SELECT * FROM {$t['alerts']} WHERE status = 'waiting' ORDER BY id ASC LIMIT 300" ); // phpcs:ignore
		$sent = 0;
		$seen = array();
		foreach ( $rows as $r ) {
			$key = $r->product_id . ':' . $r->variation_id;
			if ( ! isset( $seen[ $key ] ) ) {
				$p            = wc_get_product( $r->variation_id ? (int) $r->variation_id : (int) $r->product_id );
				$seen[ $key ] = ! $p ? 'gone' : ( $p->is_in_stock() && 'publish' === get_post_status( (int) $r->product_id ) ? $p : 'wait' );
			}
			if ( 'gone' === $seen[ $key ] ) {
				$wpdb->update( $t['alerts'], array( 'status' => 'cancelled' ), array( 'id' => $r->id ) );
				continue;
			}
			if ( 'wait' === $seen[ $key ] || $sent >= 100 ) {
				continue;
			}
			if ( self::send( $r, $seen[ $key ] ) ) {
				$wpdb->update( $t['alerts'], array( 'status' => 'sent', 'notified_at' => current_time( 'mysql', true ) ), array( 'id' => $r->id ) );
				$sent++;
			}
		}
		// Old requests are not kept for longer than needed.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$t['alerts']} WHERE status <> 'waiting' AND created_at < %s", gmdate( 'Y-m-d H:i:s', time() - 180 * DAY_IN_SECONDS ) ) );
		return $sent;
	}

	public static function send( $r, $p ) {
		$name = wp_strip_all_tags( $p->get_name() );
		$url  = add_query_arg( array( 'utm_source' => 'izot-insights', 'utm_medium' => 'email', 'utm_campaign' => 'back-in-stock' ), $p->get_permalink() );
		$img  = $p->get_image_id() ? wp_get_attachment_image_url( $p->get_image_id(), 'woocommerce_thumbnail' ) : '';
		if ( ! $img && $p->get_parent_id() ) {
			$parent = wc_get_product( $p->get_parent_id() );
			$img    = $parent && $parent->get_image_id() ? wp_get_attachment_image_url( $parent->get_image_id(), 'woocommerce_thumbnail' ) : '';
		}
		$color  = sanitize_hex_color( (string) SI_Settings::get( 'button_color' ) );
		$color  = $color ? $color : get_option( 'woocommerce_email_base_color', '#7f54b3' );
		$cancel = add_query_arg( 'si_bis_cancel', $r->token, home_url( '/' ) );

		/* translators: %s: product name */
		$subject = sprintf( __( '“%s” is back in stock', 'store-insights' ), $name );
		$body    = '<p>' . esc_html__( 'Hello!', 'store-insights' ) . '</p>'
			. '<p>' . esc_html__( 'The product you asked about is available again:', 'store-insights' ) . '</p>'
			. '<table cellspacing="0" cellpadding="0" style="width:100%;margin:16px 0;"><tr>'
			. ( $img ? '<td style="width:96px;padding-right:14px;"><img src="' . esc_url( $img ) . '" width="96" alt="" style="display:block;border-radius:6px;"></td>' : '' )
			. '<td><strong style="font-size:16px;">' . esc_html( $name ) . '</strong><br>' . wp_kses_post( $p->get_price_html() ) . '</td></tr></table>'
			. '<p style="text-align:center;margin:24px 0;"><a href="' . esc_url( $url ) . '" style="background:' . esc_attr( $color ) . ';color:#ffffff;padding:13px 26px;border-radius:4px;text-decoration:none;font-weight:bold;display:inline-block;">' . esc_html__( 'Buy now', 'store-insights' ) . '</a></p>'
			. '<p>' . esc_html__( 'Quantities may be limited, so we recommend not waiting too long.', 'store-insights' ) . '</p>'
			. '<p style="font-size:12px;color:#888888;margin-top:28px;">' . esc_html__( 'You are receiving this email because you asked to be notified when this product is back in stock.', 'store-insights' )
			. ' <a href="' . esc_url( $cancel ) . '" style="color:#888888;">' . esc_html__( 'Cancel this notification', 'store-insights' ) . '</a>.</p>';

		return SI_Recovery::mail( $r->email, $subject, __( 'Back in stock', 'store-insights' ), $body );
	}

	/** Link from the email: cancels the request. */
	public static function handle_cancel() {
		if ( empty( $_GET['si_bis_cancel'] ) ) {
			return;
		}
		$token = SI_Tracker::clean_id( wp_unslash( $_GET['si_bis_cancel'] ) );
		if ( $token ) {
			global $wpdb;
			$t = SI_Install::tables();
			$wpdb->update( $t['alerts'], array( 'status' => 'cancelled' ), array( 'token' => $token ) );
		}
		if ( function_exists( 'wc_add_notice' ) ) {
			wc_add_notice( __( 'The notification has been cancelled.', 'store-insights' ), 'success' );
		}
		wp_safe_redirect( wc_get_page_permalink( 'shop' ) );
		exit;
	}

	/* ---------- Data for the reports ---------- */

	/** Waiting requests per product (variations added to their product): [product_id => count]. */
	public static function waiting_by_product() {
		global $wpdb;
		$t = SI_Install::tables();
		return array_map( 'intval', wp_list_pluck( $wpdb->get_results( "SELECT product_id, COUNT(*) c FROM {$t['alerts']} WHERE status = 'waiting' GROUP BY product_id", OBJECT_K ), 'c' ) ); // phpcs:ignore
	}
}
