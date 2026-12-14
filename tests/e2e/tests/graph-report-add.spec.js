/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
'use strict';

// The graph list view adds the selected graphs to a report with a CSRF
// protected POST (#9017) rather than a GET that a link could forge.
const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '../../..');
require('./fixture-coverage').collectCoverage(test);

const markup = `<!DOCTYPE html><html><body>
<input type="hidden" id="graph_list" value="3">
<input type="checkbox" id="chk_5" checked><input type="checkbox" id="chk_6">
<select id="report_id"><option value="2" selected>Report</option></select>
<select id="timespan"><option value="7" selected>Last Day</option></select>
<select id="align"><option value="1" selected>Left</option></select>
<div id="addGraphs" style="display:none">Add to report</div>
</body></html>`;

// The checked-in addReport(), keeping its line numbers so coverage maps to lib/html_graph.php.
function addReportSource() {
	const php = fs.readFileSync(path.join(root, 'lib/html_graph.php'), 'utf8');
	const start = php.indexOf('\t\tfunction addReport() {');
	const end = php.indexOf('\t\t$(function() {', start);
	expect(start).toBeGreaterThan(-1);
	expect(end).toBeGreaterThan(start);
	const source = php.slice(start, end).replace(/<\?php print json_encode\(__\('([^']*)'\)\); \?>/g, (match, text) => JSON.stringify(text));
	expect(source).not.toContain('<?php');
	return '\n'.repeat(php.slice(0, start).split('\n').length - 1) + source + '\n//# sourceURL=http://cacti-fixture/lib/html_graph.php';
}

async function setup(page) {
	await page.route('http://cacti-fixture/**', route => route.fulfill({ contentType: 'text/html', body: markup }));
	await page.goto('http://cacti-fixture/graph_view.php?action=list');
	await page.addScriptTag({ path: path.join(root, 'include/js/jquery.js') });
	await page.addScriptTag({ path: path.join(root, 'include/js/jquery-ui.js') });
	await page.addScriptTag({ content: addReportSource() });
	await page.evaluate(() => {
		window.csrfMagicToken = 'fixture-token';
		window.posted = [];
		window.loaded = [];
		window.postUrl = (options, data) => window.posted.push([options, data]);
		window.loadUrl = options => window.loaded.push(options);
		addReport();
	});
	await expect(page.locator('.ui-dialog')).toBeVisible();
}

test('adding graphs to a report posts the selection with the CSRF token', async ({ page }) => {
	await setup(page);
	await page.locator('.ui-dialog-buttonpane button', { hasText: 'Ok' }).click();
	await expect(page.locator('.ui-dialog')).toBeHidden();
	expect(await page.evaluate(() => window.posted)).toEqual([[
		{ url: 'graph_view.php?action=ajax_reports&header=false' },
		{ __csrf_magic: 'fixture-token', report_id: '2', timespan: '7', align: '1', graph_list: '3,5' },
	]]);
	expect(await page.evaluate(() => window.loaded)).toEqual([]);
});

test('cancelling the report dialog sends nothing', async ({ page }) => {
	await setup(page);
	await page.locator('.ui-dialog-buttonpane button', { hasText: 'Cancel' }).click();
	await expect(page.locator('.ui-dialog')).toBeHidden();
	expect(await page.evaluate(() => [window.posted, window.loaded])).toEqual([[], []]);
});
