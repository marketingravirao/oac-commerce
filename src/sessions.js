/** @jsxRuntime classic */
/** @jsx createElement */
import { createElement, useMemo, useState } from '@wordpress/element';
import {
	DatePicker,
	Notice,
	SelectControl,
	TextControl,
	TextareaControl,
} from '@wordpress/components';
import {
	useReactTable,
	getCoreRowModel,
	getPaginationRowModel,
	getSortedRowModel,
	flexRender,
} from '@tanstack/react-table';
import {
	ArrowUpDown,
	CalendarDays,
	CalendarPlus,
	Clock,
	Ellipsis,
	ExternalLink,
	Info,
	Plus,
	Video,
} from 'lucide-react';
import { Badge, Button, Card, Menu, Modal } from './ui';

// Live sessions on Zoom (includes/class-sessions.php). Each one is shown in the calendar on the
// Our Courses page. The Zoom link stays here; the website asks for it only when it may show it.

const pad = (n) => String(n).padStart(2, '0');

/** Minutes that a time zone is ahead of UTC at the instant ts (ms). */
function offset(ts, zone) {
	const parts = Object.fromEntries(
		new Intl.DateTimeFormat('en-GB', {
			timeZone: zone,
			hourCycle: 'h23',
			year: 'numeric',
			month: '2-digit',
			day: '2-digit',
			hour: '2-digit',
			minute: '2-digit',
			second: '2-digit',
		})
			.formatToParts(ts)
			.map((p) => [p.type, p.value]),
	);
	return (
		(Date.UTC(parts.year, parts.month - 1, parts.day, parts.hour, parts.minute, parts.second) - ts) / 60000
	);
}
/** The instant (ms) of a wall-clock date and time in a time zone, or null. */
export function instant(date, time, zone) {
	const d = /^(\d{4})-(\d{2})-(\d{2})$/.exec(date || '');
	const t = /^(\d{2}):(\d{2})$/.exec(time || '');
	if (!d || !t || !zone) return null;
	try {
		const wall = Date.UTC(+d[1], d[2] - 1, +d[3], +t[1], +t[2]);
		let ts = wall - offset(wall, zone) * 60000;
		ts = wall - offset(ts, zone) * 60000;
		return ts;
	} catch {
		return null;
	}
}
const format = (ts, zone, opts) =>
	new Intl.DateTimeFormat('en-GB', { timeZone: zone, ...opts }).format(ts);
const longDate = (ts, zone) =>
	format(ts, zone, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
const clock = (ts, zone) => format(ts, zone, { hour: 'numeric', minute: '2-digit', hour12: true });
const zoneName = (ts, zone) =>
	['Asia/Kolkata', 'Asia/Calcutta'].includes(zone) ? 'IST' :
	new Intl.DateTimeFormat('en-GB', { timeZone: zone, timeZoneName: 'short' })
		.formatToParts(ts)
		.find((p) => p.type === 'timeZoneName')?.value || zone;
const length = (minutes) => {
	const h = Math.floor(minutes / 60);
	const m = minutes % 60;
	return [h && h + (h === 1 ? ' hour' : ' hours'), m && m + ' minutes'].filter(Boolean).join(' ') || '—';
};
/** The same day a month later (the last day of a shorter month). */
function nextMonth(date) {
	const [y, m, d] = date.split('-').map(Number);
	const last = new Date(Date.UTC(y, m + 1, 0)).getUTCDate();
	const target = new Date(Date.UTC(y, m, Math.min(d, last)));
	return target.getUTCFullYear() + '-' + pad(target.getUTCMonth() + 1) + '-' + pad(target.getUTCDate());
}

const statusTone = { scheduled: { good: true }, cancelled: { warn: true }, draft: {} };

/** Where the session is in time, for the table. */
function phase(row, now) {
	if (row.session.status === 'draft') return ['Draft', {}];
	if (row.session.status === 'cancelled') return ['Cancelled', { warn: true }];
	if (now > row.end) return ['Finished', {}];
	if (now >= row.start) return ['Live now', { good: true }];
	return ['Published', { good: true }];
}

function Section({ icon: Icon, title, intro, children }) {
	return (
		<section className="oac-form-section">
			<h3>
				{Icon && <Icon aria-hidden="true" />}
				{title}
			</h3>
			{intro && <p className="oac-form-intro">{intro}</p>}
			<div className="oac-form-stack">{children}</div>
		</section>
	);
}

function Problem({ text }) {
	return text ? (
		<p className="oac-field-error" role="alert">
			{text}
		</p>
	) : null;
}

/** Light checks in the browser; the server checks everything again. */
function check(s) {
	const e = {};
	const title = s.title.trim();
	if (title.length < 3 || title.length > 120) e.title = 'Enter a title of 3 to 120 characters.';
	if (!/^\d{4}-\d{2}-\d{2}$/.test(s.date)) e.date = 'Choose a date in the calendar.';
	if (!/^([01]\d|2[0-3]):[0-5]\d$/.test(s.time)) e.time = 'Enter the start time, for example 19:00.';
	if (!(s.duration >= 15 && s.duration <= 480)) e.duration = 'Enter a length between 15 minutes and 8 hours.';
	if (s.description.length > 1500) e.description = 'Keep the description under 1,500 characters.';
	const needsLink = s.link_mode !== 'private' && s.status === 'scheduled';
	if (needsLink && !s.zoom_url.trim())
		e.zoom_url = 'Paste the Zoom link, or choose "Never on the website" below.';
	else if (s.zoom_url.trim()) {
		let ok = false;
		try {
			const u = new URL(s.zoom_url.trim());
			ok = u.protocol === 'https:' && /(^|\.)zoom\.(us|com)$/.test(u.hostname) && u.pathname.length > 1;
		} catch {}
		if (!ok) e.zoom_url = 'Paste the full Zoom invitation link. It starts with https:// and is on zoom.us or zoom.com.';
	}
	if (s.meeting_id.trim() && !/^\d[\d ]{7,15}\d$/.test(s.meeting_id.trim()))
		e.meeting_id = 'Use the 9 to 11 digit meeting ID, spaces allowed.';
	return e;
}

function Editor({ data, run, busy, start, close }) {
	const o = data.options;
	const [s, set] = useState(start.session);
	const [tried, setTried] = useState(false);
	const change = (patch) => set((old) => ({ ...old, ...patch }));
	const errors = check(s);
	const shown = tried ? errors : {};
	const at = instant(s.date, s.time, s.timezone);
	const end = at && s.duration ? at + s.duration * 60000 : null;
	const visitorZones = ['Europe/London', 'America/New_York', 'Australia/Sydney'].filter((z) => z !== s.timezone);
	const choices = (map) => Object.entries(map).map(([value, label]) => ({ value, label }));
	const durations = o.durations.includes(Number(s.duration)) ? o.durations : [...o.durations, Number(s.duration)].sort((a, b) => a - b);
	async function submit(event) {
		event.preventDefault();
		setTried(true);
		if (Object.keys(errors).length) return;
		const body = { session: { ...s, title: s.title.trim(), zoom_url: s.zoom_url.trim(), meeting_id: s.meeting_id.trim() } };
		const ok = start.id
			? await run('sessions/' + start.id, 'PUT', body, 'Session saved. The calendar on the website is up to date.')
			: await run('sessions', 'POST', body, 'Session added to the calendar.');
		if (ok) close();
	}
	return (
		<Modal title={start.id ? 'Edit live session' : 'Add a live session'} onRequestClose={() => !busy && close()}>
			<p className="oac-form-lead">
				Everything here appears in the “Live Sessions” calendar on the Our Courses page, except the Zoom
				details, which are shown only at the time you choose below.
			</p>
			{tried && Object.keys(errors).length > 0 && (
				<Notice status="error" isDismissible={false}>
					Please check the {Object.keys(errors).length === 1 ? 'field' : Object.keys(errors).length + ' fields'} marked
					below.
				</Notice>
			)}
			<form onSubmit={submit} noValidate>
				<fieldset disabled={busy}>
					<Section icon={Info} title="About the session" intro="What visitors read in the calendar.">
						<div>
							<TextControl
								label="Title"
								value={s.title}
								maxLength={120}
								onChange={(title) => change({ title })}
								help="Short and clear, as it will appear on the calendar. For example: “Monthly questions and answers with Dr. Ravi Rao” or “Reading the Moon’s nakshatra”."
							/>
							<Problem text={shown.title} />
						</div>
						<div className="oac-form-pair">
							<SelectControl
								label="Type of session"
								value={s.kind}
								options={choices(o.kinds)}
								onChange={(kind) => change({ kind })}
								help="Shown as a small label above the title."
							/>
							<SelectControl
								label="Language"
								value={s.language}
								options={o.languages.map((l) => ({ value: l, label: l }))}
								onChange={(language) => change({ language })}
								help="The language the session is taught in."
							/>
						</div>
						<div className="oac-form-pair">
							<SelectControl
								label="Who can join"
								value={s.audience}
								options={choices(o.audiences)}
								onChange={(audience) => change({ audience })}
								help="Only a label on the website: anyone with the Zoom link can still join. For a students-only session, choose “Never on the website” for the Zoom link and send it to your students yourself."
							/>
							<SelectControl
								label="Which course is it about?"
								value={String(s.course || 0)}
								options={[{ value: '0', label: 'All levels' }, ...o.courses.map((c) => ({ value: String(c.id), label: c.title }))]}
								onChange={(course) => change({ course: Number(course) })}
								help="Choose a course if the session follows its lessons. Otherwise keep “All levels”."
							/>
						</div>
						<TextControl
							label="Teacher"
							value={s.host}
							maxLength={80}
							onChange={(host) => change({ host })}
							help="Who leads the session. Leave it as “Dr. Ravi Rao” unless a guest teacher leads it."
						/>
						<div>
							<TextareaControl
								label="What the session covers"
								value={s.description}
								rows={5}
								onChange={(description) => change({ description })}
								help={
									'Two or three sentences for visitors: the topic, what to prepare (for example a birth chart), and who will enjoy it. Plain text; a blank line starts a new paragraph. ' +
									s.description.length +
									' of 1,500 characters.'
								}
							/>
							<Problem text={shown.description} />
						</div>
					</Section>

					<Section
						icon={CalendarDays}
						title="Date and time"
						intro="Enter the time as it is in the time zone you choose. Visitors see it converted to their own time automatically."
					>
						<div className="oac-date">
							<span className="oac-label">Date</span>
							<DatePicker
								currentDate={s.date ? s.date + 'T12:00:00' : null}
								onChange={(value) => change({ date: value.slice(0, 10) })}
								events={data.rows
									.filter((r) => r.id !== start.id)
									.map((r) => ({ date: new Date(r.session.date + 'T12:00:00') }))}
								startOfWeek={1}
							/>
							<small>Pick the day of the session. Days that already have a session have a dot.</small>
							<Problem text={shown.date} />
						</div>
						<div className="oac-form-pair">
							<div>
								<TextControl
									label="Start time"
									type="time"
									value={s.time}
									onChange={(time) => change({ time })}
									help="24-hour clock, for example 19:00 for 7 pm."
								/>
								<Problem text={shown.time} />
							</div>
							<div>
								<SelectControl
									label="Length"
									value={String(s.duration)}
									options={durations.map((m) => ({ value: String(m), label: length(m) }))}
									onChange={(duration) => change({ duration: Number(duration) })}
									help="How long the session runs, including questions."
								/>
								<Problem text={shown.duration} />
							</div>
						</div>
						<SelectControl
							label="Time zone"
							value={s.timezone}
							options={o.timezones.map((z) => ({ value: z, label: z.replace(/_/g, ' ') }))}
							onChange={(timezone) => change({ timezone })}
							help="The time zone of the start time above. For India choose Asia/Kolkata."
						/>
						{at && end && (
							<div className="oac-preview" role="status">
								<Clock aria-hidden="true" />
								<div>
									<strong>
										{longDate(at, s.timezone)}, {clock(at, s.timezone)} to {clock(end, s.timezone)}{' '}
										{zoneName(at, s.timezone)}
									</strong>
									<small>
										Visitors elsewhere see, for example:{' '}
										{visitorZones
											.map((z) => z.split('/')[1].replace(/_/g, ' ') + ' ' + clock(at, z) + ' (' + format(at, z, { weekday: 'short' }) + ')')
											.join(' · ')}
									</small>
									{at < Date.now() && <small className="oac-warn">This time is in the past.</small>}
								</div>
							</div>
						)}
					</Section>

					<Section
						icon={Video}
						title="Zoom"
						intro="Copy these from the Zoom invitation (in Zoom: Meetings → your meeting → Copy invitation)."
					>
						<div>
							<TextControl
								label="Zoom link"
								type="url"
								value={s.zoom_url}
								onChange={(zoom_url) => change({ zoom_url })}
								placeholder="https://us02web.zoom.us/j/12345678901?pwd=…"
								help="The full “Join Zoom Meeting” link, starting with https://. It is never printed on the page itself."
							/>
							<Problem text={shown.zoom_url} />
						</div>
						<div className="oac-form-pair">
							<div>
								<TextControl
									label="Meeting ID (optional)"
									value={s.meeting_id}
									onChange={(meeting_id) => change({ meeting_id })}
									placeholder="123 4567 8901"
									help="For people who join from the Zoom app by number."
								/>
								<Problem text={shown.meeting_id} />
							</div>
							<TextControl
								label="Passcode (optional)"
								value={s.passcode}
								maxLength={40}
								onChange={(passcode) => change({ passcode })}
								help="Shown together with the link."
							/>
						</div>
						<SelectControl
							label="When to show the Zoom link"
							value={s.link_mode}
							options={choices(o.linkModes)}
							onChange={(link_mode) => change({ link_mode })}
							help={
								s.link_mode === 'before'
									? 'Recommended. A “Join on Zoom” button appears in the calendar 30 minutes before the start and disappears when the session ends.'
									: s.link_mode === 'always'
									? 'The link, meeting ID and passcode can be seen at any time until the session ends. Anyone can pass it on.'
									: 'The calendar says “The joining link is sent to registered participants”. Send it yourself, for example by email or WhatsApp.'
							}
						/>
					</Section>

					<Section icon={CalendarPlus} title="Publishing">
						<SelectControl
							label="Status"
							value={s.status}
							options={choices(o.statuses)}
							onChange={(status) => change({ status })}
							help={
								s.status === 'scheduled'
									? 'Shown in the calendar on the website.'
									: s.status === 'cancelled'
									? 'Stays in the calendar, marked “Cancelled”, so that people who planned to come know. The Zoom link is never shown.'
									: 'Kept here only. Nobody on the website sees it.'
							}
						/>
					</Section>

					<div className="oac-actions">
						<Button type="button" onClick={close}>
							Cancel
						</Button>
						<Button type="submit" variant="primary" disabled={busy}>
							{start.id ? 'Save session' : 'Add to calendar'}
						</Button>
					</div>
				</fieldset>
			</form>
		</Modal>
	);
}

function Remove({ row, run, busy, close }) {
	return (
		<Modal title="Delete this session?" onRequestClose={() => !busy && close()}>
			<p>
				<strong>{row.session.title}</strong>
				<br />
				{longDate(row.start, row.session.timezone)}, {clock(row.start, row.session.timezone)}
			</p>
			<p>
				It disappears from the calendar on the website. If people expect it, choose “Mark as cancelled” instead,
				so that they can see it is not taking place.
			</p>
			<div className="oac-actions">
				<Button onClick={close}>Keep it</Button>
				<Button
					variant="primary"
					isDestructive
					disabled={busy}
					onClick={async () => {
						if (await run('sessions/' + row.id, 'DELETE', {}, 'Session deleted.')) close();
					}}
				>
					Delete session
				</Button>
			</div>
		</Modal>
	);
}

export default function Sessions({ data, run, busy }) {
	const o = data.options;
	const now = Date.now();
	const rows = data.rows.map((r) => ({ ...r, start: r.start * 1000, end: r.end * 1000 }));
	const [view, setView] = useState('upcoming');
	const [day, setDay] = useState(null);
	const [editing, edit] = useState(null);
	const [removing, remove] = useState(null);
	const blank = (date) => ({
		session: {
			title: '',
			kind: 'qa',
			audience: 'everyone',
			course: 0,
			language: 'English',
			host: 'Dr. Ravi Rao',
			description: '',
			date: date || '',
			time: '19:00',
			timezone: o.timezone,
			duration: 60,
			zoom_url: '',
			meeting_id: '',
			passcode: '',
			link_mode: 'before',
			status: 'scheduled',
		},
	});
	const upcoming = rows.filter((r) => r.end >= now && r.session.status === 'scheduled');
	const next = upcoming[0];
	const shown = useMemo(
		() =>
			rows.filter((r) => {
				if (day) return r.session.date === day;
				if (view === 'upcoming') return r.end >= now && r.session.status !== 'draft';
				if (view === 'past') return r.end < now && r.session.status !== 'draft';
				if (view === 'draft') return r.session.status === 'draft';
				return true;
			}),
		[data, view, day],
	);
	const cols = [
		[
			'When',
			(r) => r.start,
			(r) => (
				<div>
					<strong>{format(r.start, r.session.timezone, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' })}</strong>
					<small>
						{clock(r.start, r.session.timezone)} – {clock(r.end, r.session.timezone)} {zoneName(r.start, r.session.timezone)}
					</small>
				</div>
			),
		],
		[
			'Session',
			(r) => r.session.title,
			(r) => (
				<div className="oac-cell-wrap">
					<strong>{r.session.title}</strong>
					<small>
						{o.kinds[r.session.kind]} · {r.session.language} · {o.audiences[r.session.audience]}
					</small>
				</div>
			),
		],
		['Length', (r) => r.session.duration, (r) => length(r.session.duration)],
		[
			'Zoom link',
			null,
			(r) =>
				r.session.link_mode === 'private' ? (
					<small>Not on the website</small>
				) : r.session.zoom_url ? (
					<small>{r.session.link_mode === 'always' ? 'Shown until the end' : 'Shown 30 min before'}</small>
				) : (
					<Badge warn>Missing</Badge>
				),
		],
		[
			'Status',
			(r) => r.session.status,
			(r) => {
				const [text, tone] = phase(r, now);
				return <Badge {...tone}>{text}</Badge>;
			},
		],
		[
			'Actions',
			null,
			(r) => (
				<Menu
					label={'Actions for ' + r.session.title}
					items={[
						['Edit', () => edit(r)],
						[
							'Duplicate for next month',
							() => edit({ session: { ...r.session, date: nextMonth(r.session.date), status: r.session.status === 'cancelled' ? 'scheduled' : r.session.status } }),
						],
						...(r.session.zoom_url
							? [['Open Zoom link', () => window.open(r.session.zoom_url, '_blank', 'noopener')]]
							: []),
						...(r.session.status === 'scheduled' && r.end >= now
							? [
									[
										'Mark as cancelled',
										() =>
											run(
												'sessions/' + r.id,
												'PUT',
												{ session: { ...r.session, status: 'cancelled' } },
												'Marked as cancelled. The calendar shows it as cancelled.',
											),
									],
							  ]
							: []),
						['Delete', () => remove(r)],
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
	}));
	const table = useReactTable({
		data: shown,
		columns: cols,
		getCoreRowModel: getCoreRowModel(),
		getSortedRowModel: getSortedRowModel(),
		getPaginationRowModel: getPaginationRowModel(),
		initialState: { pagination: { pageSize: 20, pageIndex: 0 }, sorting: [{ id: 'When', desc: view === 'past' }] },
	});
	const dayLabel = day && longDate(new Date(day + 'T12:00:00Z').getTime(), 'UTC');
	return (
		<div className="oac-sessions">
			<div className="line spread">
				<p>
					{upcoming.length
						? upcoming.length + (upcoming.length === 1 ? ' upcoming session' : ' upcoming sessions') + ' on the website. Next: '
						: 'No upcoming sessions on the website yet.'}
					{next && (
						<strong>
							{next.session.title}, {longDate(next.start, next.session.timezone)} at {clock(next.start, next.session.timezone)}{' '}
							{zoneName(next.start, next.session.timezone)}
						</strong>
					)}
				</p>
				<div className="line">
					{data.page && (
						<a className="btn" href={data.page} target="_blank" rel="noreferrer">
							<ExternalLink aria-hidden="true" />
							View on the website
						</a>
					)}
					<Button variant="primary" disabled={busy} onClick={() => edit(blank(day || ''))}>
						<Plus aria-hidden="true" />
						Add session
					</Button>
				</div>
			</div>
			{data.limited && (
				<Notice status="info" isDismissible={false}>
					Showing the first 500 sessions.
				</Notice>
			)}
			<div className="oac-sessions-grid">
				<Card title="Calendar" icon={CalendarDays}>
					<DatePicker
						currentDate={day ? day + 'T12:00:00' : null}
						onChange={(value) => setDay(value.slice(0, 10))}
						events={rows.filter((r) => r.session.status !== 'draft').map((r) => ({ date: new Date(r.session.date + 'T12:00:00') }))}
						startOfWeek={1}
					/>
					<small>Days with a session have a dot. Choose a day to see its sessions.</small>
					{day && (
						<div className="line oac-day-actions">
							<Button onClick={() => setDay(null)}>Show all</Button>
							<Button disabled={busy} onClick={() => edit(blank(day))}>
								<Plus aria-hidden="true" />
								Add on this day
							</Button>
						</div>
					)}
					<div className="oac-howto">
						<h3>How it works</h3>
						<ol>
							<li>Create the meeting in Zoom first, and copy its invitation link.</li>
							<li>Choose “Add session”, fill in the form and paste the link.</li>
							<li>The session appears at once in the Live Sessions calendar on the Our Courses page, in each visitor’s own time zone.</li>
							<li>The “Join on Zoom” button appears at the time you choose. Visitors can add the session to Google Calendar, Apple Calendar or Outlook.</li>
							<li>To repeat a session next month, choose “Duplicate for next month” in its ••• menu.</li>
						</ol>
					</div>
				</Card>
				<div className="gridbox">
					<div className="line tools spread">
						{day ? (
							<strong>Sessions on {dayLabel}</strong>
						) : (
							<select aria-label="Which sessions" value={view} onChange={(e) => setView(e.target.value)}>
								<option value="upcoming">Upcoming</option>
								<option value="past">Finished</option>
								<option value="draft">Drafts</option>
								<option value="all">All sessions</option>
							</select>
						)}
						<small>Times are shown in each session’s own time zone.</small>
					</div>
					<div className="scroll" tabIndex={0} aria-label="Live sessions" role="region">
						<table>
							<thead>
								<tr>
									{table.getHeaderGroups()[0].headers.map((h) => (
										<th
											key={h.id}
											aria-sort={
												h.column.getIsSorted()
													? h.column.getIsSorted() === 'asc'
														? 'ascending'
														: 'descending'
													: undefined
											}
										>
											{h.column.getCanSort() ? (
												<button onClick={h.column.getToggleSortingHandler()}>
													{h.id}
													<ArrowUpDown />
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
									<tr key={r.original.id}>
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
					{!shown.length && (
						<div className="empty">
							<CalendarDays aria-hidden="true" />
							<p>
								{day
									? 'No session on this day.'
									: view === 'upcoming'
									? 'No upcoming sessions. Add one, and it appears in the calendar on the website straight away.'
									: 'Nothing here.'}
							</p>
							<Button variant="primary" disabled={busy} onClick={() => edit(blank(day || ''))}>
								<Plus aria-hidden="true" />
								Add session
							</Button>
						</div>
					)}
					<footer className="line spread">
						{shown.length} {shown.length === 1 ? 'session' : 'sessions'} · Page{' '}
						{table.getState().pagination.pageIndex + 1} of {table.getPageCount() || 1}
						<div className="line">
							<Button disabled={!table.getCanPreviousPage()} onClick={() => table.previousPage()}>
								Previous
							</Button>
							<Button disabled={!table.getCanNextPage()} onClick={() => table.nextPage()}>
								Next
							</Button>
						</div>
					</footer>
				</div>
			</div>
			{editing && (
				<Editor
					key={(editing.id || 'new') + (editing.session.date || '')}
					data={data}
					run={run}
					busy={busy}
					start={editing}
					close={() => edit(null)}
				/>
			)}
			{removing && <Remove row={removing} run={run} busy={busy} close={() => remove(null)} />}
		</div>
	);
}
