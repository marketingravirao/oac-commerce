// OAC Commerce → Students in a real browser with fixture data (no WordPress, no network).
// Run after `npm run build`; reuses the host bundle from tests/browser.cjs (node tests/browser.cjs builds it).
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const puppeteer = require('puppeteer-core');
const host = path.resolve('node_modules/.cache/oac-ui/host.js');
const shots = process.env.OAC_SHOTS || '';
let checks = 0;
const check = (ok, label) => {
	assert(ok, label);
	++checks;
};

const now = Math.floor(Date.now() / 1000);
const dayIso = (offset) => {
	const d = new Date();
	d.setDate(d.getDate() - offset);
	return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
};
const series = Array.from({ length: 30 }, (_, i) => ({
	day: dayIso(29 - i),
	signed_in: [0, 2, 5, 3, 7, 4][i % 6],
	registered: [1, 0, 2, 0, 3, 1][i % 6],
	not_found: i % 7 === 0 ? 1 : 0,
}));
const student = (id, extra) => ({
	id, email: 'student' + id + '@example.test', name: 'Student ' + id, phone: '+9198765432' + String(id).padStart(2, '0'),
	country: 'IN', countryName: 'India', region: 'Karnataka', complete: true, terms: true, marketing: id % 2 === 0,
	registered: now - id * 86400, lastSignin: now - id * 3600, signins: id, contact: 'contact' + id + 'abcdef',
	contactUrl: 'https://app.gohighlevel.com/v2/location/loc/contacts/detail/contact' + id + 'abcdef', lead: 'sent', leadError: '',
	editUrl: 'user-edit.php?user_id=' + id, ...extra,
});
const overview = {
	revision: 'a'.repeat(64),
	status: { environment: 'production', version: '1.0.29' },
	summary: { students: 32, new7: 6, new30: 30, signins7: 41, active7: 9, refused7: 3, linked: 30, failed: 1, waiting: 1, incomplete: 2, marketing: 16 },
	series,
	students: [
		student(1, { name: 'Ananya Rao', email: 'academic@example.test' }),
		student(2, { contact: '', contactUrl: '', lead: 'failed', leadError: 'http_400 Phone is invalid' }),
		student(3, { complete: false, name: '', phone: '', country: '', countryName: '', region: '', contact: '', contactUrl: '', lead: 'pending' }),
		student(4, { country: 'GB', countryName: 'United Kingdom', region: '' }),
		...Array.from({ length: 28 }, (_, i) => student(5 + i)),
	],
	limited: false,
	events: {
		registered: 'Registered', signed_in: 'Signed in', signed_out: 'Signed out', not_found: 'Sign-in refused: email not found',
		details_saved: 'Details saved', details_from_ghl: 'Details filled from HighLevel', email_changed: 'Email changed',
		contact_linked: 'Linked to HighLevel contact', contact_deleted: 'HighLevel contact deleted', ghl_synced: 'Sent to HighLevel',
		ghl_sync_failed: 'Sending to HighLevel failed',
	},
	since: now - 20 * 86400,
};
const logRows = [
	{ id: 9, at: now - 120, user: 1, name: 'Ananya Rao', gone: false, email: 'academic@example.test', event: 'signed_in', data: { tab: 'I’m a student' }, ip: '203.0.113.9' },
	{ id: 8, at: now - 3600, user: 1, name: 'Ananya Rao', gone: false, email: 'academic@example.test', event: 'email_changed', data: { from: 'student@example.test', to: 'academic@example.test', reason: 'Changed in HighLevel' }, ip: '203.0.113.9' },
	{ id: 7, at: now - 7200, user: 0, name: '', gone: false, email: 'nobody@example.test', event: 'not_found', data: {}, ip: '198.51.100.4' },
	{ id: 6, at: now - 9000, user: 2, name: 'Student 2', gone: false, email: 'student2@example.test', event: 'ghl_sync_failed', data: { error: 'http_400', detail: 'Phone is invalid', attempt: 2 }, ip: '' },
	{ id: 5, at: now - 86400, user: 1, name: 'Ananya Rao', gone: false, email: 'academic@example.test', event: 'details_saved', data: { name: 'Ananya Rao', phone: '+919876543210', country: 'IN', region: 'Karnataka', terms: true, marketing: false, changed: ['phone', 'region'] }, ip: '203.0.113.9' },
];

(async () => {
	assert(fs.existsSync(host), 'Run node tests/browser.cjs once first to build the host bundle.');
	const browser = await puppeteer.launch({ executablePath: process.env.OAC_CHROME || 'C:/Program Files/Google/Chrome/Application/chrome.exe', headless: true });
	try {
		const page = await browser.newPage();
		const errors = [];
		page.on('pageerror', (e) => errors.push(e.message));
		await page.setRequestInterception(true);
		page.on('request', (r) => (r.url().startsWith('data:') || r.url().startsWith('blob:') ? r.continue() : r.abort()));
		await page.setViewport({ width: 1320, height: 900 });
		page.setDefaultTimeout(5000);
		const wait = (t) => page.waitForFunction((x) => document.body.innerText.includes(x), {}, t);
		await page.setContent('<style>body{margin:32px;background:#f0f0f1;font:14px/1.5 system-ui}</style><div id="oac-admin"></div>');
		for (const file of ['node_modules/@wordpress/components/build-style/style.css', 'build/index.css']) await page.addStyleTag({ path: file });
		await page.evaluate((overview, logRows) => {
			window.oacAdmin = { page: 'oac-students', base: 'admin.php?page=oac-', nonce: 'fixture' };
			window.calls = [];
			window.fixtureRequest = ({ method, path, data }) => {
				window.calls.push({ method, path, data });
				if (method === 'POST') return Promise.resolve({ result: 'sent' });
				if (path.includes('students/activity')) {
					const q = new URLSearchParams(path.split('?')[1]);
					let rows = logRows;
					if (q.get('student')) rows = rows.filter((r) => String(r.user) === q.get('student'));
					if (q.get('event')) rows = rows.filter((r) => q.get('event').split(',').includes(r.event));
					if (q.get('search')) rows = rows.filter((r) => r.email.includes(q.get('search')));
					const all = !q.get('event') && !q.get('search') && !q.get('from');
					return Promise.resolve({ rows, total: all ? 40 : rows.length, page: 1, pages: all ? 2 : 1 });
				}
				return Promise.resolve(overview);
			};
		}, overview, logRows);
		await page.addScriptTag({ path: host });
		await page.addScriptTag({ path: 'build/index.js' });
		await wait('Sign-ins this week');
		const text = () => page.evaluate(() => document.body.innerText);
		const body = await text();
		check(/Students\s*32/.test(body) && /New this week\s*6/.test(body) && body.includes('94%') && body.includes('30 of 32 linked'), 'stat tiles');
		check(body.includes('1 sync failure · 2 without details'), 'needs-attention breakdown');
		check(await page.$$eval('.oac-chart path', (p) => p.length) > 30, 'bars drawn');
		const legend = await page.$eval('.oac-legend', (el) => el.innerText.replace(/\s+/g, ' '));
		check(legend.includes('Sign-ins ' + series.reduce((n, d) => n + d.signed_in, 0)) && legend.includes('Refused sign-ins'), 'legend with totals');
		const hits = await page.$$('.oac-chart .hit');
		await hits[29].hover();
		await page.waitForSelector('.oac-tip');
		check((await page.$eval('.oac-tip', (el) => el.innerText)).includes('Sign-ins'), 'hover tooltip for a day');
		if (shots) await page.screenshot({ path: path.join(shots, 'students-overview.png'), fullPage: true });
		await page.mouse.move(5, 5);
		await page.evaluate(() => [...document.querySelectorAll('button')].find((b) => b.innerText === 'Show table').click());
		await page.waitForSelector('.oac-trend-table');
		check((await page.$$eval('.oac-trend-table tbody tr', (r) => r.length)) === 30, 'table view of the chart');
		await page.evaluate(() => [...document.querySelectorAll('button')].find((b) => b.innerText === 'Show chart').click());

		// Students table.
		check((await page.$$eval('.gridbox tbody tr', (r) => r.length)) === 25, 'first page of 25 students');
		check((await text()).includes('32 students · Page 1 of 2'), 'paging');
		await page.select('select[aria-label="Show"]', 'failed');
		await page.waitForFunction(() => document.querySelectorAll('.gridbox tbody tr').length === 1);
		check((await text()).includes('Sending failed') && (await text()).includes('Phone is invalid'), 'failed-sync segment shows the error');
		await page.select('select[aria-label="Show"]', 'all');
		await page.select('select[aria-label="Country"]', 'GB');
		await page.waitForFunction(() => document.querySelectorAll('.gridbox tbody tr').length === 1);
		await page.select('select[aria-label="Country"]', '');
		await page.type('input[aria-label="Search students"]', 'academic@');
		await page.waitForFunction(() => document.querySelectorAll('.gridbox tbody tr').length === 1);

		// Student sheet with timeline.
		await page.click('.gridbox tbody .oac-person');
		await page.waitForSelector('.oac-timeline li');
		const sheet = await page.$eval('.sheet', (el) => el.innerText);
		check(sheet.includes('Ananya Rao') && sheet.includes('Details complete') && sheet.includes('In HighLevel'), 'sheet header badges');
		check(sheet.includes('student@example.test → academic@example.test') && sheet.includes('Changed: phone, region'), 'timeline explains each event');
		check(await page.evaluate(() => calls.some((c) => c.path.includes('students/activity') && c.path.includes('student=1'))), 'timeline asks for this student only');
		check(await page.$eval('.sheet a[target=_blank]', (a) => a.href.includes('/contacts/detail/contact1abcdef') && a.rel.includes('noopener')), 'HighLevel link');
		if (shots) await page.screenshot({ path: path.join(shots, 'students-sheet.png') });
		await page.keyboard.press('Escape');
		await page.waitForFunction(() => !document.querySelector('.sheet'));

		// Sync from the failed student.
		await page.click('input[aria-label="Search students"]', { clickCount: 3 });
		await page.keyboard.press('Backspace');
		await page.select('select[aria-label="Show"]', 'failed');
		await page.waitForFunction(() => document.querySelectorAll('.gridbox tbody tr').length === 1);
		await page.click('.gridbox tbody .oac-person');
		await page.waitForSelector('.sheet');
		await page.evaluate(() => [...document.querySelectorAll('.sheet button')].find((b) => b.innerText.includes('Send to HighLevel now')).click());
		await page.waitForFunction(() => calls.some((c) => c.method === 'POST' && c.path === '/oac-commerce/v1/students/sync'));
		check(await page.evaluate(() => calls.find((c) => c.method === 'POST').data.id === 2), 'sync sends the student id');
		await page.keyboard.press('Escape');

		// Activity log tab.
		await page.evaluate(() => [...document.querySelectorAll('[role=tab]')].find((b) => b.innerText.includes('Activity log')).click());
		await page.waitForSelector('.oac-log tbody tr');
		let log = await text();
		check(log.includes('40 events') && log.includes('Sign-in refused: email not found') && log.includes('No account') && log.includes('198.51.100.4'), 'log rows');
		check(log.includes('http_400: Phone is invalid'), 'failure summary');
		// Bulk: tick two, confirm.
		const boxes = await page.$$('.oac-log tbody input[type=checkbox]');
		await boxes[0].click();
		await boxes[2].click();
		await page.waitForSelector('.oac-bulk');
		check((await page.$eval('.oac-bulk', (el) => el.innerText)).includes('2 entries selected'), 'selection bar counts ticked entries');
		check(await page.$eval('.oac-bulk .btn.danger', (b) => getComputedStyle(b).backgroundColor === 'rgb(173, 36, 53)'), 'button uses the red danger style');
		await page.click('.oac-bulk .btn.danger');
		await page.waitForSelector('.sheet');
		check((await page.$eval('.sheet', (el) => el.innerText)).includes('Delete 2 log entries?'), 'confirmation names the count');
		if (shots) await page.screenshot({ path: path.join(shots, 'students-delete.png') });
		await page.evaluate(() => [...document.querySelectorAll('.sheet button')].find((b) => b.innerText.includes('Delete 2 entries')).click());
		await page.waitForFunction(() => calls.some((c) => c.path === '/oac-commerce/v1/students/activity/delete'));
		check(await page.evaluate(() => JSON.stringify(calls.find((c) => c.path.endsWith('/activity/delete')).data.ids) === '[9,7]'), 'sends the ticked ids');
		await page.waitForFunction(() => !document.querySelector('.oac-bulk'));
		// Whole page, then every matching entry.
		await page.click('.oac-log thead input[type=checkbox]');
		await page.waitForFunction(() => [...document.querySelectorAll('.oac-text-button')].some((b) => b.innerText.includes('Select all 40')));
		await page.evaluate(() => [...document.querySelectorAll('.oac-text-button')].find((b) => b.innerText.includes('Select all 40')).click());
		await page.waitForFunction(() => document.querySelector('.oac-bulk').innerText.includes('All 40 matching entries selected'));
		if (shots) await page.screenshot({ path: path.join(shots, 'students-select-all.png') });
		await page.click('.oac-bulk .btn.danger');
		await page.waitForSelector('.sheet');
		check((await page.$eval('.sheet', (el) => el.innerText)).includes('whole activity log'), 'no filters: warns it is the whole log');
		await page.evaluate(() => [...document.querySelectorAll('.sheet button')].find((b) => b.innerText.includes('Delete 40 entries')).click());
		await page.waitForFunction(() => calls.filter((c) => c.path.endsWith('/activity/delete')).length === 2);
		check(await page.evaluate(() => { const d = calls.filter((c) => c.path.endsWith('/activity/delete'))[1].data; return d.all === true && !d.ids && Array.isArray(d.filter.event); }), 'all matching sends the filter, not ids');
		await page.waitForFunction(() => !document.querySelector('.sheet'));
		await page.click('.oac-log .oac-expand');
		await page.waitForSelector('.oac-log-detail');
		check((await page.$eval('.oac-log-detail', (el) => el.innerText)).includes('Tab'), 'row expands to all details');
		await page.evaluate(() => [...document.querySelectorAll('.oac-chip')].find((b) => b.innerText.includes('Email changed')).click());
		await page.waitForFunction(() => document.querySelectorAll('.oac-log tbody tr').length === 1);
		check(await page.evaluate(() => calls.at(-1).path.includes('event=email_changed') && calls.at(-1).path.includes('page=1')), 'event filter sent to the server');
		await page.evaluate(() => [...document.querySelectorAll('.oac-chip')].find((b) => b.innerText === 'Clear').click());
		await page.evaluate(() => [...document.querySelectorAll('.oac-ranges button')].find((b) => b.innerText === 'Last 7 days').click());
		await page.waitForFunction(() => calls.at(-1).path.includes('from=') && calls.at(-1).path.includes('to='));
		check(await page.evaluate(() => /from=\d{4}-\d\d-\d\d/.test(calls.at(-1).path)), 'date range sent as days');
		await page.type('input[aria-label="Search by email"]', 'nobody');
		await page.waitForFunction(() => calls.at(-1).path.includes('search=nobody'));
		await page.waitForFunction(() => document.querySelectorAll('.oac-log tbody tr').length === 1);
		if (shots) await page.screenshot({ path: path.join(shots, 'students-log.png'), fullPage: true });
		check(!errors.length, 'no page errors: ' + errors.join('; '));
		console.log('PASS: ' + checks + ' students page checks');
	} finally {
		await browser.close();
	}
})().catch((e) => {
	console.error(e);
	process.exit(1);
});
