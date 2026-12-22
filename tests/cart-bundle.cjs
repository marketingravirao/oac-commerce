// /cart/?oac_post=42,43,99 (the theme's Complete Path button) adds every listed course
// that is on sale, one at a time, skips ones already in the cart, reports the missing one
// and cleans the URL.
const puppeteer = require('puppeteer-core');
const assert = require('node:assert/strict');
(async () => {
	const browser = await puppeteer.launch({
		headless: true,
		executablePath: process.env.OAC_CHROME || 'C:/Program Files/Google/Chrome/Application/chrome.exe',
	});
	try {
		const page = await browser.newPage();
		page.setDefaultTimeout(6000);
		await page.setRequestInterception(true);
		page.on('request', (req) =>
			req.respond({ contentType: 'text/html', body: '<!doctype html><meta charset="utf-8"><section class="oac-cart" data-url="/ajax"></section>' }),
		);
		await page.goto('https://example.test/cart/?oac_post=42,43,99,44');
		await page.evaluate(() => {
			const items = { professional: 1249900 };
			const courses = {
				master: { key: 'master', name: 'Master', post: 42, amount_minor: 1549900 },
				predictive: { key: 'predictive', name: 'Predictive', post: 43, amount_minor: 999900 },
				professional: { key: 'professional', name: 'Professional', post: 44, amount_minor: 1249900 },
			};
			window.adds = [];
			let revision = 0;
			window.fetch = async (_, args) => {
				const { op, key, revision: sent } = Object.fromEntries(args.body);
				if (op !== 'read' && (args.headers['X-OAC-CSRF'] !== 'fixture' || sent !== 'r' + revision)) throw Error('stale');
				if (op === 'add') {
					window.adds.push(key);
					items[key] = courses[key].amount_minor;
					revision++;
				}
				const total = Object.values(items).reduce((a, b) => a + b, 0);
				return {
					ok: true,
					json: async () => ({
						items: { ...items }, courses, csrf: 'fixture', revision: 'r' + revision,
						student: { verified: false, courses: {} }, total_minor: total, payable_total_minor: total,
					}),
				};
			};
		});
		await page.addScriptTag({ path: 'assets/cart.js' });
		await page.waitForFunction(() => window.adds.length === 2 && !document.querySelector(".oac-cart[aria-busy]"));
		assert.deepEqual(await page.evaluate(() => window.adds), ['master', 'predictive']);
		assert(!page.url().includes('oac_post'));
		await page.waitForFunction(() => document.body.innerText.includes('37,997.00'));
		console.log('PASS: cart adds a list of courses from oac_post');
	} finally {
		await browser.close();
	}
})().catch((e) => {
	console.error(e);
	process.exitCode = 1;
});
