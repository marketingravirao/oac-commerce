(() => {
	const roots = document.querySelectorAll('.oac-cart[data-url]');
	if (!roots.length) return;
	const money = (minor) =>
		'₹' +
		Math.floor(minor / 100).toLocaleString('en-IN') +
		'.' +
		String(minor % 100).padStart(2, '0');
	let cart,
		busy = false,
		expiry;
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
	function draw(root, feedback) {
		const list = node('section'),
			bag = node('section');
		const status = node('p', feedback);
		status.setAttribute('role', 'status');
		list.append(node('h2', 'Available courses'));
		const keys = Object.keys(cart.items);
		for (const course of Object.values(cart.courses)) {
			const row = node('div'),
				selected = keys.includes(course.key);
			const add = button(selected ? 'Added' : 'Add to cart', selected ? null : 'add', course.key);
			add.setAttribute('aria-label', add.textContent + ' · ' + course.name);
			row.append(node('strong', course.name), node('span', money(course.amount_minor)), add);
			list.append(row);
		}
		if (!Object.keys(cart.courses).length)
			list.append(node('p', 'No current course prices available.'), button('Retry', 'read'));
		bag.append(node('h2', 'Your cart (' + keys.length + ')'));
		if (!keys.length) bag.append(node('p', 'Add a course to get started.'));
		for (const key of keys) {
			const course = cart.courses[key],
				row = node('div');
			const remove = button('Remove', 'remove', key);
			remove.setAttribute('aria-label', 'Remove ' + (course?.name || key));
			row.append(
				node('strong', course?.name || key),
				node('span', course ? money(course.amount_minor) : 'Unavailable'),
				remove,
			);
			if (course && cart.items[key] !== course.amount_minor)
				row.append(node('small', 'Previously ' + money(cart.items[key])));
			bag.append(row);
		}
		if (cart.total_minor === null)
			bag.append(
				node('p', 'Total unavailable. Retry or remove unavailable courses.'),
				button('Refresh', 'read'),
			);
		else {
			bag.append(
				node(
					'h3',
					(cart.changed ? 'Updated total' : 'Total') + ' · INR ' + money(cart.total_minor),
				),
			);
			if (cart.changed)
				bag.append(
					node('p', 'Prices changed. Review the updated amounts.'),
					button('Accept updated prices', 'accept'),
				);
		}
		if (keys.length && cart.total_minor !== null && !cart.changed)
			bag.append(studentPanel(cart.student || {}));
		root.replaceChildren(list, bag, status);
	}
	function studentPanel(student) {
		const panel = node('section');
		panel.className = 'oac-student';
		panel.append(node('h3', student.verified ? 'Email verified' : 'Verify your student email'));
		const messages = {
			sent: 'Check your email for a six-digit code. It expires in 10 minutes.',
			wait: 'Please wait before requesting another code.',
			invalid: 'Enter a valid email address.',
			invalid_code: 'Invalid or expired code. Try again or request a new one.',
			retry: 'Verification unavailable. Please retry.',
			slow: 'Please wait five seconds before checking again.',
			busy: 'Another session has reserved a course. Try again later.',
			reserved: 'Courses reserved for five minutes. No payment has been taken.',
		};
		const notice = node('p', messages[student.message] || '');
		notice.setAttribute('role', 'status');
		panel.append(notice);
		function form(type) {
			const otp = type === 'code',
				f = node('form'),
				label = node('label', otp ? 'Verification code' : 'Email address'),
				input = node('input');
			input.required = true;
			input.type = otp ? 'text' : 'email';
			input.autocomplete = otp ? 'one-time-code' : 'email';
			if (otp) {
				input.pattern = '[0-9]{6}';
				input.inputMode = 'numeric';
				input.maxLength = 6;
			}
			const submit = node(
				'button',
				otp ? 'Verify code' : student.pending ? 'Send another code' : 'Send code',
			);
			submit.type = 'submit';
			label.append(input);
			f.append(label, submit);
			f.onsubmit = (e) => {
				e.preventDefault();
				update(otp ? 'verify' : 'send', '', { [type]: input.value.trim() });
			};
			panel.append(f);
		}
		if (!student.verified) {
			if (student.pending) form('code');
			form('email');
		} else {
			const labels = { owned: 'Already enrolled', review: 'Needs review', eligible: 'Eligible' };
			for (const [key, state] of Object.entries(student.courses || {}))
				panel.append(node('p', cart.courses[key].name + ' · ' + labels[state]));
			if (student.message !== 'reserved') {
				if (student.courses && Object.values(student.courses).every((v) => v === 'eligible'))
					panel.append(button('Reserve courses', 'reserve'));
				else {
					if (student.courses)
						panel.append(
							node(
								'p',
								'Remove blocked courses or contact support. Your cart has not been changed.',
							),
						);
					panel.append(button('Check eligibility', 'check'));
				}
			}
		}
		return panel;
	}
	async function update(op, key = '', fields = {}) {
		if (busy) return;
		busy = true;
		clearTimeout(expiry);
		const active = document.activeElement;
		const focusRoot = Array.from(roots).find((r) => r.contains(active));
		roots.forEach((r) => r.setAttribute('aria-busy', 'true'));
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
			if (!response.ok || !data.csrf) throw new Error();
			cart = data;
			roots.forEach((r) => draw(r, op === 'read' ? '' : 'Cart updated.'));
			if (data.remaining > 0)
				expiry = setTimeout(
					() =>
						roots.forEach((r) =>
							r.replaceChildren(
								node('p', 'Prices need refreshing.'),
								button('Refresh cart', 'read'),
							),
						),
					data.remaining * 1000,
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
			if (focusRoot) {
				focusRoot.tabIndex = -1;
				focusRoot.focus({ preventScroll: true });
			}
		}
	}
	update('read');
})();
