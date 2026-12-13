/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

'use strict';

// applySkin() runs on every ajax page load.  It must bind keepWindowSize()'s
// window resize handler once, and only re-run the resize on later loads.

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const layoutSource = fs.readFileSync(
	path.join(__dirname, '..', '..', 'include', 'layout.js'),
	'utf8'
);

function extractFunction(name) {
	const start = layoutSource.indexOf(`function ${name}(`);
	assert.notEqual(start, -1, `${name}() must exist`);

	const bodyStart = layoutSource.indexOf('{', start);
	let depth = 0;

	for (let offset = bodyStart; offset < layoutSource.length; offset++) {
		if (layoutSource[offset] === '{') {
			depth++;
		} else if (layoutSource[offset] === '}') {
			depth--;

			if (depth === 0) {
				return layoutSource.slice(start, offset + 1);
			}
		}
	}

	throw new Error(`Unable to extract ${name}()`);
}

function loadLayout() {
	const window = {};
	const events = { bound: 0, triggered: 0 };
	let target = null;
	let chain;

	chain = new Proxy({}, {
		get: (_target, property) => {
			if (property === 'length') {
				return 0;
			}

			return (...args) => {
				if (target === window && property === 'on' && args[0] === 'resize') {
					events.bound++;
				} else if (target === window && property === 'trigger' && args[0] === 'resize') {
					events.triggered++;
				} else if (property === 'attr' && args[0] === 'pathname') {
					return '/cacti/index.php';
				} else if (property === 'map') {
					return [];
				}

				return chain;
			};
		},
	});

	const jquery = (selector) => {
		target = selector;

		return chain;
	};
	jquery.ajaxSetup = () => undefined;
	jquery.Deferred = () => ({ resolve: () => undefined });
	jquery.fn = {};

	const context = {
		$: jquery,
		window,
		CsrfMagic: { end: () => undefined },
		DOMPurify: { sanitize: (value) => value },
		basename: (value) => path.posix.basename(value),
		document: {},
		location: {},
		pageName: '',
		shiftPressed: false,
		theme: 'classic',
	};

	for (const name of [
		'setGraphTabs', 'setupSortable', 'setupBreadcrumbs', 'applyTableSizing',
		'setupPageTimeout', 'setupSpecialKeys', 'setupCollapsible', 'ajaxAnchors',
		'applySelectorVisibilityAndActions', 'handleTableNav', 'makeFiltersResponsive',
		'setupResponsiveMenuAndTabs', 'setupButtonStyle', 'displayMessages',
		'renderLanguages', 'setupSelectmenuScrollClose', 'labelVisibleGraphActions',
	]) {
		context[name] = () => undefined;
	}

	vm.createContext(context);
	vm.runInContext(extractFunction('keepWindowSize') + '\n' + extractFunction('applySkin'), context, { filename: 'include/layout.js' });

	return { context, events };
}

test('applySkin binds the window resize handler on the first page load', () => {
	const { context, events } = loadLayout();

	context.applySkin();

	assert.equal(events.bound, 1);
	assert.equal(events.triggered, 1);
});

test('later ajax page loads re-run the resize without binding another handler', () => {
	const { context, events } = loadLayout();

	for (let load = 0; load < 4; load++) {
		context.applySkin();
	}

	assert.equal(events.bound, 1);
	assert.equal(events.triggered, 4);
});
