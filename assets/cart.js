(() => {
	const roots = document.querySelectorAll('.oac-cart[data-url]');
	if (!roots.length) return;
	const money = (minor) =>
		'₹' +
		Math.floor(minor / 100).toLocaleString('en-IN') +
		'.' +
		String(minor % 100).padStart(2, '0');
	let cart, busy = false;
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
				owned: 'Already enrolled · Remove this course',
				review: 'Needs review · Contact support',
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
		keys.forEach((key) => line(key, true));
		const available = Object.keys(cart.courses).filter((key) => !keys.includes(key));
		if (available.length) {
			extras.append(part('h2', 'more', keys.length ? 'Add another course' : 'Available courses'));
			available.forEach((key) => line(key, false));
		} else if (!Object.keys(cart.courses).length && !keys.length) {
			list.append(part('p', 'warning', 'Course prices are unavailable.'), button('Retry', 'read'));
		}
		bag.append(node('h2', 'Order summary'));
		for (const key of keys) {
			const item = part('div', 'amount'),
				course = cart.courses[key];
			item.append(
				node('span', course?.name || key),
				node('span', course ? money(course.amount_minor) : 'Unavailable'),
			);
			bag.append(item);
		}
		if (!keys.length) bag.append(node('p', 'No courses selected'));
		if (cart.total_minor === null)
			bag.append(
				part('p', 'warning', 'Total unavailable. Refresh prices or remove unavailable courses.'),
				button('Refresh', 'read'),
			);
		else {
			const total = part('div', 'total');
			total.append(
				node('strong', cart.changed ? 'Updated total' : 'Total'),
				node('strong', 'INR ' + money(cart.total_minor)),
			);
			bag.append(total);
			if (cart.changed)
				bag.append(
					part('p', 'warning', 'Prices have changed. Review the updated amounts.'),
					button('Accept updated prices', 'accept'),
				);
			else if (keys.length) bag.append(studentPanel(cart.student || {}));
		}
		layout.append(list, bag);
		root.replaceChildren(layout, status);
		if (available.length) root.append(extras);
	}
	function studentPanel(student) {
		const panel = node('section');
		panel.className = 'oac-student';
		panel.append(node('h3', student.verified ? 'Email verified' : 'Next step · Student verification'));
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
		notice.className = ['verified', 'reserved'].includes(student.message)
			? 'oc-success'
			: student.message === 'sent'
			? ''
			: 'oc-warning';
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
				otp ? 'Verify code' : student.pending ? 'Send another code' : 'Send verification code',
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
			if (student.pending) {
				form('code');
				const resend = node('details');
				resend.append(node('summary', 'Resend code or change email'));
				form('email');
				resend.append(panel.lastElementChild);
				panel.append(resend);
			} else {
				panel.append(node('p', 'Use your student email to check existing enrolments.'));
				form('email');
			}
		} else {
			if (student.message === 'reserved') {
				panel.append(button('Proceed to GHL checkout', 'checkout'));
			}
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
						check: 'Checking enrolments…',
						reserve: 'Reserving courses…',
						checkout: 'Validating GHL checkout…',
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
				window.location.assign(cart.student.checkout);
				return;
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
