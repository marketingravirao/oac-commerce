(function () {
	'use strict';

	const checkout = document.querySelector('[data-oac-checkout]');
	const confirmation = document.querySelector('[data-oac-order-confirmation]');

	if (!checkout && /^#oac_checkout=[a-f0-9]{64}$/.test(window.location.hash)) {
		window.history.replaceState(null, '', window.location.pathname + window.location.search);
	}

	if (checkout && !checkout.dataset.initialized) {
		checkout.dataset.initialized = 'true';
		const iframe = checkout.querySelector('[data-oac-checkout-frame]');
		const loading = checkout.querySelector('[data-oac-checkout-loading]');
		const errorBox = checkout.querySelector('[data-oac-checkout-error]');
		const message = checkout.querySelector('[data-oac-checkout-message]');
		const fallback = checkout.querySelector('[data-oac-checkout-fallback]');
		const retry = checkout.querySelector('[data-oac-checkout-retry]');
		const token = /^#oac_checkout=([a-f0-9]{64})$/.exec(window.location.hash);
		const contextId = new URLSearchParams(window.location.search).get('oac_context') || '';
		let target;
		let timer;
		let failed = false;

		if (retry) {
			retry.addEventListener('click', function (event) {
				event.preventDefault();
				window.location.reload();
			});
		}

		function fail(text) {
			if (failed) return;
			failed = true;
			window.clearTimeout(timer);
			loading.hidden = true;
			if (message) message.textContent = text;
			errorBox.hidden = false;
			if (target && fallback) {
				fallback.href = target.href;
				fallback.hidden = false;
			}
		}

		async function initialize() {
			try {
				const origin = checkout.dataset.checkoutOrigin;
				const base = new URL(checkout.dataset.checkoutUrl);
				const confirmationUrl = new URL(checkout.dataset.confirmationUrl);
				const cartUrl = new URL(checkout.dataset.cartUrl);
				const resumeUrl = new URL(checkout.dataset.resumeUrl);
				const resumeNonce = checkout.dataset.resumeNonce;
				if (base.origin !== origin || !['https://app.onlineastrologyclasses.com', 'https://store.onlineastrologyclasses.com'].includes(origin)
					|| confirmationUrl.origin !== window.location.origin || confirmationUrl.pathname !== '/order-confirmation/'
					|| cartUrl.origin !== window.location.origin || cartUrl.pathname !== '/cart/'
					|| resumeUrl.origin !== window.location.origin || !resumeNonce
					|| (contextId && !/^oac_checkout_context_[a-f0-9]{32}$/.test(contextId))) {
					throw new Error('Checkout could not be initialized. Return to your cart and try again.');
				}

				window.history.replaceState(null, '', window.location.pathname + window.location.search);
				window.addEventListener('message', function (event) {
					if (failed) return;
					if (event.source !== iframe.contentWindow) return;
					const data = event.data;
					if (event.origin === origin && data && typeof data === 'object') {
						if (data.type === 'oac-checkout-ready') {
							window.clearTimeout(timer);
							loading.hidden = true;
							errorBox.hidden = true;
							iframe.hidden = false;
							if (Number.isFinite(data.height)) iframe.style.height = Math.min(2200, Math.max(560, data.height)) + 'px';
						} else if (data.type === 'oac-checkout-height' && Number.isFinite(data.height)) {
							iframe.style.height = Math.min(2200, Math.max(560, data.height)) + 'px';
						} else if (data.type === 'oac-checkout-error') {
							fail('Secure checkout could not be validated. Return to your cart or open checkout in a new tab.');
						}
					} else if (event.origin === window.location.origin && data && data.type === 'oac-order-confirmation-navigation') {
						window.location.assign(confirmationUrl.href);
					}
				});

				timer = window.setTimeout(function () {
					fail('Secure checkout is taking too long to initialize. Return to your cart or open checkout in a new tab.');
				}, 30000);
				let tokenValue = token ? token[1] : '';
				if (!tokenValue) {
					const response = await fetch(resumeUrl.href, {
						method: 'POST',
						credentials: 'same-origin',
						cache: 'no-store',
						headers: {
							'Content-Type': 'application/json',
							'Accept': 'application/json',
							'X-WP-Nonce': resumeNonce,
						},
						body: JSON.stringify({ context_id: contextId }),
					});
					const data = await response.json().catch(function () { return {}; });
					if (data && data.code === 'oac_checkout_already_confirmed') {
						window.clearTimeout(timer);
						window.location.assign(confirmationUrl.href);
						return;
					}
					if (!response.ok || !data || !/^[a-f0-9]{64}$/.test(data.token || '')) {
						throw new Error(data.message || 'Checkout could not be initialized. Return to your cart and try again.');
					}
					tokenValue = data.token;
				}

				if (failed) return;
				target = new URL(base.href);
				target.hash = 'oac_checkout=' + tokenValue;
				fallback.href = target.href;
				iframe.src = target.href;
			} catch (error) {
				fail(error.message || 'Checkout could not be initialized. Return to your cart and try again.');
			}
		}

		initialize();
	}

	if (window.parent !== window && /\/order-confirmation\/$/.test(window.location.pathname)) {
		window.parent.postMessage({ type: 'oac-order-confirmation-navigation' }, window.location.origin);
	}

	if (!confirmation) return;

	const statusBox = confirmation.querySelector('[data-oac-confirmation-status]');
	const courseList = confirmation.querySelector('[data-oac-confirmation-courses]');
	const coursesButton = confirmation.querySelector('[data-oac-my-courses]');
	// GHL can take minutes to record a paid retry after a failed attempt, so keep checking for about six minutes.
	const maxAttempts = 30;
	const waiting = ['pending', 'unavailable', 'cancelled', 'failed'];
	let attempts = 0;
	let finished = false;

	function checkAgain() {
		if (!finished && attempts < maxAttempts) window.setTimeout(checkStatus, attempts < 10 ? 5000 : 15000);
	}

	const copy = {
		pending: ['Payment verification pending', 'We are waiting for the payment provider to confirm your order. This page visit is not payment confirmation.'],
		unavailable: ['Payment status temporarily unavailable', 'We could not verify the order right now. This page will retry for a short time.'],
		not_found: ['Order not matched', 'We could not safely match this checkout to your account. Contact support if you completed a payment.'],
		review: ['Payment needs review', 'The payment details did not match the verified checkout. Contact support; no course access is inferred from this page.'],
		failed: ['Payment not confirmed', 'The payment system has not confirmed this payment. If money was debited, do not pay again: this page will keep checking for a few minutes. If it does not update, contact support with your payment reference. If no money was debited, you can return to your cart.'],
		cancelled: ['Payment not confirmed', 'The payment system has not confirmed this payment. If money was debited, do not pay again: this page will keep checking for a few minutes. If it does not update, contact support with your payment reference. If no money was debited, you can return to your cart.'],
	};

	function show(title, description) {
		statusBox.replaceChildren();
		const heading = document.createElement('h2');
		const text = document.createElement('p');
		heading.textContent = title;
		text.textContent = description;
		statusBox.append(heading, text);
	}

	function render(data) {
		const status = copy[data.status] ? data.status : 'unavailable';
		finished = !waiting.includes(status);
		show(copy[status][0], copy[status][1]);
	}

	function displayConfirmed(data) {
		let title = 'Payment confirmed';
		let description = 'Your payment has been verified directly with the payment system.';
		if (data.enrolment === 'completed') {
			title = 'Course enrolment completed';
			description = 'Your verified payment and course access are confirmed.';
		} else if (data.enrolment === 'review') {
			title = 'Payment confirmed · Course access needs review';
			description = 'Your payment is confirmed. Course access is being checked by support.';
		} else {
			title = 'Payment confirmed · Course enrolment processing';
			description = 'Your payment is confirmed. Course access is still being processed.';
		}
		if (data.reference) description += ' Order reference: ' + String(data.reference).slice(0, 8) + '.';
		if (data.cart_cleared === false) description += ' Your cart could not be updated automatically.';
		show(title, description);
		courseList.replaceChildren();
		if (Array.isArray(data.courses)) {
			data.courses.forEach(function (course) {
				if (!course || typeof course.name !== 'string') return;
				const item = document.createElement('li');
				const name = document.createElement('span');
				const state = document.createElement('span');
				name.textContent = course.name;
				state.textContent = course.status === 'completed' ? 'Access confirmed' : course.status === 'review' ? 'Needs review' : 'Processing';
				item.append(name, state);
				courseList.append(item);
			});
		}
		courseList.hidden = false;
		coursesButton.hidden = false;
		finished = 'completed' === data.enrolment || 'review' === data.enrolment;
	}

	async function checkStatus() {
		if (finished || attempts >= maxAttempts) return;
		++attempts;
		try {
			const response = await fetch(confirmation.dataset.statusUrl, {
				method: 'GET',
				mode: 'same-origin',
				credentials: 'same-origin',
				cache: 'no-store',
				headers: { 'X-WP-Nonce': confirmation.dataset.nonce, Accept: 'application/json' },
			});
			const data = await response.json();
			if (!response.ok || !data || typeof data.status !== 'string') throw new Error('unavailable');
			if ('confirmed' === data.status) {
				displayConfirmed(data);
				checkAgain();
				return;
			}
			render(data);
			checkAgain();
		} catch (error) {
			render({ status: 'unavailable' });
			checkAgain();
		}
	}

	checkStatus();
})();
