<?php
defined( 'ABSPATH' ) || exit;

/**
 * IZOT Insights admin – Menu button, menu order, admin assets and JS translations.
 * Part of class SI_Admin (used as a trait).
 */
trait SI_Admin_Menu {

	public static function menu() {
		add_menu_page(
			'IZOT Insights',
			'<span class="si-menu-label"><span class="si-menu-brand">IZOT</span> <span class="si-menu-name">Insights</span></span>',
			'manage_woocommerce',
			self::SLUG,
			array( __CLASS__, 'render' ),
			'dashicons-chart-area',
			56
		);
	}

	/**
	 * Думата „IZOT“ взима точно шрифта на бутона „IZOT“ в менюто (шрифт, дебелина, разредка, размер),
	 * за да изглеждат еднакво, без да знаем кой шрифт ползва другото приложение. Цветът остава червен.
	 */
	public static function menu_font_script() {
		?>
		<script id="izot-insights-menu-font">
		(function () {
			var mine = document.querySelector('#toplevel_page_<?php echo esc_js( self::SLUG ); ?> .si-menu-brand');
			if (!mine) return;
			var items = document.querySelectorAll('#adminmenu > li.menu-top');
			for (var i = 0; i < items.length; i++) {
				if (items[i].id === 'toplevel_page_<?php echo esc_js( self::SLUG ); ?>') continue;
				var name = items[i].querySelector('.wp-menu-name');
				if (!name) continue;
				var copy = name.cloneNode(true);
				copy.querySelectorAll('.update-plugins, .awaiting-mod, .menu-counter, .count').forEach(function (n) { n.remove(); });
				if (!/^IZOT( (SUITE|HUB))?$/.test(copy.textContent.replace(/\s+/g, ' ').trim().toUpperCase())) continue;
				// Най-вътрешният елемент, който съдържа самата дума.
				var el = name, all = name.querySelectorAll('*');
				for (var j = all.length - 1; j >= 0; j--) {
					if (all[j].textContent.trim().toUpperCase() === 'IZOT') { el = all[j]; break; }
				}
				var cs = window.getComputedStyle(el);
				['fontFamily', 'fontWeight', 'fontStyle', 'letterSpacing', 'textTransform'].forEach(function (p) { mine.style[p] = cs[p]; });
				mine.style.fontSize = Math.min(parseFloat(cs.fontSize) || 14, 15) + 'px'; // по-голям шрифт не би се събрал на един ред
				break;
			}
		})();
		</script>
		<?php
	}

	/** Главният бутон на IZOT в менюто: „IZOT“, „IZOT Suite“ (и „IZOT Hub“). */
	public static function is_izot_hub_title( $title ) {
		return (bool) preg_match( '/^IZOT(\s+(Suite|Hub))?$/iu', trim( preg_replace( '/\s+/u', ' ', (string) $title ) ) );
	}

	/**
	 * Нарежда IZOT Insights веднага след бутона „IZOT“ в менюто (ако има такъв).
	 * Търси се елемент, чието име е само „IZOT“ (без броячи); с филтъра si_menu_after може да се посочи друг slug.
	 */
	public static function menu_order( $order ) {
		global $menu;
		if ( ! is_array( $order ) || ! is_array( $menu ) ) {
			return $order;
		}
		$hub = null;
		foreach ( $menu as $item ) {
			$slug = isset( $item[2] ) ? (string) $item[2] : '';
			if ( '' === $slug || self::SLUG === $slug ) {
				continue;
			}
			// Махаме брояча (напр. „IZOT 3“) и HTML, остава само името.
			$title = preg_replace( '#<span[^>]*class="[^"]*(update-plugins|awaiting-mod|menu-counter|count)[^"]*"[^>]*>.*?</span>#is', '', (string) ( $item[0] ?? '' ) );
			$title = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $title ) ) );
			if ( self::is_izot_hub_title( $title ) ) {
				$hub = $slug;
				break;
			}
		}
		$hub = apply_filters( 'si_menu_after', $hub );
		if ( ! $hub || ! in_array( $hub, $order, true ) || ! in_array( self::SLUG, $order, true ) ) {
			return $order;
		}
		$order = array_values( array_diff( $order, array( self::SLUG ) ) );
		array_splice( $order, array_search( $hub, $order, true ) + 1, 0, array( self::SLUG ) );
		return $order;
	}

	/**
	 * Единен вид на приложенията на IZOT в менюто на WordPress: цветна чертичка отляво и цветна дума „IZOT“.
	 * Ключът е slug-ът на менюто, стойността – цветът на приложението (IZOT Insights – червено).
	 */
	public static function menu_style() {
		$izot_apps = array(
			self::SLUG => '#ff3b30',
		);

		$css = '';
		foreach ( $izot_apps as $slug => $color ) {
			$id   = '#toplevel_page_' . sanitize_html_class( $slug );
			$css .= "
		{$id} { --izot-app-color: {$color}; }
		#adminmenu {$id} > a.menu-top { box-shadow: inset 4px 0 0 var(--izot-app-color); }
		/* Собствени класове и без пренасяне – чужди стилове за .izot-brand не могат да го разбият на 2 реда. */
		#adminmenu {$id} .si-menu-label { display: inline !important; white-space: nowrap !important; }
		#adminmenu {$id} .si-menu-brand,
		#adminmenu {$id} .si-menu-name { display: inline !important; float: none !important; width: auto !important; margin: 0 !important; color: var(--izot-app-color); }
		#adminmenu {$id} .si-menu-brand { font-weight: 800; letter-spacing: .08em; }
		#adminmenu li{$id}.current > a.menu-top,
		#adminmenu li{$id}.wp-has-current-submenu > a.menu-top {
			background: color-mix(in srgb, var(--izot-app-color) 22%, #1d2327);
			color: #fff;
			box-shadow: inset 4px 0 0 var(--izot-app-color);
		}
		#adminmenu li{$id}.current .si-menu-brand,
		#adminmenu li{$id}.current .si-menu-name,
		#adminmenu li{$id}.wp-has-current-submenu .si-menu-brand,
		#adminmenu li{$id}.wp-has-current-submenu .si-menu-name { color: #fff; }
		#adminmenu li{$id}:not(.current):not(.wp-has-current-submenu) > a.menu-top:hover .si-menu-brand,
		#adminmenu li{$id}:not(.current):not(.wp-has-current-submenu) > a.menu-top:hover .si-menu-name {
			color: color-mix(in srgb, var(--izot-app-color) 70%, #ffffff);
		}";
		}

		echo '<style id="izot-apps-menu-insights">' . $css . '</style>'; // phpcs:ignore WordPress.Security.EscapeOutput
	}

	/** Текстовете за JavaScript (admin.js, charts.js) – преведени. */
	public static function js_i18n() {
		return array(
			'Preparing…' => __( 'Preparing…', 'store-insights' ),
			'More' => __( 'More', 'store-insights' ),
			'Show all' => __( 'Show all', 'store-insights' ),
			'Show less' => __( 'Show less', 'store-insights' ),
			'Less' => __( 'Less', 'store-insights' ),
			'Subject: ' => __( 'Subject: ', 'store-insights' ),
			'The preview could not be loaded. Check your connection and try again.' => __( 'The preview could not be loaded. Check your connection and try again.', 'store-insights' ),
			'Selected: ' => __( 'Selected: ', 'store-insights' ),
			'No countries selected' => __( 'No countries selected', 'store-insights' ),
			' # my IP' => __( ' # my IP', 'store-insights' ),
			'Added – press “Save”' => __( 'Added – press “Save”', 'store-insights' ),
			'Save' => __( 'Save', 'store-insights' ),
			'File ready – press “' => __( 'File ready – press “', 'store-insights' ),
			'Choose another file' => __( 'Choose another file', 'store-insights' ),
			' is a ZIP archive (probably the plugin itself), not the Google key. You need a small .json file (about 2 KB) from Google Cloud → Service Accounts → Keys.' => __( ' is a ZIP archive (probably the plugin itself), not the Google key. You need a small .json file (about 2 KB) from Google Cloud → Service Accounts → Keys.', 'store-insights' ),
			': the file is ' => __( ': the file is ', 'store-insights' ),
			' KB – the Google key is about 2 KB. Another file was probably chosen.' => __( ' KB – the Google key is about 2 KB. Another file was probably chosen.', 'store-insights' ),
			': this is not a service account JSON key. Download it from “Keys → Add key → Create new key → JSON”.' => __( ': this is not a service account JSON key. Download it from “Keys → Add key → Create new key → JSON”.', 'store-insights' ),
			'The file cannot be read.' => __( 'The file cannot be read.', 'store-insights' ),
			'You have unsaved changes' => __( 'You have unsaved changes', 'store-insights' ),
			' by day' => __( ' by day', 'store-insights' ),
			'Show/hide on the chart' => __( 'Show/hide on the chart', 'store-insights' ),
			'Visitors, viewed pages and orders ' => __( 'Visitors, viewed pages and orders ', 'store-insights' ),
			'by hour' => __( 'by hour', 'store-insights' ),
			'by day' => __( 'by day', 'store-insights' ),
			'Choose a metric above' => __( 'Choose a metric above', 'store-insights' ),
		);
	}

	public static function assets( $hook ) {
		if ( 'index.php' === $hook && current_user_can( 'manage_woocommerce' ) ) {
			wp_enqueue_style( 'si-widget', SI_URL . 'assets/widget.css', array(), SI_VERSION );
			wp_enqueue_script( 'si-charts', SI_URL . 'assets/charts.js', array(), SI_VERSION, true );
			wp_enqueue_script( 'si-widget', SI_URL . 'assets/widget.js', array(), SI_VERSION, true );
			wp_add_inline_script( 'si-charts', 'window.SI_I18N = ' . wp_json_encode( self::js_i18n() ) . ';', 'before' );
		}
		if ( 'toplevel_page_' . self::SLUG === $hook ) {
			if ( isset( $_GET['tab'] ) && 'products' === $_GET['tab'] ) {
				wp_enqueue_style( 'si-traffic', SI_URL . 'assets/product-traffic.css', array(), SI_VERSION );
				wp_enqueue_script( 'si-traffic', SI_URL . 'assets/product-traffic.js', array(), SI_VERSION, true );
				wp_localize_script( 'si-traffic', 'SI_TRAFFIC', array(
					'url' => rest_url( 'izot-insights/v1/app/product-traffic' ),
					'locale' => get_user_locale(), 'nonce' => wp_create_nonce( 'wp_rest' ),
					'today' => wp_date( 'Y-m-d' ), 'user' => get_current_user_id(),
				) );
			}
			if ( isset( $_GET['tab'] ) && 'graphs' === $_GET['tab'] ) {
				wp_enqueue_style( 'si-graphs', SI_URL . 'assets/graphs.css', array(), SI_VERSION );
				wp_enqueue_script( 'si-graphs', SI_URL . 'assets/graphs.js', array(), SI_VERSION, true );
				wp_localize_script( 'si-graphs', 'IZOT_GRAPHS', array(
					'url' => rest_url( 'izot-insights/v1/app/charts' ),
					'settingsUrl' => rest_url( 'izot-insights/v1/app/chart-settings' ),
					'charts' => SI_Graphs::preferences(),
					'nonce' => wp_create_nonce( 'wp_rest' ),
					'locale' => str_replace( '_', '-', get_user_locale() ),
				) );
			}
			wp_enqueue_style( 'si-admin', SI_URL . 'assets/admin.css', array(), SI_VERSION );
			wp_enqueue_script( 'si-admin', SI_URL . 'assets/admin.js', array( 'jquery', 'wp-color-picker' ), SI_VERSION, true );
			if ( isset( $_GET['section'] ) && 'upsell' === $_GET['section'] ) { // phpcs:ignore WordPress.Security.NonceVerification
				wp_enqueue_style( 'woocommerce_admin_styles' );
				wp_enqueue_script( 'wc-enhanced-select' );
			}
			wp_enqueue_script( 'si-charts', SI_URL . 'assets/charts.js', array(), SI_VERSION, true );
			wp_add_inline_script( 'si-admin', 'window.SI_I18N = ' . wp_json_encode( self::js_i18n() ) . ';', 'before' );
			wp_enqueue_script( 'wc-enhanced-select' );
			if ( isset( $_GET['section'] ) && 'phone' === $_GET['section'] ) {
				wp_enqueue_script( 'si-qrcode', SI_URL . 'assets/vendor/qrcode.js', array(), '1.4.4', false ); // qrcode-generator by Kazuhiko Arase, MIT
			}
			wp_enqueue_style( 'wp-color-picker' );
			wp_enqueue_script( 'wp-color-picker' );
			wp_enqueue_style( 'si-stock-alerts', SI_URL . 'assets/stock-alerts.css', array(), SI_VERSION );
			wp_enqueue_style( 'woocommerce_admin_styles' );
			wp_localize_script( 'si-admin', 'SI_ADMIN', array(
				'ajax'     => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( 'si_preview' ),
				'currency' => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ),
			) );
		}
	}
}
