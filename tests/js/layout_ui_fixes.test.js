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

const plain = (value) => JSON.parse(JSON.stringify(value));

test('raiseMessage shows its message once and works after an earlier display', (t) => {
	const shown = [];
	const window = layoutWindow(t, {
		globals: {
			errorReasonTitle: 'E', errorOnPage: 'EP',
			mixedReasonTitle: 'M', mixedOnPage: 'MP',
			sessionMessageTitle: 'S', sessionMessageSave: 'SP',
		},
	});

	// The dialog itself is not under test: record what it would be given.
	window.sessionMessageDisplay = () => {
		if (window.sessionMessage != null && window.sessionMessage.level !== undefined) {
			shown.push([window.sessionMessage.message, window.sessionMessage.level, window.errorReasonTitle, window.errorOnPage, window.mixedReasonTitle, window.mixedOnPage, window.sessionMessageTitle, window.sessionMessageSave]);
			window.sessionMessage = null;
		}
	};
	window.sessionMessage = {};

	window.raiseMessage('mt', 'mh', 'mixed', 5);
	window.sessionMessageDisplay();
	assert.deepEqual(plain(shown), [['mixed', 5, 'E', 'EP', 'mt', 'mh', 'S', 'SP']]);

	// A displayed session message leaves null behind; raising another must work.
	window.sessionMessage = null;
	window.raiseMessage('et', 'eh', 'error', 3);
	window.raiseMessage('it', 'ih', 'info', 1);
	assert.deepEqual(plain(shown.slice(1)), [
		['error', 3, 'et', 'eh', 'M', 'MP', 'S', 'SP'],
		['info', 1, 'E', 'EP', 'M', 'MP', 'it', 'ih'],
	]);

	// Labels and the pending message are restored afterwards.
	assert.deepEqual(
		plain([window.sessionMessage, window.errorReasonTitle, window.errorOnPage, window.mixedReasonTitle, window.mixedOnPage, window.sessionMessageTitle, window.sessionMessageSave]),
		[null, 'E', 'EP', 'M', 'MP', 'S', 'SP']
	);

	window.sessionMessage = { pending: true };
	window.raiseMessage('it', 'ih', 'info', 1);
	assert.deepEqual(plain(window.sessionMessage), { pending: true });
});

function noticeWindow(t, globals = {}) {
	const calls = [];
	const window = layoutWindow(t, { globals });

	Object.assign(window, {
		PopupNotice: (message, title) => calls.push(['notice', message, title]),
		PopupWarning: (message, title) => calls.push(['warning', message, title]),
		PopupError: (message, title) => calls.push(['error', message, title]),
		PopupUnknown: (message, title) => calls.push(['unknown', message, title]),
	});

	return { window, calls };
}

test('sessionNoticesDisplay passes each notice title to its popup', (t) => {
	const { window, calls } = noticeWindow(t);

	window.sessionNotices = [
		{ level: 1, message: 'a', title: 'Saved' },
		{ level: 2, message: 'b', title: 'Careful' },
		{ level: 3, message: 'c' },
		{ level: 5, message: 'd', title: 'Mixed' },
	];
	window.sessionNoticesDisplay();

	assert.deepEqual(plain(calls), [
		['notice', 'a', 'Saved'],
		['warning', 'b', 'Careful'],
		['error', 'c', ''],
		['unknown', 'd', 'Mixed'],
	]);
	assert.equal('titLe' in window, false, 'no stray global');
});

test('sessionNoticesDisplay shows untyped messages such as the created graphs list in the dialog', (t) => {
	const { window, calls } = noticeWindow(t, { sessionMessageTitle: 'Operation successful', sessionMessageSave: 'Details are below.' });

	window.raiseMessage = (title, header, message, level) => calls.push(['dialog', title, header, message, level]);
	window.console = { log() { calls.push(['dropped']); } };
	window.sessionNotices = [
		{ id: 'debug_message', level: 0, message: '<table><tr><td>Created: Graph</td></tr></table>', title: null },
		{ level: 0, message: 'b', title: 'Kept' },
	];
	window.sessionNoticesDisplay();

	assert.deepEqual(plain(calls), [
		['dialog', 'Operation successful', 'Details are below.', '<table><tr><td>Created: Graph</td></tr></table>', 0],
		['dialog', 'Kept', 'Details are below.', 'b', 0],
	]);
});

test('setGraphTabs exposes the selected view through aria-selected', (t) => {
	const tabs = '<a class="lefttab selected" id="other"></a><a class="lefttab" id="tab-graphs"></a>' +
		'<a id="preview" class="selected"></a><a id="listview" class="selected"></a><a id="treeview" class="selected"></a>';
	const run = (href) => {
		const window = layoutWindow(t, { url: href, html: tabs });

		window.setGraphTabs();

		return Object.fromEntries([...window.document.querySelectorAll('a')].map((link) => [link.id, [link.className, link.getAttribute('aria-selected')]]));
	};

	for (const [action, selected] of [['tree', 'treeview'], ['list', 'listview'], ['preview', 'preview']]) {
		assert.deepEqual(run(`https://cacti.example/cacti/graph_view.php?action=${action}`), {
			other: ['lefttab', null],
			'tab-graphs': ['lefttab selected', null],
			preview: [selected === 'preview' ? 'selected' : '', selected === 'preview' ? 'true' : 'false'],
			listview: [selected === 'listview' ? 'selected' : '', selected === 'listview' ? 'true' : 'false'],
			treeview: [selected === 'treeview' ? 'selected' : '', selected === 'treeview' ? 'true' : 'false'],
		}, action);
	}

	assert.deepEqual(run('https://cacti.example/cacti/graph_view.php'), {
		other: ['lefttab', null],
		'tab-graphs': ['lefttab selected', null],
		preview: ['selected', null],
		listview: ['selected', null],
		treeview: ['selected', null],
	});
	assert.deepEqual(run('https://cacti.example/cacti/host.php?action=tree'), {
		other: ['lefttab selected', null],
		'tab-graphs': ['lefttab', null],
		preview: ['selected', null],
		listview: ['selected', null],
		treeview: ['selected', null],
	});
});

// Opens the first graph's action menu, which builds the labelled rows.
function labelIcons(t, link) {
	const window = layoutWindow(t, {
		html: `<div class="graphWrapperOuter"><div class="graphDrillDownToggle"><a class="graphDrillDownMenu" href="#"></a><span class="iconWrapper"><br>${link}</span></div></div>`,
	});

	assert.equal(window.$.trim, undefined, 'jQuery has no trim(); the labels must not need it');
	window.initGraphDrilldown();
	window.$('.graphDrillDownMenu').trigger(window.$.Event('click', { which: 1 }));

	assert.equal(window.$('.iconWrapper').data('ddLabeled'), true);
	assert.equal(window.document.querySelector('.iconWrapper br'), null);

	return [...window.document.querySelectorAll('.iconLink .iconLabel')].map((label) => label.textContent);
}

test('drill-down labels fall back to the link text without jQuery.trim', (t) => {
	assert.deepEqual(labelIcons(t, '<a class="iconLink">  Plugin Action  </a>'), ['Plugin Action']);
	assert.deepEqual(labelIcons(t, '<a class="iconLink" title="Link Title">ignored</a>'), ['Link Title']);
	assert.deepEqual(labelIcons(t, '<a class="iconLink" title="Link Title"><i title="Glyph Title"></i>ignored</a>'), ['Glyph Title']);
	assert.deepEqual(labelIcons(t, '<a class="iconLink">   </a>'), []);
});

function graphsWindow(t, { tree = false } = {}) {
	const calls = [];
	const window = layoutWindow(t, {
		url: 'https://cacti.example/cacti/graph_view.php',
		html: '<input id="date1" value="2020-01-15 13:30:00"><input id="date2" value="2020-01-15 14:30:00">' +
			(tree ? '<div id="navigation"></div>' : '') +
			'<a id="graph_5_mrtg"></a><a id="graph_7_realtime"></a><div id="wrapper_7"></div>',
		globals: { pageName: 'graph_view.php', timeOffset: 0, realtimeArray: { 7: true }, keepRealtime: { 7: '<img id="graph_7">' } },
	});

	Object.assign(window, { setRealtimeLabel() {}, labelVisibleGraphActions() {}, setFilters() {}, closeGraphDrilldown() {}, closeDateFilters() {} });
	window.$.ajaxQ = { abortAll() {} };
	for (const method of ['tooltip', 'zoom']) {
		window.$.fn[method] = function () { calls.push([this[0] && this[0].id, method]); return this; };
	}

	return { window, calls };
}

test('the MRTG link href is a valid query URL', (t) => {
	const { window } = graphsWindow(t);

	window.initializeGraphs();
	assert.equal(window.document.getElementById('graph_5_mrtg').getAttribute('href'), '/cacti/graph_view.php?action=view-preview&local_graph_id=5');

	const tree = graphsWindow(t, { tree: true });
	tree.window.initializeGraphs();
	assert.equal(tree.window.document.getElementById('graph_5_mrtg').getAttribute('href'), '/cacti/graph_view.php?action=view-tree&local_graph_id=5');
});

test('turning realtime off re-initialises the restored graph', (t) => {
	const { window, calls } = graphsWindow(t);

	window.initializeGraphs();
	calls.length = 0;
	window.realtimeArray = { 7: true };
	window.$('#graph_7_realtime').trigger(window.$.Event('click', { which: 1 }));

	assert.ok(calls.some((call) => call[0] === 'graph_7' && call[1] === 'tooltip'));
	assert.ok(calls.some((call) => call[0] === 'graph_7' && call[1] === 'zoom'));
	assert.equal(calls.some((call) => call[0] === 'graph_id7'), false);
});
