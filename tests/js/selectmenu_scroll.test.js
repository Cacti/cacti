/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');
const { layoutWindow } = require('./helpers/layout');

// applySkin() with the page-behaviour steps this file does not test replaced
// by no-ops; `steps` replaces named steps with the given functions.
function skinWindow(t, steps = {}) {
	const window = layoutWindow(t, { globals: { CsrfMagic: { end() {} }, keyup_delay: 500 } });

	for (const name of ['labelVisibleGraphActions', 'setSelectMenus', 'setGraphTabs', 'setupSortable', 'setupBreadcrumbs',
		'applyTableSizing', 'setupPageTimeout', 'setupSpecialKeys', 'setupCollapsible', 'ajaxAnchors',
		'applySelectorVisibilityAndActions', 'setupObjectChange', 'makeFiltersResponsive', 'setupResponsiveMenuAndTabs',
		'setupButtonStyle', 'setupSelectmenuScrollClose']) {
		window[name] = () => {};
	}

	Object.assign(window, steps);

	return window;
}

test('scroll handlers close initialized select menus without duplicate bindings', (t) => {
	const window = layoutWindow(t, {
		html: '<div class="cactiConsoleContentArea"></div><div class="cactiGraphContentArea"></div>' +
			'<div class="cactiGraphContentAreaPreview"></div><div class="cactiTreeNavigationArea"></div>' +
			'<select id="ready"></select><select id="plain"></select>',
	});
	const containers = ['cactiConsoleContentArea', 'cactiGraphContentArea', 'cactiGraphContentAreaPreview', 'cactiTreeNavigationArea']
		.map((name) => window.document.querySelector(`.${name}`));
	const closes = { ready: 0, plain: 0 };
	let instanceChecks = 0;

	// The widget itself is not under test: only "was it initialized" and "was it closed".
	window.$.fn.selectmenu = function (action) {
		if (action === 'instance') {
			instanceChecks++;

			return this[0].id === 'ready' ? {} : undefined;
		}

		assert.equal(action, 'close');
		closes[this[0].id]++;

		return this;
	};

	window.setupSelectmenuScrollClose();
	window.setupSelectmenuScrollClose();

	for (const target of [...containers, window]) {
		assert.equal(window.$._data(target, 'events').scroll.length, 1, 'one scroll handler per scroll container');
		assert.equal(window.$._data(target, 'events').scroll[0].namespace, 'cactiSelectmenu');
	}

	// With a menu open, a scroll closes the initialized select only.
	const menu = window.document.createElement('div');

	menu.className = 'ui-selectmenu-open';
	window.document.body.append(menu);
	containers[0].dispatchEvent(new window.Event('scroll')); // scroll does not bubble
	assert.deepEqual(closes, { ready: 1, plain: 0 });
	assert.equal(instanceChecks, 2);

	// Without an open menu the selects are not even scanned.
	menu.remove();
	containers[0].dispatchEvent(new window.Event('scroll')); // scroll does not bubble
	assert.equal(instanceChecks, 2);
	assert.deepEqual(closes, { ready: 1, plain: 0 });
});

test('applySkin binds scroll handling after theme widgets initialize', (t) => {
	const order = [];
	const window = skinWindow(t, {
		themeReady: () => order.push('themeReady'),
		setupSelectmenuScrollClose: () => order.push('setupSelectmenuScrollClose'),
	});

	window.applySkin();

	assert.deepEqual(order, ['themeReady', 'setupSelectmenuScrollClose']);
});

test('repeated skin setup keeps one blinking interval and preserves other timers', (t) => {
	const window = skinWindow(t);
	const intervals = new Map([[1, () => {}]]);
	let nextId = 1;

	window.setInterval = (callback, delay) => {
		assert.equal(delay, 1200);
		const id = ++nextId;
		intervals.set(id, callback);

		return id;
	};
	window.clearInterval = (id) => { intervals.delete(id); };

	for (let transition = 0; transition < 100; transition++) window.applySkin();

	assert.equal(intervals.size, 2);
	assert.equal(intervals.has(1), true);
});
