<?php
defined( 'ABSPATH' ) || exit;

/**
 * IZOT Insights admin – Settings → “Filament offer” (SI_Upsell).
 * Part of class SI_Admin (used as a trait).
 */
trait SI_Admin_Upsell {

	private static function upsell_cat_options( $selected ) {
		$terms = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false ) );
		if ( is_wp_error( $terms ) ) {
			return '';
		}
		$by_parent = array();
		foreach ( $terms as $t ) {
			$by_parent[ (int) $t->parent ][] = $t;
		}
		$html = '';
		$walk = function ( $parent, $depth ) use ( &$walk, $by_parent, $selected, &$html ) {
			if ( empty( $by_parent[ $parent ] ) ) {
				return;
			}
			foreach ( $by_parent[ $parent ] as $t ) {
				$html .= sprintf(
					'<option value="%d"%s>%s%s (%d)</option>',
					(int) $t->term_id,
					in_array( (int) $t->term_id, (array) $selected, true ) ? ' selected' : '',
					esc_html( str_repeat( '— ', $depth ) ),
					esc_html( $t->name ),
					(int) $t->count
				);
				$walk( (int) $t->term_id, $depth + 1 );
			}
		};
		$walk( 0, 0 );
		return $html;
	}

	private static function section_upsell() {
		if ( class_exists( 'FU_Frontend' ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The separate plugin “Филаменти – предложение при поръчка” is still active. Its features are now part of IZOT Insights: deactivate and delete it in Plugins – the settings are kept.', 'store-insights' ) . '</p></div>';
			return;
		}
		$s     = SI_Upsell::get();
		$raw   = SI_Upsell::raw();
		$texts = SI_Upsell::default_texts();
		$st    = SI_Upsell::stats();
		$rate  = $st['shown'] ? round( 100 * $st['added'] / $st['shown'] ) : 0;

		echo '<p class="si-shield-intro">' . esc_html__( 'When the cart holds only spare parts or tools and no filament, a window with the best-selling filaments appears before payment – so the customer adds filament to the same order instead of a separate delivery.', 'store-insights' ) . '</p>';
		if ( $s['test_mode'] ) {
			echo '<div class="si-callout si-shield-monitor"><span class="dashicons dashicons-visibility" aria-hidden="true"></span><p><strong>' . esc_html__( 'Test mode.', 'store-insights' ) . '</strong> ' . esc_html__( 'Only administrators and shop managers see the window, and “No, thanks” is not remembered, so you can try it again and again. Turn test mode off when you are happy with it.', 'store-insights' ) . '</p></div>';
		}
		self::cards( array(
			array( __( 'Status', 'store-insights' ), $s['enabled'] ? ( $s['test_mode'] ? '<span class="si-off">' . esc_html__( 'Test mode', 'store-insights' ) . '</span>' : '<span class="si-on">' . esc_html__( 'On', 'store-insights' ) . '</span>' ) : '<span class="si-off">' . esc_html__( 'Off', 'store-insights' ) . '</span>' ),
			array( __( 'Customers who saw it', 'store-insights' ), self::n( $st['shown'] ), $st['since'] ? sprintf( /* translators: %s: date */ __( 'since %s', 'store-insights' ), wp_date( 'd.m.Y', (int) $st['since'] ) ) : __( 'counted outside test mode', 'store-insights' ) ),
			array( __( 'Added a filament', 'store-insights' ), self::n( $st['added'] ), $st['shown'] ? $rate . '%' : '' ),
			array( __( 'Declined', 'store-insights' ), self::n( $st['declined'] ) ),
		) );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="si-settings si-track-dirty si-shield-form">
			<input type="hidden" name="action" value="si_save_upsell">
			<?php wp_nonce_field( 'si_save_upsell' ); ?>

			<div class="si-panel">
				<h3 class="si-panel-title"><?php esc_html_e( 'When it appears', 'store-insights' ); ?></h3>
				<label class="si-switch"><input type="checkbox" name="fu[enabled]" value="1" <?php checked( $s['enabled'] ); ?>> <strong><?php esc_html_e( 'Show the filament offer', 'store-insights' ); ?></strong></label>
				<label class="si-switch"><input type="checkbox" name="fu[test_mode]" value="1" <?php checked( $s['test_mode'] ); ?>> <strong><?php esc_html_e( 'Test mode', 'store-insights' ); ?></strong> <span class="si-muted"><?php esc_html_e( '– only administrators see it', 'store-insights' ); ?></span></label>
				<label class="si-switch"><input type="checkbox" name="fu[on_checkout]" value="1" <?php checked( $s['on_checkout'] ); ?>> <strong><?php esc_html_e( 'When the checkout page opens', 'store-insights' ); ?></strong></label>
				<label class="si-switch"><input type="checkbox" name="fu[on_cart]" value="1" <?php checked( $s['on_cart'] ); ?>> <strong><?php esc_html_e( 'When “Proceed to checkout” is pressed in the cart', 'store-insights' ); ?></strong></label>
			</div>

			<div class="si-panel">
				<h3 class="si-panel-title"><?php esc_html_e( 'Categories', 'store-insights' ); ?></h3>
				<p><label for="fu-trigger"><strong><?php esc_html_e( 'Triggering categories (spare parts, tools)', 'store-insights' ); ?></strong></label><br>
					<select id="fu-trigger" class="wc-enhanced-select si-fu-select" multiple name="fu[trigger_cats][]"><?php echo self::upsell_cat_options( $s['trigger_cats'] ); // phpcs:ignore ?></select></p>
				<p class="description"><?php esc_html_e( 'Subcategories are included automatically.', 'store-insights' ); ?></p>
				<label class="si-switch"><input type="checkbox" name="fu[require_all]" value="1" <?php checked( $s['require_all'] ); ?>> <strong><?php esc_html_e( 'Every product in the cart must be from these categories', 'store-insights' ); ?></strong> <span class="si-muted"><?php esc_html_e( '(otherwise one is enough)', 'store-insights' ); ?></span></label>
				<p><label for="fu-filament"><strong><?php esc_html_e( 'Filament categories', 'store-insights' ); ?></strong></label><br>
					<select id="fu-filament" class="wc-enhanced-select si-fu-select" multiple name="fu[filament_cats][]"><?php echo self::upsell_cat_options( $s['filament_cats'] ); // phpcs:ignore ?></select></p>
				<p class="description"><?php esc_html_e( 'If the cart already has a product from these categories, the window never appears. The suggestions come from them.', 'store-insights' ); ?></p>
			</div>

			<div class="si-panel">
				<h3 class="si-panel-title"><?php esc_html_e( 'Suggested products', 'store-insights' ); ?></h3>
				<div class="si-shield-limits">
					<div class="si-shield-limit">
						<span class="si-shield-limit-label"><?php esc_html_e( 'How many products', 'store-insights' ); ?></span>
						<span><input type="number" min="1" max="8" name="fu[count]" value="<?php echo esc_attr( $s['count'] ); ?>" class="small-text"></span>
					</div>
					<div class="si-shield-limit">
						<span class="si-shield-limit-label"><?php esc_html_e( 'Specific products (optional)', 'store-insights' ); ?></span>
						<span><input type="text" name="fu[product_ids]" value="<?php echo esc_attr( $raw['product_ids'] ); ?>" class="regular-text" placeholder="123, 456, 789"></span>
						<small class="si-muted"><?php esc_html_e( 'Product IDs separated by commas. Empty = the best-selling filaments in stock.', 'store-insights' ); ?></small>
					</div>
				</div>
				<p><label for="fu-url"><strong><?php esc_html_e( 'Link to all filaments', 'store-insights' ); ?></strong></label><br>
					<input id="fu-url" type="url" name="fu[category_url]" value="<?php echo esc_attr( $raw['category_url'] ); ?>" class="large-text" placeholder="<?php echo esc_attr( SI_Upsell::category_url( $s ) ); ?>"></p>
				<p class="description"><?php esc_html_e( 'Empty = the page of the first filament category.', 'store-insights' ); ?></p>
			</div>

			<div class="si-panel">
				<h3 class="si-panel-title"><?php esc_html_e( 'Texts', 'store-insights' ); ?></h3>
				<p class="description"><?php esc_html_e( 'Leave a field empty to use the default text (shown in grey).', 'store-insights' ); ?></p>
				<?php
				$fields = array(
					'headline'      => __( 'Title', 'store-insights' ),
					'text'          => __( 'Text', 'store-insights' ),
					'add_label'     => __( '“Add” button', 'store-insights' ),
					'decline_label' => __( 'Decline button', 'store-insights' ),
					'link_label'    => __( 'Link to the category', 'store-insights' ),
				);
				foreach ( $fields as $key => $label ) {
					echo '<p><label for="fu-' . esc_attr( $key ) . '"><strong>' . esc_html( $label ) . '</strong></label><br>';
					if ( 'text' === $key ) {
						echo '<textarea id="fu-text" name="fu[text]" rows="3" class="large-text" placeholder="' . esc_attr( $texts['text'] ) . '">' . esc_textarea( $raw['text'] ) . '</textarea>';
					} else {
						echo '<input id="fu-' . esc_attr( $key ) . '" type="text" name="fu[' . esc_attr( $key ) . ']" value="' . esc_attr( $raw[ $key ] ) . '" class="regular-text" placeholder="' . esc_attr( $texts[ $key ] ) . '">';
					}
					echo '</p>';
				}
				?>
				<label class="si-shield-clear"><input type="checkbox" name="fu_reset_stats" value="1"> <?php esc_html_e( 'Reset the statistics', 'store-insights' ); ?></label>
			</div>

			<div class="si-savebar"><span class="si-dirty-note" aria-live="polite"></span><?php submit_button( __( 'Save changes', 'store-insights' ), 'primary', 'submit', false ); ?></div>
		</form>
		<?php
	}
}
