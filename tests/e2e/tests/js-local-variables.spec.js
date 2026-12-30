/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
'use strict';

/*
 * include/layout.js and the inline scripts of the console pages declare the
 * variables of a function with var, so they stay local instead of becoming
 * implicit globals. Each test runs the checked-in code in Chromium with the
 * vendored jQuery and jQuery UI, checks what the function does, and checks
 * that none of its former implicit globals exists on window afterwards.
 *
 * An inline script is cut out of its PHP file, padded to keep its line
 * numbers and named after the file, so browser coverage maps back to it.
 */

const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '../../..');
require('./fixture-coverage').collectCoverage(test);

const origin = 'http://cacti-fixture';
const sources = {};

function read(file) {
	if (!(file in sources)) {
		sources[file] = fs.readFileSync(path.join(root, file), 'utf8');
	}
	return sources[file];
}

// Replace the PHP that prints translated text or a number with its value.
function unphp(text, values = []) {
	let result = text;
	for (const [pattern, value] of values) {
		result = result.replace(pattern, value);
	}
	return result
		.replace(/<\?php print (?:json_encode|cacti_js_encode)\((?:__esc|__)\((['"])([\s\S]*?)\1\)\); \?>/g, (match, quote, value) => JSON.stringify(value))
		.replace(/<\?php print (?:__esc|__)\((['"])([\s\S]*?)\1\); \?>/g, (match, quote, value) => value);
}

/*
 * The statement or function whose block contains the line that holds
 * `inner`: it starts at the nearest earlier line that contains `opener` and
 * ends on the line that closes its first brace.
 */
function block(file, inner, opener, { prefix = '', values = [], after = '' } = {}) {
	const source = read(file);
	const from = after ? source.indexOf(after) : 0;
	expect(from, `${after} in ${file}`).toBeGreaterThan(-1);
	const at = source.indexOf(inner, from);
	expect(at, `${inner} in ${file}`).toBeGreaterThan(-1);
	if (!after) {
		expect(source.indexOf(inner, at + 1), `${inner} is unique in ${file}`).toBe(-1);
	}
	const lineStarts = [0];
	for (let offset = source.indexOf('\n'); offset !== -1; offset = source.indexOf('\n', offset + 1)) {
		lineStarts.push(offset + 1);
	}
	let line = lineStarts.findLastIndex(start => start <= at);
	while (line >= 0 && !source.slice(lineStarts[line], source.indexOf('\n', lineStarts[line])).includes(opener)) {
		line--;
	}
	expect(line, `${opener} before ${inner}`).toBeGreaterThanOrEqual(0);
	const start = lineStarts[line];
	let depth = 0;
	let end = -1;
	for (let offset = source.indexOf('{', start); offset < source.length; offset++) {
		if (source[offset] === '{') depth++;
		if (source[offset] === '}' && --depth === 0) {
			end = source.indexOf('\n', offset);
			break;
		}
	}
	expect(end, `end of ${opener}`).toBeGreaterThan(-1);
	const body = unphp(source.slice(start, end), values);
	expect(body, `PHP left in ${opener}`).not.toContain('<?');
	return '\n'.repeat(line) + prefix + body + `\n//# sourceURL=${origin}/${file}`;
}

// The lines of a file from the one holding `from` up to the one holding `to`.
function region(file, from, to) {
	const source = read(file);
	const start = source.lastIndexOf('\n', source.indexOf(from)) + 1;
	const end = source.indexOf('\n', source.indexOf(to, start) - 1) + 1;
	expect(start, from).toBeGreaterThan(0);
	expect(end, to).toBeGreaterThan(start);
	return '\n'.repeat(source.slice(0, start).split('\n').length - 1) + source.slice(start, end) + `\n//# sourceURL=${origin}/${file}`;
}

const asset = name => path.join(root, 'include/js', name);

// Serve a fixture page and load the vendored libraries, then run the setup.
async function boot(page, { url = 'index.php', body = '', handler, setup, arg } = {}) {
	await page.route(origin + '/**', async route => {
		if (handler && await handler(route, new URL(route.request().url()))) {
			return;
		}
		await route.fulfill({ contentType: 'text/html', body: `<!DOCTYPE html><html><head><title>Cacti</title></head><body>${body}</body></html>` });
	});
	await page.goto(`${origin}/${url}`);
	await page.addScriptTag({ path: asset('jquery.js') });
	await page.addScriptTag({ path: asset('jquery-ui.js') });
	await page.evaluate(() => {
		$.fn.rebind = function (type, handler) { return this.off(type).on(type, handler); };
		window.applySkin = () => {};
		window.getPresentHTTPError = () => {};
		window.urlPath = '';
		window.calls = [];
		window.loadUrl = options => { window.calls.push(['loadUrl', options]); };
		window.postUrl = (options, data) => { window.calls.push(['postUrl', options, data]); };
	});
	if (setup) {
		await page.evaluate(setup, arg);
	}
}

const run = (page, code) => page.addScriptTag({ content: code });
const leaked = (page, names) => page.evaluate(list => list.filter(name => Object.prototype.hasOwnProperty.call(window, name)), names);

// ---------------------------------------------------------------------------
// The delete confirmation dialogs of the editors
// ---------------------------------------------------------------------------

const confirmations = [
	{ file: 'automation_snmp.php', opener: "$('.delete').click(", inner: "request = 'automation_snmp.php?action=item_remove_confirm", id: '4_9',
		expect: 'automation_snmp.php?action=item_remove_confirm&item_id=4&id=9', title: 'Delete SNMP Option Item' },
	{ file: 'cdef.php', opener: "$('.delete').click(", inner: "request = 'cdef.php?action=item_remove_confirm", id: '3_7',
		expect: 'cdef.php?action=item_remove_confirm&id=3&cdef_id=7', title: 'Delete CDEF Item' },
	{ file: 'color_templates.php', opener: "$('.delete').click(", inner: "request = 'color_templates.php?action=item_remove_confirm", id: '3_7',
		expect: 'color_templates.php?action=item_remove_confirm&id=3&color_id=7', title: 'Delete Color Item' },
	{ file: 'vdef.php', opener: "$('.delete').unbind().click(", inner: "request = 'vdef.php?action=item_remove_confirm", id: '3_7',
		expect: 'vdef.php?action=item_remove_confirm&id=3&vdef_id=7', title: 'Delete VDEF Item' },
	{ file: 'data_source_profiles.php', opener: "$('.delete').click(", inner: "request = 'data_source_profiles.php?action=item_remove_confirm", id: '3_7',
		expect: 'data_source_profiles.php?action=item_remove_confirm&id=7&profile_id=3', title: 'Delete Data Source Profile Item' },
	{ file: 'automation_templates.php', opener: "$('.delete').click(", inner: "request = $(this).attr('href');", id: '1',
		href: 'automation_templates.php?action=item_remove&id=5&item_id=6', title: 'Delete Item from Device Rule' },
	{ file: 'data_input.php', opener: "$('.delete').unbind().click(", inner: "request = $(this).attr('href');", id: '1',
		href: 'data_input.php?action=field_remove_confirm&id=2&data_input_id=3', title: 'Delete Data Input Field' },
	{ file: 'data_queries.php', opener: "$('.delete').click(", inner: "request = $(this).attr('href');", id: '1',
		href: 'data_queries.php?action=item_remove_confirm&id=8&snmp_query_id=2', title: 'Delete Associated Graph' },
	{ file: 'host.php', opener: "$('.delete').click(", inner: "request = $(this).attr('href');", id: '1',
		href: 'host.php?action=item_remove_gt_confirm&id=8&host_template_id=2', title: 'Delete Item from Device Template' },
];

for (const item of confirmations) {
	test(`${item.file} asks the server to confirm a delete and shows the answer in a dialog without leaking the request`, async ({ page }) => {
		const requested = [];
		const expected = item.expect ?? item.href;
		await boot(page, {
			url: item.file,
			body: `<div id="main"></div><div id="cdialog"></div><a class="delete" id="${item.id}" href="${item.href ?? '#'}">Delete</a>`,
			handler: async (route, url) => {
				// The page itself has no query string; the confirmation request does.
				if (!url.search) {
					return false;
				}
				requested.push(url.pathname.slice(1) + url.search);
				await route.fulfill({ contentType: 'text/html', body: '<p id="confirmText">Really delete?</p>' });
				return true;
			},
		});
		await run(page, block(item.file, item.inner, item.opener));
		await page.locator('a.delete').click();

		await expect(page.locator('.ui-dialog-title')).toHaveText(item.title);
		await expect(page.locator('#confirmText')).toHaveText('Really delete?');
		expect(requested).toEqual([expected]);
		expect(await leaked(page, ['request'])).toEqual([]);
	});
}

// ---------------------------------------------------------------------------
// Aggregate total and skip toggles
// ---------------------------------------------------------------------------

const totals = [
	{ file: 'aggregate_graphs.php', inner: "altId = id.replace('skip', 'total');", opener: "$('input[id^=\"agg_total\"], input[id^=\"agg_skip\"]').click(", expect: ['changeTotals', 'updateSaveButton'] },
	{ file: 'aggregate_templates.php', inner: "altId = id.replace('skip', 'total');", opener: "$('input[id^=\"agg_total\"], input[id^=\"agg_skip\"]').click(", expect: ['updateSaveButton'] },
	{ file: 'graphs.php', inner: "altId = id.replace('skip', 'total');", opener: "$('input[id^=\"agg_total\"], input[id^=\"agg_skip\"]').click(", expect: ['checkSubmit'] },
];

for (const item of totals) {
	test(`${item.file} turns the matching total off when a skip box is ticked and the other way round, keeping altId local`, async ({ page }) => {
		await boot(page, {
			url: item.file,
			body: '<input type="checkbox" id="agg_total_5"><input type="checkbox" id="agg_skip_5" checked>',
			setup: () => {
				window.called = [];
				for (const name of ['changeTotals', 'updateSaveButton', 'checkSubmit']) {
					window[name] = () => window.called.push(name);
				}
			},
		});
		await run(page, block(item.file, item.inner, item.opener));

		// Ticking the total clears the skip box; the skip id carries the word first.
		await page.locator('#agg_total_5').check();
		expect(await page.evaluate(() => [document.querySelector('#agg_total_5').checked, document.querySelector('#agg_skip_5').checked])).toEqual([true, false]);
		// Ticking skip clears the total again.
		await page.locator('#agg_skip_5').check();
		expect(await page.evaluate(() => [document.querySelector('#agg_total_5').checked, document.querySelector('#agg_skip_5').checked])).toEqual([false, true]);
		expect(await page.evaluate(() => window.called)).toEqual([...item.expect, ...item.expect]);
		expect(await leaked(page, ['altId'])).toEqual([]);
	});
}

test('toggleFieldEnabled in the aggregate configuration switches a field with its checkbox and keeps fieldId local', async ({ page }) => {
	await boot(page, {
		url: 'aggregate_templates.php',
		body: '<input type="checkbox" id="t_legend"><input id="legend" class="ui-state-disabled" disabled>',
	});
	await run(page, block('lib/api_aggregate.php', 'fieldId  = toggleFieldId.substr(2);', 'function toggleFieldEnabled('));
	const state = () => page.evaluate(() => [$('#legend').prop('disabled'), $('#legend').hasClass('ui-state-disabled')]);

	await page.evaluate(() => toggleFieldEnabled('t_legend'));
	expect(await state()).toEqual([false, false]);
	await page.evaluate(() => toggleFieldEnabled('t_legend'));
	expect(await state()).toEqual([true, true]);
	expect(await leaked(page, ['fieldId'])).toEqual([]);
});

// ---------------------------------------------------------------------------
// Page scripts with a single function
// ---------------------------------------------------------------------------

test('get_size counts the checked consolidation functions in the size request and keeps checked local', async ({ page }) => {
	const requested = [];
	await boot(page, {
		url: 'data_source_profiles.php',
		body: '<select id="consolidation_function_id" multiple></select><table><tr id="row_size"><td class="formColumnRight">old</td></tr></table>',
		handler: async (route, url) => {
			if (!url.search.includes('ajax_size')) {
				return false;
			}
			requested.push(url.search);
			await route.fulfill({ contentType: 'text/plain', body: '12 MB' });
			return true;
		},
		setup: () => {
			window.profile_id = 4;
			$.fn.multiselect = function (method) { return method === 'getChecked' ? [1, 2, 3] : this; };
		},
	});
	await run(page, block('data_source_profiles.php', "checked = $('#consolidation_function_id').multiselect('getChecked').length;", 'function get_size('));
	await page.evaluate(() => get_size());

	await expect(page.locator('#row_size .formColumnRight')).toHaveText('12 MB');
	expect(requested).toEqual(['?action=ajax_size&type=profile&id=4&cfs=3']);
	expect(await leaked(page, ['checked'])).toEqual([]);
});

test('resizeWrapper scrolls a CSV wider than the page and leaves a narrow one alone, keeping its widths local', async ({ page }) => {
	await page.setViewportSize({ width: 800, height: 600 });
	await boot(page, {
		url: 'graph_xport.php',
		body: '<div id="navigation" style="width:100px;height:10px"></div><div class="wrapperTop" style="display:none"><div class="fake"></div></div>' +
			'<div class="wrapperMain" style="display:none;width:1000px"><div style="width:1000px;height:10px"></div></div>',
	});
	await run(page, block('graph_xport.php', "mainWidth = $(window).width() - $('#navigation').outerWidth() - 40;", 'function resizeWrapper('));
	await page.evaluate(() => resizeWrapper());

	// 800 - 100 - 40 leaves 660px, so the 1000px CSV scrolls inside it.
	expect(await page.evaluate(() => ({
		main: $('.wrapperMain').css('width'), overflow: $('.wrapperMain').css('overflow-x'),
		fake: $('.fake').css('width'), top: $('.wrapperTop').css('height'), shown: $('.wrapperMain').is(':visible'),
	}))).toEqual({ main: '660px', overflow: 'scroll', fake: '1000px', top: '20px', shown: true });

	await page.evaluate(() => { $('.wrapperMain').css({ width: '200px', overflow: 'visible' }).children().css('width', '100px'); resizeWrapper(); });
	expect(await page.evaluate(() => ({ top: $('.wrapperTop').is(':visible'), main: $('.wrapperMain')[0].style.width }))).toEqual({ top: false, main: '100%' });
	expect(await leaked(page, ['mainWidth', 'csvWidth'])).toEqual([]);
});

test('resizeWindow sizes the content area from the navigation and the main area and keeps its measurements local', async ({ page }) => {
	await boot(page, {
		url: 'index.php',
		body: '<div id="navigation_right" style="height:321px"></div><div id="main" style="width:456px"><div class="content"></div></div>',
	});
	await run(page, block('index.php', "height = parseInt($('#navigation_right').height());", 'function resizeWindow('));
	await page.evaluate(() => resizeWindow());

	expect(await page.evaluate(() => ({ height: $('.content').css('height'), width: $('.content').css('width'), margin: $('.content').css('margin-top') })))
		.toEqual({ height: '321px', width: '456px', margin: '-5px' });
	expect(await leaked(page, ['height', 'width'])).toEqual([]);
});

test('changing a reindex method reloads the device with its ids and keeps the header height', async ({ page }) => {
	await boot(page, {
		url: 'host.php',
		body: '<div class="hostInfoHeader" style="height:37px"></div>' +
			'<input type="checkbox" id="reindex_1" data-device-id="12" data-query-id="3" data-reindex-method="2">',
	});
	await run(page, block('host.php', "height = $('.hostInfoHeader').height();", "$('input[id^=\"reindex_\"]').change("));
	await page.locator('#reindex_1').check();

	const calls = await page.evaluate(() => window.calls);
	expect(calls).toEqual([['loadUrl', { url: 'host.php?action=query_change&host_id=12&data_query_id=3&reindex_method=2', noState: true, scroll: true }]]);
	expect(await page.evaluate(() => document.querySelector('.hostInfoHeader').style.height)).toBe('37px');
	expect(await leaked(page, ['height'])).toEqual([]);
});

test('ping_database sends the SSL choices as on or empty and keeps them local', async ({ page }) => {
	await boot(page, {
		url: 'pollers.php',
		body: '<input type="checkbox" id="dbssl"><input type="checkbox" id="dbsslverifyservercert">' +
			['dbdefault', 'dbhost', 'dbuser', 'dbpass', 'dbport', 'dbretries', 'dbsslkey', 'dbsslcert', 'dbsslca', 'dbsslcapath'].map(id => `<input id="${id}" value="${id}-value">`).join(''),
	});
	await run(page, block('pollers.php', "dbssl = $('#dbssl').is(':checked') ? 'on' : '';", 'function ping_database(', { values: [[/<\?php print \(int\) \$poller\['id'\]; \?>/, '5']] }));
	await page.evaluate(() => { window.csrfMagicToken = 'token'; ping_database(); });
	await page.locator('#dbssl').check();
	await page.locator('#dbsslverifyservercert').check();
	await page.evaluate(() => ping_database());

	const posts = await page.evaluate(() => window.calls.map(call => [call[1].funcEnd, call[2].id, call[2].dbhost, call[2].dbssl, call[2].dbsslverifyservercert]));
	expect(posts).toEqual([
		['pingDatabaseFinalize', 5, 'dbhost-value', '', ''],
		['pingDatabaseFinalize', 5, 'dbhost-value', 'on', 'on'],
	]);
	expect(await leaked(page, ['dbssl', 'dbsslverifyservercert'])).toEqual([]);
});

test('createNode adds a New Node under the root and starts editing it, keeping sel local', async ({ page }) => {
	await boot(page, { url: 'tree.php', body: '<div id="ctree"></div>' });
	await page.evaluate(() => {
		window.created = [];
		const ref = { create_node: (...args) => { window.created.push(args); return 'j1_9'; }, edit: node => window.created.push(['edit', node]) };
		$.fn.jstree = () => ref;
	});
	await run(page, block('tree.php', "sel = ref.create_node('#',", 'function createNode(', { values: [] }));
	await page.evaluate(() => createNode());

	expect(await page.evaluate(() => window.created)).toEqual([['#', 'New Node', '0'], ['edit', 'j1_9']]);
	expect(await leaked(page, ['sel'])).toEqual([]);
});

test('setupForm shows the settings tabs, spacers and rows that match a search and keeps its loop variable local', async ({ page }) => {
	await boot(page, {
		url: 'settings.php',
		body: '<input id="filter" value="snmp"><div id="settings"><nav style="display:none"></nav>' +
			'<a class="subTab" id="general" style="display:none">General</a><a class="subTab" id="data" style="display:none">Data</a><a class="subTab" id="mail" style="display:none">Mail</a></div>' +
			'<form id="form_settings"><div id="settings_general_1" style="display:none"></div><div id="settings_mail_1" style="display:none"></div>' +
			'<table><tr id="row_a" class="even"></tr><tr id="row_b" class="even"></tr><tr id="row_c"></tr><tr id="row_s"></tr></table></form>' +
			'<div id="saveRowParent" style="display:none">Save</div><div id="form_settings_wrap" style="display:none">Form</div>',
		handler: async (route, url) => {
			if (!url.search.includes('action=search')) {
				return false;
			}
			await route.fulfill({ contentType: 'application/json', body: JSON.stringify({ tabs: ['general', 'data'], spacers: ['s'], rows: ['a', 'b'] }) });
			return true;
		},
		setup: () => { window.currentTab = 'general'; window.prevSearch = ''; },
	});
	await run(page, block('settings.php', 'index of data.tabs) {', 'function setupForm('));
	await page.evaluate(() => setupForm());

	await expect(page.locator('#form_settings_wrap')).toBeVisible();
	expect(await page.evaluate(() => ({
		tabs: $('.subTab').map((i, tab) => tab.id + ':' + $(tab).is(':visible')).get(),
		groups: [$('#settings_general_1').is(':visible'), $('#settings_mail_1').is(':visible')],
		rows: $('tr[id^=row_]').map((i, row) => row.id + ':' + $(row).is(':visible') + ':' + row.className).get(),
	}))).toEqual({
		tabs: ['general:true', 'data:true', 'mail:false'],
		groups: [true, false],
		rows: ['row_a:true:odd', 'row_b:true:even', 'row_c:false:', 'row_s:true:'],
	});
	expect(await leaked(page, ['index', 'stripe'])).toEqual([]);
});

// ---------------------------------------------------------------------------
// Graph list, graph view and tree scripts
// ---------------------------------------------------------------------------

const chooser = '<div id="chk"><input type="hidden" id="graph_list" value="3"><input type="hidden" id="action" value="list"><input type="checkbox" id="chk_5" checked><input type="checkbox" id="chk_6"><input type="hidden" id="style" value="list"></div>' +
	'<ul id="breadcrumbs"></ul><span id="listview" class="selected"></span><span id="preview"></span>';

test('viewGraphs opens the preview with the ticked graphs added to the list and keeps its loop variables local', async ({ page }) => {
	await boot(page, { url: 'graph_view.php?action=list', body: chooser });
	await run(page, block('lib/html_graph.php', "graphList = $('#graph_list').val();", 'function viewGraphs(', { after: 'function viewGraphs(' }));
	await page.evaluate(() => viewGraphs());

	expect(await page.evaluate(() => window.calls)).toEqual([['loadUrl', { url: 'graph_view.php?action=preview&graph_list=3,5&style=list&reset=true' }]]);
	expect(await page.evaluate(() => $('#graph_list').val())).toBe('3,5');
	expect(await page.evaluate(() => [$('#preview').hasClass('selected'), $('#listview').hasClass('selected')])).toEqual([true, false]);
	expect(await leaked(page, ['graphList', 'graphID'])).toEqual([]);
});

test('url_graph lists the graphs ticked and unticked since the page was drawn and keeps graphID local', async ({ page }) => {
	await boot(page, { url: 'graph_view.php?action=list', body: chooser, setup: () => { window.graph_list_array = ['6']; } });
	await run(page, block('lib/html_graph.php', 'function graphChecked(', 'function graphChecked('));
	await run(page, block('lib/html_graph.php', "strAdd += (strAdd.length > 0 ? ',':'') + graphID;", 'function url_graph(', { values: [[/<\?php print \$graph_list_csv; \?>/, '3,6']] }));
	const list = await page.evaluate(() => url_graph('graph_view.php?action=list'));
	const tree = await page.evaluate(() => { $('#action').val('tree'); return url_graph('graph_view.php?action=tree'); });

	// chk_5 is ticked and new; chk_6 is unticked and was in the list.
	expect([list, tree]).toEqual(['graph_view.php?action=list&demon=1&graph_list=3,6&graph_add=5&graph_remove=6', 'graph_view.php?action=tree']);
	expect(await leaked(page, ['graphID'])).toEqual([]);
});

test('initializeGraph reloads each graph through graph_json and replaces its image, keeping wrapper local', async ({ page }) => {
	const requested = [];
	const pixel = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';
	await boot(page, {
		url: 'graph_view.php?action=view',
		body: '<div class="graphWrapper" id="wrapper_9" rra_id="1"><img class="graphimage" id="graph_9" graph_id="9" rra_id="1" graph_height="100" graph_width="300" graph_start="1000" graph_end="2000"></div>' +
			'<input type="hidden" id="business_hours" value="false"><input type="hidden" id="thumbnails" value="true"><input type="hidden" id="graph_start"><input type="hidden" id="graph_end">',
		handler: async (route, url) => {
			if (!url.pathname.endsWith('graph_json.php')) {
				return false;
			}
			requested.push(url.search);
			await route.fulfill({ contentType: 'application/json', body: JSON.stringify({
				local_graph_id: 9, rra_id: 1, type: 'png', image: pixel, graph_start: 1100, graph_end: 2100, graph_left: 5, graph_top: 6,
				graph_width: 300, graph_height: 100, image_width: 340, image_height: 140, value_min: 0, value_max: 10,
			}) });
			return true;
		},
		setup: () => {
			window.suffix = 'preview';
			window.refreshTime = 3600000;
			$.fn.tooltip = function () { return this; };
			$.fn.zoom = function () { window.zoomed = this.attr('id'); return this; };
			window.responsiveResizeGraphs = () => { window.resized = true; };
		},
	});
	await run(page, block('lib/html_graph.php', "wrapper = $('#wrapper_' + data.local_graph_id + '[rra_id=\\'' + data.rra_id + '\\']');", 'function initializeGraph(', { values: [[/<\?php print date\('Z'\); \?>/, '0']] }));
	await page.evaluate(() => initializeGraph());

	await expect.poll(() => page.evaluate(() => window.resized === true)).toBe(true);
	expect(requested).toEqual(['?action=properties-preview&local_graph_id=9&graph_height=100&graph_start=1000&graph_end=2000&rra_id=1&graph_width=300&disable_cache=true&business_hours=false&graph_nolegend=true']);
	expect(await page.evaluate(() => ({ start: $('#graph_start').val(), end: $('#graph_end').val(), zoomed: window.zoomed, src: $('#wrapper_9 img').attr('src').slice(0, 22) })))
		.toEqual({ start: '1100', end: '2100', zoomed: 'graph_9', src: 'data:image/png;base64,' });
	expect(await leaked(page, ['wrapper'])).toEqual([]);
});

async function treePage(page) {
	await boot(page, {
		url: 'graph_view.php?action=tree',
		body: '<div id="jstree"><a>Tree one</a></div>',
		handler: async (route, url) => {
			if (!url.pathname.endsWith('logout.php')) {
				return false;
			}
			await route.fulfill({ contentType: 'text/html', body: '<!DOCTYPE html><title>Logged out</title>' });
			return true;
		},
	});
	await run(page, block('lib/html_tree.php', "html = $('#jstree').html();", 'function checkTreeForLogout('));
}

test('checkTreeForLogout stays on the page while the tree shows its branches, keeping html and found local', async ({ page }) => {
	await treePage(page);
	await page.evaluate(() => checkTreeForLogout());

	expect(page.url()).toBe(`${origin}/graph_view.php?action=tree`);
	expect(await leaked(page, ['html', 'found'])).toEqual([]);
});

test('checkTreeForLogout leaves for the logout page when the tree shows the login prompt', async ({ page }) => {
	await treePage(page);
	await page.evaluate(() => { $('#jstree').append('<a>Login to Cacti</a>'); checkTreeForLogout(); });

	await page.waitForURL(`${origin}/logout.php`);
});

for (const node of [{ id: 'tree_anchor-5', label: 'with the anchor id' }, { id: 'tree_graph_7', label: 'without the anchor id' }]) {
	test(`selecting a tree node ${node.label} loads its branch content and keeps href, origHref and node local`, async ({ page }) => {
		await boot(page, {
			url: 'graph_view.php?action=tree',
			body: `<div id="${node.id}"><a href="graph_view.php?action=tree&node=${node.id}">Branch</a></div><div class="cactiGraphContentArea">graphs</div>`,
			setup: () => {
				window.pageGraphFirstLoad = false;
				window.resizeTreePanel = () => { window.panelResized = (window.panelResized || 0) + 1; };
				window.loadUrl = options => { window.calls.push(['loadUrl', options]); return $.Deferred().resolve('', 'success'); };
			},
		});
		await run(page, block('lib/html_tree.php', 'origHref = href;', ".on('select_node.jstree'", { prefix: '$(document)' }));
		await page.evaluate(id => { $(document).trigger('select_node.jstree', [{ node: { id } }]); }, node.id);

		expect(await page.evaluate(() => window.calls)).toEqual([['loadUrl', { url: `graph_view.php?action=tree_content&node=${node.id}&hyper=true`, noState: false }]]);
		await expect(page.locator('.cactiGraphContentArea')).toBeVisible();
		expect(await page.evaluate(() => window.panelResized)).toBe(1);
		expect(await leaked(page, ['href', 'origHref', 'node'])).toEqual([]);
	});
}

test('the tree navigation grows to the window height and keeps its measurements local', async ({ page }) => {
	await page.setViewportSize({ width: 900, height: 600 });
	await boot(page, {
		url: 'graph_view.php?action=tree',
		body: '<style>body{margin:0}</style><div style="height:50px">top</div><div class="cactiTreeNavigationArea" style="height:100px">tree</div>',
		setup: () => { window.handleUserMenu = () => { window.menuHandled = true; }; },
	});
	await run(page, block('lib/html_tree.php', "navHeight    = $('.cactiTreeNavigationArea').height();", '$(function() {'));
	await page.waitForFunction(() => window.menuHandled === true);

	// The area starts 50px down in a 600px window, so it is stretched to 550px.
	expect(await page.evaluate(() => [window.pageAction, $('.cactiTreeNavigationArea').height()])).toEqual(['tree', 550]);
	expect(await leaked(page, ['navHeight', 'windowHeight', 'navOffset'])).toEqual([]);
});

// ---------------------------------------------------------------------------
// The unsaved changes warning of form_end()
// ---------------------------------------------------------------------------

for (const [width, expected] of [[900, 600], [500, 450]]) {
	test(`warningMessage opens its dialog ${expected}px wide in a ${width}px window and continues to the address, keeping its locals`, async ({ page }) => {
		await page.setViewportSize({ width, height: 700 });
		await boot(page, {
			url: 'host.php?action=edit',
			setup: () => { window.sessionMessageCancel = 'Cancel'; window.sessionMessageContinue = 'Continue'; },
		});
		await run(page, block('lib/html_form.php', 'messageWidth = $(window).width();', 'function warningMessage('));
		await page.evaluate(() => warningMessage('graphs.php', 'noheader', 'top'));

		await expect(page.locator('.ui-dialog-title')).toHaveText('Warning Unsaved Form Data');
		await expect(page.locator('#messageContainer h4')).toHaveText('Unsaved Changes Detected');
		expect(await page.evaluate(() => $('#messageContainer').dialog('option', 'minWidth'))).toBe(expected);
		await page.locator('#messageContinue').click();
		expect(await page.evaluate(() => window.calls)).toEqual([['loadUrl', { url: 'graphs.php', scroll: 'top', force: true }]]);
		expect(await leaked(page, ['title', 'returnStr', 'messageWidth'])).toEqual([]);
	});
}

// ---------------------------------------------------------------------------
// include/layout.js
// ---------------------------------------------------------------------------

const layoutBlock = (inner, opener, options) => block('include/layout.js', inner, opener, options);

test('layout.js declares the graph range variables before any graph is drawn', async ({ page }) => {
	await boot(page);
	await run(page, region('include/layout.js', '// the start and end of the graph range', 'var faIcons = {'));

	// A var declaration is not configurable; an implicit global would be.
	expect(await page.evaluate(() => ['graph_start', 'graph_end'].map(name => {
		const descriptor = Object.getOwnPropertyDescriptor(window, name);
		return [descriptor !== undefined, descriptor && descriptor.configurable, descriptor && descriptor.value];
	}))).toEqual([[true, false, undefined], [true, false, undefined]]);
});

const imageResponse = { local_graph_id: 7, rra_id: 0, type: 'png', image: 'AAAA', graph_start: 1, graph_end: 2, graph_left: 20, graph_top: 10,
	graph_width: 300, graph_height: 80, image_width: 340, image_height: 100, value_min: 0, value_max: 1 };

async function graphPage(page, body, requested) {
	await boot(page, {
		url: 'graph_view.php?action=preview',
		body,
		handler: async (route, url) => {
			if (!url.pathname.endsWith('graph_json.php')) {
				return false;
			}
			requested.push(url.search);
			await route.fulfill({ contentType: 'application/json', body: JSON.stringify(imageResponse) });
			return true;
		},
		setup: () => {
			window.getMainWidth = () => 230;
			window.closeDateFilters = () => {};
			window.timeOffset = 0;
			window.shouldCaptureClick = () => true;
			window.pageName = 'graph_view.php';
			window.Pace = { stop() {} };
			window.lzjs = { compressToBase64: () => 'packed' };
			window.getPresentHTTPErrorOrRedirect = () => {};
			window.responsiveResizeGraphs = () => { window.resized = true; };
			$.ajaxQ = { abortAll() {} };
			$.fn.zoom = function () { return this; };
		},
	});
	await run(page, layoutBlock('function cactiGraphImage(', 'function cactiGraphImage('));
	await run(page, layoutBlock('function getTimestampFromDate(', 'function getTimestampFromDate('));
}

test('redrawGraph requests the graph for the current range and scales the image to the row, keeping ratio local', async ({ page }) => {
	const requested = [];
	await graphPage(page, '<div class="tableRowGraph" style="width:500px"><span class="graphDrillDown" style="display:inline-block;width:20px"></span>' +
		'<div id="wrapper_7" graph_height="100" graph_width="300"></div></div><input id="columns" value="1">', requested);
	await run(page, layoutBlock('function redrawGraph(', 'function redrawGraph('));
	await page.evaluate(() => { window.graph_start = 111; window.graph_end = 222; redrawGraph(7); });

	await expect(page.locator('#graph_7')).toHaveCount(1);
	expect(requested).toEqual(['?rra_id=0&local_graph_id=7&graph_start=111&graph_end=222&graph_height=100&graph_width=300&business_hours=false']);
	// Row 500px, 200px of it is main width, minus the drill down (30px): (170 - 30) / 1 = 140px for a 340px image.
	expect(await page.evaluate(() => ({ width: $('#graph_7').attr('width'), height: $('#graph_7').attr('height'), left: $('#graph_7').attr('canvas_left'), top: $('#graph_7').attr('canvas_top') })))
		.toEqual({ width: '140', height: '41', left: '8', top: '4' });
	expect(await leaked(page, ['ratio'])).toEqual([]);
});

test('initializeGraphs records the date range, links the CSV and loads each graph scaled to its column, keeping ratio local', async ({ page }) => {
	const requested = [];
	await graphPage(page, '<input id="date1" value="2024-03-05 10:30"><input id="date2" value="2024-03-05 11:45"><input id="columns" value="1">' +
		'<a id="graph_7_csv" href="#"><i></i></a><div class="graphWrapper" id="wrapper_7" graph_height="100" graph_width="300"></div>', requested);
	await run(page, layoutBlock('function initializeGraphs(', 'function initializeGraphs('));
	await page.evaluate(() => initializeGraphs());

	await expect(page.locator('#graph_7')).toHaveCount(1);
	const range = await page.evaluate(() => [new Date(2024, 2, 5, 10, 30).getTime() / 1000, new Date(2024, 2, 5, 11, 45).getTime() / 1000]);
	expect(await page.evaluate(() => [graph_start, graph_end])).toEqual(range);
	expect(await page.evaluate(() => $('#graph_7_csv').attr('href'))).toBe(`graph_xport.php?local_graph_id=7&rra_id=0&view_type=tree&graph_start=${range[0]}&graph_end=${range[1]}`);
	expect(requested).toEqual([`?rra_id=0&local_graph_id=7&graph_start=${range[0]}&graph_end=${range[1]}&graph_height=100&graph_width=300&business_hours=false`]);
	// 230 - 30 = 200px main width, minus 30px for the one column, is 170px for a 340px image.
	expect(await page.evaluate(() => ({ width: $('#graph_7').attr('width'), height: $('#graph_7').attr('height'), left: $('#graph_7').attr('canvas_left') })))
		.toEqual({ width: '170', height: '50', left: '10' });
	expect(await leaked(page, ['ratio'])).toEqual([]);
});

const filterMarkup = `<div id="filter" class="cactiTable"><div class="cactiTableButton"></div>
	<div id="filter_child"><table class="filterTable"><tr><td>
		<input type="button" id="export" title="Export rows"><input type="button" id="import" title="Import rows"><input type="button" id="clear" title="Clear">
	</td></tr></table></div></div>`;

for (const state of ['visible', 'hidden']) {
	test(`makeFiltersResponsive adds the export, import, clear and state buttons to a ${state} filter and keeps its locals`, async ({ page }) => {
		await boot(page, {
			body: filterMarkup,
			setup: savedState => {
				window.Storages = { sessionStorage: { isSet: () => true, get: () => savedState, set: (key, value) => { window.saved = value; } } };
				$.fn.tooltip = function () { return this; };
				window.pageHasHidableColumnsAndProfile = () => false;
				window.clearFilterTitle = 'Clear';
				window.showHideFilter = 'Show or hide';
				window.clicked = [];
				for (const id of ['export', 'import', 'clear']) {
					document.querySelector('#' + id).addEventListener('click', () => window.clicked.push(id));
				}
			},
			arg: state,
		});
		await run(page, layoutBlock("child = id + '_child';", 'function makeFiltersResponsive(', { after: 'function makeFiltersResponsive(' }));
		await run(page, layoutBlock('function toggleFilterAndIcon(', 'function toggleFilterAndIcon('));
		await page.evaluate(() => makeFiltersResponsive());

		expect(await page.evaluate(() => ({
			export: $('.cactiFilterExport').attr('title'), import: $('.cactiFilterImport').attr('title'), clear: $('.cactiFilterClear').attr('title'),
			chevron: $('.cactiFilterState i').attr('class'), stateTitle: $('.cactiFilterState').attr('title'), body: $('#filter_child').is(':visible'),
			shortcuts: $('.cactiFilterExport').css('display'),
		}))).toEqual({
			export: 'Export rows', import: 'Import rows', clear: 'Clear',
			chevron: state === 'hidden' ? 'ti ti-chevrons-down' : 'ti ti-chevrons-up', stateTitle: 'Show or hide',
			body: state === 'visible', shortcuts: state === 'hidden' ? 'inline' : 'none',
		});
		await page.evaluate(() => { $('.cactiFilterExport').trigger('click'); $('.cactiFilterImport').trigger('click'); $('.cactiFilterClear').trigger('click'); });
		expect(await page.evaluate(() => window.clicked)).toEqual(['export', 'import', 'clear']);

		// The state button flips the filter and remembers the choice.
		await page.evaluate(() => $('.cactiFilterState').trigger('click'));
		expect(await page.evaluate(() => [$('#filter_child').is(':visible'), window.saved])).toEqual(state === 'visible' ? [false, 'hidden'] : [true, 'visible']);
		expect(await leaked(page, ['filterHeader', 'filterContents', 'child', 'title', 'state', 'anchors'])).toEqual([]);
	});
}

test('makeFiltersResponsive labels and styles the data query debug buttons and keeps anchors local', async ({ page }) => {
	await boot(page, {
		body: '<div id="dqdebug" class="cactiTable"><div class="cactiTableButton"><a class="cactiTableCopy">Copy</a><a class="cactiTableClear">Clear</a></div></div>',
		setup: () => {
			window.Storages = { sessionStorage: { isSet: () => false, get: () => 'visible', set() {} } };
			$.fn.tooltip = function () { return this; };
		},
	});
	await run(page, layoutBlock("anchors = $('div.cactiTableButton').find('a');", 'function makeFiltersResponsive('));
	await page.evaluate(() => makeFiltersResponsive());

	expect(await page.evaluate(() => $('#dqdebug a').map((i, anchor) => [[anchor.title, anchor.className, anchor.textContent]]).get())).toEqual([
		['Copy', 'cactiTableCopy ti ti-copy', ''],
		['Clear', 'cactiTableClear ti ti-trash', ''],
	]);
	expect(await leaked(page, ['anchors'])).toEqual([]);
});

test('top tab clicks load the tab, except logout and the password page, keeping page local', async ({ page }) => {
	await boot(page, {
		body: '<div class="maintabs"><a class="lefttab" id="tab-hosts" href="host.php">Devices</a><a class="lefttab" id="tab-out" href="logout.php">Out</a></div>',
		setup: () => {
			window.shouldCaptureClick = () => true;
			window.pageName = 'index.php';
			window.userMenuNavigationExists = () => false;
			window.handleUserMenu = () => {};
			window.loadTopTab = (href, id, force) => { window.calls.push(['loadTopTab', href, id, force]); };
			window.responsiveUI = () => {};
		},
	});
	await run(page, layoutBlock('function basename(', 'function basename('));
	await run(page, layoutBlock("page = basename($(this).attr('href'));", 'function setupResponsiveMenuAndTabs('));
	await page.evaluate(() => {
		setupResponsiveMenuAndTabs();
		window.prevented = ['tab-hosts', 'tab-out'].map(id => {
			const event = $.Event('click');
			$('#' + id).trigger(event);
			return event.isDefaultPrevented();
		});
	});

	expect(await page.evaluate(() => [window.prevented, window.calls])).toEqual([[true, false], [['loadTopTab', 'host.php', 'tab-hosts', false]]]);
	expect(await leaked(page, ['page'])).toEqual([]);
});

test('dropcolor lists the options with their colours and shows the picked colour, keeping color and results local', async ({ page }) => {
	await boot(page, {
		body: '<select id="color"><option value="0">None</option><option value="1">Red (FF0000)</option><option value="2" selected>Blue (0000FF)</option></select>',
	});
	await run(page, layoutBlock('function dropColorValue(', 'function dropColorValue('));
	await run(page, layoutBlock('$.widget(\'custom.dropcolor\', {', '$.widget(\'custom.dropcolor\', {'));
	await page.evaluate(() => $('#color').dropcolor());

	const background = () => page.evaluate(() => $('#bgc').css('background-color'));
	expect(await background()).toBe('rgb(0, 0, 255)');

	await page.locator('.ui-autocomplete-input').click();
	const items = await page.locator('.ui-menu-item div').allTextContents();
	expect(items).toEqual(['None', 'Red (FF0000)', 'Blue (0000FF)']);
	expect(await page.evaluate(() => $('.ui-menu-item .color-icon').map((i, icon) => $(icon).css('background-color')).get()))
		.toEqual(['rgba(0, 0, 0, 0)', 'rgb(255, 0, 0)', 'rgb(0, 0, 255)']);

	await page.locator('.ui-menu-item', { hasText: 'Red' }).click();
	expect(await background()).toBe('rgb(255, 0, 0)');
	expect(await page.evaluate(() => $('.ui-autocomplete-input').val())).toBe('Red (FF0000)');

	await page.locator('.ui-autocomplete-input').click();
	await page.locator('.ui-menu-item', { hasText: 'None' }).click();
	expect(await page.evaluate(() => $('#bgc')[0].style.backgroundColor)).toBe('');
	expect(await leaked(page, ['color', 'results'])).toEqual([]);
});

test('the Ok button of addReport posts the ticked graphs and keeps graphList and graphID local', async ({ page }) => {
	await boot(page, {
		url: 'graph_view.php?action=list',
		body: chooser + '<select id="report_id"><option value="2" selected>R</option></select><select id="timespan"><option value="7" selected>D</option></select>' +
			'<select id="align"><option value="1" selected>L</option></select><div id="addGraphs">Add to report</div>',
		setup: () => { window.csrfMagicToken = 'token'; },
	});
	await run(page, block('lib/html_graph.php', "graphList = $('#graph_list').val();", 'function addReport(', { after: 'function addReport(' }));
	await page.evaluate(() => addReport());
	await page.locator('.ui-dialog-buttonpane button', { hasText: 'Ok' }).click();

	expect(await page.evaluate(() => window.calls)).toEqual([['postUrl', { url: 'graph_view.php?action=ajax_reports&header=false' },
		{ __csrf_magic: 'token', report_id: '2', timespan: '7', align: '1', graph_list: '3,5' }]]);
	expect(await leaked(page, ['graphList', 'graphID'])).toEqual([]);
});

test('setGraphTabs marks the tab of the graph view in the address and keeps page local', async ({ page }) => {
	await boot(page, {
		url: 'graph_view.php?action=list',
		body: '<a class="lefttab" id="tab-graphs"></a><a id="preview"></a><a id="listview"></a><a id="treeview"></a>',
	});
	await run(page, layoutBlock('function setGraphTabs(', 'function setGraphTabs('));
	await page.evaluate(() => setGraphTabs());

	expect(await page.evaluate(() => ['preview', 'listview', 'treeview'].map(id => $('#' + id).attr('aria-selected')))).toEqual(['false', 'true', 'false']);
	expect(await page.evaluate(() => $('#tab-graphs').hasClass('selected'))).toBe(true);
	expect(await leaked(page, ['page'])).toEqual([]);
});

test('sanitizeAjaxOptions fills in the defaults and the page of a request and keeps options local', async ({ page }) => {
	await boot(page, { url: 'host.php' });
	await run(page, layoutBlock('function basename(', 'function basename('));
	await run(page, layoutBlock('function sanitizeAjaxOptions(', 'function sanitizeAjaxOptions('));
	const options = await page.evaluate(() => sanitizeAjaxOptions({ url: 'host.php?action=edit&id=3&nostate=1', scroll: 40 }));

	expect(options).toMatchObject({ url: 'host.php?action=edit&id=3&nostate=1', pageName: 'host.php', noState: true, scroll: 40, loadType: 'noheader', elementId: 'main', handle: true, force: false });
	expect(await leaked(page, ['options'])).toEqual([]);
});

test('loadUrl fetches a page once its form check allows it and postUrl posts the data, keeping cont local', async ({ page }) => {
	const requests = [];
	await boot(page, {
		url: 'host.php',
		handler: async (route, url) => {
			if (!url.search) {
				return false;
			}
			requests.push([route.request().method(), url.pathname.slice(1) + url.search, route.request().postData()]);
			await route.fulfill({ contentType: 'text/html', body: '<p>done</p>' });
			return true;
		},
		setup: () => {
			window.cactiIsSameOrigin = () => true;
			window.cactiIsPostActionUrl = () => false;
			window.cactiMovePostActionToBody = (url, data) => ({ url, data });
			window.setCactiTabCookie = window.clearAllTimeouts = window.closeDateFilters = () => {};
			window.checkFormStatus = () => true;
			window.handled = [];
			window.handleAjaxResponse = (html, options) => { window.handled.push([html, options.url]); };
			$.toast = () => ({ reset() {} });
			$.ajaxQ = { abortAll() {} };
		},
	});
	await run(page, layoutBlock('function basename(', 'function basename('));
	await run(page, layoutBlock('function sanitizeAjaxOptions(', 'function sanitizeAjaxOptions('));
	await run(page, layoutBlock('function loadUrl(', 'function loadUrl('));
	await run(page, layoutBlock('function postUrl(', 'function postUrl('));
	await page.evaluate(() => { loadUrl({ url: 'host.php?action=edit&id=3' }); postUrl({ url: 'host.php?action=save' }, { id: 3 }); });

	await expect.poll(() => page.evaluate(() => window.handled.length)).toBe(2);
	expect(requests).toEqual([['GET', 'host.php?action=edit&id=3', null], ['POST', 'host.php?action=save', 'id=3']]);
	expect(await page.evaluate(() => window.handled.map(entry => entry[0]))).toEqual(['<p>done</p>', '<p>done</p>']);
	expect(await leaked(page, ['cont'])).toEqual([]);
});
