(() => {
	const roots = document.querySelectorAll('.oac-cart[data-url]');
	if (!roots.length) return;
	const money = (minor) =>
		'₹' +
		Math.floor(minor / 100).toLocaleString('en-IN') +
		'.' +
		String(minor % 100).padStart(2, '0');
	const courseTemplates = new Map(
		Array.from(document.querySelectorAll('template[data-cart-course]'), (el) => [Number(el.dataset.cartCourse), el]),
	);
	const inlineAuth = document.querySelector('.oac-inline-auth');
	let cart, busy = false;
	let pendingPostAdds = [];
	function node(tag, text) {
		const el = document.createElement(tag);
		if (text !== undefined) el.textContent = text;
		return el;
	}
	function button(label, op, key = '') {
		const el = node('button', label);
		el.type = 'button';
		el.disabled = !op;
		el.onclick = () => update(op, key);
		return el;
	}
	function part(tag, cls, text) {
		const el = node(tag, text);
		el.className = 'oc-' + cls;
		return el;
	}
	function draw(root, feedback) {
		if (inlineAuth && root.contains(inlineAuth)) {
			inlineAuth.hidden = true;
			root.before(inlineAuth);
		}
		const layout = part('div', 'layout'),
			list = part('section', 'items'),
			extras = part('section', 'extras'),
			bag = part('aside', 'summary');
		document.querySelectorAll('[data-oac-cart-count]').forEach((badge) => {
			const count = Object.keys(cart.items).length;
			badge.hidden = !count;
			badge.textContent = String(count);
		});
		const keys = Object.keys(cart.items),
			covers = JSON.parse(root.dataset.covers || '{}');
		const status = part('p', 'feedback', feedback);
		const heading = part('h2', 'heading', 'Selected courses');
		heading.append(part('span', 'count', String(keys.length)));
		list.append(heading);
		status.setAttribute('role', 'status');
		status.tabIndex = -1;
		list.setAttribute('aria-label', 'Selected courses');
		function line(key, selected) {
			const course = cart.courses[key],
				name = course?.name || key;
			const row = part('div', 'row'),
				cover = part('span', 'cover', name.slice(0, 1).toUpperCase());
			cover.setAttribute('aria-hidden', 'true');
			const template = courseTemplates.get(course?.post);
			const meta = template?.dataset;
			if (meta?.level) {
				cover.dataset.level = meta.level;
				cover.replaceChildren(template.content.cloneNode(true));
			} else if (covers[key]) {
				const image = node('img');
				image.alt = '';
				image.loading = 'lazy';
				image.onerror = () => image.remove();
				image.src = covers[key];
				cover.append(image);
			}
			const details = part('div', 'details');
			const title = node('h3');
			if (meta?.href) {
				const link = node('a', name);
				link.href = meta.href;
				title.append(link);
			} else title.textContent = name;
			if (meta?.level) details.append(part('small', 'level', 'Level ' + meta.level + ' \u00b7 ' + meta.lessons));
			details.append(title);
			const state = selected && cart.student?.courses?.[key];
			const notes = {
				owned: 'Already enrolled',
				review: 'Enrolment needs review',
			};
			if (!course) details.append(part('p', 'warning', 'Unavailable · Refresh or remove'));
			else if (cart.student?.verified && notes[state])
				details.append(part('p', 'warning', notes[state]));
			if (selected && course && cart.items[key] !== course.amount_minor)
				details.append(part('small', 'warning', 'Previously ' + money(cart.items[key])));
			const action = button(selected ? 'Remove' : 'Add to cart', selected ? 'remove' : 'add', key);
			const price = part('strong', 'price', course ? money(course.amount_minor) : '\u2014');
			if (course) details.append(part('small', 'tax-note', course.tax_label ?? '+ 18% GST for students based in India'));
			action.setAttribute('aria-label', selected ? 'Remove ' + name : 'Add to cart · ' + name);
			action.className = selected ? 'oc-remove' : 'oc-add';
			row.append(
				cover,
				details,
				price,
				action,
			);
			(selected ? list : extras).append(row);
		}
		if (!keys.length) {
			const empty = part('div', 'empty');
			const browse = node('a', 'Browse courses →');
			browse.href = '/our-courses/';
			empty.append(node('h2', 'Your cart is empty'), node('p', 'Choose a course to begin your studies.'), browse);
			root.replaceChildren(empty, status);
			return;
		}
		keys.forEach((key) => line(key, true));
		const available = Object.keys(cart.courses).filter((key) => !keys.includes(key));
		if (available.length) {
			extras.setAttribute('aria-label', 'Additional courses');
			extras.append(part('h2', 'more', 'Add another course'));
			const rank = (key) => Number(courseTemplates.get(cart.courses[key].post)?.dataset.level || Infinity);
			available.sort((a, b) => rank(a) - rank(b));
			available.forEach((key) => line(key, false));
		}
		bag.append(node('h2', 'Order summary'));
		if (cart.total_minor === null)
			bag.append(
				part('p', 'warning', 'Total unavailable. Refresh prices or remove unavailable courses.'),
				button('Refresh', 'read'),
			);
		else {
			const total = part('div', 'total');
			const payable = cart.student?.verified && !cart.changed ? cart.payable_total_minor : cart.total_minor;
			const summary = (cart.student?.verified && !cart.changed ? cart.payable_summary : cart.summary) || {};
			const subtotal = part('div', 'subtotal');
			subtotal.append(node('span', 'Subtotal'), node('span', money(summary.subtotal_minor ?? payable)));
			const taxes = part('div', 'taxes');
			taxes.append(node('span', 'GST (18%, India)'), node('span', summary.tax_minor == null ? 'Calculated at checkout' : money(summary.tax_minor)));
			bag.append(subtotal, taxes);
			total.append(
				node('strong', cart.changed ? 'Updated estimate' : 'Estimated total'),
				node('strong', null === payable ? 'Review cart' : summary.total_minor == null ? 'Confirmed at checkout' : money(summary.total_minor)),
			);
			bag.append(total);
			bag.append(part('p', 'tax-note', 'This estimate includes 18% GST for students based in India. Final taxes are confirmed at checkout based on billing location.'));
			bag.append(part('p', 'tax-note', 'International payments may incur additional transaction and currency conversion fees charged by the payment provider or issuing bank. These fees are not included in this estimate.'));
			if (cart.changed)
				bag.append(
					part('p', 'warning', 'Prices have changed. Review the updated amounts.'),
					button('Accept updated prices', 'accept'),
				);
			else bag.append(studentPanel(cart.student || {}));
		}
		layout.append(list, bag);
		if (available.length) layout.append(extras);
		root.replaceChildren(layout, status);
	}
	function studentPanel(student) {
		const panel = node('section');
		panel.className = 'oac-student';
		const messages = {
			staff: 'Sign out of your staff account and sign in with a student email to purchase.',
			retry: 'Please try again in a moment.',
			remove_owned: 'Remove courses you already own to continue.',
			busy: 'Another session has reserved a course. Try again later.',
			configuration: 'Checkout is not configured. Please contact support.',
			stale: 'Course prices or availability changed. Review the cart and try again.',
			review: 'One or more courses need a manual review.',
			nothing_payable: 'All selected courses are already owned. There is nothing to pay.',
			profile: 'Add your contact details to continue to payment.',
		};
		const notice = node('p', messages[student.message] || (student.message ? 'Checkout could not start. Please try again or contact support.' : ''));
		notice.setAttribute('role', 'status');
		notice.className = 'oc-warning';
		if (!student.verified) {
			if (inlineAuth) {
				inlineAuth.hidden = false;
				panel.append(inlineAuth);
			} else {
				const login = node('button', 'Sign in to continue');
				login.type = 'button';
				login.dataset.oacLoginOpen = '';
				login.className = 'oc-primary';
				if (!document.querySelector('#oac-auth-modal')) login.onclick = () => location.assign('/login/');
				panel.append(login);
			}
			return panel;
		}
		if (student.profile === false && student.message !== 'staff') {
			// Contact details and Terms acceptance are required before checkout.
			if (inlineAuth?.querySelector('[data-oac-auth-profile]')) {
				inlineAuth.hidden = false;
				panel.append(inlineAuth);
			} else {
				const details = node('a', 'Add your details to continue →');
				details.href = '/my-profile/';
				details.className = 'oc-primary';
				panel.append(node('p', messages.profile), details);
			}
			return panel;
		}
		const states = Object.values(student.courses || {});
		const blocked = states.includes('review') || states.includes('owned');
		if (student.message) panel.append(notice);
		if (blocked) {
			if (!student.message) panel.append(node('p', 'Remove the marked courses to continue.'));
			const owned = states.includes('owned');
			const help = node('a', owned ? 'My courses →' : 'Contact support →');
			help.href = owned ? '/my-courses/' : '/contact-us/';
			panel.append(help);
		} else {
			const checkout = button('Continue to payment', 'checkout');
			checkout.className = 'oc-primary';
			checkout.disabled = !cart.payable_total_minor;
			if (student.email) panel.append(node('small', 'Use ' + student.email + ' at payment.'));
			panel.append(checkout);
		}
		return panel;
	}
	async function update(op, key = '', fields = {}) {
		if (busy) return;
		busy = true;
		const active = document.activeElement;
		const focusRoot = Array.from(roots).find((r) => r.contains(active));
		roots.forEach((r) => {
			r.setAttribute('aria-busy', 'true');
			const live = r.querySelector('.oc-feedback');
			if (live)
				live.textContent =
					{
						send: 'Sending code…',
						verify: 'Verifying code…',
						checkout: 'Preparing checkout…',
						change_email: 'Changing email…',
					}[op] || 'Updating cart…';
		});
		try {
			const headers = { 'X-OAC-Cart': '1' };
			const body = new URLSearchParams({ action: 'oac_cart', op, key, ...fields });
			if (op !== 'read') {
				headers['X-OAC-CSRF'] = cart.csrf;
				body.set('revision', cart.revision);
			}
			const response = await fetch(roots[0].dataset.url, {
				method: 'POST',
				mode: 'same-origin',
				credentials: 'same-origin',
				cache: 'no-store',
				headers,
				body,
			});
			const data = await response.json();
			if (!response.ok && data.csrf) {
				cart = data;
				roots.forEach((r) => {
					draw(r, data.error || 'Checkout could not start.');
				});
				return;
			}
			if (!response.ok || !data.csrf) {
				roots.forEach((r) => {
					const error = part(
						'p',
						'warning',
						data.error || 'Cart unavailable. Reload to review current prices.',
					);
					error.setAttribute('role', 'alert');
					r.replaceChildren(error, button('Reload cart', 'read'));
				});
				return;
			}
			cart = data;
			if (cart.student && cart.student.checkout) {
				const destination = cart.student.checkout;
				try {
					const url = new URL(destination);
					if (url.origin === window.location.origin && url.pathname === '/checkout/' &&
						(!url.search || /^\?oac_context=oac_checkout_context_[a-f0-9]{32}$/.test(url.search)) &&
						/^#oac_checkout=[a-f0-9]{64}$/.test(url.hash)) {
						window.location.assign(url.href);
					} else {
						throw new Error('Invalid checkout destination');
					}
				} catch {
					roots.forEach((r) => {
						draw(r, 'Checkout URL is unavailable. Reload and try again.');
					});
				}
				return;
			}
			let feedback = ['add', 'remove', 'accept'].includes(op) ? 'Cart updated.' : '';
			if (op === 'read') {
				// ?oac_post=12 adds one course; ?oac_post=12,13,14 (Complete Path) adds several.
				const postIds = (new URLSearchParams(window.location.search).get('oac_post') || '')
					.split(',').map(Number).filter((id) => Number.isInteger(id) && id > 0).slice(0, 20);
				if (postIds.length) {
					const url = new URL(window.location.href);
					url.searchParams.delete('oac_post');
					window.history.replaceState(null, '', url);
					let missing = 0;
					postIds.forEach((postId) => {
						const key = Object.keys(cart.courses).find((courseKey) => cart.courses[courseKey].post === postId);
						if (!key) missing++;
						else if (!Object.prototype.hasOwnProperty.call(cart.items, key) && !pendingPostAdds.includes(key)) {
							pendingPostAdds.push(key);
						}
					});
					if (missing) {
						feedback = postIds.length === 1
							? 'This course is no longer available. No item was added.'
							: missing === 1
								? 'One of these courses is no longer available and was not added.'
								: missing + ' of these courses are no longer available and were not added.';
					}
				}
			}
			roots.forEach((r) =>
				draw(r, feedback),
			);
		} catch {
			roots.forEach((r) =>
				r.replaceChildren(
					node('p', 'Cart unavailable or changed. Reload to review current prices.'),
					button('Reload cart', 'read'),
				),
			);
		} finally {
			busy = false;
			roots.forEach((r) => r.removeAttribute('aria-busy'));
			if (pendingPostAdds.length) {
				// All courses from ?oac_post in one request: one cart save and one eligibility check.
				update('add', pendingPostAdds.splice(0).join(','));
				return;
			}
			if (focusRoot) {
				focusRoot.tabIndex = -1;
				(
					focusRoot.querySelector(
						op === 'send' || op === 'verify' ? 'input[autocomplete=one-time-code]' : '.oc-feedback',
					) || focusRoot
				).focus({ preventScroll: true });
			}
		}
	}
	update('read');
})();
