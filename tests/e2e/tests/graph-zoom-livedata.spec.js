/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
'use strict';

/*
 * The zoom live data panel lists each graph item with its legend and colour.
 * Legends are graph item text and must show as entered.
 */

const { test, expect } = require('@playwright/test');
const path = require('node:path');
const root = path.resolve(__dirname, '../../..');
require('./fixture-coverage').collectCoverage(test);

const pixel = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';
const legends = [
	{ legend: 'Inbound <b>bits</b> & "peaks"', color: '#00CF00' },
	{ legend: 'Outbound', color: '#002A97FF' },
	{ legend: 'Errors', color: '#FF0000' },
];

async function hoverGraph(page) {
	await page.route('http://cacti-fixture/**', route => route.fulfill({ contentType: 'text/html', body: '<!DOCTYPE html><html><body></body></html>' }));
	await page.goto('http://cacti-fixture/graph_view.php');
	const errors = [];
	page.on('pageerror', error => errors.push(error.message));
	await page.addStyleTag({ path: path.join(root, 'include/themes/modern/jquery.zoom.css') });
	for (const asset of ['jquery.js', 'jquery-ui.js', 'js.storage.js', 'lzjs.js', 'jquery.zoom.js']) {
		await page.addScriptTag({ path: path.join(root, 'include/js', asset) });
	}
	await page.evaluate(({ legends, pixel }) => {
		// The page header defines these labels; the panel itself does not read them.
		for (const name of ['outOfRangeTitle', 'outOfRangeMessage', 'i18n_3rd_button', 'i18n_advanced', 'i18n_auto',
			'i18n_begin', 'i18n_center', 'i18n_close', 'i18n_copy_graph', 'i18n_copy_graph_link', 'i18n_disabled', 'i18n_end',
			'i18n_graph', 'i18n_mode', 'i18n_newTab', 'i18n_off', 'i18n_on', 'i18n_quick', 'i18n_save_graph', 'i18n_settings',
			'i18n_timestamps', 'i18n_zoom_16', 'i18n_zoom_2', 'i18n_zoom_32', 'i18n_zoom_4', 'i18n_zoom_8', 'i18n_zoom_in',
			'i18n_zoom_out', 'i18n_zoom_out_factor', 'i18n_zoom_out_positioning']) {
			window['zoom_' + name] = name;
		}
		const raw = { meta: { legend: Object.assign({}, legends), step: 300, start: 1000, end: 4000 }, data: [[1000, 1, 2, 3]] };
		const graph = $('<img>', {
			id: 'graph_42', src: 'data:image/png;base64,' + pixel,
			image_width: 500, image_height: 200, graph_top: 20, graph_left: 60, graph_width: 400, graph_height: 150,
			graph_start: 1000, graph_end: 4000, 'data-raw': lzjs.compressToBase64(JSON.stringify(raw)),
		}).css({ width: '500px', height: '200px', display: 'block' });
		$('<div>').css({ width: '500px', height: '200px' }).append(graph).appendTo('body');
		graph.zoom({});
	}, { legends, pixel });
	// The zoom plugin builds its overlay, live data panel included, on the first mouseenter, which jQuery derives from mouseover.
	await page.locator('#graph_42').dispatchEvent('mouseover');
	await expect(page.locator('#zoom-livedata-content .zoom-livedata-item')).toHaveCount(legends.length);
	expect(errors).toEqual([]);
}

test('live data legends are shown as text', async ({ page }) => {
	await hoverGraph(page);
	const titles = page.locator('#zoom-livedata-content .zoom-livedata-title');
	await expect(titles).toHaveText(legends.map(item => item.legend));
	await expect(page.locator('#zoom-livedata-content b')).toHaveCount(0);
	await expect(page.locator('#zoom-livedata-item-0 > div')).toHaveCount(4);
	await expect(page.locator('#zoom-livedata-item-0-value')).toHaveClass('zoom-livedata-value');
	await expect(page.locator('#zoom-livedata-item-0-unit')).toHaveClass('zoom-livedata-unit');
});

test('live data rows show the graph item colours', async ({ page }) => {
	await hoverGraph(page);
	const color = key => page.locator(`#zoom-livedata-item-${key}-color`).evaluate(node => node.style.backgroundColor);
	expect(await color(0)).toBe('rgb(0, 207, 0)');
	// An opaque '#RRGGBBAA' colour may be reported with or without its alpha.
	expect(await color(1)).toMatch(/^rgba?\(0, 42, 151(, 1)?\)$/);
	expect(await color(2)).toBe('rgb(255, 0, 0)');
});

test('live data values fill the rows built for each legend', async ({ page }) => {
	await hoverGraph(page);
	// The crosshair follows the pointer and sits on top of the zoom box, so send
	// the box the move events the pointer would.
	await page.evaluate(() => {
		const box = $('#zoom-box');
		const offset = box.offset();
		for (const step of [5, 6]) {
			box.trigger($.Event('mousemove', { pageX: offset.left + step, pageY: offset.top + 50 }));
		}
	});
	await expect(page.locator('#zoom-livedata')).toBeVisible();
	await expect(page.locator('#zoom-livedata-content .zoom-livedata-value')).toHaveText([/\S/, /\S/, /\S/]);
});
