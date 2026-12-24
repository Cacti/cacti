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
 * leave the page in place. These tests run it repeatedly against a recording
 * jQuery stand-in and check that it never stacks a second handler.
 */

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '..', '..', 'include', 'layout.js'), 'utf8');

function extractBlock(start) {
	const bodyStart = source.indexOf('{', start);
	let depth = 0;

	for (let offset = bodyStart; offset < source.length; offset++) {
		if (source[offset] === '{') depth++;
		if (source[offset] === '}' && --depth === 0) return source.slice(start, offset + 1);
	}

	throw new Error('Unbalanced block');
}

function extractFunction(name) {
	const start = source.indexOf(`function ${name}(`);
	assert.notEqual(start, -1, `${name}() must exist in layout.js`);
	return extractBlock(start);
}

function extractPlugin(name) {
	const start = source.indexOf(`$.fn.${name} = function`);
	assert.notEqual(start, -1, `$.fn.${name} must exist in layout.js`);
	return extractBlock(start) + ';';
}

/*
 * A jQuery stand-in keyed by selector. on()/off() keep a per-key list of
 * "type.namespace" bindings with jQuery's matching rules; every other method
 * chains. each() visits one element per set so callbacks run once.
 */
function createJQuery() {
	const bindings = new Map();

	function list(key) {
		if (!bindings.has(key)) bindings.set(key, []);
		return bindings.get(key);
	}

	function parse(events) {
		return String(events).split(/\s+/).filter(Boolean).map((token) => {
			const [type, ...namespaces] = token.split('.');
			return {type, namespaces};
		});
	}

	function off(key, events) {
		if (events === undefined) {
			bindings.set(key, []);
			return;
		}

		for (const {type, namespaces} of parse(events)) {
			bindings.set(key, list(key).filter((binding) =>
				!((type === '' || binding.type === type) &&
					namespaces.every((namespace) => binding.namespaces.includes(namespace)))));
		}
	}

	function on(key, events) {
		if (typeof events !== 'string') return;
		const handler = [...arguments].reverse().find((value) => typeof value === 'function');
		for (const parsed of parse(events)) list(key).push({...parsed, handler});
	}

	function make(key) {
		let wrapped;
		const set = {
			key,
			length: 0,
			on(...args) { on(key, ...args); return wrapped; },
			off(events) { off(key, events); return wrapped; },
			each(callback) { callback.call({key: `${key}>item`}, 0, {key: `${key}>item`}); return wrapped; },
			data() { return undefined; },
			attr() { return undefined; },
			val() { return undefined; },
			is() { return false; },
			hasClass() { return false; },
			tooltip(option) { return option === 'instance' ? undefined : wrapped; },
			selectmenu(option) { return option === 'instance' ? undefined : wrapped; },
		};

		wrapped = new Proxy(set, {
			get(target, property) {
				if (property in target) return target[property];
				if (typeof property === 'symbol') return undefined;
				// Plugins defined on $.fn (rebind, delayKeyup) run with this set as `this`.
				if (typeof $.fn[property] === 'function') return (...args) => $.fn[property].apply(wrapped, args);
				return () => wrapped;
			},
		});

		return wrapped;
	}

	const $ = (selector) => {
		let key;
		if (selector && typeof selector === 'object' && selector.key) key = selector.key;
		else if (typeof selector === 'string') key = selector;
		else key = selector === context.document ? 'document' : 'window';

		return make(key);
	};

	$.fn = {};
	$.inArray = (value, array) => array.indexOf(value);
	$.Deferred = () => ({resolve() {}});
	$.ui = {keyCode: {ESCAPE: 27}};

	const context = {document: {}, $};
	return {$, context, bindings};
}

function loadApplySkin(theme) {
	const {$, context, bindings} = createJQuery();
	const noop = () => {};

	Object.assign(context, {
		theme,
		keyup_delay: 500,
		select2SearchRows: 10,
		multiSelectAllText: 'All',
		multiSelectCountText: 'Selected',
		location: {pathname: '/cacti/host.php'},
		window: {location: {href: 'https://cacti.example/cacti/host.php'}},
		CsrfMagic: {end: noop},
		DOMPurify: {sanitize: (value) => value},
		setInterval: () => 1,
		clearInterval: noop,
		setTimeout: () => 1,
		clearTimeout: noop,
		basename: () => 'host.php',
		shouldCaptureClick: () => true,
	});

	for (const name of [
		'labelVisibleGraphActions', 'setSelectMenus', 'setGraphTabs', 'applyTableSizing',
		'setupPageTimeout', 'setupSpecialKeys', 'setupCollapsible', 'ajaxAnchors',
		'applySelectorVisibilityAndActions', 'setupObjectChange', 'setupSelectmenuScrollClose',
		'makeFiltersResponsive', 'setupButtonStyle', 'sessionMessageDisplay',
		'sessionNoticesDisplay', 'renderLanguages', 'responsiveUI', 'handleUserMenu',
		'loadTopTab', 'userMenuNavigationExists',
	]) {
		context[name] = noop;
	}

	vm.runInNewContext([
		extractPlugin('rebind'),
		extractPlugin('delayKeyup'),
		extractFunction('setupSortable'),
		extractFunction('setupBreadcrumbs'),
		extractFunction('setupResponsiveMenuAndTabs'),
		extractFunction('applyFormConditions'),
		extractFunction('applySkin'),
	].join('\n'), context);

	return {context, bindings};
}

const plain = (value) => JSON.parse(JSON.stringify(value));

function count(bindings, key, type) {
	return (bindings.get(key) || []).filter((binding) => binding.type === type).length;
}

for (const theme of [undefined, 'modern']) {
	test(`applySkin does not stack handlers when run repeatedly (theme ${theme || 'unset'})`, () => {
		const {context, bindings} = loadApplySkin(theme);

		const snapshot = () => JSON.stringify([...bindings].map(([key, list]) =>
			[key, list.map((binding) => [binding.type, ...binding.namespaces].join('.')).sort()]).sort());

		context.applySkin();
		const first = snapshot();

		for (let pass = 0; pass < 3; pass++) {
			context.theme = theme;
			context.applySkin();
		}

		assert.equal(snapshot(), first, 'a repeated applySkin() must leave the same handlers');

		const expected = [
			['form', 'submit'],
			['document', 'keydown'],
			['#password', 'keyup'],
			['#password_confirm', 'keyup'],
			['th.sortable', 'click'],
			['#breadcrumbs > li > a', 'click'],
			['window', 'orientationchange'],
			['window', 'fullscreenchange'],
			['i, a, th, td, img, input, label, select, button, .drillDown, .checkboxSlider', 'focus'],
			['i, a, th, td, img, input, label, select, button, .drillDown, .checkboxSlider', 'click'],
			["select.select2-multi-count:not(.select2-hidden-accessible)>item", 'change'],
			["select.select2-multi-count:not(.select2-hidden-accessible)>item", 'select2:select'],
			["select.select2-multi-count:not(.select2-hidden-accessible)>item", 'select2:unselect'],
		];

		for (const [key, type] of expected) {
			assert.equal(count(bindings, key, type), 1, `${key} ${type}`);
		}

		// shift tracking plus the tooltip-pin dismissal
		assert.equal(count(bindings, 'document', 'keyup'), 2);
		assert.equal(count(bindings, 'document', 'click'), 2);
		assert.equal(count(bindings, 'window', 'orientationchange,'), 0, 'no comma-suffixed event type');
	});
}

test('delayKeyup keeps adding plain handlers when no namespace is given', () => {
	const {$, context, bindings} = createJQuery();
	Object.assign(context, {keyup_delay: 700, setTimeout: () => 1, clearTimeout() {}});
	vm.runInNewContext(extractPlugin('rebind') + extractPlugin('delayKeyup'), context);

	$('#filter').delayKeyup(() => {});
	$('#filter').delayKeyup(() => {});
	assert.equal(count(bindings, '#filter', 'keyup'), 2);

	$('#filter').delayKeyup(() => {}, 600, 'ns');
	$('#filter').delayKeyup(() => {}, 600, 'ns');
	assert.equal(count(bindings, '#filter', 'keyup'), 3);
});

test('delayKeyup waits for the pause and only runs the latest timer', () => {
	const {$, context} = createJQuery();
	let handler;
	const timers = [];
	const cleared = [];

	Object.assign(context, {
		keyup_delay: 700,
		setTimeout: (callback, ms) => { timers.push([callback, ms]); return timers.length; },
		clearTimeout: (id) => cleared.push(id),
	});
	vm.runInNewContext(extractPlugin('rebind') + extractPlugin('delayKeyup'), context);

	// Capture the handler the plugin registers.
	const set = $('#field');
	set.on = (events, callback) => { handler = callback; return set; };
	set.off = () => set;
	context.$ = () => set;

	const callback = () => {};
	$.fn.delayKeyup.call(set, callback, 100);
	handler();
	handler();
	assert.deepEqual(timers.map(([fn, ms]) => [fn === callback, ms]), [[true, 700], [true, 700]]);
	assert.deepEqual(cleared, [0, 1]);

	$.fn.delayKeyup.call(set, callback, 900, 'ns');
	handler();
	assert.equal(timers[2][1], 900);

	$.fn.delayKeyup.call(set, callback);
	handler();
	assert.equal(timers[3][1], 700);

	$.fn.delayKeyup.call(set, callback, 500);
	handler();
	assert.equal(timers[4][1], 500);
});

test('applySkin password handlers run the checks after the typing pause', () => {
	const {context, bindings} = loadApplySkin('modern');
	const timers = [];
	const calls = [];

	context.setTimeout = (callback, ms) => { timers.push([callback, ms]); return timers.length; };
	context.checkPassword = (url) => calls.push(['checkPassword', url]);
	context.checkPasswordConfirm = () => calls.push(['checkPasswordConfirm']);
	context.applySkin();

	for (const key of ['#password', '#password_confirm']) {
		const [binding] = bindings.get(key);
		assert.deepEqual([binding.type, ...binding.namespaces], ['keyup', key === '#password' ? 'cactiCheckPass' : 'cactiCheckPassConfirm']);
		binding.handler();
	}

	assert.deepEqual(timers.map(([, ms]) => ms), [500, 500]);
	timers.forEach(([callback]) => callback());
	assert.deepEqual(plain(calls), [
		['checkPassword', 'https://cacti.example/cacti/host.php?action=checkpass'],
		['checkPasswordConfirm'],
	]);
});
