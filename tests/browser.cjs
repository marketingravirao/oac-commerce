const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const webpack = require('webpack');
const puppeteer = require('puppeteer-core');
const cache = path.resolve('node_modules/.cache/oac-ui');
const executablePath =
	process.env.OAC_CHROME || 'C:/Program Files/Google/Chrome/Application/chrome.exe';
let checks = 0;
function check(condition, message) {
	assert(condition, message);
	++checks;
}
function bundle() {
	return new Promise((resolve, reject) =>
		webpack(
			{
				mode: 'production',
				devtool: false,
				entry: './tests/host.js',
				optimization: { minimize: false },
				output: { path: cache, filename: 'host.js' },
			},
			(err, stats) =>
				err || stats.hasErrors()
					? reject(err || Error(stats.toString({ all: false, errors: true }).slice(0, 1600)))
					: resolve(),
		),
	);
}
async function main() {
	if (!process.env.OAC_REUSE_HOST) await bundle();
	const browser = await puppeteer.launch({
		executablePath,
		headless: true,
		args: ['--disable-background-networking', '--disable-sync', '--no-first-run'],
	});
	try {
		const page = await browser.newPage();
		const errors = [];
		page.on('pageerror', (e) => {
			errors.push(e.message);
			console.error(e.message);
		});
		await page.setRequestInterception(true);
		page.on('request', (req) => (req.url().startsWith('data:') ? req.continue() : req.abort()));
		await page.setViewport({ width: 1240, height: 760 });
		page.setDefaultTimeout(5000);
		const text = () => page.evaluate(() => document.body.innerText);
		const wait = (label) =>
			page.waitForFunction(
				(x) => document.body.innerText.toLowerCase().includes(x.toLowerCase()),
				{},
				label,
			);
		const click = async (label) => {
			const found = await page.evaluate((label) => {
				const button = [...document.querySelectorAll('button')].find(
					(b) => b.innerText.trim() === label,
				);
				if (!button || button.disabled) return false;
				button.click();
				return true;
			}, label);
			check(found, 'Missing button ' + label);
		};
		async function mount(screen) {
			await page.goto('about:blank');
			await page.setContent(
				'<style>body{margin:32px;background:#f0f0f1;font:14px/1.5 system-ui;--wp-admin-theme-color:#2271b1}h1{font-size:24px}table{background:white;width:100%;border-collapse:collapse;text-align:left}td,th{border-bottom:1px solid #ddd}tr:nth-child(odd) td{background:#fafafa}</style><div id="oac-admin"></div>',
			);
			for (const file of [
				'node_modules/@wordpress/components/build-style/style.css',
				'build/index.css',
			])
				await page.addStyleTag({ path: file });
			await page.evaluate((screen) => {
				window.oacAdmin = { page: 'oac-' + screen, base: 'admin.php?page=oac-', nonce: 'fixture' };
				window.calls = [];
				window.fixtureRequest = ({ method, path, headers, data }) => {
					window.calls.push({ method, path, headers, data });
					if (window.fixtureFailure)
						return Promise.reject({ code: 'oac_limited', message: 'Fixture rate limit' });
					if (path.includes('/posts?'))
						return Promise.resolve([{ value: '42', label: 'Jyotish (#42)' }]);
					if (method !== 'GET') return Promise.resolve({ result: 'saved' });
					return new Promise((resolve) => {
						window.next = resolve;
					});
				};
			}, screen);
			await page.addScriptTag({ path: path.join(cache, 'host.js') });
			await page.addScriptTag({ path: 'build/index.js' });
			await wait('Loading');
			await page.waitForFunction(() => typeof window.next === 'function');
			check(
				await page.evaluate(
					() =>
						calls.length === 1 &&
						calls[0].method === 'GET' &&
						calls[0].headers['X-WP-Nonce'] === 'fixture',
				),
				'passive REST GET',
			);
		}
		const names = [
			'Predictive Astrology',
			'Professional Astrologer',
			'Master of Astrology',
			'Guru of Astrology',
		];
		const rows = Array.from({ length: 105 }, (_, i) => ({
			mapping: {
				name: names[i] || 'Test course ' + i,
				key: names[i]?.split(' ')[0].toLowerCase() || 'fixture' + i,
				enabled: false,
				post: '',
				product: (i + 1).toString(16).padStart(24, 'a'),
				price: (i + 1).toString(16).padStart(24, 'b'),
				lms: '11111111-2222-4333-8444-555555555555',
				offer: '11111111-2222-4333-8444-666666666666',
				enum: '',
			},
			postTitle: '',
			eligible: false,
			quote: { currency: 'INR', amount_minor: [999900, 1299900, 1549900, 2099900][i] || 100000 },
		}));
		const data = {
			revision: 'mock',
			ids: { location_id: 'Example', store_id: 'Store' },
			status: {
				version: '0.4.0',
				environment: 'staging',
				wordpress: '6.3',
				php: '8.2',
				location: true,
				store: true,
				credential: true,
				cache: 'Current',
				remaining: 300,
				lastRefresh: 1797292800,
			},
			total: 4,
			incomplete: 3,
			enabled: 0,
			eligible: 0,
			rows,
		};
		const resolve = async (value) =>
			page.evaluate((v) => {
				const send = window.next;
				window.next = null;
				send(v);
			}, value);
		const shot = async (name) => {
			if (process.env.OAC_SCREENSHOTS === '1') {
				fs.mkdirSync('docs/previews', { recursive: true });
				await page.screenshot({ path: 'docs/previews/' + name + '.png', fullPage: true });
			}
		};
		await mount('dashboard');
		await resolve(data);
		await wait('No recorded test');
		check((await text()).includes('Configured'), 'dashboard');
		await shot('overview');
		await mount('settings');
		await resolve(data);
		await wait('Test saved connection');
		await shot('settings');
		await page.evaluate(() => {
			const b = [...document.querySelectorAll('button')].find(
				(el) => el.innerText === 'Test saved connection',
			);
			b.click();
			b.click();
		});
		await page.waitForFunction(() => !!window.next);
		await resolve(data);
		await wait('Connection verified');
		check(
			await page.evaluate(() => calls.filter((c) => c.method === 'POST').length === 1),
			'one connection request',
		);
		await mount('diagnostics');
		await resolve(data);
		await wait('Credential present');
		await shot('diagnostics');
		check(!(await text()).includes('Example'), 'diagnostics omits location ID');
		await mount('courses');
		await resolve({ ...data, rows: rows.slice(0, 4) });
		await wait('Master of Astrology');
		check(
			await page.evaluate(() => document.querySelectorAll('tbody tr').length === 4),
			'four visible courses',
		);
		check(await page.evaluate(()=>document.querySelectorAll('#oac-admin main h1').length===1),'single page heading');
		await shot('courses');
		await page.click('button[aria-label=Columns]');
		await wait('Eligibility');
		check(await page.evaluate(()=>!!document.querySelector('#oac-admin [role=menu]')),'scoped column menu');
		check(!!(await page.$('[role=menuitemcheckbox]')), 'columns');
		await page.keyboard.press('Escape');
		await page.waitForSelector('[role=menu]', { hidden: true });
		await page.setViewport({ width: 390, height: 844 });
		check(
			await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth),
			'contained mobile table',
		);
		check(
			await page.evaluate(
				() => document.querySelector('tbody button').getBoundingClientRect().right <= innerWidth,
			),
			'visible mobile actions',
		);
		await shot('mobile');
		await page.setViewport({ width: 1240, height: 760 });
		await click('Add course');
		await wait('Stable course key');
		await page.waitForFunction(() => window.calls.some((c) => c.path.includes('/posts?search=')));
		await page.waitForFunction(() => !document.querySelector('[role=dialog] .components-spinner'));
		check(await page.evaluate(()=>!!document.querySelector('#oac-admin [role=dialog][aria-labelledby]')),'scoped labelled sheet');
		await shot('editor');
		check(!!(await page.$('[role=dialog]')), 'dialog opened');
		await page.keyboard.press('Escape');
		await page.waitForFunction(() => !document.querySelector('[role=dialog]'));
		await click('Refresh catalogue');
		await page.waitForFunction(() => !!window.next);
		await resolve(data);
		await wait('Catalogue refreshed');
		check(await page.evaluate(()=>!!document.querySelector('#oac-admin [data-sonner-toast]')),'scoped notification');
		await wait('Page 1 of 6');
		check((await page.$$('tbody tr')).length === 20, 'pagination');
		await page.click('thead button');
		check(await page.evaluate(() => !!document.querySelector('th[aria-sort]')), 'sorting');
		await click('Next');
		await wait('Page 2 of 6');
		await page.select('select', 'enabled');
		await wait('No courses match');
		check((await page.$('tbody tr')) === null, 'enabled filter excludes disabled records');
		await page.select('select', 'all');
		await wait('Page 1 of 6');
		await page.type('input[type=text]', 'Predictive');
		await wait('1 course ·');
		check((await page.$$('tbody tr')).length === 1, 'search');
		await page.click('button[aria-label^="Actions for"]');
		await page.click('[role=menuitem]');
		await wait('Stable course key');
		check(
			await page.evaluate(() => document.querySelector('[role=dialog] input[type=text]').disabled),
			'immutable editor key',
		);
		await page.type('[role=dialog] input[role=combobox]', 'Jyotish');
		await page.waitForFunction(() => window.calls.some((c) => c.path.endsWith('search=Jyotish')));
		await wait('Jyotish (#42)');
		await page.keyboard.press('ArrowDown');
		await page.keyboard.press('Enter');
		await click('Save mapping');
		await page.waitForFunction(() => !!window.next);
		check(
			await page.evaluate(() =>
				calls.some(
					(c) => c.method === 'PUT' && c.data.mapping.post === '42' && !c.data.mapping.enabled,
				),
			),
			'mapped post and disabled state',
		);
		await resolve(data);
		await wait('Mapping saved.');
		await page.click('button[aria-label^="Actions for"]');
		await page.evaluate(() => document.querySelectorAll('[role=menuitem]')[1].click());
		await wait('I verified the CRM');
		check(
			await page.evaluate(
				() => document.querySelector('[role=dialog] button[type=submit]').disabled,
			),
			'no automatic enable',
		);
		await page.keyboard.press('Escape');
		await page.waitForFunction(() => !document.querySelector('[role=dialog]'));
		await page.evaluate(() => (window.fixtureFailure = true));
		await page.click('button[aria-label^="Actions for"]');
		await page.evaluate(() => document.querySelectorAll('[role=menuitem]')[2].click());
		await wait('I confirm removal');
		check(
			await page.evaluate(
				() => document.querySelector('[role=dialog] button[type=submit]').disabled,
			),
			'delete blocked without confirmation',
		);
		await page.keyboard.press('Escape');
		await page.waitForFunction(() => !document.querySelector('[role=dialog]'));
		await click('Refresh catalogue');
		await wait('Fixture rate limit');
		await mount('courses');
		await resolve({ ...data, status: { ...data.status, remaining: 1 } });
		await wait('INR');
		await wait('Last successful sync');
		check((await text()).includes('INR'), 'persistent prices retained');
		check(!errors.length, 'browser console errors');
		console.log(
			'PASS:',
			checks,
			'browser assertions plus loading, success, error, search and modal transitions.',
		);
	} finally {
		await browser.close();
	}
}
main().catch((e) => {
	console.error(e);
	process.exitCode = 1;
});
