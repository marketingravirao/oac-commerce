/** @jsxRuntime classic */
/** @jsx createElement */
import { createElement, useState, useEffect } from '@wordpress/element';
import {
	Button,
	CheckboxControl,
	ComboboxControl,
	Modal,
	Notice,
	SelectControl,
	Spinner,
	TextControl,
} from '@wordpress/components';
import { plus, rotateRight } from '@wordpress/icons';
import { __ } from '@wordpress/i18n';

const fields = {
	key: 'Stable course key',
	name: 'Display name',
	product: 'GHL payment product ID',
	price: 'GHL payment price ID',
	lms: 'GHL LMS product ID',
	offer: 'GHL LMS offer ID',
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
	enum: '',
	enabled: false,
};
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
				label="Published WordPress course (optional)"
				value={value || null}
				options={choices}
				onFilterValueChange={setQuery}
				onChange={(id) => onChange(id || '', choices.find((o) => o.value === id)?.label)}
			/>
			{state === 'loading' && <Spinner />}
			{state === 'failed' && <p role="alert">Search failed. Try another search or reload.</p>}
			{state === 'ready' && !options.length && <p role="status">No matching published courses.</p>}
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
			remove ? 'Mapping removed.' : 'Mapping saved. Refresh to check eligibility.',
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
										required={key !== 'enum' || form.enabled}
										onChange={(value) => change({ [key]: value })}
										help={
											key === 'key'
												? 'Permanent. Start with a lowercase letter. Use lowercase letters, numbers, _ or -.'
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
	const [search, setSearch] = useState('');
	const [filter, setFilter] = useState('all');
	const [sort, setSort] = useState('name');
	const [desc, setDesc] = useState(false);
	const [page, setPage] = useState(1);
	const [editor, setEditor] = useState(null);
	const value = (r) =>
		sort === 'price'
			? r.quote?.amount_minor ?? -1
			: sort === 'eligible'
			? Number(r.eligible)
			: r.mapping[sort];
	const rows = data.rows
		.filter(
			({ mapping: m, eligible, postTitle }) =>
				[m.name, m.key, postTitle].join(' ').toLowerCase().includes(search.toLowerCase().trim()) &&
				{ all: true, enabled: m.enabled, disabled: !m.enabled, eligible, unavailable: !eligible }[
					filter
				],
		)
		.sort(
			(a, b) =>
				(desc ? -1 : 1) *
				String(value(a)).localeCompare(String(value(b)), undefined, { numeric: true }),
		);
	const pages = Math.max(1, Math.ceil(rows.length / 20));
	const current = Math.min(page, pages);
	const ready = data.status.location && data.status.store;
	const open = (action, row = { mapping: blank }) => setEditor({ action, row });
	return (
		<div>
			<div className="oac-toolbar">
				<TextControl
					label="Search courses"
					value={search}
					onChange={(v) => {
						setSearch(v);
						setPage(1);
					}}
				/>
				<SelectControl
					label="Filter"
					value={filter}
					options={['All', 'Enabled', 'Disabled', 'Eligible', 'Unavailable'].map((label) => ({
						label,
						value: label.toLowerCase(),
					}))}
					onChange={(v) => {
						setFilter(v);
						setPage(1);
					}}
				/>
				<SelectControl
					label="Sort by"
					value={sort}
					options={['Name', 'Key', 'Price', 'Enabled', 'Eligible'].map((label) => ({
						label,
						value: label.toLowerCase(),
					}))}
					onChange={setSort}
				/>
				<Button variant="tertiary" onClick={() => setDesc(!desc)}>
					{desc ? 'Descending ↓' : 'Ascending ↑'}
				</Button>
				<div className="oac-actions">
					<Button
						icon={rotateRight}
						variant="secondary"
						disabled={busy || !ready}
						onClick={() => run('catalogue/refresh', 'POST', {}, 'Catalogue refreshed.')}
					>
						Refresh catalogue
					</Button>
					<Button
						icon={plus}
						variant="primary"
						disabled={busy || !ready}
						onClick={() => open('add')}
					>
						{__('Add course', 'oac-commerce')}
					</Button>
				</div>
			</div>
			{!ready || data.status.cache !== 'Current' ? (
				<Notice status="warning" isDismissible={false}>
					{!ready
						? 'Save both identifiers in Settings first.'
						: 'Cache: ' +
						  data.status.cache +
						  '. Refresh the catalogue to check current prices and eligibility.'}
				</Notice>
			) : (
				<p>
					Last refreshed {new Date(data.status.lastRefresh * 1000).toLocaleString()} · Prices expire
					after five minutes.
				</p>
			)}
			{rows.length ? (
				<div>
					<div className="oac-scroll" tabIndex={0} role="region" aria-label="Course mappings">
						<table className="widefat striped">
							<thead>
								<tr>
									{[
										'Course / key',
										'GHL price',
										'Status',
										'Eligibility',
										'WordPress course',
										'Actions',
									].map((label) => (
										<th key={label} scope="col">
											{label}
										</th>
									))}
								</tr>
							</thead>
							<tbody>
								{rows.slice((current - 1) * 20, current * 20).map((row) => {
									const { mapping: m, quote } = row;
									return (
										<tr key={m.key}>
											<th scope="row">
												<strong>{m.name}</strong>
												<br />
												<code>{m.key}</code>
											</th>
											<td>
												{quote
													? quote.currency +
													  ' ' +
													  Math.floor(quote.amount_minor / 100).toLocaleString('en-IN') +
													  '.' +
													  String(quote.amount_minor % 100).padStart(2, '0')
													: '—'}
											</td>
											<td>{m.enabled ? 'Enabled' : 'Disabled'}</td>
											<td>
												{row.eligible
													? 'Eligible'
													: !m.enabled
													? 'Not enabled'
													: !quote
													? 'Unavailable'
													: 'Ineligible'}
											</td>
											<td>{row.postTitle || (m.post ? 'Unavailable (#' + m.post + ')' : '—')}</td>
											<td>
												<div className="oac-actions">
													{['edit', m.enabled ? 'disable' : 'enable', 'remove'].map((a) => (
														<Button
															key={a}
															variant="link"
															isDestructive={a === 'remove'}
															disabled={busy}
															aria-label={actions[a] + ' ' + m.name}
															onClick={() => open(a, row)}
														>
															{a[0].toUpperCase() + a.slice(1)}
														</Button>
													))}
												</div>
											</td>
										</tr>
									);
								})}
							</tbody>
						</table>
					</div>
					<div className="oac-actions oac-pages">
						<span aria-live="polite">
							{rows.length} {rows.length === 1 ? 'course' : 'courses'} · Page {current} of {pages}
						</span>
						{pages > 1 && (
							<Button
								disabled={current === 1}
								variant="secondary"
								onClick={() => setPage(current - 1)}
							>
								Previous
							</Button>
						)}
						{pages > 1 && (
							<Button
								disabled={current === pages}
								variant="secondary"
								onClick={() => setPage(current + 1)}
							>
								Next
							</Button>
						)}
					</div>
				</div>
			) : (
				<p className="oac-panel">
					{data.rows.length
						? 'No courses match your filters.'
						: 'No mappings yet. Add a course to get started.'}
				</p>
			)}
			{editor && (
				<Editor {...{ editor, run, request, busy, alert }} close={() => setEditor(null)} />
			)}
		</div>
	);
}
