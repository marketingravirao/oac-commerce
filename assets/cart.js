(() => {
	const roots = document.querySelectorAll('.oac-cart[data-url]');
	if (!roots.length) return;
	const money = (minor) =>
		'₹' +
		Math.floor(minor / 100).toLocaleString('en-IN') +
		'.' +
		String(minor % 100).padStart(2, '0');
	let cart, busy = false;
	let pendingPostAdd = 0;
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
		const layout = part('div', 'layout'),
			list = part('section', 'items'),
			extras = part('section', 'extras'),
			bag = part('aside', 'summary');
		const keys = Object.keys(cart.items),
			covers = JSON.parse(root.dataset.covers || '{}');
		const status = part('p', 'feedback', feedback);
		status.setAttribute('role', 'status');
		status.tabIndex = -1;
		list.setAttribute('aria-label', 'Selected courses');
		function line(key, selected) {
			const course = cart.courses[key],
				name = course?.name || key;
			const row = part('div', 'row'),
				cover = part('span', 'cover', name.slice(0, 1).toUpperCase());
			if (covers[key]) {
				const image = node('img');
				image.alt = '';
				image.loading = 'lazy';
				image.onerror = () => image.remove();
				image.src = covers[key];
				cover.append(image);
			}
			const details = part('div', 'details');
			details.append(node('h3', name));
			const state = selected && cart.student?.courses?.[key];
			const notes = {
				owned: 'Already enrolled · Excluded from checkout',
				review: 'Could not confirm enrolment · Excluded; remove or contact support',
			};
			if (!course) details.append(part('p', 'warning', 'Unavailable · Refresh or remove'));
			else if (cart.student?.verified && notes[state])
				details.append(part('p', 'warning', notes[state]));
			if (selected && course && cart.items[key] !== course.amount_minor)
				details.append(part('small', 'warning', 'Previously ' + money(cart.items[key])));
			const action = button(selected ? 'Remove' : 'Add to cart', selected ? 'remove' : 'add', key);
			action.setAttribute('aria-label', selected ? 'Remove ' + name : 'Add to cart · ' + name);
			action.className = selected ? 'oc-remove' : 'oc-add';
			row.append(
				cover,
				details,
				part('strong', 'price', course ? money(course.amount_minor) : '—'),
				action,
			);
			(selected ? list : extras).append(row);
		}
		if (!keys.length)
			list.append(part('p', 'empty', 'Your cart is empty. Choose a course below to begin.'));
		keys.forEach((key) => {
			if (cart.student?.verified) line(key, true);
		});
		if (!cart.student?.verified && keys.length) {
			keys.forEach((key) => line(key, true));
		}
		const available = Object.keys(cart.courses).filter((key) => !keys.includes(key));
		if (available.length) {
			extras.append(part('h2', 'more', keys.length ? 'Add another course' : 'Available courses'));
			available.forEach((key) => line(key, false));
		} else if (!Object.keys(cart.courses).length && !keys.length) {
			list.append(part('p', 'warning', 'Course prices are unavailable.'), button('Retry', 'read'));
		}
		bag.append(node('h2', 'Order summary'));
		if (cart.student?.verified) {
			for (const key of keys) {
				const item = part('div', 'amount'),
					course = cart.courses[key],
					state = cart.student.courses?.[key];
				item.append(
					node('span', course?.name || key),
					node('span', state === 'owned'
						? 'Already owned'
						: state === 'review'
						? 'Review required · Excluded'
						: course ? money(course.amount_minor) : 'Unavailable'),
				);
				bag.append(item);
			}
		} else if (keys.length) {
			bag.append(node('p', keys.length + ' course' + (keys.length === 1 ? '' : 's') + ' selected'));
		}
		if (!keys.length) bag.append(node('p', 'No courses selected'));
		if (cart.total_minor === null)
			bag.append(
				part('p', 'warning', 'Total unavailable. Refresh prices or remove unavailable courses.'),
				button('Refresh', 'read'),
			);
		else {
			const total = part('div', 'total');
			const payable = cart.student?.verified ? (cart.payable_total_minor || 0) : null;
			total.append(
				node('strong', cart.changed ? 'Updated payable total' : cart.student?.verified ? 'Payable total' : 'Total'),
				node('strong', null === payable ? 'Verify to continue' : 'INR ' + money(payable)),
			);
			bag.append(total);
			if (cart.changed)
				bag.append(
					part('p', 'warning', 'Prices have changed. Review the updated amounts.'),
					button('Accept updated prices', 'accept'),
				);
			else bag.append(studentPanel(cart.student || {}));
		}
		layout.append(list, bag);
		root.replaceChildren(layout, status);
		if (available.length) root.append(extras);
	}
	function studentPanel(student) {
		const panel = node('section');
		panel.className = 'oac-student';
		const messages = {
			busy: 'Another session has reserved a course. Try again later.',
			configuration: 'Checkout is not configured. Please contact support.',
			stale: 'Course prices or availability changed. Review the cart and try again.',
			review: 'One or more courses need a manual review.',
			nothing_payable: 'All selected courses are already owned. There is nothing to pay.',
		};
		const notice = node('p', messages[student.message] || '');
		notice.setAttribute('role', 'status');
		notice.className = 'oc-warning';
		if (!student.verified) {
			panel.append(part('p', 'eyebrow', 'Passwordless sign in'));
			panel.append(node('h3', 'Sign in to continue'));
			panel.append(node('p', 'Authentication protects course ownership, avoids duplicate purchases and keeps learning access in one account.'));
			const login = node('a', 'Login or create account');
			login.href = '/login/';
			login.className = 'oc-primary';
			panel.append(login);
		} else {
			panel.append(node('h3', 'Verified student'));
			panel.append(part('p', 'success', student.email ? 'Signed in as ' + student.email : 'Email verified'));
			if (['busy', 'retry', 'stale', 'configuration'].includes(student.message))
				panel.append(notice);
			const owned = student.courses
				? Object.entries(student.courses).filter(([, state]) => state === 'owned')
				: [];
			if (owned.length)
				panel.append(part('p', 'warning', 'Already enrolled: ' + owned.map(([key]) => cart.courses[key]?.name || key).join(', ') + '. These courses are excluded from your total.'));
			const reviewed = student.courses
				? Object.entries(student.courses).filter(([, state]) => state === 'review')
				: [];
			if (reviewed.length)
				panel.append(part('p', 'warning', reviewed.map(([key]) => cart.courses[key]?.name || key).join(', ') + ' could not be confirmed and was excluded from the payable total. Remove it or contact support before checkout.'));
			const blocked = student.courses && Object.values(student.courses).some((state) => state === 'review');
			const payable = cart.payable_total_minor || 0;
			if (cart.changed)
				panel.append(node('p', 'Accept the updated prices before checkout.'));
			else if (owned.length && !payable)
				panel.append(node('p', 'You have no new courses to purchase.'));
			else if (blocked)
				panel.append(node('p', 'Remove blocked courses or contact support before checkout.'));
			else {
				const checkout = button('Proceed to Checkout', 'checkout');
				checkout.className = 'oc-primary';
				checkout.disabled = !payable;
				panel.append(checkout);
			}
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
						checkout: 'Validating GHL checkout…',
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
				if (typeof destination === 'string' && /^https:\/\/(?:app|store)\.onlineastrologyclasses\.com\//.test(destination)) {
					window.location.assign(destination);
				} else {
					roots.forEach((r) => {
						draw(r, 'Checkout URL is unavailable. Reload and try again.');
					});
				}
				return;
			}
			if (op === 'read') {
				const postId = Number(new URLSearchParams(window.location.search).get('oac_post'));
				if (postId) {
					const key = Object.keys(cart.courses).find((courseKey) => cart.courses[courseKey].post === postId);
					if (key && !Object.prototype.hasOwnProperty.call(cart.items, key)) {
						pendingPostAdd = key;
					}
				}
			}
			roots.forEach((r) =>
				draw(r, ['add', 'remove', 'accept'].includes(op) ? 'Cart updated.' : ''),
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
			if (pendingPostAdd) {
				const key = pendingPostAdd;
				pendingPostAdd = 0;
				update('add', key);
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
