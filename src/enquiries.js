/** @jsxRuntime classic */
/** @jsx createElement */
import { createElement, useMemo, useState } from '@wordpress/element';
import { Notice } from '@wordpress/components';
import {
	useReactTable,
	getCoreRowModel,
	getPaginationRowModel,
	getSortedRowModel,
	flexRender,
} from '@tanstack/react-table';
import { ArrowUpDown, Ellipsis, Inbox, Plug, RefreshCw, Search, Send, Trash2 } from 'lucide-react';
import { Badge, Button, Menu, Modal } from './ui';

// Website enquiries (includes/class-enquiries.php): each one is saved here first, then sent to the
// HighLevel custom object "Enquiry". Anything not in HighLevel is retried automatically.

const when = (ts) => (ts ? new Date(ts * 1000).toLocaleString() : '—');
const labels = {
	name: 'Name',
	email: 'Email',
	whatsapp: 'WhatsApp',
	country: 'Country',
	form: 'Form',
	topic: 'Question is about',
	experience: 'Experience with Jyotisha',
	goal: 'Goal',
	course: 'Course',
	question: 'Question',
	page: 'Sent from page',
};
const emailed = {
	1: 'Sent',
	0: 'Not sent yet. It is tried again every hour.',
	'': 'Not emailed (received before enquiry emails began).',
};
const states = {
	sent: ['In HighLevel', { good: true }],
	waiting: ['Waiting to send', {}],
	failed: ['Not sent yet', { warn: true }],
};

function State({ row }) {
	const [text, tone] = states[row.state] || states.waiting;
	return <Badge {...tone}>{text}</Badge>;
}

function Details({ row, run, busy, close }) {
	return (
		<Modal title={row.fields.name || 'Enquiry'} onRequestClose={close}>
			<dl>
				{Object.entries(labels).map(([key, label]) => (
					<div key={key}>
						<dt>{label}</dt>
						<dd className="tw-whitespace-pre-wrap">{row.fields[key] || '—'}</dd>
					</div>
				))}
				<div>
					<dt>Received</dt>
					<dd>{when(row.received)}</dd>
				</div>
			</dl>
			<h3>Email</h3>
			<p>{emailed[row.emailed] || emailed['']}</p>
			<h3>HighLevel</h3>
			<p>
				<State row={row} />
			</p>
			{row.error && (
				<Notice status="warning" isDismissible={false}>
					{row.error.step && <strong>{row.error.step}: </strong>}
					{row.error.message}
					{row.error.detail && (
						<>
							<br />
							HighLevel says: <code>{row.error.detail}</code>
						</>
					)}
				</Notice>
			)}
			<dl>
				<div>
					<dt>Attempts</dt>
					<dd>{row.attempts}</dd>
				</div>
				<div>
					<dt>Last attempt</dt>
					<dd>{when(row.triedAt)}</dd>
				</div>
				{!row.sent && (
					<div>
						<dt>Next automatic try</dt>
						<dd>{row.nextAt ? when(row.nextAt) : 'Within the hour'}</dd>
					</div>
				)}
				<div>
					<dt>Enquiry record</dt>
					<dd>{row.record ? <code>{row.record}</code> : '—'}</dd>
				</div>
				<div>
					<dt>Contact</dt>
					<dd>{row.contact ? <code>{row.contact}</code> : '—'}</dd>
				</div>
			</dl>
			{!row.sent && (
				<Button
					variant="primary"
					disabled={busy}
					onClick={() => run('enquiries/retry', 'POST', { id: row.id }, 'Sent to HighLevel.')}
				>
					<Send />
					Send to HighLevel now
				</Button>
			)}
		</Modal>
	);
}

export default function Enquiries({ data, run, busy }) {
	const [search, query] = useState('');
	const [state, filter] = useState('all');
	const [openId, open] = useState(null);
	const [to, setTo] = useState(data.email || '');
	const [picked, pick] = useState([]); // IDs ticked for "Delete selected".
	const [doomed, condemn] = useState(null); // IDs waiting for the delete confirmation.
	const all = data.rows;
	const selected = picked.filter((id) => all.some((r) => r.id === id)); // Drops IDs already deleted.
	const toggle = (ids, on) => pick((now) => (on ? [...new Set([...now, ...ids])] : now.filter((id) => !ids.includes(id))));
	const unsent = all.filter((r) => !r.sent).length;
	const rows = useMemo(() => {
		const q = search.trim().toLowerCase();
		return all.filter(
			(r) =>
				(state === 'all' || (state === 'sent' ? r.sent : !r.sent)) &&
				(!q || Object.values(r.fields).join(' ').toLowerCase().includes(q)),
		);
	}, [all, search, state]);
	const cols = [
		[
			'Select',
			null,
			(r) => (
				<input
					type="checkbox"
					aria-label={'Select enquiry from ' + (r.fields.name || 'unknown')}
					checked={selected.includes(r.id)}
					onChange={(e) => toggle([r.id], e.target.checked)}
				/>
			),
		],
		['Received', (r) => r.received, (r) => when(r.received)],
		[
			'From',
			(r) => r.fields.name || '',
			(r) => (
				<div>
					<strong>{r.fields.name}</strong>
					<small>{r.fields.email}</small>
				</div>
			),
		],
		['Course', (r) => r.fields.course || '', (r) => r.fields.course || '—'],
		[
			'Question',
			null,
			(r) => {
				const text = r.fields.question || '';
				return text.length > 44 ? text.slice(0, 44) + '…' : text || '—';
			},
		],
		[
			'HighLevel',
			(r) => r.state,
			(r) => (
				<div>
					<State row={r} />
					{r.error && <small>{r.error.message}</small>}
				</div>
			),
		],
		[
			'Actions',
			null,
			(r) => (
				<Menu
					label={'Actions for ' + (r.fields.name || 'enquiry')}
					items={[
						['View details', () => open(r.id)],
						...(r.sent
							? []
							: [
									[
										'Send to HighLevel now',
										() => run('enquiries/retry', 'POST', { id: r.id }, 'Sent to HighLevel.'),
									],
							  ]),
						['Delete', () => condemn([r.id])],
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
		data: rows,
		columns: cols,
		getCoreRowModel: getCoreRowModel(),
		getSortedRowModel: getSortedRowModel(),
		getPaginationRowModel: getPaginationRowModel(),
		initialState: { pagination: { pageSize: 20, pageIndex: 0 }, sorting: [{ id: 'Received', desc: true }] },
	});
	const current = openId && all.find((r) => r.id === openId);
	const pageIds = table.getRowModel().rows.map((r) => r.original.id);
	const pageTicked = pageIds.length > 0 && pageIds.every((id) => selected.includes(id));
	const remove = async () => {
		const ids = doomed;
		const count = ids.length + (ids.length === 1 ? ' enquiry' : ' enquiries');
		if (await run('enquiries/delete', 'POST', { ids }, count + ' deleted from WordPress.')) {
			toggle(ids, false);
			condemn(null);
		}
	};
	return (
		<div>
			<div className="line spread">
				<p>
					{all.length} {all.length === 1 ? 'enquiry' : 'enquiries'} · {all.length - unsent} in
					HighLevel · {unsent} not sent yet
				</p>
				<div className="line">
					<Button
						disabled={busy || !data.setup.location}
						onClick={() =>
							run('enquiries/setup', 'POST', {}, 'The Enquiry object is ready in HighLevel.')
						}
					>
						<Plug />
						{data.setup.ready ? 'Check HighLevel setup' : 'Set up in HighLevel'}
					</Button>
					<Button
						variant="primary"
						disabled={busy || !unsent}
						onClick={() =>
							run(
								'enquiries/retry',
								'POST',
								{},
								unsent + (unsent === 1 ? ' enquiry is' : ' enquiries are') +
									' being sent to HighLevel. Reload in a minute to see the result.',
							)
						}
					>
						<RefreshCw />
						Retry all not sent
					</Button>
				</div>
			</div>
			<p role="status">
				{data.setup.ready
					? 'Enquiries go to the HighLevel custom object "Enquiry" (set up ' +
					  when(data.setup.at) +
					  '). Anything not sent is tried again automatically: after 5, 10, 20 minutes and so on, then every 6 hours.'
					: data.setup.location
					? 'The Enquiry object is not set up yet. It is set up with the next enquiry, or now with "Set up in HighLevel". Enquiries are kept here meanwhile.'
					: 'Save the location ID under Settings first. Enquiries are kept here meanwhile.'}
			</p>
			<form
				className="oac-enquiry-email"
				onSubmit={(e) => {
					e.preventDefault();
					run('enquiries/email', 'POST', { to }, 'Enquiries will be emailed to ' + to.trim() + '.');
				}}
			>
				<label htmlFor="oac-enquiry-email">Email every enquiry to</label>
				<input
					id="oac-enquiry-email"
					className="regular-text"
					type="text"
					value={to}
					onChange={(e) => setTo(e.target.value)}
					aria-describedby="oac-enquiry-email-help"
				/>
				<Button type="submit" variant="primary" disabled={busy || !to.trim() || to.trim() === data.email}>
					Save
				</Button>
				<small id="oac-enquiry-email-help">Up to 5 addresses, separated by commas. Replies go to the sender.</small>
			</form>
			{data.limited && (
				<Notice status="info" isDismissible={false}>
					Showing the latest 500 enquiries.
				</Notice>
			)}
			<div className="gridbox">
				<div className="line tools">
					<label className="lookup">
						<Search />
						<input
							type="text"
							aria-label="Search enquiries"
							placeholder="Search name, email, course or question…"
							value={search}
							onChange={(e) => query(e.target.value)}
						/>
					</label>
					<select aria-label="HighLevel status" value={state} onChange={(e) => filter(e.target.value)}>
						<option value="all">All enquiries</option>
						<option value="unsent">Not sent yet</option>
						<option value="sent">In HighLevel</option>
					</select>
					{selected.length > 0 && (
						<div className="line oac-enquiry-bulk">
							<span>{selected.length} selected</span>
							<Button onClick={() => pick([])}>Clear</Button>
							<Button isDestructive disabled={busy} onClick={() => condemn(selected)}>
								<Trash2 />
								Delete selected
							</Button>
						</div>
					)}
				</div>
				<div className="scroll" tabIndex={0} aria-label="Enquiries" role="region">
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
										{h.id === 'Select' ? (
											<input
												type="checkbox"
												aria-label="Select all enquiries on this page"
												checked={pageTicked}
												disabled={!pageIds.length}
												onChange={(e) => toggle(pageIds, e.target.checked)}
											/>
										) : h.column.getCanSort() ? (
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
				{!rows.length && (
					<p className="empty">
						<Inbox aria-hidden="true" />{' '}
						{all.length ? 'No enquiries match your filters.' : 'No enquiries yet.'}
					</p>
				)}
				<footer className="line spread">
					{rows.length} {rows.length === 1 ? 'enquiry' : 'enquiries'} · Page{' '}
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
			{current && <Details row={current} run={run} busy={busy} close={() => open(null)} />}
			{doomed && (
				<Modal
					title={'Delete ' + doomed.length + (doomed.length === 1 ? ' enquiry?' : ' enquiries?')}
					onRequestClose={() => condemn(null)}
				>
					<p>
						{doomed.length === 1 ? 'This enquiry is' : 'These enquiries are'} deleted from WordPress for good. This
						cannot be undone. Records already in HighLevel are not changed; delete them there if needed.
					</p>
					<div className="line">
						<Button isDestructive disabled={busy} onClick={remove}>
							<Trash2 />
							{busy ? 'Deleting…' : 'Delete'}
						</Button>
						<Button disabled={busy} onClick={() => condemn(null)}>
							Cancel
						</Button>
					</div>
				</Modal>
			)}
		</div>
	);
}
