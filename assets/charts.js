
/* Translation: texts come from PHP (SI_I18N); without a translation the English source text stays. */
function siT(s) { return (window.SI_I18N && window.SI_I18N[s]) || s; }
/* IZOT Insights – графики без външни библиотеки: площна графика с превключване, кръгови диаграми и мини-тенденции. */
(function () {
	'use strict';

	var NS = 'http://www.w3.org/2000/svg';
	var PALETTE = ['#d92b21', '#2f6fb3', '#1f8a5b', '#c77700', '#7b4fb0', '#9aa0a6'];
	var LOCALE = document.documentElement.lang || 'bg-BG';
	var REDUCED = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
	var uid = 0;

	function svgEl(tag, attrs, parent) {
		var e = document.createElementNS(NS, tag);
		for (var k in attrs) { if (Object.prototype.hasOwnProperty.call(attrs, k)) e.setAttribute(k, attrs[k]); }
		if (parent) parent.appendChild(e);
		return e;
	}
	function div(cls, parent) {
		var d = document.createElement('div');
		d.className = cls;
		if (parent) parent.appendChild(d);
		return d;
	}
	function num(v, digits) {
		return new Intl.NumberFormat(LOCALE, { maximumFractionDigits: digits || 0 }).format(v);
	}
	function compact(v) {
		if (Math.abs(v) < 1000) return num(v, v % 1 ? 1 : 0);
		return new Intl.NumberFormat(LOCALE, { notation: 'compact', maximumFractionDigits: 1 }).format(v);
	}
	/* Кръгли деления: стъпка 1, 1.5, 2, 2.5, 3, 4, 5, 6, 8 × 10^k; при цели числа – поне 1. */
	function niceScale(v, integer) {
		if (v <= 0) return { max: 4, step: 1 };
		var raw = v / 4, p = Math.pow(10, Math.floor(Math.log10(raw))), n = raw / p;
		var steps = [1, 1.5, 2, 2.5, 3, 4, 5, 6, 8, 10], m = 10;
		for (var i = 0; i < steps.length; i++) { if (n <= steps[i]) { m = steps[i]; break; } }
		var step = m * p;
		if (integer) step = Math.max(1, Math.ceil(step));
		return { max: step * 4, step: step };
	}
	/* Гладка крива без „прескачане“ под нулата: контролните точки остават в границите на сегмента. */
	function smooth(pts) {
		if (!pts.length) return '';
		var d = 'M' + pts[0][0] + ',' + pts[0][1];
		for (var i = 0; i < pts.length - 1; i++) {
			var p0 = pts[i - 1] || pts[i], p1 = pts[i], p2 = pts[i + 1], p3 = pts[i + 2] || p2, t = 0.18;
			var lo = Math.min(p1[1], p2[1]), hi = Math.max(p1[1], p2[1]);
			var c1y = Math.max(lo, Math.min(hi, p1[1] + (p2[1] - p0[1]) * t));
			var c2y = Math.max(lo, Math.min(hi, p2[1] - (p3[1] - p1[1]) * t));
			d += ' C' + (p1[0] + (p2[0] - p0[0]) * t) + ',' + c1y + ' ' + (p2[0] - (p3[0] - p1[0]) * t) + ',' + c2y + ' ' + p2[0] + ',' + p2[1];
		}
		return d;
	}
	function gradient(svg, color, top) {
		var id = 'si-g' + (++uid);
		var defs = svgEl('defs', {}, svg);
		var g = svgEl('linearGradient', { id: id, x1: 0, y1: 0, x2: 0, y2: 1 }, defs);
		svgEl('stop', { offset: '0%', 'stop-color': color, 'stop-opacity': top }, g);
		svgEl('stop', { offset: '100%', 'stop-color': color, 'stop-opacity': 0 }, g);
		return 'url(#' + id + ')';
	}
	function animateLine(path) {
		if (REDUCED || !path.getTotalLength) return;
		var len = path.getTotalLength();
		path.style.strokeDasharray = len;
		path.style.strokeDashoffset = len;
		path.getBoundingClientRect();
		path.style.transition = 'stroke-dashoffset .9s cubic-bezier(.3,.7,.2,1)';
		path.style.strokeDashoffset = '0';
	}

	/* ---------- Голяма площна графика с превключване на показателя ---------- */
	function area(root) {
		var data;
		try { data = JSON.parse(root.getAttribute('data-chart')); } catch (e) { return; }
		var active = 0;
		root.innerHTML = '';

		var tabs = div('si-ch-tabs', root);
		tabs.setAttribute('role', 'tablist');
		data.series.forEach(function (s, i) {
			var b = document.createElement('button');
			b.type = 'button';
			b.className = 'si-ch-tab';
			b.setAttribute('role', 'tab');
			b.style.setProperty('--si-c', s.color);
			var l = document.createElement('span'); l.className = 'si-ch-tab-label'; l.textContent = s.label;
			var v = document.createElement('span'); v.className = 'si-ch-tab-value'; v.textContent = s.total || '';
			b.appendChild(l); b.appendChild(v);
			b.addEventListener('click', function () { active = i; draw(true); });
			b.addEventListener('keydown', function (e) {
				if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return;
				active = (active + (e.key === 'ArrowRight' ? 1 : -1) + data.series.length) % data.series.length;
				draw(true);
				tabs.children[active].focus();
			});
			tabs.appendChild(b);
		});

		var plot = div('si-ch-plot', root);
		var tip = div('si-ch-tip', plot);
		tip.hidden = true;

		function fmt(s, v) {
			return s.money ? num(v, 0) + ' ' + (data.currency || '') : num(v);
		}

		function draw(animate) {
			var s = data.series[active];
			Array.prototype.forEach.call(tabs.children, function (b, i) {
				b.classList.toggle('is-active', i === active);
				b.setAttribute('aria-selected', i === active ? 'true' : 'false');
				b.tabIndex = i === active ? 0 : -1;
			});
			var old = plot.querySelector('svg');
			if (old) plot.removeChild(old);

			var W = Math.max(320, plot.clientWidth), H = 280, L = 52, R = 18, T = 18, B = 34;
			var iw = W - L - R, ih = H - T - B;
			var vals = s.values, n = vals.length;
			var scale = niceScale(Math.max.apply(null, vals.concat([0])), !s.money), max = scale.max;
			var x = function (i) { return L + (n === 1 ? iw / 2 : i * iw / (n - 1)); };
			var y = function (v) { return T + ih - (v / max) * ih; };

			var svg = svgEl('svg', { width: W, height: H, viewBox: '0 0 ' + W + ' ' + H, class: 'si-ch-svg', role: 'img', 'aria-label': s.label + siT(' by day') });
			plot.insertBefore(svg, tip);

			for (var k = 0; k <= 4; k++) {
				var gv = max * k / 4, gy = y(gv);
				svgEl('line', { x1: L, x2: W - R, y1: gy, y2: gy, class: k ? 'si-ch-grid' : 'si-ch-base' }, svg);
				svgEl('text', { x: L - 10, y: gy + 4, 'text-anchor': 'end', class: 'si-ch-axis' }, svg).textContent = compact(gv);
			}
			var step = Math.max(1, Math.ceil(n / Math.max(2, Math.floor(iw / 90))));
			for (var i = 0; i < n; i += step) {
				if (n - 1 - i < step / 2 && i !== n - 1) continue;
				svgEl('text', { x: x(i), y: H - 10, 'text-anchor': i === 0 ? 'start' : 'middle', class: 'si-ch-axis' }, svg).textContent = data.labels[i].replace(/^[^,]+,\s*/, '');
			}
			if ((n - 1) % step) {
				svgEl('text', { x: x(n - 1), y: H - 10, 'text-anchor': 'end', class: 'si-ch-axis' }, svg).textContent = data.labels[n - 1].replace(/^[^,]+,\s*/, '');
			}

			var pts = vals.map(function (v, i) { return [x(i), y(v)]; });
			var line = smooth(pts);
			var fill = svgEl('path', { d: line + ' L' + x(n - 1) + ',' + (T + ih) + ' L' + x(0) + ',' + (T + ih) + ' Z', fill: gradient(svg, s.color, 0.32), class: 'si-ch-area' }, svg);
			var stroke = svgEl('path', { d: line, fill: 'none', stroke: s.color, 'stroke-width': 2.5, 'stroke-linejoin': 'round', 'stroke-linecap': 'round' }, svg);
			if (animate !== false) {
				animateLine(stroke);
				if (!REDUCED) { fill.style.opacity = 0; fill.getBoundingClientRect(); fill.style.transition = 'opacity .7s ease .2s'; fill.style.opacity = 1; }
			}

			var cross = svgEl('line', { y1: T, y2: T + ih, class: 'si-ch-cross', visibility: 'hidden' }, svg);
			var dot = svgEl('circle', { r: 5, fill: '#fff', stroke: s.color, 'stroke-width': 2.5, visibility: 'hidden' }, svg);
			var hit = svgEl('rect', { x: L, y: T, width: iw, height: ih, fill: 'transparent' }, svg);

			function show(i) {
				cross.setAttribute('x1', pts[i][0]); cross.setAttribute('x2', pts[i][0]);
				dot.setAttribute('cx', pts[i][0]); dot.setAttribute('cy', pts[i][1]);
				cross.setAttribute('visibility', 'visible'); dot.setAttribute('visibility', 'visible');
				tip.innerHTML = '';
				var d = document.createElement('span'); d.className = 'si-ch-tip-date'; d.textContent = data.labels[i];
				var v = document.createElement('strong'); v.textContent = fmt(s, vals[i]);
				var l = document.createElement('span'); l.textContent = ' ' + s.label.toLowerCase();
				tip.appendChild(d); tip.appendChild(v); tip.appendChild(l);
				tip.hidden = false;
				var left = Math.min(Math.max(pts[i][0], 80), W - 80);
				tip.style.left = left + 'px';
				tip.style.top = Math.max(pts[i][1] - 12, 40) + 'px';
			}
			function hide() {
				cross.setAttribute('visibility', 'hidden'); dot.setAttribute('visibility', 'hidden'); tip.hidden = true;
			}
			hit.addEventListener('pointermove', function (e) {
				var r = svg.getBoundingClientRect();
				var i = n === 1 ? 0 : Math.round((e.clientX - r.left - L) / (iw / (n - 1)));
				show(Math.max(0, Math.min(n - 1, i)));
			});
			hit.addEventListener('pointerleave', hide);
		}

		draw(true);
		if (window.ResizeObserver) {
			var last = plot.clientWidth, timer;
			new ResizeObserver(function () {
				if (Math.abs(plot.clientWidth - last) < 4) return;
				last = plot.clientWidth;
				clearTimeout(timer);
				timer = setTimeout(function () { draw(false); }, 120);
			}).observe(plot);
		}
	}

	/* ---------- Обща графика: посетители и страници (линии, лява ос) + поръчки (стълбове, дясна ос) ---------- */
	function combo(root) {
		var data;
		try { data = JSON.parse(root.getAttribute('data-chart')); } catch (e) { return; }
		var byKey = {};
		data.series.forEach(function (s) { byKey[s.key] = s; });
		var lines = ['visitors', 'views'].filter(function (k) { return byKey[k]; });
		var bars = byKey.orders;
		var revenue = byKey.revenue;
		var on = { visitors: true, views: true, orders: true };
		var gradId = null;
		root.innerHTML = '';

		/* Заглавия: три превключвателя + приходи като обща стойност */
		var head = div('si-cb-head', root);
		data.series.forEach(function (s) {
			var toggle = s.key !== 'revenue';
			var el = document.createElement(toggle ? 'button' : 'div');
			el.className = 'si-cb-stat' + (toggle ? ' is-toggle is-on' : '');
			el.style.setProperty('--si-c', s.color);
			if (toggle) {
				el.type = 'button';
				el.setAttribute('aria-pressed', 'true');
				el.title = siT('Show/hide on the chart');
			}
			var lab = document.createElement('span');
			lab.className = 'si-cb-label';
			lab.innerHTML = toggle ? '<i class="si-cb-sw si-cb-sw-' + (s.key === 'orders' ? 'bar' : 'line') + '"></i>' : '';
			lab.appendChild(document.createTextNode(s.label));
			var val = document.createElement('span');
			val.className = 'si-cb-value';
			val.textContent = s.total || '';
			el.appendChild(lab); el.appendChild(val);
			if (toggle) {
				el.addEventListener('click', function () {
					on[s.key] = !on[s.key];
					el.classList.toggle('is-on', on[s.key]);
					el.setAttribute('aria-pressed', on[s.key] ? 'true' : 'false');
					draw(false);
				});
			}
			head.appendChild(el);
		});

		var plot = div('si-ch-plot', root);
		var tip = div('si-ch-tip si-cb-tip', plot);
		tip.hidden = true;

		function money(v) { return num(v, 0) + ' ' + (data.currency || ''); }

		function draw(animate) {
			var old = plot.querySelector('svg');
			if (old) plot.removeChild(old);

			var hasOrders = bars && on.orders && Math.max.apply(null, bars.values.concat([0])) > 0;
			var W = Math.max(320, plot.clientWidth - 8), H = 300, L = 52, R = hasOrders ? 46 : 18, T = 18, B = 34;
			var iw = W - L - R, ih = H - T - B;
			var n = data.labels.length;
			var x = function (i) { return L + (n === 1 ? iw / 2 : i * iw / (n - 1)); };

			var leftMax = 0;
			lines.forEach(function (k) { if (on[k]) leftMax = Math.max(leftMax, Math.max.apply(null, byKey[k].values)); });
			var left = niceScale(leftMax, true);
			var right = bars ? niceScale(Math.max.apply(null, bars.values.concat([0])), true) : null;
			var yL = function (v) { return T + ih - (v / left.max) * ih; };
			var yR = function (v) { return T + ih - (v / right.max) * ih; };

			var svg = svgEl('svg', { width: W, height: H, viewBox: '0 0 ' + W + ' ' + H, class: 'si-ch-svg', role: 'img', 'aria-label': siT('Visitors, viewed pages and orders ') + (data.unit === 'hour' ? siT('by hour') : siT('by day')) });
			plot.insertBefore(svg, tip);

			// Мрежа и оси
			for (var k = 0; k <= 4; k++) {
				var gy = T + ih - ih * k / 4;
				svgEl('line', { x1: L, x2: W - R, y1: gy, y2: gy, class: k ? 'si-ch-grid' : 'si-ch-base' }, svg);
				svgEl('text', { x: L - 10, y: gy + 4, 'text-anchor': 'end', class: 'si-ch-axis' }, svg).textContent = compact(left.max * k / 4);
				if (hasOrders) {
					var rt = svgEl('text', { x: W - R + 10, y: gy + 4, 'text-anchor': 'start', class: 'si-ch-axis si-cb-axis-r' }, svg);
					rt.style.fill = bars.color;
					rt.textContent = compact(right.max * k / 4);
				}
			}
			var step = Math.max(1, Math.ceil(n / Math.max(2, Math.floor(iw / 90))));
			var short = function (i) { return data.labels[i].replace(/^[^,]+,\s*/, ''); };
			for (var i = 0; i < n; i += step) {
				if (n - 1 - i < step / 2 && i !== n - 1) continue;
				svgEl('text', { x: x(i), y: H - 10, 'text-anchor': i === 0 ? 'start' : 'middle', class: 'si-ch-axis' }, svg).textContent = short(i);
			}
			if ((n - 1) % step) {
				svgEl('text', { x: x(n - 1), y: H - 10, 'text-anchor': 'end', class: 'si-ch-axis' }, svg).textContent = short(n - 1);
			}

			// Поръчки – стълбове отзад
			var barEls = [];
			if (bars && on.orders) {
				var bw = Math.max(3, Math.min(18, iw / n * 0.5));
				bars.values.forEach(function (v, i) {
					var h = v ? Math.max(2, (v / right.max) * ih) : 0;
					var r = svgEl('rect', { x: x(i) - bw / 2, y: T + ih - h, width: bw, height: h, rx: Math.min(3, bw / 3), fill: bars.color, class: 'si-cb-bar' }, svg);
					barEls.push(r);
				});
			}

			// Линии: посетители с плътна площ, страници – само линия
			var pts = {};
			lines.forEach(function (key, li) {
				if (!on[key]) return;
				var s = byKey[key];
				pts[key] = s.values.map(function (v, i) { return [x(i), yL(v)]; });
				var path = smooth(pts[key]);
				if (li === 0) {
					svgEl('path', { d: path + ' L' + x(n - 1) + ',' + (T + ih) + ' L' + x(0) + ',' + (T + ih) + ' Z', fill: gradient(svg, s.color, 0.22) }, svg);
				}
				var stroke = svgEl('path', { d: path, fill: 'none', stroke: s.color, 'stroke-width': li === 0 ? 2.5 : 2, 'stroke-linejoin': 'round', 'stroke-linecap': 'round' }, svg);
				if (animate !== false) animateLine(stroke);
			});

			if (!on.visitors && !on.views && !(bars && on.orders)) {
				svgEl('text', { x: L + iw / 2, y: T + ih / 2, 'text-anchor': 'middle', class: 'si-ch-axis' }, svg).textContent = siT('Choose a metric above');
			}

			// Посочване: линия, точки и подсказка с всички стойности за деня
			var cross = svgEl('line', { y1: T, y2: T + ih, class: 'si-ch-cross', visibility: 'hidden' }, svg);
			var dots = {};
			Object.keys(pts).forEach(function (key) {
				dots[key] = svgEl('circle', { r: 4.5, fill: '#fff', stroke: byKey[key].color, 'stroke-width': 2.5, visibility: 'hidden' }, svg);
			});
			var hit = svgEl('rect', { x: L, y: T, width: iw, height: ih, fill: 'transparent' }, svg);

			function row(color, label, value, kind) {
				return '<span class="si-cb-row"><i class="si-cb-sw si-cb-sw-' + kind + '" style="--si-c:' + color + '"></i>' + label + '<strong>' + value + '</strong></span>';
			}
			function esc(t) { var d = document.createElement('div'); d.textContent = t; return d.innerHTML; }

			function show(i) {
				cross.setAttribute('x1', x(i)); cross.setAttribute('x2', x(i)); cross.setAttribute('visibility', 'visible');
				Object.keys(dots).forEach(function (key) {
					dots[key].setAttribute('cx', pts[key][i][0]); dots[key].setAttribute('cy', pts[key][i][1]); dots[key].setAttribute('visibility', 'visible');
				});
				barEls.forEach(function (b, j) { b.classList.toggle('is-dim', j !== i); });
				var html = '<span class="si-ch-tip-date">' + esc(data.labels[i]) + '</span>';
				lines.forEach(function (key) { if (on[key]) html += row(byKey[key].color, esc(byKey[key].label), num(byKey[key].values[i]), 'line'); });
				if (bars && on.orders) html += row(bars.color, esc(bars.label), num(bars.values[i]), 'bar');
				if (revenue) html += row(revenue.color, esc(revenue.label), money(revenue.values[i]), 'dot');
				tip.innerHTML = html;
				tip.hidden = false;
				var right = x(i) > L + iw * 0.62;
				tip.style.left = x(i) + 'px';
				tip.style.top = (T + 6) + 'px';
				tip.style.transform = right ? 'translate(calc(-100% - 14px), 0)' : 'translate(14px, 0)';
			}
			function hide() {
				cross.setAttribute('visibility', 'hidden');
				Object.keys(dots).forEach(function (key) { dots[key].setAttribute('visibility', 'hidden'); });
				barEls.forEach(function (b) { b.classList.remove('is-dim'); });
				tip.hidden = true;
			}
			hit.addEventListener('pointermove', function (e) {
				var r = svg.getBoundingClientRect();
				var i = n === 1 ? 0 : Math.round((e.clientX - r.left - L) / (iw / (n - 1)));
				show(Math.max(0, Math.min(n - 1, i)));
			});
			hit.addEventListener('pointerleave', hide);
		}

		draw(true);
		if (window.ResizeObserver) {
			var last = plot.clientWidth, timer;
			new ResizeObserver(function () {
				if (Math.abs(plot.clientWidth - last) < 4) return;
				last = plot.clientWidth;
				clearTimeout(timer);
				timer = setTimeout(function () { draw(false); }, 120);
			}).observe(plot);
		}
	}

	/* ---------- Кръгова диаграма с легенда ---------- */
	function donut(root) {
		var items;
		try { items = JSON.parse(root.getAttribute('data-donut')); } catch (e) { return; }
		var unit = root.getAttribute('data-unit') || '';
		var total = items.reduce(function (a, b) { return a + b.value; }, 0) || 1;
		root.innerHTML = '';

		var S = 168, cx = S / 2, r = 64, w = 22, C = 2 * Math.PI * r;
		var svg = svgEl('svg', { width: S, height: S, viewBox: '0 0 ' + S + ' ' + S, class: 'si-donut-svg', role: 'img' }, root);
		svgEl('circle', { cx: cx, cy: cx, r: r, fill: 'none', stroke: '#f0f0f1', 'stroke-width': w }, svg);
		var center = svgEl('text', { x: cx, y: cx - 2, 'text-anchor': 'middle', class: 'si-donut-num' }, svg);
		var sub = svgEl('text', { x: cx, y: cx + 18, 'text-anchor': 'middle', class: 'si-donut-sub' }, svg);
		function reset() { center.textContent = total < 100000 ? num(total) : compact(total); sub.textContent = unit; }
		reset();

		var legend = document.createElement('ul');
		legend.className = 'si-donut-legend';
		root.appendChild(legend);

		var offset = 0, segs = [], gap = items.length > 1 ? 2 : 0;
		items.forEach(function (it, i) {
			var frac = it.value / total, color = PALETTE[i % PALETTE.length];
			var len = Math.max(0, frac * C - gap);
			var seg = svgEl('circle', {
				cx: cx, cy: cx, r: r, fill: 'none', stroke: color, 'stroke-width': w,
				'stroke-dasharray': len + ' ' + (C - len), 'stroke-dashoffset': -offset,
				transform: 'rotate(-90 ' + cx + ' ' + cx + ')', class: 'si-donut-seg'
			}, svg);
			offset += frac * C;
			var pct = Math.round(frac * 100);
			var li = document.createElement('li');
			li.innerHTML = '<span class="si-dot"></span><span class="si-donut-label"></span><span class="si-donut-pct"></span>';
			li.querySelector('.si-dot').style.background = color;
			li.querySelector('.si-donut-label').textContent = it.label;
			li.querySelector('.si-donut-pct').textContent = pct + '%';
			li.title = num(it.value) + ' ' + unit;
			legend.appendChild(li);
			segs.push(seg);

			function on() {
				root.classList.add('is-hovering');
				seg.classList.add('is-on'); li.classList.add('is-on');
				center.textContent = pct + '%'; sub.textContent = it.label.length > 16 ? it.label.slice(0, 15) + '…' : it.label;
			}
			function off() {
				root.classList.remove('is-hovering');
				seg.classList.remove('is-on'); li.classList.remove('is-on');
				reset();
			}
			seg.addEventListener('pointerenter', on); seg.addEventListener('pointerleave', off);
			li.addEventListener('pointerenter', on); li.addEventListener('pointerleave', off);
		});

		if (!REDUCED) {
			segs.forEach(function (seg, i) {
				seg.style.opacity = 0;
				seg.getBoundingClientRect();
				seg.style.transition = 'opacity .4s ease ' + (i * 0.06) + 's';
				seg.style.opacity = '';
			});
		}
	}

	/* ---------- Мини-тенденция в картите ---------- */
	function spark(el) {
		var vals;
		try { vals = JSON.parse(el.getAttribute('data-spark')); } catch (e) { return; }
		if (!vals || vals.length < 2) return;
		var W = 120, H = 32, max = Math.max.apply(null, vals) || 1;
		var pts = vals.map(function (v, i) { return [i * W / (vals.length - 1), H - 3 - (v / max) * (H - 6)]; });
		var svg = svgEl('svg', { viewBox: '0 0 ' + W + ' ' + H, preserveAspectRatio: 'none', 'aria-hidden': 'true' }, el);
		var line = smooth(pts);
		svgEl('path', { d: line + ' L' + W + ',' + H + ' L0,' + H + ' Z', fill: gradient(svg, '#d92b21', 0.22) }, svg);
		svgEl('path', { d: line, fill: 'none', stroke: '#d92b21', 'stroke-width': 1.75, 'stroke-linecap': 'round', 'vector-effect': 'non-scaling-stroke' }, svg);
	}

	function init() {
		document.querySelectorAll('[data-chart]').forEach(function (el) {
			(el.hasAttribute('data-combo') ? combo : area)(el);
		});
		document.querySelectorAll('[data-donut]').forEach(donut);
		document.querySelectorAll('[data-spark]').forEach(spark);
	}
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
