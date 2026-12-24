/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
'use strict';

/*
 * layout.js declares the temporary variables of markFilterTDs(),
 * makeFiltersResponsive(), tuneFilter(), setSelectMenus() and keepWindowSize()
 * with var instead of leaking them as globals. Each test runs the production
 * function in Chromium with the vendored jQuery, checks its visible result and
 * that none of the former implicit globals is created on window.
 */

const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '../../..');
require('./fixture-coverage').collectCoverage(test);

const origin = 'http://cacti-fixture';
const layout = fs.readFileSync(path.join(root, 'include/layout.js'), 'utf8');
const asset = name => path.join(root, 'include/js', name);

// Returns the block that starts at marker, padded so it keeps its line numbers
// and named so changed-line coverage maps back to include/layout.js.
function slice(marker) {
	const start = layout.indexOf(marker);
	expect(start, marker).toBeGreaterThan(-1);
	let depth = 0;
	for (let offset = layout.indexOf('{', start); offset < layout.length; offset++) {
		if (layout[offset] === '{') depth++;
		if (layout[offset] === '}' && --depth === 0) {
			return '\n'.repeat(layout.slice(0, start).split('\n').length - 1) + layout.slice(start, offset + 1) +
				`;\n//# sourceURL=${origin}/include/layout.js`;
		}
	}
	throw new Error(`Unable to extract ${marker}`);
}

async function boot(page, body, functions, setup = '') {
	await page.route(origin + '/**', route => route.fulfill({
		contentType: 'text/html', body: `<!DOCTYPE html><html><head><title>Cacti</title></head><body>${body}</body></html>`,
	}));
	await page.goto(origin + '/index.php');
	for (const name of ['jquery.js', 'jquery-ui.js', 'select2.js']) {
		await page.addScriptTag({ path: asset(name) });
	}
	if (setup) {
		await page.addScriptTag({ content: setup });
	}
	for (const marker of functions) {
		await page.addScriptTag({ content: slice(marker) });
	}
}

const leaked = (page, names) => page.evaluate(
	list => list.filter(name => name in window), names);

test('markFilterTDs numbers the cells of a filter table and keeps its counters local', async ({ page }) => {
	await boot(page, `<table id="filter_child"><tr><td>a</td><td>b</td></tr><tr><td>c</td></tr></table>`,
		['function markFilterTDs(']);
	await page.evaluate(() => markFilterTDs('filter_child', 7));

	expect(await page.evaluate(() => [...document.querySelectorAll('#filter_child td')].map(td => td.id)))
		.toEqual(['fn7tr0td0', 'fn7tr0td1', 'fn7tr1td0']);
	expect(await leaked(page, ['trNum', 'tdNum'])).toEqual([]);
});

test('makeFiltersResponsive wires the filter header and contents and keeps them local', async ({ page }) => {
	await boot(page, `<div id="filter" class="cactiTable"><div class="cactiTableButton"></div>
		<div id="filter_child"><table class="filterTable"><tr><td><input id="export" title="Export" type="button"></td></tr></table></div></div>`,
		['function pageHasHidableColumnsAndProfile(', 'function toggleFilterAndIcon(', 'function makeFiltersResponsive('],
		`window.Storages = { sessionStorage: { isSet: () => false, get: () => 'visible', set() {} } };
		$.fn.rebind = function (type, handler) { return this.off(type).on(type, handler); };
		$.fn.tooltip = function () { return this; };
		var clearFilterTitle = 'Clear', tableConstraints = 'Constraints', showHideFilter = 'Toggle';`);
	await page.evaluate(() => makeFiltersResponsive());

	expect(await page.evaluate(() => ({
		export: $('#filter .cactiFilterExport').length,
		title: $('#filter .cactiFilterExport').attr('title'),
		state: $('#filter .cactiFilterState').length,
		visible: $('#filter_child').is(':visible'),
	}))).toEqual({ export: 1, title: 'Export', state: 1, visible: true });
	expect(await leaked(page, ['filterHeader', 'filterContents'])).toEqual([]);
});

test('tuneFilter shows a hidden cell that fits the width and keeps showWidth local', async ({ page }) => {
	await boot(page, `<table id="filter" style="width:200px"><tr><td id="a" style="display:none;width:40px">a</td><td>b</td></tr></table>`,
		['function tuneFilter('], '');
	await page.evaluate(() => {
		// A width of 600px leaves room for the hidden cell, so it is shown again.
		$('#a').css('display', 'none');
		tuneFilter($('#filter'), 600);
	});

	expect(await page.evaluate(() => $('#a').is(':visible'))).toBe(true);
	expect(await leaked(page, ['showWidth'])).toEqual([]);
});

test('setSelectMenus reports the number of selected graph templates and keeps myReturn local', async ({ page }) => {
	await boot(page, `<select id="graph_template_id" class="graph-multiselect" multiple><option value="-1">All</option><option value="1">One</option></select>`,
		['function setSelectMenus('],
		`var searchPlaceholder = 'Search', select2SearchRows = 10, allSelectedText = 'All Selected', allText = 'All', noneText = 'None',
			templatesSelected = 'Selected', faIcons = {}, multiSelectAllText = 'All', multiSelectCountText = 'selected';
		window.captured = null;
		$.fn.multiselect = function (options) { window.captured = options; return this; };
		$.fn.textWidth = function () { return 10; };
		$.fn.dropcolor = function () { return this; };
		$.fn.dropicon = function () { return this; };
		$.fn.multiselectfilter = function () { return this; };
		var searchEnterKeyword = 'Search';
		function applyGraphFilter() {}`);
	await page.evaluate(() => setSelectMenus());

	expect(await page.evaluate(() => [
		captured.selectedText(2, 3, [{ value: '1' }, { value: '2' }]),
		captured.selectedText(1, 3, [{ value: '-1' }]),
	])).toEqual(['2 Selected', 'All Selected']);
	expect(await leaked(page, ['myReturn'])).toEqual([]);
});

for (const tabs of [true, false]) {
	test(`keepWindowSize sizes the page content${tabs ? ' and reads the user tabs' : ''} and keeps its measurements local`, async ({ page }) => {
		await page.setViewportSize({ width: 900, height: 700 });
		await boot(page, `<div id="cactiPageHead" style="height:30px">h</div><div id="breadCrumbBar" style="height:20px">b</div>
			<div id="cactiContent">c</div><div id="navigation"></div><div id="navigation_right"></div><div id="content"></div>
			<div id="cactiPageBottom" style="height:10px">f</div>
			<div id="tabs"><div class="maintabs"><nav><ul><li><a class="lefttab" id="tab-graphs">g</a></li></ul></nav></div>${tabs ? '<div class="usertabs">u</div>' : ''}</div>
			<ul id="submenu-ellipsis"></ul><div class="ellipsis"></div>`,
			['function showCurrentTab(', 'function hideCurrentTab(', 'function tabsWrapping(', 'function keepWindowSize('],
			`var resizeTimeout = true, resizeDelta = 100, pageWidth = 0;
			function waitForFinalEvent(callback) { callback(); }
			function responsiveUI() {}
			function responsiveResizeGraphs() {}
			function getTreeSearchWidth(width) { return Math.max(width - 70, 40); }
			function setupResponsiveMenuAndTabs() {}`);
		await page.evaluate(() => keepWindowSize());

		expect(await page.evaluate(() => [$('body').css('height'), $('#cactiContent').css('height'), $('#content').css('height')]))
			.toEqual(['700px', '640px', '636px']);
		expect(await leaked(page, ['heightPage', 'heightPageHead', 'heightBreadCrumbBar', 'heightPageBottom',
			'heightPageContent', 'mainTabHeight', 'userTabPos'])).toEqual([]);
	});
}
