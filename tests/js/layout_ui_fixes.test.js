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
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '..', '..', 'include', 'layout.js'), 'utf8');

function extractFunction(name) {
	const start = source.indexOf(`function ${name}(`);
	assert.notEqual(start, -1, `${name}() must exist in layout.js`);
	const bodyStart = source.indexOf('{', start);
	let depth = 0;

	for (let offset = bodyStart; offset < source.length; offset++) {
		if (source[offset] === '{') depth++;
		if (source[offset] === '}' && --depth === 0) return source.slice(start, offset + 1);
	}

	throw new Error(`Unable to extract ${name}()`);
}

const plain = (value) => JSON.parse(JSON.stringify(value));

test('raiseMessage shows its message once and works after an earlier display', () => {
	const shown = [];
	const context = {
		MESSAGE_LEVEL_ERROR: 3,
		MESSAGE_LEVEL_MIXED: 5,
		errorReasonTitle: 'E', errorOnPage: 'EP',
		mixedReasonTitle: 'M', mixedOnPage: 'MP',
		sessionMessageTitle: 'S', sessionMessageSave: 'SP',
	};

	vm.runInNewContext(`
		var sessionMessage = {};
		function sessionMessageDisplay() {
			if (sessionMessage != null && sessionMessage.level !== undefined) {
				shown.push([sessionMessage.message, sessionMessage.level, errorReasonTitle, errorOnPage, mixedReasonTitle, mixedOnPage, sessionMessageTitle, sessionMessageSave]);
				sessionMessage = null;
			}
		}
		${extractFunction('raiseMessage')}
	`, Object.assign(context, {shown}));

	context.raiseMessage('mt', 'mh', 'mixed', 5);
	vm.runInNewContext('sessionMessageDisplay()', context);
	assert.deepEqual(plain(shown), [['mixed', 5, 'E', 'EP', 'mt', 'mh', 'S', 'SP']]);

	// A displayed session message leaves null behind; raising another must work.
	vm.runInNewContext('sessionMessage = null', context);
	context.raiseMessage('et', 'eh', 'error', 3);
	context.raiseMessage('it', 'ih', 'info', 1);
	assert.deepEqual(plain(shown.slice(1)), [
		['error', 3, 'et', 'eh', 'M', 'MP', 'S', 'SP'],
		['info', 1, 'E', 'EP', 'M', 'MP', 'it', 'ih'],
	]);

	// Labels and the pending message are restored afterwards.
	assert.deepEqual(
		plain(vm.runInNewContext('[sessionMessage, errorReasonTitle, errorOnPage, mixedReasonTitle, mixedOnPage, sessionMessageTitle, sessionMessageSave]', context)),
		[null, 'E', 'EP', 'M', 'MP', 'S', 'SP']
	);

	vm.runInNewContext('sessionMessage = {pending: true}', context);
	context.raiseMessage('it', 'ih', 'info', 1);
	assert.deepEqual(plain(vm.runInNewContext('sessionMessage', context)), {pending: true});
});

test('sessionNoticesDisplay passes each notice title to its popup', () => {
	const calls = [];
	const context = {
		MESSAGE_LEVEL_NONE: 0, MESSAGE_LEVEL_INFO: 1, MESSAGE_LEVEL_WARN: 2,
		MESSAGE_LEVEL_ERROR: 3, MESSAGE_LEVEL_CSRF: 4, MESSAGE_LEVEL_MIXED: 5,
		Array,
		PopupNotice: (message, title) => calls.push(['notice', message, title]),
		PopupWarning: (message, title) => calls.push(['warning', message, title]),
		PopupError: (message, title) => calls.push(['error', message, title]),
		PopupUnknown: (message, title) => calls.push(['unknown', message, title]),
		console: {log() {}},
		location: {reload() {}},
	};

	vm.runInNewContext(extractFunction('sessionNoticesDisplay'), context);
	context.sessionNotices = [
		{level: 1, message: 'a', title: 'Saved'},
		{level: 2, message: 'b', title: 'Careful'},
		{level: 3, message: 'c'},
		{level: 5, message: 'd', title: 'Mixed'},
	];
	context.sessionNoticesDisplay();

	assert.deepEqual(plain(calls), [
		['notice', 'a', 'Saved'],
		['warning', 'b', 'Careful'],
		['error', 'c', ''],
		['unknown', 'd', 'Mixed'],
	]);
	assert.equal('titLe' in context, false, 'no stray global');
});

test('sessionNoticesDisplay shows untyped messages such as the created graphs list', () => {
	const run = (extra) => {
		const calls = [];
		const context = Object.assign({
			MESSAGE_LEVEL_NONE: 0, MESSAGE_LEVEL_INFO: 1, MESSAGE_LEVEL_WARN: 2,
			MESSAGE_LEVEL_ERROR: 3, MESSAGE_LEVEL_CSRF: 4, MESSAGE_LEVEL_MIXED: 5,
			Array,
			PopupNotice: (message, title) => calls.push(['notice', message, title]),
			PopupWarning: (message, title) => calls.push(['warning', message, title]),
			PopupError: (message, title) => calls.push(['error', message, title]),
			PopupUnknown: (message, title) => calls.push(['unknown', message, title]),
			console: {log() { calls.push(['dropped']); }},
			location: {reload() {}},
		}, extra);

		vm.runInNewContext(extractFunction('sessionNoticesDisplay'), context);
		context.sessionNotices = [
			{id: 'debug_message', level: 0, message: '<table><tr><td>Created: Graph</td></tr></table>', title: null},
			{level: 0, message: 'b', title: 'Kept'},
		];
		context.sessionNoticesDisplay();

		return plain(calls);
	};

	assert.deepEqual(run({sessionMessageTitle: 'Operation successful'}), [
		['notice', '<table><tr><td>Created: Graph</td></tr></table>', 'Operation successful'],
		['notice', 'b', 'Kept'],
	]);
	assert.deepEqual(run({}), [
		['notice', '<table><tr><td>Created: Graph</td></tr></table>', null],
		['notice', 'b', 'Kept'],
	]);
});

test('setGraphTabs exposes the selected view through aria-selected', () => {
	const run = (href) => {
		const log = [];
		const $ = (selector) => {
			const set = {
				removeClass(name) { log.push([selector, 'removeClass', name]); return set; },
				addClass(name) { log.push([selector, 'addClass', name]); return set; },
				attr(name, value) { log.push([selector, 'attr', name, value]); return set; },
				prop(name, value) { log.push([selector, 'prop', name, value]); return set; },
			};
			return set;
		};
		const context = {$, window: {location: {href}}};

		vm.runInNewContext(extractFunction('setGraphTabs'), context);
		context.setGraphTabs();
		return plain(log);
	};

	for (const [action, selected] of [['tree', '#treeview'], ['list', '#listview'], ['preview', '#preview']]) {
		assert.deepEqual(run(`https://cacti.example/cacti/graph_view.php?action=${action}`), [
			['.lefttab', 'removeClass', 'selected'],
			['#tab-graphs', 'addClass', 'selected'],
			['#preview, #listview, #treeview', 'removeClass', 'selected'],
			['#preview, #listview, #treeview', 'attr', 'aria-selected', 'false'],
			[selected, 'addClass', 'selected'],
			[selected, 'attr', 'aria-selected', 'true'],
		], action);
	}

	assert.deepEqual(run('https://cacti.example/cacti/graph_view.php'), [
		['.lefttab', 'removeClass', 'selected'],
		['#tab-graphs', 'addClass', 'selected'],
	]);
	assert.deepEqual(run('https://cacti.example/cacti/host.php?action=tree'), []);
});

function labelIcons(glyphTitle, linkTitle, text) {
	const prepended = [];
	const removed = [];
	const glyph = {
		length: glyphTitle === undefined ? 0 : 1,
		attr(name) { return name === 'title' ? glyphTitle : undefined; },
		removeAttr(name) { removed.push(['glyph', name]); return glyph; },
	};
	const link = {
		attr(name) { return name === 'title' ? linkTitle : undefined; },
		text() { return text; },
		find(selector) {
			if (selector === '.iconLabel') return {length: 0};
			return {first() { return glyph; }, length: glyph.length};
		},
		removeAttr(name) { removed.push(['link', name]); return link; },
		prepend(item) { prepended.push(item); return link; },
	};
	let labelled;
	const wrapper = {
		data(key, value) { if (value !== undefined) labelled = value; return undefined; },
		find(selector) {
			if (selector === 'br') return {remove() {}};
			return {each(callback) { callback.call(link); }};
		},
	};
	const $ = (value) => {
		if (value === link) return link;
		return {text(label) { return {label}; }};
	};
	$.trim = undefined;

	const context = {$};
	vm.runInNewContext(extractFunction('labelGraphDrilldownIcons'), context);
	context.labelGraphDrilldownIcons({find: () => wrapper});

	assert.equal(labelled, true);
	return plain(prepended);
}

test('drill-down labels fall back to the link text without jQuery.trim', () => {
	assert.deepEqual(labelIcons(undefined, undefined, '  Plugin Action  '), [{label: 'Plugin Action'}]);
	assert.deepEqual(labelIcons(undefined, 'Link Title', 'ignored'), [{label: 'Link Title'}]);
	assert.deepEqual(labelIcons('Glyph Title', 'Link Title', 'ignored'), [{label: 'Glyph Title'}]);
	assert.deepEqual(labelIcons(undefined, undefined, '   '), []);
});

function graphsContext(tree = false) {
	const handlers = {};
	const calls = [];
	const elements = {
		'a[id$="_mrtg"]': 'graph_5_mrtg',
		'a[id$="_realtime"]': 'graph_7_realtime',
	};

	const $ = (selector) => {
		const id = typeof selector === 'object' ? selector.id : undefined;
		const set = {
			each(callback) {
				if (elements[selector]) callback.call({id: elements[selector]});
				return set;
			},
			attr(name, value) {
				if (value !== undefined) calls.push([id || selector, 'attr', name, value]);
				return name === 'id' ? id : undefined;
			},
			rebind(event, handler) { handlers[id || selector] = handler; return set; },
			children() { return set; },
			on() { return set; },
			val() { return ''; },
			is() { return false; },
			length: 0,
			html(value) { calls.push([selector, 'html', value]); return set; },
			trigger() { return set; },
			tooltip() { calls.push([selector, 'tooltip']); return set; },
			zoom() { calls.push([selector, 'zoom']); return set; },
			closest() { return set; },
		};
		if (selector === '#navigation') set.length = tree ? 1 : 0;
		return set;
	};
	$.ajaxQ = {abortAll() {}};

	const context = {
		$,
		urlPath: '/cacti/',
		pageName: 'graph_view.php',
		timeOffset: 0,
		realtimeArray: {7: true},
		keepRealtime: {7: '<img id="graph_7">'},
		getTimestampFromDate: () => 1,
		getMainWidth: () => 1000,
		closeDateFilters() {},
		setRealtimeLabel() {},
		labelVisibleGraphActions() {},
		setFilters() {},
		closeGraphDrilldown() {},
		shouldCaptureClick: () => true,
	};

	vm.runInNewContext(extractFunction('initializeGraphs'), context);
	return {context, handlers, calls};
}

test('the MRTG link href is a valid query URL', () => {
	const {context, calls} = graphsContext();

	context.initializeGraphs();
	assert.deepEqual(plain(calls.find((call) => call[1] === 'attr' && call[2] === 'href')),
		['graph_5_mrtg', 'attr', 'href', '/cacti/graph_view.php?action=view-preview&local_graph_id=5']);

	const tree = graphsContext(true);
	tree.context.initializeGraphs();
	assert.equal(tree.calls.find((call) => call[1] === 'attr' && call[2] === 'href')[3],
		'/cacti/graph_view.php?action=view-tree&local_graph_id=5');
});

test('turning realtime off re-initialises the restored graph', () => {
	const {context, handlers, calls} = graphsContext();

	context.initializeGraphs();
	vm.runInNewContext('realtimeArray = {7: true}', context);
	handlers.graph_7_realtime.call({id: 'graph_7_realtime'}, {preventDefault() {}, stopPropagation() {}});

	assert.ok(calls.some((call) => call[0] === '#graph_7' && call[1] === 'tooltip'));
	assert.ok(calls.some((call) => call[0] === '#graph_7' && call[1] === 'zoom'));
	assert.equal(calls.some((call) => call[0] === 'graph_id7'), false);
});
