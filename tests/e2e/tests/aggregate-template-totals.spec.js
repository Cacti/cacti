/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
'use strict';

/*
 * Issue #9261: the Aggregate Template editor called toggleField(), which no
 * script defines, so its startup code stopped with a ReferenceError and the
 * fields that depend on the total never followed the Totaling selection. The
 * total type and prefix show only when a total is selected; the reorder type
 * is not tied to the total.
 */

const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '../../..');
require('./fixture-coverage').collectCoverage(test);

function constants() {
	const source = fs.readFileSync(path.join(root, 'include/global_constants.php'), 'utf8');
	const values = {};

	for (const match of source.matchAll(/define\('(AGGREGATE_[A-Z_]+)',\s*(\d+)\)/g)) {
		values[match[1]] = match[2];
	}

	return values;
}

// A slice of a source file with its line numbers kept, so coverage maps back to the file.
function slice(file, source, start, end) {
	return '\n'.repeat(source.slice(0, start).split('\n').length - 1) + source.slice(start, end) + '\n//# sourceURL=http://cacti-fixture/' + file;
}

// toggleFields() from layout.js, the helper the editor uses.
function layoutSource() {
	const source = fs.readFileSync(path.join(root, 'include/layout.js'), 'utf8');
	const start = source.indexOf('function toggleFields(');
	const end = source.indexOf('function executeFunctionByName(');
	expect(start).toBeGreaterThan(-1);
	expect(end).toBeGreaterThan(start);

	return slice('include/layout.js', source, start, end);
}

// The editor script that aggregate_template_edit() prints, with its PHP values filled in.
function editorSource() {
	const source = fs.readFileSync(path.join(root, 'aggregate_templates.php'), 'utf8');
	const edit = source.indexOf('function aggregate_template_edit(');
	const open = source.indexOf("<script type='text/javascript'>", edit);
	const start = source.indexOf('\n', open) + 1;
	const end = source.indexOf('</script>', start);
	expect(edit).toBeGreaterThan(-1);
	expect(open).toBeGreaterThan(edit);
	expect(end).toBeGreaterThan(start);

	const values = constants();
	const script = slice('aggregate_templates.php', source, start, end)
		.replace(/<\?php print (AGGREGATE_[A-Z_]+); \?>/g, (tag, name) => values[name])
		.replace(/<\?php print json_encode\(__\('([^']*)'\)\); \?>/g, (tag, text) => JSON.stringify(text));
	expect(script).not.toContain('<?php');

	return script;
}

function markup(total) {
	const options = [['1', 'None'], ['2', 'All Items'], ['3', 'Only Totals']]
		.map(([value, label]) => `<option value="${value}"${value === total ? ' selected' : ''}>${label}</option>`).join('');

	return `<!DOCTYPE html><html><body><form id="template_edit"><div id="row_container">
		<div class="formRow" id="row_name"><input id="name" value="Traffic"></div>
		<div class="formRow" id="row_spacer1"></div>
		<div class="formRow" id="row_gprint_prefix"><input id="gprint_prefix"></div>
		<div class="formRow" id="row_gprint_format"><input id="gprint_format"></div>
		<div class="formRow" id="row_graph_type"><select id="graph_type"><option value="4" selected>STACK</option></select></div>
		<div class="formRow" id="row_total"><select id="total" onchange="changeTotals()">${options}</select></div>
		<div class="formRow" id="row_total_type"><select id="total_type" onchange="changeTotalsType()"><option value="1" selected>Similar</option><option value="2">All</option></select></div>
		<div class="formRow" id="row_total_prefix"><input id="total_prefix" value=""></div>
		<div class="formRow" id="row_order_type"><select id="order_type"><option value="1" selected>None</option></select></div>
	</div>
	<select id="graph_template_id"><option value="7" selected>Traffic</option></select>
	<input type="hidden" id="id" value="3"><input type="checkbox" id="agg_total_1" checked>
	<button id="submit" type="submit">Save</button></form></body></html>`;
}

async function openEditor(page, total) {
	await page.route('http://cacti-fixture/**', route => route.fulfill({ contentType: 'text/html', body: markup(total) }));
	await page.goto('http://cacti-fixture/aggregate_templates.php?action=edit&id=3');
	await page.addScriptTag({ path: path.join(root, 'include/js/jquery.js') });
	await page.evaluate(() => {
		window.errors = [];
		window.addEventListener('error', event => window.errors.push(event.message));
		// jQuery UI is not loaded; the editor asks for widget instances only.
		$.fn.selectmenu = function () { return undefined; };
		$.fn.button = function () { return undefined; };
	});
	await page.addScriptTag({ content: layoutSource() });
	await page.addScriptTag({ content: editorSource() });
	// The editor's startup code runs from jQuery's ready queue; it ends by disabling the template select.
	await page.waitForFunction(() => window.errors.length > 0 || $('#graph_template_id').prop('disabled') === true);
}

async function rows(page) {
	return page.evaluate(() => ({
		errors: window.errors,
		total_type: $('#row_total_type').is(':visible'),
		total_prefix: $('#row_total_prefix').is(':visible'),
		order_type: $('#row_order_type').is(':visible'),
	}));
}

test('the editor starts with no total and hides the total type and prefix', async ({ page }) => {
	await openEditor(page, '1');

	expect(await rows(page)).toEqual({ errors: [], total_type: false, total_prefix: false, order_type: true });
});

test('the editor starts with a total and shows the total type and prefix', async ({ page }) => {
	await openEditor(page, '2');

	expect(await rows(page)).toEqual({ errors: [], total_type: true, total_prefix: true, order_type: true });
});

test('the total type and prefix follow the Totaling selection', async ({ page }) => {
	await openEditor(page, '1');

	await page.locator('#total').selectOption('3');
	expect(await rows(page)).toEqual({ errors: [], total_type: true, total_prefix: true, order_type: true });

	await page.locator('#total').selectOption('1');
	expect(await rows(page)).toEqual({ errors: [], total_type: false, total_prefix: false, order_type: true });
});
