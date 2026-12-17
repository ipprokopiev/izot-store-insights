<?php
defined( 'ABSPATH' ) || exit;

/**
 * Filament offer at checkout: when the cart holds only spare parts or tools (and no filament), a window
 * offers the best-selling filaments before payment.
 * Moved here from the separate plugin “Филаменти – предложение при поръчка” 1.1.0.
 * Same option (fu_settings), cache (fu_products_cache) and AJAX endpoints (wc-ajax=fu_state / fu_dismiss),
 * so saved settings keep working. New: statistics (shown / added / declined) in option si_upsell_stats.
 * Settings: IZOT Insights → Settings → Filament offer.
 */
class SI_Upsell {

	const OPTION      = 'fu_settings';
	const STATS       = 'si_upsell_stats';
	const SESSION_KEY = 'fu_dismissed';

	/** Default category slugs (resolved to IDs on first use). */
	const DEFAULT_TRIGGER_SLUGS  = array( 'rezervni-chasti-za-3d-printeri', 'instrumenti' );
	const DEFAULT_FILAMENT_SLUGS = array( 'filamenti-za-3d-printeri' );

	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'wc_ajax_fu_state', array( __CLASS__, 'ajax_state' ) );
		add_action( 'wc_ajax_fu_dismiss', array( __CLASS__, 'ajax_dismiss' ) );
		add_action( 'wc_ajax_fu_added', array( __CLASS__, 'ajax_added' ) );
		add_action( 'woocommerce_thankyou', array( __CLASS__, 'reset_dismissed' ) ); // a new order may show the offer again
		add_action( 'admin_post_si_save_upsell', array( __CLASS__, 'save' ) );
		add_action( 'admin_init', array( __CLASS__, 'old_page_redirect' ) );
	}

	/** The old settings page (WooCommerce → Предложение за филаменти) now opens in Insights. */
	public static function old_page_redirect() {
		if ( isset( $_GET['page'] ) && 'filament-upsell' === $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification
			wp_safe_redirect( self::page_url() );
			exit;
		}
	}

	public static function page_url( $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => 'store-insights', 'tab' => 'settings', 'section' => 'upsell' ), $args ), admin_url( 'admin.php' ) );
	}

	/* ---------- Settings ---------- */

	public static function default_texts() {
		return array(
			'headline'      => __( 'Don’t forget the filament!', 'store-insights' ),
			'text'          => __( 'You are ordering spare parts or tools – add filament to the same order and save a separate delivery.', 'store-insights' ),
			'add_label'     => __( 'Add', 'store-insights' ),
			'decline_label' => __( 'No, thanks – continue', 'store-insights' ),
			'link_label'    => __( 'See all filaments', 'store-insights' ),
		);
	}

	public static function defaults() {
		return array(
			'enabled'       => 1,
			'test_mode'     => 1,
			'on_checkout'   => 1,
			'on_cart'       => 1,
			'require_all'   => 1,
			'trigger_cats'  => null, // null = not configured yet → default slugs
			'filament_cats' => null,
			'count'         => 4,
			'product_ids'   => '',
			'category_url'  => '',
			'headline'      => '',
			'text'          => '',
			'add_label'     => '',
			'decline_label' => '',
			'link_label'    => '',
		);
	}

	/** Saved settings + defaults; empty texts are replaced by the translated defaults. */
	public static function get() {
		$saved = get_option( self::OPTION, array() );
		$s     = wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
		if ( null === $s['trigger_cats'] ) {
			$s['trigger_cats'] = self::slugs_to_ids( self::DEFAULT_TRIGGER_SLUGS );
		}
		if ( null === $s['filament_cats'] ) {
			$s['filament_cats'] = self::slugs_to_ids( self::DEFAULT_FILAMENT_SLUGS );
		}
		foreach ( self::default_texts() as $key => $default ) {
			if ( '' === trim( (string) $s[ $key ] ) ) {
				$s[ $key ] = $default;
			}
		}
		$s['count'] = max( 1, min( 8, (int) $s['count'] ) );
		return $s;
	}

	/** Raw saved values (empty texts stay empty – for the form). */
	public static function raw() {
		return wp_parse_args( (array) get_option( self::OPTION, array() ), self::defaults() );
	}

	private static function slugs_to_ids( $slugs ) {
		$ids = array();
		foreach ( $slugs as $slug ) {
			$term = get_term_by( 'slug', $slug, 'product_cat' );
			if ( $term && ! is_wp_error( $term ) ) {
				$ids[] = (int) $term->term_id;
			}
		}
		return $ids;
	}

	public static function sanitize( $in ) {
		$in  = is_array( $in ) ? $in : array();
		$out = array();
		foreach ( array( 'enabled', 'test_mode', 'on_checkout', 'on_cart', 'require_all' ) as $k ) {
			$out[ $k ] = empty( $in[ $k ] ) ? 0 : 1;
		}
		foreach ( array( 'trigger_cats', 'filament_cats' ) as $k ) {
			$out[ $k ] = isset( $in[ $k ] ) ? array_values( array_filter( array_map( 'absint', (array) $in[ $k ] ) ) ) : array();
		}
		$out['count']        = max( 1, min( 8, isset( $in['count'] ) ? absint( $in['count'] ) : 4 ) );
		$ids                 = isset( $in['product_ids'] ) ? preg_split( '/[^0-9]+/', (string) $in['product_ids'] ) : array();
		$out['product_ids']  = implode( ', ', array_filter( array_map( 'absint', $ids ) ) );
		$out['category_url'] = isset( $in['category_url'] ) ? esc_url_raw( trim( (string) $in['category_url'] ) ) : '';
		foreach ( array( 'headline', 'add_label', 'decline_label', 'link_label' ) as $k ) {
			$out[ $k ] = isset( $in[ $k ] ) ? sanitize_text_field( $in[ $k ] ) : '';
		}
		$out['text'] = isset( $in['text'] ) ? sanitize_textarea_field( $in['text'] ) : '';
		delete_transient( 'fu_products_cache' ); // settings changed → new suggestions
		return $out;
	}

	public static function save() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'store-insights' ) );
		}
		check_admin_referer( 'si_save_upsell' );
		$in = isset( $_POST['fu'] ) && is_array( $_POST['fu'] ) ? wp_unslash( $_POST['fu'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- sanitised below
		update_option( self::OPTION, self::sanitize( $in ), true );
		if ( ! empty( $_POST['fu_reset_stats'] ) ) {
			delete_option( self::STATS );
		}
		wp_safe_redirect( self::page_url( array( 'saved' => 1 ) ) );
		exit;
	}

	/* ---------- Statistics ---------- */

	public static function stats() {
		$s = get_option( self::STATS, array() );
		return wp_parse_args( is_array( $s ) ? $s : array(), array( 'shown' => 0, 'added' => 0, 'declined' => 0, 'since' => 0 ) );
	}

	private static function bump( $key ) {
		$s = self::stats();
		if ( ! $s['since'] ) {
			$s['since'] = time();
		}
		$s[ $key ] = (int) $s[ $key ] + 1;
		update_option( self::STATS, $s, false );
	}

	/** Only real customers count (not test mode, not the shop staff). */
	private static function counts( $s ) {
		return ! $s['test_mode'] && ! current_user_can( 'manage_woocommerce' );
	}

	/* ---------- Front end ---------- */

	private static function user_eligible( $s ) {
		return ! $s['test_mode'] || current_user_can( 'manage_woocommerce' );
	}

	public static function enqueue() {
		// Only the cart and the checkout show the offer – no settings read or category lookups anywhere else.
		if ( ! function_exists( 'is_cart' ) || ! ( is_cart() || is_checkout() ) ) {
			return;
		}
		$s = self::get();
		if ( ! $s['enabled'] || ! self::user_eligible( $s ) ) {
			return;
		}
		$context = '';
		if ( $s['on_checkout'] && function_exists( 'is_checkout' ) && is_checkout() && ! is_wc_endpoint_url( 'order-received' ) && ! is_wc_endpoint_url( 'order-pay' ) ) {
			$context = 'checkout';
		} elseif ( $s['on_cart'] && function_exists( 'is_cart' ) && is_cart() ) {
			$context = 'cart';
		}
		if ( ! $context ) {
			return;
		}
		wp_enqueue_style( 'si-upsell', SI_URL . 'assets/upsell/fu-modal.css', array(), SI_VERSION );
		wp_enqueue_script( 'si-upsell', SI_URL . 'assets/upsell/fu-modal.js', array( 'jquery' ), SI_VERSION, true );
		wp_localize_script( 'si-upsell', 'fuData', array(
			'context'     => $context,
			'stateUrl'    => WC_AJAX::get_endpoint( 'fu_state' ),
			'dismissUrl'  => WC_AJAX::get_endpoint( 'fu_dismiss' ),
			'addedUrl'    => WC_AJAX::get_endpoint( 'fu_added' ),
			'addUrl'      => WC_AJAX::get_endpoint( 'add_to_cart' ),
			'checkoutUrl' => wc_get_checkout_url(),
			'testMode'    => (bool) $s['test_mode'],
			'i18n'        => array(
				'adding'   => __( 'Adding…', 'store-insights' ),
				'added'    => __( 'Added ✓', 'store-insights' ),
				'addedMsg' => __( 'The filament was added to the order.', 'store-insights' ),
				'error'    => __( 'Could not add it. Please try again.', 'store-insights' ),
				'continue' => __( 'Continue to payment', 'store-insights' ),
				'done'     => __( 'Done', 'store-insights' ),
			),
		) );
	}

	/** Category IDs plus all their descendants. */
	private static function expand_cats( $ids ) {
		$all = array();
		foreach ( (array) $ids as $id ) {
			$id    = (int) $id;
			$all[] = $id;
			$kids  = get_term_children( $id, 'product_cat' );
			if ( ! is_wp_error( $kids ) ) {
				$all = array_merge( $all, array_map( 'intval', $kids ) );
			}
		}
		return array_values( array_unique( $all ) );
	}

	public static function should_show( $s ) {
		if ( ! $s['enabled'] || ! self::user_eligible( $s ) ) {
			return false;
		}
		if ( ! function_exists( 'WC' ) || ! WC()->cart || WC()->cart->is_empty() ) {
			return false;
		}
		if ( ! $s['test_mode'] && WC()->session && WC()->session->get( self::SESSION_KEY ) ) {
			return false;
		}
		$filament = self::expand_cats( $s['filament_cats'] );
		$trigger  = self::expand_cats( $s['trigger_cats'] );
		if ( empty( $filament ) || empty( $trigger ) ) {
			return false;
		}
		$has_trigger = false;
		$all_trigger = true;
		foreach ( WC()->cart->get_cart() as $item ) {
			$cats = wc_get_product_term_ids( (int) $item['product_id'], 'product_cat' );
			if ( array_intersect( $cats, $filament ) ) {
				return false; // already has a filament → never show
			}
			if ( array_intersect( $cats, $trigger ) ) {
				$has_trigger = true;
			} else {
				$all_trigger = false;
			}
		}
		$show = $s['require_all'] ? ( $has_trigger && $all_trigger ) : $has_trigger;
		return (bool) apply_filters( 'fu_should_show', $show, $s );
	}

	/** @return WC_Product[] */
	public static function get_products( $s ) {
		$count = (int) $s['count'];
		$ids   = array();
		if ( '' !== trim( $s['product_ids'] ) ) {
			$ids = array_filter( array_map( 'absint', explode( ',', $s['product_ids'] ) ) );
		} else {
			$cached = get_transient( 'fu_products_cache' );
			if ( is_array( $cached ) ) {
				$ids = $cached;
			} else {
				$visibility = wc_get_product_visibility_term_ids();
				$exclude    = array_filter( array(
					isset( $visibility['outofstock'] ) ? $visibility['outofstock'] : 0,
					isset( $visibility['exclude-from-catalog'] ) ? $visibility['exclude-from-catalog'] : 0,
				) );
				$tax_query  = array(
					'relation' => 'AND',
					array(
						'taxonomy'         => 'product_cat',
						'field'            => 'term_id',
						'terms'            => array_map( 'intval', (array) $s['filament_cats'] ),
						'include_children' => true,
					),
				);
				if ( $exclude ) {
					$tax_query[] = array(
						'taxonomy' => 'product_visibility',
						'field'    => 'term_taxonomy_id',
						'terms'    => $exclude,
						'operator' => 'NOT IN',
					);
				}
				$q   = new WP_Query( array(
					'post_type'      => 'product',
					'post_status'    => 'publish',
					'posts_per_page' => 24,
					'fields'         => 'ids',
					'no_found_rows'  => true,
					'tax_query'      => $tax_query, // phpcs:ignore WordPress.DB.SlowDBQuery
					'meta_key'       => 'total_sales', // phpcs:ignore WordPress.DB.SlowDBQuery
					'orderby'        => array(
						'meta_value_num' => 'DESC',
						'date'           => 'DESC',
					),
				) );
				$ids = array_map( 'intval', $q->posts );
				set_transient( 'fu_products_cache', $ids, HOUR_IN_SECONDS );
			}
		}
		$ids      = apply_filters( 'fu_product_ids', $ids, $s );
		$products = array();
		foreach ( $ids as $id ) {
			$p = wc_get_product( $id );
			if ( ! $p || ! $p->is_visible() || ! $p->is_purchasable() || ! $p->is_in_stock() ) {
				continue;
			}
			$products[] = $p;
			if ( count( $products ) >= $count ) {
				break;
			}
		}
		return $products;
	}

	public static function category_url( $s ) {
		if ( ! empty( $s['category_url'] ) ) {
			return $s['category_url'];
		}
		$first = reset( $s['filament_cats'] );
		if ( $first ) {
			$link = get_term_link( (int) $first, 'product_cat' );
			if ( ! is_wp_error( $link ) ) {
				return $link;
			}
		}
		return wc_get_page_permalink( 'shop' );
	}

	/** Plain <img> straight from the attachment, so theme lazy loading does not swap it for an empty placeholder. */
	private static function image_html( $p ) {
		$id     = $p->get_image_id();
		$src    = $id ? wp_get_attachment_image_url( $id, 'woocommerce_thumbnail' ) : '';
		$srcset = $id ? wp_get_attachment_image_srcset( $id, 'woocommerce_thumbnail' ) : '';
		if ( ! $src ) {
			$src    = wc_placeholder_img_src( 'woocommerce_thumbnail' );
			$srcset = '';
		}
		return sprintf(
			'<img src="%1$s"%2$s sizes="(max-width: 600px) 88px, 200px" alt="%3$s" class="fu-product__photo skip-lazy no-lazyload" data-no-lazy="1" data-skip-lazy="1" loading="eager" decoding="async" width="300" height="300">',
			esc_url( $src ),
			$srcset ? ' srcset="' . esc_attr( $srcset ) . '"' : '',
			esc_attr( $p->get_name() )
		);
	}

	/** Discount percentage for simple products on sale, or 0. */
	private static function sale_percent( $p ) {
		if ( ! $p->is_on_sale() || ! $p->is_type( 'simple' ) ) {
			return 0;
		}
		$regular = (float) $p->get_regular_price();
		$sale    = (float) $p->get_sale_price();
		if ( $regular <= 0 || $sale <= 0 || $sale >= $regular ) {
			return 0;
		}
		return (int) round( ( $regular - $sale ) / $regular * 100 );
	}

	private static function render_modal( $s, $products ) {
		ob_start();
		?>
		<div class="fu-modal" id="fu-modal" hidden>
			<div class="fu-modal__backdrop" data-fu-dismiss></div>
			<div class="fu-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="fu-title" aria-describedby="fu-desc" tabindex="-1">
				<button type="button" class="fu-modal__close" data-fu-dismiss aria-label="<?php esc_attr_e( 'Close', 'store-insights' ); ?>">
					<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path d="M6 6l12 12M18 6L6 18" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" fill="none"/></svg>
				</button>
				<div class="fu-modal__head">
					<span class="fu-modal__badge">
						<svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9" fill="none" stroke="currentColor" stroke-width="2"/><circle cx="12" cy="12" r="3" fill="currentColor"/></svg>
						<?php esc_html_e( 'Recommended for your order', 'store-insights' ); ?>
					</span>
					<h2 id="fu-title" class="fu-modal__title"><?php echo esc_html( $s['headline'] ); ?></h2>
					<p id="fu-desc" class="fu-modal__text"><?php echo nl2br( esc_html( $s['text'] ) ); ?></p>
				</div>
				<ul class="fu-products">
					<?php foreach ( $products as $p ) : ?>
						<?php
						$ajax_ok = $p->is_type( 'simple' ) && $p->supports( 'ajax_add_to_cart' ) && $p->is_purchasable() && $p->is_in_stock();
						$sale    = self::sale_percent( $p );
						?>
						<li class="fu-product">
							<a class="fu-product__img" href="<?php echo esc_url( $p->get_permalink() ); ?>" tabindex="-1" aria-hidden="true">
								<?php if ( $sale ) : ?>
									<span class="fu-product__sale">-<?php echo esc_html( $sale ); ?>%</span>
								<?php endif; ?>
								<?php echo self::image_html( $p ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
							</a>
							<div class="fu-product__body">
								<a class="fu-product__name" href="<?php echo esc_url( $p->get_permalink() ); ?>"><?php echo esc_html( $p->get_name() ); ?></a>
								<span class="fu-product__price"><?php echo wp_kses_post( $p->get_price_html() ); ?></span>
							</div>
							<?php if ( $ajax_ok ) : ?>
								<button type="button" class="fu-add" data-product-id="<?php echo esc_attr( $p->get_id() ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: product name */ __( 'Add “%s” to the cart', 'store-insights' ), $p->get_name() ) ); ?>">
									<svg class="fu-add__icon" viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false"><path d="M12 5v14M5 12h14" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" fill="none"/></svg>
									<span class="fu-add__label"><?php echo esc_html( $s['add_label'] ); ?></span>
								</button>
							<?php else : ?>
								<a class="fu-add fu-add--link" href="<?php echo esc_url( $p->get_permalink() ); ?>">
									<span class="fu-add__label"><?php esc_html_e( 'Choose an option', 'store-insights' ); ?></span>
								</a>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
				<div class="fu-modal__status" role="status" aria-live="polite"></div>
				<div class="fu-modal__footer">
					<button type="button" class="fu-modal__continue" data-fu-dismiss><?php echo esc_html( $s['decline_label'] ); ?></button>
					<a class="fu-modal__cta" href="<?php echo esc_url( self::category_url( $s ) ); ?>"><?php echo esc_html( $s['link_label'] ); ?> <span aria-hidden="true">&rarr;</span></a>
				</div>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}

	/* ---------- AJAX ---------- */

	public static function ajax_state() {
		$s    = self::get();
		$show = self::should_show( $s );
		$html = '';
		if ( $show ) {
			$products = self::get_products( $s );
			if ( empty( $products ) ) {
				$show = false;
			} else {
				$html = self::render_modal( $s, $products );
			}
		}
		wp_send_json( array( 'show' => $show, 'html' => $html ) );
	}

	public static function ajax_dismiss() {
		$s = self::get();
		if ( ! $s['test_mode'] && function_exists( 'WC' ) && WC()->session ) {
			// Counted once per cart session: the window is shown at most once until the next order.
			if ( ! WC()->session->get( self::SESSION_KEY ) && self::counts( $s ) ) {
				self::bump( 'shown' );
				self::bump( 'declined' );
			}
			WC()->session->set( self::SESSION_KEY, 1 );
		}
		wp_send_json_success();
	}

	/** A filament was added from the window. */
	public static function ajax_added() {
		$s = self::get();
		if ( self::counts( $s ) && function_exists( 'WC' ) && WC()->session && ! WC()->session->get( 'si_upsell_added' ) ) {
			WC()->session->set( 'si_upsell_added', 1 );
			self::bump( 'shown' );
			self::bump( 'added' );
		}
		wp_send_json_success();
	}

	public static function reset_dismissed() {
		if ( function_exists( 'WC' ) && WC()->session ) {
			WC()->session->__unset( self::SESSION_KEY );
			WC()->session->__unset( 'si_upsell_added' );
		}
	}
}
