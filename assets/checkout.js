/* Store Insights – запазва имейла от касата, за да може да се изпрати напомняне. Работи с класическата и с блоковата каса. */
(function () {
	var cfg = window.SI_CHECKOUT || {};
	if (!cfg.ajax) return;
	var last = '';
	var emailIds = ['billing_email', 'email'];
	var nameIds = ['billing_first_name', 'billing-first_name', 'shipping-first_name'];
	var phoneIds = ['billing_phone', 'billing-phone', 'shipping-phone'];

	function val(ids) {
		for (var i = 0; i < ids.length; i++) {
			var el = document.getElementById(ids[i]);
			if (el && el.value) return el.value.trim();
		}
		return '';
	}
	function send() {
		var email = val(emailIds);
		var name = val(nameIds);
		var phone = val(phoneIds);
		var key = email + '|' + name + '|' + phone;
		if (!email || key === last || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) return;
		last = key;
		var d = new FormData();
		d.append('action', 'si_capture');
		d.append('email', email);
		d.append('first_name', name);
		d.append('phone', phone);
		fetch(cfg.ajax, { method: 'POST', body: d, credentials: 'same-origin' }).catch(function () {});
	}
	document.addEventListener('change', function (e) {
		var id = e.target && e.target.id;
		if (id && (emailIds.indexOf(id) > -1 || nameIds.indexOf(id) > -1 || phoneIds.indexOf(id) > -1)) send();
	}, true);
	window.addEventListener('load', function () { setTimeout(send, 1500); }); // попълнено автоматично от браузъра
})();
