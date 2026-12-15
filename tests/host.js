import React from 'react';import ReactDOM from 'react-dom';window.React=React;window.ReactDOM=ReactDOM;
// Local stand-in for the WordPress-provided globals, never included in the release.
import * as components from '@wordpress/components';
import * as element from '@wordpress/element';
import * as i18n from '@wordpress/i18n';
import * as primitives from '@wordpress/primitives';
window.wp = { components, element, i18n, primitives, apiFetch: window.fixtureRequest };
