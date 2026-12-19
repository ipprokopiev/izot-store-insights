/* Store Insights – лек тракер за посещения (first-party бисквитки, без външни услуги). */
(function () {
	var cfg = window.SI_TRACK || {};
	if (!cfg.ajax) return;
	// Ако има плъгин по WP Consent API, следим само при съгласие за статистика.
	if (typeof window.wp_has_consent === 'function' && !window.wp_has_consent('statistics')) return;
	// Автоматизирани браузъри (Selenium, Puppeteer, Playwright) – не са посетители.
	if (navigator.webdriver) return;

	function rid() {
		var a = new Uint8Array(16);
		(window.crypto || window.msCrypto).getRandomValues(a);
		return Array.prototype.map.call(a, function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
	}
	function getC(n) {
		var m = document.cookie.match('(?:^|; )' + n + '=([^;]*)');
		return m ? decodeURIComponent(m[1]) : '';
	}
	function setC(n, v, sec) {
		document.cookie = n + '=' + v + '; path=/; max-age=' + sec + '; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '');
	}
	var re = /^[a-f0-9]{32}$/;
	var vid = getC('si_vid'); if (!re.test(vid)) vid = rid();
	var sid = getC('si_sid');
	var known = re.test(sid); // сесията вече съществува → може през лекия endpoint
	if (!known) sid = rid();
	setC('si_vid', vid, 63072000); // 2 години
	setC('si_sid', sid, 1800);     // сесия = 30 мин. без активност

	// Mirror SI_Tracker::is_bot even on cached pages. Preserve cart cookies above.
	if (/bot|crawl|spider|slurp|facebookexternalhit|headless|lighthouse|pingdom|monitor|curl|wget|python|scrapy|preview|phantom|selenium|puppeteer|playwright|gtmetrix|pagespeed|ptst|scan|okhttp|go-http|axios|node-fetch|java\/|httpclient|libwww|feedfetcher|validator|archiver|transcoder|wordpress\//i.test(navigator.userAgent || '')) return;

	function send() {
		var d = new FormData();
		d.append('action', 'si_track');
		d.append('vid', vid);
		d.append('sid', sid);
		d.append('url', location.href);
		d.append('title', document.title);
		d.append('ref', document.referrer || '');
		d.append('w', String(window.innerWidth || screen.width || 0));
		d.append('scr', (screen.width || 0) + 'x' + (screen.height || 0));
		d.append('lang', navigator.language || '');
		d.append('type', cfg.type || 'other');
		d.append('oid', String(cfg.oid || 0));
		d.append('q', cfg.q || '');
		d.append('qn', String(typeof cfg.qn === 'number' ? cfg.qn : -1));

		// Пълна обработка през admin-ajax.php (нова сесия, влезли потребители, резервен вариант).
		function full() {
			if (navigator.sendBeacon && navigator.sendBeacon(cfg.ajax, d)) return;
			if (window.fetch) fetch(cfg.ajax, { method: 'POST', body: d, credentials: 'same-origin', keepalive: true }).catch(function () {});
		}

		// Съществуваща сесия: лекият track.php записва страницата без да зарежда целия WordPress.
		// Всеки отговор, различен от 204 (нова сесия, грешка, блокиран адрес), минава към пълната обработка.
		if (known && cfg.fast && window.fetch) {
			fetch(cfg.fast, { method: 'POST', body: d, credentials: 'same-origin', keepalive: true })
				.then(function (r) { if (r.status !== 204) full(); })
				.catch(full);
			return;
		}
		full();
	}

	// Страници, заредени предварително от браузъра (prerender), се броят чак ако човекът наистина ги отвори.
	if (document.prerendering) {
		document.addEventListener('prerenderingchange', send, { once: true });
	} else {
		send();
	}
})();
