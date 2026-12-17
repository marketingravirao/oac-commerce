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
		await page.setRequestInterception(true);
		page.on('request', (req) => req.respond({ contentType: 'text/html', body: '<section class="oac-cart" data-url="/ajax"></section>' }));
		const markup = require('node:child_process').execFileSync('php', ['tests/home-fixture.php'], {encoding:'utf8'});
		page.setDefaultTimeout(6000);
		await page.goto('https://example.test/');
		await page.setContent(markup);
		assert(markup.includes('Master of Astrology') && markup.includes('₹15,499') && markup.includes('7 lessons'));
		const mockGuest = async () => {
			await page.addStyleTag({ path:'../oac-theme/assets/css/account.css' });
			await page.evaluate(() => {
				window.oacAuth = {authenticated:false, ajaxUrl:'/ajax', cartUrl:'/cart/', loginUrl:'/login/', accountUrl:'/my-account/'};
				window.fetch = async (_,args) => {
					const op = args.body.get('op');
					if (op === 'add') sessionStorage.setItem('selected','yes');
					const data = {items:sessionStorage.selected ? {master:1549900} : {}, courses:{master:{name:'Master of Astrology',post:42,amount_minor:1549900}}, csrf:'test',revision:'one',total_minor:1549900,student:{verified:false}};
					return {ok:true,json:async()=>op==='send'?{message:'sent'}:op==='verify'?{authenticated:true}:data};
				};
			});
			await page.addScriptTag({path:'../oac-theme/assets/js/customer-auth.js'});
		};
		await page.evaluate(() => document.body.insertAdjacentHTML('beforeend','<div id="oac-cart-preview" hidden><span data-added></span><a href="/cart/">View cart</a></div>'));
		await mockGuest();
		await page.click('[data-course-cart="42"]');
		await page.waitForSelector('#oac-cart-preview:not([hidden])');
		await Promise.all([page.waitForNavigation(), page.click('#oac-cart-preview a')]);
		const cartPage = require('node:child_process').execFileSync('php',['tests/home-fixture.php','cart'],{encoding:'utf8'});
		await page.setContent('<!doctype html><meta charset="utf-8">'+cartPage);
		await page.addStyleTag({path:'../oac-theme/assets/css/theme.css'});
		await mockGuest();
		await page.addStyleTag({ path: 'assets/cart.css' });
		await page.addScriptTag({ path: 'assets/cart.js' });
		await page.waitForSelector('.oc-summary [name=email]',{visible:true});
		assert((await page.evaluate(() => document.body.innerText)).includes('15,499.00'));
		for (const width of [1280,390]) {
			await page.setViewport({width,height:844});
			await page.screenshot({path:'node_modules/.cache/cart-'+width+'.png',fullPage:true});
			assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
		}
		await page.type('[name=email]', 'student@example.test');
		await page.click('[data-oac-auth-send] button');
		await page.waitForSelector('[name=code]', {visible:true});
		assert(await page.$eval('[data-oac-resend]', b => b.disabled));
		await page.screenshot({path:'node_modules/.cache/otp-390.png',fullPage:true});
		await page.click('[data-oac-change]');
		await page.click('[data-oac-auth-send] button');
		await page.waitForSelector('[name=code]', {visible:true});
		await page.type('[name=code]', '123456');
		await Promise.all([page.waitForNavigation(), page.click('[data-oac-auth-verify] button[type=submit]')]);
		assert.equal(page.url(), 'https://example.test/cart/');
		await page.addStyleTag({ path: 'assets/cart.css' });
		await page.evaluate(() => {
			const items = sessionStorage.selected ? {Master:1549900} : {},
				courses = {};
			for (const [key, amount_minor] of [
				['Predictive', 999900],
				['Master', 1549900],
			])
				courses[key] = { key, name: key, amount_minor, post: key === 'Master' ? 42 : 43 };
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
						student: { verified: true, courses: {} },
						payable_total_minor: Object.values(items).reduce((a, b) => a + b, 0),
						total_minor: Object.values(items).reduce((a, b) => a + b, 0),
					}),
				};
			};
		});
		await page.addScriptTag({ path: 'assets/cart.js' });
		const wait = (t) => page.waitForFunction((s) => document.body.innerText.includes(s), {}, t);
		await wait('Add another course');
		assert(!page.url().includes('oac_post'));
		await page.click('.oc-extras summary');
		await page.click('button[aria-label$="Predictive"]');
		await wait('25,498.00');
		assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
		await page.click('[aria-label="Remove Master"]');
		await wait('Add another course');
		await page.click('[aria-label="Remove Predictive"]');
		await wait('Your cart is empty');
		console.log('PASS: mobile cart flow');
	} finally {
		await browser.close();
	}
})().catch((e) => {
	console.error(e);
	process.exitCode = 1;
});
