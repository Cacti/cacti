/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
import { test, expect, Page } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

// Runs the page-loader functions from include/layout.js in a real browser,
// against fixture origins, with the vendored jQuery and jQuery UI.
const layout = readFileSync(resolve(__dirname, '../../../include/layout.js'), 'utf8');
const asset = (name: string) => readFileSync(resolve(__dirname, '../../../include/js', name), 'utf8');

function extract(name: string): string {
	const start = layout.indexOf(`function ${name}(`);
	expect(start, name).toBeGreaterThan(-1);
	let depth = 0;
	for (let offset = layout.indexOf('{', start); offset < layout.length; offset++) {
		if (layout[offset] === '{') depth++;
		if (layout[offset] === '}' && --depth === 0) return layout.slice(start, offset + 1);
	}
	throw new Error(`Unable to extract ${name}()`);
}

const names = ['basename', 'cactiIsSameOrigin', 'cactiHtmlToText', 'sanitizeAjaxOptions', 'getPresentHTTPError',
	'getPresentHTTPErrorOrRedirect', 'cactiReturnTo', 'loadUrl', 'postUrl', 'handleAjaxResponse', 'findElement',
	'checkPasswordFinalize'];

async function boot(page: Page, referer?: string) {
	const foreign: string[] = [];
	await page.context().route('https://elsewhere.test/**', route => {
		foreign.push(route.request().url());
		return route.fulfill({
			status: 500,
			headers: {'Access-Control-Allow-Origin': '*'},
			contentType: 'text/html',
			body: '<img id="injected" src="x" onerror="window.injected = true">foreign body',
		});
	});
	await page.context().route('https://cacti.test/**', route => {
		const url = route.request().url();
		if (url.includes('broken.php')) {
			return route.fulfill({status: 500, contentType: 'text/html',
				body: '<p><img id="injected" src="x" onerror="window.injected = true">server reason</p>'});
		}
		return route.fulfill({contentType: 'text/html', body: '<!DOCTYPE html><title>Cacti</title><div id="main"></div>'});
	});

	await page.goto('https://cacti.test/cacti/package_repos.php', referer ? {referer} : undefined);
	await page.addScriptTag({content: asset('jquery.js')});
	await page.addScriptTag({content: asset('jquery-ui.js')});
	await page.addScriptTag({content: `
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
		${names.map(extract).join('\n')}
	`});
	return foreign;
}

test('Cancel never loads a referrer from another site', async ({ page }) => {
	const foreign = await boot(page, 'https://elsewhere.test/landing');
	expect(await page.evaluate(() => document.referrer)).toBe('https://elsewhere.test/landing');

	// With a foreign referrer, Cancel falls back to the Cacti index page.
	const fallback = page.waitForRequest('https://cacti.test/cacti/index.php');
	await page.evaluate(() => (window as any).cactiReturnTo());
	await fallback;

	expect(foreign).toEqual([]);
	expect(await page.locator('#injected').count()).toBe(0);
	expect(await page.evaluate(() => (window as any).injected)).toBeUndefined();
});

test('loadUrl and postUrl send nothing to another origin', async ({ page }) => {
	const foreign = await boot(page);

	expect(await page.evaluate(() => (window as any).loadUrl({url: 'https://elsewhere.test/page'}))).toBe(false);
	const rejected = await page.evaluate(() => new Promise(done =>
		(window as any).postUrl({url: 'https://elsewhere.test/x.php'}, {__csrf_magic: 'token'}).fail(() => done('rejected'))));
	expect(rejected).toBe('rejected');

	// A same-origin load still goes out; any refused request would have been
	// routed before it.
	const local = page.waitForRequest('https://cacti.test/cacti/graph_view.php');
	await page.evaluate(() => { (window as any).loadUrl({url: 'graph_view.php'}); });
	await local;
	expect(foreign).toEqual([]);
});

test('an HTTP error response is shown as text, not markup', async ({ page }) => {
	await boot(page);

	await page.evaluate(() => { (window as any).loadUrl({url: 'broken.php'}); });
	const dialog = page.locator('#httperror');
	await expect(dialog).toBeVisible();
	await expect(dialog).toContainText('server reason');
	await expect(dialog).toContainText('500');
	expect(await page.locator('#injected').count()).toBe(0);
	expect(await page.evaluate(() => (window as any).injected)).toBeUndefined();
});

test('the password check result is shown as a tooltip title, not markup', async ({ page }) => {
	await boot(page);
	await page.evaluate(() => {
		document.body.innerHTML = '<input id="password"><div id="pass"></div>';
	});

	await page.evaluate(() => (window as any).checkPasswordFinalize({}, '"><img id="injected" src="x" onerror="window.injected = true">Too short'));
	await expect(page.locator('#pass')).toHaveAttribute('title', '">Too short');
	await expect(page.locator('#pass')).toHaveClass('fa fa-times badpassword');
	expect(await page.locator('#injected').count()).toBe(0);

	await page.evaluate(() => (window as any).checkPasswordFinalize({}, 'ok'));
	await expect(page.locator('#pass')).toHaveAttribute('title', 'Password Validates');
	await expect(page.locator('#pass')).toHaveClass('fa fa-check goodpassword');
});
