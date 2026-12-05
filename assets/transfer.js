/* IZOT Insights – “Transfer” tab: turns the import file field into a drop zone that shows the chosen file. */
(function () {
	'use strict';
	var input = document.getElementById('izot-pt-file');
	if (!input || input.closest('.izot-pt-drop')) {
		return;
	}
	var T = window.SI_TRANSFER_I18N || {};
	var zone = document.createElement('label');
	zone.className = 'izot-pt-drop';
	zone.setAttribute('for', 'izot-pt-file');
	zone.innerHTML = '<span class="dashicons dashicons-media-code" aria-hidden="true"></span><strong></strong><span class="izot-pt-drop-hint"></span>';
	var title = zone.querySelector('strong');
	var hint = zone.querySelector('.izot-pt-drop-hint');
	function reset() {
		zone.classList.remove('has-file');
		title.textContent = T.drop || 'Drop the .json file here';
		hint.textContent = T.or || 'or click to choose it';
	}
	function show() {
		var f = input.files && input.files[0];
		if (!f) {
			reset();
			return;
		}
		zone.classList.add('has-file');
		title.textContent = f.name;
		hint.textContent = (f.size / 1048576).toFixed(f.size > 1048576 ? 1 : 2) + ' MB';
	}
	input.parentNode.insertBefore(zone, input);
	zone.appendChild(input);
	var label = document.querySelector('label[for="izot-pt-file"].izot-pt-label');
	if (label) {
		label.removeAttribute('for');
	}
	reset();
	input.addEventListener('change', show);
	['dragenter', 'dragover'].forEach(function (ev) {
		zone.addEventListener(ev, function (e) { e.preventDefault(); zone.classList.add('is-over'); });
	});
	['dragleave', 'dragend'].forEach(function (ev) {
		zone.addEventListener(ev, function () { zone.classList.remove('is-over'); });
	});
	zone.addEventListener('drop', function (e) {
		e.preventDefault();
		zone.classList.remove('is-over');
		if (e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length) {
			input.files = e.dataTransfer.files;
			show();
		}
	});
})();
