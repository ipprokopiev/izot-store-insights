/* IZOT Insights – filament offer at checkout (from the plugin “Филаменти – предложение при поръчка” 1.1.0). */
(function ($) {
	'use strict';

	var d = window.fuData;
	if (!d) {
		return;
	}

	var SS_KEY = 'fu_dismissed';
	var $modal = null;
	var state = null;
	var loading = null;
	var lastFocus = null;
	var pendingHref = null;
	var added = false;
	var needsReload = false;

	function ssGet() {
		if (d.testMode) {
			return false;
		}
		try { return window.sessionStorage.getItem(SS_KEY) === '1'; } catch (e) { return false; }
	}
	function ssSet() {
		if (d.testMode) {
			return;
		}
		try { window.sessionStorage.setItem(SS_KEY, '1'); } catch (e) {}
	}

	function fetchState() {
		loading = $.ajax({ url: d.stateUrl, type: 'POST', dataType: 'json', cache: false })
			.then(function (r) { state = r || { show: false }; return state; },
				function () { state = { show: false }; return state; });
		return loading;
	}

	function focusables() {
		return $modal.find('a[href], button:not([disabled]), input, select, textarea, [tabindex]:not([tabindex="-1"])')
			.filter(':visible')
			.filter(function () { return this.getAttribute('tabindex') !== '-1'; });
	}

	function onKey(e) {
		if (!$modal || $modal.prop('hidden')) {
			return;
		}
		if (e.key === 'Escape' || e.key === 'Esc') {
			e.preventDefault();
			close('close');
			return;
		}
		if (e.key !== 'Tab') {
			return;
		}
		var f = focusables();
		if (!f.length) {
			e.preventDefault();
			return;
		}
		var first = f[0];
		var last = f[f.length - 1];
		var active = document.activeElement;
		if (!$.contains($modal[0], active)) {
			e.preventDefault();
			first.focus();
		} else if (e.shiftKey && active === first) {
			e.preventDefault();
			last.focus();
		} else if (!e.shiftKey && active === last) {
			e.preventDefault();
			first.focus();
		}
	}

	function setStatus(msg) {
		if ($modal) {
			$modal.find('.fu-modal__status').text(msg || '');
		}
	}

	function refreshTotals() {
		$(document.body).trigger('wc_fragment_refresh');

		var blocksStore = window.wp && window.wp.data && window.wp.data.dispatch && window.wp.data.dispatch('wc/store/cart');
		var isBlocks = $('.wp-block-woocommerce-checkout, .wp-block-woocommerce-cart').length > 0;

		if (isBlocks) {
			if (blocksStore && typeof blocksStore.invalidateResolutionForStore === 'function') {
				blocksStore.invalidateResolutionForStore();
			} else {
				needsReload = true;
			}
			return;
		}

		if (d.context === 'checkout') {
			$(document.body).trigger('update_checkout');
		} else {
			// Classic cart: let WooCommerce reload the cart table; reload as a fallback on close.
			$(document.body).trigger('wc_update_cart');
			needsReload = true;
		}
	}

	function addToCart($btn) {
		if ($btn.hasClass('is-loading') || $btn.hasClass('is-added')) {
			return;
		}
		var $label = $btn.find('.fu-add__label');
		var label = $label.text();
		$btn.addClass('is-loading').prop('disabled', true);
		$label.text(d.i18n.adding);
		setStatus('');

		$.ajax({
			url: d.addUrl,
			type: 'POST',
			dataType: 'json',
			data: { product_id: $btn.data('product-id'), quantity: 1 }
		}).done(function (r) {
			if (!r || r.error) {
				if (r && r.product_url) {
					window.location.href = r.product_url;
					return;
				}
				fail();
				return;
			}
			added = true;
			try { if (navigator.vibrate) { navigator.vibrate(10); } } catch (e) {}
			if (d.addedUrl) { $.ajax({ url: d.addedUrl, type: 'POST', dataType: 'json' }); } // statistics in IZOT Insights
			$btn.removeClass('is-loading').addClass('is-added').attr('aria-disabled', 'true');
			$label.text(d.i18n.added);
			setStatus(d.i18n.addedMsg);
			$modal.addClass('has-added');
			$modal.find('.fu-modal__continue').text(d.context === 'cart' ? d.i18n.continue : d.i18n.done);
			refreshTotals();
		}).fail(fail);

		function fail() {
			$btn.removeClass('is-loading').prop('disabled', false);
			$label.text(label);
			setStatus(d.i18n.error);
		}
	}

	function isSheet() {
		return window.matchMedia && window.matchMedia('(max-width: 640px)').matches;
	}

	/**
	 * Phone sheet: follows the finger 1:1 from where it was grabbed (pointer capture), resists being pulled up
	 * (rubber band), and on release projects the flick: past a third of its height or a fast flick → it closes
	 * down the same path, otherwise it springs back. Only starts when the sheet is scrolled to the top.
	 */
	function dragToDismiss(sheet) {
		var startY = 0, y = 0, hist = [], dragging = false, decided = false;
		sheet.addEventListener('pointerdown', function (e) {
			if (!isSheet() || e.button > 0 || sheet.scrollTop > 0 || $(e.target).closest('button, a, input').length) {
				return;
			}
			dragging = true; decided = false; startY = e.clientY; y = 0; hist = [[e.clientY, e.timeStamp]];
		});
		sheet.addEventListener('pointermove', function (e) {
			if (!dragging) {
				return;
			}
			var dy = e.clientY - startY;
			if (!decided) {
				if (Math.abs(dy) < 8) { return; }           // small hysteresis before committing to the drag
				if (dy < 0) { dragging = false; return; }   // an upward move is a scroll, not a drag
				decided = true;
				if (sheet.setPointerCapture) { try { sheet.setPointerCapture(e.pointerId); } catch (x) {} }
				sheet.style.transition = 'none';
			}
			y = dy > 0 ? dy : -(-dy * 60) / (60 + -dy * 0.55);
			sheet.style.transform = 'translateY(' + y + 'px)';
			hist.push([e.clientY, e.timeStamp]);
			if (hist.length > 5) { hist.shift(); }
		});
		function end() {
			if (!dragging) {
				return;
			}
			dragging = false;
			if (!decided) {
				return;
			}
			var a = hist[0], b = hist[hist.length - 1];
			var v = b && a && b[1] > a[1] ? (b[0] - a[0]) / (b[1] - a[1]) * 1000 : 0; // px/s
			var projected = y + (v / 1000) * 0.998 / (1 - 0.998);                     // where the flick would land
			sheet.style.transition = '';
			if (projected > sheet.offsetHeight / 3 || v > 900) {
				sheet.style.transform = 'translateY(100%)';
				close('close');
			} else {
				sheet.style.transform = '';
			}
		}
		sheet.addEventListener('pointerup', end);
		sheet.addEventListener('pointercancel', end);
	}

	function build(html) {
		if ($modal) {
			$modal.remove();
		}
		$modal = $(html).appendTo(document.body);

		// Safety net: if a lazy-load script still rewrote the images, restore the real source.
		$modal.find('img').each(function () {
			var real = this.getAttribute('data-src') || this.getAttribute('data-lazy-src') || this.getAttribute('data-wood-src');
			if (real && this.getAttribute('src') !== real) {
				this.setAttribute('src', real);
				var set = this.getAttribute('data-srcset') || this.getAttribute('data-lazy-srcset');
				if (set) { this.setAttribute('srcset', set); }
			}
			this.classList.remove('wd-lazy-load', 'lazyload', 'lazy');
		});

		var dialog = $modal.find('.fu-modal__dialog')[0];
		if (dialog) {
			$('<div class="fu-grab" aria-hidden="true"></div>').prependTo(dialog);
			dragToDismiss(dialog);
		}

		$modal.on('click', '[data-fu-dismiss]', function (e) {
			e.preventDefault();
			close($(this).hasClass('fu-modal__continue') ? 'continue' : 'close');
		});
		$modal.on('click', '.fu-add[data-product-id]', function (e) {
			e.preventDefault();
			addToCart($(this));
		});
	}

	function open() {
		if (!state || !state.show || !state.html) {
			return false;
		}
		build(state.html);
		added = false;
		needsReload = false;
		lastFocus = document.activeElement;

		$modal.prop('hidden', false);
		$('html').addClass('fu-modal-open');
		window.requestAnimationFrame(function () {
			$modal.addClass('is-open');
			var target = $modal.find('.fu-add').first();
			(target.length ? target : $modal.find('.fu-modal__dialog'))[0].focus();
		});
		$(document).on('keydown.fu', onKey);
		return true;
	}

	function close(action) {
		if (!$modal) {
			return;
		}
		$(document).off('keydown.fu');
		var $m = $modal;
		$m.addClass('is-closing').removeClass('is-open');
		$m.find('.fu-modal__dialog').css('transform', '');
		$('html').removeClass('fu-modal-open');
		window.setTimeout(function () { $m.prop('hidden', true).removeClass('is-closing'); }, 360);

		if (!added) {
			ssSet();
			$.ajax({ url: d.dismissUrl, type: 'POST', dataType: 'json' });
		}
		// Don't show again on this page.
		state = { show: false };

		if (lastFocus && typeof lastFocus.focus === 'function') {
			try { lastFocus.focus(); } catch (e) {}
		}

		if (action === 'continue' && d.context === 'cart') {
			window.location.href = pendingHref || d.checkoutUrl;
			return;
		}
		pendingHref = null;
		if (added && needsReload) {
			window.location.reload();
		}
	}

	/* ---------------- Checkout page: open on arrival ---------------- */
	if (d.context === 'checkout') {
		$(function () {
			if (ssGet()) {
				return;
			}
			fetchState().then(function (r) {
				if (r.show) {
					window.setTimeout(open, 400);
				}
			});
		});
	}

	/* ---------------- Cart page: intercept "Proceed to checkout" ---------------- */
	if (d.context === 'cart') {
		$(function () {
			if (!ssGet()) {
				fetchState();
			}
		});
		$(document.body).on('updated_cart_totals updated_wc_div removed_from_cart', function () {
			if (!ssGet()) {
				fetchState();
			}
		});

		$(document).on('click', '.checkout-button, .wc-proceed-to-checkout a, a.wc-block-cart__submit-button', function (e) {
			if (ssGet()) {
				return;
			}
			var href = this.href || d.checkoutUrl;

			if (state && !state.show) {
				return; // Nothing to offer → normal navigation.
			}
			e.preventDefault();
			e.stopPropagation();
			pendingHref = href;

			var go = function (r) {
				if (!(r && r.show && open())) {
					window.location.href = href;
				}
			};
			if (state) {
				go(state);
			} else {
				(loading || fetchState()).then(go);
			}
		});
	}
})(jQuery);
