/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
'use strict';

// include/js/audit.js on the Audit Log page: the filter, the purge, Syslog
// test and retry actions, the export, and the event details that open on
// hover, on keyboard focus, and on Enter or Space.  The script runs on its
// original line numbers so Chromium coverage maps onto the checked-in file.
const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '../../..');
require('./fixture-coverage').collectCoverage(test);

const markup = `<form id="form_audit" data-details-title="Event Details">
<input id="filter" value="host & tree"><input type="hidden" id="page" value="2">
<select id="rows"><option value="30">30</option><option value="50">50</option></select>
<select id="event_page"><option value="-1">All</option><option value="host.php">host.php</option></select>
<select id="user_id"><option value="-1">All</option><option value="3">operator</option></select>
<input type="submit" id="go" value="Go"><input type="button" id="clear" value="Clear">
<input type="button" id="export" value="Export">
<input type="button" id="purge" value="Purge" data-confirm="Purge the Audit Log?">
<input type="button" id="syslog_test" value="Test">
<input type="button" id="syslog_retry" value="Retry" data-confirm="Retry all dead-letter Syslog events?">
</form>
<p><span id="event5" tabindex="0">host.php</span></p>
<p><span id="event6" tabindex="0">add_device.php</span></p>
<p><input id="elsewhere"></p>`;

async function open(page, details = {}) {
	await page.route('http://cacti-fixture/audit.php?action=getdata**', async route => {
		const id = new URL(route.request().url()).searchParams.get('id');
		const delay = details.delay ?? 0;

		if (delay) {
			await new Promise(resolve => setTimeout(resolve, delay));
		}

		await route.fulfill({ contentType: 'text/html', body: `<table class="${id === '6' ? 'narrow' : 'wide'}"><tr><td><a href="#" id="link${id}">Event ${id}</a></td></tr></table>` });
	});
	// A download leaves the page where it is, as No Content does
	await page.route('http://cacti-fixture/audit.php?action=export**', route => route.fulfill({ status: 204 }));
	await page.route('http://cacti-fixture/audit.php', route => route.fulfill({ contentType: 'text/html', body: `<!DOCTYPE html><html><body>${markup}</body></html>` }));
	await page.goto('http://cacti-fixture/audit.php');
	await page.addScriptTag({ path: path.join(root, 'include/js/jquery.js') });
	await page.addScriptTag({ path: path.join(root, 'include/js/jquery-ui.js') });
	await page.evaluate(() => {
		window.loaded = [];
		window.loadPageNoHeader = url => window.loaded.push(['get', url]);
		window.loadPageUsingPost = (url, data) => window.loaded.push(['post', url, data.__csrf_magic]);
		window.csrfMagicToken = 'fixture-token';
	});
	await page.addScriptTag({ content: fs.readFileSync(path.join(root, 'include/js/audit.js'), 'utf8') + '\n//# sourceURL=http://cacti-fixture/include/js/audit.js' });
}

const loaded = page => page.evaluate(() => window.loaded);

// An empty corner the details never cover
const away = page => page.mouse.move(5, 700);
const dialog = page => page.locator('.ui-dialog:has(#audit)');

test('the filter applies on change and on submit, and clears', async ({ page }) => {
	await open(page);
	const filter = 'audit.php?filter=host%20%26%20tree&rows=50&page=2&event_page=-1&user_id=-1&header=false';

	await page.selectOption('#rows', '50');
	await page.locator('#clear').click();
	await page.locator('#go').click();

	expect(await loaded(page)).toEqual([['get', filter], ['get', 'audit.php?clear=1&header=false'], ['get', filter]]);
	expect(page.url()).toBe('http://cacti-fixture/audit.php');
});

test('the purge and retry ask first, and the state changes are posted with the CSRF token', async ({ page }) => {
	await open(page);
	const answers = [false, true, false, true];
	page.on('dialog', prompt => (answers.shift() ? prompt.accept() : prompt.dismiss()));

	await page.locator('#purge').click();
	await page.locator('#purge').click();
	await page.locator('#syslog_retry').click();
	await page.locator('#syslog_retry').click();
	await page.locator('#syslog_test').click();

	expect(await loaded(page)).toEqual([
		['post', 'audit.php?action=purge&header=false', 'fixture-token'],
		['post', 'audit.php?action=syslog_retry&header=false', 'fixture-token'],
		['post', 'audit.php?action=syslog_test&header=false', 'fixture-token'],
	]);
});

test('the export downloads the filtered events', async ({ page }) => {
	await open(page);
	await page.selectOption('#event_page', 'host.php');
	await page.selectOption('#user_id', '3');

	const [request] = await Promise.all([page.waitForRequest('**/audit.php?action=export**'), page.locator('#export').click()]);

	expect(request.url()).toBe('http://cacti-fixture/audit.php?action=export&filter=host%20%26%20tree&event_page=host.php&user_id=3');
});

test('the details open on hover, stay open while hovered, and close after the pointer leaves', async ({ page }) => {
	await open(page);

	await page.locator('#event5').hover();
	await expect(dialog(page)).toBeVisible();
	await expect(dialog(page)).toContainText('Event 5');
	expect(await page.evaluate(() => $('#audit').dialog('option', 'minWidth'))).toBe(700);

	// Moving onto the details keeps them open
	await dialog(page).hover();
	await page.waitForTimeout(600);
	await expect(dialog(page)).toBeVisible();

	await away(page);
	await expect(dialog(page)).toHaveCount(0);

	// A narrow event gets a narrow dialog
	await page.locator('#event6').hover();
	await expect(dialog(page)).toContainText('Event 6');
	expect(await page.evaluate(() => $('#audit').dialog('option', 'minWidth'))).toBe(400);
});

test('details that arrive after the pointer left are not shown', async ({ page }) => {
	await open(page, { delay: 800 });

	await page.locator('#event5').hover();
	await page.waitForTimeout(500);
	await away(page);
	await page.waitForTimeout(800);

	await expect(dialog(page)).toHaveCount(0);
});

test('the details open from the keyboard, keep the focus inside, and close on Escape', async ({ page }) => {
	await open(page);

	// Focus opens the details
	await page.locator('#event5').focus();
	await expect(dialog(page)).toBeVisible();

	// Moving the focus into the details keeps them open
	await page.locator('#link5').focus();
	await page.waitForTimeout(600);
	await expect(dialog(page)).toBeVisible();

	// Leaving the details while a control inside has the focus keeps them open
	await dialog(page).hover();
	await away(page);
	await page.waitForTimeout(600);
	await expect(dialog(page)).toBeVisible();

	// Closing them hands the focus back without opening them again
	// jQuery UI hides a closed dialog; the next details replace it
	await page.locator('.ui-dialog-titlebar-close').click();
	await expect(dialog(page)).toBeHidden();
	await page.locator('#event5').focus();

	// Enter and Space open the details at once, Escape closes them
	await page.locator('#event6').press('Enter');
	await expect(dialog(page)).toContainText('Event 6');
	await page.locator('#event6').press('Escape');
	await expect(dialog(page)).toHaveCount(0);
	await page.locator('#event6').press(' ');
	await expect(dialog(page)).toContainText('Event 6');
	await page.locator('#event6').press('Tab');
	await page.locator('#event6').press('a');

	// Leaving the event for somewhere else closes the details
	await page.locator('#elsewhere').focus();
	await expect(dialog(page)).toHaveCount(0);
});
