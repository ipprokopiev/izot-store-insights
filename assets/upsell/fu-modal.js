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
		$modal.removeClass('is-open');
		$('html').removeClass('fu-modal-open');
		var $m = $modal;
		window.setTimeout(function () { $m.prop('hidden', true); }, 200);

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
