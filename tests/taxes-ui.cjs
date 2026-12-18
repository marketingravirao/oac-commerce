const assert = require('node:assert/strict');
const fs = require('node:fs');
const puppeteer = require('puppeteer-core');
(async () => {
	const browser = await puppeteer.launch({ headless: true, executablePath: process.env.OAC_CHROME || 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
	try {
		const page = await browser.newPage();
		await page.setContent('<!doctype html><meta charset="utf-8"><section class="oac-cart" data-url="/ajax"></section>');
		await page.addStyleTag({ path: 'assets/cart.css' });
		await page.evaluate(() => {
			window.cartFixture = {
				items: { master: 1549900 }, courses: { master: { name: 'Master of Astrology', amount_minor: 1549900, tax_label: '+ 18% GST for students based in India' } },
				csrf: 'fixture', revision: 'one', total_minor: 1549900, student: { verified: false },
				summary: { subtotal_minor: 1549900, tax_minor: 278982, total_minor: 1828882 },
			};
			window.fetch = async () => ({ ok: true, json: async () => window.cartFixture });
		});
		await page.addScriptTag({ path: 'assets/cart.js' });
		await page.waitForSelector('.oc-total');
		assert.match(await page.$eval('.oc-subtotal', el => el.textContent), /15,499\.00/);
		assert.match(await page.$eval('.oc-taxes', el => el.textContent), /2,789\.82/);
		assert.match(await page.$eval('.oc-total', el => el.textContent), /18,288\.82/);
		assert.match(await page.$eval('.oc-details', el => el.textContent), /\+ 18% GST for students based in India/);
		assert.match(await page.$eval('.oc-summary', el => el.textContent), /issuing bank/);
		fs.mkdirSync('node_modules/.cache', { recursive: true });
		for (const width of [1280, 390, 320]) {
			await page.setViewport({ width, height: 900 });
			assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), `no overflow at ${width}`);
			await page.screenshot({ path: `node_modules/.cache/tax-cart-${width}.png`, fullPage: true });
		}
		await page.evaluate(() => { window.cartFixture.summary.tax_minor = null; window.cartFixture.summary.total_minor = null; });
		await page.addScriptTag({ path: 'assets/cart.js' });
		await page.waitForFunction(() => document.querySelector('.oc-taxes').textContent.includes('Calculated at checkout'));
		assert.match(await page.$eval('.oc-total', el => el.textContent), /Confirmed at checkout/);
		const markup = require('node:child_process').execFileSync('php', ['tests/home-fixture.php'], { encoding: 'utf8' });
		assert(markup.includes('+ 18% GST for students based in India'), 'real catalogue and theme render conditional GST');
		console.log('PASS: cart tax rows, unknown taxes, three viewport widths and theme tax rendering.');
	} finally { await browser.close(); }
})().catch(error => { console.error(error); process.exit(1); });
