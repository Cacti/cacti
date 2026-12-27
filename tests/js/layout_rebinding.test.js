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

/*
 * applySkin() runs after every AJAX response, including handle:false posts that
 * leave the page in place. These tests run it repeatedly against a real
 * jQuery and check that it never stacks a second handler.
 */

const assert = require('node:assert/strict');
const test = require('node:test');
const { layoutWindow } = require('./helpers/layout');

// Markup for the elements applySkin() binds handlers to.
const page = '<form></form><input id="password"><input id="password_confirm">' +
	'<table><tr><th class="sortable">name</th></tr></table>' +
	'<ul id="breadcrumbs"><li><a href="host.php">Hosts</a></li></ul>' +
	'<select class="select2-multi-count"><option>1</option></select>' +
	'<i></i><a></a><label></label><button></button>';

function loadApplySkin(t, theme) {
	const noop = () => {};
	const window = layoutWindow(t, {
		url: 'https://cacti.example/cacti/host.php',
		html: page,
		globals: {
			theme,
			keyup_delay: 500,
			select2SearchRows: 10,
			multiSelectAllText: 'All',
			multiSelectCountText: 'Selected',
			CsrfMagic: {end: noop},
			DOMPurify: {sanitize: (value) => value},
		},
	});

	// The other page-behaviour steps of applySkin() are not under test here.
	for (const name of [
		'labelVisibleGraphActions', 'setSelectMenus', 'setGraphTabs', 'applyTableSizing',
		'setupPageTimeout', 'setupSpecialKeys', 'setupCollapsible', 'ajaxAnchors',
		'applySelectorVisibilityAndActions', 'setupObjectChange', 'setupSelectmenuScrollClose',
		'makeFiltersResponsive', 'setupButtonStyle', 'sessionMessageDisplay',
		'sessionNoticesDisplay', 'renderLanguages', 'responsiveUI', 'handleUserMenu',
		'loadTopTab', 'userMenuNavigationExists',
	]) {
		window[name] = noop;
	}

	// Select2 is a separate library; the widget itself is not under test.
	window.$.fn.select2 = function () { return this; };
	window.setInterval = () => 1;
	window.clearInterval = noop;

	return window;
}

// The handlers jQuery holds for one element or for the window/document, as
// {type, namespace} entries. jQuery UI's own per-instance bindings (tooltip
// and button widgets) are not Cacti's and are left out.
function handlers(window, target) {
	const events = window.$._data(target, 'events') || {};

	return Object.entries(events).flatMap(([type, list]) => list
		.filter((binding) => !/^(tooltip|button)\d*$/.test(String(binding.namespace)))
		.map((binding) => ({type, namespace: binding.namespace})));
}

function count(window, target, type, namespace) {
	return handlers(window, target).filter((binding) => binding.type === type &&
		(namespace === undefined || String(binding.namespace).split('.').includes(namespace))).length;
}

function snapshot(window) {
	const targets = [window.document, window, ...window.document.querySelectorAll('*')];

	return JSON.stringify(targets.map((target) => handlers(window, target)
		.map((binding) => `${binding.type}.${binding.namespace}`).sort()));
}

for (const theme of [undefined, 'modern']) {
	test(`applySkin does not stack handlers when run repeatedly (theme ${theme || 'unset'})`, (t) => {
		const window = loadApplySkin(t, theme);
		const $ = window.$;
		const one = (selector) => $(selector)[0];

		window.applySkin();
		const first = snapshot(window);

		for (let pass = 0; pass < 3; pass++) {
			window.theme = theme;
			window.applySkin();
		}

		assert.equal(snapshot(window), first, 'a repeated applySkin() must leave the same handlers');

		const expected = [
			['form', 'submit', 'cactiDebounce'],
			['#password', 'keyup', 'cactiCheckPass'],
			['#password_confirm', 'keyup', 'cactiCheckPassConfirm'],
			['th.sortable', 'click', 'cactiSort'],
			['#breadcrumbs > li > a', 'click', 'cactiBreadcrumb'],
			['select.select2-multi-count', 'change', 'cactiCount'],
			['select.select2-multi-count', 'select2:select', 'cactiCount'],
			['select.select2-multi-count', 'select2:unselect', 'cactiCount'],
			['i', 'focus', 'cactiTooltipClose'],
			['i', 'click', 'cactiTooltipClose'],
			['a', 'focus', 'cactiTooltipClose'],
			['button', 'click', 'cactiTooltipClose'],
		];

		for (const [selector, type, namespace] of expected) {
			assert.equal(count(window, one(selector), type, namespace), 1, `${selector} ${type}`);
		}

		assert.equal(count(window, window, 'orientationchange'), 1);
		assert.equal(count(window, window, 'fullscreenchange'), 1);

		// shift tracking plus the tooltip-pin dismissal
		assert.equal(count(window, window.document, 'keydown'), 1);
		assert.equal(count(window, window.document, 'keyup'), 2);
		assert.equal(count(window, window.document, 'click'), 2);
		assert.deepEqual(handlers(window, window).filter((binding) => binding.type.includes(',')), [], 'no comma-suffixed event type');
	});
}

test('delayKeyup keeps adding plain handlers when no namespace is given', (t) => {
	const window = layoutWindow(t, { html: '<input id="filter">', globals: { keyup_delay: 700 } });
	const filter = window.$('#filter');
	const keyups = () => count(window, filter[0], 'keyup');

	filter.delayKeyup(() => {});
	filter.delayKeyup(() => {});
	assert.equal(keyups(), 2);

	filter.delayKeyup(() => {}, 600, 'ns');
	filter.delayKeyup(() => {}, 600, 'ns');
	assert.equal(keyups(), 3);
});

test('delayKeyup waits for the pause and only runs the latest timer', (t) => {
	const window = layoutWindow(t, {
		html: '<input id="a"><input id="b"><input id="c"><input id="d">',
		globals: { keyup_delay: 700 },
	});
	const timers = [];
	const cleared = [];
	const callback = () => {};
	const type = (id) => window.$(`#${id}`).trigger('keyup');

	window.setTimeout = (fn, ms) => { timers.push([fn, ms]); return timers.length; };
	window.clearTimeout = (id) => cleared.push(id);

	window.$('#a').delayKeyup(callback, 100);
	type('a');
	type('a');
	assert.deepEqual(timers.map(([fn, ms]) => [fn === callback, ms]), [[true, 700], [true, 700]]);
	assert.deepEqual(cleared, [0, 1]);

	window.$('#b').delayKeyup(callback, 900, 'ns');
	type('b');
	assert.equal(timers[2][1], 900);

	window.$('#c').delayKeyup(callback);
	type('c');
	assert.equal(timers[3][1], 700);

	window.$('#d').delayKeyup(callback, 500);
	type('d');
	assert.equal(timers[4][1], 500);
});

test('applySkin password handlers run the checks after the typing pause', (t) => {
	const window = loadApplySkin(t, 'modern');
	const timers = [];
	const calls = [];

	window.setTimeout = (callback, ms) => { timers.push([callback, ms]); return timers.length; };
	window.checkPassword = (url) => calls.push(['checkPassword', url]);
	window.checkPasswordConfirm = () => calls.push(['checkPasswordConfirm']);
	window.applySkin();

	for (const id of ['password', 'password_confirm']) {
		const [binding] = handlers(window, window.document.getElementById(id)).filter((entry) => entry.type === 'keyup');
		assert.deepEqual([binding.type, binding.namespace], ['keyup', id === 'password' ? 'cactiCheckPass' : 'cactiCheckPassConfirm']);
		window.$(`#${id}`).trigger('keyup');
	}

	assert.deepEqual(timers.map(([, ms]) => ms), [500, 500]);
	timers.forEach(([callback]) => callback());
	assert.deepEqual(calls, [
		['checkPassword', 'https://cacti.example/cacti/host.php?action=checkpass'],
		['checkPasswordConfirm'],
	]);
});
