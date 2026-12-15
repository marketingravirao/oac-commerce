const puppeteer = require('puppeteer-core');
const assert = require('node:assert/strict');
(async () => {
	const browser = await puppeteer.launch({
		headless: true,
		executablePath:
			process.env.OAC_CHROME || 'C:/Program Files/Google/Chrome/Application/chrome.exe',
	});
	try {
		const page = await browser.newPage();
		await page.setViewport({ width: 390, height: 844 });
		await page.setContent('<section class="oac-cart" data-url="/ajax"></section>');
		await page.addStyleTag({ path: 'assets/cart.css' });
		await page.evaluate(() => {
			const items = {},
				courses = {};
			for (const [key, amount_minor] of [
				['Predictive', 999900],
				['Master', 1549900],
			])
				courses[key] = { key, name: key, amount_minor };
			window.fetch = async (_, args) => {
				const { op, key } = Object.fromEntries(args.body);
				if (op !== 'read' && args.headers['X-OAC-CSRF'] !== 'fixture') throw Error();
				if (op === 'add') items[key] = courses[key].amount_minor;
				if (op === 'remove') delete items[key];
				return {
					ok: true,
					json: async () => ({
						items,
						courses,
						csrf: 'fixture',
						revision: 'test',
						total_minor: Object.values(items).reduce((a, b) => a + b, 0),
					}),
				};
			};
		});
		await page.addScriptTag({ path: 'assets/cart.js' });
		const wait = (t) => page.waitForFunction((s) => document.body.innerText.includes(s), {}, t);
		await wait('Add a course');
		for (const key of ['Master', 'Predictive'])
			await page.click('button[aria-label$="' + key + '"]:not([disabled])');
		await wait('25,498.00');
		assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
		await page.click('[aria-label="Remove Master"]');
		await wait('Your cart (1)');
		await page.click('[aria-label="Remove Predictive"]');
		await wait('Add a course');
		console.log('PASS: mobile cart flow');
	} finally {
		await browser.close();
	}
})().catch((e) => {
	console.error(e);
	process.exitCode = 1;
});
