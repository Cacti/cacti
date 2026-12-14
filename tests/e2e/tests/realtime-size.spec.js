/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
'use strict';

/*
 * Issue #7344: realtime requests carry the selected size, an inline view
 * without a size control lets the server use the saved preference, and the
 * refreshed image is shown at its rendered size instead of being stretched
 * back to the dimensions the page first drew it with.
 */

const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '../../..');
require('./fixture-coverage').collectCoverage(test);

const pixel = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

function markup(withSize) {
	return `<!DOCTYPE html><html><body>
		<select id="graph_start"><option value="60" selected>60</option></select>
		<select id="ds_step"><option value="600" selected>600</option></select>
		${withSize ? '<select id="size"><option value="50">50%</option><option value="70" selected>70%</option></select>' : ''}
		<input type="checkbox" id="thumbnails">
		<input id="local_graph_id" value="42">
		<div id="rtfilter"></div><div id="image"></div>
		<div id="wrapper_42"><img id="graph_42" class="graphimage" width="500" height="200" style="width:500px;height:200px" src="data:image/png;base64,${pixel}"></div>
	</body></html>`;
}

async function setup(page, withSize) {
	const requests = [];
	await page.route('http://cacti-fixture/**', async route => {
		const url = new URL(route.request().url());
		if (url.pathname.endsWith('/graph_realtime.php')) {
			requests.push(url);
			await route.fulfill({ contentType: 'application/json', body: JSON.stringify({
				local_graph_id: '42', data: pixel, image_format: 'png', ds_step: 600, graph_start: -60, size: 70, thumbnails: 'false',
			}) });
		} else {
			await route.fulfill({ contentType: 'text/html', body: markup(withSize) });
		}
	});
	await page.goto('http://cacti-fixture/graph_view.php');
	await page.addScriptTag({ path: path.join(root, 'include/js/jquery.js') });
	const source = fs.readFileSync(path.join(root, 'include/realtime.js'), 'utf8');
	await page.addScriptTag({ content: source + '\n//# sourceURL=http://cacti-fixture/include/realtime.js' });
	await page.evaluate(() => {
		window.urlPath = 'http://cacti-fixture/';
		window.myRefresh = null;
		window.refreshMSeconds = 0;
		window.Pace = { stop: () => {}, ignore: callback => callback() };
		window.getPresentHTTPError = () => {};
		realtimeArray[42] = true;
	});
	return requests;
}

async function refreshedImage(page) {
	await expect(page.locator('#graph_42')).toHaveAttribute('src', /iVBORw0KGgo/);
	await expect.poll(() => page.locator('#graph_42').evaluate(image => image.hasAttribute('width'))).toBe(false);
	return page.locator('#graph_42').evaluate(image => ({
		width: image.getAttribute('width'), height: image.getAttribute('height'),
		styleWidth: image.style.width, styleHeight: image.style.height,
	}));
}

test('an inline refresh sends the selected size and shows the image at its rendered size', async ({ page }) => {
	const requests = await setup(page, true);
	await page.evaluate(() => realtimeGrapher());
	await expect.poll(() => requests.length).toBe(1);
	expect(requests[0].searchParams.get('action')).toBe('countdown');
	expect(requests[0].searchParams.get('size')).toBe('70');
	expect(await refreshedImage(page)).toEqual({ width: null, height: null, styleWidth: '', styleHeight: '' });
});

test('an inline refresh without a size control leaves the size to the saved preference', async ({ page }) => {
	const requests = await setup(page, false);
	await page.locator('#thumbnails').check();
	await page.evaluate(() => realtimeGrapher());
	await expect.poll(() => requests.length).toBe(1);
	expect(requests[0].searchParams.has('size')).toBe(false);
	expect(requests[0].searchParams.get('graph_nolegend')).toBe('true');
	// thumbnails no longer force the old dimensions back onto the new image
	expect(await refreshedImage(page)).toEqual({ width: null, height: null, styleWidth: '', styleHeight: '' });
});

test('the realtime window sends the selected size, or the 50% default without a control', async ({ page }) => {
	let requests = await setup(page, true);
	await page.evaluate(() => imageOptionsChanged('countdown'));
	await expect.poll(() => requests.length).toBe(1);
	expect(requests[0].searchParams.get('size')).toBe('70');

	await page.unroute('http://cacti-fixture/**');
	requests = await setup(page, false);
	await page.evaluate(() => imageOptionsChanged('interval'));
	await expect.poll(() => requests.length).toBe(1);
	expect(requests[0].searchParams.get('size')).toBe('50');
});