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
		assert(markup.includes('Master of Astrology') && markup.includes('₹15,499') && markup.includes('16 lessons'));
		const mockGuest = async () => {
			await page.addStyleTag({ path:'../oac-theme/assets/css/account.css' });
			await page.evaluate(() => {
				window.oacAuth = {authenticated:false, ajaxUrl:'/ajax', cartUrl:'/cart/', loginUrl:'/login/', accountUrl:'/my-account/'};
				window.fetch = async (_,args) => {
					const op = args.body.get('op');
					if (op === 'add') sessionStorage.setItem('selected','yes');
					const data = {
						items: sessionStorage.selected ? {master:1549900} : {},
						courses: {
							master: {name:'Master of Astrology', post:42, amount_minor:1549900},
							guru: {name:'Guru of Astrology', post:45, amount_minor:2099900},
							professional: {name:'Professional Astrology', post:44, amount_minor:1249900},
							predictive: {name:'Predictive Astrology', post:43, amount_minor:999900},
						},
						csrf:'test', revision:'one', total_minor:1549900, student:{verified:false},
					};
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
		const fixture = (...args) => require('node:child_process').execFileSync('php',['tests/home-fixture.php',...args],{encoding:'utf8'});
		// Signed-in cart layout.
		await page.setContent('<!doctype html><meta charset="utf-8">'+fixture('cart','member'));
		await page.addStyleTag({path:'../oac-theme/assets/css/theme.css'});
		await mockGuest();
		await page.evaluate(() => {
			const guest = window.fetch;
			window.fetch = async (...args) => {
				const response = await guest(...args);
				const data = await response.json();
				if (data.items) data.student = {verified:true, profile:true, email:'student@example.test', courses:{master:'eligible'}};
				return {ok:true, json:async()=>data};
			};
		});
		await page.addStyleTag({ path: 'assets/cart.css' });
		await page.addScriptTag({ path: 'assets/cart.js' });
		await page.waitForSelector('.oc-summary');
		assert((await page.evaluate(() => document.body.innerText)).includes('15,499.00'));
		assert.deepEqual(await page.$$eval('.oc-extras .oc-cover', covers => covers.map(c => c.dataset.level)), ['1','2','4']);
		assert.equal(await page.$$eval('.oc-extras .oc-add', buttons => buttons.filter(b => b.offsetHeight >= 44).length), 3);
		for (const width of [1280,960,768,390,320]) {
			await page.setViewport({width,height:844});
			assert(await page.evaluate(() => {
				const summary = document.querySelector('.oc-summary').getBoundingClientRect();
				const extras = document.querySelector('.oc-extras').getBoundingClientRect();
				return summary.left >= extras.right || summary.bottom <= extras.top;
			}));
			if ([1280,390].includes(width)) await page.screenshot({path:'node_modules/.cache/cart-'+width+'.png',fullPage:true});
			assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
		}
		// Guests: no cart, a blurred placeholder under the sign-in card. ?oac_post still adds courses.
		const cartPage = fixture('cart');
		assert(!cartPage.includes('class="oac-cart"') && cartPage.includes('data-oac-cart-gate'), 'guest cart is not rendered');
		await page.setContent('<!doctype html><meta charset="utf-8">'+cartPage);
		await page.addStyleTag({path:'../oac-theme/assets/css/theme.css'});
		await page.evaluate(() => {
			sessionStorage.removeItem('selected');
			history.replaceState(null, '', '/cart/?oac_post=42');
		});
		await mockGuest();
		await page.waitForFunction(() => document.querySelector('[data-oac-cart-waiting]')?.textContent === '1 course is waiting.');
		assert(!page.url().includes('oac_post'), 'oac_post removed after adding');
		assert(await page.$eval('.oac-cart-skeleton', el => el.getAttribute('aria-hidden') === 'true' && el.inert && getComputedStyle(el).filter.includes('blur')));
		for (const width of [1280,390,320]) {
			await page.setViewport({width,height:844});
			assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth), 'gate fits at '+width);
			if ([1280,390].includes(width)) await page.screenshot({path:'node_modules/.cache/cart-gate-'+width+'.png',fullPage:true});
		}
		await page.setViewport({width:390,height:844});
		await page.click('[data-oac-tab=register]');
		assert(await page.$eval('[data-oac-auth-register]', f => !f.hidden) && await page.$eval('[data-oac-auth-send]', f => f.hidden));
		await page.click('[data-oac-tab=signin]');
		await page.type('[data-oac-auth-send] [name=email]', 'student@example.test');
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
				if (op === 'add') {
					window.addRequests = (window.addRequests || 0) + 1;
					for (const k of key.split(',')) items[k] = courses[k].amount_minor;
				}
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
		assert(await page.$eval('.oc-extras .oc-add', button => button.offsetHeight >= 44));
		await page.click('button[aria-label$="Predictive"]');
		await wait('25,498.00');
		assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
		await page.click('[aria-label="Remove Master"]');
		await wait('Add another course');
		await page.click('[aria-label="Remove Predictive"]');
		await wait('Your cart is empty');
		console.log('PASS: mobile cart flow');
		// Complete Path: ?oac_post with several courses adds them all in a single request.
		await page.evaluate(() => {
			window.addRequests = 0;
			history.replaceState(null, '', '/cart/?oac_post=42,43');
		});
		await page.addScriptTag({ path: 'assets/cart.js' });
		await page.waitForFunction(() => document.querySelector('[aria-label="Remove Master"]') && document.querySelector('[aria-label="Remove Predictive"]'));
		await wait('25,498.00');
		assert.equal(await page.evaluate(() => window.addRequests), 1);
		assert(!page.url().includes('oac_post'));
		console.log('PASS: Complete Path adds every course in one request');
		// A signed-in student without contact details sees the details form instead of the payment button.
		await page.setContent('<!doctype html><meta charset="utf-8">'+fixture('cart','member'));
		await page.evaluate(() => {
			// Signed-in markup has only the details step, shown.
			document.querySelectorAll('[data-oac-auth-send],[data-oac-auth-verify]').forEach(form => form.remove());
			document.querySelector('[data-oac-auth-profile]').hidden = false;
			window.profileDone = false;
			window.oacAuth = {authenticated:true, ajaxUrl:'/ajax', nonce:'student'};
			window.fetch = async (_, args) => ({ok:true, json:async()=>({
				items:{master:1549900}, courses:{master:{name:'Master of Astrology', post:42, amount_minor:1549900}},
				csrf:'fixture', revision:'test', total_minor:1549900, payable_total_minor:1549900,
				student:{verified:true, email:'student@example.test', courses:{master:'eligible'}, message:'', profile:window.profileDone},
			})});
		});
		await page.addStyleTag({ path:'../oac-theme/assets/css/account.css' });
		await page.addStyleTag({ path: 'assets/cart.css' });
		await page.addScriptTag({path:'../oac-theme/assets/js/customer-auth.js'});
		await page.addScriptTag({ path: 'assets/cart.js' });
		await page.waitForSelector('.oc-summary [data-oac-auth-profile]', {visible:true});
		assert(!(await page.evaluate(() => document.body.innerText)).includes('Continue to payment'), 'no payment button before details');
		assert.equal(await page.$eval('[data-oac-auth-profile] button[type=submit]', b => b.textContent.trim()), 'Save & continue to payment');
		assert(!await page.$('[data-oac-auth-profile] [data-oac-skip]'), 'details cannot be skipped at checkout');
		await page.screenshot({path:'node_modules/.cache/cart-details-390.png',fullPage:true});
		assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth), 'details form fits on mobile');
		await page.evaluate(() => { window.profileDone = true; });
		await page.addScriptTag({ path: 'assets/cart.js' });
		await page.waitForFunction(() => document.body.innerText.includes('Continue to payment'));
		assert(!await page.$('.oc-summary [data-oac-auth-profile]'), 'details form leaves once complete');
		console.log('PASS: checkout waits for student details');
	} finally {
		await browser.close();
	}
})().catch((e) => {
	console.error(e);
	process.exitCode = 1;
});
