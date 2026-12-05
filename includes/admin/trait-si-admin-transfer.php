<?php
defined( 'ABSPATH' ) || exit;

/**
 * IZOT Insights admin – the “Transfer” tab: export products to a file and import them (IZOT_PT_Admin).
 * Part of class SI_Admin (used as a trait).
 */
trait SI_Admin_Transfer {

	private static function tab_transfer() {
		if ( ! SI_TRANSFER ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The separate plugin “IZOT Product Transfer” is still active – it works on its own page. Deactivate and delete it to use the transfer here.', 'store-insights' ) . '</p></div>';
			return;
		}
		IZOT_PT_Admin::render();
	}
}
