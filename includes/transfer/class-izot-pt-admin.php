<?php
defined( 'ABSPATH' ) || exit;

/**
 * Screens and actions: the “Transfer” tab of IZOT Insights, an “Export” link on every product, a bulk action
 * for several products and a box in the product editor.
 * From the separate plugin “IZOT Product Transfer” 1.6.0 – the logic is unchanged; the page now lives in Insights.
 */
class IZOT_PT_Admin {

	const PAGE = 'izot-product-transfer';
	const CAP  = 'manage_woocommerce';

	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'old_page_redirect' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_izot_pt_export', array( __CLASS__, 'export' ) );
		add_action( 'admin_post_izot_pt_export_values', array( 'IZOT_PT_Values', 'export' ) );
		add_action( 'admin_post_izot_pt_import', array( __CLASS__, 'import' ) );
		add_action( 'admin_post_izot_pt_confirm', array( __CLASS__, 'confirm' ) );
		add_action( 'admin_post_izot_pt_cancel', array( __CLASS__, 'cancel' ) );
		add_filter( 'post_row_actions', array( __CLASS__, 'row_action' ), 20, 2 );
		add_filter( 'bulk_actions-edit-product', array( __CLASS__, 'bulk_action' ) );
		add_filter( 'handle_bulk_actions-edit-product', array( __CLASS__, 'handle_bulk' ), 10, 3 );
		add_action( 'add_meta_boxes_product', array( __CLASS__, 'meta_box' ) );
	}

	/** The page is the “Transfer” tab of IZOT Insights. */
	public static function page_url( $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => 'store-insights', 'tab' => 'transfer' ), $args ), admin_url( 'admin.php' ) );
	}

	/** The old addresses (Products / IZOT Склад → Product transfer) open the tab. */
	public static function old_page_redirect() {
		if ( isset( $_GET['page'] ) && self::PAGE === $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification
			$keep = isset( $_GET['izot_pt'] ) ? array( 'izot_pt' => sanitize_key( $_GET['izot_pt'] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification
			wp_safe_redirect( self::page_url( $keep ) );
			exit;
		}
	}

	public static function is_page() {
		return isset( $_GET['page'], $_GET['tab'] ) && 'store-insights' === $_GET['page'] && 'transfer' === $_GET['tab']; // phpcs:ignore WordPress.Security.NonceVerification
	}

	public static function assets( $hook ) {
		if ( ! self::is_page() ) {
			return;
		}
		wp_enqueue_script( 'wc-enhanced-select' );
		wp_enqueue_style( 'woocommerce_admin_styles' );
		wp_enqueue_style( 'izot-pt', SI_URL . 'assets/transfer.css', array(), SI_VERSION );
		wp_enqueue_script( 'izot-pt', SI_URL . 'assets/transfer.js', array(), SI_VERSION, true );
		wp_localize_script( 'izot-pt', 'SI_TRANSFER_I18N', array(
			'drop' => __( 'Drop the .json file here', 'store-insights' ),
			'or'   => __( 'or click to choose it', 'store-insights' ),
		) );
	}

	public static function export_url( $ids, $embed = false ) {
		return wp_nonce_url( add_query_arg( array( 'action' => 'izot_pt_export', 'ids' => implode( ',', array_map( 'absint', (array) $ids ) ), 'embed' => $embed ? 1 : 0 ), admin_url( 'admin-post.php' ) ), 'izot_pt_export' );
	}

	/* ---------- Product list and editor ---------- */

	public static function row_action( $actions, $post ) {
		if ( 'product' === $post->post_type && current_user_can( self::CAP ) ) {
			$actions['izot_pt_export'] = '<a href="' . esc_url( self::export_url( array( $post->ID ) ) ) . '">' . esc_html__( 'Export', 'izot-product-transfer' ) . '</a>';
		}
		return $actions;
	}

	public static function bulk_action( $actions ) {
		if ( current_user_can( self::CAP ) ) {
			$actions['izot_pt_export'] = __( 'Export to a file (IZOT)', 'izot-product-transfer' );
		}
		return $actions;
	}

	public static function handle_bulk( $redirect, $action, $ids ) {
		if ( 'izot_pt_export' !== $action || ! current_user_can( self::CAP ) ) {
			return $redirect;
		}
		return self::export_url( $ids );
	}

	public static function meta_box() {
		if ( current_user_can( self::CAP ) ) {
			add_meta_box( 'izot-pt-box', __( 'IZOT – product transfer', 'izot-product-transfer' ), array( __CLASS__, 'render_box' ), 'product', 'side', 'low' );
		}
	}

	public static function render_box( $post ) {
		if ( 'auto-draft' === $post->post_status ) {
			echo '<p class="description">' . esc_html__( 'Save the product first, then you can export it.', 'izot-product-transfer' ) . '</p>';
			return;
		}
		echo '<p>' . esc_html__( 'A file with the whole product – variations, attributes, images and all IZOT Склад data. Import it on this or another shop.', 'izot-product-transfer' ) . '</p>';
		echo '<p><a class="button" href="' . esc_url( self::export_url( array( $post->ID ) ) ) . '">' . esc_html__( 'Download the product', 'izot-product-transfer' ) . '</a></p>';
		echo '<p><a href="' . esc_url( self::export_url( array( $post->ID ), true ) ) . '">' . esc_html__( 'Download with the images inside the file', 'izot-product-transfer' ) . '</a></p>';
		echo '<p><a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Import a product…', 'izot-product-transfer' ) . '</a></p>';
	}

	/* ---------- Export ---------- */

	public static function export() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'izot-product-transfer' ) );
		}
		check_admin_referer( 'izot_pt_export' );
		$raw = isset( $_REQUEST['ids'] ) ? wp_unslash( $_REQUEST['ids'] ) : array(); // phpcs:ignore
		$ids = array_filter( array_map( 'absint', is_array( $raw ) ? $raw : explode( ',', (string) $raw ) ) );
		if ( ! $ids ) {
			wp_safe_redirect( self::page_url( array( 'izot_pt' => 'noselection' ) ) );
			exit;
		}
		$data = IZOT_PT_Exporter::build( $ids, ! empty( $_REQUEST['embed'] ) );
		if ( 1 === count( $data['products'] ) ) {
			$p    = $data['products'][0];
			$name = 'izot-product-' . sanitize_file_name( $p['sku'] ? $p['sku'] : $p['slug'] );
		} else {
			$name = 'izot-products-' . count( $data['products'] );
		}
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $name . '-' . gmdate( 'Y-m-d' ) . '.json"' );
		echo wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); // phpcs:ignore
		exit;
	}

	/* ---------- Import: upload → preview → confirm ---------- */

	/** Uploaded files wait here for the confirmation (they hold purchase prices – not public). */
	private static function dir() {
		$dir = trailingslashit( wp_upload_dir()['basedir'] ) . 'izot-product-transfer';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
			file_put_contents( $dir . '/index.php', "<?php // Silence is golden.\n" ); // phpcs:ignore
			file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore
		}
		return $dir;
	}

	private static function pending_key() {
		return 'izot_pt_pending_' . get_current_user_id();
	}

	/** The file waiting for confirmation by this user: [ file, name, opt ] or null. */
	private static function pending() {
		$p = get_transient( self::pending_key() );
		return is_array( $p ) && ! empty( $p['file'] ) && is_readable( $p['file'] ) ? $p : null;
	}

	private static function drop_pending() {
		$p = get_transient( self::pending_key() );
		if ( is_array( $p ) && ! empty( $p['file'] ) && 0 === strpos( wp_normalize_path( $p['file'] ), wp_normalize_path( self::dir() ) ) ) {
			wp_delete_file( $p['file'] );
		}
		delete_transient( self::pending_key() );
	}

	/** Files left behind by previews that were never confirmed. */
	public static function cleanup( $all = false ) {
		foreach ( (array) glob( self::dir() . '/*.json' ) as $f ) {
			if ( $all || filemtime( $f ) < time() - DAY_IN_SECONDS ) {
				wp_delete_file( $f );
			}
		}
	}

	private static function options_from_request() {
		return array(
			'mode'   => isset( $_POST['mode'] ) && 'update' === $_POST['mode'] ? 'update' : 'new', // phpcs:ignore
			'status' => isset( $_POST['status'] ) && 'keep' === $_POST['status'] ? 'keep' : 'draft', // phpcs:ignore
			'stock'  => ! empty( $_POST['stock'] ), // phpcs:ignore
		);
	}

	private static function can_import() {
		if ( ! current_user_can( self::CAP ) || ! current_user_can( 'upload_files' ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'izot-product-transfer' ) );
		}
	}

	/** Step 1: check the file, keep it and show what will happen. */
	public static function import() {
		self::can_import();
		check_admin_referer( 'izot_pt_import' );
		$f = $_FILES['izot_pt_file'] ?? null; // phpcs:ignore
		if ( ! $f || UPLOAD_ERR_OK !== (int) $f['error'] || ! is_uploaded_file( $f['tmp_name'] ) ) {
			wp_safe_redirect( self::page_url( array( 'izot_pt' => 'nofile' ) ) );
			exit;
		}
		if ( $f['size'] > 64 * MB_IN_BYTES ) {
			wp_safe_redirect( self::page_url( array( 'izot_pt' => 'toolarge' ) ) );
			exit;
		}
		$data = IZOT_PT_Importer::parse( file_get_contents( $f['tmp_name'] ) ); // phpcs:ignore
		if ( is_wp_error( $data ) ) {
			set_transient( 'izot_pt_result_' . get_current_user_id(), array( 'error' => $data->get_error_message() ), 10 * MINUTE_IN_SECONDS );
			wp_safe_redirect( self::page_url( array( 'izot_pt' => 'done' ) ) );
			exit;
		}
		self::drop_pending();
		self::cleanup();
		$file = self::dir() . '/' . wp_generate_password( 32, false ) . '.json';
		if ( ! move_uploaded_file( $f['tmp_name'], $file ) ) {
			wp_safe_redirect( self::page_url( array( 'izot_pt' => 'nofile' ) ) );
			exit;
		}
		set_transient( self::pending_key(), array( 'file' => $file, 'name' => sanitize_file_name( $f['name'] ), 'opt' => self::options_from_request() ), DAY_IN_SECONDS );
		wp_safe_redirect( self::page_url( array( 'izot_pt' => 'preview' ) ) );
		exit;
	}

	/** Step 2: import the file from the preview – or show the preview again with other options. */
	public static function confirm() {
		self::can_import();
		check_admin_referer( 'izot_pt_confirm' );
		$p = self::pending();
		if ( ! $p ) {
			wp_safe_redirect( self::page_url( array( 'izot_pt' => 'expired' ) ) );
			exit;
		}
		$opt  = self::options_from_request();
		$data = IZOT_PT_Importer::parse( file_get_contents( $p['file'] ) ); // phpcs:ignore
		if ( IZOT_PT_Values::is_file( $data ) ) {
			$colors = isset( $_POST['colors'] ) && is_array( $_POST['colors'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['colors'] ) ) : array(); // phpcs:ignore
			$result = IZOT_PT_Values::apply( $data, $colors );
			self::drop_pending();
			set_transient( 'izot_pt_result_' . get_current_user_id(), $result, 10 * MINUTE_IN_SECONDS );
			wp_safe_redirect( self::page_url( array( 'izot_pt' => 'done' ) ) );
			exit;
		}
		if ( ! is_wp_error( $data ) && isset( $_POST['izot'] ) && is_array( $_POST['izot'] ) ) { // phpcs:ignore
			$data = self::apply_edits( $data, wp_unslash( $_POST['izot'] ) ); // phpcs:ignore -- every field is cleaned in apply_edits()
		}
		$map = array();
		if ( ! is_wp_error( $data ) ) {
			$dict = IZOT_PT_Attributes::dictionary( $data );
			$map  = isset( $_POST['map'] ) && is_array( $_POST['map'] ) // phpcs:ignore
				? IZOT_PT_Attributes::from_request( $dict, wp_unslash( $_POST['map'] ) ) // phpcs:ignore -- cleaned in from_request()
				: IZOT_PT_Attributes::auto_map( $dict, $p['map'] ?? array() );
		}
		// Products left out of the import (unticked in the preview), by their position in the file.
		$skip = isset( $_POST['include_sent'] ) && ! is_wp_error( $data ) // phpcs:ignore
			? self::skipped_from_request( count( $data['products'] ), (array) ( $_POST['include'] ?? array() ) ) // phpcs:ignore
			: (array) ( $p['skip'] ?? array() );
		if ( isset( $_POST['refresh'] ) ) { // phpcs:ignore
			$p['map']  = $map;
			$p['skip'] = $skip;
			// Keep the edits in the waiting file, so they survive until the import.
			if ( ! is_wp_error( $data ) ) {
				file_put_contents( $p['file'], wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ); // phpcs:ignore
			}
			$p['opt'] = $opt;
			set_transient( self::pending_key(), $p, DAY_IN_SECONDS );
			wp_safe_redirect( self::page_url( array( 'izot_pt' => 'preview' ) ) );
			exit;
		}
		self::drop_pending();
		if ( is_wp_error( $data ) ) {
			set_transient( 'izot_pt_result_' . get_current_user_id(), array( 'error' => $data->get_error_message() ), 10 * MINUTE_IN_SECONDS );
		} else {
			$data = IZOT_PT_Attributes::mapped( self::only_included( $data, $skip ), $map );
			$imp  = new IZOT_PT_Importer( $opt );
			$imp->run( $data );
			set_transient( 'izot_pt_result_' . get_current_user_id(), array( 'results' => $imp->results, 'log' => $imp->log, 'source' => $data['site'] ?? '' ), 10 * MINUTE_IN_SECONDS );
		}
		wp_safe_redirect( self::page_url( array( 'izot_pt' => 'done' ) ) );
		exit;
	}

	/** Positions of the products that are not ticked. */
	private static function skipped_from_request( $total, $include ) {
		$include = array_map( 'intval', array_keys( array_filter( $include ) ) );
		return array_values( array_diff( range( 0, max( 0, $total - 1 ) ), $include ) );
	}

	/** The file data without the products that were left out. */
	private static function only_included( $data, $skip ) {
		if ( $skip ) {
			$data['products'] = array_values( array_diff_key( $data['products'], array_flip( array_map( 'intval', $skip ) ) ) );
		}
		return $data;
	}

	/** Fields that can be changed in the preview table: field => cleaning function. */
	private static function editable() {
		$dec = function ( $v ) {
			$v = str_replace( array( ' ', ',' ), array( '', '.' ), trim( (string) $v ) ); // 42,50 → 42.50
			return '' === $v ? '' : wc_format_decimal( $v );
		};
		return apply_filters( 'izot_pt_editable_fields', array(
			'name'             => 'sanitize_text_field',
			'sku'              => 'wc_clean',
			'global_unique_id' => 'wc_clean',
			'regular_price'    => $dec,
			'sale_price'       => $dec,
			'stock_quantity'   => function ( $v ) {
				return '' === trim( (string) $v ) ? null : wc_stock_amount( $v );
			},
			'weight'           => $dec,
		) );
	}

	/** Puts the values from the preview table into the file data: izot[product][field], izot[product][v][variation][field]. */
	private static function apply_edits( $data, $edits ) {
		$fields = self::editable();
		$put    = function ( &$row, $in ) use ( $fields ) {
			foreach ( $fields as $f => $clean ) {
				if ( isset( $in[ $f ] ) && is_scalar( $in[ $f ] ) && ( 'name' !== $f || '' !== trim( $in[ $f ] ) ) ) {
					$row[ $f ] = call_user_func( $clean, $in[ $f ] );
				}
			}
		};
		foreach ( $edits as $pi => $in ) {
			if ( ! is_array( $in ) || ! isset( $data['products'][ $pi ] ) ) {
				continue;
			}
			$put( $data['products'][ $pi ], $in );
			foreach ( (array) ( $in['v'] ?? array() ) as $vi => $vin ) {
				if ( is_array( $vin ) && isset( $data['products'][ $pi ]['variations'][ $vi ] ) ) {
					$put( $data['products'][ $pi ]['variations'][ $vi ], $vin );
				}
			}
		}
		return $data;
	}

	public static function cancel() {
		self::can_import();
		check_admin_referer( 'izot_pt_cancel' );
		self::drop_pending();
		wp_safe_redirect( self::page_url() );
		exit;
	}

	/* ---------- Page ---------- */

	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$state = isset( $_GET['izot_pt'] ) ? sanitize_key( $_GET['izot_pt'] ) : '';
		echo '<div class="izot-pt">';
		echo '<p class="izot-pt-lead">' . esc_html__( 'Move a product with everything – variations, attributes, images and IZOT Склад data – to another shop, or use it as a template on this one.', 'izot-product-transfer' ) . '</p>';

		$msgs = array(
			'nofile'      => __( 'Choose a file to import.', 'izot-product-transfer' ),
			'toolarge'    => __( 'The file is too large (over 64 MB). Export without embedded images or fewer products at a time.', 'izot-product-transfer' ),
			'noselection' => __( 'Choose at least one product to export.', 'izot-product-transfer' ),
			'expired'     => __( 'The uploaded file is no longer available. Choose it again.', 'izot-product-transfer' ),
		);
		if ( isset( $msgs[ $state ] ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $msgs[ $state ] ) . '</p></div>';
		}
		if ( 'done' === $state ) {
			self::render_result();
		}
		if ( 'preview' === $state ) {
			$p = self::pending();
			if ( $p ) {
				self::render_preview( $p );
				echo '</div>';
				return;
			}
			echo '<div class="notice notice-error"><p>' . esc_html( $msgs['expired'] ) . '</p></div>';
		}

		echo '<div class="izot-pt-grid">';

		// Export.
		echo '<section class="izot-pt-card"><h2><span class="dashicons dashicons-download" aria-hidden="true"></span> ' . esc_html__( 'Export', 'izot-product-transfer' ) . '</h2>';
		echo '<form method="get" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="izot_pt_export">';
		wp_nonce_field( 'izot_pt_export', '_wpnonce', false );
		echo '<p><label for="izot-pt-ids" class="izot-pt-label">' . esc_html__( 'Products', 'izot-product-transfer' ) . '</label>';
		echo '<select id="izot-pt-ids" class="wc-product-search" multiple="multiple" style="width:100%" name="ids[]" data-placeholder="' . esc_attr__( 'Search by name or SKU…', 'izot-product-transfer' ) . '" data-action="woocommerce_json_search_products"></select></p>';
		echo '<p><label><input type="checkbox" name="embed" value="1"> ' . esc_html__( 'Put the images inside the file', 'izot-product-transfer' ) . '</label><br><span class="description">' . esc_html__( 'Needed when the other shop cannot reach this site (e.g. a local or protected site). The file becomes larger.', 'izot-product-transfer' ) . '</span></p>';
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Download the file', 'izot-product-transfer' ) . '</button></p>';
		echo '<p class="description">' . esc_html__( 'You can also export from the product list – the “Export” link under each product, or select several and choose “Export to a file (IZOT)”.', 'izot-product-transfer' ) . '</p>';
		echo '</form></section>';

		// Import.
		echo '<section class="izot-pt-card"><h2><span class="dashicons dashicons-upload" aria-hidden="true"></span> ' . esc_html__( 'Import', 'izot-product-transfer' ) . '</h2>';
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="izot_pt_import">';
		wp_nonce_field( 'izot_pt_import' );
		echo '<p><label for="izot-pt-file" class="izot-pt-label">' . esc_html__( 'File', 'izot-product-transfer' ) . '</label><input id="izot-pt-file" type="file" name="izot_pt_file" accept=".json,application/json" required></p>';
		self::render_options( array( 'mode' => 'new', 'status' => 'draft', 'stock' => true ) );
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Continue', 'izot-product-transfer' ) . '</button></p>';
		echo '<p class="description">' . esc_html__( 'Next you see what will be created or changed – nothing is saved until you confirm.', 'izot-product-transfer' ) . '</p>';
		echo '<p class="description">' . esc_html__( 'Missing categories, tags, attributes and attribute values are created automatically. Linked products (upsells, cross-sells) are matched by SKU.', 'izot-product-transfer' ) . '</p>';
		echo '</form></section>';
		IZOT_PT_Values::render_export_card();
		echo '</div></div>';
	}

	/** The import options (the same on the upload form and on the preview). */
	private static function render_options( $o ) {
		echo '<fieldset><legend class="izot-pt-label">' . esc_html__( 'If a product with the same SKU exists', 'izot-product-transfer' ) . '</legend>';
		echo '<label class="izot-pt-radio"><input type="radio" name="mode" value="new"' . checked( 'new', $o['mode'], false ) . '> <strong>' . esc_html__( 'Create a new product', 'izot-product-transfer' ) . '</strong> – ' . esc_html__( 'the existing one stays untouched; the copy gets no SKU and no barcode', 'izot-product-transfer' ) . '</label>';
		echo '<label class="izot-pt-radio"><input type="radio" name="mode" value="update"' . checked( 'update', $o['mode'], false ) . '> <strong>' . esc_html__( 'Update the existing product', 'izot-product-transfer' ) . '</strong> – ' . esc_html__( 'its data is replaced with the data from the file', 'izot-product-transfer' ) . '</label></fieldset>';
		echo '<fieldset><legend class="izot-pt-label">' . esc_html__( 'Status', 'izot-product-transfer' ) . '</legend>';
		echo '<label class="izot-pt-radio"><input type="radio" name="status" value="draft"' . checked( 'draft', $o['status'], false ) . '> ' . esc_html__( 'As a draft – you check it and publish it yourself', 'izot-product-transfer' ) . '</label>';
		echo '<label class="izot-pt-radio"><input type="radio" name="status" value="keep"' . checked( 'keep', $o['status'], false ) . '> ' . esc_html__( 'With the status from the file', 'izot-product-transfer' ) . '</label></fieldset>';
		echo '<p><label><input type="checkbox" name="stock" value="1"' . checked( ! empty( $o['stock'] ), true, false ) . '> ' . esc_html__( 'Take the stock quantities from the file', 'izot-product-transfer' ) . '</label><br><span class="description">' . esc_html__( 'Untick when you use the product as a template – it then starts out of stock.', 'izot-product-transfer' ) . '</span></p>';
	}

	private static function render_preview( $pending ) {
		$data = IZOT_PT_Importer::parse( file_get_contents( $pending['file'] ) ); // phpcs:ignore
		if ( is_wp_error( $data ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $data->get_error_message() ) . '</p></div>';
			return;
		}
		if ( IZOT_PT_Values::is_file( $data ) ) {
			IZOT_PT_Values::render_preview( $data, $pending );
			return;
		}
		$opt  = $pending['opt'];
		$dict = IZOT_PT_Attributes::dictionary( $data );
		$map  = IZOT_PT_Attributes::auto_map( $dict, $pending['map'] ?? array() );
		$data = IZOT_PT_Attributes::mapped( $data, $map ); // the products as they will be imported
		$all  = count( $data['products'] );
		$skip = array_flip( array_map( 'intval', (array) ( $pending['skip'] ?? array() ) ) );
		$imp  = new IZOT_PT_Importer( $opt );
		// Rows for every product; the cards and numbers only for the ticked ones – as they will be imported.
		$rows = $imp->preview( $data )['products'];
		$plan = $imp->preview( self::only_included( $data, array_keys( $skip ) ) );
		foreach ( array_values( array_diff( array_keys( $rows ), array_keys( $skip ) ) ) as $k => $pi ) {
			$rows[ $pi ] = $plan['products'][ $k ] ?? $rows[ $pi ];
		}
		$count = array( 'create' => 0, 'update' => 0, 'warning' => 0 );
		foreach ( $plan['products'] as $r ) {
			$count[ 'update' === $r['action'] ? 'update' : 'create' ]++;
			foreach ( $r['notes'] as $n ) {
				if ( 'warning' === $n[0] ) {
					$count['warning']++;
				}
			}
		}

		echo '<div class="izot-pt-preview">';
		echo '<h2>' . esc_html__( 'Check before importing', 'izot-product-transfer' ) . '</h2>';
		echo '<p class="izot-pt-meta">';
		/* translators: %s: file name */
		echo esc_html( sprintf( __( 'File: %s', 'izot-product-transfer' ), $pending['name'] ) );
		if ( ! empty( $data['site'] ) ) {
			echo ' · ';
			echo IZOT_PT_Importer::same_site( $data ) ? esc_html__( 'from this shop', 'izot-product-transfer' ) : esc_html( sprintf( /* translators: %s: site address */ __( 'from %s', 'izot-product-transfer' ), $data['site'] ) );
		}
		if ( ! empty( $data['exported_at'] ) ) {
			echo ' · ' . esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $data['exported_at'] ) ) );
		}
		echo '</p>';

		echo '<div class="izot-pt-stats">';
		self::stat( $count['create'], __( 'new', 'izot-product-transfer' ), 'create' );
		self::stat( $count['update'], __( 'to update', 'izot-product-transfer' ), 'update' );
		self::stat( $count['warning'], __( 'to check', 'izot-product-transfer' ), $count['warning'] ? 'warning' : 'ok' );
		if ( $all > 1 ) {
			/* translators: %d: number of products in the file */
			self::stat( ( $all - count( $skip ) ) . ' / ' . $all, __( 'selected for import', 'izot-product-transfer' ), 'selected' );
		}
		echo '</div>';

		// The whole preview is one form, so the table can be edited and imported in one go.
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="izot-pt-confirm"><input type="hidden" name="action" value="izot_pt_confirm">';
		wp_nonce_field( 'izot_pt_confirm' );
		self::render_attribute_map( $dict, $map );

		$cur  = get_woocommerce_currency_symbol();
		$unit = get_option( 'woocommerce_weight_unit' );
		echo '<div class="izot-pt-table-wrap"><table class="widefat izot-pt-table izot-pt-edit"><thead><tr>';
		echo '<th class="col-name">';
		if ( $all > 1 ) {
			echo '<input type="hidden" name="include_sent" value="1"><label class="izot-pt-pick"><input type="checkbox" class="izot-pt-pick-all"' . checked( ! $skip, true, false ) . ' aria-label="' . esc_attr__( 'Select all', 'izot-product-transfer' ) . '"> ';
			echo esc_html__( 'Product', 'izot-product-transfer' ) . '</label>';
		} else {
			echo esc_html__( 'Product', 'izot-product-transfer' );
		}
		echo '</th>';
		echo '<th>' . esc_html__( 'SKU', 'izot-product-transfer' ) . '</th>';
		echo '<th>' . esc_html__( 'Barcode (GTIN)', 'izot-product-transfer' ) . '</th>';
		/* translators: %s: currency symbol */
		echo '<th class="num">' . esc_html( sprintf( __( 'Price, %s', 'izot-product-transfer' ), $cur ) ) . '</th>';
		/* translators: %s: currency symbol */
		echo '<th class="num">' . esc_html( sprintf( __( 'Sale price, %s', 'izot-product-transfer' ), $cur ) ) . '</th>';
		echo '<th class="num">' . esc_html__( 'Stock', 'izot-product-transfer' ) . '</th>';
		/* translators: %s: weight unit */
		echo '<th class="num">' . esc_html( sprintf( __( 'Weight, %s', 'izot-product-transfer' ), $unit ) ) . '</th>';
		echo '<th>' . esc_html__( 'Result', 'izot-product-transfer' ) . '</th></tr></thead>';

		foreach ( $rows as $pi => $r ) {
			$d = $data['products'][ $pi ];
			$off = isset( $skip[ $pi ] );
			echo '<tbody class="izot-pt-product' . ( $off ? ' is-skipped' : '' ) . '">';
			echo '<tr class="is-parent"><td class="col-name">';
			if ( $all > 1 ) {
				echo '<div class="izot-pt-name-row"><input type="checkbox" class="izot-pt-pick-one" name="include[' . (int) $pi . ']" value="1"' . checked( ! $off, true, false ) . ' aria-label="' . esc_attr__( 'Import this product', 'izot-product-transfer' ) . '">';
			}
			self::input( "izot[$pi][name]", $d['name'] ?? '', 'text', __( 'Name', 'izot-product-transfer' ) );
			if ( $all > 1 ) {
				echo '</div>';
			}
			$types = wc_get_product_types();
			echo '<span class="description">' . esc_html( $types[ $r['type'] ] ?? $r['type'] );
			if ( $r['variations'] ) {
				/* translators: %d: number of variations */
				echo ' · ' . esc_html( sprintf( _n( '%d variation', '%d variations', $r['variations'], 'izot-product-transfer' ), $r['variations'] ) );
			}
			echo '</span></td>';
			self::field_cells( "izot[$pi]", $d, ! in_array( $r['type'], array( 'variable', 'grouped' ), true ) );
			echo '<td>';
			echo '<span class="izot-pt-badge is-skip">' . esc_html__( 'Skipped', 'izot-product-transfer' ) . '</span><span class="izot-pt-result-on">';
			if ( 'update' === $r['action'] ) {
				echo '<span class="izot-pt-badge is-update">' . esc_html__( 'Update', 'izot-product-transfer' ) . '</span>';
				if ( $r['id'] ) {
					echo ' <a href="' . esc_url( get_edit_post_link( $r['id'] ) ) . '" target="_blank">#' . (int) $r['id'] . '</a>';
				}
				if ( $r['var_matched'] || $r['var_new'] ) {
					/* translators: 1: matched variations, 2: new variations */
					echo '<br><span class="description">' . esc_html( sprintf( __( 'Variations: %1$d updated, %2$d new', 'izot-product-transfer' ), $r['var_matched'], $r['var_new'] ) ) . '</span>';
				}
			} else {
				echo '<span class="izot-pt-badge is-create">' . esc_html__( 'New', 'izot-product-transfer' ) . '</span>';
				if ( 'create_nosku' === $r['action'] ) {
					echo '<br><span class="description">' . esc_html__( 'without SKU – it is taken by', 'izot-product-transfer' ) . ' ';
					echo $r['id'] ? '<a href="' . esc_url( get_edit_post_link( $r['id'] ) ) . '" target="_blank">#' . (int) $r['id'] . '</a>' : esc_html__( 'another product in the file', 'izot-product-transfer' );
					echo '</span>';
				}
			}
			echo '</span></td></tr>';

			// Variations under their product.
			$labels = self::attribute_labels( $d );
			foreach ( (array) ( $d['variations'] ?? array() ) as $vi => $v ) {
				echo '<tr class="is-variation"><td class="col-name"><span class="izot-pt-var">' . esc_html( self::variation_title( $v, $labels ) ) . '</span></td>';
				self::field_cells( "izot[$pi][v][$vi]", $v, true );
				echo '<td></td></tr>';
			}

			if ( $r['notes'] ) {
				echo '<tr class="is-notes"><td colspan="8"><ul class="izot-pt-notes">';
				foreach ( $r['notes'] as $n ) {
					echo '<li class="is-' . esc_attr( $n[0] ) . '">' . esc_html( $n[1] ) . '</li>';
				}
				echo '</ul></td></tr>';
			}
			echo '</tbody>';
		}
		echo '</table></div>';
		echo '<p class="description izot-pt-edit-hint">' . esc_html__( 'You can change the values here before importing – only the import is affected, the file stays as it was. After a change of SKU or barcode, press “Show again with these options” to check them.', 'izot-product-transfer' ) . ' <span class="izot-pt-changed-count" hidden></span></p>';
		if ( empty( $opt['stock'] ) ) {
			echo '<p class="izot-pt-warn">' . esc_html__( 'The stock quantities are not taken from the file (the option below is off) – the products start out of stock.', 'izot-product-transfer' ) . '</p>';
		}

		echo '<div class="izot-pt-grid">';
		echo '<section class="izot-pt-card"><h3>' . esc_html__( 'Will be created in this shop', 'izot-product-transfer' ) . '</h3>';
		if ( $plan['create'] ) {
			echo '<dl class="izot-pt-dl">';
			foreach ( $plan['create'] as $group => $labels ) {
				echo '<dt>' . esc_html( $group ) . ' <span class="count">(' . count( $labels ) . ')</span></dt><dd>' . esc_html( implode( ', ', $labels ) ) . '</dd>';
			}
			echo '</dl>';
		} else {
			echo '<p class="description">' . esc_html__( 'Nothing – all categories, tags and attributes already exist.', 'izot-product-transfer' ) . '</p>';
		}
		if ( $plan['skipped'] ) {
			/* translators: %s: taxonomy names */
			echo '<p class="izot-pt-warn">' . esc_html( sprintf( __( 'Not on this site, will be skipped: %s', 'izot-product-transfer' ), implode( ', ', $plan['skipped'] ) ) ) . '</p>';
		}
		echo '</section>';

		$im = $plan['images'];
		echo '<section class="izot-pt-card"><h3>' . esc_html__( 'Images', 'izot-product-transfer' ) . '</h3><ul class="izot-pt-list">';
		if ( ! $im['reuse'] && ! $im['embedded'] && ! $im['download'] ) {
			echo '<li>' . esc_html__( 'No images.', 'izot-product-transfer' ) . '</li>';
		}
		if ( $im['reuse'] ) {
			/* translators: %d: number of images */
			echo '<li>' . esc_html( sprintf( _n( '%d already in this shop – reused', '%d already in this shop – reused', $im['reuse'], 'izot-product-transfer' ), $im['reuse'] ) ) . '</li>';
		}
		if ( $im['embedded'] ) {
			/* translators: %d: number of images */
			echo '<li>' . esc_html( sprintf( _n( '%d inside the file – will be added to the media library', '%d inside the file – will be added to the media library', $im['embedded'], 'izot-product-transfer' ), $im['embedded'] ) ) . '</li>';
		}
		if ( $im['download'] ) {
			/* translators: 1: number of images, 2: site address */
			echo '<li>' . esc_html( sprintf( _n( '%1$d will be downloaded from %2$s', '%1$d will be downloaded from %2$s', $im['download'], 'izot-product-transfer' ), $im['download'], implode( ', ', $im['hosts'] ) ) ) . '</li>';
		}
		echo '</ul>';
		if ( $im['download'] ) {
			echo '<p class="description">' . esc_html__( 'If the other shop is not reachable from here, export again with “Put the images inside the file”.', 'izot-product-transfer' ) . '</p>';
		}
		echo '</section>';
		self::render_swatches( $plan );
		echo '</div>';

		echo '<div class="izot-pt-card izot-pt-confirm">';
		self::render_options( $opt );
		echo '<p class="izot-pt-actions"><button type="submit" class="button button-primary button-large">' . esc_html__( 'Import', 'izot-product-transfer' ) . '</button> ';
		echo '<button type="submit" name="refresh" value="1" class="button">' . esc_html__( 'Show again with these options', 'izot-product-transfer' ) . '</button> ';
		echo '<a class="button-link izot-pt-cancel" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=izot_pt_cancel' ), 'izot_pt_cancel' ) ) . '">' . esc_html__( 'Cancel', 'izot-product-transfer' ) . '</a></p>';
		echo '</div></form></div>';
		self::edit_script();
	}

	/** Inputs for SKU, barcode, prices, stock and weight of a product or variation. */
	private static function field_cells( $base, $d, $priced ) {
		echo '<td>';
		self::input( $base . '[sku]', $d['sku'] ?? '', 'text', __( 'SKU', 'izot-product-transfer' ), 'code' );
		echo '</td><td>';
		self::input( $base . '[global_unique_id]', $d['global_unique_id'] ?? '', 'text', __( 'Barcode (GTIN)', 'izot-product-transfer' ), 'code' );
		echo '</td><td class="num">';
		if ( $priced ) {
			self::input( $base . '[regular_price]', $d['regular_price'] ?? '', 'number', __( 'Price', 'izot-product-transfer' ) );
			echo '</td><td class="num">';
			self::input( $base . '[sale_price]', $d['sale_price'] ?? '', 'number', __( 'Sale price', 'izot-product-transfer' ) );
			$to = ! empty( $d['date_on_sale_to'] ) ? strtotime( $d['date_on_sale_to'] ) : 0;
			if ( $to ) {
				/* translators: %s: date */
				echo '<span class="description">' . esc_html( sprintf( __( 'until %s', 'izot-product-transfer' ), wp_date( get_option( 'date_format' ), $to ) ) ) . '</span>';
			}
		} else {
			echo '<span class="description">–</span></td><td class="num"><span class="description">–</span>';
		}
		echo '</td><td class="num">';
		$manage = $d['manage_stock'] ?? false;
		if ( $manage && 'parent' !== $manage ) {
			self::input( $base . '[stock_quantity]', null === ( $d['stock_quantity'] ?? null ) ? '' : $d['stock_quantity'], 'int', __( 'Stock', 'izot-product-transfer' ) );
		} else {
			$st = wc_get_product_stock_status_options();
			echo '<span class="description">' . esc_html( 'parent' === $manage ? __( 'from the product', 'izot-product-transfer' ) : ( $st[ $d['stock_status'] ?? 'instock' ] ?? '' ) ) . '</span>';
		}
		echo '</td><td class="num">';
		self::input( $base . '[weight]', $d['weight'] ?? '', 'number', __( 'Weight', 'izot-product-transfer' ) );
		echo '</td>';
	}

	private static function input( $name, $value, $type, $label, $class = '' ) {
		$attrs = 'number' === $type ? ' inputmode="decimal" pattern="[0-9]*[.,]?[0-9]*"' : ( 'int' === $type ? ' inputmode="numeric" pattern="-?[0-9]*"' : '' );
		$class = trim( 'izot-pt-in ' . $class . ( 'text' !== $type ? ' is-num' : '' ) );
		echo '<input type="text" class="' . esc_attr( $class ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '" aria-label="' . esc_attr( $label ) . '"' . $attrs . '>'; // phpcs:ignore
	}

	/** slug => name of every attribute value in the file, and taxonomy => label. */
	private static function attribute_labels( $d ) {
		$out = array();
		foreach ( (array) ( $d['attributes'] ?? array() ) as $a ) {
			$key           = ! empty( $a['taxonomy'] ) ? (string) $a['name'] : sanitize_title( $a['name'] ?? '' );
			$out[ $key ]   = array( 'label' => (string) ( $a['label'] ?? $a['name'] ?? $key ), 'values' => array() );
			if ( ! empty( $a['taxonomy'] ) ) {
				foreach ( (array) ( $a['options'] ?? array() ) as $o ) {
					$out[ $key ]['values'][ $o['slug'] ?? '' ] = $o['name'] ?? '';
				}
			}
		}
		return $out;
	}

	private static function variation_title( $v, $labels ) {
		$parts = array();
		foreach ( (array) ( $v['attributes'] ?? array() ) as $k => $val ) {
			$key     = sanitize_title( $k );
			$label   = $labels[ $key ]['label'] ?? $k;
			$name    = '' === (string) $val ? __( 'any', 'izot-product-transfer' ) : ( $labels[ $key ]['values'][ $val ] ?? $val );
			$parts[] = $label . ': ' . $name;
		}
		return $parts ? implode( ', ', $parts ) : '#' . ( $v['id'] ?? '' );
	}

	/** Marks changed fields and warns before leaving with unsaved changes. */
	private static function edit_script() {
		$one  = __( '1 changed field', 'izot-product-transfer' );
		/* translators: %d: number of fields */
		$many = __( '%d changed fields', 'izot-product-transfer' );
		?>
		<script>
		( function () {
			var form = document.getElementById( 'izot-pt-confirm' ), out = form && form.querySelector( '.izot-pt-changed-count' ), sending = false;
			if ( ! form ) { return; }
			function count() {
				var n = 0;
				form.querySelectorAll( '.izot-pt-in' ).forEach( function ( el ) {
					var changed = el.value !== el.defaultValue;
					el.classList.toggle( 'is-changed', changed );
					n += changed ? 1 : 0;
				} );
				out.hidden = ! n;
				out.textContent = 1 === n ? <?php echo wp_json_encode( $one ); ?> : <?php echo wp_json_encode( $many ); ?>.replace( '%d', n );
				return n;
			}
			form.addEventListener( 'input', count );
			// Ticking products in and out of the import.
			var all = form.querySelector( '.izot-pt-pick-all' ), ones = form.querySelectorAll( '.izot-pt-pick-one' ), go = form.querySelector( '.izot-pt-actions .button-primary' ), stat = document.querySelector( '.izot-pt-stat.is-selected strong' );
			function picked() {
				var n = 0;
				ones.forEach( function ( c ) { c.closest( 'tbody' ).classList.toggle( 'is-skipped', ! c.checked ); n += c.checked ? 1 : 0; } );
				if ( all ) { all.checked = n === ones.length; all.indeterminate = n > 0 && n < ones.length; }
				if ( stat ) { stat.textContent = n + ' / ' + ones.length; }
				if ( go ) { go.disabled = ! n; }
			}
			if ( all ) {
				all.addEventListener( 'change', function () { ones.forEach( function ( c ) { c.checked = all.checked; } ); picked(); } );
				ones.forEach( function ( c ) { c.addEventListener( 'change', picked ); } );
				picked();
			}
			form.addEventListener( 'submit', function () { sending = true; } );
			window.addEventListener( 'beforeunload', function ( e ) {
				if ( ! sending && count() ) { e.preventDefault(); e.returnValue = ''; }
			} );
		} )();
		</script>
		<?php
	}

	/** Linking the attributes and values of the file to the ones of this shop. */
	private static function render_attribute_map( $dict, $map ) {
		if ( ! $dict ) {
			return;
		}
		$shop  = IZOT_PT_Attributes::shop_attributes();
		$terms = array();
		foreach ( array_keys( $shop ) as $tax ) {
			$terms[ $tax ] = IZOT_PT_Attributes::shop_values( $tax );
		}
		echo '<section class="izot-pt-card izot-pt-map"><h3><span class="dashicons dashicons-admin-links" aria-hidden="true"></span> ' . esc_html__( 'Attributes and values', 'izot-product-transfer' ) . '</h3>';
		echo '<p class="description">' . esc_html__( 'Link every attribute and value from the file to the one you already have, so nothing is duplicated. The same slug or name is linked automatically – check the rest.', 'izot-product-transfer' ) . '</p>';
		foreach ( $dict as $i => $a ) {
			$m  = $map[ $a['name'] ];
			$to = $m['to'];
			echo '<div class="izot-pt-map-attr" data-index="' . (int) $i . '">';
			echo '<div class="izot-pt-map-head"><strong>' . esc_html( $a['label'] ) . '</strong> <code>' . esc_html( $a['name'] ) . '</code><span class="izot-pt-arrow">→</span>';
			echo '<select class="izot-pt-map-to" name="map[' . (int) $i . '][to]">';
			/* translators: %s: attribute name */
			echo '<option value="">' . esc_html( sprintf( __( '+ New attribute “%s”', 'izot-product-transfer' ), $a['label'] ) ) . '</option>';
			foreach ( $shop as $tax => $label ) {
				echo '<option value="' . esc_attr( $tax ) . '"' . selected( $to, $tax, false ) . '>' . esc_html( $label . ' (' . $tax . ')' ) . '</option>';
			}
			echo '</select></div><table class="izot-pt-map-values"><tbody>';
			foreach ( $a['values'] as $j => $v ) {
				$sel   = (string) ( $m['values'][ $v['slug'] ] ?? '' );
				$color = self::meta_color( $v['meta'] );
				echo '<tr class="' . ( '' === $sel ? 'is-new' : 'is-linked' ) . '"><td class="from">';
				echo $color ? '<span class="izot-pt-chip" style="background:' . esc_attr( $color ) . '"></span>' : ''; // phpcs:ignore
				echo '<span>' . esc_html( $v['name'] ) . '</span> <code>' . esc_html( rawurldecode( $v['slug'] ) ) . '</code></td><td class="izot-pt-arrow">→</td><td>';
				echo '<select class="izot-pt-map-value" name="map[' . (int) $i . '][v][' . (int) $j . ']" data-name="' . esc_attr( $v['name'] ) . '" data-slug="' . esc_attr( $v['slug'] ) . '">';
				/* translators: %s: value name */
				echo '<option value="">' . esc_html( sprintf( __( '+ New value “%s”', 'izot-product-transfer' ), $v['name'] ) ) . '</option>';
				foreach ( $terms[ $to ] ?? array() as $slug => $name ) {
					echo '<option value="' . esc_attr( $slug ) . '"' . selected( $sel, (string) $slug, false ) . '>' . esc_html( $name ) . '</option>';
				}
				echo '</select></td></tr>';
			}
			echo '</tbody></table></div>';
		}
		echo '<p><button type="submit" name="refresh" value="1" class="button">' . esc_html__( 'Apply and check again', 'izot-product-transfer' ) . '</button> <span class="description izot-pt-map-dirty" hidden>' . esc_html__( 'Changed – apply to see the result below.', 'izot-product-transfer' ) . '</span></p>';
		echo '</section>';
		$new_value = __( '+ New value “%s”', 'izot-product-transfer' );
		?>
		<script>
		( function () {
			var terms = <?php echo wp_json_encode( (object) $terms ); ?>, newValue = <?php echo wp_json_encode( $new_value ); ?>;
			function norm( s ) { return String( s ).trim().toLowerCase(); }
			function dirty() { var d = document.querySelector( '.izot-pt-map-dirty' ); if ( d ) { d.hidden = false; } }
			function mark( sel ) { sel.closest( 'tr' ).className = sel.value ? 'is-linked' : 'is-new'; }
			document.querySelectorAll( '.izot-pt-map-attr' ).forEach( function ( box ) {
				box.querySelector( '.izot-pt-map-to' ).addEventListener( 'change', function () {
					var list = terms[ this.value ] || {};
					box.querySelectorAll( '.izot-pt-map-value' ).forEach( function ( sel ) {
						var slug = sel.dataset.slug, name = sel.dataset.name, pick = '';
						sel.innerHTML = '';
						sel.add( new Option( newValue.replace( '%s', name ), '' ) );
						Object.keys( list ).forEach( function ( s ) {
							sel.add( new Option( list[ s ], s ) );
							if ( ! pick && ( s === slug || norm( list[ s ] ) === norm( name ) ) ) { pick = s; }
						} );
						sel.value = pick;
						mark( sel );
					} );
					dirty();
				} );
				box.querySelectorAll( '.izot-pt-map-value' ).forEach( function ( sel ) {
					sel.addEventListener( 'change', function () { mark( sel ); dirty(); } );
				} );
			} );
		} )();
		</script>
		<?php
	}

	private static function meta_color( $meta ) {
		foreach ( (array) $meta as $v ) {
			if ( is_string( $v ) && preg_match( '/^#?([0-9a-f]{3}|[0-9a-f]{6}|[0-9a-f]{8})$/i', trim( $v ), $m ) ) {
				return '#' . $m[1];
			}
		}
		return '';
	}

	/** Attribute types and the colours / images of the values (swatches). */
	private static function render_swatches( $plan ) {
		if ( empty( $plan['swatches'] ) && empty( $plan['attr_types'] ) ) {
			return;
		}
		echo '<section class="izot-pt-card izot-pt-swatches"><h3>' . esc_html__( 'Swatches (colours and images of attribute values)', 'izot-product-transfer' ) . '</h3>';
		foreach ( $plan['attr_types'] as $t ) {
			$msg = array(
				/* translators: 1: attribute, 2: type */
				'new'     => __( '“%1$s” will be created with the type “%2$s”.', 'izot-product-transfer' ),
				/* translators: 1: attribute, 2: type */
				'change'  => __( '“%1$s” is a plain select here – it will get the type “%2$s”.', 'izot-product-transfer' ),
				/* translators: 1: attribute, 2: type */
				'missing' => __( '“%1$s” is of type “%2$s”, which is not available on this site – install the same swatches plugin. The colours are imported anyway and will show once it is active.', 'izot-product-transfer' ),
			);
			echo '<p class="' . ( 'missing' === $t['state'] ? 'izot-pt-warn' : 'description' ) . '">' . esc_html( sprintf( $msg[ $t['state'] ] ?? $msg['new'], $t['label'], $t['type'] ) ) . '</p>';
		}
		if ( $plan['swatches'] ) {
			$act = array(
				'new'     => __( 'new value', 'izot-product-transfer' ),
				'set'     => __( 'will be added', 'izot-product-transfer' ),
				'replace' => __( 'will be replaced', 'izot-product-transfer' ),
				'keep'    => __( 'stays as it is here', 'izot-product-transfer' ),
			);
			echo '<ul class="izot-pt-swatch-list">';
			foreach ( $plan['swatches'] as $w ) {
				echo '<li class="is-' . esc_attr( $w['action'] ) . '">';
				if ( 'replace' === $w['action'] && $w['current'] ) {
					echo self::chip( $w['current'], '' ) . '<span class="izot-pt-arrow">→</span>'; // phpcs:ignore
				}
				echo self::chip( $w['color'], $w['image'] ); // phpcs:ignore
				echo '<span class="izot-pt-swatch-name">' . esc_html( $w['label'] ) . '</span>';
				if ( $w['color'] ) {
					echo ' <code>' . esc_html( $w['color'] ) . '</code>';
				}
				echo ' <span class="izot-pt-swatch-act">' . esc_html( $act[ $w['action'] ] ) . '</span></li>';
			}
			echo '</ul>';
			if ( wp_list_filter( $plan['swatches'], array( 'action' => 'keep' ) ) ) {
				echo '<p class="description">' . esc_html__( 'Values that already have a different colour here keep it. Choose “Update the existing product” to take the colours from the file.', 'izot-product-transfer' ) . '</p>';
			}
		}
		echo '</section>';
	}

	private static function chip( $color, $image ) {
		if ( $image ) {
			return '<span class="izot-pt-chip is-image" style="background-image:url(' . esc_url( $image ) . ')"></span>';
		}
		return '<span class="izot-pt-chip" style="background:' . esc_attr( $color ) . '"></span>';
	}

	private static function stat( $n, $label, $class ) {
		echo '<div class="izot-pt-stat is-' . esc_attr( $class ) . '"><strong>' . esc_html( (string) $n ) . '</strong><span>' . esc_html( $label ) . '</span></div>';
	}

	private static function render_result() {
		$key = 'izot_pt_result_' . get_current_user_id();
		$r   = get_transient( $key );
		delete_transient( $key );
		if ( ! $r ) {
			return;
		}
		if ( ! empty( $r['error'] ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $r['error'] ) . '</p></div>';
			return;
		}
		$done   = $r['results'] ?? array();
		$values = 'values' === ( $r['kind'] ?? '' );
		echo '<div class="notice notice-success izot-pt-result"><p><strong>';
		if ( $values ) {
			/* translators: %d: number of attribute values */
			echo esc_html( sprintf( _n( '%d value saved.', '%d values saved.', count( $done ), 'izot-product-transfer' ), count( $done ) ) );
		} else {
			/* translators: %d: number of products */
			echo esc_html( sprintf( _n( '%d product imported.', '%d products imported.', count( $done ), 'izot-product-transfer' ), count( $done ) ) );
		}
		echo '</strong></p><ul>';
		foreach ( $done as $row ) {
			$label = 'updated' === $row[2] ? __( 'updated', 'izot-product-transfer' ) : __( 'created', 'izot-product-transfer' );
			echo '<li>' . ( ! empty( $row[4] ) ? '<span class="izot-pt-chip is-small" style="background:' . esc_attr( IZOT_PT_Values::hex( $row[4] ) ) . '"></span> ' : '' );
			echo '<a href="' . esc_url( $row[3] ?? get_edit_post_link( $row[0] ) ) . '">' . esc_html( $row[1] ) . '</a> – ' . esc_html( $label ) . '</li>';
		}
		echo '</ul></div>';
		$warn = array_filter( (array) ( $r['log'] ?? array() ), function ( $l ) {
			return 'info' !== $l[0];
		} );
		$info = array_filter( (array) ( $r['log'] ?? array() ), function ( $l ) {
			return 'info' === $l[0];
		} );
		if ( $warn ) {
			echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Please check:', 'izot-product-transfer' ) . '</strong></p><ul class="izot-pt-log">';
			foreach ( $warn as $l ) {
				echo '<li>' . esc_html( $l[1] ) . '</li>';
			}
			echo '</ul></div>';
		}
		if ( $info ) {
			echo '<div class="notice notice-info"><ul class="izot-pt-log">';
			foreach ( $info as $l ) {
				echo '<li>' . esc_html( $l[1] ) . '</li>';
			}
			echo '</ul></div>';
		}
	}
}
