// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
'use strict';
const assert = require('node:assert/strict');
const test = require('node:test');
const { layoutWindow } = require('./helpers/layout');

// Markup for one visible-icons graph action strip. Each entry is the link's own
// attributes plus the markup inside it.
function strip(links) {
	return '<div class="graphDrillDownAlways"><span class="iconWrapper">' +
		links.map(([attributes, inner]) => `<a ${attributes}>${inner}</a>`).join('') + '</span></div>';
}

function initialize(t, links, { withSpikeKill = true, activeLayout = 'icons' } = {}) {
	const window = layoutWindow(t, { html: strip(links) + '<div id="menuAnchor"></div>' });
	const state = { closed: 0, focused: 0 };
	const anchor = activeLayout === 'icons'
		? window.document.querySelector('.graphDrillDownAlways a')
		: window.document.getElementById('menuAnchor');

	if (withSpikeKill) window.spikeKillClose = () => { state.closed++; };
	if (activeLayout) window.spikeKillAnchor = anchor;
	window.$(anchor).on('focus', () => { state.focused++; });
	window.initGraphDrilldown();

	return { window, state, links: [...window.document.querySelectorAll('.graphDrillDownAlways a')] };
}

function press(window, keyCode) {
	window.$(window.document).trigger(window.$.Event('keydown', { keyCode }));
}

test('visible graph actions gain accessible names while keeping their tooltips', (t) => {
	const { links } = initialize(t, [
		['', '<i title="Details"></i>'],
		['title="Plugin action"', ''],
		['aria-label="Custom name"', '<i title="Icon tooltip"></i>'],
	]);

	assert.deepEqual(links.map((link) => link.getAttribute('aria-label')), ['Details', 'Plugin action', 'Custom name']);
	assert.equal(links[0].querySelector('i').getAttribute('title'), 'Details');
	assert.equal(links[1].getAttribute('title'), 'Plugin action');
});

test('Escape closes the visible-icons submenu and returns focus without running an action', (t) => {
	const { window, state } = initialize(t, [['', '<i title="Details"></i>']]);

	press(window, 9);
	assert.deepEqual(state, { closed: 0, focused: 0 });
	press(window, 27);
	assert.deepEqual(state, { closed: 1, focused: 1 });
});

test('visible-icons Escape is safe when SpikeKill is unavailable', (t) => {
	const { window } = initialize(t, [['', '<i title="Details"></i>']], { withSpikeKill: false });

	assert.doesNotThrow(() => press(window, 27));
});

for (const layout of [null, 'menu']) {
	test('Escape leaves inactive or collapsed-menu anchors alone: ' + layout, (t) => {
		const { window, state } = initialize(t, [['', '<i title="Details"></i>']], { activeLayout: layout });

		press(window, 27);
		assert.deepEqual(state, { closed: 0, focused: 0 });
	});
}

test('aggregate image actions and replacement icons receive names on refresh', (t) => {
	const { window, links } = initialize(t, [['', '<img title="Display Graphs from this Aggregate">']]);
	const wrapper = window.document.querySelector('.iconWrapper');

	assert.equal(links[0].getAttribute('aria-label'), 'Display Graphs from this Aggregate');
	wrapper.innerHTML = '<a><img title="Replacement aggregate"></a>';
	window.labelVisibleGraphActions();
	assert.equal(wrapper.querySelector('a').getAttribute('aria-label'), 'Replacement aggregate');
});

test('applySkin labels the visible graph actions before it builds tooltips', (t) => {
	const window = layoutWindow(t, { html: strip([['', '<i title="Details"></i>']]), globals: { CsrfMagic: { end() {} }, keyup_delay: 0 } });
	const order = [];
	const label = window.labelVisibleGraphActions;

	window.labelVisibleGraphActions = () => { order.push('label'); label(); };
	// The other page-behaviour steps of applySkin() are not under test here.
	for (const name of ['setSelectMenus', 'setGraphTabs', 'setupSortable', 'setupBreadcrumbs', 'applyTableSizing', 'setupPageTimeout',
		'setupSpecialKeys', 'setupCollapsible', 'ajaxAnchors', 'applySelectorVisibilityAndActions', 'setupObjectChange',
		'setupSelectmenuScrollClose', 'makeFiltersResponsive', 'setupResponsiveMenuAndTabs', 'setupButtonStyle']) {
		window[name] = () => {};
	}
	window.$.fn.tooltip = function () { order.push('tooltip'); return this; };
	window.applySkin();

	assert.ok(order.includes('tooltip'), 'applySkin() must build tooltips');
	assert.equal(order[0], 'label');
});

test('generated realtime names follow state changes but explicit names are preserved', (t) => {
	const { window, links } = initialize(t, [['', '<i title="Start realtime"></i>']]);
	const action = links[0];
	const glyph = () => action.querySelector('i');

	assert.equal(action.getAttribute('aria-label'), 'Start realtime');
	glyph().setAttribute('title', 'Stop realtime');
	window.labelVisibleGraphActions();
	assert.equal(action.getAttribute('aria-label'), 'Stop realtime');
	glyph().setAttribute('title', 'Start realtime');
	window.labelVisibleGraphActions();
	assert.equal(action.getAttribute('aria-label'), 'Start realtime');
	action.setAttribute('aria-label', 'Custom action');
	glyph().setAttribute('title', 'Stop realtime');
	window.labelVisibleGraphActions();
	assert.equal(action.getAttribute('aria-label'), 'Custom action');
});

for (const active of [false, true]) {
	test(`toggling realtime ${active ? 'off' : 'on'} relabels the graph actions after the realtime state changes`, (t) => {
		const window = layoutWindow(t, {
			html: '<input id="date1" value="2020-01-15 13:30:00"><input id="date2" value="2020-01-15 14:30:00">' +
				'<a id="graph_7_realtime"></a><div id="wrapper_7"></div>',
			globals: { realtimeArray: { 7: active }, keepRealtime: { 7: '' }, pageName: 'graph_view.php', timeOffset: 0 },
		});
		const order = [];

		window.$.ajaxQ = { abortAll() {} };
		window.$.fn.tooltip = function () { return this; };
		window.$.fn.zoom = function () { return this; };
		window.setRealtimeLabel = () => order.push('setRealtimeLabel');
		window.labelVisibleGraphActions = () => order.push('labelVisibleGraphActions');
		window.setFilters = () => {};
		window.realtimeGrapher = () => {};
		window.initializeGraphs();
		order.length = 0;
		window.$('#graph_7_realtime').trigger(window.$.Event('click', { which: 1, button: 0 }));

		assert.deepEqual(order, ['setRealtimeLabel', 'labelVisibleGraphActions']);
	});
}
