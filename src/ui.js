/** @jsxRuntime classic */
/** @jsx createElement */
import { createElement } from '@wordpress/element';
import * as D from '@radix-ui/react-dialog';
import * as M from '@radix-ui/react-dropdown-menu';
import { X } from 'lucide-react';
// Sheet adapted from ui.shadcn.com/r/styles/new-york-v4/sheet.json (MIT). Portals stay within the scoped root.
export function Button({ children, variant, isBusy, isDestructive, ...props }) {
	return (
		<button
			type="button"
			{...props}
			className={'btn ' + (variant || '') + (isDestructive ? ' danger' : '')}
		>
			{children}
		</button>
	);
}
export function Card({ title, icon: Icon, children }) {
	return (
		<section className="cardBox">
			{title && (
				<h2>
					{Icon && <Icon />}
					{title}
				</h2>
			)}
			{children}
		</section>
	);
}
export function Badge({ children, good, warn }) {
	return <span className={'badge ' + (good ? 'good' : warn ? 'warn' : '')}>{children}</span>;
}
const root = () => document.getElementById('oac-admin');
function Sheet(props) {
	return <D.Root data-slot="sheet" {...props} />;
}
function SheetPortal(props) {
	return <D.Portal data-slot="sheet-portal" container={root()} {...props} />;
}
function SheetOverlay() {
	return <D.Overlay data-slot="sheet-overlay" className="shade tw-fixed tw-inset-0" />;
}
export function Modal({ title, onRequestClose, children }) {
	return (
		<Sheet open onOpenChange={(open) => !open && onRequestClose()}>
			<SheetPortal>
				<SheetOverlay />
				<D.Content
					data-slot="sheet-content"
					className="sheet tw-fixed tw-right-0 tw-overflow-auto"
					aria-describedby={undefined}
				>
					<D.Title>{title}</D.Title>
					<D.Close className="exit" aria-label="Close">
						<X />
					</D.Close>
					{children}
				</D.Content>
			</SheetPortal>
		</Sheet>
	);
}
export function Menu({ label, children, items }) {
	return (
		<M.Root modal={false}>
			<M.Trigger className="btn tw-shrink-0" aria-label={label}>
				{children}
			</M.Trigger>
			<M.Portal container={root()}>
				<M.Content align="end" sideOffset={5} className="popup tw-text-sm">
					{items.map(([name, act, checked]) =>
						checked === undefined ? (
							<M.Item key={name} onSelect={act}>
								{name}
							</M.Item>
						) : (
							<M.CheckboxItem key={name} checked={checked} onCheckedChange={act}>
								{checked ? '✓ ' : ''}
								{name}
							</M.CheckboxItem>
						),
					)}
				</M.Content>
			</M.Portal>
		</M.Root>
	);
}
