const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');

const script = fs.readFileSync('assets/cart.js', 'utf8');
const origin = 'https://staging.onlineastrologyclasses.com';
const contextId = 'oac_checkout_context_' + 'b'.repeat(32);
const token = 'a'.repeat(64);

function element() {
	return {
		children: [],
		dataset: { url: '/cart-endpoint', covers: '{}' },
		append(...children) { this.children.push(...children); },
		before() {},
		contains() { return false; },
		focus() {},
		querySelector() { return null; },
		removeAttribute() {},
		replaceChildren(...children) { this.children = children; },
		setAttribute() {},
	};
}

async function run(destination) {
	const root = element();
	const assigned = [];
	const data = {
		items: { master: 1549900 },
		courses: { master: { name: 'Master of Astrology', amount_minor: 1549900 } },
		csrf: 'fixture',
		revision: 'revision',
		total_minor: 1549900,
		payable_total_minor: 1549900,
		student: {
			verified: true,
			email: 'student@example.org',
			message: 'reserved',
			courses: { master: 'eligible' },
			checkout: destination,
		},
	};
	const document = {
		activeElement: {},
		createElement: element,
		querySelector() { return null; },
		querySelectorAll(selector) {
			return '.oac-cart[data-url]' === selector ? [root] : [];
		},
	};
	const window = {
		location: {
			origin,
			assign(url) { assigned.push(url); },
		},
	};
	const fetch = async () => ({ ok: true, json: async () => data });
	vm.runInNewContext(script, { document, window, fetch, URL, URLSearchParams });
	await new Promise((resolve) => setImmediate(resolve));
	return { assigned };
}

async function main() {
	const resumable = origin + '/checkout/?oac_context=' + contextId + '#oac_checkout=' + token;
	const accepted = await run(resumable);
	assert.deepEqual(accepted.assigned, [resumable], 'checkout with the opaque resume context is accepted');

	const legacy = origin + '/checkout/#oac_checkout=' + token;
	assert.deepEqual((await run(legacy)).assigned, [legacy], 'legacy token-only checkout URL remains accepted');

	const extraParameter = origin + '/checkout/?oac_context=' + contextId + '&other=1#oac_checkout=' + token;
	assert.deepEqual((await run(extraParameter)).assigned, [], 'unexpected checkout query parameters are rejected');
	console.log('PASS: cart checkout URL validation checks.');
}

main().catch((error) => {
	console.error(error);
	process.exitCode = 1;
});
