/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
'use strict';

/*
 * The page loader in include/layout.js keeps page loads and posts on this
 * origin, returns to the Cacti index instead of an outside referrer, and shows
 * HTTP error and password check responses as text. The production functions
 * run in Chromium with the vendored jQuery and jQuery UI.
 */

const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '../../..');
require('./fixture-coverage').collectCoverage(test);

const origin = 'https://cacti.test';
const layout = fs.readFileSync(path.join(root, 'include/layout.js'), 'utf8');
const asset = name => path.join(root, 'include/js', name);

// Returns one function from layout.js, padded so it keeps its line numbers and
// named so changed-line coverage maps back to include/layout.js.
function slice(name) {
	const start = layout.indexOf(`function ${name}(`);
	expect(start, name).toBeGreaterThan(-1);
	let depth = 0;
	for (let offset = layout.indexOf('{', start); offset < layout.length; offset++) {
		if (layout[offset] === '{') depth++;
		if (layout[offset] === '}' && --depth === 0) {
			return '\n'.repeat(layout.slice(0, start).split('\n').length - 1) + layout.slice(start, offset + 1) +
				`\n//# sourceURL=${origin}/cacti/include/layout.js`;
		}
	}
	throw new Error(`Unable to extract ${name}()`);
}

const names = ['basename', 'cactiIsSameOrigin', 'cactiHtmlToText', 'sanitizeAjaxOptions', 'getPresentHTTPError',
	'getPresentHTTPErrorOrRedirect', 'cactiReturnTo', 'loadUrl', 'postUrl', 'handleAjaxResponse', 'findElement',
	'checkPasswordFinalize', 'cactiParseUrl', 'cactiSameOriginPath', 'cactiIsViewAction', 'cactiMovePostActionToBody',
	'cactiHistoryQuery', 'cactiLoadRefusedGet', 'ajaxAnchors'];

async function boot(page, referer) {
	const foreign = [];
	await page.context().route('https://elsewhere.test/**', route => {
		foreign.push(route.request().url());
		return route.fulfill({
			status: 500,
			headers: { 'Access-Control-Allow-Origin': '*' },
			contentType: 'text/html',
			body: '<img id="injected" src="x" onerror="window.injected = true">foreign body',
		});
	});
	await page.context().route(origin + '/**', route => {
		if (route.request().url().includes('broken.php')) {
			return route.fulfill({ status: 500, contentType: 'text/html',
				body: '<p><img id="injected" src="x" onerror="window.injected = true">server reason<script>var leaked = 1;</script></p>' });
		}
		return route.fulfill({ contentType: 'text/html', body: '<!DOCTYPE html><title>Cacti</title><div id="main"></div>' });
	});

	await page.goto(origin + '/cacti/package_repos.php', referer ? { referer } : undefined);
	await page.addScriptTag({ path: asset('jquery.js') });
	await page.addScriptTag({ path: asset('jquery-ui.js') });
	await page.addScriptTag({ content: `
		var urlPath = '/cacti/', csrfMagicToken = 'token', cont, statePushed;
		var errorReasonUnexpected = 'Unexpected', errorOnPage = 'Sorry, we could not process your last action.';
		var errorNumberPrefix = 'Error:', errorReasonPrefix = 'Reason:', errorReasonTitle = 'Error';
		var passwordValid = 'Password Validates';
		function checkPasswordConfirm() {}
		function setCactiTabCookie() {}
		function clearAllTimeouts() {}
		function checkFormStatus() { return true; }
		function closeDateFilters() {}
		function cactiIsPostActionUrl() { return false; }
		function checkForLogout() {}
		function pushState() {}
		function handleConsole() {}
		function applySkin() {}
		var Pace = {stop() {}};
		$.toast = function () { return {reset() {}}; };
		$.ajaxQ = {abortAll() {}};
		$.fn.rebind = function (events, selector) {
			this.off(events, typeof selector === 'string' ? selector : undefined);
			return this.on.apply(this, arguments);
		};
	` });
	for (const name of names) {
		await page.addScriptTag({ content: slice(name) });
	}
	return foreign;
}

test('Cancel returns to the Cacti index instead of a referrer from another site', async ({ page }) => {
	const foreign = await boot(page, 'https://elsewhere.test/landing');
	expect(await page.evaluate(() => document.referrer)).toBe('https://elsewhere.test/landing');

	const fallback = page.waitForRequest(origin + '/cacti/index.php');
	await page.evaluate(() => cactiReturnTo());
	await fallback;

	expect(foreign).toEqual([]);
	expect(await page.locator('#injected').count()).toBe(0);
	expect(await page.evaluate(() => window.injected)).toBeUndefined();
});

test('plugin Cancel buttons work, once, also when they are added after the page loads', async ({ page }) => {
	const foreign = await boot(page, 'https://elsewhere.test/landing');
	const requests = [];
	page.on('request', request => requests.push(request.url()));
	await page.evaluate(() => {
		ajaxAnchors();
		ajaxAnchors();
		$('#main').html(`<button type="button" id="plain" class="cactiReturnTo">Cancel</button>
			<input type="button" id="target" class="cactiReturnTo" data-url="maint.php" value="Cancel">`);
	});

	// The answer to the first click replaces the content of #main.
	const target = page.waitForResponse(origin + '/cacti/maint.php');
	const buttons = await page.evaluate(() => $('#main').html());
	await page.click('#target');
	await target;
	await page.evaluate(html => $('#main').html(html), buttons);

	// Without data-url the button returns to the page that shows it, not to the referrer.
	const current = page.waitForResponse(origin + '/cacti/package_repos.php');
	await page.click('#plain');
	await current;
	expect(requests).toEqual([origin + '/cacti/maint.php', origin + '/cacti/package_repos.php']);
	expect(foreign).toEqual([]);
});

test('loadUrl and postUrl send nothing to another origin', async ({ page }) => {
	const foreign = await boot(page);
	const warnings = [];
	page.on('console', message => message.type() === 'warning' && warnings.push(message.text()));

	expect(await page.evaluate(() => loadUrl({ url: 'https://elsewhere.test/page' }))).toBe(false);
	// A URL that does not parse is refused the same way.
	expect(await page.evaluate(() => loadUrl({ url: 'http://[' }))).toBe(false);
	const rejected = await page.evaluate(() => new Promise(done =>
		postUrl({ url: 'https://elsewhere.test/x.php' }, { __csrf_magic: 'token' }).fail(() => done('rejected'))));
	expect(rejected).toBe('rejected');

	// A same-origin load still goes out; any refused request would have been
	// routed before it.
	const local = page.waitForRequest(origin + '/cacti/graph_view.php');
	await page.evaluate(() => { loadUrl({ url: 'graph_view.php' }); });
	await local;
	expect(foreign).toEqual([]);
	expect(warnings).toEqual([
		'loadUrl: refusing a URL on another origin',
		'loadUrl: refusing a URL on another origin',
		'postUrl: refusing a URL on another origin',
	]);
});

test('an HTTP error response is shown as text, not markup', async ({ page }) => {
	await boot(page);

	await page.evaluate(() => { loadUrl({ url: 'broken.php' }); });
	const dialog = page.locator('#httperror');
	await expect(dialog).toBeVisible();
	await expect(dialog).toContainText('server reason');
	await expect(dialog).toContainText('500');
	await expect(dialog).not.toContainText('leaked');
	expect(await page.locator('#injected').count()).toBe(0);
	expect(await page.evaluate(() => window.injected)).toBeUndefined();
});

test('the password check result is shown as a tooltip title, not markup', async ({ page }) => {
	await boot(page);
	await page.evaluate(() => {
		document.body.innerHTML = '<input id="password"><div id="pass"></div>';
	});

	await page.evaluate(() => checkPasswordFinalize({}, '"><img id="injected" src="x" onerror="window.injected = true">Too short'));
	await expect(page.locator('#pass')).toHaveAttribute('title', '">Too short');
	await expect(page.locator('#pass')).toHaveClass('fa fa-times badpassword');
	expect(await page.locator('#injected').count()).toBe(0);

	await page.evaluate(() => checkPasswordFinalize({}, 'ok'));
	await expect(page.locator('#pass')).toHaveAttribute('title', 'Password Validates');
	await expect(page.locator('#pass')).toHaveClass('fa fa-check goodpassword');
});
