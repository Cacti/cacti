/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
'use strict';

/*
 * The page loader in include/layout.js keeps page loads and posts on this
 * origin, returns to the Cacti index instead of an outside referrer, and shows
 * HTTP error and password check responses as text. The production functions
 * run in Chromium with the vendored jQuery and jQuery UI.
 */

const { test, expect } = require('../fixtures/layout');

const origin = 'https://cacti.test';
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
	// The real include/layout.js; the services below are outside this change
	// and are replaced after it loads.
	await page.load({ globals: {
		urlPath: '/cacti/', csrfMagicToken: 'token',
		errorReasonUnexpected: 'Unexpected', errorOnPage: 'Sorry, we could not process your last action.',
		errorNumberPrefix: 'Error:', errorReasonPrefix: 'Reason:', errorReasonTitle: 'Error',
		passwordValid: 'Password Validates',
	} });
	await page.addScriptTag({ content: `
		var Pace = {stop() {}, bar: {render() {}}};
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
		$.toast = function () { return {reset() {}}; };
		$.ajaxQ = {abortAll() {}};
	` });
	return foreign;
}

test('Cancel returns to the Cacti index instead of a referrer from another site', async ({ cactiPage: page }) => {
	const foreign = await boot(page, 'https://elsewhere.test/landing');
	expect(await page.evaluate(() => document.referrer)).toBe('https://elsewhere.test/landing');

	const fallback = page.waitForRequest(origin + '/cacti/index.php');
	await page.evaluate(() => cactiReturnTo());
	await fallback;

	expect(foreign).toEqual([]);
	expect(await page.locator('#injected').count()).toBe(0);
	expect(await page.evaluate(() => window.injected)).toBeUndefined();
});

test('plugin Cancel buttons work, once, also when they are added after the page loads', async ({ cactiPage: page }) => {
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

test('loadUrl and postUrl send nothing to another origin', async ({ cactiPage: page }) => {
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

test('an HTTP error response is shown as text, not markup', async ({ cactiPage: page }) => {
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

test('the password check result is shown as a tooltip title, not markup', async ({ cactiPage: page }) => {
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
