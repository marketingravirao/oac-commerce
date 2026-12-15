// Adapt automatic JSX calls to the existing WordPress element runtime on older core.
import { createElement, Fragment } from '@wordpress/element';
export { Fragment };
export const jsx = (type, props, key) =>
	createElement(type, key === undefined ? props : { ...props, key });
export const jsxs = jsx;
