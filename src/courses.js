/** @jsxRuntime classic */
/** @jsx createElement */
import { createElement, useState, useEffect } from '@wordpress/element';
import {
	CheckboxControl,
	ComboboxControl,
	Notice,
	SelectControl,
	Spinner,
	TextControl,
} from '@wordpress/components';
import { Button, Modal, Menu, Badge } from './ui';
import {
	useReactTable,
	getCoreRowModel,
	getPaginationRowModel,
	getSortedRowModel,
	flexRender,
} from '@tanstack/react-table';
import { Plus, RefreshCw, Search, Columns3, Ellipsis, ArrowUpDown, BookOpen } from 'lucide-react';
import { __ } from '@wordpress/i18n';

const fields = {
	key: 'Stable course key',
	name: 'Fallback name',
	product: 'GHL payment product ID',
	price: 'GHL payment price ID',
	lms: 'GHL LMS product ID',
	offer: 'GHL LMS offer ID',
	duration: 'Access duration (days)',
	tag: 'Enrolment tag override (optional)',
	enum: 'Verified CRM course enum',
};
const blank = {
	key: '',
	name: '',
	post: '',
	product: '',
	price: '',
	lms: '',
	offer: '',
	duration: '180',
	tag: '',
	enum: '',
	enabled: false,
};
const effectiveTag = (mapping) =>
	mapping.tag || (mapping.key ? 'oac-enrolled-' + mapping.key : 'Generated from stable course key');
const actions = {
	add: 'Add course',
	edit: 'Edit mapping',
	enable: 'Enable course',
	disable: 'Disable course',
	remove: 'Remove mapping',
};

function PostPicker({ value, title, onChange, request }) {
	const [query, setQuery] = useState('');
	const [options, setOptions] = useState([]);
	const [state, setState] = useState('loading');
	useEffect(() => {
		let live = true;
		setState('loading');
		const timer = setTimeout(
			() =>
				request('posts?search=' + encodeURIComponent(query || ''))
					.then((list) => {
						if (live) {
							setOptions(list);
							setState('ready');
						}
					})
					.catch(() => {
						if (live) setState('failed');
					}),
			250,
		);
		return () => {
			live = false;
			clearTimeout(timer);
		};
	}, [query]);
	const choices =
		value && !options.some((o) => o.value === value)
			? [{ value, label: title || 'Unavailable (#' + value + ')' }, ...options]
			: options;
	return (
		<div>
			<ComboboxControl
				label="Existing course page (leave blank to sync a draft)"
				value={value || null}
				options={choices}
				onFilterValueChange={setQuery}
				onChange={(id) => onChange(id || '', choices.find((o) => o.value === id)?.label)}
			/>
			{state === 'loading' && <Spinner />}
			{state === 'failed' && <p role="alert">Search failed. Try another search or reload.</p>}
			{state === 'ready' && !options.length && <p role="status">No matching courses.</p>}
		</div>
	);
}

function Editor({ editor, close, run, request, busy, alert }) {
	const { action, row } = editor;
	const [form, setForm] = useState({
		...row.mapping,
		enabled: action === 'enable' || (action === 'edit' && row.mapping.enabled),
	});
	const [confirmed, confirm] = useState(false);
	const [title, setTitle] = useState(row.postTitle);
	const [attempted, attempt] = useState(false);
	const remove = action === 'remove';
	const edit = ['edit', 'add'].includes(action);
	const needs = remove || form.enabled;
	function change(patch) {
		setForm({ ...form, ...patch });
		confirm(false);
	}
	async function submit(e) {
		e.preventDefault();
		if (busy || (needs && !confirmed)) return;
		attempt(true);
		const create = action === 'add';
		const ok = await run(
			create ? 'mappings' : 'mappings/' + row.mapping.key,
			remove ? 'DELETE' : create ? 'POST' : 'PUT',
			remove ? { confirmed } : { confirmed, mapping: form },
			remove ? 'Mapping removed.' : 'Mapping saved. Sync to load newly linked prices.',
		);
		if (ok) close();
	}
	return (
		<Modal
			title={actions[action]}
			className="oac-editor"
			onRequestClose={() => {
				if (!busy) close();
			}}
		>
			{attempted && alert}
			<form onSubmit={submit}>
				<fieldset disabled={busy}>
					{edit ? (
						<div>
							<div className="oac-fields">
								{Object.entries(fields).map(([key, label]) => (
									<TextControl
										key={key}
										label={label}
										value={form[key]}
										disabled={key === 'key' && action !== 'add'}
										required={key !== 'tag' && (key !== 'enum' || form.enabled)}
										onChange={(value) => change({ [key]: value })}
										help={
											key === 'key'
												? 'Permanent. Start with a lowercase letter. Use lowercase letters, numbers, _ or -.'
												: key === 'tag'
													? 'Effective enrolment tag: ' + effectiveTag(form)
												: undefined
										}
									/>
								))}
							</div>
							<PostPicker
								value={form.post}
								title={title}
								request={request}
								onChange={(post, label) => {
									change({ post });
									setTitle(label);
								}}
							/>
							<CheckboxControl
								label="Enable this course"
								checked={form.enabled}
								onChange={(enabled) => change({ enabled })}
							/>
						</div>
					) : (
						<p>
							{actions[action]} for <strong>{form.name}</strong>?
						</p>
					)}
					{action === 'enable' && (
						<p>
							CRM: {form.enum || 'Missing — edit the mapping first'}
							<br />
							LMS: {form.lms}
							<br />
							Offer: {form.offer}
						</p>
					)}
					{needs && (
						<CheckboxControl
							checked={confirmed}
							onChange={confirm}
							label={
								remove
									? 'I confirm removal of this mapping. The GHL product will remain unchanged.'
									: 'I verified the CRM enum, LMS product and offer and confirm enabling this course.'
							}
						/>
					)}
					<div className="oac-actions">
						<Button type="button" variant="tertiary" onClick={close}>
							Cancel
						</Button>
						<Button
							type="submit"
							variant="primary"
							isDestructive={remove}
							isBusy={busy}
							disabled={busy || (needs && !confirmed) || (form.enabled && !form.enum)}
						>
							{action === 'edit' ? 'Save mapping' : actions[action]}
						</Button>
					</div>
				</fieldset>
			</form>
		</Modal>
	);
}

export default function Courses({ data, busy, run, request, alert }) {
	const [search, query] = useState(''),
		[status, filter] = useState('all'),
		[eligible, limit] = useState('all'),
		[editor, edit] = useState(null);
	const open = (action, row = { mapping: blank }) => edit({ action, row });
	const rows = window.wp.element.useMemo(
		() =>
			data.rows.filter(
				(r) =>
					[r.productName, r.mapping.name, r.mapping.key, r.mapping.product, r.postTitle]
						.join(' ')
						.toLowerCase()
						.includes(search.trim().toLowerCase()) &&
					(status === 'all' || r.mapping.enabled === (status === 'enabled')) &&
					(eligible === 'all' || r.eligible === (eligible === 'yes')),
			),
		[data, search, status, eligible],
	);
	const cols = [
		[
			'Course',
			(r) => r.productName || r.mapping.name,
			(r) => (
				<div className="line">
					<span className="tile">
						{r.thumbnail ? <img alt="" src={r.thumbnail} loading="lazy" /> : <BookOpen />}
					</span>
					<div>
						<strong>{r.productName || r.mapping.name}</strong>
						<small>{r.mapping.key}</small>
					</div>
				</div>
			),
		],
		[
			'Price',
			(r) => r.quote?.amount_minor ?? -1,
			(r) =>
				r.quote
					? '₹' +
					  Math.floor(r.quote.amount_minor / 100).toLocaleString('en-IN') +
					  '.' +
					  String(r.quote.amount_minor % 100).padStart(2, '0') +
					  ' INR'
					: '—',
		],
		[
			'Enrolment tag',
			(r) => effectiveTag(r.mapping),
			(r) => <code>{effectiveTag(r.mapping)}</code>,
		],
		[
			'Status',
			(r) => Number(r.mapping.enabled),
			(r) => <Badge good={r.mapping.enabled}>{r.mapping.enabled ? 'Enabled' : 'Disabled'}</Badge>,
		],
		[
			'Eligibility',
			(r) => Number(r.eligible),
			(r) => (
				<Badge good={r.eligible} warn={r.mapping.enabled && !r.eligible}>
					{r.eligible ? 'Eligible' : !r.mapping.enabled ? 'Not enabled' : 'Unavailable'}
				</Badge>
			),
		],
		[
			'WordPress',
			(r) => r.postTitle,
			(r) => r.editUrl ? <a href={r.editUrl}>{r.postTitle}</a> : r.postTitle || (r.mapping.post ? 'Unavailable' : 'Not linked'),
		],
		[
			'Actions',
			null,
			(r) => (
				<Menu
					label={'Actions for ' + r.mapping.name}
					items={['edit', r.mapping.enabled ? 'disable' : 'enable', 'remove'].map((a) => [
						a[0].toUpperCase() + a.slice(1),
						() => open(a, r),
					])}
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
		enableHiding: !['Course', 'Actions'].includes(id),
	}));
	const table = useReactTable({
		data: rows,
		columns: cols,
		getCoreRowModel: getCoreRowModel(),
		getSortedRowModel: getSortedRowModel(),
		getPaginationRowModel: getPaginationRowModel(),
		initialState: { pagination: { pageSize: 20, pageIndex: 0 } },
	});
	const ready = data.status.location && data.status.store;
	return (
		<div>
			<div className="line spread">
				<p>
					{data.rows.length} configured · {data.rows.filter((r) => r.mapping.enabled).length}{' '}
					enabled
				</p>
				<div className="line">
					<Button
						disabled={busy || !ready}
						onClick={() => run('catalogue/refresh', 'POST', {}, 'Catalogue refreshed.')}
					>
						<RefreshCw />
						Refresh catalogue
					</Button>
					<Button variant="primary" disabled={busy || !ready} onClick={() => open('add')}>
						<Plus />
						Add course
					</Button>
				</div>
			</div>
			<p role="status">
				Last successful sync:{' '}
				{data.status.lastRefresh ? new Date(data.status.lastRefresh * 1000).toLocaleString() : '—'}{' '}
				· Last attempt:{' '}
				{data.status.refresh?.at ? new Date(data.status.refresh.at * 1000).toLocaleString() : '—'} ·
				Sync status: {data.status.syncStatus || 'Not attempted'}
			</p>
			{data.status.refresh?.error && (
				<Notice status="warning" isDismissible={false}>
					{data.status.refresh.error} Any previous snapshot has been retained.
				</Notice>
			)}
			{data.status.cache !== 'Current' && (
				<Notice status="warning" isDismissible={false}>
					{ready
						? 'Cache: ' + data.status.cache + '. Refresh to check prices.'
						: 'Configure your location and store in Settings.'}
				</Notice>
			)}
			<div className="gridbox">
				<div className="line tools">
					<label className="lookup">
						<Search />
						<input
							type="text"
							aria-label="Search courses"
							placeholder="Search courses or IDs…"
							value={search}
							onChange={(e) => query(e.target.value)}
						/>
					</label>
					<select aria-label="Status" value={status} onChange={(e) => filter(e.target.value)}>
						<option value="all">All statuses</option>
						<option value="enabled">Enabled</option>
						<option value="disabled">Disabled</option>
					</select>
					<select aria-label="Eligibility" value={eligible} onChange={(e) => limit(e.target.value)}>
						<option value="all">All eligibility</option>
						<option value="yes">Eligible</option>
						<option value="no">Ineligible</option>
					</select>
					<Menu
						label="Columns"
						items={table
							.getAllLeafColumns()
							.filter((c) => c.getCanHide())
							.map((c) => [c.id, (v) => c.toggleVisibility(v), c.getIsVisible()])}
					>
						<Columns3 />
						Columns
					</Menu>
				</div>
				<div className="scroll" tabIndex={0} aria-label="Course results" role="region">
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
								<tr key={r.original.mapping.key}>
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
						{data.rows.length ? 'No courses match your filters.' : 'Add your first course mapping.'}
					</p>
				)}
				<footer className="line spread">
					{rows.length} {rows.length === 1 ? 'course' : 'courses'} · Page{' '}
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
			{editor && <Editor {...{ editor, run, request, busy, alert }} close={() => edit(null)} />}
		</div>
	);
}
