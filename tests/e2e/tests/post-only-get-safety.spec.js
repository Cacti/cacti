/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
'use strict';

/*
 * A POST-only action answers a GET with an empty 405, which the browser shows
 * as a blank page. The page loader in include/layout.js keeps the action of a
 * POST out of its URL, so neither a CSRF timeout redirect nor a history entry
 * replays it as a GET, and turns a GET the server refuses as POST-only into a
 * load of the bare page. The production functions run in Chromium with the
 * vendored jQuery.
 */

const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '../../..');
require('./fixture-coverage').collectCoverage(test);

const origin = 'https://cacti.test';
const layout = fs.readFileSync(path.join(root, 'include/layout.js'), 'utf8');

// Returns source from layout.js, padded so it keeps its line numbers and named
// so changed-line coverage maps back to include/layout.js.
function padded(start, end) {
	return '\n'.repeat(layout.slice(0, start).split('\n').length - 1) + layout.slice(start, end) +
		`\n//# sourceURL=${origin}/cacti/include/layout.js`;
}

function slice(name) {
	const start = layout.indexOf(`function ${name}(`);
	expect(start, name).toBeGreaterThan(-1);
	let depth = 0;
	for (let offset = layout.indexOf('{', start); offset < layout.length; offset++) {
		if (layout[offset] === '{') depth++;
		if (layout[offset] === '}' && --depth === 0) {
			return padded(start, offset + 1);
		}
	}
	throw new Error(`Unable to extract ${name}()`);
}

const names = ['basename', 'cactiIsSameOrigin', 'sanitizeAjaxOptions', 'loadUrl', 'postUrl', 'cactiIsPostActionUrl',
	'cactiPreparePostRequest', 'cactiPreparePostRequestFromUrl', 'cactiParseUrl', 'cactiSameOriginPath',
	'cactiIsViewAction', 'cactiMovePostActionToBody', 'cactiHistoryQuery', 'cactiLoadRefusedGet', 'cactiPostActionPrefilter'];

// hold answers a navigation to a bare page with 204, so the page and the coverage
// of the code that navigated stay put.
async function boot(page, start = '/cacti/graph_view.php', hold = false) {
	const requests = [];
	await page.context().route(origin + '/**', route => {
		const request = route.request();
		const url = new URL(request.url());
		requests.push({ method: request.method(), url: url.pathname + url.search, body: request.postData() });
		if (hold && request.isNavigationRequest() && url.search === '') {
			return route.fulfill({ status: 204, body: '' });
		}
		if (request.method() === 'GET' && url.pathname.endsWith('/getonly.php')) {
			return route.fulfill({ status: 405, headers: { Allow: 'GET' }, body: '' });
		}
		if (request.method() === 'GET' && url.pathname.endsWith('/broken.php')) {
			return route.fulfill({ status: 500, body: '' });
		}
		if (request.method() === 'GET' && (url.searchParams.has('action') || url.pathname.endsWith('/postonly.php'))) {
			return route.fulfill({ status: 405, headers: { Allow: 'POST' }, body: '' });
		}
		return route.fulfill({ contentType: 'text/html', body: '<!DOCTYPE html><title>Cacti</title><div id="main"></div>' });
	});

	await page.goto(origin + start);
	await page.addScriptTag({ path: path.join(root, 'include/js/jquery.js') });
	await page.addScriptTag({ content: `
		var urlPath = '/cacti/', csrfMagicToken = 'token', cont, statePushed;
		var handled = [], errors = [];
		function setCactiTabCookie() {}
		function clearAllTimeouts() {}
		function checkFormStatus() { return true; }
		function closeDateFilters() {}
		function handleAjaxResponse(html, options) { handled.push(options.url); }
		function getPresentHTTPError(xhr) { errors.push(xhr.status); }
		$.toast = function () { return {reset() {}}; };
		$.ajaxQ = {abortAll() {}};
	` });
	for (const name of names) {
		await page.addScriptTag({ content: slice(name) });
	}
	const register = '$.ajaxPrefilter(cactiPostActionPrefilter);';
	const at = layout.indexOf(register);
	expect(at).toBeGreaterThan(-1);
	await page.addScriptTag({ content: padded(at, at + register.length) });
	requests.length = 0;
	return requests;
}

test('a POST carries the action PHP would run in its body, not in its URL', async ({ page }) => {
	await boot(page);

	const moved = await page.evaluate(() => {
		const move = cactiMovePostActionToBody;
		return {
			empty: move('host.php?action=query_reload&id=3'),
			string: move('host.php?action=query_reload&id=3', 'a=1'),
			stringWins: move('host.php?action=edit&id=3', 'action=save'),
			array: move('host.php?action=query_reload', [{ name: 'a', value: '1' }]),
			arrayWins: move('host.php?action=edit', [{ name: 'action', value: 'save' }]),
			object: move('host.php?action=query_reload', { a: '1' }),
			objectWins: move('host.php?action=edit', { action: 'save' }),
			repeated: move('host.php?action=reindex&action=query_reload&host_id=9', ''),
			prepared: cactiPreparePostRequest('host.php?action=query_reload', 'a=1'),
		};
	});

	expect(moved.empty).toEqual({ url: '/cacti/host.php?id=3', data: 'action=query_reload' });
	expect(moved.string).toEqual({ url: '/cacti/host.php?id=3', data: 'action=query_reload&a=1' });
	expect(moved.stringWins).toEqual({ url: '/cacti/host.php?id=3', data: 'action=save' });
	expect(moved.array).toEqual({ url: '/cacti/host.php', data: [{ name: 'action', value: 'query_reload' }, { name: 'a', value: '1' }] });
	expect(moved.arrayWins).toEqual({ url: '/cacti/host.php', data: [{ name: 'action', value: 'save' }] });
	expect(moved.object).toEqual({ url: '/cacti/host.php', data: { action: 'query_reload', a: '1' } });
	expect(moved.objectWins).toEqual({ url: '/cacti/host.php', data: { action: 'save' } });
	// PHP runs the last of repeated parameters, so that is the action that moves.
	expect(moved.repeated).toEqual({ url: '/cacti/host.php?host_id=9', data: 'action=query_reload' });
	expect(moved.prepared).toEqual({ url: '/cacti/host.php', data: 'action=query_reload&__csrf_magic=token&a=1' });
});

test('a graph view action, another origin, opaque data or a URL without an action is left alone', async ({ page }) => {
	await boot(page);

	const kept = await page.evaluate(() => {
		const move = cactiMovePostActionToBody;
		const form = new FormData();
		const opaque = move('host.php?action=query_reload', form);
		return {
			view: move('graph_view.php?action=preview&rows=5', { a: '1' }),
			zoom: move('/cacti/graph.php?action=zoom&local_graph_id=4', 'a=1'),
			foreign: move('https://elsewhere.test/host.php?action=save', 'a=1'),
			broken: move('http://[', 'a=1'),
			plain: move('host.php?rows=5', 'a=1'),
			opaque: { url: opaque.url, same: opaque.data === form },
		};
	});

	expect(kept.view).toEqual({ url: 'graph_view.php?action=preview&rows=5', data: { a: '1' } });
	expect(kept.zoom).toEqual({ url: '/cacti/graph.php?action=zoom&local_graph_id=4', data: 'a=1' });
	expect(kept.foreign).toEqual({ url: 'https://elsewhere.test/host.php?action=save', data: 'a=1' });
	expect(kept.broken).toEqual({ url: 'http://[', data: 'a=1' });
	expect(kept.plain).toEqual({ url: 'host.php?rows=5', data: 'a=1' });
	expect(kept.opaque).toEqual({ url: 'host.php?action=query_reload', same: true });
});

test('a same-origin path that begins with // keeps the origin', async ({ page }) => {
	await boot(page);

	const urls = await page.evaluate(origin => ({
		moved: cactiMovePostActionToBody(origin + '//other.example/cacti/host.php?action=query_reload&id=3', {}).url,
		prepared: cactiPreparePostRequest(origin + '//other.example/cacti/host.php?id=3', {}).url,
		fromUrl: cactiPreparePostRequestFromUrl(origin + '//other.example/cacti/host.php?action=query_reload&id=3').url,
	}), origin);

	expect(urls).toEqual({
		moved: origin + '//other.example/cacti/host.php?id=3',
		prepared: origin + '//other.example/cacti/host.php?id=3',
		fromUrl: origin + '//other.example/cacti/host.php',
	});
	for (const url of Object.values(urls)) {
		expect(await page.evaluate(url => new URL(url, location.href).origin, url)).toBe(origin);
	}
});

test('the jQuery prefilter moves the action out of every urlencoded POST URL, plugins included', async ({ page }) => {
	const requests = await boot(page);

	await page.evaluate(() => Promise.all([
		$.post('plugins/thold/thold.php?action=save&id=4', '__csrf_magic=t'),
		$.get('host.php?action=edit&id=4'),
		$.ajax({ type: 'POST', url: 'api.php?action=save', data: '{}', contentType: 'application/json' }),
	].map(request => new Promise(done => request.always(() => done())))));

	expect(requests).toEqual(expect.arrayContaining([
		{ method: 'POST', url: '/cacti/plugins/thold/thold.php?id=4', body: 'action=save&__csrf_magic=t' },
		{ method: 'GET', url: '/cacti/host.php?action=edit&id=4', body: null },
		{ method: 'POST', url: '/cacti/api.php?action=save', body: '{}' },
	]));
});

test('postUrl() keeps a POST action out of history and a graph view action in it', async ({ page }) => {
	const requests = await boot(page);

	const handled = await page.evaluate(() => Promise.all([
		postUrl({ url: 'host.php?action=query_reload&id=3' }, { __csrf_magic: 'token' }),
		postUrl({ url: 'graph_view.php?action=preview' }, { __csrf_magic: 'token', predefined_timespan: '7' }),
	]).then(() => handled));

	expect(handled.sort()).toEqual(['/cacti/host.php?id=3', 'graph_view.php?action=preview']);
	expect(requests).toEqual(expect.arrayContaining([
		{ method: 'POST', url: '/cacti/host.php?id=3', body: 'action=query_reload&__csrf_magic=token' },
		{ method: 'POST', url: '/cacti/graph_view.php?action=preview', body: '__csrf_magic=token&predefined_timespan=7' },
	]));
});

test('a page load refused as POST-only opens the bare page as a new history entry', async ({ page }) => {
	await boot(page);
	const length = await page.evaluate(() => history.length);

	await page.evaluate(() => { loadUrl({ url: 'tree.php?action=item_moveup&id=2', json: true }); });
	await page.waitForURL(origin + '/cacti/tree.php');

	expect(await page.evaluate(() => history.length)).toBe(length + 1);
});

test('a refused history entry is replaced, so Back does not return to it', async ({ page }) => {
	await boot(page, '/cacti/tree.php?action=item_moveup&id=2');
	const length = await page.evaluate(() => history.length);

	await page.evaluate(() => { loadUrl({ url: 'tree.php?action=item_moveup&id=2&header=false&nostate=true' }); });
	await page.waitForURL(origin + '/cacti/tree.php');

	expect(await page.evaluate(() => history.length)).toBe(length);
});

test('a refused page whose path begins with // opens the bare page on this origin', async ({ page }) => {
	await boot(page);

	await page.evaluate(origin => { loadUrl({ url: origin + '//other.example/cacti/tree.php?action=item_moveup&id=2' }); }, origin);
	await page.waitForURL(origin + '//other.example/cacti/tree.php');

	expect(new URL(page.url()).origin).toBe(origin);
});

test('other failures, and a refusal of the bare page, keep the error handling', async ({ page }) => {
	await boot(page);

	await page.evaluate(() => {
		loadUrl({ url: 'getonly.php?action=x' });
		loadUrl({ url: 'postonly.php' });
		loadUrl({ url: 'broken.php' });
		loadUrl({ url: 'broken.php', json: true });
	});
	await page.waitForFunction(() => errors.length === 4);

	expect(await page.evaluate(() => errors.sort())).toEqual([405, 405, 500, 500]);
	expect(page.url()).toBe(origin + '/cacti/graph_view.php');
});
test('each refusal opens the bare page without an error, for HTML and JSON loads', async ({ page }) => {
	const requests = await boot(page, '/cacti/tree.php?action=item_moveup&id=2', true);

	const opened = () => requests.filter(request => !request.url.includes('?')).map(request => request.url);
	const loads = [
		['tree.php?action=item_moveup&id=2&header=false', false, '/cacti/tree.php'],
		['host.php?action=item_remove&id=1', true, '/cacti/host.php'],
		[origin + '//other.example/cacti/tree.php?action=item_moveup&id=2', false, '//other.example/cacti/tree.php'],
	];
	for (const [url, json, bare] of loads) {
		await page.evaluate(([url, json]) => { loadUrl({ url, json }); }, [url, json]);
		await expect.poll(opened).toContain(bare);
	}
	expect(await page.evaluate(() => errors)).toEqual([]);
	expect(page.url()).toBe(origin + '/cacti/tree.php?action=item_moveup&id=2');
});