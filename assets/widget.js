/* IZOT Insights – джаджа в таблото: превключване на периода без презареждане (изборът се помни в браузъра). */
(function () {
	var w = document.querySelector('.si-w');
	if (!w) return;
	var tabs = w.querySelectorAll('.si-w-seg button');
	var panels = w.querySelectorAll('.si-w-panel');

	function show(p, focus) {
		tabs.forEach(function (b) {
			var on = b.getAttribute('data-p') === p;
			b.setAttribute('aria-selected', on ? 'true' : 'false');
			b.tabIndex = on ? 0 : -1;
			if (on && focus) b.focus();
		});
		panels.forEach(function (el) { el.hidden = el.getAttribute('data-p') !== p; });
		try { window.localStorage.setItem('si_widget_period', p); } catch (e) {}
	}

	tabs.forEach(function (b, i) {
		b.addEventListener('click', function () { show(b.getAttribute('data-p')); });
		b.addEventListener('keydown', function (e) {
			if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return;
			var next = tabs[(i + (e.key === 'ArrowRight' ? 1 : -1) + tabs.length) % tabs.length];
			show(next.getAttribute('data-p'), true);
		});
	});

	var saved = null;
	try { saved = window.localStorage.getItem('si_widget_period'); } catch (e) {}
	show(saved && w.querySelector('.si-w-panel[data-p="' + saved + '"]') ? saved : 'today');
})();
