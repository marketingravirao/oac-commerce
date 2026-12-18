// Real shortcode markup, checkout.js, GHL bridge and GHL stylesheet. Only the GHL form and API replies are stand-ins.
const puppeteer = require('puppeteer-core');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { execFileSync } = require('node:child_process');
const site = 'https://onlineastrologyclasses.com';
const bridgePath = '/wp-content/plugins/oac-commerce/assets/ghl-checkout-bridge.js';
const store = 'https://store.onlineastrologyclasses.com';
const token = 'a'.repeat(64);
const out = 'node_modules/.cache/';
const render = (view) => execFileSync('php', ['tests/checkout-ui-fixture.php', view], { encoding: 'utf8' });
const field = (label) => `<div><label class="input-label">${label} <span class="required-field">*</span></label><input class="form-input" name="${label}" aria-label="${label}"></div>`;
const ghl = `<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width"><style>body{margin:0}</style><link rel="stylesheet" href="/ghl.css">
<div id="section-pRuAypC9AkN"><div class="inner"><div class="c-store-checkout"><div class="hl-store-checkout-container">
<div><h2 class="checkout-heading">Contact information</h2><div class="checkout-form">${['Full name', 'Email', 'Phone', 'Address', 'City', 'Postal code'].map(field).join('')}</div><div class="payment-container"><h2 class="checkout-heading">Payment</h2><button class="payment-btn">Pay ₹15,499.00</button></div></div>
<div><div class="cart-summary-heading-container"><span class="hl-cart-heading">Order summary</span></div><div class="cart-total" style="display:flex;justify-content:space-between"><span>Total</span><span class="total-amount">₹15,499.00</span></div></div>
</div></div></div></div><script src="${site}${bridgePath}"></script>`;

(async () => {
	fs.mkdirSync(out, { recursive: true });
	const pages = Object.fromEntries(['checkout', 'guest', 'confirmation'].map((view) => [view, render(view)]));
	const browser = await puppeteer.launch({
		headless: true,
		executablePath: process.env.OAC_CHROME || 'C:/Program Files/Google/Chrome/Application/chrome.exe',
		args: ['--disable-site-isolation-trials', '--disable-features=IsolateOrigins,site-per-process'],
	});
	try {
		const page = await browser.newPage();
		page.setDefaultTimeout(10000);
		let view = 'checkout';
		let redeem = 'ok';
		const errors = [];
		page.on('pageerror', (error) => errors.push(error.message));
		await page.setRequestInterception(true);
		page.on('request', (request) => {
			const url = new URL(request.url());
			const file = { '/theme.css': '../oac-theme/assets/css/theme.css', '/checkout.css': 'assets/checkout.css', '/checkout.js': 'assets/checkout.js', '/ghl.css': 'docs/ghl-checkout-design.css', [bridgePath]: 'assets/ghl-checkout-bridge.js' }[url.pathname];
			const cors = { 'Access-Control-Allow-Origin': store, 'Access-Control-Allow-Headers': 'content-type' };
			const json = (body, status = 200) => request.respond({ status, headers: cors, contentType: 'application/json', body: JSON.stringify(body) });
			if (url.hostname.startsWith('fonts.')) return request.continue();
			if (file) return request.respond({ contentType: file.endsWith('css') ? 'text/css' : 'text/javascript', body: fs.readFileSync(file, 'utf8') });
			if (url.pathname.endsWith('/checkout/redeem')) {
				if (redeem === 'hold') return;
				return redeem === 'ok' || request.method() === 'OPTIONS' ? json({ storage_key: 'cart', cart: { products: [] }, email: 'student@example.org' }) : json({ message: 'Invalid or expired checkout.' }, 410);
			}
			if (url.pathname.endsWith('/checkout/resume')) return json({ token });
			if (url.pathname.endsWith('/checkout/status')) return json({ status: 'confirmed', enrolment: 'completed', reference: 'order1234', cart_cleared: true, courses: [{ name: 'Master of Astrology', status: 'completed' }] });
			if (url.origin === store) return request.respond({ contentType: 'text/html', body: ghl });
			if (url.pathname === '/checkout/' || url.pathname === '/order-confirmation/') return request.respond({ contentType: 'text/html', body: pages[view] });
			return request.respond({ status: 404, body: '' });
		});
		const open = async (next, width, path = '/checkout/') => {
			view = next;
			await page.setViewport({ width, height: 900 });
			await page.goto('about:blank');
			await page.goto(site + path, { waitUntil: 'domcontentloaded' });
		};
		const fits = async (label) => assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), label + ' overflows');

		for (const width of [1280, 900, 768, 390, 320]) {
			await open('checkout', width);
			await page.waitForSelector('[data-oac-checkout-frame]:not([hidden])');
			const frame = page.frames().find((item) => item.url().startsWith(store));
			await page.waitForFunction(() => parseFloat(document.querySelector('iframe').style.height) > 560);
			// The frame resizes over a few messages. Wait for it to settle; the assertions below report any misfit.
			await frame.waitForFunction(() => {
				const size = [innerWidth, innerHeight, document.querySelector('.hl-store-checkout-container').getBoundingClientRect().left].join();
				window.same = size === window.last ? (window.same || 0) + 1 : 0;
				window.last = size;
				return window.same >= 5 && document.fonts.status === 'loaded';
			}, { polling: 50 });
			const inner = await frame.evaluate(() => {
				const card = document.querySelector('.hl-store-checkout-container').getBoundingClientRect();
				return { left: card.left, right: card.right, needed: document.querySelector('#section-pRuAypC9AkN').offsetHeight, visible: innerHeight, email: document.querySelector('[aria-label=Email]').value };
			});
			const outer = await page.evaluate(() => {
				const box = (selector) => document.querySelector(selector).getBoundingClientRect();
				return { frame: box('iframe').left, left: box('h1').left, right: box('article').right };
			});
			console.log(width, JSON.stringify({ ...inner, ...outer, cardLeft: outer.frame + inner.left }));
			assert(Math.abs(outer.frame + inner.left - outer.left) <= 2, width + ' form aligns with the page title');
			assert(Math.abs(outer.frame + inner.right - outer.right) <= 2, width + ' form aligns with the page edge');
			assert(inner.visible >= inner.needed && inner.visible - inner.needed < 60, width + ' frame height fits the form');
			assert.equal(await page.$eval('[data-oac-checkout-loading]', (node) => node.offsetHeight), 0);
			await fits(width + ' checkout');
			if ([1280, 390].includes(width)) await page.screenshot({ path: out + 'checkout-' + width + '.png', fullPage: true });
		}
		for (const width of [1280, 390]) {
			redeem = 'hold';
			await open('checkout', width);
			assert(await page.$eval('[data-oac-checkout-loading]', (node) => node.offsetHeight > 0));
			await fits('loading');
			await page.screenshot({ path: out + 'checkout-loading-' + width + '.png', fullPage: true });
			redeem = 'fail';
			await open('checkout', width);
			await page.waitForSelector('[data-oac-checkout-error]:not([hidden])');
			assert(await page.$eval('[data-oac-checkout-frame]', (node) => getComputedStyle(node).visibility === 'hidden'));
			await fits('error');
			await page.screenshot({ path: out + 'checkout-error-' + width + '.png', fullPage: true });
			redeem = 'ok';
			await Promise.all([page.waitForNavigation(), page.click('[data-oac-checkout-retry]')]);
			await page.waitForSelector('[data-oac-checkout-frame]:not([hidden])');
			await open('guest', width);
			await fits('guest');
			await page.screenshot({ path: out + 'checkout-guest-' + width + '.png', fullPage: true });
			await open('confirmation', width, '/order-confirmation/');
			await page.waitForSelector('.oac-confirmation-courses:not([hidden]) li');
			await fits('confirmation');
			await page.screenshot({ path: out + 'confirmation-' + width + '.png', fullPage: true });
		}
		assert.deepEqual(errors, []);
		console.log('PASS: checkout page layout and states.');
	} finally {
		await browser.close();
	}
})().catch((error) => {
	console.error(error);
	process.exitCode = 1;
});
