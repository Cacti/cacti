/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

'use strict';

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

function loadApplySkin(nonce) {
	const ajaxSetups = [];
	const calls = [];
	const window = {};
	const resize = { bound: 0, triggered: 0 };
	let target = null;
	let chain;

	chain = new Proxy({}, {
		get: (_target, property) => {
			if (property === 'length') {
				return 0;
			}

			return (...args) => {
				if (target === window && args[0] === 'resize') {
					if (property === 'on') {
						resize.bound++;
					} else if (property === 'trigger') {
						resize.triggered++;
					}
				}

				if (property === 'attr' && args[0] === 'pathname') {
					return '/cacti/index.php';
				}

				if (property === 'map') {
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
	jquery.ajaxSetup = (options) => ajaxSetups.push(options);
	jquery.Deferred = () => ({ resolve: () => undefined });
	// applySkin feature-detects select2's AMD loader via $.fn.select2; real
	// jQuery always defines $.fn, so mock it too (select2 itself stays unset,
	// matching a page where the select2 plugin script isn't loaded).
	jquery.fn = {};

	const context = {
		$: jquery,
		window,
		CsrfMagic: { end: () => calls.push('csrf') },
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
		'setupResponsiveMenuAndTabs', 'setupButtonStyle',
		'displayMessages', 'renderLanguages', 'setupSelectmenuScrollClose',
	]) {
		context[name] = () => calls.push(name);
	}

	if (nonce !== undefined) {
		context.cactiNonce = nonce;
	}

	vm.createContext(context);
	vm.runInContext(['keepWindowSize', 'labelVisibleGraphActions', 'applySkin'].map(extractFunction).join('\n'), context, { filename: 'include/layout.js' });

	return { ajaxSetups, calls, context, resize };
}

test('applySkin completes when cactiNonce is absent', () => {
	const { ajaxSetups, calls, context } = loadApplySkin();

	assert.doesNotThrow(() => context.applySkin());
	assert.deepEqual(ajaxSetups, []);
	assert.ok(calls.includes('renderLanguages'));
	assert.equal(context.pageName, 'index.php');
});

test('applySkin forwards a defined callback nonce to jQuery', () => {
	const { ajaxSetups, calls, context } = loadApplySkin('nonce-value');

	context.applySkin();

	assert.equal(ajaxSetups.length, 1);
	assert.equal(ajaxSetups[0].nonce, 'nonce-value');
	assert.ok(calls.includes('renderLanguages'));
});

// applySkin() runs on every ajax page load.  It must bind keepWindowSize()'s
// window resize handler once, and only re-run the resize on later loads.
test('applySkin binds the window resize handler on the first page load', () => {
	const { context, resize } = loadApplySkin();

	context.applySkin();

	assert.deepEqual(resize, { bound: 1, triggered: 1 });
});

test('later ajax page loads re-run the resize without binding another handler', () => {
	const { context, resize } = loadApplySkin();

	for (let load = 0; load < 4; load++) {
		context.applySkin();
	}

	assert.deepEqual(resize, { bound: 1, triggered: 4 });
});
