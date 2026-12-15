/** @jsxRuntime classic */
/** @jsx createElement */
import { createElement, createRoot, useEffect, useRef, useState } from '@wordpress/element';
import { Button, Notice, Spinner, TextControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import Courses from './courses';
import './index.css';

const routes = {
	dashboard: 'overview',
	courses: 'catalogue',
	diagnostics: 'diagnostics',
	settings: 'settings',
};
const date = (ts) => (ts ? new Date(ts * 1000).toLocaleString() : '—');
const yes = (v) => (v ? __('Yes', 'oac-commerce') : __('No', 'oac-commerce'));

export function request(path, method = 'GET', data) {
	return apiFetch({
		path: '/oac-commerce/v1/' + path,
		method,
		data,
		headers: { 'X-WP-Nonce': window.oacAdmin.nonce },
		cache: 'no-store',
	});
}

function connection(status) {
	const test = status.connection;
	if (!test) return __('No recorded test', 'oac-commerce');
	return (
		(test.success ? __('Verified', 'oac-commerce') : __('Failed', 'oac-commerce')) +
		' · ' +
		date(test.at)
	);
}

function Facts({ items }) {
	return (
		<dl className="oac-facts">
			{Object.entries(items).map(([label, value]) => (
				<div key={label}>
					<dt>{label}</dt>
					<dd>{value}</dd>
				</div>
			))}
		</dl>
	);
}

function Summary({ data, diagnostics }) {
	const s = data.status;
	const info = {
		'Plugin version': s.version,
		Environment: s.environment,
		'Location connection': connection(s),
		'Last verified': date(s.connection?.lastSuccess),
		'Last catalogue refresh': date(s.lastRefresh),
		Cache: s.cache,
	};
	const details = diagnostics
		? {
				WordPress: s.wordpress,
				PHP: s.php,
				'Credential present': yes(s.credential),
				'Location configured': yes(s.location),
				'Store configured': yes(s.store),
				'Connection error': s.connection?.error || '—',
				'Last refresh attempt': date(s.refresh?.at),
				'Refresh error': s.refresh?.error || '—',
		  }
		: {};
	return (
		<div>
			{!diagnostics && (
				<div className="oac-counts">
					{Object.entries({
						Configured: data.total,
						Enabled: data.enabled,
						Disabled: data.total - data.enabled,
						Eligible: data.eligible ?? '—',
					}).map(([key, value]) => (
						<section key={key}>
							<span>{key}</span>
							<strong>{value}</strong>
						</section>
					))}
				</div>
			)}
			<Facts items={{ ...info, ...details }} />
			{!diagnostics && (
				<nav className="oac-actions" aria-label="OAC shortcuts">
					{['Courses', 'Settings', 'Diagnostics'].map((label) => (
						<Button
							key={label}
							variant="secondary"
							href={window.oacAdmin.base + label.toLowerCase()}
						>
							{label}
						</Button>
					))}
				</nav>
			)}
		</div>
	);
}

function Settings({ data, run, busy }) {
	const [ids, setIds] = useState(data.ids);
	useEffect(() => setIds(data.ids), [data.ids.location_id, data.ids.store_id]);
	const dirty = Object.keys(ids).some((k) => ids[k] !== data.ids[k]);
	return (
		<div className="oac-panel">
			<form
				onSubmit={(e) => {
					e.preventDefault();
					if (dirty) run('settings', 'PUT', { ids }, 'Settings saved.');
				}}
			>
				{['location_id', 'store_id'].map((k) => (
					<TextControl
						key={k}
						label={k === 'location_id' ? 'GHL Location ID' : 'GHL Store ID'}
						required={k === 'location_id'}
						pattern="[A-Za-z0-9]{1,64}"
						maxLength={64}
						value={ids[k]}
						disabled={busy}
						onChange={(v) => setIds({ ...ids, [k]: v })}
					/>
				))}
				<p>Changing identifiers switches to the mappings for that location and store.</p>
				<Button type="submit" variant="primary" disabled={busy || !dirty}>
					Save settings
				</Button>
			</form>
			<h2>Location connection</h2>
			<p>Server credential: {data.status.credential ? 'Configured' : 'Missing'}</p>
			<p>{connection(data.status)}</p>
			{data.status.connection?.error && <p>{data.status.connection.error}</p>}
			<Button
				variant="secondary"
				disabled={busy || dirty || !ids.location_id}
				onClick={() =>
					run('connection', 'POST', {}, 'Connection verified. The location matches the saved ID.')
				}
			>
				Test saved connection
			</Button>
		</div>
	);
}

function message(e) {
	return /^oac_[a-z_]+$/.test(e?.code)
		? e.message
		: __('Request failed. Reload and check your session.', 'oac-commerce');
}

export function App({ page }) {
	const [data, setData] = useState(null);
	const [busy, setBusy] = useState(false);
	const [notice, setNotice] = useState(null);
	const lock = useRef(false);
	const sequence = useRef(0);
	const read = async () => {
		const id = ++sequence.current;
		const value = await request(routes[page]);
		if (id === sequence.current) setData(value);
	};
	useEffect(() => {
		read().catch((e) => setNotice({ status: 'error', text: message(e) }));
		return () => {
			sequence.current++;
		};
	}, [page]);
	useEffect(() => {
		if (!data?.status.remaining) return;
		const expire = () =>
			setData(
				(old) =>
					old && {
						...old,
						eligible: null,
						status: { ...old.status, cache: 'Expired', remaining: 0 },
						rows: old.rows?.map((r) => ({ ...r, eligible: false, quote: null })),
					},
			);
		const timer = setTimeout(expire, data.status.remaining * 1000);
		return () => clearTimeout(timer);
	}, [data]);
	async function run(path, method, body, success) {
		if (lock.current) return false;
		lock.current = true;
		setBusy(true);
		setNotice(null);
		let saved = false;
		try {
			await request(path, method, { ...body, revision: data.revision });
			saved = true;
			await read();
			setNotice({ status: 'success', text: success });
			return true;
		} catch (e) {
			if (saved || e?.code === 'oac_conflict') setData(null);
			else if (path === 'catalogue/refresh' || path === 'connection') {
				try {
					await read();
				} catch {
					setData(null);
				}
			}
			setNotice({
				status: 'error',
				text: saved ? 'Changes submitted. Reload to verify the latest state.' : message(e),
			});
			return false;
		} finally {
			lock.current = false;
			setBusy(false);
		}
	}
	const alert = notice && (
		<Notice status={notice.status} isDismissible={!!data} onRemove={() => setNotice(null)}>
			{notice.text}
		</Notice>
	);
	return (
		<main aria-busy={busy || (!data && !notice)}>
			<h1>
				OAC Commerce{' '}
				<span>{page === 'dashboard' ? 'Overview' : page[0].toUpperCase() + page.slice(1)}</span>
			</h1>
			{alert}
			{busy || (!data && !notice) ? (
				<div role="status">
					<Spinner /> {busy ? 'Updating…' : 'Loading…'}
				</div>
			) : null}
			{!data && notice && (
				<Button variant="secondary" onClick={() => window.location.reload()}>
					Reload
				</Button>
			)}
			{data &&
				(page === 'courses' ? (
					<Courses {...{ data, run, busy, request, alert }} />
				) : page === 'settings' ? (
					<Settings {...{ data, run, busy }} />
				) : (
					<Summary data={data} diagnostics={page === 'diagnostics'} />
				))}
		</main>
	);
}
const root = document.getElementById('oac-admin');
if (root && window.oacAdmin)
	createRoot(root).render(<App page={window.oacAdmin.page.replace('oac-', '')} />);
