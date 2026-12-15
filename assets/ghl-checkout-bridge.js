(function () {
	'use strict';
	var email = window.sessionStorage.getItem('oac_verified_email');
	if (email) {
		var fillEmail = function () {
			var fields = document.querySelectorAll('input[type="email"], input[name*="email" i], input[id*="email" i]');
			fields.forEach(function (field) {
				if (!field.value) {
					field.value = email;
					field.dispatchEvent(new Event('input', { bubbles: true }));
					field.dispatchEvent(new Event('change', { bubbles: true }));
				}
			});
		};
		fillEmail();
		if (window.MutationObserver) {
			new MutationObserver(fillEmail).observe(document.documentElement, { childList: true, subtree: true });
		}
	}
	var match = /^#oac_checkout=([a-f0-9]{64})$/.exec(window.location.hash);
	if (!match) return;
	var token = match[1];
	var endpoint = 'https://staging.onlineastrologyclasses.com/wp-json/oac-commerce/v1/checkout/redeem';
	var box = document.createElement('div');
	box.setAttribute('role', 'alert');
	box.textContent = 'Validating your OAC checkout…';
	box.style.cssText = 'position:fixed;z-index:2147483000;left:16px;right:16px;bottom:16px;padding:12px;background:#fff;color:#171717;border:1px solid #b91c1c';
	document.documentElement.appendChild(box);

	fetch(endpoint, {
		method: 'POST',
		mode: 'cors',
		credentials: 'omit',
		cache: 'no-store',
		headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
		body: JSON.stringify({ token: token })
	}).then(function (response) {
		return response.json().catch(function () { return {}; }).then(function (data) {
			if (!response.ok) throw new Error(data.message || 'Checkout could not be validated.');
			if (!data.storage_key || !data.cart || !Array.isArray(data.cart.products)) {
				throw new Error('Checkout cart was incomplete.');
			}
			try {
				window.localStorage.setItem(data.storage_key, JSON.stringify(data.cart));
				if (data.email) window.sessionStorage.setItem('oac_verified_email', data.email);
				window.history.replaceState(null, '', window.location.pathname + window.location.search);
				window.location.reload();
			} catch (error) {
				throw new Error('The browser blocked checkout storage.');
			}
		});
	}).catch(function (error) {
		box.textContent = error.message || 'Checkout could not be validated. Return to the OAC cart and try again.';
	});
})();
