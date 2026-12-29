/** @jsxRuntime classic */
/** @jsx createElement */
import { createElement, useEffect, useMemo, useState } from '@wordpress/element';
import { Notice, Spinner } from '@wordpress/components';
import {
	useReactTable,
	getCoreRowModel,
	getPaginationRowModel,
	getSortedRowModel,
	flexRender,
} from '@tanstack/react-table';
import {
	AlertTriangle,
	ArrowUpDown,
	CalendarRange,
	ChevronDown,
	ChevronRight,
	Download,
	Ellipsis,
	ExternalLink,
	History,
	LogIn,
	LogOut,
	Mail,
	PencilLine,
	Search,
	Send,
	ShieldX,
	UserPlus,
	Users,
	UserCheck,
	Link2,
	Unlink,
	Inbox,
	Trash2,
} from 'lucide-react';
import { Badge, Button, Menu, Modal } from './ui';

// OAC Commerce → Students (includes/class-activity.php): every student account, and the log of what
// each one did: registrations, sign-ins, details given, email changes and HighLevel syncs.

const when = (ts) => (ts ? new Date(ts * 1000).toLocaleString() : '—');
const day = (ts) =>
	ts ? new Date(ts * 1000).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' }) : '—';
const ago = (ts) => {
	if (!ts) return 'Never';
	const s = Math.max(0, Date.now() / 1000 - ts);
	if (s < 60) return 'Just now';
	if (s < 3600) return Math.floor(s / 60) + ' min ago';
	if (s < 86400) return Math.floor(s / 3600) + ' h ago';
	if (s < 86400 * 30) return Math.floor(s / 86400) + ' d ago';
	return day(ts);
};
const plural = (n, one, many) => n + ' ' + (n === 1 ? one : many);
const isoDay = (date) => {
	const d = new Date(date);
	return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
};

// Event look: icon and tone. Warnings are things to look at; "good" means HighLevel is in step.
const look = {
	registered: [UserPlus, { good: true }],
	signed_in: [LogIn, {}],
	signed_out: [LogOut, {}],
	not_found: [ShieldX, { warn: true }],
	details_saved: [PencilLine, {}],
	details_from_ghl: [PencilLine, {}],
	email_changed: [Mail, { warn: true }],
	contact_linked: [Link2, { good: true }],
	contact_deleted: [Unlink, { warn: true }],
	ghl_synced: [Send, { good: true }],
	ghl_sync_failed: [AlertTriangle, { warn: true }],
};
const fieldLabels = {
	tab: 'Tab',
	name: 'Name',
	phone: 'Mobile',
	country: 'Country',
	region: 'State',
	terms: 'Terms accepted',
	marketing: 'Marketing consent',
	changed: 'Changed',
	filled: 'Filled from HighLevel',
	from: 'From',
	to: 'To',
	reason: 'Why',
	contact: 'HighLevel contact',
	highlevel: 'Already in HighLevel',
	error: 'Error',
	detail: 'HighLevel says',
	attempt: 'Attempt',
};
const show = (value) =>
	typeof value === 'boolean' ? (value ? 'Yes' : 'No') : Array.isArray(value) ? value.join(', ') || '—' : String(value ?? '—');

// One line that says what happened, for the table.
function summary(row) {
	const d = row.data || {};
	switch (row.event) {
		case 'registered':
			return [d.tab && 'via ' + d.tab, d.highlevel ? 'already in HighLevel' : d.highlevel === false && 'new to HighLevel']
				.filter(Boolean)
				.join(' · ');
		case 'signed_in':
			return d.tab ? 'via ' + d.tab : '';
		case 'details_saved':
			return d.changed?.length ? 'Changed: ' + d.changed.join(', ') : 'No changes';
		case 'details_from_ghl':
			return 'Filled: ' + (d.filled || []).join(', ');
		case 'email_changed':
			return (d.from || '?') + ' → ' + (d.to || '?');
		case 'contact_linked':
		case 'contact_deleted':
		case 'ghl_synced':
			return d.contact || '';
		case 'ghl_sync_failed':
			return [d.error, d.detail].filter(Boolean).join(': ');
		default:
			return '';
	}
}

function EventBadge({ event, labels }) {
	const [Icon, tone] = look[event] || [History, {}];
	return (
		<Badge {...tone}>
			<span className="oac-event">
				<Icon aria-hidden="true" />
				{labels[event] || event}
			</span>
		</Badge>
	);
}

function LeadBadge({ s }) {
	if (s.contact) return <Badge good>In HighLevel</Badge>;
	if (s.lead === 'failed') return <Badge warn>Sending failed</Badge>;
	if (s.lead === 'pending') return <Badge>Waiting to send</Badge>;
	return <Badge warn>Not in HighLevel</Badge>;
}

function csv(name, header, rows) {
	const cell = (v) => {
		const text = String(v ?? '');
		// Spreadsheet formula injection: a leading = + - @ is shown as text.
		const safe = /^[=+\-@\t\r]/.test(text) ? "'" + text : text;
		return /[",\n]/.test(safe) ? '"' + safe.replace(/"/g, '""') + '"' : safe;
	};
	const body = [header, ...rows].map((r) => r.map(cell).join(',')).join('\r\n');
	const url = URL.createObjectURL(new Blob(['\ufeff' + body], { type: 'text/csv;charset=utf-8' }));
	const a = document.createElement('a');
	a.href = url;
	a.download = name;
	document.body.appendChild(a);
	a.click();
	a.remove();
	setTimeout(() => URL.revokeObjectURL(url), 1000);
}

// Stat tiles.

function Stat({ icon: Icon, label, value, note, tone }) {
	return (
		<section className={'cardBox oac-stat' + (tone ? ' ' + tone : '')}>
			<h2>
				{label}
				<Icon aria-hidden="true" />
			</h2>
			<b>{value}</b>
			{note && <small>{note}</small>}
		</section>
	);
}

// The last 30 days: sign-ins and registrations per day, grouped bars on one axis.

const SERIES = [
	['signed_in', 'Sign-ins', 'var(--series-1)'],
	['registered', 'Registrations', 'var(--series-2)'],
];
function Trend({ series }) {
	const [hover, setHover] = useState(null);
	const [asTable, setAsTable] = useState(false);
	const W = 760;
	const H = 200;
	const pad = { l: 34, r: 8, t: 12, b: 26 };
	const max = Math.max(1, ...series.flatMap((d) => [d.signed_in, d.registered]));
	const step = max <= 4 ? 1 : Math.ceil(max / 4);
	const top = step * Math.ceil(max / step);
	const ticks = [];
	for (let v = 0; v <= top; v += step) ticks.push(v);
	const band = (W - pad.l - pad.r) / series.length;
	const bar = Math.max(2, Math.min(10, (band - 6) / 2 - 1));
	const y = (v) => pad.t + (H - pad.t - pad.b) * (1 - v / top);
	const label = (iso) =>
		new Date(iso + 'T00:00:00').toLocaleDateString(undefined, { day: 'numeric', month: 'short' });
	const totals = SERIES.map(([key]) => series.reduce((n, d) => n + d[key], 0));
	const refused = series.reduce((n, d) => n + d.not_found, 0);
	const tip = hover !== null && series[hover];
	// Rounded data end, square at the baseline.
	const path = (x, v, w) => {
		const top_ = y(v);
		const base = y(0);
		const r = Math.min(4, w / 2, base - top_);
		return `M${x},${base}V${top_ + r}Q${x},${top_} ${x + r},${top_}H${x + w - r}Q${x + w},${top_} ${x + w},${top_ + r}V${base}Z`;
	};
	return (
		<section className="cardBox oac-trend">
			<div className="line spread">
				<h2>
					<CalendarRange aria-hidden="true" />
					Last 30 days
				</h2>
				<div className="line oac-legend">
					{SERIES.map(([key, name, color], i) => (
						<span key={key}>
							<i style={{ background: color }} aria-hidden="true" />
							{name} <strong>{totals[i]}</strong>
						</span>
					))}
					<span className="oac-legend-plain">
						Refused sign-ins <strong>{refused}</strong>
					</span>
					<Button onClick={() => setAsTable(!asTable)} aria-pressed={asTable}>
						{asTable ? 'Show chart' : 'Show table'}
					</Button>
				</div>
			</div>
			{asTable ? (
				<div className="scroll oac-trend-table" tabIndex={0} role="region" aria-label="Activity per day">
					<table>
						<thead>
							<tr>
								<th>Day</th>
								<th>Sign-ins</th>
								<th>Registrations</th>
								<th>Refused sign-ins</th>
							</tr>
						</thead>
						<tbody>
							{[...series].reverse().map((d) => (
								<tr key={d.day}>
									<td>{label(d.day)}</td>
									<td>{d.signed_in}</td>
									<td>{d.registered}</td>
									<td>{d.not_found}</td>
								</tr>
							))}
						</tbody>
					</table>
				</div>
			) : (
				<div className="oac-chart" onMouseLeave={() => setHover(null)}>
					<svg viewBox={`0 0 ${W} ${H}`} role="img" aria-label={`Sign-ins and registrations per day: ${totals[0]} sign-ins and ${totals[1]} registrations in the last 30 days.`}>
						{ticks.map((v) => (
							<g key={v}>
								<line x1={pad.l} x2={W - pad.r} y1={y(v)} y2={y(v)} className={v ? 'grid' : 'axis'} />
								<text x={pad.l - 8} y={y(v) + 4} textAnchor="end">
									{v}
								</text>
							</g>
						))}
						{series.map((d, i) => {
							const x0 = pad.l + band * i + (band - (bar * 2 + 2)) / 2;
							return (
								<g key={d.day}>
									{hover === i && <rect className="hoverband" x={pad.l + band * i} y={pad.t} width={band} height={H - pad.t - pad.b} />}
									{SERIES.map(([key, , color], j) =>
										d[key] ? <path key={key} d={path(x0 + j * (bar + 2), d[key], bar)} style={{ fill: color }} /> : null,
									)}
									{(i % 5 === 0 || i === series.length - 1) && (
										<text x={pad.l + band * i + band / 2} y={H - 8} textAnchor="middle">
											{label(d.day)}
										</text>
									)}
									<rect
										className="hit"
										x={pad.l + band * i}
										y={pad.t}
										width={band}
										height={H - pad.t - pad.b}
										onMouseEnter={() => setHover(i)}
									/>
								</g>
							);
						})}
					</svg>
					{tip && (
						<div
							className="oac-tip"
							role="status"
							style={{
								left: (((pad.l + band * hover + band / 2) / W) * 100).toFixed(2) + '%',
								// Keep the tip inside the card at either end.
								transform: hover > series.length * 0.8 ? 'translateX(calc(-100% - 12px))' : hover < series.length * 0.2 ? 'translateX(12px)' : 'translateX(-50%)',
							}}
						>
							<strong>{label(tip.day)}</strong>
							{SERIES.map(([key, name, color]) => (
								<span key={key}>
									<i style={{ background: color }} aria-hidden="true" />
									{name} <b>{tip[key]}</b>
								</span>
							))}
							<span>
								Refused sign-ins <b>{tip.not_found}</b>
							</span>
						</div>
					)}
				</div>
			)}
		</section>
	);
}

// Students table.

const SEGMENTS = {
	all: ['All students', () => true],
	new7: ['Joined in the last 7 days', (s) => s.registered >= Date.now() / 1000 - 7 * 86400],
	active7: ['Signed in in the last 7 days', (s) => s.lastSignin >= Date.now() / 1000 - 7 * 86400],
	incomplete: ['Details missing', (s) => !s.complete],
	unsynced: ['Not in HighLevel', (s) => !s.contact],
	failed: ['Sending to HighLevel failed', (s) => s.lead === 'failed'],
	marketing: ['Marketing opt-in', (s) => s.marketing],
};

function Students({ data, openStudent, sync, busy }) {
	const [search, setSearch] = useState('');
	const [segment, setSegment] = useState('all');
	const [country, setCountry] = useState('');
	const all = data.students;
	const countries = useMemo(
		() => [...new Map(all.filter((s) => s.country).map((s) => [s.country, s.countryName || s.country])).entries()].sort((a, b) => a[1].localeCompare(b[1])),
		[all],
	);
	const rows = useMemo(() => {
		const q = search.trim().toLowerCase();
		const test = SEGMENTS[segment][1];
		return all.filter(
			(s) =>
				test(s) &&
				(!country || s.country === country) &&
				(!q || [s.name, s.email, s.phone, s.region, s.countryName, s.contact].join(' ').toLowerCase().includes(q)),
		);
	}, [all, search, segment, country]);
	const cols = [
		[
			'Student',
			(s) => (s.name || s.email).toLowerCase(),
			(s) => (
				<button className="oac-person" onClick={() => openStudent(s.id)}>
					<strong>{s.name || 'No name yet'}</strong>
					<small>{s.email}</small>
				</button>
			),
		],
		[
			'Location',
			(s) => s.countryName + s.region,
			(s) => (
				<div>
					{s.countryName || '—'}
					{s.region && <small>{s.region}</small>}
				</div>
			),
		],
		['Mobile', (s) => s.phone, (s) => s.phone || '—'],
		['Joined', (s) => s.registered, (s) => <span title={when(s.registered)}>{day(s.registered)}</span>],
		['Last sign-in', (s) => s.lastSignin, (s) => <span title={when(s.lastSignin)}>{ago(s.lastSignin)}</span>],
		['Sign-ins', (s) => s.signins, (s) => s.signins],
		[
			'Details',
			(s) => (s.complete ? 1 : 0),
			(s) => (s.complete ? <Badge good>Complete</Badge> : <Badge warn>Missing</Badge>),
		],
		[
			'HighLevel',
			(s) => (s.contact ? 2 : s.lead === 'pending' ? 1 : 0),
			(s) => (
				<div>
					<LeadBadge s={s} />
					{s.leadError && <small className="oac-cell-wrap">{s.leadError}</small>}
				</div>
			),
		],
		[
			'Actions',
			null,
			(s) => (
				<Menu
					label={'Actions for ' + (s.name || s.email)}
					items={[
						['View activity', () => openStudent(s.id)],
						...(s.contactUrl ? [['Open in HighLevel', () => window.open(s.contactUrl, '_blank', 'noopener')]] : []),
						...(s.contact ? [] : [['Send to HighLevel now', () => sync(s)]]),
						['Edit WordPress user', () => (window.location.href = s.editUrl)],
					]}
				>
					<Ellipsis />
				</Menu>
			),
		],
	].map(([id, accessorFn, render]) => ({
		id,
		accessorFn: accessorFn || undefined,
		header: id,
		cell: (ctx) => render(ctx.row.original),
		enableSorting: !!accessorFn,
		sortUndefined: 'last',
	}));
	const table = useReactTable({
		data: rows,
		columns: cols,
		getCoreRowModel: getCoreRowModel(),
		getSortedRowModel: getSortedRowModel(),
		getPaginationRowModel: getPaginationRowModel(),
		autoResetPageIndex: true,
		initialState: { pagination: { pageSize: 25, pageIndex: 0 }, sorting: [{ id: 'Joined', desc: true }] },
	});
	const exportRows = () =>
		csv(
			'students-' + isoDay(Date.now()) + '.csv',
			['Name', 'Email', 'Mobile', 'Country', 'State', 'Joined', 'Last sign-in', 'Sign-ins', 'Details complete', 'Terms accepted', 'Marketing consent', 'HighLevel contact', 'HighLevel status'],
			rows.map((s) => [
				s.name, s.email, s.phone, s.countryName, s.region, when(s.registered), s.lastSignin ? when(s.lastSignin) : '',
				s.signins, s.complete ? 'yes' : 'no', s.terms ? 'yes' : 'no', s.marketing ? 'yes' : 'no', s.contact,
				s.contact ? 'linked' : s.lead || 'not sent',
			]),
		);
	return (
		<div className="gridbox">
			<div className="line tools">
				<label className="lookup">
					<Search aria-hidden="true" />
					<input
						type="text"
						aria-label="Search students"
						placeholder="Search name, email, mobile, state…"
						value={search}
						onChange={(e) => setSearch(e.target.value)}
					/>
				</label>
				<select aria-label="Show" value={segment} onChange={(e) => setSegment(e.target.value)}>
					{Object.entries(SEGMENTS).map(([key, [name, test]]) => (
						<option key={key} value={key}>
							{name} ({all.filter(test).length})
						</option>
					))}
				</select>
				<select aria-label="Country" value={country} onChange={(e) => setCountry(e.target.value)}>
					<option value="">All countries</option>
					{countries.map(([code, name]) => (
						<option key={code} value={code}>
							{name}
						</option>
					))}
				</select>
				<Button onClick={exportRows} disabled={!rows.length}>
					<Download aria-hidden="true" />
					Export CSV
				</Button>
			</div>
			<Grid table={table} label="Students" />
			{!rows.length && (
				<p className="empty">
					<Inbox aria-hidden="true" /> {all.length ? 'No students match your filters.' : 'No student accounts yet.'}
				</p>
			)}
			<Pager table={table} count={plural(rows.length, 'student', 'students')} />
			{busy && <span className="screen-reader-text">Working…</span>}
		</div>
	);
}

function Grid({ table, label, rowClass }) {
	return (
		<div className="scroll" tabIndex={0} aria-label={label} role="region">
			<table>
				<thead>
					<tr>
						{table.getHeaderGroups()[0].headers.map((h) => (
							<th
								key={h.id}
								aria-sort={
									h.column.getIsSorted() ? (h.column.getIsSorted() === 'asc' ? 'ascending' : 'descending') : undefined
								}
							>
								{h.column.getCanSort() ? (
									<button onClick={h.column.getToggleSortingHandler()}>
										{h.id}
										<ArrowUpDown aria-hidden="true" />
									</button>
								) : (
									h.id
								)}
							</th>
						))}
					</tr>
				</thead>
				<tbody>
					{table.getRowModel().rows.map((r) => (
						<tr key={r.id} className={rowClass ? rowClass(r.original) : undefined}>
							{r.getVisibleCells().map((c) => (
								<td key={c.id} data-col={c.column.id}>
									{flexRender(c.column.columnDef.cell, c.getContext())}
								</td>
							))}
						</tr>
					))}
				</tbody>
			</table>
		</div>
	);
}

function Pager({ table, count }) {
	return (
		<footer className="line spread">
			{count} · Page {table.getState().pagination.pageIndex + 1} of {table.getPageCount() || 1}
			<div className="line">
				<Button disabled={!table.getCanPreviousPage()} onClick={() => table.previousPage()}>
					Previous
				</Button>
				<Button disabled={!table.getCanNextPage()} onClick={() => table.nextPage()}>
					Next
				</Button>
			</div>
		</footer>
	);
}

// Activity log: read from the server one page at a time.

const RANGES = [
	['', 'All time'],
	['0', 'Today'],
	['6', 'Last 7 days'],
	['29', 'Last 30 days'],
];

function useActivity(request, filter, page, perPage, nonce) {
	const [state, setState] = useState({ loading: true, rows: [], total: 0, pages: 1, error: '' });
	useEffect(() => {
		let live = true;
		setState((s) => ({ ...s, loading: true, error: '' }));
		request('students/activity?' + query(filter, page, perPage))
			.then((r) => live && setState({ loading: false, rows: r.rows, total: r.total, pages: r.pages, error: '' }))
			.catch(() => live && setState((s) => ({ ...s, loading: false, error: 'The activity log could not be read. Reload and try again.' })));
		return () => {
			live = false;
		};
	}, [JSON.stringify(filter), page, perPage, nonce]);
	return state;
}
function query(filter, page, perPage) {
	const p = new URLSearchParams();
	p.set('page', page);
	p.set('perPage', perPage);
	if (filter.events.length) p.set('event', filter.events.join(','));
	if (filter.search) p.set('search', filter.search);
	if (filter.student) p.set('student', filter.student);
	if (filter.from) p.set('from', filter.from);
	if (filter.to) p.set('to', filter.to);
	return p.toString();
}

function Activity({ request, labels, openStudent, nonce, run, busy, changed }) {
	const [events, setEvents] = useState([]);
	const [typed, setTyped] = useState('');
	const [search, setSearch] = useState('');
	const [from, setFrom] = useState('');
	const [to, setTo] = useState('');
	const [page, setPage] = useState(1);
	const [open, setOpen] = useState(null);
	const [exporting, setExporting] = useState(false);
	const [picked, pick] = useState([]); // Entry ids ticked on any page.
	const [everything, setEverything] = useState(false); // Every entry matching the filters.
	const [confirming, confirm] = useState(false);
	useEffect(() => {
		const t = setTimeout(() => setSearch(typed.trim()), 300);
		return () => clearTimeout(t);
	}, [typed]);
	const filter = { events, search, from, to };
	useEffect(() => {
		setPage(1);
		pick([]);
		setEverything(false);
	}, [JSON.stringify(filter)]);
	const log = useActivity(request, filter, page, 25, nonce);
	const pageIds = log.rows.map((r) => r.id);
	const pageTicked = pageIds.length > 0 && pageIds.every((id) => picked.includes(id));
	const tick = (ids, on) => {
		setEverything(false);
		pick((now) => (on ? [...new Set([...now, ...ids])] : now.filter((id) => !ids.includes(id))));
	};
	const chosen = everything ? log.total : picked.length;
	const filtered = events.length || search || from || to;
	const remove = async () => {
		const body = everything ? { all: true, filter: { event: events, search, from, to } } : { ids: picked };
		const words = plural(chosen, 'log entry', 'log entries');
		if (await run('students/activity/delete', 'POST', body, words + ' deleted.')) {
			pick([]);
			setEverything(false);
			confirm(false);
			setPage(1);
			changed();
		}
	};
	const range = (days) => {
		if (days === '') {
			setFrom('');
			setTo('');
			return;
		}
		const start = new Date();
		start.setDate(start.getDate() - Number(days));
		setFrom(isoDay(start));
		setTo(isoDay(Date.now()));
	};
	const toggle = (key) => setEvents((now) => (now.includes(key) ? now.filter((k) => k !== key) : [...now, key]));
	const exportLog = async () => {
		setExporting(true);
		try {
			const r = await request('students/activity?' + query(filter, 1, 5000));
			csv(
				'student-activity-' + isoDay(Date.now()) + '.csv',
				['Time', 'Event', 'Student', 'Email', 'What happened', 'Details', 'IP address'],
				r.rows.map((row) => [
					when(row.at),
					labels[row.event] || row.event,
					row.name,
					row.email,
					summary(row),
					Object.entries(row.data).map(([k, v]) => (fieldLabels[k] || k) + ': ' + show(v)).join('; '),
					row.ip,
				]),
			);
		} finally {
			setExporting(false);
		}
	};
	return (
		<div className="gridbox">
			<div className="line tools">
				<label className="lookup">
					<Search aria-hidden="true" />
					<input type="text" aria-label="Search by email" placeholder="Search by email…" value={typed} onChange={(e) => setTyped(e.target.value)} />
				</label>
				<label className="oac-date-field">
					<span>From</span>
					<input type="date" value={from} max={to || undefined} onChange={(e) => setFrom(e.target.value)} />
				</label>
				<label className="oac-date-field">
					<span>To</span>
					<input type="date" value={to} min={from || undefined} onChange={(e) => setTo(e.target.value)} />
				</label>
				<div className="line oac-ranges" role="group" aria-label="Quick date ranges">
					{RANGES.map(([days, name]) => (
						<Button key={name} onClick={() => range(days)}>
							{name}
						</Button>
					))}
				</div>
				<Button onClick={exportLog} disabled={exporting || !log.total}>
					<Download aria-hidden="true" />
					{exporting ? 'Exporting…' : 'Export CSV'}
				</Button>
			</div>
			<div className="line oac-chips" role="group" aria-label="Show events">
				{Object.entries(labels).map(([key, name]) => {
					const [Icon] = look[key] || [History];
					const on = events.includes(key);
					return (
						<button key={key} className={'oac-chip' + (on ? ' on' : '')} aria-pressed={on} onClick={() => toggle(key)}>
							<Icon aria-hidden="true" />
							{name}
						</button>
					);
				})}
				{events.length > 0 && (
					<button className="oac-chip clear" onClick={() => setEvents([])}>
						Clear
					</button>
				)}
			</div>
			{chosen > 0 && (
				<div className="line spread oac-bulk" role="region" aria-label="Selected log entries">
					<div className="line">
						<strong>{everything ? 'All ' + plural(log.total, 'matching entry', 'matching entries') + ' selected' : plural(picked.length, 'entry', 'entries') + ' selected'}</strong>
						{!everything && pageTicked && log.total > picked.length && (
							<button className="oac-text-button" onClick={() => setEverything(true)}>
								Select all {log.total} {filtered ? 'matching ' : ''}entries
							</button>
						)}
					</div>
					<div className="line">
						<Button onClick={() => (pick([]), setEverything(false))}>Clear selection</Button>
						<Button isDestructive disabled={busy} onClick={() => confirm(true)}>
							<Trash2 aria-hidden="true" />
							Delete {everything ? 'all ' + log.total : picked.length}
						</Button>
					</div>
				</div>
			)}
			{log.error && (
				<Notice status="error" isDismissible={false}>
					{log.error}
				</Notice>
			)}
			<div className="scroll" tabIndex={0} aria-label="Activity log" role="region" aria-busy={log.loading}>
				<table className="oac-log">
					<thead>
						<tr>
							<th className="oac-pick">
								<input
									type="checkbox"
									aria-label="Select all entries on this page"
									checked={pageTicked || everything}
									disabled={!pageIds.length}
									onChange={(e) => tick(pageIds, e.target.checked)}
								/>
							</th>
							<th aria-label="Expand" />
							<th>When</th>
							<th>Event</th>
							<th>Student</th>
							<th>What happened</th>
							<th>IP address</th>
						</tr>
					</thead>
					<tbody>
						{log.rows.map((row) => (
							<LogRow
								key={row.id}
								row={row}
								labels={labels}
								open={open === row.id}
								toggle={() => setOpen(open === row.id ? null : row.id)}
								openStudent={openStudent}
								ticked={everything || picked.includes(row.id)}
								tick={(on) => tick([row.id], on)}
							/>
						))}
					</tbody>
				</table>
			</div>
			{log.loading && !log.rows.length && (
				<p className="empty">
					<Spinner /> Loading activity…
				</p>
			)}
			{!log.loading && !log.rows.length && !log.error && (
				<p className="empty">
					<Inbox aria-hidden="true" /> {events.length || search || from || to ? 'No activity matches your filters.' : 'No activity recorded yet.'}
				</p>
			)}
			<footer className="line spread">
				<span>
					{plural(log.total, 'event', 'events')} · Page {page} of {log.pages}
					{log.loading && log.rows.length > 0 && ' · Updating…'}
				</span>
				<div className="line">
					<Button disabled={page <= 1 || log.loading} onClick={() => setPage(page - 1)}>
						Previous
					</Button>
					<Button disabled={page >= log.pages || log.loading} onClick={() => setPage(page + 1)}>
						Next
					</Button>
				</div>
			</footer>
			{confirming && (
				<Modal title={'Delete ' + plural(chosen, 'log entry', 'log entries') + '?'} onRequestClose={() => confirm(false)}>
					<p>
						{everything && !filtered
							? 'This deletes the whole activity log.'
							: everything
							? 'This deletes every entry that matches your filters, on every page.'
							: 'This deletes the ticked entries.'}{' '}
						They are removed for good and cannot be restored. Student accounts, their details and HighLevel are not
						changed, and new activity keeps being recorded.
					</p>
					<div className="line">
						<Button isDestructive disabled={busy} onClick={remove}>
							<Trash2 aria-hidden="true" />
							{busy ? 'Deleting…' : 'Delete ' + plural(chosen, 'entry', 'entries')}
						</Button>
						<Button disabled={busy} onClick={() => confirm(false)}>
							Cancel
						</Button>
					</div>
				</Modal>
			)}
		</div>
	);
}

function LogRow({ row, labels, open, toggle, openStudent, ticked, tick }) {
	const entries = Object.entries(row.data || {});
	return (
		<>
			<tr className={[open && 'open', ticked && 'picked'].filter(Boolean).join(' ') || undefined}>
				<td className="oac-pick">
					<input
						type="checkbox"
						aria-label={'Select ' + (labels[row.event] || row.event) + ' for ' + (row.email || 'unknown') + ' at ' + when(row.at)}
						checked={ticked}
						onChange={(e) => tick(e.target.checked)}
					/>
				</td>
				<td>
					{entries.length > 0 && (
						<button className="oac-expand" aria-expanded={open} aria-label={open ? 'Hide details' : 'Show details'} onClick={toggle}>
							{open ? <ChevronDown /> : <ChevronRight />}
						</button>
					)}
				</td>
				<td>
					<span title={when(row.at)}>{ago(row.at)}</span>
					<small>{when(row.at)}</small>
				</td>
				<td>
					<EventBadge event={row.event} labels={labels} />
				</td>
				<td>
					{row.user && !row.gone ? (
						<button className="oac-person" onClick={() => openStudent(row.user)}>
							<strong>{row.name || 'No name yet'}</strong>
							<small>{row.email}</small>
						</button>
					) : (
						<div>
							<strong>{row.gone ? 'Deleted account' : 'No account'}</strong>
							<small>{row.email}</small>
						</div>
					)}
				</td>
				<td className="oac-cell-wrap">{summary(row) || '—'}</td>
				<td>
					<code>{row.ip || '—'}</code>
				</td>
			</tr>
			{open && (
				<tr className="oac-log-detail">
					<td />
					<td />
					<td colSpan={5}>
						<dl>
							{entries.map(([key, value]) => (
								<div key={key}>
									<dt>{fieldLabels[key] || key}</dt>
									<dd>{show(value)}</dd>
								</div>
							))}
						</dl>
					</td>
				</tr>
			)}
		</>
	);
}

// One student: details, HighLevel, and their own timeline.

function StudentSheet({ student, request, labels, close, sync, busy, nonce }) {
	const log = useActivity(request, { events: [], student: student.id }, 1, 100, nonce);
	const facts = {
		Email: student.email,
		Mobile: student.phone || '—',
		Country: student.countryName || '—',
		State: student.region || '—',
		Joined: when(student.registered),
		'Last sign-in': when(student.lastSignin),
		'Sign-ins': student.signins,
		'Terms accepted': student.terms ? 'Yes' : 'No',
		'Marketing consent': student.marketing ? 'Yes' : 'No',
	};
	return (
		<Modal title={student.name || student.email} onRequestClose={close}>
			<div className="line oac-sheet-badges">
				{student.complete ? <Badge good>Details complete</Badge> : <Badge warn>Details missing</Badge>}
				<LeadBadge s={student} />
			</div>
			<dl>
				{Object.entries(facts).map(([k, v]) => (
					<div key={k}>
						<dt>{k}</dt>
						<dd>{v}</dd>
					</div>
				))}
				<div>
					<dt>HighLevel contact</dt>
					<dd>
						{student.contact ? (
							student.contactUrl ? (
								<a className="oac-link" href={student.contactUrl} target="_blank" rel="noopener noreferrer">
									<code>{student.contact}</code>
									<ExternalLink aria-hidden="true" />
								</a>
							) : (
								<code>{student.contact}</code>
							)
						) : (
							'—'
						)}
					</dd>
				</div>
			</dl>
			{student.leadError && (
				<Notice status="warning" isDismissible={false}>
					Last attempt failed: {student.leadError}
				</Notice>
			)}
			<div className="line oac-sheet-actions">
				{!student.contact && (
					<Button variant="primary" disabled={busy} onClick={() => sync(student)}>
						<Send aria-hidden="true" />
						Send to HighLevel now
					</Button>
				)}
				<a className="btn oac-link-button" href={student.editUrl}>
					<PencilLine aria-hidden="true" />
					Edit WordPress user
				</a>
			</div>
			<h3>Activity</h3>
			{log.loading && (
				<p>
					<Spinner /> Loading…
				</p>
			)}
			{!log.loading && !log.rows.length && <p>No activity recorded for this student yet.</p>}
			<ol className="oac-timeline">
				{log.rows.map((row) => {
					const [Icon, tone] = look[row.event] || [History, {}];
					const text = summary(row);
					return (
						<li key={row.id} className={tone.warn ? 'warn' : tone.good ? 'good' : undefined}>
							<span className="dot" aria-hidden="true">
								<Icon />
							</span>
							<div>
								<strong>{labels[row.event] || row.event}</strong>
								<small>
									{when(row.at)}
									{row.ip && ' · ' + row.ip}
								</small>
								{text && <p>{text}</p>}
							</div>
						</li>
					);
				})}
			</ol>
			{log.total > log.rows.length && <small>Showing the latest {log.rows.length} of {log.total} events.</small>}
		</Modal>
	);
}

export default function StudentsPage({ data, run, busy, request }) {
	const [tab, setTab] = useState(() => (new URLSearchParams(window.location.search).get('tab') === 'activity' ? 'activity' : 'students'));
	const [openId, setOpenId] = useState(() => Number(new URLSearchParams(window.location.search).get('student')) || null);
	const [nonce, setNonce] = useState(0); // Bumped after an action so open logs read again.
	const s = data.summary;
	const current = openId && data.students.find((x) => x.id === openId);
	const openStudent = (id) => setOpenId(id);
	const sync = async (student) => {
		if (await run('students/sync', 'POST', { id: student.id }, (student.name || student.email) + ' is in HighLevel.')) setNonce(nonce + 1);
	};
	const tabs = [
		['students', 'Students', Users],
		['activity', 'Activity log', History],
	];
	return (
		<div className="oac-students">
			<div className="oac-stats">
				<Stat icon={Users} label="Students" value={s.students} note={s.new30 + ' joined in 30 days'} />
				<Stat icon={UserPlus} label="New this week" value={s.new7} note="Accounts created" />
				<Stat icon={LogIn} label="Sign-ins this week" value={s.signins7} note={plural(s.active7, 'student', 'students') + ' active'} />
				<Stat icon={ShieldX} label="Refused this week" value={s.refused7} note="Email not found" tone={s.refused7 ? 'warn' : ''} />
				<Stat
					icon={UserCheck}
					label="In HighLevel"
					value={s.students ? Math.round((s.linked / s.students) * 100) + '%' : '—'}
					note={s.linked + ' of ' + s.students + ' linked'}
				/>
				<Stat
					icon={AlertTriangle}
					label="Need attention"
					value={s.failed + s.incomplete}
					note={plural(s.failed, 'sync failure', 'sync failures') + ' · ' + s.incomplete + ' without details'}
					tone={s.failed ? 'warn' : ''}
				/>
			</div>
			<Trend series={data.series} />
			{data.limited && (
				<Notice status="info" isDismissible={false}>
					Showing the newest 2,000 students.
				</Notice>
			)}
			<div className="line spread oac-tabs-row">
				<div className="oac-tabs" role="tablist" aria-label="Students">
					{tabs.map(([key, name, Icon]) => (
						<button key={key} role="tab" aria-selected={tab === key} className={tab === key ? 'on' : ''} onClick={() => setTab(key)}>
							<Icon aria-hidden="true" />
							{name}
						</button>
					))}
				</div>
				<small>{data.since ? 'Activity recorded since ' + day(data.since) : 'Activity is recorded from the next sign-in.'}</small>
			</div>
			<div role="tabpanel">
				{tab === 'students' ? (
					<Students data={data} openStudent={openStudent} sync={sync} busy={busy} />
				) : (
					<Activity
						request={request}
						labels={data.events}
						openStudent={openStudent}
						nonce={nonce}
						run={run}
						busy={busy}
						changed={() => setNonce((n) => n + 1)}
					/>
				)}
			</div>
			{current && (
				<StudentSheet
					student={current}
					request={request}
					labels={data.events}
					close={() => setOpenId(null)}
					sync={sync}
					busy={busy}
					nonce={nonce}
				/>
			)}
			{openId && !current && (
				<Notice status="warning" isDismissible onRemove={() => setOpenId(null)}>
					That student account was not found. It may have been deleted.
				</Notice>
			)}
		</div>
	);
}
