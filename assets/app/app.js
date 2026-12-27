/* IZOT Insights – mobile app (PWA): screens with a bottom menu; everything opens inside the app. */
(function () {
	'use strict';
	var C = window.IZOT_APP || {}, T = C.i18n || {};
	var root = document.getElementById('app');
	var period = store('period') || 'today';
	var graphState = {}, lastHome = 0, homeSignature;
	var installEvt = window.__izotInstall || null, liveTimer = null, resumeLive = null, seq = 0;
	function standalone() { return (window.matchMedia && matchMedia('(display-mode: standalone)').matches) || window.navigator.standalone === true || !!window.__izotInstalled; }
	var ccKey = 'cc_' + C.scope + '_' + C.user;
	var ccInfo = (function () { try { return JSON.parse(store(ccKey) || 'null'); } catch (e) { return null; } })();
	var FILTERED = ['home', 'live', 'orders', 'carts', 'productTraffic'];

	/* ---------- helpers ---------- */
	function store(k, v) {
		try {
			if (v === undefined) return localStorage.getItem('izot_app_' + k);
			localStorage.setItem('izot_app_' + k, v);
		} catch (e) { return null; }
	}
	// Saved copies carry the plugin version: after an update the old ones (with other fields) are never read.
	var CP = 'izot_c_' + (C.ver || '0') + '_' + C.scope + '_' + C.user + '_';
	try {
		Object.keys(localStorage).forEach(function (k) { if (k.indexOf('izot_c_') === 0 && k.indexOf(CP) !== 0) localStorage.removeItem(k); });
	} catch (e) {}
	function cache(key, val) {
		try {
			if (val === undefined) return JSON.parse(localStorage.getItem(CP + key) || 'null');
			if (val === null) { localStorage.removeItem(CP + key); return null; }
			localStorage.setItem(CP + key, JSON.stringify({ at: Date.now(), d: val }));
		} catch (e) { return null; }
	}
	function resetAll() {
		try { Object.keys(localStorage).forEach(function (k) { if (k.indexOf('izot_') === 0) localStorage.removeItem(k); }); } catch (e) {}
		location.reload();
	}
	function crashed(err) {
		root.innerHTML = '<div class="err"><p>' + esc(T.error) + '</p><p class="muted small">' + esc(err && err.message ? err.message : String(err || '')) + '</p><button data-act="reset">' + esc(T.reset || T.retry) + '</button></div>';
	}
	function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
	function num(n) { return Number(n || 0).toLocaleString(C.locale || 'bg-BG'); }
	function ago(x) { return x ? (T.agoFmt || '%s').replace('%s', x) : ''; }
	function delta(d) {
		if (d === null || d === undefined) return '';
		return '<span class="d ' + (d >= 0 ? 'up' : 'down') + '" title="' + esc(T.vsPrev) + '">' + (d >= 0 ? '▲' : '▼') + ' ' + Math.abs(d) + '%</span>';
	}
	function url(path, params) {
		var u = C.api + (path || '');
		var q = Object.keys(params || {}).map(function (k) { return encodeURIComponent(k) + '=' + encodeURIComponent(params[k]); }).join('&');
		return q ? u + (u.indexOf('?') > -1 ? '&' : '?') + q : u;
	}
	/** One automatic reload per 30 s for an expired login/nonce – never an endless reload loop. */
	function reloadOnce() {
		try {
			var last = +sessionStorage.getItem('izot_app_reload') || 0;
			if (Date.now() - last < 30000) return false;
			sessionStorage.setItem('izot_app_reload', String(Date.now()));
		} catch (e) { return false; }
		location.reload();
		return true;
	}
	function apiError(msg, extra) { var e = new Error(msg); e.api = true; Object.keys(extra || {}).forEach(function (k) { e[k] = extra[k]; }); return e; }
	var pending = new Map();
	function api(path, params, body) {
		if (body) {
			return request(path, params, body).then(function (data) {
				pending.clear(); // Reads started before this mutation are no longer reusable.
				return data;
			});
		}
		var key = url(path, params);
		if (pending.has(key)) return pending.get(key);
		var result = request(path, params).finally(function () {
			if (pending.get(key) === result) pending.delete(key);
		});
		pending.set(key, result);
		return result;
	}
	function request(path, params, body) {
		var controller = !body && window.AbortController ? new AbortController() : null;
		var timeout = controller && setTimeout(function () { controller.abort(); }, 60000);
		return fetch(url(path, params), {
			signal: controller ? controller.signal : undefined,
			method: body ? 'POST' : 'GET',
			credentials: 'same-origin',
			cache: 'no-store',
			headers: Object.assign({ 'X-WP-Nonce': C.nonce }, body ? { 'Content-Type': 'application/json' } : {}),
			body: body ? JSON.stringify(body) : undefined
		}).catch(function () {
			throw apiError(T.noNet || 'No connection to the shop.', { net: true });
		}).then(function (r) {
			var ct = (r.headers.get('content-type') || '').toLowerCase(), json = ct.indexOf('json') > -1;
			var cf = r.headers.get('cf-mitigated') ? ' (Cloudflare)' : '';
			if (r.status === 401 || (r.status === 403 && !body && json)) {
				if (reloadOnce()) throw new Error('auth');
				throw apiError(T.signedOut || 'You are not signed in on this device.', { auth: true });
			}
			if (!json) {
				throw apiError((T.badAnswer || 'The shop answered with code %s instead of data.').replace('%s', r.status) + cf, { code: r.status });
			}
			return r.json().then(function (j) { if (!r.ok) throw apiError(j && j.message || String(r.status), { code: r.status }); return j; });
		}).finally(function () { if (timeout) clearTimeout(timeout); });
	}
	function img(src) { return src ? '<img src="' + esc(src) + '" alt="" loading="lazy">' : '<span class="noimg"></span>'; }
	function stTag(status, label) { return '<span class="st st-' + esc(status) + '">' + esc(label) + '</span>'; }
	function stockTag(x) {
		var m = { out: ['st-failed', T.out], now: ['st-failed', T.now], soon: ['st-on-hold', T.soon], ok: ['st-completed', T.enough] };
		var t = m[x.status] || m.ok;
		return '<span class="st ' + t[0] + '">' + esc(t[1]) + '</span>';
	}

	/* ---------- layout ---------- */
	var ICON = {
		home: '<svg viewBox="0 0 24 24"><path d="M3 13h8V3H3zm0 8h8v-6H3zm10 0h8V11h-8zm0-18v6h8V3z"/></svg>',
		live: '<svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="3.2"/><path d="M12 5a7 7 0 1 1 0 14 7 7 0 0 1 0-14m0-2a9 9 0 1 0 0 18 9 9 0 0 0 0-18" opacity=".45"/></svg>',
		orders: '<svg viewBox="0 0 24 24"><path d="M19 3H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V5a2 2 0 0 0-2-2m-5 14H7v-2h7zm3-4H7v-2h10zm0-4H7V7h10z"/></svg>',
		carts: '<svg viewBox="0 0 24 24"><path d="M7 18a2 2 0 1 0 0 4 2 2 0 0 0 0-4M1 2v2h2l3.6 7.6-1.4 2.4A2 2 0 0 0 7 17h12v-2H7.4l1.1-2h7.5a2 2 0 0 0 1.7-1l3.6-6.5A1 1 0 0 0 20.4 4H5.2l-.9-2zm16 16a2 2 0 1 0 0 4 2 2 0 0 0 0-4"/></svg>',
		stock: '<svg viewBox="0 0 24 24"><path d="M20 2H4a2 2 0 0 0-2 2v3a2 2 0 0 0 1 1.7V20a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V8.7A2 2 0 0 0 22 7V4a2 2 0 0 0-2-2m-5 12H9v-2h6zm5-7H4V4h16z"/></svg>',
		back: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15.4 5.4 14 4l-8 8 8 8 1.4-1.4L8.8 12z"/></svg>',
		refresh: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M17.65 6.35A8 8 0 1 0 19.75 14h-2.08A6 6 0 1 1 12 6c1.66 0 3.14.69 4.22 1.78L13 11h7V4z"/></svg>',
		phone: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6.62 10.79a15.05 15.05 0 0 0 6.59 6.59l2.2-2.2a1 1 0 0 1 1.02-.24c1.12.37 2.33.57 3.57.57a1 1 0 0 1 1 1V20a1 1 0 0 1-1 1A17 17 0 0 1 3 4a1 1 0 0 1 1-1h3.5a1 1 0 0 1 1 1c0 1.25.2 2.45.57 3.57a1 1 0 0 1-.25 1.02z"/></svg>',
		mail: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 4H4a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V6a2 2 0 0 0-2-2m0 4-8 5-8-5V6l8 5 8-5z"/></svg>'
	};
	ICON.more = '<svg viewBox="0 0 24 24"><path d="M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20M7 13.5a1.5 1.5 0 1 1 0-3 1.5 1.5 0 0 1 0 3m5 0a1.5 1.5 0 1 1 0-3 1.5 1.5 0 0 1 0 3m5 0a1.5 1.5 0 1 1 0-3 1.5 1.5 0 0 1 0 3"/></svg>';
	ICON.chev = '<svg class="chev" viewBox="0 0 8 14" aria-hidden="true"><path d="M1.5 1.5 6.5 7l-5 5.5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>';
	ICON.bell = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 22a2 2 0 0 0 2-2h-4a2 2 0 0 0 2 2m6-6V11c0-3.07-1.64-5.64-4.5-6.32V4a1.5 1.5 0 0 0-3 0v.68C7.63 5.36 6 7.92 6 11v5l-2 2v1h16v-1z"/></svg>';
	ICON.globe = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20m6.9 6h-2.9a15.7 15.7 0 0 0-1.4-3.6A8 8 0 0 1 18.9 8M12 4c.8 1.2 1.5 2.5 1.9 4h-3.8c.4-1.4 1.1-2.8 1.9-4M4.3 14a8.2 8.2 0 0 1 0-4h3.4a16.5 16.5 0 0 0 0 4zm.8 2h2.9c.3 1.3.8 2.5 1.4 3.6A8 8 0 0 1 5.1 16M8 8H5.1a8 8 0 0 1 4.3-3.6C8.8 5.5 8.3 6.7 8 8m4 12c-.8-1.2-1.5-2.5-1.9-4h3.8c-.4 1.4-1.1 2.8-1.9 4m2.3-6H9.7a14.7 14.7 0 0 1 0-4h4.6a14.7 14.7 0 0 1 0 4m.3 5.6c.6-1.1 1.1-2.3 1.4-3.6h2.9a8 8 0 0 1-4.3 3.6m1.7-5.6a16.5 16.5 0 0 0 0-4h3.4a8.2 8.2 0 0 1 0 4z"/></svg>';
	var NAV = [['home', T.navHome], ['orders', T.navOrders], ['carts', T.navCarts], ['stock', T.navStock], ['more', T.navMore || 'More']];
	/**
	 * iOS-style frame: translucent navigation bar (back · inline title · actions), a large title that collapses into
	 * the bar on scroll, the content, and a translucent tab bar. Detail screens (opts.back) use the inline title only.
	 */
	function frame(section, title, body, opts) {
		opts = opts || {};
		var tab = NAV.filter(function (n) { return n[0] === section; })[0];
		var big = opts.back ? '' : (title || (tab ? tab[1] : ''));
		var isHome = section === 'home';
		var shop = isHome ? '<div class="store-mark"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 17v-4m6 4V6m6 11V9"/></svg><span>' + esc(C.shop) + '</span></div>' : '';
		var h = '<header class="top' + (isHome ? ' home-top' : '') + (opts.back ? ' has-back' : '') + '">';
		// Screens opened from “More” keep their large title and get “‹ More” like a pushed iOS screen.
		var sub = !opts.back && section !== 'more' && MORE_SECTIONS.indexOf(section) > -1;
		h += '<div class="top-l">' + shop + (opts.back ? '<button class="navback" data-act="back">' + ICON.back + '<span>' + esc(T.back) + '</span></button>' : sub ? '<a class="navback" href="#/more">' + ICON.back + '<span>' + esc(T.navMore || T.back) + '</span></a>' : '') + '</div>';
		h += '<div class="top-t" aria-hidden="' + (opts.back ? 'false' : 'true') + '">' + esc(opts.back ? title : big) + '</div>';
		var ccOn = ccInfo && ccInfo.codes && ccInfo.codes.length;
		var bell = section === 'home' && !opts.back ? '<button class="icon bell' + (store('pushOn') ? ' on' : '') + '" data-act="notify" aria-pressed="' + (store('pushOn') ? 'true' : 'false') + '" aria-label="' + esc(T.notif) + '" title="' + esc(T.notif) + '">' + ICON.bell + '</button>' : '';
		var ccBtn = !opts.back && FILTERED.indexOf(section) > -1 ? '<button class="icon ccbtn' + (ccOn ? ' on' : '') + '" data-act="cc" aria-label="' + esc(T.countries + ': ' + (ccOn ? ccInfo.label : T.allCountries)) + '" title="' + esc(ccOn ? ccInfo.label : T.allCountries) + '">' + (ccOn ? '<span class="ccflags">' + esc(ccInfo.flags) + '</span>' : ICON.globe) + '</button>' : '';
		h += '<div class="top-r">' + (opts.right || '') + bell + ccBtn + '<button class="icon refresh" data-act="refresh" aria-label="' + esc(T.refresh) + '">' + ICON.refresh + '</button></div></header>';
		var bar = '';
		if (ccOn && section === 'stock' && !opts.back) bar = '<p class="muted small">' + esc(T.stockAll) + '</p>';
		h += '<main class="screen' + (opts.back ? ' is-detail' : '') + '">';
		if (big) h += '<div class="lt"><div><h1 class="large-title">' + esc(big) + '</h1>' +
			(opts.generated ? '<span class="dash-stamp">' + esc(T.updated) + ' ' + esc(opts.generated) + '</span>' : '') + '</div>' +
			(opts.controls || '') + '</div>';
		h += bar + (opts.note ? '<p class="note' + (/^✓/.test(opts.note) ? ' is-ok' : '') + '" role="status">' + opts.note + '</p>' : '') + body + '</main>';
		h += '<nav class="tabs">' + NAV.map(function (n) {
			var on = n[0] === section || (n[0] === 'more' && MORE_SECTIONS.indexOf(section) > -1);
			return '<a href="#/' + n[0] + '" class="' + (on ? 'on' : '') + '"' + (on ? ' aria-current="page"' : '') + '>' + ICON[n[0]] + '<span>' + esc(n[1]) + '</span></a>';
		}).join('') + '</nav>';
		root.innerHTML = h;
		root.classList.toggle('is-scrolled', !!opts.back || window.scrollY > 24);
		root.classList.toggle('is-detail', !!opts.back);
	}
	var MORE_SECTIONS = ['more', 'live', 'report', 'security', 'productTraffic'];
	// The large title folds into the bar as soon as it scrolls under it (like UINavigationBar).
	window.addEventListener('scroll', function () {
		if (!root.classList.contains('is-detail')) root.classList.toggle('is-scrolled', window.scrollY > 24);
	}, { passive: true });
	function loading(section, title, back) { frame(section, title, '<div aria-busy="true"><div class="card sk' + (back ? '' : ' sk-hero') + '"></div><div class="card sk"></div><div class="card sk"></div></div>', { back: back }); }
	function failed(section, title, back, msg, auth) {
		var h = '<div class="err"><p>' + esc(msg || T.error) + '</p>';
		if (auth) {
			h += '<p class="muted small">' + esc(T.signInHint || '') + '</p><a class="btn" href="' + esc(C.login || '/wp-login.php') + '">' + esc(T.signIn || 'Sign in') + '</a> ';
		}
		h += '<button data-act="refresh">' + esc(T.retry) + '</button></div>';
		frame(section, title, h, { back: back });
	}
	function offlineNote(c) { return '⚠ ' + esc(T.offline) + ' ' + new Date(c.at).toLocaleTimeString(C.locale, { hour: '2-digit', minute: '2-digit' }); }

	/** Shows the cached copy straight away, then the fresh data; offline it keeps the copy with a note. */
	function load(key, path, params, drawFn, section, title, back, background) {
		var draw = function (d, note) { if (d && d.cc) { ccInfo = d.cc; store(ccKey, JSON.stringify(d.cc)); } drawFn(d, note); if (!background) restorePosition(); };
		var my = ++seq, c = cache(key);
		if (!background && c) {
			try { draw(c.d); restoreY = 0; } catch (e) { cache(key, null); c = null; }
		}
		if (!background && !c) loading(section, title, back);
		root.classList.add('busy');
		return api(path, params).then(function (d) {
			if (my !== seq) return;
			try { sessionStorage.removeItem('izot_app_reload'); } catch (x) {}
			try { if (background || !c || (section !== 'home' && section !== 'live') || JSON.stringify(c.d) !== JSON.stringify(d)) draw(d); cache(key, d); } catch (err) { crashed(err); }
		}).catch(function (e) {
			if (e.message === 'auth' || my !== seq) return;
			try { if (c && !e.auth) draw(c.d, offlineNote(c) + (e.api ? ' · ' + esc(e.message) : '')); else failed(section, title, back, e.api ? e.message : null, e.auth); } catch (err) { crashed(err); }
		}).then(function () { if (my === seq) { restoreY = 0; root.classList.remove('busy'); } });
	}

	/* ---------- list rows ---------- */
	function orderLi(o) {
		return '<li><a href="#/order/' + o.id + '"><div class="l1"><b>#' + esc(o.number) + ' ' + esc(o.name || T.guest) + '</b><b>' + esc(o.total) + '</b></div><div class="l2">' + stTag(o.status, o.label) + '<span>' + esc(ago(o.ago)) + ' · ' + num(o.items) + ' ' + esc(T.pcs) + (o.pay ? ' · ' + esc(o.pay) : '') + '</span></div></a></li>';
	}
	function contactBtns(x) {
		return (x.phone ? '<a class="btn call" href="tel:' + esc(String(x.phone).replace(/\s/g, '')) + '">' + ICON.phone + ' ' + esc(T.call) + '</a>' : '') + (x.email ? '<a class="btn" href="mailto:' + esc(x.email) + '">' + ICON.mail + ' ' + esc(T.write) + '</a>' : '');
	}
	function cartLi(x) {
		return '<li><a href="#/cart/' + x.id + '"><div class="l1"><b>' + (x.flag ? esc(x.flag) + ' ' : '') + esc(x.name || x.email || T.guest) + '</b><b>' + esc(x.value) + '</b></div><div class="l2"><span>' + esc(x.items) + '</span></div><div class="l2"><span>' + esc(ago(x.ago)) + (x.emails ? ' · ' + num(x.emails) + ' ' + esc(T.emailsSent) : '') + '</span></div></a>' + (x.phone || x.email ? '<div class="acts">' + contactBtns(x) + '</div>' : '') + '</li>';
	}
	function stockLi(x) {
		return '<li><a href="#/product/' + x.id + '" class="withimg">' + img(x.img) + '<div><div class="l1"><b>' + esc(x.name) + '</b>' + stockTag(x) + '</div><div class="l2"><span>' + num(x.stock) + ' ' + esc(T.pcs) + (x.status !== 'out' && x.days ? ' · ' + num(x.days) + ' ' + esc(T.daysLeft) : '') + (x.reorder ? ' · ' + esc(T.reorder) + ' ' + num(x.reorder) : '') + '</span></div></div></a></li>';
	}
	function openPeriod() {
		closeSheet();
		var wrap = document.createElement('div');
		wrap.className = 'sheet-wrap';
		var opts = [['today', T.today], ['24h', '24 h'], ['7', T.p7], ['30', T.p30], ['90', /^bg/i.test(C.locale) ? '90 дни' : '90 days'], ['365', /^bg/i.test(C.locale) ? '365 дни' : '365 days'], ['month', T.pMonth], ['year', T.pYear]];
		wrap.innerHTML = '<div class="sheet" role="dialog" aria-modal="true" aria-label="' + esc(T.period) + '"><div class="grab"></div><h2>' + esc(T.period) + '</h2><div class="periods">' + opts.map(function (o) {
			return '<button data-period="' + o[0] + '" class="' + (o[0] === period ? 'on' : '') + '">' + esc(o[1]) + (o[0] === period ? ' <span>✓</span>' : '') + '</button>';
		}).join('') + '</div></div>';
		document.body.appendChild(wrap); focusSheet();
		wrap.addEventListener('click', function (e) {
			var b = e.target.closest('[data-period]');
			if (e.target === wrap) closeSheet();
			if (b) { haptic(); period = b.dataset.period; store('period', period); closeSheet(); go(); }
		});
	}

	/* ---------- screens ---------- */
	/* Dashboard preferences are local to this shop and account. */
	function tr(bg, en) { return /^bg/i.test(C.locale) ? bg : en; }
	var prefKey = 'dashboard_' + C.scope + '_' + C.user;
	var metrics = {
		revenue: tr('Оборот','Revenue'), orders: tr('Поръчки','Orders'),
		avg: tr('Средна поръчка','Average order'), conversion: tr('Конверсия','Conversion'),
		visitors: tr('Посетители','Visitors'), items: tr('Артикули','Items'),
		views: tr('Прегледи','Page views'), online: tr('Онлайн сега','Online now')
	};
	var panels = { summary: tr('Показатели','Metrics'), graphs: tr('Графики','Charts'),
		latest: T.latest, carts: T.carts, stock: T.stock, visitors: T.visitors };
	var widgetPeriods = { today: tr('Днес','Today'), month: tr('Този месец','This month'), year: tr('Тази година','This year'),
		'7': tr('7 дни','7 days'), '30': tr('30 дни','30 days'), global: tr('Като графиката','Chart period') };
	var widgetTypes = { revenue: metrics.revenue, orders: metrics.orders, avg: metrics.avg };
	metrics.revenue2 = metrics.revenue;
	metrics.orders2 = metrics.orders;
	function defaultWidgets() {
		return { revenue: ['revenue','today'], orders: ['orders','today'], revenue2: ['revenue','year'], orders2: ['orders','year'] };
	}
	function widgetPeriodsNeeded() {
		if (!visible(prefs,'panels').includes('summary')) return '';
		var periods = new Set();
		visible(prefs,'metrics').forEach(function (id) {
			var w = prefs.widgets[id];
			if (w && w[1] !== 'global' && w[1] !== period) periods.add(w[1]);
		});
		return Array.from(periods).sort().join(',');
	}
	function widgetPicker(id, w) {
		function select(options, index, label) {
			return '<select data-widget="' + id + '" data-part="' + index + '" aria-label="' + label + '">' +
				Object.keys(options).map(function (k) {
					return '<option value="' + k + '"' + (w[index] === k ? ' selected' : '') + '>' + esc(options[k]) + '</option>';
				}).join('') + '</select>';
		}
		return '<span class="widget-pick">' + select(widgetTypes,0,tr('Показател','Metric')) + select(widgetPeriods,1,tr('Период','Period')) + '</span>';
	}
	function defaults() {
		return { widgets: defaultWidgets(), metrics: ['revenue','orders','revenue2','orders2','avg','conversion','visitors','items','views','online'], panels: Object.keys(panels),
			hidden: ['metrics.avg','metrics.conversion','metrics.visitors','metrics.items','metrics.views','metrics.online'], theme: 'auto' };
	}
	function preferences() {
		try {
			var p = JSON.parse(store(prefKey));
			if (!Array.isArray(p.hidden) || !['auto','light','dark'].includes(p.theme)) return defaults();
			if (!p.widgets) {
				p.widgets = defaultWidgets();
				p.metrics.splice(2, 0, 'revenue2', 'orders2');
			}
			Object.keys(defaultWidgets()).forEach(function (id) {
				var w = p.widgets[id];
				if (!Array.isArray(w) || !Object.keys(widgetTypes).includes(w[0]) || !Object.keys(widgetPeriods).includes(w[1])) throw Error();
			});
			['metrics','panels'].forEach(function (key) {
				if (JSON.stringify(p[key].slice().sort()) !== JSON.stringify(defaults()[key].sort())) throw Error();
			});
			return p;
		} catch (e) { return defaults(); }
	}
	var prefs = preferences();
	var systemTheme = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)');
	function applyTheme() {
		var dark = prefs.theme === 'dark' || (prefs.theme === 'auto' && systemTheme && systemTheme.matches);
		document.documentElement.classList.toggle('iz-dark', !!dark);
		document.documentElement.style.colorScheme = dark ? 'dark' : 'light';
	}
	if (systemTheme && systemTheme.addListener) systemTheme.addListener(applyTheme);
	applyTheme();
	function visible(p, group) {
		return p[group].filter(function (k) { return !p.hidden.includes(group + '.' + k); });
	}
	function dashboard(d, blocks) {
		var s = d.sales;
		var values = { revenue: s.revenue, orders: num(s.orders), avg: s.avg,
			conversion: s.conversion == null ? '—' : num(s.conversion) + '%', visitors: num(s.visitors),
			items: num(s.items), views: num(d.traffic.totals.views), online: num(d.visitors.online) };
		var changes = { revenue: s.revenue_d, orders: s.orders_d };
		blocks.summary = '<dl class="dash-grid">' + visible(prefs, 'metrics').map(function (k) {
			var w = prefs.widgets[k];
			if (w) {
				var same = w[1] === 'global' || w[1] === period;
				var source = same ? s : (d.widgets || {})[w[1]];
				var value = source ? (w[0] === 'orders' ? num(source.orders) : source[w[0]]) : '—';
				var label = w[1] === 'global' ? s.title : widgetPeriods[w[1]];
				return '<div class="kpi-' + w[0] + '"><dt>' + esc(widgetTypes[w[0]]) + '</dt><dd>' + esc(value) + '</dd><small>' + esc(label) +
					(same ? delta(changes[w[0]]) : '') + '</small></div>';
			}
			return '<div class="kpi-' + k + '"><dt>' + esc(metrics[k]) + '</dt><dd>' + esc(values[k]) + delta(changes[k]) + '</dd></div>';
		}).join('') + '</dl>';
		return visible(prefs, 'panels').map(function (k) { return blocks[k]; }).join('');
	}
	function customize() {
		var activeGroup = 'metrics', draft = JSON.parse(JSON.stringify(prefs)), box = document.createElement('dialog');
		box.className = 'dash-edit';
		box.setAttribute('aria-labelledby', 'dash-title');
		function group(key, labels, title) {
			return '<fieldset data-group="' + key + '"' + (activeGroup === key ? '' : ' hidden') + '><legend>' + title + '</legend><div role="alert"></div>' + draft[key].map(function (id, i) {
				var name = esc(labels[id]), token = key + '.' + id;
				var w = key === 'metrics' && draft.widgets[id];
				if (w) name = esc(widgetTypes[w[0]] + ' · ' + widgetPeriods[w[1]]);
				function move(step, text, arrow) {
					return '<button data-key="' + key + '" data-index="' + i + '" data-step="' + step +
						'" aria-label="' + name + ' ' + text + '"' + (draft[key][i + step] ? '' : ' disabled') + '>' + arrow + '</button>';
				}
				return '<div><label' + (w ? ' class="widget-check"' : '') + '><input aria-label="' + name + '" type="checkbox" value="' + token + '"' + (draft.hidden.includes(token) ? '' : ' checked') +
					'>' + (w ? '</label>' + widgetPicker(id,w) : name + '</label>') + move(-1,tr('нагоре','up'),'↑') + move(1,tr('надолу','down'),'↓') + '</div>';
			}).join('') + '</fieldset>';
		}
		function render() {
			var y = box.scrollTop;
			box.innerHTML = '<header><button data-cancel>' + tr('Отказ','Cancel') + '</button><strong id="dash-title">' +
				tr('Моето табло','My dashboard') + '</strong><button data-save>' + tr('Готово','Done') + '</button></header>' +
				'<label class="dash-theme">' + tr('Тема','Theme') + '<select><option value="auto">' + tr('Системна','System') +
				'</option><option value="light">' + tr('Светла','Light') + '</option><option value="dark">' + tr('Тъмна','Dark') +
				'</option></select></label>' +
				'<div class="dash-switch">' + ['metrics','panels'].map(function (k) {
					return '<button data-group-toggle="' + k + '" aria-pressed="' + (activeGroup === k) + '">' +
						(k === 'metrics' ? tr('Уиджети','Widgets') : tr('Секции','Sections')) + '</button>';
				}).join('') + '</div>' + group('metrics', metrics, tr('Уиджети','Widgets')) + group('panels', panels, tr('Секции','Sections')) +
				'<button data-reset>' + tr('Възстанови настройките','Restore defaults') + '</button>';
			box.querySelector('select').value = draft.theme;
			box.scrollTop = y;
		}
		box.onchange = function (e) {
			var el = e.target;
			if (el.dataset.widget) { draft.widgets[el.dataset.widget][+el.dataset.part] = el.value; return; }
			if (el.tagName === 'SELECT') { draft.theme = el.value; return; }
			var key = el.value.split('.')[0];
			if (!el.checked && visible(draft,key).length === 1) {
				el.checked = true;
				var message = el.closest('fieldset').querySelector('[role="alert"]');
				message.textContent = tr('Оставете поне една опция','Keep at least one option');
				return;
			}
			el.closest('fieldset').querySelector('[role="alert"]').textContent = '';
			draft.hidden = draft.hidden.filter(function (x) { return x !== el.value; });
			if (!el.checked) draft.hidden.push(el.value);
		};
		box.onclick = function (e) {
			var b = e.target.closest('button');
			if (!b) return;
			if (b.dataset.groupToggle) {
				activeGroup = b.dataset.groupToggle;
				render();
				box.querySelector('[data-group-toggle="' + activeGroup + '"]').focus({preventScroll:true});
				return;
			}
			if (b.hasAttribute('data-cancel')) return box.close();
			if (b.hasAttribute('data-reset')) { activeGroup = 'metrics'; draft = defaults(); render(); box.scrollTop = 0; return; }
			if (b.hasAttribute('data-save')) {
				prefs = draft;
				store(prefKey, JSON.stringify(prefs));
				applyTheme();
				box.close();
				go();
				if (store(prefKey) !== JSON.stringify(prefs)) toast(tr('Настройките важат само за тази сесия','Settings apply to this session only'), true);
				return;
			}
			var list = draft[b.dataset.key], from = +b.dataset.index, to = from + Number(b.dataset.step);
			list.splice(to, 0, list.splice(from, 1)[0]);
			render();
			var buttons = box.querySelectorAll('[data-key="' + b.dataset.key + '"][data-index="' + to + '"]');
			var next = buttons[b.dataset.step === '1' ? 1 : 0];
			(next.disabled ? buttons[b.dataset.step === '1' ? 0 : 1] : next).focus();
		};
		box.onclose = function () { box.remove(); };
		render();
		document.body.appendChild(box);
		box.showModal();
	}

	function home(background) {
		lastHome = Date.now();
		var requested = widgetPeriodsNeeded();
		load('home_' + period + '_' + requested, '', { period: period, compact: 1, widgets: requested }, function (d, note) {
			var signature = JSON.stringify(Object.assign({}, d, {generated: null, note: note}));
			var stamp = root.querySelector('.dash-stamp');
			if (background && stamp && signature === homeSignature) {
				stamp.textContent = T.updated + ' ' + d.generated;
				return;
			}
			homeSignature = signature;
			var s = d.sales, c = d.carts, v = d.visitors, h = '';
			if (!standalone() && !store('installHidden')) h += '<div class="installbar"><button class="install" data-act="install">⬇ ' + esc(T.install) + '</button><button class="install-x" data-act="hideinstall" aria-label="' + esc(T.hideInstall) + '" title="' + esc(T.hideInstall) + '">✕</button></div>';
			var blocks = {};
			blocks.graphs = '<section class="card"><div class="iz-graphs" id="iz-graphs"></div></section>';
			blocks.latest = '<section class="card"><h2>' + esc(T.latest) + ' <a class="more" href="#/orders">' + esc(T.all) + ' ›</a></h2>' + (s.latest.length ? '<ul class="list">' + s.latest.slice(0, 5).map(orderLi).join('') + '</ul>' : '<p class="empty">' + esc(T.noOrders) + '</p>') + '</section>';
			blocks.carts = '<section class="card"><h2>' + esc(T.carts) + ' <a class="more" href="#/carts">' + esc(T.all) + ' ›</a></h2><div class="row3"><div><b>' + num(c.count) + '</b><span>' + esc(T.carts) + '</span></div><div><b>' + esc(c.value) + '</b><span>' + esc(T.cartValue) + '</span></div><div><b>' + num(c.recovered) + '</b><span>' + esc(T.recovered) + ' · ' + esc(c.recovered_value) + '</span></div></div>';
			blocks.carts += c.list.length ? '<ul class="list carts">' + c.list.slice(0, 5).map(cartLi).join('') + '</ul>' : '<p class="empty">' + esc(T.noCarts) + '</p>';
			blocks.carts += '</section>';
			blocks.stock = '<section class="card"><h2>' + esc(T.stock) + ' <a class="more" href="#/stock">' + esc(T.all) + ' ›</a></h2>' + (d.stock.length ? '<ul class="list">' + d.stock.slice(0, 6).map(stockLi).join('') + '</ul>' : '<p class="empty">' + esc(T.noStock) + '</p>') + '</section>';
			var maxS = Math.max.apply(null, v.sources.map(function (x) { return x.n; }).concat([1]));
			blocks.visitors = '<section class="card"><h2>' + esc(T.visitors) + ' <a class="more" href="#/live">' + esc(T.navLive) + ' ›</a></h2><div class="row3"><div><b>' + num(v.visitors) + '</b> ' + delta(v.visitors_d) + '<span>' + esc(T.visitors) + '</span></div><div><b>' + num(v.visits) + '</b><span>' + esc(T.visits) + '</span></div><div><b>' + num(v.ai) + '</b><span>' + esc(T.fromAi) + '</span></div></div>';
			if (v.sources.length) blocks.visitors += '<h3>' + esc(T.sources) + '</h3><ul class="src">' + v.sources.map(function (x) { return '<li><span>' + esc(x.name) + '</span><i style="width:' + Math.round(x.n / maxS * 100) + '%"></i><b>' + num(x.n) + '</b></li>'; }).join('') + '</ul>';
			blocks.visitors += '</section>';
			h += dashboard(d, blocks) + '<footer class="foot"><a href="' + esc(C.admin) + '">' + esc(T.full) + ' →</a></footer>';
			var controls = '<div class="dash-tools"><button data-act="period" aria-haspopup="dialog">' + esc(s.title || periodLabel()) +
				'<svg viewBox="0 0 20 20" aria-hidden="true"><path d="m5 8 5 5 5-5"/></svg></button>' +
				'<button data-act="customize" aria-haspopup="dialog" aria-label="' + tr('Персонализирай','Customize') + '" title="' + tr('Персонализирай','Customize') +
				'"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 7h3m5 0h10M3 17h10m5 0h3"/><circle cx="8.5" cy="7" r="2.5"/><circle cx="15.5" cy="17" r="2.5"/></svg></button></div>';
			frame('home', '', h, { note: note, generated:d.generated, controls:controls, right: '<a href="#/live" aria-label="' + esc(T.online || T.navLive) + ' ' + num(v.online) + '" class="online' + (v.online ? '' : ' zero') + '"><i></i>' + num(v.online) + '</a>' });
			if (root.querySelector('#iz-graphs')) window.IZOTGraphs(root.querySelector('#iz-graphs'), {
				locale: C.locale, period: period, data: d, state: graphState, charts: C.charts, compact: true,
				save: function (settings) {
					return api('/chart-settings', null, settings).then(function (saved) { C.charts = saved; return saved; });
				},
				request: function (group, p) { return api('/charts', {group: group, period: p}); },
				change: function (p) { period = p; store('period', p); go(); }
			});
		}, 'home', '', null, background);
	}

	function live() {
		var delay = 30000, polling = false, previous, last = Date.now();
		var draw = function (d, note) {
			var signature = JSON.stringify([d.online, d.list, d.cc, note]);
			var clock = root.querySelector('.livehead .muted');
			if (clock && signature === previous) {
				clock.textContent = d.generated;
				return;
			}
			previous = signature;
			var h = '<section class="card"><div class="livehead"><span class="online big' + (d.online ? '' : ' zero') + '"><i></i>' + num(d.online) + ' ' + esc(T.online) + '</span><span class="muted">' + esc(d.generated) + '</span></div></section>';
			h += d.list.length ? '<ul class="cards">' + d.list.map(function (x) {
				return '<li class="card"><a href="#/visitor/' + esc(x.vid) + '"><div class="l1"><b>' + (x.flag ? esc(x.flag) + ' ' : '') + esc(x.place || '—') + '</b><span class="muted">' + esc(ago(x.seen)) + '</span></div>' +
					'<div class="page">' + esc(x.page) + '</div>' +
					'<div class="l2"><span>' + esc(x.source) + '</span><span>' + esc(x.device) + '</span></div>' +
					'<div class="l2"><span>' + esc(T.onSite) + ' ' + esc(x.for) + ' · ' + num(x.pages) + ' ' + esc(T.pagesN) + ' · ' + esc(x.returning ? T.returning : T.newV) + '</span></div>' +
					(x.cart ? '<div class="l2"><span class="st st-on-hold">🛒 ' + num(x.cart.items) + ' ' + esc(T.pcs) + ' · ' + esc(x.cart.value) + ' ' + esc(T.inCart) + '</span></div>' : '') + '</a></li>';
			}).join('') + '</ul>' : '<p class="empty card">' + esc(T.nobody) + '</p>';
			frame('live', T.navLive, h, { note: note });
		};
		load('live', '/live', {}, draw, 'live', '');
		var current = seq;
		function schedule() {
			if (current === seq) liveTimer = setTimeout(poll, delay);
		}
		function poll() {
			if (current !== seq || route().name !== 'live') return;
			if (document.hidden || root.classList.contains('busy')) return schedule();
			polling = true;
			last = Date.now();
			api('/live').then(function (d) {
				if (current !== seq) return;
				delay = d.online ? 30000 : 60000;
				cache('live', d);
				draw(d);
			}).catch(function (e) {
				delay = Math.min(delay * 2, 120000);
				if (current !== seq) return;
				var c = cache('live');
				if (c && !e.auth) draw(c.d, offlineNote(c));
				else failed('live', '', null, e.message, e.auth);
			}).finally(function () { polling = false; schedule(); });
		}
		resumeLive = function () {
			if (!polling && Date.now() - last >= delay) { clearTimeout(liveTimer); poll(); }
		};
		schedule();
	}

	function listScreen(section, path, filters, current, li, emptyText, defStatus) {
		var page = 1, status = current || defStatus;
		var chips = '<div class="chips">' + filters.map(function (f) {
			return '<a href="#/' + section + (f[0] ? '?s=' + f[0] : '') + '" class="' + (f[0] === current ? 'on' : '') + '">' + esc(f[1]) + '</a>';
		}).join('') + '</div>';
		load(section + '_' + status, path, { status: status, page: 1 }, function (d, note) {
			var h = chips + (d.list.length ? '<ul class="list card">' + d.list.map(li).join('') + '</ul>' : '<p class="empty card">' + esc(emptyText) + '</p>');
			if (d.more) h += '<button class="morebtn" data-more="1">' + esc(T.more) + '</button>';
			frame(section, '', h, { note: note });
			var btn = root.querySelector('[data-more]');
			if (btn) btn.onclick = function () {
				btn.disabled = true;
				var current = seq;
				api(path, { status: status, page: page + 1 }).then(function (n) {
					if (current !== seq || !btn.isConnected) return;
					page++;
					root.querySelector('ul.list').insertAdjacentHTML('beforeend', n.list.map(li).join(''));
					if (n.more) btn.disabled = false; else btn.remove();
				}).catch(function () { btn.disabled = false; });
			};
		}, section, '');
	}

	function order(id) {
		var draw = function (o, note) {
			var h = '<section class="card"><div class="l1"><b class="xl">' + esc(o.total) + '</b>' + stTag(o.status, o.label) + '</div><div class="l2"><span>' + esc(o.date) + ' · ' + num(o.items) + ' ' + esc(T.pcs) + '</span></div>' + (o.source ? '<div class="l2"><span>' + esc(T.source) + ': ' + esc(o.source) + '</span></div>' : '') + '</section>';
			h += '<section class="card"><h2>' + esc(T.customer) + '</h2><p class="pre">' + esc(o.billing || o.name) + '</p>' + (o.phone ? '<p class="muted">📞 ' + esc(o.phone) + '</p>' : '') + (o.email ? '<p class="muted">✉ ' + esc(o.email) + '</p>' : '') + '<div class="acts">' + contactBtns(o) + (o.vid ? '<a class="btn ghost" href="#/visitor/' + esc(o.vid) + '">' + esc(T.journey) + '</a>' : '') + '</div></section>';
			if (o.shipping || o.ship_method) h += '<section class="card"><h2>' + esc(T.shipTo) + '</h2>' + (o.ship_method ? '<p><b>' + esc(o.ship_method) + '</b></p>' : '') + (o.shipping ? '<p class="pre">' + esc(o.shipping) + '</p>' : '') + '</section>';
			h += '<section class="card"><h2>' + esc(T.products) + '</h2><ul class="list">' + o.lines.map(function (l) {
				return '<li><a ' + (l.pid ? 'href="#/product/' + l.pid + '"' : '') + ' class="withimg">' + img(l.img) + '<div><div class="l1"><b>' + esc(l.name) + '</b><b>' + esc(l.total) + '</b></div><div class="l2"><span>× ' + num(l.qty) + (l.sku ? ' · ' + esc(l.sku) : '') + '</span></div></div></a></li>';
			}).join('') + '</ul><dl class="sums"><dt>' + esc(T.subtotal) + '</dt><dd>' + esc(o.subtotal) + '</dd><dt>' + esc(T.shippingL) + '</dt><dd>' + esc(o.shipping_total) + '</dd>' + (o.discount ? '<dt>' + esc(T.discount) + (o.coupons ? ' (' + esc(o.coupons) + ')' : '') + '</dt><dd>' + esc(o.discount) + '</dd>' : '') + '<dt class="tot">' + esc(T.total) + '</dt><dd class="tot">' + esc(o.total) + '</dd></dl>';
			h += '<p class="muted">' + esc(T.payment) + ': ' + esc(o.pay) + '</p></section>';
			if (o.note) h += '<section class="card"><h2>' + esc(T.note) + '</h2><p class="pre">' + esc(o.note) + '</p></section>';
			h += '<section class="card"><h2>' + esc(T.changeStatus) + '</h2><div class="acts">' + o.statuses.map(function (s) { return '<button class="btn ghost st-' + esc(s.key) + '" data-status="' + esc(s.key) + '" data-label="' + esc(s.label) + '">' + esc(s.label) + '</button>'; }).join('') + '</div></section>';
			h += '<p class="center"><a class="link" href="' + esc(o.admin) + '">' + esc(T.openAdmin) + ' →</a></p>';
			frame('orders', T.order + ' #' + o.number, h, { back: true, note: note });
			root.querySelectorAll('[data-status]').forEach(function (b) {
				b.onclick = function () {
					if (!confirm((T.confirmStatus || '%s').replace('%s', b.dataset.label))) return;
					b.disabled = true;
					api('/order/' + id + '/status', null, { status: b.dataset.status }).then(function (n) { cache('order_' + id, n); draw(n, '✓ ' + esc(T.saved)); }).catch(function (e) { alert(e.message); b.disabled = false; });
				};
			});
		};
		load('order_' + id, '/order/' + id, {}, draw, 'orders', T.order, true);
	}

	function cart(id) {
		load('cart_' + id, '/cart/' + id, {}, function (c, note) {
			var tone = c.status === 'abandoned' ? 'on-hold' : (c.status === 'recovered' || c.status === 'converted' ? 'completed' : 'failed');
			var h = '<section class="card"><div class="l1"><b class="xl">' + esc(c.value) + '</b>' + stTag(tone, c.label) + '</div><div class="l2"><span>' + esc(c.date) + (c.place ? ' · ' + esc(c.place) : '') + '</span></div>' + (function () { var bits = []; if (c.source) bits.push(esc(T.source) + ': ' + esc(c.source)); if (c.emails) bits.push(num(c.emails) + ' ' + esc(T.emailsSent)); if (c.coupon) bits.push(esc(T.coupon) + ' ' + esc(c.coupon)); return bits.length ? '<div class="l2"><span>' + bits.join(' · ') + '</span></div>' : ''; })() + '</section>';
			h += '<section class="card"><h2>' + esc(T.customer) + '</h2><p><b>' + esc(c.name || T.guest) + '</b></p>' + (c.phone ? '<p class="muted">📞 ' + esc(c.phone) + '</p>' : '') + (c.email ? '<p class="muted">✉ ' + esc(c.email) + '</p>' : '') + '<div class="acts">' + contactBtns(c) + (c.order ? '<a class="btn ghost" href="#/order/' + c.order + '">' + esc(T.viewOrder) + '</a>' : '') + '</div></section>';
			h += '<section class="card"><h2>' + esc(T.products) + '</h2><ul class="list">' + c.lines.map(function (l) {
				return '<li><a ' + (l.pid ? 'href="#/product/' + l.pid + '"' : '') + ' class="withimg">' + img(l.img) + '<div><div class="l1"><b>' + esc(l.name) + '</b><b>' + esc(l.total) + '</b></div><div class="l2"><span>× ' + num(l.qty) + '</span></div></div></a></li>';
			}).join('') + '</ul></section>';
			h += '<section class="card"><h2>' + esc(T.journey2) + '</h2>' + (c.journey.length ? '<ol class="timeline">' + c.journey.map(function (p) {
				return p.event === 'cart' ? '<li class="ev"><time>' + esc(p.time) + '</time><b>🛒 ' + esc(T.addedCart) + '</b></li>' : '<li><time>' + esc(p.time) + '</time><span>' + esc(p.title) + (p.search ? ' <i>' + esc(T.search2) + ' „' + esc(p.search) + '“</i>' : '') + '</span></li>';
			}).join('') + '</ol>' : '<p class="empty">—</p>') + '<p><a class="link" href="#/visitor/' + esc(c.vid) + '">' + esc(T.visitor) + ' →</a></p></section>';
			frame('carts', T.navCarts, h, { back: true, note: note });
		}, 'carts', T.navCarts, true);
	}

	function stock() {
		load('stock', '/stock', {}, function (d, note) {
			var h = '<input type="search" class="search" placeholder="' + esc(T.search) + '" aria-label="' + esc(T.search) + '">';
			h += d.list.length ? '<ul class="list card" id="stocklist">' + d.list.map(stockLi).join('') + '</ul>' : '<p class="empty card">' + esc(T.noStock) + '</p>';
			frame('stock', '', h, { note: note });
			var s = root.querySelector('.search');
			s.oninput = function () {
				var q = s.value.trim().toLowerCase();
				root.querySelectorAll('#stocklist li').forEach(function (li) { li.hidden = !!q && li.textContent.toLowerCase().indexOf(q) === -1; });
			};
		}, 'stock', '');
	}

	function product(id) {
		var draw = function (p, note) {
			var total = p.variable ? p.variations.reduce(function (a, v) { return a + (v.stock || 0); }, 0) : p.stock;
			var h = '<section class="card prod">' + (p.img ? '<img class="hero-img" src="' + esc(p.img) + '" alt="">' : '') + '<h2>' + esc(p.name) + '</h2><div class="l2"><span>' + esc(p.price) + (p.sku ? ' · ' + esc(p.sku) : '') + '</span></div>';
			h += '<div class="row3"><div><b>' + (total === null ? '—' : num(total)) + '</b><span>' + esc(T.stockL) + '</span></div><div><b>' + num(p.sold30) + '</b><span>' + esc(T.sold30) + '</span></div><div><b>' + (p.days === null || p.days === undefined ? '—' : num(p.days)) + '</b><span>' + esc(T.daysLeft) + '</span></div></div></section>';
			var items = p.variable ? p.variations : [p];
			h += '<section class="card"><h2>' + esc(p.variable ? T.variations : T.stockL) + '</h2><ul class="list">' + items.map(function (v) {
				var info = [];
				if (v.week) info.push(num(v.week) + ' ' + esc(T.perWeek));
				if (v.days !== null && v.days !== undefined) info.push(num(v.days) + ' ' + esc(T.daysLeft));
				return '<li><div class="l1"><b>' + esc(v.name) + '</b>' + (v.status === 'outofstock' ? '<span class="st st-failed">' + esc(T.out) + '</span>' : '') + '</div>' + (info.length ? '<div class="l2"><span>' + info.join(' · ') + '</span></div>' : '') +
					(v.managed ? '<div class="stockedit"><button class="pm" data-d="-1" data-id="' + v.id + '" aria-label="−1">−</button><input type="number" inputmode="numeric" min="0" value="' + esc(v.stock === null ? 0 : v.stock) + '" data-id="' + v.id + '" aria-label="' + esc(T.stockL) + '"><button class="pm" data-d="1" data-id="' + v.id + '" aria-label="+1">+</button><button class="btn" data-save="' + v.id + '">' + esc(T.setStock) + '</button></div>' : '<div class="l2"><span class="muted">' + esc(T.notTracked) + '</span></div>') + '</li>';
			}).join('') + '</ul></section>';
			h += '<p class="center"><a class="link" href="' + esc(p.url) + '">' + esc(T.viewShop) + '</a> · <a class="link" href="' + esc(p.admin) + '">' + esc(T.openAdmin) + '</a></p>';
			frame('stock', p.name, h, { back: true, note: note });
			root.querySelectorAll('.pm').forEach(function (b) {
				b.onclick = function () { var i = root.querySelector('input[data-id="' + b.dataset.id + '"]'); i.value = Math.max(0, (parseFloat(i.value) || 0) + parseInt(b.dataset.d, 10)); };
			});
			root.querySelectorAll('[data-save]').forEach(function (b) {
				b.onclick = function () {
					var i = root.querySelector('input[data-id="' + b.dataset.save + '"]');
					b.disabled = true;
					api('/stock/' + b.dataset.save, null, { qty: parseFloat(i.value) || 0 }).then(function (n) { cache('product_' + id, n); draw(n, '✓ ' + esc(T.saved)); }).catch(function (e) { alert(e.message); b.disabled = false; });
				};
			});
		};
		load('product_' + id, '/product/' + id, {}, draw, 'stock', T.navStock, true);
	}

	function visitor(vid) {
		load('visitor_' + vid, '/visitor/' + vid, {}, function (v, note) {
			var h = '<section class="card"><div class="l1"><b>' + (v.flag ? esc(v.flag) + ' ' : '') + esc(v.place || '—') + '</b></div><div class="l2"><span>' + esc(v.device) + '</span></div>' + (v.cart ? '<div class="acts"><a class="btn ghost" href="#/cart/' + v.cart + '">🛒 ' + esc(T.viewCart) + '</a></div>' : '') + '</section>';
			h += v.sessions.map(function (s) {
				return '<section class="card"><h2>' + esc(s.date) + '</h2><p class="muted">' + esc(T.source) + ': ' + esc(s.source) + '</p><ol class="timeline">' + s.pages.map(function (p) {
					return '<li><time>' + esc(p.time) + '</time><span>' + esc(p.title) + (p.search ? ' <i>' + esc(T.search2) + ' „' + esc(p.search) + '“</i>' : '') + '</span></li>';
				}).join('') + '</ol></section>';
			}).join('');
			frame('live', T.visitor, h, { back: true, note: note });
		}, 'live', T.visitor, true);
	}

	/* ---------- “More”: every section of the computer version ---------- */
	// [route, label key, icon colour, svg path] – coloured rounded squares like iOS Settings.
	var REPORTS = [
		['sales', 'rSales', '#34c759', 'M5 20h3V10H5zm5.5 0h3V4h-3zM16 20h3v-7h-3z'],
		['products', 'rProducts', '#ff9500', 'M12 2 3 6.5v11L12 22l9-4.5v-11zm0 2.2 6.4 3.2L12 10.6 5.6 7.4zM5 9.1l6 3v7.4l-6-3zm8 10.4v-7.4l6-3v7.4z'],
		['audience', 'rAudience', '#007aff', 'M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8m7.5 0a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7M9 13c-3.3 0-7 1.7-7 4v3h14v-3c0-2.3-3.7-4-7-4m7.5 0c-.5 0-1 0-1.6.1 1.3.9 2.1 2.1 2.1 3.9v3h5v-3c0-2.2-3-4-5.5-4'],
		['pages', 'rPages', '#5856d6', 'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8zm2 16H8v-2h8zm0-4H8v-2h8zm-3-5V3.5L18.5 9z'],
		['sources', 'rSources', '#5ac8fa', 'M18 16a3 3 0 0 0-2 .8L8.9 12.7a3.2 3.2 0 0 0 0-1.4l7-4.1A3 3 0 1 0 15 5a3 3 0 0 0 .1.7l-7 4.1a3 3 0 1 0 0 4.4l7.1 4.1-.1.7a3 3 0 1 0 3-3'],
		['seo', 'rSeo', '#af52de', 'M15.5 14h-.8l-.3-.3a6.5 6.5 0 1 0-.7.7l.3.3v.8l5 5 1.5-1.5zm-6 0a4.5 4.5 0 1 1 0-9 4.5 4.5 0 0 1 0 9'],
		['ai', 'rAi', '#ff2d55', 'M9 21h6v-1H9zm3-19a7 7 0 0 0-4 12.7V17a1 1 0 0 0 1 1h6a1 1 0 0 0 1-1v-2.3A7 7 0 0 0 12 2']
	];
	function iconSq(color, path) { return '<span class="sq" style="--sq:' + color + '"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="' + path + '"/></svg></span>'; }
	function navRow(href, icon, label, value, attrs) {
		return '<li><' + (href ? 'a href="' + href + '"' : 'button type="button" ' + (attrs || '')) + ' class="row">' + icon + '<span class="row-t">' + esc(label) + '</span>' + (value ? '<span class="row-v">' + value + '</span>' : '') + ICON.chev + '</' + (href ? 'a' : 'button') + '></li>';
	}
	function more() {
		var h = '<section class="group"><h2 class="group-h">' + esc(T.reports || 'Reports') + '</h2><ul class="ilist">';
		h += navRow('#/productTraffic', iconSq('#167a87', 'M3 3h2v16h16v2H3zm5 7h3v7H8zm5-5h3v12h-3zm5 3h3v9h-3z'), tr('Трафик по продукти','Product traffic'));
		h += REPORTS.map(function (r) { return navRow('#/report/' + r[0], iconSq(r[2], r[3]), T[r[1]] || r[0]); }).join('');
		h += '</ul></section>';
		h += '<section class="group"><h2 class="group-h">' + esc(T.shopNow || 'Shop') + '</h2><ul class="ilist">';
		h += navRow('#/live', iconSq('#34c759', 'M12 8a4 4 0 1 0 0 8 4 4 0 0 0 0-8m0-6a10 10 0 1 0 0 20 10 10 0 0 0 0-20m0 18a8 8 0 1 1 0-16 8 8 0 0 1 0 16'), T.navLive);
		h += navRow('#/security', iconSq('#ff3b30', 'M12 1 3 5v6c0 5.6 3.8 10.7 9 12 5.2-1.3 9-6.4 9-12V5z'), T.rSecurity || 'Bot protection');
		h += '</ul></section>';
		h += '<section class="group"><h2 class="group-h">' + esc(T.appSettings || 'App') + '</h2><ul class="ilist">';
		h += navRow('', iconSq('#ff3b30', 'M12 22a2 2 0 0 0 2-2h-4a2 2 0 0 0 2 2m6-6V11c0-3.1-1.6-5.6-4.5-6.3V4a1.5 1.5 0 0 0-3 0v.7C7.6 5.4 6 7.9 6 11v5l-2 2v1h16v-1z'), T.notif, esc(store('pushOn') ? T.on || '' : ''), 'data-act="notify"');
		h += navRow('', iconSq('#007aff', 'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20m-1 17.9A8 8 0 0 1 4 12l1-.1L9 16v1a2 2 0 0 0 2 2zm6.9-2.5A2 2 0 0 0 16 16h-1v-3a1 1 0 0 0-1-1H8v-2h2a1 1 0 0 0 1-1V7h2a2 2 0 0 0 2-2v-.4a8 8 0 0 1 2.9 12.8'), T.countries, esc(ccInfo && ccInfo.codes && ccInfo.codes.length ? ccInfo.flags : T.allCountries), 'data-act="cc"');
		if (!standalone()) h += navRow('', iconSq('#8e8e93', 'M19 9h-4V3H9v6H5l7 7zM5 18v2h14v-2z'), T.install, '', 'data-act="install"');
		h += navRow(C.admin, iconSq('#8e8e93', 'M3 13h8V3H3zm0 8h8v-6H3zm10 0h8V11h-8zm0-18v6h8V3z'), T.full);
		h += '</ul></section><p class="foot-ver">IZOT Insights ' + esc(C.ver) + '</p>';
		frame('more', '', h);
	}

	/* ---------- reports: the server describes the sections, the app draws them ---------- */
	function tone(t) { return { ok: 'st-completed', warn: 'st-on-hold', bad: 'st-failed', info: 'st-processing' }[t] || ''; }
	function section(s) {
		var head = s.title ? '<h2 class="group-h">' + esc(s.title) + '</h2>' : '', foot = s.note ? '<p class="group-f">' + esc(s.note) + '</p>' : '';
		if (s.type === 'kpis') {
			return '<section class="group">' + head + '<div class="tiles">' + (s.items || []).map(function (k) {
				return '<div class="tile"><span class="tile-l">' + esc(k.label) + '</span><b class="tile-v">' + esc(k.value) + '</b>' + (k.delta !== undefined && k.delta !== null ? delta(k.delta) : '') + (k.note ? '<span class="tile-n">' + esc(k.note) + '</span>' : '') + '</div>';
			}).join('') + '</div>' + foot + '</section>';
		}
		if (s.type === 'bars') {
			var max = Math.max.apply(null, (s.items || []).map(function (x) { return +x.n || 0; }).concat([1]));
			return '<section class="group">' + head + (s.items && s.items.length ? '<ul class="ilist barlist">' + s.items.map(function (x) {
				var inner = '<span class="bl-top"><span class="bl-l">' + (x.flag ? esc(x.flag) + ' ' : '') + esc(x.label) + '</span><b class="bl-v">' + esc(x.value) + '</b></span><span class="bl-bar"><i style="width:' + Math.max(1.5, (+x.n || 0) / max * 100).toFixed(1) + '%"></i></span>' + (x.sub ? '<span class="bl-s">' + esc(x.sub) + '</span>' : '');
				return '<li>' + (x.href ? '<a class="row barrow" href="' + esc(x.href) + '"><span class="bl">' + inner + '</span>' + ICON.chev + '</a>' : '<div class="row barrow"><span class="bl">' + inner + '</span></div>') + '</li>';
			}).join('') + '</ul>' : '<p class="empty card">' + esc(s.empty || T.noData || '—') + '</p>') + foot + '</section>';
		}
		if (s.type === 'list') {
			return '<section class="group">' + head + (s.items && s.items.length ? '<ul class="ilist">' + s.items.map(function (x) {
				var inner = '<span class="row-main"><span class="row-t">' + esc(x.title) + '</span>' + (x.sub ? '<span class="row-s">' + esc(x.sub) + '</span>' : '') + '</span>' + (x.tag ? '<span class="st ' + tone(x.tag.tone) + '">' + esc(x.tag.text) + '</span>' : '') + (x.value ? '<span class="row-v">' + esc(x.value) + '</span>' : '');
				var acts = (x.actions || []).map(function (a) { return '<button type="button" class="pill' + (a.tone === 'danger' ? ' is-danger' : '') + '" data-sec="' + esc(a.op) + '" data-val="' + esc(a.value) + '" data-label="' + esc(a.label) + '">' + esc(a.label) + '</button>'; }).join('');
				return '<li>' + (x.href ? '<a class="row" href="' + esc(x.href) + '">' + inner + ICON.chev + '</a>' : '<div class="row">' + inner + '</div>') + (acts ? '<div class="row-acts">' + acts + '</div>' : '') + '</li>';
			}).join('') + '</ul>' : '<p class="empty card">' + esc(s.empty || T.noData || '—') + '</p>') + foot + '</section>';
		}
		if (s.type === 'toggles') {
			return '<section class="group">' + head + '<ul class="ilist">' + (s.items || []).map(function (x) {
				return '<li><label class="row toggle"><span class="row-main"><span class="row-t">' + esc(x.label) + '</span>' + (x.sub ? '<span class="row-s">' + esc(x.sub) + '</span>' : '') + '</span><input type="checkbox" class="switch" role="switch" data-toggle="' + esc(x.key) + '"' + (x.on ? ' checked' : '') + (x.disabled ? ' disabled' : '') + '></label></li>';
			}).join('') + '</ul>' + foot + '</section>';
		}
		if (s.type === 'note') return '<p class="note' + (s.tone === 'ok' ? ' is-ok' : s.tone === 'bad' ? ' is-bad' : s.tone === 'info' ? ' is-info' : '') + '">' + esc(s.text) + '</p>';
		return '';
	}
	function periodLabel() { return ({ today: T.today, '7': T.p7, '30': T.p30, month: T.pMonth, year: T.pYear })[period] || T.today; }
	function report(name) {
		var meta = REPORTS.filter(function (r) { return r[0] === name; })[0];
		var title = name === 'security' ? (T.rSecurity || 'Bot protection') : (meta ? T[meta[1]] : name);
		var key = 'rep_' + name + '_' + (name === 'security' ? 'x' : period);
		var draw = function (d, note) {
			var h = name === 'security' ? '' : '<button class="periodbtn" data-act="period"><span>' + esc(d.title || periodLabel()) + '</span>' + ICON.chev + '</button>';
			h += (d.sections || []).map(section).join('');
			h += '<p class="foot-ver">' + esc(T.updated) + ' ' + esc(d.generated || '') + '</p>';
			frame(name === 'security' ? 'security' : 'report', title, h, { note: note });
			bindReport(name, key, draw);
		};
		load(key, '/report/' + name, { period: period }, draw, name === 'security' ? 'security' : 'report', title);
	}
	function bindReport(name, key, draw) {
		root.querySelectorAll('[data-toggle]').forEach(function (i) {
			i.onchange = function () {
				haptic();
				i.disabled = true;
				api('/security', null, { op: 'toggle', key: i.dataset.toggle, on: i.checked }).then(function () { cache(key, null); report(name); })
					.catch(function (e) { i.checked = !i.checked; i.disabled = false; toast(e.message, true); });
			};
		});
		root.querySelectorAll('[data-sec]').forEach(function (b) {
			b.onclick = function () {
				var run = function () {
					b.disabled = true;
					api('/security', null, { op: b.dataset.sec, value: b.dataset.val }).then(function (r) { haptic(); cache(key, null); toast((r && r.message) || T.saved); report(name); })
						.catch(function (e) { b.disabled = false; toast(e.message, true); });
				};
				if (b.classList.contains('is-danger')) actionSheet(b.dataset.label + ' ' + b.dataset.val + '?', b.dataset.label, true).then(function (ok) { if (ok) run(); });
				else run();
			};
		});
	}

	/* ---------- feedback: toast, action sheet, haptics ---------- */
	function haptic() { try { if (navigator.vibrate) navigator.vibrate(8); } catch (e) {} }
	function toast(msg, bad) {
		var t = document.createElement('div');
		t.className = 'toast' + (bad ? ' is-bad' : '');
		t.setAttribute('role', 'status');
		t.textContent = msg;
		document.body.appendChild(t);
		requestAnimationFrame(function () { t.classList.add('in'); });
		setTimeout(function () { t.classList.remove('in'); setTimeout(function () { t.remove(); }, 300); }, 2600);
	}
	/** iOS action sheet: a message, the action (red when destructive) and Cancel. Resolves true/false. */
	function actionSheet(message, label, destructive) {
		return new Promise(function (resolve) {
			closeSheet();
			var wrap = document.createElement('div');
			wrap.className = 'sheet-wrap as-wrap';
			wrap.innerHTML = '<div class="actionsheet" role="alertdialog" aria-modal="true"><div class="as-group"><p class="as-msg">' + esc(message) + '</p><button class="as-btn' + (destructive ? ' is-danger' : '') + '" data-as="1">' + esc(label) + '</button></div><button class="as-btn as-cancel" data-as="0">' + esc(T.cancel || 'Cancel') + '</button></div>';
			document.body.appendChild(wrap); focusSheet();
			wrap.addEventListener('click', function (e) {
				var b = e.target.closest('[data-as]');
				if (b || e.target === wrap) { closeSheet(); resolve(!!(b && b.dataset.as === '1')); }
			});
		});
	}

	/* ---------- country picker (shared with the admin) ---------- */
	function clearFiltered() {
		try { Object.keys(localStorage).forEach(function (k) { if (k.startsWith(CP) && /^(home_|live|orders_|carts_|rep_)/.test(k.slice(CP.length))) localStorage.removeItem(k); }); } catch (e) {}
	}
	function saveCC(codes) {
		return api('/countries', null, { codes: codes }).then(function (d) {
			ccInfo = d.cc; store(ccKey, JSON.stringify(d.cc)); clearFiltered(); closeSheet(); go();
		}).catch(function (e) { alert(e.message); });
	}
	var lastFocus = null;
	function focusSheet() {
		lastFocus = document.activeElement;
		var f = document.querySelector('.sheet button, .sheet input, .sheet [href], .actionsheet button');
		if (f) f.focus({ preventScroll: true });
		var sh = document.querySelector('.sheet-wrap .sheet');
		if (sh) dragToDismiss(sh);
	}
	/** Closes along the same path it came in (down), then removes it. */
	function closeSheet() {
		var s = document.querySelector('.sheet-wrap:not(.is-closing)');
		if (!s) return;
		s.classList.add('is-closing');
		var done = function () { s.remove(); };
		if (window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches) done(); else setTimeout(done, 260);
		if (lastFocus && lastFocus.focus) lastFocus.focus();
		lastFocus = null;
	}
	/**
	 * The sheet follows the finger 1:1 from the grab point (pointer capture), resists upward pulls (rubber band)
	 * and on release projects the flick: past a third of its height or a fast flick → it closes, otherwise it springs back.
	 */
	function dragToDismiss(sh) {
		var startY = 0, y = 0, last = [], dragging = false;
		sh.addEventListener('pointerdown', function (e) {
			if (e.button > 0 || e.target.closest('input, textarea, select, .cclist, .periods button') && !e.target.closest('.grab, h2')) return;
			if (sh.scrollTop > 0 && !e.target.closest('.grab, h2')) return;
			dragging = true; startY = e.clientY; y = 0; last = [[e.clientY, e.timeStamp]];
			sh.style.transition = 'none';
		});
		sh.addEventListener('pointermove', function (e) {
			if (!dragging) return;
			var dy = e.clientY - startY;
			if (Math.abs(dy) > 8 && sh.setPointerCapture && !sh.hasPointerCapture(e.pointerId)) sh.setPointerCapture(e.pointerId);
			y = dy > 0 ? dy : -(-dy * 60) / (60 + -dy * 0.55); // rubber band when pulled up
			sh.style.transform = 'translateY(' + y + 'px)';
			last.push([e.clientY, e.timeStamp]); if (last.length > 5) last.shift();
		});
		var end = function () {
			if (!dragging) return;
			dragging = false;
			var a = last[0], b = last[last.length - 1], v = b && a && b[1] > a[1] ? (b[0] - a[0]) / (b[1] - a[1]) * 1000 : 0; // px/s
			var projected = y + (v / 1000) * 0.998 / (1 - 0.998);
			sh.style.transition = '';
			if (y > 4 && (projected > sh.offsetHeight / 3 || v > 900)) { sh.style.transform = 'translateY(100%)'; closeSheet(); }
			else sh.style.transform = '';
		};
		sh.addEventListener('pointerup', end);
		sh.addEventListener('pointercancel', end);
	}
	document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeSheet(); });
	function openCC() {
		closeSheet();
		var wrap = document.createElement('div');
		wrap.className = 'sheet-wrap';
		wrap.innerHTML = '<div class="sheet" role="dialog" aria-modal="true" aria-label="' + esc(T.countries) + '"><div class="grab"></div><h2>' + esc(T.countries) + '</h2><p class="muted small">' + esc(T.ccSynced) + '</p><input type="search" class="search" placeholder="' + esc(T.searchCountry) + '"><div class="cclist"><div class="loading"><i></i></div></div><div class="sheet-acts"><button class="btn ghost" data-cc="all">' + esc(T.allCountries) + '</button><button class="btn" data-cc="apply">' + esc(T.apply) + '</button></div></div>';
		document.body.appendChild(wrap); focusSheet();
		wrap.addEventListener('click', function (e) { if (e.target === wrap) closeSheet(); });
		api('/countries').then(function (d) {
			wrap.querySelector('.cclist').innerHTML = d.list.map(function (c) {
				return '<label data-name="' + esc((c.name + ' ' + c.code).toLowerCase()) + '"><input type="checkbox" value="' + esc(c.code) + '"' + (c.on ? ' checked' : '') + '><span class="fl">' + esc(c.flag) + '</span><span class="nm">' + esc(c.name) + '</span>' + (c.n ? '<span class="muted">' + num(c.n) + '</span>' : '') + '</label>';
			}).join('');
		}).catch(function () { wrap.querySelector('.cclist').innerHTML = '<p class="empty">' + esc(T.error) + '</p>'; });
		var s = wrap.querySelector('.search');
		s.oninput = function () { var q = s.value.trim().toLowerCase(); wrap.querySelectorAll('.cclist label').forEach(function (l) { l.hidden = !!q && l.dataset.name.indexOf(q) === -1; }); };
		wrap.querySelector('[data-cc="all"]').onclick = function () { saveCC([]); };
		wrap.querySelector('[data-cc="apply"]').onclick = function () { saveCC(Array.prototype.map.call(wrap.querySelectorAll('.cclist input:checked'), function (i) { return i.value; })); };
	}

	/* ---------- notifications (Web Push) ---------- */
	function pushSupported() { return 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window; }
	function isIos() { var ua = navigator.userAgent; return /iPhone|iPad|iPod/.test(ua) || (/Macintosh/.test(ua) && 'ontouchend' in document); }
	function keyBytes(b64) {
		var pad = '='.repeat((4 - b64.length % 4) % 4), raw = atob((b64 + pad).replace(/-/g, '+').replace(/_/g, '/')), out = new Uint8Array(raw.length);
		for (var i = 0; i < raw.length; i++) out[i] = raw.charCodeAt(i);
		return out;
	}
	function deviceName() {
		var ua = navigator.userAgent, os = /Android/.test(ua) ? 'Android' : isIos() ? 'iPhone' : /Windows/.test(ua) ? 'Windows' : /Mac/.test(ua) ? 'Mac' : 'Linux';
		var br = /Edg\//.test(ua) ? 'Edge' : /Chrome\//.test(ua) ? 'Chrome' : /Firefox\//.test(ua) ? 'Firefox' : /Safari\//.test(ua) ? 'Safari' : '';
		return (br ? br + ' · ' : '') + os;
	}
	function currentSub() {
		if (!pushSupported()) return Promise.resolve(null);
		return navigator.serviceWorker.ready.then(function (r) { return r.pushManager.getSubscription(); }).catch(function () { return null; });
	}
	function enablePush(key) {
		return Notification.requestPermission().then(function (perm) {
			if (perm !== 'granted') throw new Error(perm === 'denied' ? T.nDenied : T.nIsOff);
			return navigator.serviceWorker.ready;
		}).then(function (reg) {
			return reg.pushManager.getSubscription().then(function (s) { return s || reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: keyBytes(key) }); });
		}).then(function (sub) {
			return api('/push/subscribe', null, { endpoint: sub.endpoint, ua: deviceName() });
		}).then(function (r) {
			store('pushOn', '1');
			return caches.open('izot-push').then(function (c) { return c.put('token', new Response(r.token)); });
		});
	}
	function disablePush() {
		return currentSub().then(function (sub) {
			if (!sub) return null;
			var ep = sub.endpoint;
			return sub.unsubscribe().then(function () { return api('/push/unsubscribe', null, { endpoint: ep }); });
		}).then(function () {
			try { localStorage.removeItem('izot_app_pushOn'); } catch (e) {}
			return caches.delete('izot-push');
		});
	}
	function openNotify() {
		closeSheet();
		var wrap = document.createElement('div');
		wrap.className = 'sheet-wrap';
		wrap.innerHTML = '<div class="sheet" role="dialog" aria-modal="true" aria-label="' + esc(T.notif) + '"><div class="grab"></div><h2>' + esc(T.notif) + '</h2><div class="nbody"><div class="loading"><i></i></div></div></div>';
		document.body.appendChild(wrap); focusSheet();
		wrap.addEventListener('click', function (e) { if (e.target === wrap) closeSheet(); });
		var body = wrap.querySelector('.nbody');
		Promise.all([api('/push'), currentSub()]).then(function (res) {
			var st = res[0], sub = res[1], p = st.prefs, h = '';
			var on = !!sub && Notification.permission === 'granted';
			if (!pushSupported()) h += '<p class="note">' + esc(isIos() && !standalone() ? T.nIos : T.nNo) + '</p>';
			else if (Notification.permission === 'denied') h += '<p class="note">' + esc(T.nDenied) + '</p>';
			else h += '<p class="nstate ' + (on ? 'is-on' : '') + '">' + esc(on ? T.nIsOn : T.nIsOff) + '</p><button class="btn ' + (on ? 'ghost' : '') + ' wide" data-n="toggle">' + esc(on ? T.nOff : T.nOn) + '</button>';
			h += '<h3>' + esc(T.nWhat) + '</h3><div class="ntoggles">';
			h += '<label><input type="checkbox" data-pref="order"' + (p.order ? ' checked' : '') + '> ' + esc(T.nOrder) + '</label>';
			h += '<label><input type="checkbox" data-pref="cart"' + (p.cart ? ' checked' : '') + '> ' + esc(T.nCart) + ' <input type="number" inputmode="decimal" min="0" step="1" class="nmin" data-pref="cart_min" value="' + esc(p.cart_min) + '"> ' + esc(st.currency) + '</label>';
			h += '<label><input type="checkbox" data-pref="stock"' + (p.stock ? ' checked' : '') + '> ' + esc(T.nStock) + '</label>';
			h += '<label><input type="checkbox" data-pref="alert"' + (p.alert ? ' checked' : '') + '> ' + esc(T.nAlert) + '</label>';
			h += '<label><input type="checkbox" data-pref="digest"' + (p.digest ? ' checked' : '') + '> ' + esc(T.nDigest) + '</label></div>';
			var others = st.devices - (on ? 1 : 0);
			if (others > 0) h += '<p class="muted small">' + esc(T.nOthers) + ' ' + num(others) + '</p>';
			if (st.devices > 0) h += '<button class="btn ghost wide" data-n="test">' + esc(T.nTest) + '</button><p class="nmsg muted small" aria-live="polite"></p>';
			body.innerHTML = h;
			var save = function () {
				var prefs = {};
				body.querySelectorAll('[data-pref]').forEach(function (i) { prefs[i.dataset.pref] = i.type === 'checkbox' ? (i.checked ? 1 : 0) : i.value; });
				api('/push/prefs', null, { prefs: prefs }).catch(function (e) { alert(e.message); });
			};
			body.querySelectorAll('[data-pref]').forEach(function (i) { i.addEventListener('change', save); });
			var tg = body.querySelector('[data-n="toggle"]');
			if (tg) tg.onclick = function () {
				tg.disabled = true;
				(on ? disablePush() : enablePush(st.key)).then(function () { openNotify(); if (route().name === 'home') home(); }).catch(function (e) { alert(e.message); tg.disabled = false; });
			};
			var ts = body.querySelector('[data-n="test"]');
			if (ts) ts.onclick = function () {
				ts.disabled = true;
				api('/push/test', null, {}).then(function () { body.querySelector('.nmsg').textContent = T.nTestSent; ts.disabled = false; }).catch(function (e) { alert(e.message); ts.disabled = false; });
			};
		}).catch(function (e) { body.innerHTML = '<p class="empty">' + esc(e.message || T.error) + '</p>'; });
	}

	/* ---------- router ---------- */
	function route() {
		var hsh = (location.hash || '#/home').replace(/^#\/?/, ''), parts = hsh.split('?'), segs = parts[0].split('/'), q = {};
		(parts[1] || '').split('&').forEach(function (kv) { if (kv) { var p = kv.split('='); q[decodeURIComponent(p[0])] = decodeURIComponent(p[1] || ''); } });
		return { name: segs[0] || 'home', id: segs[1], q: q };
	}
	/* Pull only on read-only overview screens, starting at the top. */
	var pull, hint;
	function releasePull(e) {
		if (hint) hint.remove();
		hint = null;
		var refresh = pull && pull.ready && e.type === 'touchend';
		pull = null;
		if (refresh && !root.classList.contains('busy')) { haptic(); go(); }
	}
	root.addEventListener('touchstart', function (e) {
		releasePull(e);
		if (window.scrollY > 0 || e.touches.length !== 1 || !['home','live','orders','carts','stock'].includes(route().name)) return;
		if (e.target.closest('button,input,select,.iz-graphs,.tabs,.top')) return;
		pull = { x:e.touches[0].clientX, y:e.touches[0].clientY };
	}, {passive:true});
	root.addEventListener('touchmove', function (e) {
		if (!pull) return;
		var dy = e.touches[0].clientY - pull.y;
		if (window.scrollY > 0 || dy < 0 || Math.abs(e.touches[0].clientX - pull.x) > 30) return releasePull(e);
		if (!hint && dy < 14) return;
		if (!hint) {
			hint = document.createElement('div');
			hint.className = 'pull-hint';
			document.body.appendChild(hint);
		}
		var ready = dy >= 80;
		if (!window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
			hint.style.transform = 'translate(-50%, ' + (Math.min(dy,80)-80 + Math.sqrt(Math.max(0,dy-80))*2) + 'px)';
		}
		hint.classList.toggle('ready',ready);
		if (pull.ready === ready) return;
		pull.ready = ready;
		hint.textContent = pull.ready ? tr('Пусни за обновяване','Release to refresh') : tr('Издърпай за обновяване','Pull to refresh');
	}, {passive:true});
	root.addEventListener('touchend', releasePull);
	root.addEventListener('touchcancel', releasePull);

	var previousHash = '', positions = new Map(), restoreY = 0;
	if ('scrollRestoration' in history) history.scrollRestoration = 'manual';
	function restorePosition() {
		if (restoreY > 0) window.scrollTo(0, restoreY);
	}
	function go() {
		var editor = document.querySelector('.dash-edit[open]');
		if (editor) editor.close();
		homeSignature = null;
		var r = route();
		clearTimeout(liveTimer);
		resumeLive = null;
		seq++;
		root.classList.remove('busy');
		var returning = /^#\/(order|cart|product|visitor)\//.test(previousHash);
		if (previousHash && !returning) positions.set(previousHash, window.scrollY);
		restoreY = returning ? positions.get(location.hash) || 0 : 0;
		if (location.hash !== previousHash) {
			root.classList.add('enter');
			setTimeout(function () { root.classList.remove('enter'); }, 220);
		}
		previousHash = location.hash;
		window.scrollTo(0, 0);
		var screens = {
			home: home, live: live, stock: stock, more: more,
			productTraffic: function () {
				frame('productTraffic', tr('Трафик по продукти','Product traffic'), '<section class="card" id="si-product-traffic"></section>');
				window.SIProductTraffic(root.querySelector('#si-product-traffic'), C, function (params, group, body) { return api(group ? '/product-groups' : '/product-traffic', params, body); });
			},
			report: function () { report(r.id); }, security: function () { report('security'); },
			orders: function () { listScreen('orders', '/orders', [['', T.all], ['processing', T.st_processing], ['on-hold', T.st_onhold], ['completed', T.st_completed]], r.q.s || '', orderLi, T.noOrders, 'any'); },
			carts: function () { listScreen('carts', '/carts', [['', T.abandoned], ['recovered', T.recoveredL], ['lost', T.lost], ['all', T.all]], r.q.s || '', cartLi, T.noCarts, 'abandoned'); },
			order: function () { order(r.id); }, cart: function () { cart(r.id); }, product: function () { product(r.id); }, visitor: function () { visitor(r.id); }
		};
		(screens[r.name] || home)();
	}
	window.addEventListener('hashchange', function () { try { go(); } catch (e) { crashed(e); } });
	window.addEventListener('error', function (e) { if (!root.innerHTML.trim()) crashed(e.error || e.message); });

	root.addEventListener('click', function (e) {
		var b = e.target.closest('button');
		if (!b) return;
		if (b.dataset.act === 'period') { openPeriod(); }
		else if (b.dataset.act === 'customize') { customize(); }
		else if (b.dataset.act === 'refresh') { go(); }
		else if (b.dataset.act === 'reset') { resetAll(); }
		else if (b.dataset.act === 'notify') { openNotify(); }
		else if (b.dataset.act === 'cc') { openCC(); }
		else if (b.dataset.act === 'ccclear') { saveCC([]); }
		else if (b.dataset.act === 'back') { if (history.length > 1) history.back(); else location.hash = '#/home'; }
		else if (b.dataset.act === 'install') {
			if (installEvt) {
				var ev = installEvt; installEvt = null;
				ev.prompt();
				if (ev.userChoice) ev.userChoice.then(function (c) { if (c.outcome === 'accepted') { window.__izotInstalled = true; } if (route().name === 'home') home(); });
			} else {
				installHelp();
			}
		}
		else if (b.dataset.act === 'hideinstall') { store('installHidden', '1'); if (route().name === 'home') home(); }
	});
	window.addEventListener('beforeinstallprompt', function (e) { e.preventDefault(); installEvt = e; });
	window.addEventListener('appinstalled', function () { window.__izotInstalled = true; installEvt = null; if (route().name === 'home') home(); });
	/** When the browser cannot show its install window (already installed, iPhone, recently dismissed…): short steps for the device. */
	function installHelp() {
		closeSheet();
		var ua = navigator.userAgent, ios = /iPhone|iPad|iPod/.test(ua) || (/Macintosh/.test(ua) && 'ontouchend' in document), android = /Android/.test(ua);
		var blocks = [['iAndroid', ['iAndroid1', 'iAndroid2']], ['iIos', ['iIos1', 'iIos2']], ['iPc', ['iPc1', 'iPc2']]];
		var first = ios ? 'iIos' : (android ? 'iAndroid' : 'iPc');
		blocks.sort(function (a, b) { return (a[0] === first ? -1 : 0) - (b[0] === first ? -1 : 0); });
		var wrap = document.createElement('div');
		wrap.className = 'sheet-wrap';
		wrap.innerHTML = '<div class="sheet" role="dialog" aria-modal="true" aria-label="' + esc(T.installHow) + '"><div class="grab"></div><h2>' + esc(T.installHow) + '</h2><div class="howto">' + blocks.map(function (bl, i) {
			return '<details' + (i === 0 ? ' open' : '') + '><summary>' + esc(T[bl[0]]) + '</summary><ol>' + bl[1].map(function (k) { return '<li>' + esc(T[k]) + '</li>'; }).join('') + '</ol></details>';
		}).join('') + '<p class="muted small">' + esc(T.iNote) + '</p></div><div class="sheet-acts"><button class="btn ghost" data-help="hide">' + esc(T.hideInstall) + '</button><button class="btn" data-help="close">' + esc(T.close) + '</button></div></div>';
		document.body.appendChild(wrap); focusSheet();
		wrap.addEventListener('click', function (e) {
			var h = e.target.closest('[data-help]');
			if (e.target === wrap || (h && h.dataset.help === 'close')) closeSheet();
			if (h && h.dataset.help === 'hide') { store('installHidden', '1'); closeSheet(); if (route().name === 'home') home(); }
		});
	}
	function clearBadge() {
		if (document.hidden || !navigator.serviceWorker || !navigator.clearAppBadge) return;
		navigator.serviceWorker.ready.then(function (registration) {
			if (!document.hidden && registration.active) registration.active.postMessage('izot-clear-badge');
		}).catch(function () {});
	}
	window.addEventListener('pageshow', clearBadge);
	if (navigator.serviceWorker) navigator.serviceWorker.addEventListener('controllerchange', clearBadge);
	function refreshHome() {
		if (document.hidden || document.querySelector('dialog[open], .sheet-wrap') || root.classList.contains('busy') || route().name !== 'home') return;
		var interval = ['90','365','year'].includes(period) ? 295000 : 55000;
		if (Date.now() - lastHome >= interval && (!root.querySelector('#iz-graphs') || !graphState.view || ['sales','traffic'].includes(graphState.view))) home(true);
	}
	document.addEventListener('visibilitychange', function () {
		if (document.hidden) return;
		clearBadge();
		if (resumeLive) resumeLive();
		else refreshHome();
	});
	setInterval(refreshHome, 60000);
	if ('serviceWorker' in navigator && C.sw) navigator.serviceWorker.register(C.sw, { scope: C.scope }).catch(function () {});
	if (!location.hash) history.replaceState(null, '', location.pathname + location.search + '#/home');
	try { go(); } catch (e) { crashed(e); }
})();
