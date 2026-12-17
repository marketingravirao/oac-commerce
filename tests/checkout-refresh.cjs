const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');

const script = fs.readFileSync('assets/checkout.js', 'utf8');
const stagingOrigin = 'https://staging.onlineastrologyclasses.com';
const checkoutOrigin = 'https://store.onlineastrologyclasses.com';
const token = 'a'.repeat(64);
const contextId = 'oac_checkout_context_' + 'b'.repeat(32);

async function runCheckout({ hash = '', search = '', response = { ok: true, body: { token } } } = {}) {
	const requests = [];
	const events = {};
	const assigned = [];
	const iframe = { hidden: true, style: {}, contentWindow: {} };
	const loading = { hidden: false };
	const errorBox = { hidden: true };
	const message = { textContent: '' };
	const fallback = { href: '', hidden: true };
	const checkout = {
		dataset: {
			checkoutOrigin,
			checkoutUrl: checkoutOrigin + '/checkout',
			confirmationUrl: stagingOrigin + '/order-confirmation/',
			cartUrl: stagingOrigin + '/cart/',
			resumeUrl: stagingOrigin + '/wp-json/oac-commerce/v1/checkout/resume',
			resumeNonce: 'nonce-fixture',
		},
		querySelector(selector) {
			return {
				'[data-oac-checkout-frame]': iframe,
				'[data-oac-checkout-loading]': loading,
				'[data-oac-checkout-error]': errorBox,
				'[data-oac-checkout-message]': message,
				'[data-oac-checkout-fallback]': fallback,
			}[selector];
		},
	};
	const window = {
		location: {
			hash,
			search,
			pathname: '/checkout/',
			origin: stagingOrigin,
			assign(url) {
				assigned.push(url);
			},
		},
		history: {
			replaceState() {},
		},
		parent: null,
		setTimeout() {
			return 1;
		},
		clearTimeout() {},
		addEventListener(type, callback) {
			events[type] = callback;
		},
	};
	window.parent = window;
	const document = {
		querySelector(selector) {
			return '[data-oac-checkout]' === selector ? checkout : null;
		},
	};
	const fetch = async (url, options) => {
		requests.push({ url, options });
		return { ok: response.ok, json: async () => response.body };
	};
	vm.runInNewContext(script, { document, window, URL, URLSearchParams, fetch });
	await new Promise((resolve) => setImmediate(resolve));
	return { requests, events, assigned, iframe, loading, errorBox, message, fallback };
}

async function main() {
	const resumed = await runCheckout({ search: '?oac_context=' + contextId });
	assert.equal(resumed.requests.length, 1, 'refresh requests a new one-time token');
	assert.equal(resumed.requests[0].options.method, 'POST');
	assert.equal(resumed.requests[0].options.headers['X-WP-Nonce'], 'nonce-fixture');
	assert.deepEqual(JSON.parse(resumed.requests[0].options.body), { context_id: contextId });
	assert.equal(resumed.iframe.src, checkoutOrigin + '/checkout#oac_checkout=' + token);
	assert.equal(resumed.iframe.hidden, true, 'iframe stays hidden until its readiness message');
	resumed.events.message({
		source: resumed.iframe.contentWindow,
		origin: 'https://untrusted.example',
		data: { type: 'oac-checkout-ready', height: 720 },
	});
	assert.equal(resumed.iframe.hidden, true, 'readiness from an unexpected origin is ignored');
	resumed.events.message({
		source: resumed.iframe.contentWindow,
		origin: checkoutOrigin,
		data: { type: 'oac-checkout-ready', height: 720 },
	});
	assert.equal(resumed.iframe.hidden, false);
	assert.equal(resumed.loading.hidden, true);
	assert.equal(resumed.iframe.style.height, '720px');

	const noContext = await runCheckout();
	assert.deepEqual(JSON.parse(noContext.requests[0].options.body), { context_id: '' });
	assert.equal(noContext.iframe.src, checkoutOrigin + '/checkout#oac_checkout=' + token);

	const initial = await runCheckout({ hash: '#oac_checkout=' + token, search: '?oac_context=' + contextId });
	assert.equal(initial.requests.length, 0, 'initial token flow does not call resume');
	assert.equal(initial.iframe.src, checkoutOrigin + '/checkout#oac_checkout=' + token);

	const confirmed = await runCheckout({
		search: '?oac_context=' + contextId,
		response: { ok: false, body: { code: 'oac_checkout_already_confirmed' } },
	});
	assert.deepEqual(confirmed.assigned, [stagingOrigin + '/order-confirmation/']);
	assert.equal(confirmed.iframe.src, undefined, 'confirmed checkout does not reopen payment');

	console.log('PASS: checkout refresh handoff checks.');
}

main().catch((error) => {
	console.error(error);
	process.exitCode = 1;
});
