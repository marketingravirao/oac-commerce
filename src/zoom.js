/** @jsxRuntime classic */
/** @jsx createElement */
import { createElement, useEffect, useState } from '@wordpress/element';
import { CheckboxControl, Notice, Spinner } from '@wordpress/components';
import { Activity, CheckCircle2, Copy, KeyRound, ListChecks, RefreshCw, Trash2, Video, Webhook } from 'lucide-react';
import { toast } from 'sonner';
import { Badge, Button, Card } from './ui';

// Zoom Integration (includes/class-zoom.php), shown under OAC Commerce → Settings.
// Saved credentials are never sent back here: only whether each is saved (and the last 4 characters of the IDs).

const when = (ts) => (ts ? new Date(ts * 1000).toLocaleString() : '—');
const kinds = { manual: 'Sync now', scheduled: 'Automatic check', initial: 'First import', webhook: 'Zoom webhook', test: 'Connection test', settings: 'Settings' };

const fields = [
	{
		key: 'account_id',
		label: 'Account ID',
		help: 'In your Zoom app, open “App Credentials” and copy the Account ID.',
	},
	{
		key: 'client_id',
		label: 'Client ID',
		help: 'On the same “App Credentials” page, copy the Client ID.',
	},
	{
		key: 'client_secret',
		label: 'Client Secret',
		help: 'On the same page, copy the Client Secret. Treat it like a password: it is encrypted here and never shown again.',
	},
	{
		key: 'webhook_secret',
		label: 'Webhook Secret Token',
		help: 'In your Zoom app, open the “Feature” page and copy the Secret Token. Zoom uses it to sign every message it sends, so the website can tell real Zoom messages from fakes.',
	},
];

function message(e) {
	return /^oac_[a-z_]+$/.test(e?.code) ? e.message : 'Request failed. Reload and check your session.';
}

async function copy(text) {
	try {
		if (navigator.clipboard?.writeText) {
			await navigator.clipboard.writeText(text);
		} else {
			const area = document.createElement('textarea');
			area.value = text;
			area.setAttribute('readonly', '');
			area.style.position = 'fixed';
			area.style.opacity = '0';
			document.body.appendChild(area);
			area.select();
			const done = document.execCommand('copy');
			area.remove();
			if (!done) throw new Error('copy');
		}
		toast.success('Copied to clipboard.');
	} catch {
		toast.error('Copying is not allowed here. Select the text and copy it yourself.');
	}
}

export default function ZoomSettings({ request }) {
	const [data, setData] = useState(null);
	const [error, setError] = useState('');
	const [busy, setBusy] = useState('');
	const [values, setValues] = useState({ account_id: '', client_id: '', client_secret: '', webhook_secret: '' });
	const [auto, setAuto] = useState(true);
	const [clearing, setClearing] = useState(false);
	const load = async () => {
		try {
			const next = await request('zoom');
			setData(next);
			setAuto(next.auto_sync);
			setError('');
		} catch (e) {
			setError(message(e));
		}
	};
	useEffect(() => {
		load();
	}, []);
	async function act(name, path, method, body, done) {
		setBusy(name);
		try {
			const result = await request(path, method, body);
			toast.success(done(result));
			return true;
		} catch (e) {
			toast.error(message(e));
			setError(message(e));
			return false;
		} finally {
			await load();
			setBusy('');
		}
	}
	if (!data) {
		return (
			<Card title="Zoom Integration" icon={Video}>
				{error ? <Notice status="error" isDismissible={false}>{error}</Notice> : <p role="status"><Spinner /> Loading…</p>}
			</Card>
		);
	}
	const typed = Object.values(values).some((v) => v.trim());
	const dirty = typed || auto !== data.auto_sync;
	const connection = data.connection;
	const status = !data.key_ready
		? ['Encryption key missing', { warn: true }]
		: !data.configured
		? ['Not set up', { warn: true }]
		: connection?.ok
		? ['Connected', { good: true }]
		: connection
		? ['Connection failed', { warn: true }]
		: ['Saved, not tested yet', {}];
	return (
		<div className="oac-zoom">
			<div className="oac-zoom-head line spread">
				<div>
					<h2 className="oac-zoom-title">
						<Video aria-hidden="true" />
						Zoom Integration
					</h2>
					<p>
						Brings your scheduled Zoom meetings into Live Sessions automatically. Zoom stays in charge of the
						meeting itself (topic, date, time, length, link, passcode); you add the course, description and
						publishing in Live Sessions.
					</p>
				</div>
				<Badge {...status[1]}>{status[0]}</Badge>
			</div>
			{!data.key_ready && (
				<Notice status="error" isDismissible={false}>
					The encryption key is missing, so Zoom credentials cannot be saved safely. Your web developer must add
					<code> OAC_ZOOM_ENCRYPTION_KEY </code> to wp-config.php (a random text of at least 32 characters).
				</Notice>
			)}
			<div className="panels">
				<form
					onSubmit={async (e) => {
						e.preventDefault();
						const ok = await act('save', 'zoom', 'PUT', { ...values, auto_sync: auto }, () => 'Zoom settings saved.');
						if (ok) setValues({ account_id: '', client_id: '', client_secret: '', webhook_secret: '' });
					}}
				>
					<Card title="Credentials" icon={KeyRound}>
						<p className="oac-zoom-intro">
							Saved values are encrypted and never shown again. To change one, type the new value; leave a box
							empty to keep what is saved.
						</p>
						{fields.map((f) => {
							const saved = data.fields[f.key];
							return (
								<div className="oac-zoom-field" key={f.key}>
									<label>
										<span className="line spread">
											{f.label}
											{saved.saved ? (
												<Badge good={saved.readable} warn={!saved.readable}>
													{saved.readable ? 'Saved' + (saved.hint ? ' · ends in ' + saved.hint : '') : 'Saved, unreadable'}
												</Badge>
											) : (
												<Badge warn>Not saved</Badge>
											)}
										</span>
										<input
											type="password"
											autoComplete="off"
											spellCheck={false}
											value={values[f.key]}
											placeholder={saved.saved ? '•••••••• (saved)' : ''}
											disabled={!data.key_ready || !!busy}
											onChange={(e) => setValues({ ...values, [f.key]: e.target.value })}
										/>
									</label>
									<small>{f.help}</small>
									{saved.saved && !saved.readable && (
										<p role="alert" className="oac-field-error">
											This value can no longer be decrypted (the encryption key changed). Type it again.
										</p>
									)}
								</div>
							);
						})}
						<CheckboxControl
							label="Check Zoom automatically every 15 minutes"
							checked={auto}
							disabled={!!busy}
							onChange={setAuto}
							help="Recommended. Webhooks bring most changes within a minute; this regular check catches anything a webhook missed. Turn it off only while you are setting things up."
						/>
						<div className="oac-actions">
							{data.configured && (clearing ? (
								<>
									<Button variant="danger-outline" disabled={!!busy} onClick={async () => { await act('clear', 'zoom', 'PUT', { clear: true }, () => 'Zoom credentials removed. Sessions already imported stay.'); setClearing(false); }}>
										<Trash2 aria-hidden="true" />Confirm removal
									</Button>
									<Button onClick={() => setClearing(false)}>Keep them</Button>
								</>
							) : (
								<Button variant="danger-outline" disabled={!!busy} onClick={() => setClearing(true)}>
									<Trash2 aria-hidden="true" />Remove credentials
								</Button>
							))}
							<Button type="submit" variant="primary" disabled={!data.key_ready || !dirty || !!busy}>
								{busy === 'save' ? 'Saving…' : 'Save Zoom settings'}
							</Button>
						</div>
					</Card>
				</form>
				<div className="stack">
					<Card title="Connection and synchronisation" icon={Activity}>
						<dl>
							<div><dt>Connection status</dt><dd>{status[0]}</dd></div>
							<div><dt>Last connection test</dt><dd>{connection ? when(connection.at) + (connection.ok ? ' · passed' : ' · failed') : 'Not tested yet'}</dd></div>
							<div><dt>Last successful synchronisation</dt><dd>{when(data.last_success)}</dd></div>
							<div><dt>Last synchronisation</dt><dd>{data.last_sync ? when(data.last_sync.at) + (data.last_sync.ok ? ' · succeeded' : ' · had problems') : '—'}</dd></div>
							<div><dt>Next automatic check</dt><dd>{data.next_run ? when(data.next_run) : data.auto_sync ? 'After the credentials are saved' : 'Off'}</dd></div>
						</dl>
						{connection && !connection.ok && <Notice status="warning" isDismissible={false}>{connection.message}</Notice>}
						{data.last_sync && !data.last_sync.ok && <Notice status="warning" isDismissible={false}>{data.last_sync.message}</Notice>}
						<div className="line oac-zoom-buttons">
							<Button disabled={!data.configured || !!busy} onClick={() => act('test', 'zoom/test', 'POST', {}, (r) => r.message)}>
								<CheckCircle2 aria-hidden="true" />
								{busy === 'test' ? 'Testing…' : 'Test connection'}
							</Button>
							<Button variant="primary" disabled={!data.configured || !!busy} onClick={() => act('sync', 'zoom/sync', 'POST', {}, (r) => r.message)}>
								<RefreshCw aria-hidden="true" />
								{busy === 'sync' ? 'Synchronising…' : 'Sync now'}
							</Button>
						</div>
						<small>
							“Test connection” signs in to Zoom and checks the three permissions. “Sync now” reads every
							upcoming meeting and updates Live Sessions; new meetings are published straight away.
						</small>
					</Card>
					<Card title="Webhook" icon={Webhook}>
						<p className="oac-zoom-intro">
							Zoom sends a message to this address whenever a meeting is created, changed or deleted, so Live
							Sessions update within a minute.
						</p>
						<div className="oac-zoom-url">
							<code>{data.webhook.url}</code>
							<Button onClick={() => copy(data.webhook.url)}>
								<Copy aria-hidden="true" />
								Copy URL
							</Button>
						</div>
						<dl>
							<div><dt>Secret Token</dt><dd>{data.webhook.ready ? 'Saved' : 'Not saved yet'}</dd></div>
							<div><dt>Address confirmed by Zoom</dt><dd>{when(data.webhook.validated)}</dd></div>
							<div><dt>Last message from Zoom</dt><dd>{data.webhook.last ? when(data.webhook.last.at) + ' · ' + data.webhook.last.event : '—'}</dd></div>
							{data.webhook.rejected && (
								<div><dt>Last refused message</dt><dd>{when(data.webhook.rejected.at)} · {{ stale: 'too old', bad_signature: 'wrong signature', unsigned: 'not signed' }[data.webhook.rejected.reason] || data.webhook.rejected.reason}</dd></div>
							)}
						</dl>
					</Card>
				</div>
			</div>

			<Card title="How to connect Zoom (once)" icon={ListChecks}>
				<ol className="oac-zoom-steps">
					<li>
						Sign in at <a href="https://marketplace.zoom.us/" target="_blank" rel="noreferrer">marketplace.zoom.us</a> with a
						Zoom <b>admin</b> account. Choose <b>Develop → Build App</b>, then <b>Server-to-Server OAuth App</b>, and give it a name
						such as “Website Live Sessions”.
					</li>
					<li>
						On <b>App Credentials</b>, copy the <b>Account ID</b>, <b>Client ID</b> and <b>Client Secret</b> into the boxes above.
					</li>
					<li>
						On <b>Scopes</b>, choose <b>Add Scopes</b> and add exactly these three (all read-only):
						<ul className="oac-zoom-scopes">
							{data.scopes.map((s) => (
								<li key={s}>
									<code>{s}</code>
									<Button aria-label={'Copy ' + s} onClick={() => copy(s)}>
										<Copy aria-hidden="true" />
									</Button>
								</li>
							))}
						</ul>
					</li>
					<li>
						On the <b>Feature</b> page, copy the <b>Secret Token</b> into “Webhook Secret Token” above, and press
						<b> Save Zoom settings</b>. Save before the next step: Zoom checks the address straight away.
					</li>
					<li>
						On the same page, turn on <b>Event Subscriptions</b> and choose <b>Add Event Subscription</b>. Paste the
						webhook URL from the “Webhook” box (use <b>Copy URL</b>) as the endpoint, choose <b>Add Events → Meeting</b>, and tick
						<b> Meeting has been created</b>, <b>Meeting has been updated</b> and <b>Meeting has been deleted</b>. Press
						<b> Validate</b>: it should say “Validated”. Then <b>Save</b>.
					</li>
					<li>
						Open <b>Activation</b> and press <b>Activate your app</b>.
					</li>
					<li>
						Back here, press <b>Test connection</b>, then <b>Sync now</b>. Your upcoming meetings appear in
						<b> OAC Commerce → Live Sessions</b>, already published: add the course and description to each.
					</li>
				</ol>
			</Card>

			<div className="gridbox">
				<div className="line spread tools">
					<strong>Synchronisation history</strong>
					<small>The latest 30 events. Errors show Zoom’s own explanation; secrets are never written here.</small>
				</div>
				<div className="scroll" tabIndex={0} role="region" aria-label="Synchronisation history">
					<table>
						<thead>
							<tr><th>When</th><th>What</th><th>Result</th><th>Details</th></tr>
						</thead>
						<tbody>
							{data.log.map((entry, i) => (
								<tr key={i}>
									<td>{when(entry.at)}</td>
									<td>{kinds[entry.kind] || entry.kind}</td>
									<td><Badge good={entry.ok} warn={!entry.ok}>{entry.ok ? 'OK' : 'Problem'}</Badge></td>
									<td className="oac-cell-wrap">{entry.message}</td>
								</tr>
							))}
						</tbody>
					</table>
				</div>
				{!data.log.length && <p className="empty">Nothing yet. Save the credentials and press “Test connection”.</p>}
			</div>
		</div>
	);
}
