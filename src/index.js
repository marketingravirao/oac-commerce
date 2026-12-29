/** @jsxRuntime classic */
/** @jsx createElement */
import { createElement, createRoot, useEffect, useRef, useState } from '@wordpress/element';
import { Notice, Spinner, TextControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import Courses from './courses';
import Enquiries from './enquiries';
import StudentsPage from './students';
import Sessions from './sessions';
import ZoomSettings from './zoom';
import './generated.css';
import './index.css';
import { Card, Button, Badge } from './ui';
import { toast, Toaster } from 'sonner';
import {
	BookOpen,
	CheckCircle2,
	Settings2,
	Plug,
	Database,
	Activity,
	KeyRound,
	Server,
	Store,
	ArrowUpRight,
	RefreshCw,
	Trash2,
	Copy,
	Tags,
} from 'lucide-react';

const routes = {
	dashboard: 'overview',
	courses: 'catalogue',
	diagnostics: 'diagnostics',
	settings: 'settings',
	enquiries: 'enquiries',
	students: 'students',
	sessions: 'sessions',
};
const titles = { dashboard: 'Overview', sessions: 'Live Sessions' };
const date = (ts) => {
	const value = Number(ts);
	const parsed = new Date(value * 1000);
	return Number.isFinite(value) && value > 0 && !Number.isNaN(parsed.getTime())
		? parsed.toLocaleString()
		: '—';
};
// An enrolment job that is not finished or has an action waiting starts open on Diagnostics.
const needsAttention = (job) =>
	!/^complete/.test(job.status || '') || !!(job.retryable || job.retry_nowable || job.tags_repairable);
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
		<dl>
			{Object.entries(items).map(([k, v]) => (
				<div key={k}>
					<dt>{k}</dt>
					<dd>{v}</dd>
				</div>
			))}
		</dl>
	);
}
function Health({ s }) {
	return (
		<Card icon={Plug} title="GoHighLevel">
			<Badge good={s.connection?.success}>{connection(s)}</Badge>
			<Facts
				items={{
					'Last verified': date(s.connection?.lastSuccess),
					'Credential present': yes(s.credential),
				}}
			/>
		</Card>
	);
}
function Env({ s }) {
	return (
		<Card icon={Server} title="Environment">
			<Facts
				items={{
					Environment: s.environment,
					'OAC Commerce': s.version,
					WordPress: s.wordpress,
					PHP: s.php,
				}}
			/>
		</Card>
	);
}
function DiagnosticEntries({ entries, onCopy, copyValues = false }) {
	const rows = Object.entries(entries || {});
	if (!rows.length) return <small>No recognised values.</small>;
	return (
		<div className="diagnostic-entries">
			{rows.map(([path, value]) => (
				<div className="diagnostic-entry" key={path}>
					<code className="diagnostic-path">{path}</code>
					<div className="diagnostic-value">
						<code>{String(value)}</code>
						{copyValues && (
							<Button
								aria-label={'Copy value for ' + path}
								title="Copy value"
								onClick={() => onCopy(String(value))}
							><Copy aria-hidden="true" /></Button>
						)}
					</div>
				</div>
			))}
		</div>
	);
}
function PaymentWebhook({ hook, busy, run, refresh }) {
	const [selected, select] = useState('');
	const [loading, setLoading] = useState(false);
	const [confirming, confirm] = useState(false);
	const [reprocessing, setReprocessing] = useState('');
	const [tagRepairing, setTagRepairing] = useState('');
	const [deleting, setDeleting] = useState('');
	const [picked, tickOrders] = useState([]); // Orders ticked for "Delete selected".
	const [bulkConfirm, setBulkConfirm] = useState(false);
	const deletableIds = (hook.jobs || []).filter((job) => job.deletable).map((job) => job.id);
	const ticked = picked.filter((id) => deletableIds.includes(id)); // Drops orders already deleted.
	const allTicked = deletableIds.length > 0 && ticked.length === deletableIds.length;
	const event = hook.events.find((item) => item.id === selected) || hook.events[0];
	const json = event ? JSON.stringify(event, null, 2) : '';
	async function copy(text) {
		try {
			await navigator.clipboard.writeText(text);
			toast.success('Copied to clipboard.');
		} catch {
			toast.error('Clipboard unavailable. Select the text and copy it manually.');
		}
	}
	async function reload() {
		setLoading(true);
		try {
			await refresh();
			select('');
			confirm(false);
		} catch {
			toast.error('Could not refresh webhook diagnostics.');
		} finally {
			setLoading(false);
		}
	}
	return (
		<div className="payment-hook">
			<Card title="Payment webhook" icon={Activity}>
				<div className="line spread">
					<code>POST {hook.endpoint}</code>
					<Button onClick={() => copy(hook.endpoint)}>Copy URL</Button>
				</div>
				<Facts items={{
					'Webhook secret': <Badge good={hook.configured}>{hook.configured ? 'Configured' : 'Missing or invalid'}</Badge>,
					'Diagnostic mode': hook.enabled ? 'On' : 'Off',
					'Enrolment processing': hook.enrolment_writes_enabled ? 'Enabled — live payments' : 'Disabled — enrolment settings are not complete',
					'Last received': date(hook.last?.at),
					Authentication: hook.last?.authentication || 'No request',
					Validation: [hook.last?.validation, hook.last?.location && 'Location ' + hook.last.location.toLowerCase()].filter(Boolean).join(' · ') || 'No request',
				}} />
				<small>
					Latest 10 accepted deliveries · 24-hour retention ·
					{hook.processing_enabled ? ' live enrolment processing enabled' : ' diagnostics only; no GHL writes'}
				</small>
			</Card>
			<div className="payment-diagnostics">
				{hook.processing_health && (
					<Card title="Background processing health" icon={Activity}>
						<Facts items={{
							'CLI execution eligibility': hook.processing_health.cli_execution_eligible ? 'Eligible' : 'Blocked',
							'Processing blocked reason': hook.processing_health.blocked_reason || 'None',
							'Last worker execution': date(hook.processing_health.last_worker_execution_at),
							'Last successful queue recovery': date(hook.processing_health.last_successful_recovery_at),
							'Stranded queued orders': hook.processing_health.stranded_queued_orders ?? 0,
							'Next scheduled processing event': date(hook.processing_health.next_processing_event_at),
							'Next queue recovery': date(hook.processing_health.next_recovery_event_at),
							'Queue recovery error': hook.processing_health.last_recovery_error || 'None',
						}} />
					</Card>
				)}
				{hook.jobs?.length > 0 && (
					// Collapsible: the section, and each order in it. Orders that need attention start open.
					<details className="enrolment-jobs" open={hook.jobs.some(needsAttention)}>
						<summary>
							<h3>Enrolment processing</h3>
							<span className="enrolment-count">
								{hook.jobs.length} {hook.jobs.length === 1 ? 'order' : 'orders'}
								{hook.jobs.filter(needsAttention).length > 0 && ' · ' + hook.jobs.filter(needsAttention).length + ' need attention'}
							</span>
						</summary>
						{deletableIds.length > 0 && (
							<div className="line enrolment-bulk">
								<label>
									<input
										type="checkbox"
										checked={allTicked}
										onChange={(e) => tickOrders(e.target.checked ? deletableIds : [])}
									/>
									Select all finished orders
								</label>
								{ticked.length > 0 && (bulkConfirm ? (
									<div className="reprocess-confirmation">
										<p>Delete {ticked.length} {ticked.length === 1 ? 'order' : 'orders'} from this list? They are not processed again: a repeated payment webhook or the missed-payment check will still treat them as handled. Nothing changes in HighLevel.</p>
										<div className="line">
											<Button isDestructive disabled={busy} onClick={async () => {
												const deleted = await run(
													'diagnostics/enrolments/delete',
													'POST',
													{ ids: ticked, confirmed: true },
													ticked.length + (ticked.length === 1 ? ' order' : ' orders') + ' deleted from Diagnostics.',
												);
												if (deleted) {
													tickOrders([]);
													setBulkConfirm(false);
												}
											}}><Trash2 aria-hidden="true" />Confirm delete</Button>
											<Button disabled={busy} onClick={() => setBulkConfirm(false)}>Cancel</Button>
										</div>
									</div>
								) : (
									<>
										<span className="enrolment-count">{ticked.length} selected</span>
										<Button onClick={() => tickOrders([])}>Clear</Button>
										<Button isDestructive disabled={busy} onClick={() => setBulkConfirm(true)}>
											<Trash2 aria-hidden="true" />Delete selected
										</Button>
									</>
								))}
							</div>
						)}
						{hook.jobs.map((job) => (
							<div key={job.id} className="enrolment-row">
							{job.deletable ? (
								<input
									type="checkbox"
									aria-label={'Select order ' + job.order_id}
									checked={ticked.includes(job.id)}
									onChange={(e) => tickOrders(e.target.checked ? [...ticked, job.id] : ticked.filter((id) => id !== job.id))}
								/>
							) : <span aria-hidden="true" />}
							<details className="cardBox enrolment-job" open={needsAttention(job)}>
								<summary>
									<Activity aria-hidden="true" />
									<strong>Order {job.order_id}</strong>
									<Badge good={/^complete/.test(job.status || '')} warn={needsAttention(job)}>{job.status || 'unknown'}</Badge>
									<small>{job.items.length} {job.items.length === 1 ? 'course' : 'courses'} · {job.attempts} {job.attempts === 1 ? 'attempt' : 'attempts'}</small>
								</summary>
								<Facts items={{
									'Transaction': job.transaction_id,
									'Status': job.status,
									'Attempts': job.attempts,
									'Next scheduled retry': job.next_retry_at ? date(job.next_retry_at) : '—',
									'Last error': job.error || 'None',
									'Internal notification': job.notification || 'Not configured',
									'Manual reprocessings': job.manual_reprocess_count || 0,
									'Last manual reprocess': job.last_manual_reprocess?.at
										? date(job.last_manual_reprocess.at) + ' · '
											+ (job.last_manual_reprocess.action === 'retry_now' ? 'Retry now' : 'Reprocess')
											+ ' · ' + (job.last_manual_reprocess.user_id ? 'admin ' + job.last_manual_reprocess.user_id : 'admin —')
										: '—',
									'Manual tag repairs': job.tag_repair_count || 0,
									'Last tag repair': job.last_tag_repair?.at
										? date(job.last_tag_repair.at) + ' · ' + job.last_tag_repair.status
											+ ' · ' + (job.last_tag_repair.user_id ? 'admin ' + job.last_tag_repair.user_id : 'admin —')
											+ (job.last_tag_repair.error ? ' · ' + job.last_tag_repair.error : '')
										: '—',
								}} />
								{job.items.map((item) => (
									<div className="enrolment-item" key={item.line_id}>
										<strong>{item.course_key}</strong>
										<small>Line {item.line_id} · grant {item.grant} · record {item.record} · association {item.association} · tags {item.tags} · tag repair {item.tag_repair || '—'}</small>
									</div>
								))}
								{job.retryable && (
									<Button disabled={busy} onClick={() => run(
										'diagnostics/enrolments/' + job.id + '/retry',
										'POST',
										{},
										'Enrolment retry scheduled.',
									)}>Retry failed processing</Button>
								)}
								{(job.reprocessable || job.retry_nowable) && (reprocessing === job.id ? (
									<div className="reprocess-confirmation">
										<p>{job.retry_nowable
											? 'Run the scheduled retry now? Completed steps and payment, contact, course mapping, and duplicate checks will be preserved.'
											: 'Reprocess this order? Payment, contact, course mapping, and duplicate checks will run again. Completed steps will be preserved.'}</p>
										<div className="line">
											<Button disabled={busy} onClick={async () => {
												const queued = await run(
													'diagnostics/enrolments/' + job.id + '/reprocess',
													'POST',
													{ confirmed: true },
													job.retry_nowable ? 'Immediate retry queued.' : 'Order reprocessing queued.',
												);
												if (queued) setReprocessing('');
											}}>{job.retry_nowable ? 'Retry now' : 'Confirm reprocess'}</Button>
											<Button disabled={busy} onClick={() => setReprocessing('')}>Cancel</Button>
										</div>
									</div>
								) : (
									<Button disabled={busy} onClick={() => setReprocessing(job.id)}>
										{job.retry_nowable ? 'Retry now' : 'Reprocess order'}
									</Button>
								))}
								{job.tags_repairable && (tagRepairing === job.id ? (
									<div className="reprocess-confirmation">
										<p>Add and verify only missing student, customer and course tags. This will not repeat grants, records, associations or notifications.</p>
										<div className="line">
											<Button disabled={busy} onClick={async () => {
												const repaired = await run(
													'diagnostics/enrolments/' + job.id + '/repair-tags',
													'POST',
													{ confirmed: true },
													'Missing enrolment tags repaired and verified.',
												);
												if (repaired) setTagRepairing('');
											}}>Confirm tag repair</Button>
											<Button disabled={busy} onClick={() => setTagRepairing('')}>Cancel</Button>
										</div>
									</div>
								) : (
									<Button disabled={busy} onClick={() => setTagRepairing(job.id)}>
										<Tags aria-hidden="true" />Repair missing tags
									</Button>
								))}
								{job.deletable && (deleting === job.id ? (
									<div className="reprocess-confirmation">
										<p>Delete order {job.order_id} from this list? It is not processed again: a repeated payment webhook or the missed-payment check will still treat it as handled. Nothing changes in HighLevel.</p>
										<div className="line">
											<Button isDestructive disabled={busy} onClick={async () => {
												const deleted = await run(
													'diagnostics/enrolments/' + job.id + '/delete',
													'POST',
													{ confirmed: true },
													'Order ' + job.order_id + ' deleted from Diagnostics.',
												);
												if (deleted) setDeleting('');
											}}><Trash2 aria-hidden="true" />Confirm delete</Button>
											<Button disabled={busy} onClick={() => setDeleting('')}>Cancel</Button>
										</div>
									</div>
								) : (
									<Button isDestructive disabled={busy} onClick={() => setDeleting(job.id)}>
										<Trash2 aria-hidden="true" />Delete
									</Button>
								))}
							</details>
							</div>
						))}
					</details>
				)}
				{hook.reconciliation && (
					<Card title="Missed-payment reconciliation" icon={Database}>
						<Facts items={{
							'Status': hook.reconciliation.enabled ? 'Enabled' : 'Disabled',
							'Watermark': date(hook.reconciliation.watermark),
							'Last run': date(hook.reconciliation.last_at),
							'Last error': hook.reconciliation.last_error || 'None',
						}} />
						{Object.keys(hook.reconciliation.manual_review_orders || {}).length > 0 && (
							<details>
								<summary>Orders requiring manual review</summary>
								{Object.entries(hook.reconciliation.manual_review_orders).map(([order, reason]) => (
									<p key={order}><code>{order}</code> · {reason}</p>
								))}
							</details>
						)}
					</Card>
				)}
				<div className="diagnostic-toolbar diagnostic-actions" role="group" aria-label="Webhook diagnostic actions">
					<Button disabled={busy || loading} onClick={reload}>
						<RefreshCw aria-hidden="true" />{loading ? 'Refreshing…' : 'Refresh'}
					</Button>
					{hook.events.length > 0 && (confirming ? (
						<>
							<Button isDestructive disabled={busy || loading} onClick={async () => {
								if (await run('diagnostics/payment/clear', 'POST', {}, 'Webhook diagnostics cleared.')) confirm(false);
							}}><Trash2 aria-hidden="true" />Confirm clear</Button>
							<Button disabled={busy || loading} onClick={() => confirm(false)}>Cancel</Button>
						</>
					) : (
						<Button isDestructive disabled={busy || loading} onClick={() => confirm(true)}>
							<Trash2 aria-hidden="true" />Clear events
						</Button>
					))}
				</div>
				{event && (
					<>
						<div className="diagnostic-toolbar diagnostic-event-toolbar">
							<select aria-label="Recent webhook events" value={event.id} onChange={(e) => select(e.target.value)}>
								{hook.events.map((item) => <option key={item.id} value={item.id}>{date(item.at)} · {item.id.slice(0, 8)}</option>)}
							</select>
							<Button onClick={() => copy(json)}><Copy aria-hidden="true" />Copy sanitized JSON</Button>
						</div>
						<Card title="Payment identifiers" icon={KeyRound}>
							<p className="diagnostic-description">Identifiers recognised in this payment event.</p>
							<DiagnosticEntries entries={event.identifiers} onCopy={copy} copyValues />
						</Card>
						<Card title="Payment metadata" icon={Database}>
							<p className="diagnostic-description">Sanitized payment details captured from the webhook.</p>
							<DiagnosticEntries entries={event.metadata} onCopy={copy} />
						</Card>
						<Card title="Payload structure" icon={Activity}>
							<p className="diagnostic-description">Field paths and value types in the sanitized event.</p>
							<DiagnosticEntries entries={event.structure} onCopy={copy} />
							<details className="sanitized-json">
								<summary>View sanitized JSON</summary>
								<pre tabIndex={0}>{json}</pre>
							</details>
						</Card>
					</>
				)}
			</div>
		</div>
	);
}
function Summary({ data, diagnostics }) {
	const s = data.status;
	const events = [
		['Connection test', s.connection],
		['Catalogue refresh', s.refresh],
	]
		.filter(([, v]) => v?.at)
		.sort((a, b) => b[1].at - a[1].at);
	return (
		<div>
			{!diagnostics && (
				<div className="metrics">
					{[
						['Configured courses', data.total, BookOpen],
						['Enabled courses', data.enabled, CheckCircle2],
						['Needs configuration', data.incomplete ?? '—', Settings2],
					].map(([name, count, I]) => (
						<Card key={name} title={name} icon={I}>
							<b>{count}</b>
						</Card>
					))}
				</div>
			)}
			<div className="panels">
				<Health s={s} />
				<Card title="Catalogue" icon={Database}>
					<Badge good={s.cache === 'Current'}>{s.cache}</Badge>
					<Facts
						items={{
							'Last successful sync': date(s.lastRefresh),
							'Last attempt': date(s.refresh?.at),
							'Sync status': s.syncStatus || 'Not attempted',
							'Store configured': yes(s.store),
						}}
					/>
				</Card>
				{diagnostics ? (
					<Env s={s} />
				) : (
					<Card title="Quick actions" icon={ArrowUpRight}>
						{['Courses', 'Settings', 'Diagnostics'].map((label) => (
							<a key={label} href={window.oacAdmin.base + label.toLowerCase()}>
								{label}
								<ArrowUpRight />
							</a>
						))}
					</Card>
				)}
				{diagnostics ? (
					<Card title="API diagnostics" icon={Activity}>
						<Facts
							items={{
								'Location configured': yes(s.location),
								'Last test': date(s.connection?.at),
								'Refresh attempt': date(s.refresh?.at),
							}}
						/>
						<details>
							<summary>Recorded errors</summary>
							<p>{s.connection?.error || 'No recorded connection error'}</p>
							<p>{s.refresh?.error || 'No recorded refresh error'}</p>
						</details>
					</Card>
				) : (
					<Card title="Latest recorded activity" icon={Activity}>
						{events.length ? (
							events.map(([label, v]) => (
								<p key={label}>
									{label} · {v.success ? 'Succeeded' : 'Failed'}
									<small>{date(v.at)}</small>
								</p>
							))
						) : (
							<p>No recorded activity yet.</p>
						)}
					</Card>
				)}
			</div>
		</div>
	);
}
function Settings({ data, run, busy }) {
	const [ids, set] = useState(data.ids),
		[checkoutUrl, setCheckoutUrl] = useState(data.checkout_url || ''),
		s = data.status;
	const dirty = Object.keys(ids).some((k) => ids[k] !== data.ids[k]) || checkoutUrl !== (data.checkout_url || '');
	const valid = (k) => (k === 'store_id' && !ids[k]) || /^[a-zA-Z0-9]{1,64}$/.test(ids[k]);
	const validCheckout = (url) => !url || (
		url.length <= 500 &&
		/^https:\/\/(?:app|store)\.onlineastrologyclasses\.com\/[^\s#]*$/.test(url)
	);
	return (
		<div className="panels">
			<form
				onSubmit={(e) => {
					e.preventDefault();
					if (dirty) run('settings', 'PUT', { ids, checkout_url: checkoutUrl }, 'Settings saved.');
				}}
			>
				{['location_id', 'store_id'].map((k, i) => (
					<Card
						key={k}
						title={i ? 'Store configuration' : 'GoHighLevel configuration'}
						icon={i ? Store : Plug}
					>
						<label>
							{i ? 'Store ID' : 'Location ID'}
							<input
								value={ids[k]}
								onChange={(e) => set({ ...ids, [k]: e.target.value })}
								disabled={busy}
								aria-invalid={!valid(k)}
							/>
						</label>
						{!valid(k) && <p role="alert">Use 1–64 letters or digits.</p>}
						<small>
							{i
								? 'Required for catalogue refresh.'
								: 'Changing IDs switches the active mapping set.'}
						</small>
					</Card>
				))}
				<Card title="GHL checkout bridge" icon={ArrowUpRight}>
					<label>
						Checkout URL
						<input
							type="url"
							value={checkoutUrl}
							onChange={(e) => setCheckoutUrl(e.target.value)}
							disabled={busy}
							aria-invalid={!validCheckout(checkoutUrl)}
							maxLength={500}
						/>
					</label>
					{!validCheckout(checkoutUrl) && (
						<p role="alert">Use an HTTPS URL on app.onlineastrologyclasses.com or store.onlineastrologyclasses.com.</p>
					)}
					<small>Used only for the native GHL checkout handoff and redemption origin.</small>
				</Card>
				<div className="line spread tw-gap-3">
					{busy ? 'Updating…' : dirty ? 'Unsaved changes' : 'Saved settings'}
					<Button
						type="submit"
						variant="primary"
						disabled={busy || !dirty || !Object.keys(ids).every(valid) || !validCheckout(checkoutUrl)}
					>
						Save settings
					</Button>
				</div>
			</form>
			<div className="stack">
				<Card icon={Plug} title="Connection verification">
					<p>{connection(s)}</p>
					{s.connection?.error && <p>{s.connection.error}</p>}
					<Button
						disabled={busy || dirty || !ids.location_id}
						onClick={() =>
							run(
								'connection',
								'POST',
								{},
								'Connection verified. The location matches the saved ID.',
							)
						}
					>
						Test saved connection
					</Button>
				</Card>
				<Card title="Server credential" icon={KeyRound}>
					<Badge good={s.credential}>{s.credential ? 'Configured' : 'Missing'}</Badge>
				</Card>
				<Env s={s} />
			</div>
		</div>
	);
}
function message(e) {
	return /^oac_[a-z_]+$/.test(e?.code)
		? e.message
		: 'Request failed. Reload and check your session.';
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
			toast.success(success);
			setNotice({ status: 'success', text: success });
			return true;
		} catch (e) {
			if (saved || e?.code === 'oac_conflict') setData(null);
			else if (path === 'catalogue/refresh' || path === 'connection' || path.endsWith('/repair-tags') || path.startsWith('enquiries/') || path.startsWith('students/') || path.startsWith('sessions')) {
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
	const alert = notice?.status === 'error' && (
		<Notice status={notice.status} isDismissible={!!data} onRemove={() => setNotice(null)}>
			{notice.text}
		</Notice>
	);
	return (
		<main aria-busy={busy || (!data && !notice)}>
			<Toaster position="bottom-right" toastOptions={{ unstyled: true }} />
			<header className="line spread">
				<div>
					<small>OAC Commerce</small>
					<h1>{titles[page] || page[0].toUpperCase() + page.slice(1)}</h1>
				</div>
				{data && (
					<Badge>
						{data.status.environment} · v{data.status.version}
					</Badge>
				)}
			</header>
			{alert}
			{busy || (!data && !notice) ? (
				<div role="status" className="skeleton">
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
				) : page === 'sessions' ? (
					<Sessions {...{ data, run, busy }} />
				) : page === 'students' ? (
					<StudentsPage {...{ data, run, busy, request }} />
				) : page === 'enquiries' ? (
					<Enquiries {...{ data, run, busy }} />
				) : page === 'settings' ? (
					<>
						<Settings {...{ data, run, busy }} />
						<ZoomSettings request={request} />
					</>
				) : (
					<>
						<Summary data={data} diagnostics={page === 'diagnostics'} />
						{page === 'diagnostics' && data.paymentWebhook && (
							<PaymentWebhook hook={data.paymentWebhook} busy={busy} run={run} refresh={read} />
						)}
					</>
				))}
		</main>
	);
}
const root = document.getElementById('oac-admin');
if (root && window.oacAdmin)
	createRoot(root).render(<App page={window.oacAdmin.page.replace('oac-', '')} />);
