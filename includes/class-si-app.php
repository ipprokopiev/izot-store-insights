<?php
defined( 'ABSPATH' ) || exit;

/**
 * Mobile app (PWA) at /izot-app/: sales and orders, abandoned carts, what runs out, visitors.
 * Installed from Chrome on Android (“Install app”) – an icon on the home screen, full screen.
 * Only logged-in administrators and shop managers; the data comes from a REST endpoint that checks the rights on every call.
 */
class SI_App {

	const SLUG = 'izot-app';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'route' ), 99 );
		add_action( 'rest_api_init', array( __CLASS__, 'rest' ) );
	}

	public static function url( $file = '' ) {
		return home_url( '/' . self::SLUG . '/' . $file );
	}

	/* ---------- Routes: page, manifest, service worker ---------- */

	public static function route() {
		$path = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ) : ''; // phpcs:ignore
		$home = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		$base = $home . '/' . self::SLUG;
		if ( $path !== $base && 0 !== strpos( $path, $base . '/' ) ) {
			return;
		}
		$rest = trim( substr( $path, strlen( $base ) ), '/' );
		if ( 'manifest.webmanifest' === $rest ) {
			self::manifest();
		} elseif ( 'sw.js' === $rest ) {
			self::service_worker();
		} elseif ( 'push.json' === $rest ) {
			nocache_headers();
			header( 'Content-Type: application/json; charset=utf-8' );
			$tok = isset( $_GET['t'] ) ? preg_replace( '/[^a-z0-9]/', '', strtolower( (string) wp_unslash( $_GET['t'] ) ) ) : ''; // phpcs:ignore
			echo wp_json_encode( strlen( $tok ) === 32 ? SI_Push::take( $tok ) : array(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			exit;
		} elseif ( 'pair' === $rest ) {
			self::pair_login();
		} elseif ( '' === $rest ) {
			self::page();
		}
	}

	private static function manifest() {
		header( 'Content-Type: application/manifest+json; charset=utf-8' );
		echo wp_json_encode( array(
			'id'               => self::url(),
			'name'             => 'IZOT Insights – ' . get_bloginfo( 'name' ),
			'short_name'       => 'IZOT',
			'description'      => __( 'Sales, orders, abandoned carts and stock of your shop.', 'store-insights' ),
			'start_url'        => self::url( '?source=pwa' ),
			'scope'            => self::url(),
			'display'          => 'standalone',
			'orientation'      => 'portrait',
			'background_color' => '#f2f2f7',
			'theme_color'      => '#f2f2f7',
			'lang'             => substr( get_user_locale(), 0, 2 ),
			'icons'            => array(
				array( 'src' => SI_URL . 'assets/app/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any' ),
				array( 'src' => SI_URL . 'assets/app/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any' ),
				array( 'src' => SI_URL . 'assets/app/icon-maskable-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable' ),
			),
		), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		exit;
	}

	/** Keeps the app shell for opening without internet; the data itself always comes fresh (the last copy is kept in the app). */
	private static function service_worker() {
		header( 'Content-Type: application/javascript; charset=utf-8' );
		header( 'Service-Worker-Allowed: ' . wp_parse_url( self::url(), PHP_URL_PATH ) );
		$cache  = 'izot-app-' . SI_VERSION;
		$assets = array( SI_URL . 'assets/app/app.css?ver=' . SI_VERSION, SI_URL . 'assets/app/app.js?ver=' . SI_VERSION, SI_URL . 'assets/app/icon-192.png', SI_URL . 'assets/graphs.js?ver=' . SI_VERSION, SI_URL . 'assets/graphs.css?ver=' . SI_VERSION, SI_URL . 'assets/product-traffic.js?ver=' . SI_VERSION, SI_URL . 'assets/product-traffic.css?ver=' . SI_VERSION );
		?>
const CACHE = <?php echo wp_json_encode( $cache ); ?>;
const SHELL = <?php echo wp_json_encode( $assets, JSON_UNESCAPED_SLASHES ); ?>;
const PAGE = <?php echo wp_json_encode( self::url(), JSON_UNESCAPED_SLASHES ); ?>;
self.addEventListener('install', e => {
	e.waitUntil(caches.open(CACHE).then(c => Promise.all([
		c.addAll(SHELL),
		// The app page itself (only when logged in – a redirect to the login page is not kept).
		fetch(PAGE, { credentials: 'same-origin' }).then(res => { if (res.ok && !res.redirected) return c.put(PAGE, res); }).catch(() => {})
	])).then(() => self.skipWaiting()));
});
self.addEventListener('activate', e => { e.waitUntil(caches.keys().then(ks => Promise.all(ks.filter(k => k.startsWith('izot-app-') && k !== CACHE).map(k => caches.delete(k)))).then(() => self.clients.claim())); });
const MSGS = <?php echo wp_json_encode( self::url( 'push.json' ), JSON_UNESCAPED_SLASHES ); ?>;
// Serialize push batches and foreground resets. Keep the count across worker restarts.
let badgeQueue = Promise.resolve();
function updateBadge(increment) {
	if (!self.navigator.setAppBadge || !self.navigator.clearAppBadge) return Promise.resolve();
	badgeQueue = badgeQueue.then(async () => {
		const cache = await caches.open('izot-push');
		if (increment) {
			const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
			if (windows.some(w => w.url.startsWith(PAGE) && w.visibilityState === 'visible')) increment = 0;
		}
		if (!increment) {
			await cache.delete('badge-count');
			await self.navigator.clearAppBadge();
			return;
		}
		const saved = await cache.match('badge-count');
		const count = (saved ? Number(await saved.text()) || 0 : 0) + increment;
		await cache.put('badge-count', new Response(String(count)));
		await self.navigator.setAppBadge(count);
	}).catch(() => {}); // Badge permissions must never interrupt notification delivery.
	return badgeQueue;
}
self.addEventListener('message', e => {
	if (e.data === 'izot-clear-badge' && e.source && e.source.url.startsWith(PAGE)) {
		e.waitUntil(updateBadge(0));
	}
});
// A push arrives empty; the messages are fetched from the shop with this device’s own token.
self.addEventListener('push', e => {
	e.waitUntil(caches.open('izot-push').then(c => c.match('token')).then(r => r ? r.text() : '').then(tok => {
		if (!tok) return self.registration.showNotification('IZOT Insights', { body: '', icon: SHELL[2] });
		return fetch(MSGS + '?t=' + encodeURIComponent(tok), { cache: 'no-store' }).then(r => r.json()).then(list => {
			if (!list || !list.length) return;
			const notifications = Promise.all(list.slice(-4).map(m => self.registration.showNotification(m.title, { body: m.body, tag: m.tag || undefined, renotify: true, icon: SHELL[2], badge: SHELL[2], data: { url: m.url } })));
			return Promise.all([notifications, updateBadge(list.length)]);
		}).catch(() => self.registration.showNotification('IZOT Insights', { body: '…', icon: SHELL[2], data: { url: PAGE } }));
	}));
});
self.addEventListener('notificationclick', e => {
	e.notification.close();
	const url = (e.notification.data && e.notification.data.url) || PAGE;
	e.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(list => {
		for (const c of list) { if (c.url.startsWith(PAGE) && 'focus' in c) { c.navigate(url); return c.focus(); } }
		return self.clients.openWindow(url);
	}));
});
self.addEventListener('fetch', e => {
	const r = e.request;
	if (r.method !== 'GET') return;
	const url = new URL(r.url);
	if (r.mode === 'navigate' && url.href.startsWith(PAGE)) {
		// The page: always fresh (it carries the login check); the last copy only when offline.
		e.respondWith(fetch(r).then(res => { const copy = res.clone(); if (res.ok && !res.redirected) caches.open(CACHE).then(c => c.put(PAGE, copy)); return res; })
			.catch(() => caches.match(PAGE, { ignoreSearch: true }).then(hit => hit || new Response('<meta name="viewport" content="width=device-width"><p style="font:16px sans-serif;padding:40px;text-align:center">Offline</p>', { headers: { 'Content-Type': 'text/html; charset=utf-8' } }))));
		return;
	}
	if (SHELL.some(s => r.url === s)) {
		e.respondWith(caches.match(r).then(hit => hit || fetch(r)));
	}
});
		<?php
		exit;
	}

	private static function page() {
		if ( ! is_user_logged_in() ) {
			wp_safe_redirect( wp_login_url( self::url() ) );
			exit;
		}
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'store-insights' ), '', array( 'response' => 403 ) );
		}
		// Page caching and JS optimisation plugins must leave the app alone (it is per user and loads its own script).
		foreach ( array( 'DONOTCACHEPAGE', 'DONOTCACHEOBJECT', 'DONOTMINIFY', 'DONOTROCKETOPTIMIZE', 'DONOTCDN' ) as $c ) {
			if ( ! defined( $c ) ) {
				define( $c, true );
			}
		}
		do_action( 'litespeed_control_set_nocache', 'izot app' );
		nocache_headers();
		$cfg = array(
			'ver'      => SI_VERSION,
			'today'    => wp_date( 'Y-m-d' ),
			'charts'   => SI_Graphs::preferences(),
			'user'     => get_current_user_id(),
			'api'      => esc_url_raw( rest_url( 'izot-insights/v1/app' ) ),
			'nonce'    => wp_create_nonce( 'wp_rest' ),
			'sw'       => self::url( 'sw.js' ),
			'scope'    => self::url(),
			'admin'    => admin_url( 'admin.php?page=store-insights' ),
			'login'    => wp_login_url( self::url() ),
			'shop'     => get_bloginfo( 'name' ),
			'locale'   => str_replace( '_', '-', get_user_locale() ),
			'currency' => get_woocommerce_currency(),
			'i18n'     => self::i18n(),
		);
		$lang = esc_attr( substr( get_user_locale(), 0, 2 ) );
		header( 'Content-Type: text/html; charset=utf-8' );
		?>
<!doctype html>
<html lang="<?php echo $lang; // phpcs:ignore ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#f2f2f7" media="(prefers-color-scheme: light)">
<meta name="theme-color" content="#000000" media="(prefers-color-scheme: dark)">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="default">
<meta name="robots" content="noindex, nofollow">
<title>IZOT Insights</title>
<link rel="manifest" href="<?php echo esc_url( self::url( 'manifest.webmanifest' ) ); ?>">
<link rel="icon" href="<?php echo esc_url( SI_URL . 'assets/app/icon-192.png' ); ?>">
<link rel="apple-touch-icon" href="<?php echo esc_url( SI_URL . 'assets/app/apple-touch-icon.png' ); ?>">
<link rel="stylesheet" href="<?php echo esc_url( SI_URL . 'assets/graphs.css?ver=' . SI_VERSION ); ?>">
<link rel="stylesheet" href="<?php echo esc_url( SI_URL . 'assets/app/app.css?ver=' . SI_VERSION ); ?>">
<script data-cfasync="false" data-no-optimize="1" data-no-defer="1" data-no-minify="1" nowprocket>
/* Chrome fires “can be installed” once, early – keep it for the app script that loads a moment later. */
window.addEventListener('beforeinstallprompt', function (e) { e.preventDefault(); window.__izotInstall = e; });
window.addEventListener('appinstalled', function () { window.__izotInstalled = true; });
</script>
</head>
<body>
<div id="app" aria-live="polite"></div>
<script data-cfasync="false" data-no-optimize="1" data-no-defer="1" data-no-minify="1" nowprocket>window.IZOT_APP = <?php echo wp_json_encode( $cfg, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); ?>;</script>
<script src="<?php echo esc_url( SI_URL . 'assets/graphs.js?ver=' . SI_VERSION ); ?>" defer data-cfasync="false" data-no-optimize="1" data-no-defer="1" data-no-minify="1" nowprocket></script>
<link rel="stylesheet" href="<?php echo esc_url( SI_URL . 'assets/product-traffic.css?ver=' . SI_VERSION ); ?>">
<script src="<?php echo esc_url( SI_URL . 'assets/product-traffic.js?ver=' . SI_VERSION ); ?>" defer data-cfasync="false" data-no-optimize="1"></script>
<script src="<?php echo esc_url( SI_URL . 'assets/app/app.js?ver=' . SI_VERSION ); ?>" defer data-cfasync="false" data-no-optimize="1" data-no-defer="1" data-no-minify="1" nowprocket></script>
<noscript><p style="font:16px sans-serif;padding:40px;text-align:center"><?php esc_html_e( 'The app needs JavaScript.', 'store-insights' ); ?></p></noscript>
</body>
</html>
		<?php
		exit;
	}

	private static function i18n() {
		return array(
			'today' => __( 'Today', 'store-insights' ), 'd7' => __( '7 days', 'store-insights' ), 'd30' => __( '30 days', 'store-insights' ),
			'sales' => __( 'Sales', 'store-insights' ), 'orders' => __( 'Orders', 'store-insights' ), 'avg' => __( 'Average order', 'store-insights' ), 'items' => __( 'Items sold', 'store-insights' ),
			'latest' => __( 'Latest orders', 'store-insights' ), 'noOrders' => __( 'No orders in this period yet.', 'store-insights' ),
			'carts' => __( 'Abandoned carts', 'store-insights' ), 'cartValue' => __( 'Value in them', 'store-insights' ), 'recovered' => _x( 'Recovered', 'number of carts', 'store-insights' ), 'noCarts' => __( 'No abandoned carts in this period.', 'store-insights' ),
			'guest' => __( 'Guest', 'store-insights' ), 'call' => __( 'Call', 'store-insights' ), 'write' => __( 'Email', 'store-insights' ), 'journey' => __( 'Journey', 'store-insights' ), 'emailsSent' => __( 'reminders sent', 'store-insights' ),
			'stock' => __( 'Running out', 'store-insights' ), 'noStock' => __( 'Nothing is running out soon.', 'store-insights' ), 'out' => __( 'Out of stock', 'store-insights' ), 'days' => __( 'days', 'store-insights' ), 'reorder' => __( 'restock', 'store-insights' ), 'pcs' => __( 'pcs', 'store-insights' ),
			'visitors' => __( 'Visitors', 'store-insights' ), 'online' => __( 'online now', 'store-insights' ), 'visits' => __( 'Visits', 'store-insights' ), 'fromAi' => __( 'from AI', 'store-insights' ), 'sources' => __( 'Where they come from', 'store-insights' ),
			'vsPrev' => __( 'vs. the previous period', 'store-insights' ), 'updated' => __( 'Updated', 'store-insights' ), 'offline' => __( 'Offline – data from', 'store-insights' ), 'error' => __( 'Could not load the data.', 'store-insights' ), 'retry' => __( 'Try again', 'store-insights' ),
			'navHome' => __( 'Dashboard', 'store-insights' ), 'navLive' => __( 'Live', 'store-insights' ), 'navOrders' => __( 'Orders', 'store-insights' ), 'navCarts' => __( 'Carts', 'store-insights' ), 'navStock' => _x( 'Stock', 'app menu: the warehouse', 'store-insights' ),
			'navMore' => _x( 'More', 'app menu: all other sections', 'store-insights' ), 'reports' => __( 'Reports', 'store-insights' ), 'shopNow' => __( 'Shop right now', 'store-insights' ), 'appSettings' => __( 'App', 'store-insights' ),
			'rSales' => __( 'Sales', 'store-insights' ), 'rProducts' => __( 'Products', 'store-insights' ), 'rAudience' => __( 'Audience', 'store-insights' ), 'rPages' => __( 'Pages', 'store-insights' ), 'rSources' => __( 'Sources', 'store-insights' ), 'rSeo' => __( 'Keywords', 'store-insights' ), 'rAi' => __( 'AI visibility', 'store-insights' ), 'rSecurity' => __( 'Bot protection', 'store-insights' ),
			'noNet' => __( 'No connection to the shop. Check the internet on the phone.', 'store-insights' ), 'signedOut' => __( 'You are not signed in on this phone – the login has expired or was disconnected.', 'store-insights' ), 'signIn' => __( 'Sign in', 'store-insights' ), 'signInHint' => __( 'Sign in again, or pair the phone from the computer: IZOT Insights → Settings → Pair with a phone.', 'store-insights' ), 'badAnswer' => __( 'The shop answered with code %s instead of data – probably a security rule (Cloudflare or bot protection) stops this phone.', 'store-insights' ),
			'on' => __( 'On', 'store-insights' ), 'noData' => __( 'No data for the selected period.', 'store-insights' ), 'cancel' => __( 'Cancel', 'store-insights' ),
			'back' => __( 'Back', 'store-insights' ), 'more' => __( 'Show more', 'store-insights' ), 'all' => __( 'All', 'store-insights' ), 'nobody' => __( 'Nobody is on the site right now.', 'store-insights' ),
			'onSite' => __( 'on the site for', 'store-insights' ), 'pagesN' => __( 'pages', 'store-insights' ), 'inCart' => __( 'in the cart', 'store-insights' ), 'returning' => __( 'returning', 'store-insights' ), 'newV' => __( 'new', 'store-insights' ),
			'order' => __( 'Order', 'store-insights' ), 'customer' => __( 'Customer', 'store-insights' ), 'shipTo' => __( 'Delivery address', 'store-insights' ), 'products' => __( 'Products', 'store-insights' ), 'subtotal' => __( 'Subtotal', 'store-insights' ), 'shippingL' => __( 'Shipping', 'store-insights' ), 'discount' => __( 'Discount', 'store-insights' ), 'total' => __( 'Total', 'store-insights' ), 'payment' => __( 'Payment', 'store-insights' ), 'note' => __( 'Customer note', 'store-insights' ), 'source' => __( 'Source', 'store-insights' ),
			'changeStatus' => __( 'Change status', 'store-insights' ), 'confirmStatus' => __( 'Change the order status to “%s”?', 'store-insights' ), 'saved' => __( 'Saved', 'store-insights' ), 'openAdmin' => __( 'Open in WooCommerce', 'store-insights' ),
			'abandoned' => __( 'Abandoned', 'store-insights' ), 'recoveredL' => __( 'Recovered', 'store-insights' ), 'lost' => __( 'Lost', 'store-insights' ), 'journey2' => __( 'Journey on the site', 'store-insights' ), 'addedCart' => __( 'Added to the cart', 'store-insights' ), 'coupon' => __( 'Coupon', 'store-insights' ), 'viewOrder' => __( 'View the order', 'store-insights' ), 'visitor' => __( 'Visitor', 'store-insights' ),
			'search' => __( 'Search…', 'store-insights' ), 'perWeek' => __( 'per week', 'store-insights' ), 'daysLeft' => __( 'days left', 'store-insights' ), 'enough' => __( 'Enough', 'store-insights' ), 'soon' => __( 'Soon', 'store-insights' ), 'now' => __( 'Order now', 'store-insights' ),
			'stockL' => __( 'Stock', 'store-insights' ), 'sold30' => __( 'Sold in 30 days', 'store-insights' ), 'setStock' => __( 'Save', 'store-insights' ), 'notTracked' => __( 'stock not tracked', 'store-insights' ), 'variations' => __( 'Variations', 'store-insights' ), 'viewShop' => __( 'View in the shop', 'store-insights' ),
			'visits' => __( 'Visits', 'store-insights' ), 'viewCart' => __( 'View the cart', 'store-insights' ), 'search2' => __( 'searched', 'store-insights' ),
			'st_processing' => wc_get_order_status_name( 'processing' ), 'st_onhold' => wc_get_order_status_name( 'on-hold' ), 'st_completed' => wc_get_order_status_name( 'completed' ),
			'countries' => __( 'Countries', 'store-insights' ), 'allCountries' => __( 'All countries', 'store-insights' ), 'onlyCountries' => __( 'Showing only:', 'store-insights' ), 'apply' => __( 'Apply', 'store-insights' ), 'searchCountry' => __( 'Search country…', 'store-insights' ), 'stockAll' => __( 'Stock is for all countries.', 'store-insights' ), 'ccSynced' => __( 'The same choice as in the admin on the computer.', 'store-insights' ),
			'performance' => __( 'Performance', 'store-insights' ), 'vTraffic' => __( 'Traffic', 'store-insights' ), 'views' => __( 'Page views', 'store-insights' ), 'revenue' => __( 'Revenue', 'store-insights' ), 'mTotal' => _x( 'Total', 'sales: with shipping and VAT', 'store-insights' ), 'mGross' => _x( 'Gross', 'sales: before discounts', 'store-insights' ), 'mNet' => _x( 'Net', 'sales: after discounts and refunds', 'store-insights' ),
			'paidOrders' => __( 'Paid orders', 'store-insights' ), 'conversion' => __( 'Conversion', 'store-insights' ), 'period' => __( 'Period', 'store-insights' ),
			'p7' => __( 'Last 7 days', 'store-insights' ), 'p30' => __( 'Last 30 days', 'store-insights' ), 'pMonth' => __( 'This month', 'store-insights' ), 'pYear' => __( 'This year', 'store-insights' ),
			'reset' => __( 'Clear and reload', 'store-insights' ),
			'notif' => __( 'Notifications', 'store-insights' ), 'nOn' => __( 'Turn on notifications on this device', 'store-insights' ), 'nOff' => __( 'Turn off on this device', 'store-insights' ),
			'nIsOn' => __( 'On for this device', 'store-insights' ), 'nIsOff' => __( 'Off for this device', 'store-insights' ), 'nTest' => __( 'Send a test', 'store-insights' ), 'nTestSent' => __( 'Sent – it should appear in a few seconds.', 'store-insights' ),
			'nDenied' => __( 'The browser blocks notifications for this site. Allow them in the site settings (the icon to the left of the address) and try again.', 'store-insights' ),
			'nIos' => __( 'On iPhone notifications work only from the installed app: add it to the Home Screen first (Share → Add to Home Screen) and open it from there.', 'store-insights' ),
			'nNo' => __( 'This browser does not support notifications. Use Chrome on Android or a computer.', 'store-insights' ),
			'nWhat' => __( 'Notify me about', 'store-insights' ), 'nOrder' => __( 'New order', 'store-insights' ), 'nCart' => __( 'Abandoned cart over', 'store-insights' ), 'nStock' => __( 'Product running low or out of stock', 'store-insights' ), 'nAlert' => __( 'New “Notify me” request', 'store-insights' ), 'nDigest' => __( 'Weekly report (Monday morning)', 'store-insights' ),
			'nOthers' => __( 'Other devices with notifications:', 'store-insights' ),
			'install' => __( 'Install the app', 'store-insights' ),
			'installHow' => __( 'How to install', 'store-insights' ), 'hideInstall' => __( 'Do not show again', 'store-insights' ), 'close' => __( 'Close', 'store-insights' ),
			'iAndroid' => __( 'Android (Chrome)', 'store-insights' ), 'iAndroid1' => __( 'Tap the menu ⋮ at the top right.', 'store-insights' ), 'iAndroid2' => __( 'Choose “Install app” (or “Add to Home screen”).', 'store-insights' ),
			'iIos' => __( 'iPhone / iPad (Safari)', 'store-insights' ), 'iIos1' => __( 'Tap Share (the square with an arrow) at the bottom.', 'store-insights' ), 'iIos2' => __( 'Choose “Add to Home Screen”.', 'store-insights' ),
			'iPc' => __( 'Computer (Chrome or Edge)', 'store-insights' ), 'iPc1' => __( 'Click the install icon at the right end of the address bar (a screen with an arrow).', 'store-insights' ), 'iPc2' => __( 'Or: menu ⋮ → “Cast, save and share” → “Install page as app”.', 'store-insights' ),
			'iNote' => __( 'If you do not see the option, the app may already be installed – look for the IZOT icon among your apps.', 'store-insights' ), 'full' => __( 'Full version', 'store-insights' ), 'refresh' => __( 'Refresh', 'store-insights' ), /* translators: %s: time, e.g. “3 hours” */ 'agoFmt' => __( '%s ago', 'store-insights' ),
		);
	}

	/* ---------- Pairing a phone with a QR code ---------- */

	const PAIR_TTL  = 600;            // the code is valid for 10 minutes
	const PAIR_DAYS = 90;             // a paired phone stays logged in for 90 days

	/** A new one-time code for the current user; returns the address put into the QR code. */
	public static function pair_new( $user_id ) {
		$tok = wp_generate_password( 40, false, false );
		update_user_meta( $user_id, '_si_pair', array( 'h' => hash( 'sha256', $tok ), 'exp' => time() + self::PAIR_TTL, 'used' => 0 ) );
		return array( 'url' => add_query_arg( array( 'u' => (int) $user_id, 't' => $tok ), self::url( 'pair/' ) ), 'expires' => self::PAIR_TTL );
	}

	public static function pair_status( $user_id ) {
		$m = get_user_meta( $user_id, '_si_pair', true );
		return is_array( $m ) && ! empty( $m['used'] );
	}

	/** The phone opens the code: checks it, logs the user in for 90 days and opens the app. */
	private static function pair_login() {
		$uid = isset( $_GET['u'] ) ? absint( $_GET['u'] ) : 0;
		$tok = isset( $_GET['t'] ) ? sanitize_text_field( wp_unslash( $_GET['t'] ) ) : '';
		$m   = $uid ? get_user_meta( $uid, '_si_pair', true ) : null;
		$ok  = is_array( $m ) && '' !== $tok && hash_equals( (string) $m['h'], hash( 'sha256', $tok ) ) && time() <= (int) $m['exp'] && empty( $m['used'] ) && user_can( $uid, 'manage_woocommerce' );
		if ( ! $ok ) {
			self::message_page( __( 'This code has expired or was already used', 'store-insights' ), __( 'Create a new code on the computer: IZOT Insights → Settings → Pair with a phone, and scan it again.', 'store-insights' ) );
		}
		$m['used'] = time();
		update_user_meta( $uid, '_si_pair', $m );

		// A separate login session for the phone (90 days), so it can be disconnected on its own.
		$expires = time() + self::PAIR_DAYS * DAY_IN_SECONDS;
		$token   = WP_Session_Tokens::get_instance( $uid )->create( $expires );
		$keep    = function () {
			return self::PAIR_DAYS * DAY_IN_SECONDS;
		};
		add_filter( 'auth_cookie_expiration', $keep, 99 );
		wp_set_auth_cookie( $uid, true, is_ssl(), $token );
		remove_filter( 'auth_cookie_expiration', $keep, 99 );

		$ua      = SI_Geo::parse_ua( isset( $_SERVER['HTTP_USER_AGENT'] ) ? wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) : '' ); // phpcs:ignore
		$devices = (array) get_user_meta( $uid, '_si_paired', true );
		$devices[] = array( 'v' => hash( 'sha256', $token ), 'at' => time(), 'exp' => $expires, 'ua' => trim( $ua['browser'] . ' · ' . $ua['os'], ' ·' ) );
		update_user_meta( $uid, '_si_paired', array_slice( array_values( array_filter( $devices, 'is_array' ) ), -20 ) );

		wp_safe_redirect( self::url( '?paired=1' ) );
		exit;
	}

	/** Paired phones whose login session still exists. */
	public static function devices( $user_id ) {
		$sessions = (array) get_user_meta( $user_id, 'session_tokens', true );
		$out      = array();
		foreach ( (array) get_user_meta( $user_id, '_si_paired', true ) as $d ) {
			if ( is_array( $d ) && isset( $sessions[ $d['v'] ] ) && (int) $d['exp'] > time() ) {
				$out[] = $d;
			}
		}
		return $out;
	}

	/** Disconnects a phone: its login session is deleted, so it has to be paired again. */
	public static function revoke( $user_id, $verifier ) {
		$sessions = (array) get_user_meta( $user_id, 'session_tokens', true );
		unset( $sessions[ $verifier ] );
		update_user_meta( $user_id, 'session_tokens', $sessions );
		$left = array_values( array_filter( (array) get_user_meta( $user_id, '_si_paired', true ), function ( $d ) use ( $verifier ) {
			return is_array( $d ) && $d['v'] !== $verifier;
		} ) );
		update_user_meta( $user_id, '_si_paired', $left );
	}

	private static function message_page( $title, $text ) {
		status_header( 403 );
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="theme-color" content="#d92b21"><title>IZOT Insights</title>'
			. '<style>body{margin:0;font:16px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;background:#f4f5f7;color:#1d2327;display:flex;min-height:100vh;align-items:center;justify-content:center;padding:24px;box-sizing:border-box}main{background:#fff;border-radius:16px;padding:28px 24px;max-width:420px;text-align:center;box-shadow:0 2px 12px rgba(0,0,0,.06)}h1{font-size:19px;margin:12px 0 8px}p{color:#50575e;margin:0 0 18px}a{display:inline-block;background:#d92b21;color:#fff;text-decoration:none;padding:11px 20px;border-radius:10px;font-weight:600}.i{font-size:40px}</style></head><body><main><div class="i">📱</div>'
			. '<h1>' . esc_html( $title ) . '</h1><p>' . esc_html( $text ) . '</p><a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Log in with a password', 'store-insights' ) . '</a></main></body></html>';
		exit;
	}

	/* ---------- Country filter (shared with the admin: the same saved choice) ---------- */

	/** The countries chosen by the current user (same as the filter in the admin). '--' = unknown. */
	public static function cc() {
		$out = array();
		foreach ( (array) get_user_meta( get_current_user_id(), 'si_cc_filter', true ) as $c ) {
			$c = strtoupper( trim( (string) $c ) );
			if ( '--' === $c || preg_match( '/^[A-Z]{2}$/', $c ) ) {
				$out[] = $c;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/** " AND col IN (…)" for the chosen countries, or '' for all. */
	public static function cc_sql( $col = 'country' ) {
		$cc = self::cc();
		if ( ! $cc ) {
			return '';
		}
		return " AND {$col} IN (" . implode( ',', array_map( function ( $c ) {
			return "'" . ( '--' === $c ? '' : esc_sql( $c ) ) . "'";
		}, $cc ) ) . ')';
	}

	/**
	 * wc_get_orders() limited to the chosen billing countries.
	 * With HPOS a list of countries works in one query; legacy storage uses a scoped postmeta IN clause.
	 */
	public static function orders( $args ) {
		$cc = array_values( array_filter( self::cc(), function ( $c ) {
			return '--' !== $c;
		} ) );
		if ( ! $cc ) {
			return self::cc() ? array() : wc_get_orders( $args ); // only “unknown” chosen – orders always have a country
		}
		$hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		if ( $hpos || 1 === count( $cc ) ) {
			return wc_get_orders( $args + array( 'billing_country' => 1 === count( $cc ) ? $cc[0] : $cc ) );
		}
		// Keep pagination in SQL. Only modify this call, never nested order lookups.
		$filter = static function ( $query, $vars ) use ( $cc ) {
			if ( ! empty( $vars['si_app_countries'] ) ) {
				$query['meta_query'] = array(
					'relation' => 'AND',
					$query['meta_query'] ?? array(),
					array( 'key' => '_billing_country', 'compare' => 'IN', 'value' => $cc ),
				);
			}
			return $query;
		};
		$hook = 'woocommerce_order_data_store_cpt_get_orders_query';
		add_filter( $hook, $filter, 10, 2 );
		try {
			return wc_get_orders( array( 'si_app_countries' => true ) + $args );
		} finally {
			remove_filter( $hook, $filter, 10 );
		}
	}

	/** Countries for the picker: the ones with visits in the last 90 days, plus the chosen ones. */
	public static function countries() {
		global $wpdb;
		$t    = SI_Install::tables();
		$rows = get_transient( 'si_countries_90' );
		if ( ! is_array( $rows ) ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT country, COUNT(DISTINCT visitor_id) n FROM {$t['sessions']} WHERE started_at >= %s GROUP BY country ORDER BY n DESC LIMIT 120", gmdate( 'Y-m-d H:i:s', time() - 90 * DAY_IN_SECONDS ) ) );
			if ( is_array( $rows ) && ! $wpdb->last_error ) {
				set_transient( 'si_countries_90', $rows, 15 * MINUTE_IN_SECONDS );
			}
		}
		$out  = array();
		$sel  = self::cc();
		foreach ( $rows as $r ) {
			$code         = '' === $r->country ? '--' : $r->country;
			$out[ $code ] = (int) $r->n;
		}
		foreach ( $sel as $c ) {
			$out[ $c ] = $out[ $c ] ?? 0;
		}
		$list = array();
		foreach ( $out as $code => $n ) {
			$list[] = array(
				'code' => $code,
				'name' => '--' === $code ? __( 'Unknown', 'store-insights' ) : SI_Geo::country_name( $code ),
				'flag' => '--' === $code ? '❔' : html_entity_decode( SI_Geo::flag( $code ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				'n'    => $n,
				'on'   => in_array( $code, $sel, true ),
			);
		}
		return $list;
	}

	public static function cc_info() {
		$sel = self::cc();
		return array(
			'codes' => $sel,
			'flags' => implode( '', array_map( function ( $c ) {
				return '--' === $c ? '❔' : html_entity_decode( SI_Geo::flag( $c ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			}, array_slice( $sel, 0, 3 ) ) ),
			'label' => $sel ? implode( ', ', array_map( function ( $c ) {
				return '--' === $c ? __( 'Unknown', 'store-insights' ) : SI_Geo::country_name( $c );
			}, $sel ) ) : __( 'All countries', 'store-insights' ),
		);
	}

	/* ---------- REST data ---------- */

	public static function rest() {
		// Request totals for authenticated app diagnostics, without database writes.
		add_filter( 'rest_post_dispatch', static function ( $response, $server, $request ) {
			if ( preg_match( '#^/izot-insights/v1/app(?:/|$)#', $request->get_route() ) && current_user_can( 'manage_woocommerce' ) ) {
				$ms = ( microtime( true ) - ( $_SERVER['REQUEST_TIME_FLOAT'] ?? microtime( true ) ) ) * 1000;
				$response->header( 'Server-Timing', sprintf( 'php;dur=%.1F, sql;desc="%d queries", ram;desc="%d KiB peak"', $ms, get_num_queries(), memory_get_peak_usage( true ) / 1024 ), false );
			}
			return $response;
		}, 10, 3 );
		SI_App_API::routes();
		register_rest_route( 'izot-insights/v1', '/app/chart-settings', array(
			'methods' => 'POST',
			'permission_callback' => static function () { return current_user_can( 'manage_woocommerce' ); },
			'callback' => array( 'SI_Graphs', 'save_preferences' ),
		) );
		register_rest_route( 'izot-insights/v1', '/app/charts', array(
			'methods' => 'GET',
			'permission_callback' => static function () { return current_user_can( 'manage_woocommerce' ); },
			'callback' => static function ( $req ) {
				return rest_ensure_response( self::performance( $req->get_param( 'period' ), $req->get_param( 'group' ) ) );
			},
			'args' => array(
				'period' => array( 'default' => 'today', 'enum' => self::PERIODS ),
				'group' => array( 'default' => 'main', 'enum' => array( 'main', 'audience', 'seo', 'funnel' ) ),
			),
		) );
		register_rest_route( 'izot-insights/v1', '/app', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'data' ),
			'permission_callback' => function () {
				return current_user_can( 'manage_woocommerce' );
			},
			'args'                => array( 'period' => array( 'default' => 'today', 'enum' => self::PERIODS ) ),
		) );
	}

	private static function money( $v ) {
		return html_entity_decode( wp_strip_all_tags( wc_price( $v ) ), ENT_QUOTES, 'UTF-8' );
	}

	private static function ago( $ts ) {
		return human_time_diff( (int) $ts );
	}


	const PERIODS = array( 'today', '24h', '7', '30', '90', '365', 'month', 'year' );

	// Fixed bounds and stable IDs allow streaming even with multiple billing countries.
	private static function order_stream( $from, $to, $paid ) {
		$countries = self::cc() ?: array( '' );
		foreach ( $countries as $country ) {
			if ( '--' === $country ) {
				continue;
			}
			$args = array( 'type' => 'shop_order', 'status' => $paid, 'date_created' => $from . '...' . $to,
				'limit' => 80, 'page' => 1, 'orderby' => 'ID', 'order' => 'ASC' );
			if ( $country ) {
				$args['billing_country'] = $country;
			}
			$last = null;
			do {
				$batch = wc_get_orders( $args );
				if ( $batch ) {
					$first = $batch[0]->get_id();
					if ( $first === $last ) {
						throw new RuntimeException( 'WooCommerce returned the same page of orders twice.' );
					}
					$last = $first;
				}
				yield from $batch;
				$args['page']++;
			} while ( count( $batch ) === $args['limit'] );
		}
	}

	private static function performance( $period, $group = 'main' ) {
		global $wpdb;
		$t = SI_Install::tables();
		if ( ! in_array( $period, self::PERIODS, true ) ) {
			$period = 'today';
		}
		$now    = time();
		$tz     = wp_timezone();
		$today  = new DateTimeImmutable( 'today', $tz );
		$nowdt  = new DateTimeImmutable( 'now', $tz );
		// Period start, previous comparable period, chart step (hour / day / month) and title.
		switch ( $period ) {
			case 'year':
				$start = $today->setDate( (int) $today->format( 'Y' ), 1, 1 );
				$pstart = $start->modify( '-1 year' );
				$unit  = 'month';
				$n     = (int) $nowdt->format( 'n' );
				/* translators: %s: year */
				$title = sprintf( __( 'This year %s', 'store-insights' ), $nowdt->format( 'Y' ) );
				break;
			case 'month':
				$start = $today->setDate( (int) $today->format( 'Y' ), (int) $today->format( 'n' ), 1 );
				$pstart = $start->modify( '-1 month' );
				$unit  = 'day';
				$n     = (int) $nowdt->format( 'j' );
				$title = wp_date( 'F Y', $now );
				break;
			case '7':
			case '90':
			case '365':
			case '30':
				$days  = (int) $period;
				$start = $today->modify( '-' . ( $days - 1 ) . ' days' );
				$pstart = $start->modify( '-' . $days . ' days' );
				$unit  = 'day';
				$n     = $days;
				/* translators: %d: number of days */
				$title = sprintf( __( 'Last %d days', 'store-insights' ), $days );
				break;
			case '24h':
				$start = $nowdt->setTime( (int) $nowdt->format( 'G' ), 0 )->sub( new DateInterval( 'PT23H' ) );
				$pstart = $start->sub( new DateInterval( 'PT24H' ) );
				$unit = 'hour';
				$n = 24;
				$title = __( '24 hours', 'store-insights' );
				break;
			default:
				$period = 'today';
				$start = $today;
				$pstart = $today->modify( '-1 day' );
				$unit  = 'hour';
				$n = 1 + (int) floor( ( $now - $today->getTimestamp() ) / HOUR_IN_SECONDS );
				$title = __( 'Today', 'store-insights' );
		}
		$from = $start->getTimestamp();
		$prev = array( $pstart->getTimestamp(), min( $from, $pstart->getTimestamp() + ( $now - $from ) ) ); // the same length, up to the same moment
		$g    = function ( $ts ) {
			return gmdate( 'Y-m-d H:i:s', $ts );
		};
		$paid = array( 'processing', 'completed', 'on-hold' );

		$key = 'si_graph_' . md5( wp_json_encode( array( SI_VERSION, get_option( SI_Cache::GEN, 1 ), $period, $group, $from, $n, self::cc(), get_current_user_id(), get_user_locale(), get_woocommerce_currency(), $tz->getName() ) ) );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		if ( 'main' !== $group ) {
			$result = SI_Graphs::extra( $group, $start, $today );
			if ( ! $wpdb->last_error ) {
				set_transient( $key, $result, 5 * MINUTE_IN_SECONDS );
			}
			return $result;
		}

		// 1. Sales and orders (real WooCommerce orders; HPOS-compatible).
		// Total = what customers paid (with shipping and VAT) minus refunds;
		// Gross = products before discounts; Net = products after discounts and refunds, without VAT and shipping.
		$money3 = function ( WC_Order $o ) {
			$refunded = (float) $o->get_total_refunded();
			$subtotal = (float) $o->get_subtotal();
			$ref_net  = $refunded > 0 ? max( 0, $refunded - (float) $o->get_total_tax_refunded() - (float) $o->get_total_shipping_refunded() ) : 0;
			return array(
				'total' => max( 0, (float) $o->get_total() - $refunded ),
				'gross' => $subtotal,
				'net'   => max( 0, $subtotal - (float) $o->get_discount_total() - $ref_net ),
			);
		};
		$order_count = 0;
		$old_count = 0;
		$sum    = array( 'total' => 0.0, 'gross' => 0.0, 'net' => 0.0 );
		$osum   = $sum;
		$series = array( 'total' => array_fill( 0, $n, 0.0 ), 'gross' => array_fill( 0, $n, 0.0 ), 'net' => array_fill( 0, $n, 0.0 ) );
		$items  = 0;
		$day0   = $start->format( 'Y-m-d' );
		$ocount = array_fill( 0, $n, 0 );
		foreach ( self::order_stream( $from, $now, $paid ) as $o ) {
			$order_count++;
			$m      = $money3( $o );
			$items += (int) $o->get_item_count();
			$d      = $o->get_date_created() ? ( clone $o->get_date_created() )->setTimezone( $tz ) : null;
			if ( 'hour' === $unit ) {
				$i = $d ? (int) floor( ( $d->getTimestamp() - $from ) / HOUR_IN_SECONDS ) : -1;
			} elseif ( 'month' === $unit ) {
				$i = $d ? (int) $d->format( 'n' ) - 1 : -1;
			} else {
				$i = $d ? (int) ( new DateTime( $day0, $tz ) )->diff( new DateTime( $d->format( 'Y-m-d' ), $tz ) )->days : -1;
			}
			if ( $i >= 0 && $i < $n ) {
				$ocount[ $i ]++;
			}
			foreach ( $m as $k => $v ) {
				$sum[ $k ] += $v;
				if ( $i >= 0 && $i < $n ) {
					$series[ $k ][ $i ] += $v;
				}
			}
		}
		foreach ( self::order_stream( $prev[0], min( $from - 1, $prev[1] ), $paid ) as $o ) {
			$old_count++;
			foreach ( $money3( $o ) as $k => $v ) {
				$osum[ $k ] += $v;
			}
		}
		$labels = array();
		$tips   = array();
		for ( $i = 0; $i < $n; $i++ ) {
			$pt = 'month' === $unit ? $start->modify( "+$i month" ) : ( 'day' === $unit ? $start->modify( "+$i day" ) : $start->add( new DateInterval( "PT{$i}H" ) ) );
			$ts = $pt->getTimestamp();
			$labels[] = 'month' === $unit ? wp_date( 'M', $ts ) : ( 'day' === $unit ? ( 'month' === $period ? wp_date( 'j', $ts ) : wp_date( 'j M', $ts ) ) : wp_date( 'H:00', $ts ) );
			$tips[]   = 'month' === $unit ? wp_date( 'F Y', $ts ) : ( 'day' === $unit ? wp_date( 'D, j M', $ts ) : wp_date( 'H:00', $ts ) . '–' . wp_date( 'H:59', $ts ) );
		}
		// Traffic per point (visitors, page views) – grouped in the site’s time zone, like the sales.
		// UTC bucket boundaries follow the store timezone, even across a DST change.
		$bounds = array();
		for ( $i = 1; $i < $n; $i++ ) {
			$pt = 'hour' === $unit ? $start->add( new DateInterval( "PT{$i}H" ) ) : $start->modify( "+$i $unit" );
			$bounds[] = $pt->getTimestamp();
		}
		$bucket = static function ( $column ) use ( $bounds ) {
			if ( ! $bounds ) {
				return '0';
			}
			return "INTERVAL(TIMESTAMPDIFF(SECOND, '1970-01-01', {$column})," . implode( ',', $bounds ) . ')';
		};
		$session_bucket = $bucket( 'started_at' );
		$view_bucket = $bucket( 'p.created_at' );
		$tv = array_fill( 0, $n, 0 );
		$tp = array_fill( 0, $n, 0 );
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT {$session_bucket} k, COUNT(DISTINCT visitor_id) v FROM {$t['sessions']} WHERE started_at >= %s" . self::cc_sql() . ' GROUP BY k', $g( $from ) ) ) as $r ) {
			if ( (int) $r->k >= 0 && (int) $r->k < $n ) {
				$tv[ (int) $r->k ] = (int) $r->v;
			}
		}
		$join = self::cc() ? " JOIN {$t['sessions']} s ON s.session_id = p.session_id" : '';
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT {$view_bucket} k, COUNT(*) v FROM {$t['pageviews']} p{$join} WHERE p.created_at >= %s" . self::cc_sql( 's.country' ) . ' GROUP BY k', $g( $from ) ) ) as $r ) { // phpcs:ignore
			if ( (int) $r->k >= 0 && (int) $r->k < $n ) {
				$tp[ (int) $r->k ] = (int) $r->v;
			}
		}
		$vis     = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(DISTINCT visitor_id) v, COUNT(*) n, SUM(medium = 'ai') ai FROM {$t['sessions']} WHERE started_at >= %s" . self::cc_sql(), $g( $from ) ) );
		$visitors_n = (int) $vis->v;
		$deltaf     = function ( $cur, $old ) {
			return $old > 0 ? round( ( $cur - $old ) / $old * 100 ) : null;
		};
		$result = array(
			'from' => $from, 'prev' => $prev, 'vis' => $vis, 'period' => $period,
			'sales'     => array(
				'title'     => $title,
				'revenue'   => self::money( $sum['total'] ),
				'revenue_d' => $deltaf( $sum['total'], $osum['total'] ),
				'metrics'   => array(
					'total' => array( 'value' => self::money( $sum['total'] ), 'd' => $deltaf( $sum['total'], $osum['total'] ) ),
					'gross' => array( 'value' => self::money( $sum['gross'] ), 'd' => $deltaf( $sum['gross'], $osum['gross'] ) ),
					'net'   => array( 'value' => self::money( $sum['net'] ), 'd' => $deltaf( $sum['net'], $osum['net'] ) ),
				),
				'orders'    => $order_count,
				'orders_d'  => $deltaf( $order_count, $old_count ),
				'avg'       => self::money( $order_count ? $sum['total'] / $order_count : 0 ),
				'items'     => $items,
				'visitors'  => $visitors_n,
				// More orders than counted visitors (e.g. many customers declined cookies) – a percentage would mislead.
				'conversion'=> $visitors_n && $order_count <= $visitors_n ? round( $order_count / $visitors_n * 100, 1 ) : null,
				'chart'     => array(
					'labels' => $labels,
					'tips'   => $tips,
					'series' => array_map( function ( $v ) {
						return array_map( function ( $x ) {
							return round( $x, 2 );
						}, $v );
					}, $series ),
					'currency' => get_woocommerce_currency(),
				),
			),
			'traffic'   => array(
				'visitors' => $tv,
				'views'    => $tp,
				'orders'   => $ocount,
				'revenue'  => array_map( function ( $x ) {
					return round( $x, 2 );
				}, $series['total'] ),
				'totals'   => array( 'visitors' => $visitors_n, 'views' => array_sum( $tp ), 'orders' => $order_count, 'revenue' => self::money( $sum['total'] ) ),
			),
		);
		if ( $vis && ! $wpdb->last_error ) {
			set_transient( $key, $result, MINUTE_IN_SECONDS );
		}
		return $result;
	}

	/** Aggregate the extra card periods together, using the shop's calendar. */
	private static function widget_totals( $requested, $report, $now ) {
		global $wpdb;
		$keys = array_intersect( array( 'today', '7', '30', 'month', 'year' ), explode( ',', (string) $requested ) );
		$out = array();
		$today = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( wp_timezone() )->setTime( 0, 0 );
		$dates = array(
			'today' => $today, '7' => $today->modify( '-6 days' ), '30' => $today->modify( '-29 days' ),
			'month' => $today->modify( 'first day of this month' ),
			'year' => $today->setDate( (int) $today->format( 'Y' ), 1, 1 ),
		);
		$starts = array();
		foreach ( $keys as $key ) {
			if ( $key === $report['period'] ) {
				$out[ $key ] = array_intersect_key( $report['sales'], array_flip( array( 'orders', 'revenue', 'avg' ) ) );
			} else {
				$starts[ $key ] = gmdate( 'Y-m-d H:i:s', $dates[ $key ]->getTimestamp() );
			}
		}
		if ( ! $starts ) {
			return $out;
		}
		$cc = self::cc();
		$cache = 'si_widgets_' . md5( wp_json_encode( array( SI_VERSION, get_option( SI_Cache::GEN, 1 ), $starts, $cc, get_current_user_id(), get_user_locale(), get_woocommerce_currency() ) ) );
		$cached = get_transient( $cache );
		if ( is_array( $cached ) ) {
			return $out + $cached;
		}
		$hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		if ( $hpos ) {
			$table = $wpdb->prefix . 'wc_orders';
			$date = 'o.date_created_gmt';
			$base = "FROM $table o LEFT JOIN $table r ON r.parent_order_id=o.id AND r.type='shop_order_refund' AND r.status <> 'trash'";
			$amount = 'o.total_amount - COALESCE(SUM(ABS(r.total_amount)),0)';
			$where = "o.type='shop_order' AND o.status";
			$group = 'o.id, o.total_amount';
			$country = "EXISTS (SELECT 1 FROM {$wpdb->prefix}wc_order_addresses a WHERE a.order_id=o.id AND a.address_type='billing' AND a.country";
		} else {
			$date = 'o.post_date_gmt';
			$base = "FROM {$wpdb->posts} o
				LEFT JOIN {$wpdb->postmeta} t ON t.post_id=o.ID AND t.meta_key='_order_total'
				LEFT JOIN {$wpdb->posts} r ON r.post_parent=o.ID AND r.post_type='shop_order_refund' AND r.post_status <> 'trash'
				LEFT JOIN {$wpdb->postmeta} f ON f.post_id=r.ID AND f.meta_key='_refund_amount'";
			$amount = 'COALESCE(t.meta_value,0) - COALESCE(SUM(ABS(f.meta_value)),0)';
			$where = "o.post_type='shop_order' AND o.post_status";
			$group = 'o.ID, t.meta_value';
			$country = "EXISTS (SELECT 1 FROM {$wpdb->postmeta} a WHERE a.post_id=o.ID AND a.meta_key='_billing_country' AND a.meta_value";
		}
		$fields = array();
		$args = array();
		foreach ( $starts as $key => $start ) {
			$fields[] = "COUNT(CASE WHEN created >= %s THEN 1 END) AS n_$key, SUM(CASE WHEN created >= %s THEN amount ELSE 0 END) AS v_$key";
			array_push( $args, $start, $start );
		}
		array_push( $args, min( $starts ), gmdate( 'Y-m-d H:i:s', $now ) );
		$filter = '';
		if ( $cc ) {
			$codes = array_diff( $cc, array( '--' ) );
			$filter = $codes ? " AND $country IN (" . implode( ',', array_fill( 0, count( $codes ), '%s' ) ) . '))' : ' AND 1=0';
			$args = array_merge( $args, $codes );
		}
		$sql = 'SELECT ' . implode( ', ', $fields ) . " FROM (
			SELECT $date AS created, GREATEST(0, $amount) AS amount $base
			WHERE $where IN ('wc-processing','wc-completed','wc-on-hold') AND $date BETWEEN %s AND %s $filter
			GROUP BY $group, $date ) AS widget_orders";
		$row = $wpdb->get_row( $wpdb->prepare( $sql, $args ), ARRAY_A );
		if ( ! $row ) {
			return $out;
		}
		$extra = array();
		foreach ( $starts as $key => $start ) {
			$n = (int) $row[ 'n_' . $key ];
			$total = (float) $row[ 'v_' . $key ];
			$extra[ $key ] = array( 'orders' => $n, 'revenue' => self::money( $total ), 'avg' => self::money( $n ? $total / $n : 0 ) );
		}
		set_transient( $cache, $extra, MINUTE_IN_SECONDS );
		return $out + $extra;
	}

	public static function data( WP_REST_Request $req ) {
		global $wpdb;
		$t      = SI_Install::tables();
		$period = (string) $req->get_param( 'period' );
		$compact = '1' === (string) $req->get_param( 'compact' );
		$cart_limit = $compact ? 5 : 15;
		$report = self::performance( $period );
		$period = $report['period'];
		$from = $report['from'];
		$prev = $report['prev'];
		$vis = $report['vis'];
		$now = time();
		$paid = array( 'processing', 'completed', 'on-hold' );
		$g = static function ( $ts ) { return gmdate( 'Y-m-d H:i:s', $ts ); };
		$latest = array();
		foreach ( self::orders( array( 'type' => 'shop_order', 'status' => array_merge( $paid, array( 'pending', 'failed', 'cancelled', 'refunded' ) ), 'limit' => $compact ? 5 : 12, 'orderby' => 'date', 'order' => 'DESC' ) ) as $o ) {
			$latest[] = array(
				'id'     => $o->get_id(),
				'number' => $o->get_order_number(),
				'name'   => trim( $o->get_billing_first_name() . ' ' . $o->get_billing_last_name() ),
				'total'  => self::money( $o->get_total() ),
				'status' => $o->get_status(),
				'label'  => wc_get_order_status_name( $o->get_status() ),
				'ago'    => $o->get_date_created() ? self::ago( $o->get_date_created()->getTimestamp() ) : '',
				'items'  => (int) $o->get_item_count(),
				'pay'    => $o->get_payment_method_title(),
				'url'    => $o->get_edit_order_url(),
			);
		}

		// 2. Abandoned carts.
		$ab_row = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) n, COALESCE(SUM(cart_total),0) v FROM {$t['carts']} WHERE status IN ('abandoned','lost') AND abandoned_at >= %s" . self::cc_sql(), $g( $from ) ) );
		$re_row = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) n, COALESCE(SUM(order_total),0) v FROM {$t['carts']} WHERE status = 'recovered' AND updated_at >= %s" . self::cc_sql(), $g( $from ) ) );
		$carts  = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT id, items, first_name, email, phone, cart_total, abandoned_at, emails_sent, country, visitor_id FROM {$t['carts']} WHERE status = 'abandoned' AND abandoned_at >= %s" . self::cc_sql() . " ORDER BY (email <> '') DESC, abandoned_at DESC LIMIT %d", $g( max( $from, $now - 7 * DAY_IN_SECONDS ) ), $cart_limit ) ) as $c ) {
			$its     = json_decode( (string) $c->items, true );
			$names   = is_array( $its ) ? array_slice( wp_list_pluck( $its, 'name' ), 0, 2 ) : array();
			$carts[] = array(
				'id'      => (int) $c->id,
				'name'    => $c->first_name,
				'email'   => $c->email,
				'phone'   => $c->phone ?? '',
				'value'   => self::money( $c->cart_total ),
				'items'   => implode( ', ', array_filter( $names ) ) . ( is_array( $its ) && count( $its ) > 2 ? ' +' . ( count( $its ) - 2 ) : '' ),
				'ago'     => self::ago( strtotime( $c->abandoned_at . ' UTC' ) ),
				'emails'  => (int) $c->emails_sent,
				'country' => $c->country,
				'url'     => admin_url( 'admin.php?page=store-insights&tab=visitor&vid=' . rawurlencode( $c->visitor_id ) ),
			);
		}

		// 3. What runs out.
		$s     = SI_Settings::all();
		// Cache only the small preview, never product objects or the editable stock screen.
		$stock_limit = $compact ? 6 : 15;
		$stock_key = 'si_stock_preview_' . md5( wp_json_encode( array( SI_VERSION, get_option( SI_Cache::GEN, 1 ), $stock_limit, get_current_user_id(), get_user_locale(), $s['stock_days'], $s['stock_lead'], $s['stock_cover'], SI_Sales::excluded(), SI_Sales::statuses() ) ) );
		$stock = get_transient( $stock_key );
		if ( ! is_array( $stock ) ) {
			$stock = array();
			foreach ( SI_Sales::forecast( (int) $s['stock_days'], (int) $s['stock_lead'], (int) $s['stock_cover'] ) as $f ) {
				if ( 'ok' === $f['status'] ) {
					continue;
				}
				$p       = $f['product'];
				$stock[] = array( 'id' => $p->get_parent_id() ? $p->get_parent_id() : $p->get_id(), 'name' => wp_strip_all_tags( $p->get_name() ), 'stock' => (float) $f['stock'], 'days' => $f['stock'] > 0 ? (int) floor( $f['days'] ) : 0, 'status' => $f['status'], 'reorder' => (int) $f['reorder'], 'url' => get_edit_post_link( $p->get_parent_id() ? $p->get_parent_id() : $p->get_id(), 'raw' ) );
				if ( count( $stock ) >= $stock_limit ) {
					break;
				}
			}
			if ( ! $wpdb->last_error ) {
				set_transient( $stock_key, $stock, 2 * MINUTE_IN_SECONDS );
			}
		}

		// 4. Visitors and sources.
		$vis_old = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT visitor_id) FROM {$t['sessions']} WHERE started_at >= %s AND started_at < %s" . self::cc_sql(), $g( $prev[0] ), $g( $prev[1] ) ) );
		$online  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT visitor_id) FROM {$t['sessions']} WHERE last_activity >= %s" . self::cc_sql(), $g( $now - 5 * MINUTE_IN_SECONDS ) ) );
		$sources = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT source, medium, COUNT(*) n FROM {$t['sessions']} WHERE started_at >= %s" . self::cc_sql() . " GROUP BY source, medium ORDER BY n DESC LIMIT 6", $g( $from ) ) ) as $r ) {
			$sources[] = array( 'name' => 'ai' === $r->medium ? SI_AI::assistant_name( $r->source ) : ( '(direct)' === $r->source ? __( 'Direct', 'store-insights' ) : $r->source ), 'n' => (int) $r->n );
		}

		$delta = function ( $cur, $old ) {
			return $old > 0 ? round( ( $cur - $old ) / $old * 100 ) : null;
		};
		return rest_ensure_response( array(
			'generated' => wp_date( 'H:i' ),
			'widgets'   => self::widget_totals( $req->get_param( 'widgets' ), $report, $now ),
			'period'    => $period,
			'cc'        => self::cc_info(),
			'sales' => $report['sales'] + array( 'latest' => $latest ),
			'traffic' => $report['traffic'],
			'carts'     => array( 'count' => (int) $ab_row->n, 'value' => self::money( $ab_row->v ), 'recovered' => (int) $re_row->n, 'recovered_value' => self::money( $re_row->v ), 'list' => $carts ),
			'stock'     => $stock,
			'visitors'  => array( 'visitors' => (int) $vis->v, 'visitors_d' => $delta( (int) $vis->v, $vis_old ), 'visits' => (int) $vis->n, 'ai' => (int) $vis->ai, 'online' => $online, 'sources' => $sources ),
		) );
	}
}
