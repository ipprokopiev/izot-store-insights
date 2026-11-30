/* IZOT Insights – “Notify me when available” on the product page. */
jQuery(function ($) {
	$('.si-bis').each(function () {
		var box = $(this), form = box.find('form'), pid = box.data('product');
		var vform = $('form.variations_form[data-product_id="' + pid + '"]');
		var startHidden = box.prop('hidden');

		if (vform.length && startHidden) {
			vform.on('found_variation', function (e, v) {
				var out = v && !v.is_in_stock;
				box.prop('hidden', !out);
				if (out) {
					form.find('[name="variation_id"]').val(v.variation_id);
					form.find('.si-bis-msg').text('').removeClass('is-ok is-error');
					form.find('.si-bis-row').show();
				}
			});
			vform.on('reset_data hide_variation', function () { box.prop('hidden', true); });
		}

		form.on('submit', function (e) {
			e.preventDefault();
			var msg = form.find('.si-bis-msg'), btn = form.find('button[type="submit"]');
			var email = $.trim(form.find('[name="email"]').val() || '');
			if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
				msg.removeClass('is-ok').addClass('is-error').text(SI_BIS.invalid);
				form.find('[name="email"]').trigger('focus');
				return;
			}
			btn.prop('disabled', true);
			msg.removeClass('is-ok is-error').text(SI_BIS.sending);
			$.post(SI_BIS.ajax, form.serialize() + '&action=si_bis_subscribe')
				.done(function (r) {
					var ok = r && r.success;
					msg.text(r && r.data && r.data.message ? r.data.message : SI_BIS.error).addClass(ok ? 'is-ok' : 'is-error');
					if (ok) form.find('.si-bis-row').hide();
				})
				.fail(function () { msg.text(SI_BIS.error).addClass('is-error'); })
				.always(function () { btn.prop('disabled', false); });
		});
	});
});
