
/* Translation: texts come from PHP (SI_I18N); without a translation the English source text stays. */
function siT(s) { return (window.SI_I18N && window.SI_I18N[s]) || s; }
/* IZOT Insights – редактор на имейли: вмъкване на полета, включване/изключване на стъпки и преглед. */
(function () {
	var cfg = window.SI_ADMIN || {};
	var BLOCKS = /^\{(cart_items|recover_button|coupon_block)\}$/;

	function editor(id) {
		var ed = window.tinymce && window.tinymce.get(id);
		return ed && !ed.isHidden() ? ed : null;
	}

	function insert(id, token) {
		var block = BLOCKS.test(token);
		var ed = editor(id);
		if (ed) {
			ed.focus();
			ed.execCommand('mceInsertContent', false, block ? '<p>' + token + '</p>' : token);
			return;
		}
		var ta = document.getElementById(id);
		if (!ta) return;
		var start = ta.selectionStart || 0, end = ta.selectionEnd || 0;
		var text = block ? '\n\n' + token + '\n\n' : token;
		ta.value = ta.value.slice(0, start) + text + ta.value.slice(end);
		ta.focus();
		ta.selectionStart = ta.selectionEnd = start + text.length;
	}

	function body(step) {
		var id = 'si_body_' + step, ed = editor(id);
		if (ed) return ed.getContent();
		var ta = document.getElementById(id);
		return ta ? ta.value : '';
	}

	function field(box, name) {
		var el = box.querySelector('[data-field="' + name + '"]');
		return el ? el.value : '';
	}

	/* Купон: показваме само полетата, които имат смисъл за избрания вид. */
	function syncCoupon(select) {
		var box = select.closest('.si-step');
		var type = select.value;
		box.querySelector('.si-amount').classList.toggle('is-hidden', type === 'none' || type === 'free_shipping');
		box.querySelector('.si-days').classList.toggle('is-hidden', type === 'none');
		var unit = box.querySelector('.si-unit');
		if (unit) unit.textContent = type === 'percent' ? '%' : (cfg.currency || '');
	}

	var modal = document.querySelector('.si-modal');
	var lastTrigger = null;

	function closeModal() {
		if (!modal || modal.hidden) return;
		modal.hidden = true;
		modal.querySelector('.si-modal-frame').srcdoc = '';
		if (lastTrigger) lastTrigger.focus();
	}

	function preview(btn) {
		var box = btn.closest('.si-step');
		var data = new FormData();
		data.append('action', 'si_preview');
		data.append('_ajax_nonce', cfg.nonce);
		['subject', 'heading', 'coupon_type', 'coupon_amount', 'coupon_days'].forEach(function (n) {
			data.append(n, field(box, n));
		});
		data.append('body', body(btn.getAttribute('data-step')));

		var label = btn.textContent;
		btn.disabled = true;
		btn.textContent = siT('Preparing…');
		lastTrigger = btn;

		fetch(cfg.ajax, { method: 'POST', body: data, credentials: 'same-origin' })
			.then(function (r) { return r.json(); })
			.then(function (res) {
				if (!res || !res.success) throw new Error('preview');
				modal.querySelector('.si-modal-subject').textContent = siT('Subject: ') + res.data.subject;
				modal.querySelector('.si-modal-frame').srcdoc = res.data.html;
				modal.hidden = false;
				modal.querySelector('.si-modal-close').focus();
			})
			.catch(function () {
				window.alert(siT('The preview could not be loaded. Check your connection and try again.'));
			})
			.then(function () {
				btn.disabled = false;
				btn.textContent = label;
			});
	}

	document.addEventListener('click', function (e) {
		var chip = e.target.closest('[data-si-insert]');
		if (chip) {
			e.preventDefault();
			insert(chip.getAttribute('data-target'), chip.getAttribute('data-si-insert'));
			return;
		}
		var pv = e.target.closest('.si-preview');
		if (pv) {
			e.preventDefault();
			preview(pv);
			return;
		}
		if (e.target.closest('.si-modal-close') || e.target === modal) closeModal();
	});

	document.addEventListener('keydown', function (e) {
		if (e.key === 'Escape') closeModal();
	});

	document.addEventListener('change', function (e) {
		if (e.target.classList.contains('si-step-toggle')) {
			e.target.closest('.si-step').classList.toggle('is-off', !e.target.checked);
		}
		if (e.target.matches('[data-field="coupon_type"]')) syncCoupon(e.target);
	});

	document.querySelectorAll('[data-field="coupon_type"]').forEach(syncCoupon);
})();

/* „На живо“: автоматично обновяване, докато табът е отворен и видим. */
(function () {
	var live = document.querySelector('.si-live[data-refresh]');
	if (!live) return;
	var sec = parseInt(live.getAttribute('data-refresh'), 10) || 30;
	setInterval(function () {
		if (document.visibilityState === 'visible') window.location.reload();
	}, sec * 1000);
})();

/* Блокиране: търсене на държави, „само избраните“, брояч и „Добави моя IP“. */
(function () {
	var box = document.querySelector('.si-countries');
	if (!box) return;
	var search = document.querySelector('.si-country-search');
	var only = document.querySelector('.si-country-only');
	var count = document.querySelector('.si-country-count');
	var items = Array.prototype.slice.call(box.querySelectorAll('label'));

	function refresh() {
		var q = (search.value || '').trim().toLowerCase();
		var n = 0;
		items.forEach(function (l) {
			var on = l.querySelector('input').checked;
			if (on) n++;
			l.classList.toggle('is-on', on);
			l.hidden = (q && l.getAttribute('data-name').indexOf(q) === -1) || (only.checked && !on);
		});
		count.textContent = n ? siT('Selected: ') + n : siT('No countries selected');
	}
	search.addEventListener('input', refresh);
	only.addEventListener('change', refresh);
	box.addEventListener('change', refresh);
	search.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); });
	refresh();

	var add = document.querySelector('.si-add-my-ip');
	if (add) {
		add.addEventListener('click', function () {
			var ta = document.querySelector('.si-allow-ips');
			var ip = add.getAttribute('data-ip');
			if (ta.value.split(/\n/).some(function (l) { return l.replace(/#.*/, '').trim() === ip; })) return;
			ta.value = (ta.value.trim() ? ta.value.trim() + '\n' : '') + ip + siT(' # my IP');
			add.disabled = true;
			add.textContent = siT('Added – press “Save”');
		});
	}
})();

/* Падащите списъци с държави (филтър и избор за пътя): търсене, затваряне при клик навън/Escape; избор „на страница“. */
(function () {
	document.querySelectorAll('.si-cc').forEach(function (dd) {
		var search = dd.querySelector('.si-cc-search');
		var labels = Array.prototype.slice.call(dd.querySelectorAll('.si-cc-list label'));
		dd.addEventListener('toggle', function () {
			if (dd.open) {
				document.querySelectorAll('.si-cc[open]').forEach(function (o) { if (o !== dd) o.open = false; });
				if (search) setTimeout(function () { search.focus(); }, 30);
			}
		});
		if (search) {
			search.addEventListener('input', function () {
				var q = search.value.trim().toLowerCase();
				labels.forEach(function (l) { l.hidden = q && l.getAttribute('data-name').indexOf(q) === -1; });
			});
			search.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); });
		}
		document.addEventListener('click', function (e) { if (dd.open && !dd.contains(e.target)) dd.open = false; });
		document.addEventListener('keydown', function (e) {
			if (e.key === 'Escape' && dd.open) { dd.open = false; dd.querySelector('summary').focus(); }
		});
	});
	document.querySelectorAll('.si-per-select').forEach(function (sel) {
		sel.addEventListener('change', function () { window.location.href = sel.value; });
	});
})();

/* Път на клиента: разгъване под реда на количката. */
(function () {
	document.addEventListener('click', function (e) {
		var btn = e.target.closest('.si-journey-btn');
		if (!btn) return;
		var row = document.getElementById(btn.getAttribute('aria-controls'));
		if (!row) return;
		var open = btn.getAttribute('aria-expanded') !== 'true';
		btn.setAttribute('aria-expanded', open ? 'true' : 'false');
		row.hidden = !open;
		btn.closest('tr').classList.toggle('is-open', open);
	});
})();

/* Качване на JSON ключа: избор или влачене, проверка още в браузъра. */
(function () {
	document.querySelectorAll('.si-drop').forEach(function (zone) {
		var input = zone.querySelector('input[type="file"]');
		var status = zone.querySelector('.si-drop-status');
		var form = zone.closest('form');
		var paste = form ? form.querySelector('#si-gsc-key') : null;
		var title = zone.querySelector('.si-drop-title');
		var original = title ? title.textContent : '';
		var submit = form ? form.querySelector('[type="submit"]') : null;
		var action = submit ? (submit.value || submit.textContent) : siT('Save');

		function setState(state, text) {
			zone.classList.remove('is-ok', 'is-bad');
			if (state) zone.classList.add(state);
			status.textContent = text || '';
			if (title) {
				title.textContent = state === 'is-ok' ? siT('File ready – press “') + action + '“' : (state === 'is-bad' ? siT('Choose another file') : original);
			}
		}

		function check() {
			var f = input.files && input.files[0];
			if (!f) { setState('', ''); return; }
			if (/\.zip$/i.test(f.name)) {
				setState('is-bad', f.name + siT(' is a ZIP archive (probably the plugin itself), not the Google key. You need a small .json file (about 2 KB) from Google Cloud → Service Accounts → Keys.'));
				return;
			}
			if (f.size > 20480) { setState('is-bad', f.name + siT(': the file is ') + Math.round(f.size / 1024) + siT(' KB – the Google key is about 2 KB. Another file was probably chosen.')); return; }
			var reader = new FileReader();
			reader.onload = function () {
				try {
					var j = JSON.parse(reader.result);
					if (j.type !== 'service_account' || !j.client_email || !j.private_key) throw new Error('not-key');
					setState('is-ok', '✓ ' + f.name + ' – ' + j.client_email);
					if (paste) paste.value = '';
				} catch (e) {
					setState('is-bad', f.name + siT(': this is not a service account JSON key. Download it from “Keys → Add key → Create new key → JSON”.'));
				}
			};
			reader.onerror = function () { setState('is-bad', siT('The file cannot be read.')); };
			reader.readAsText(f);
		}

		input.addEventListener('change', check);
		['dragenter', 'dragover'].forEach(function (ev) {
			zone.addEventListener(ev, function (e) { e.preventDefault(); zone.classList.add('is-drag'); });
		});
		['dragleave', 'drop'].forEach(function (ev) {
			zone.addEventListener(ev, function (e) { e.preventDefault(); zone.classList.remove('is-drag'); });
		});
		zone.addEventListener('drop', function (e) {
			if (e.dataTransfer && e.dataTransfer.files.length) {
				input.files = e.dataTransfer.files;
				check();
			}
		});
		if (form) {
			form.addEventListener('submit', function (e) {
				if (zone.classList.contains('is-bad')) {
					e.preventDefault();
					zone.focus();
					zone.scrollIntoView({ block: 'center' });
				}
			});
		}
	});
})();

/* Незапазени промени: бележка до бутона „Запази“ и предупреждение при напускане на страницата. */
(function () {
	var forms = document.querySelectorAll('form.si-track-dirty');
	if (!forms.length) return;
	var dirty = false;

	function mark(form) {
		if (dirty) return;
		dirty = true;
		var bar = form.querySelector('.si-savebar');
		if (bar) {
			bar.classList.add('is-dirty');
			var note = bar.querySelector('.si-dirty-note');
			if (note) note.textContent = siT('You have unsaved changes');
		}
	}

	forms.forEach(function (form) {
		form.addEventListener('input', function () { mark(form); });
		form.addEventListener('change', function () { mark(form); });
		form.addEventListener('submit', function () { dirty = false; });
	});

	// Визуалният редактор (TinyMCE) не изпраща input към формата – следим го отделно.
	if (window.tinymce && window.tinymce.on) {
		window.tinymce.on('AddEditor', function (e) {
			e.editor.on('input change undo redo', function () {
				var form = document.getElementById(e.editor.id) && document.getElementById(e.editor.id).form;
				if (form && form.classList.contains('si-track-dirty')) mark(form);
			});
		});
	}

	window.addEventListener('beforeunload', function (e) {
		if (!dirty) return;
		e.preventDefault();
		e.returnValue = '';
	});
})();

/* Навигация: на тесен екран активният раздел се превърта в полезрението. */
/* Keep the current report in the main row. Without JS the row still scrolls. */
(function () {
	const nav = document.querySelector('.si-app .si-nav');
	if (!nav || !window.ResizeObserver) return;
	const row = nav.querySelector('ul');
	const items = Array.from(row.children);
	const current = row.querySelector('[aria-current="page"]')?.parentElement;
	const more = document.createElement('details');
	more.className = 'si-overflow';
	more.innerHTML = '<summary><span class="dashicons dashicons-ellipsis" aria-hidden="true"></span><span></span></summary><ul></ul>';
	const summary = more.querySelector('summary'), menu = more.querySelector('ul');
	summary.lastElementChild.textContent = nav.dataset.more || 'More';
	nav.appendChild(more);
	nav.classList.add('si-fit');
	function layout() {
		const focused = nav.contains(document.activeElement) ? document.activeElement : null;
		more.open = false;
		more.hidden = false;
		row.append(...items);
		const gap = parseFloat(getComputedStyle(row).columnGap) || 0;
		const widths = items.map(el => el.getBoundingClientRect().width + gap);
		let available = row.clientWidth;
		let hasSpace = true;
		if (widths.reduce((sum,w)=>sum+w,0)-gap <= available + more.offsetWidth + 4) {
			more.hidden = true;
		} else {
			if (current) {
				// Reserve space for the selected report before fitting the other links.
				available -= widths[items.indexOf(current)];
			}
			items.forEach((item,i)=>{
				if (item === current) return;
				if (hasSpace && widths[i] <= available) {
					available -= widths[i];
				} else {
					hasSpace = false;
					menu.appendChild(item);
				}
			});
		}
		if (focused) {
			const target = menu.contains(focused) ? summary : (focused === summary && more.hidden ? row.querySelector('a') : focused);
			target?.focus({preventScroll:true});
		}
	}
	function close(e) { if (!more.contains(e.target)) more.open = false; }
	document.addEventListener('pointerdown',close);
	document.addEventListener('focusin',close);
	more.addEventListener('keydown',e=>{
		if (e.key === 'Escape') { e.preventDefault(); more.open=false; summary.focus(); }
	});
	more.addEventListener('toggle',()=>{
		if (more.open) menu.style.maxHeight = Math.max(130,innerHeight-summary.getBoundingClientRect().bottom-28)+'px';
	});
	let lastWidth;
	new ResizeObserver(([entry])=>{
		if (lastWidth !== entry.contentRect.width) { lastWidth=entry.contentRect.width; layout(); }
	}).observe(nav);
	layout();
	if (document.fonts) document.fonts.ready.then(layout);
})();

/* Back-in-stock form: colour pickers, ready-made styles, live preview (colours and texts), readability check. */
(function ($) {
	var box = document.getElementById('si-bis-preview');
	if (!box || !$) return;
	var inputs = $('.si-color');
	var form = inputs.closest('form');
	var hasPicker = !!$.fn.wpColorPicker;
	var HEX = /^#([0-9a-f]{3}|[0-9a-f]{6})$/i;

	function lum(hex) {
		hex = hex.replace('#', '');
		if (hex.length === 3) hex = hex.replace(/(.)/g, '$1$1');
		var c = [0, 2, 4].map(function (i) {
			var v = parseInt(hex.substr(i, 2), 16) / 255;
			return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4);
		});
		return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2];
	}
	function contrast(a, b) {
		var x = lum(a), y = lum(b);
		return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05);
	}

	function sync() {
		var ownBtn = false, vals = {};
		inputs.each(function () {
			var v = $.trim($(this).val()), name = $(this).data('var');
			vals[this.name] = v;
			if (v && HEX.test(v)) { box.style.setProperty(name, v); } else { box.style.removeProperty(name); }
			if ((name === '--si-bis-btn-bg' || name === '--si-bis-btn-text') && HEX.test(v)) ownBtn = true;
		});
		box.classList.toggle('has-btn', ownBtn);
		var bg = vals['si[bis_btn_bg]'] || '', fg = vals['si[bis_btn_text]'] || '#ffffff';
		$('.si-contrast').prop('hidden', !(HEX.test(bg) && HEX.test(fg) && contrast(bg, fg) < 3));
	}
	function dirty() { if (form[0]) form[0].dispatchEvent(new Event('change', { bubbles: true })); } // native event – the unsaved-changes check listens for it

	function setColor(input, value) {
		var $i = $(input);
		if (hasPicker && $i.closest('.wp-picker-container').length) {
			if (value) {
				$i.wpColorPicker('color', value);
			} else {
				$i.val('');
				$i.closest('.wp-picker-container').find('.wp-color-result').css('background-color', '');
			}
		} else {
			$i.val(value);
		}
	}

	if (hasPicker) {
		inputs.wpColorPicker({
			palettes: ['#ffffff', '#f8f9fa', '#e4e6ea', '#1d2327', '#d92b21', '#fff4f3', '#2271b1', '#1f8a5b'],
			change: function (e, ui) { $(this).val(ui.color.toString()); sync(); dirty(); },
			clear: function () { setTimeout(function () { sync(); dirty(); }, 0); }
		});
	} else {
		// Without the WordPress colour picker: only valid colours are accepted.
		inputs.on('input change', sync).on('blur', function () {
			var v = $.trim(this.value);
			if (v && v.charAt(0) !== '#') v = '#' + v;
			this.value = HEX.test(v) ? v : '';
			sync();
		});
	}

	// Ready-made styles.
	$('.si-preset').on('click', function () {
		var data = $(this).data('preset') || {};
		inputs.each(function () {
			var key = this.name.replace(/^si\[|\]$/g, '');
			if (Object.prototype.hasOwnProperty.call(data, key)) setColor(this, data[key]);
		});
		$('.si-preset').removeClass('is-on');
		$(this).addClass('is-on');
		sync();
		dirty();
	});

	// Rounded corners.
	$('.si-bis-radius').on('input', function () {
		box.style.setProperty('--si-bis-radius', this.value + 'px');
		$('.si-bis-radius-val').text(this.value + ' px');
	});

	// Texts above the form → preview.
	$('[data-live-src]').on('input', function () {
		var key = $(this).data('live-src'), v = this.value;
		var el = $(box).find('[data-live="' + key + '"]');
		el.text(v);
		if (key === 'bis_note') el.prop('hidden', !$.trim(v));
	});

	sync();
})(window.jQuery);

/* Keywords page: filter the table, hide brand searches, highlight the current section in the sub-menu. */
(function () {
	var table = document.querySelector('.si-kw-table');
	if (table) {
		var rows = Array.prototype.slice.call(table.querySelectorAll('tbody tr'));
		var input = document.querySelector('.si-kw-filter');
		var brand = document.querySelector('.si-kw-nobrand');
		var count = document.querySelector('.si-kw-count');
		var empty = document.querySelector('.si-kw-empty');
		var apply = function () {
			var q = input ? input.value.trim().toLowerCase() : '';
			var nob = brand && brand.checked, shown = 0;
			rows.forEach(function (r) {
				var ok = (!q || r.getAttribute('data-q').indexOf(q) !== -1) && !(nob && r.getAttribute('data-brand') === '1');
				r.hidden = !ok;
				if (ok) shown++;
			});
			if (count) count.textContent = shown + ' / ' + rows.length;
			if (empty) empty.hidden = shown > 0;
		};
		if (input) input.addEventListener('input', apply);
		if (brand) brand.addEventListener('change', apply);
		apply();
	}

	var nav = document.querySelector('.si-subnav');
	if (nav && 'IntersectionObserver' in window) {
		var links = {};
		nav.querySelectorAll('a[href^="#"]').forEach(function (a) { links[a.getAttribute('href').slice(1)] = a; });
		var obs = new IntersectionObserver(function (entries) {
			entries.forEach(function (e) {
				if (!e.isIntersecting || !links[e.target.id]) return;
				Object.keys(links).forEach(function (k) { links[k].classList.toggle('is-current', k === e.target.id); });
			});
		}, { rootMargin: '-120px 0px -60% 0px' });
		Object.keys(links).forEach(function (id) { var el = document.getElementById(id); if (el) obs.observe(el); });
	}
})();

/* Long explanations: one line with “More” – the full text when needed. */
(function () {
	document.querySelectorAll('.si-lead, .si-kw-head > p.si-muted, .si-alerts > p.si-muted, #si-ai-bulk .si-kw-head p').forEach(function (p) {
		if (p.textContent.trim().length < 150 || p.querySelector('a, button, input, select')) return;
		p.classList.add('si-clamp');
		var b = document.createElement('button');
		b.type = 'button';
		b.className = 'button-link si-more';
		b.textContent = siT('More');
		b.setAttribute('aria-expanded', 'false');
		b.addEventListener('click', function () {
			var open = p.classList.toggle('is-open');
			b.textContent = open ? siT('Less') : siT('More');
			b.setAttribute('aria-expanded', open ? 'true' : 'false');
		});
		p.insertAdjacentElement('afterend', b);
	});
})();

/* ---------- Sections as tabs: only the chosen part of a long page is shown (less scrolling). ---------- */
(function () {
	var main = document.querySelector('.si-main');
	if (!main || document.querySelector('.si-settings-layout')) return;
	var page = (new URLSearchParams(location.search).get('tab')) || 'overview';
	var groups = [], pre = [];

	var subnav = main.querySelector(':scope > .si-subnav');
	if (subnav) {
		// Pages that already list their sections (Keywords, AI visibility): the list becomes the tabs.
		subnav.querySelectorAll('a[href^="#"]').forEach(function (a) {
			var el = document.getElementById(a.getAttribute('href').slice(1));
			if (el) groups.push({ title: a.textContent.trim(), els: [el], id: el.id });
		});
		subnav.remove();
	} else {
		// Other pages: a new section starts at each heading (or a part marked data-si-tab); what comes before stays always visible.
		var cur = null;
		Array.prototype.forEach.call(main.children, function (el) {
			if (el.matches('.si-toolbar, .notice, .si-nav, .si-update, .si-header, .wp-header-end, script, style')) return;
			// A heading anywhere inside (e.g. the first of two panels side by side) starts a section; panel sub-titles (h3) do not.
			var h = el.matches('h2') ? el : (el.matches('section, div, form') && !el.matches('.si-cards, .si-chart-panel, .si-onboard, .si-table-wrap, .si-sales-controls') ? el.querySelector('h2') : null);
			var title = el.getAttribute('data-si-tab') || (h ? h.textContent.trim() : '');
			if (title) {
				cur = { title: title, els: [el], id: el.id || '', def: el.hasAttribute('data-si-default') };
				groups.push(cur);
			} else if (cur) {
				cur.els.push(el);
			} else {
				pre.push(el);
			}
		});
	}
	if (groups.length < 2) return;

	var nav = document.createElement('nav');
	nav.className = 'si-subtabs';
	nav.setAttribute('role', 'tablist');
	var key = 'si_subtab_' + page;
	groups.forEach(function (g, i) {
		var b = document.createElement('button');
		b.type = 'button';
		b.setAttribute('role', 'tab');
		b.textContent = g.title.replace(/\s*\(.*\)\s*$/, '').slice(0, 42);
		b.title = g.title;
		b.addEventListener('click', function () { show(i, true); });
		g.btn = b;
		nav.appendChild(b);
	});
	var first = groups[0].els[0];
	first.parentNode.insertBefore(nav, first);

	function show(i, remember) {
		groups.forEach(function (g, j) {
			g.els.forEach(function (el) { el.hidden = j !== i; el.classList.toggle('si-tabpane', true); });
			g.btn.setAttribute('aria-selected', j === i ? 'true' : 'false');
			g.btn.classList.toggle('is-current', j === i);
		});
		if (remember) { try { localStorage.setItem(key, groups[i].title); } catch (e) {} }
	}
	function byHash() {
		if (!location.hash) return -1;
		var t = document.getElementById(location.hash.slice(1));
		if (!t) return -1;
		for (var i = 0; i < groups.length; i++) {
			if (groups[i].els.some(function (el) { return el === t || el.contains(t); })) return i;
		}
		return -1;
	}
	var start = byHash();
	if (start < 0) {
		var saved = null;
		try { saved = localStorage.getItem(key); } catch (e) {}
		groups.forEach(function (g, i) { if (start < 0 && saved && g.title === saved) start = i; });
	}
	if (start < 0) groups.forEach(function (g, i) { if (start < 0 && g.def) start = i; });
	show(start < 0 ? 0 : start, false);
	window.addEventListener('hashchange', function () { var i = byHash(); if (i > -1) show(i, true); });
	// Links to a part of the page (e.g. “opens the list for that product”) open its tab.
	main.addEventListener('click', function (e) {
		var a = e.target.closest('a[href*="#"]');
		if (!a || a.pathname !== location.pathname) return;
		var t = document.getElementById(a.hash.slice(1));
		groups.forEach(function (g, i) { if (t && g.els.some(function (el) { return el === t || el.contains(t); })) show(i, true); });
	});
})();

/* ---------- Tables: sort by a click on a column, first 10 rows with “Show all”. ---------- */
(function () {
	function val(td) {
		var t = (td.getAttribute('data-sort') || td.textContent || '').trim();
		var n = t.replace(/[\s\u00A0\u202F]/g, '').replace(/[^\d,.\-−]/g, '').replace('−', '-');
		if (n && /\d/.test(n) && /^[\-]?[\d.,]+$/.test(n) && t.replace(/[\s\u00A0\u202F]/g, '').length - n.length < 6) {
			n = /,\d{1,2}$/.test(n) ? n.replace(/\./g, '').replace(',', '.') : n.replace(/,/g, '');
			var f = parseFloat(n);
			if (!isNaN(f)) return f;
		}
		return t.toLowerCase();
	}
	document.querySelectorAll('.si-table').forEach(function (table) {
		var tbody = table.tBodies[0];
		if (!tbody || tbody.querySelector('.si-subrow, td[colspan]')) return;
		var rows = Array.prototype.slice.call(tbody.rows);
		var LIMIT = 10, open = false, more = null;
		var filtered = table.classList.contains('si-kw-table'); // has its own filter
		function apply() {
			if (filtered) return;
			Array.prototype.forEach.call(tbody.rows, function (r, i) { r.hidden = !open && i >= LIMIT; });
		}
		if (rows.length > LIMIT + 2 && !filtered) {
			more = document.createElement('button');
			more.type = 'button';
			more.className = 'button si-showall';
			var label = function () { more.textContent = open ? siT('Show less') : siT('Show all') + ' (' + rows.length + ')'; };
			label();
			more.addEventListener('click', function () { open = !open; label(); apply(); if (!open) table.scrollIntoView({ block: 'nearest' }); });
			(table.closest('.si-table-wrap') || table).insertAdjacentElement('afterend', more);
			apply();
		}
		if (rows.length < 3) return;
		Array.prototype.forEach.call(table.tHead ? table.tHead.rows[0].cells : [], function (th, col) {
			if (!th.textContent.trim()) return;
			th.classList.add('si-sortable');
			th.tabIndex = 0;
			th.setAttribute('aria-sort', 'none');
			var go = function () {
				var dir = th.getAttribute('aria-sort') === 'descending' ? 1 : -1; // first click: largest first
				Array.prototype.forEach.call(th.parentNode.cells, function (c) { if (c !== th && c.hasAttribute('aria-sort')) c.setAttribute('aria-sort', 'none'); });
				th.setAttribute('aria-sort', dir === -1 ? 'descending' : 'ascending');
				var sorted = Array.prototype.slice.call(tbody.rows).sort(function (a, b) {
					var x = val(a.cells[col]), y = val(b.cells[col]);
					var nx = typeof x === 'number', ny = typeof y === 'number';
					if (nx && ny) return dir === -1 ? y - x : x - y;
					if (nx !== ny) return nx ? -1 : 1; // numbers before empty cells and text
					return dir === -1 ? String(y).localeCompare(String(x), 'bg') : String(x).localeCompare(String(y), 'bg');
				});
				sorted.forEach(function (r) { tbody.appendChild(r); });
				apply();
			};
			th.addEventListener('click', go);
			th.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); go(); } });
		});
	});
})();

/* Run the native WordPress updater without leaving the report. */
(function () {
	const button = document.querySelector('.si-app .si-install-update');
	if (!button) return;
	const status = button.parentElement.querySelector('.si-update-feedback');
	const fallback = button.parentElement.querySelector('.si-update-fallback');
	const cfg = button.dataset;
	const label = button.textContent;
	button.addEventListener('click', async () => {
		if (button.disabled) return;
		button.disabled = true;
		button.textContent = cfg.progress;
		status.textContent = cfg.progress;
		fallback.hidden = true;
		try {
			const res = await fetch(window.ajaxurl, {
				method: 'POST', credentials: 'same-origin',
				body: new URLSearchParams({action:'update-plugin', plugin:cfg.plugin, slug:cfg.slug, _ajax_nonce:cfg.nonce})
			});
			const result = await res.json();
			if (!res.ok || !result.success || result.data?.plugin !== cfg.plugin) {
				status.textContent = result?.data?.errorMessage || cfg.failed;
				fallback.hidden = result?.data?.errorCode !== 'unable_to_connect_to_filesystem';
				button.disabled = false;
				button.textContent = label;
				return;
			}
			window.location.assign(cfg.return);
		} catch (error) {
			status.textContent = cfg.failed;
			button.disabled = false;
			button.textContent = label;
		}
	});
})();
