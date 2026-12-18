(function () {
	'use strict';
	// The WordPress site that serves this file is the site that issued the checkout.
	// GHL loads it as <script src="https://SITE/wp-content/plugins/oac-commerce/assets/ghl-checkout-bridge.js">.
	// If GHL fetches and runs the code instead, there is no script element to read, so use the live site.
	var DEFAULT_SITE = 'https://onlineastrologyclasses.com';
	var script = document.currentScript || document.querySelector('script[src*="/oac-commerce/assets/ghl-checkout-bridge.js"]');
	var siteOrigin;
	try {
		siteOrigin = new URL(script && script.src ? script.src : DEFAULT_SITE).origin;
	} catch (error) {
		return;
	}
	if (!/^https:\/\//.test(siteOrigin)) return;
	var endpoint = siteOrigin + '/wp-json/oac-commerce/v1/checkout/redeem';
	var parentOrigin = siteOrigin;
	var handoffReady = false;
	var match = /^#oac_checkout=([a-f0-9]{64})$/.exec(window.location.hash);
	function sendParent(message) {
		if (window.parent !== window) window.parent.postMessage(message, parentOrigin);
	}
	function reportHeight(type) {
		var height = Math.max(document.documentElement.scrollHeight, document.body ? document.body.scrollHeight : 0);
		sendParent({ type: type, height: height });
	}

	var email = '';
	try {
		handoffReady = '1' === window.sessionStorage.getItem('oac_checkout_parent_ready');
		if (handoffReady) window.sessionStorage.removeItem('oac_checkout_parent_ready');
		var saved = JSON.parse(window.sessionStorage.getItem('oac_checkout_contact') || 'null');
		window.sessionStorage.removeItem('oac_verified_email');
		window.sessionStorage.removeItem('oac_checkout_contact');
		if (!match && saved && saved.path === location.pathname && saved.until > Date.now()) email = saved.email;
	} catch (error) { /* A new handoff reports blocked storage below. */ }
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
			var observer = new MutationObserver(fillEmail);
			observer.observe(document.documentElement, { childList: true, subtree: true });
			setTimeout(function () { observer.disconnect(); }, 30000);
		}
	}
	if (!match) {
		if (handoffReady) {
			reportHeight('oac-checkout-ready');
			window.addEventListener('resize', function () { reportHeight('oac-checkout-height'); });
			if (window.ResizeObserver) {
				new ResizeObserver(function () { reportHeight('oac-checkout-height'); }).observe(document.documentElement);
			}
		}
		return;
	}
	var token = match[1];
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
				if (data.email) window.sessionStorage.setItem('oac_checkout_contact', JSON.stringify({email:data.email, path:location.pathname, until:Date.now() + 60000}));
				window.sessionStorage.setItem('oac_checkout_parent_ready', '1');
				window.history.replaceState(null, '', window.location.pathname + window.location.search);
				window.location.reload();
			} catch (error) {
				throw new Error('The browser blocked checkout storage.');
			}
		});
	}).catch(function (error) {
		sendParent({ type: 'oac-checkout-error' });
		box.textContent = error.message || 'Checkout could not be validated.';
		var back = document.createElement('a');
		back.href = siteOrigin + '/cart/';
		back.target = '_top';
		back.textContent = ' Return to your cart';
		box.appendChild(back);
	});
})();
