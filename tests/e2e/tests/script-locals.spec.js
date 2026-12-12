/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
'use strict';

/*
 * csrf.js, realtime.js and install.js declare their loop and temporary
 * variables locally instead of leaking them as globals. These tests run the
 * unchanged scripts in Chromium, check the behaviour of the functions that
 * changed and that none of the former implicit globals is left on window.
 */

const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '../../..');
require('./fixture-coverage').collectCoverage(test);

// Load a script under its own path so coverage maps back to the file.
async function addScript(page, file) {
	const source = fs.readFileSync(path.join(root, file), 'utf8');
	await page.addScriptTag({ content: source + `\n//# sourceURL=http://cacti-fixture/${file}` });
}

async function open(page, url, body, handler) {
	await page.route('http://cacti-fixture/**', async route => {
		if (handler && await handler(route)) {
			return;
		}
		await route.fulfill({ contentType: 'text/html', body });
	});
	await page.goto(url);
}

test('csrf.js adds the token to POST forms and wraps the YUI and Ext transports without globals', async ({ page }) => {
	await open(page, 'http://cacti-fixture/index.php', `<!DOCTYPE html><html><body>
		<form id="post" method="post"></form><form id="get" method="get"></form>
		<form id="done" method="post"><input name="__csrf_magic" value="kept"></form>
	</body></html>`);
	await page.evaluate(() => {
		window.csrfMagicName = '__csrf_magic';
		window.csrfMagicToken = 'token+1';
		// Without a native XMLHttpRequest csrf.js wraps the library transports instead.
		window.XMLHttpRequest = undefined;
		const transport = () => ({ createXhrObject: transaction => ({ transaction, conn: { readyState: 0 } }) });
		window.YAHOO = { util: { Connect: transport() } };
		window.Ext = { lib: { Ajax: transport() } };
	});
	await addScript(page, 'include/js/csrf.js');

	const result = await page.evaluate(() => {
		CsrfMagic.end();
		const yui = YAHOO.util.Connect.createXhrObject(1);
		const ext = Ext.lib.Ajax.createXhrObject(2);
		return {
			post: document.querySelector('#post').elements.__csrf_magic.value,
			get: document.querySelector('#get').elements.__csrf_magic === undefined,
			done: [...document.querySelector('#done').querySelectorAll('input')].map(input => input.value),
			transports: [yui.transaction, yui.conn instanceof CsrfMagic, ext.transaction, ext.conn instanceof CsrfMagic],
			globals: ['forms', 'form', 'obj'].filter(name => Object.prototype.hasOwnProperty.call(window, name)),
		};
	});
	expect(result).toEqual({ post: 'token+1', get: true, done: ['kept'], transports: [1, true, 2, true], globals: [] });
});

test('countRealtimeGraphs counts the running graphs and stopRealtime restores each graph and its label without leaking the loop variable', async ({ page }) => {
	await open(page, 'http://cacti-fixture/graph_view.php', `<!DOCTYPE html><html><body>
		<div id="wrapper_42"><canvas class="dispose_42"></canvas></div><div id="wrapper_43"></div>
		<a id="graph_42_realtime"><span class="iconLabel">Stop</span></a>
	</body></html>`);
	await addScript(page, 'include/js/jquery.js');
	await addScript(page, 'include/realtime.js');
	const result = await page.evaluate(() => {
		window.realtimeLabel = 'Realtime';
		window.realtimeStopLabel = 'Stop';
		window.zoomed = [];
		$.fn.zoom = function (options) { window.zoomed.push(this.attr('id')); return this; };
		window.labelVisibleGraphActions = window.setFilters = window.tuneFilter = () => {};
		keepRealtime[42] = '<img id="graph_42" src="data:,">';
		keepRealtime[43] = '<img id="graph_43" src="data:,">';
		realtimeArray[42] = true;
		realtimeArray[43] = false;
		const running = countRealtimeGraphs();
		stopRealtime();
		return {
			image: $('#wrapper_42 img').attr('id'),
			disposed: $('.dispose_42').length,
			label: $('#graph_42_realtime .iconLabel').text(),
			running,
			active: [realtimeArray[42], countRealtimeGraphs()],
			zoomed: window.zoomed,
			globals: ['key', 'graph_id'].filter(name => Object.prototype.hasOwnProperty.call(window, name)),
		};
	});
	expect(result).toEqual({ image: 'graph_42', disposed: 0, label: 'Realtime', running: 1, active: [false, 0], zoomed: ['graph_42', 'graph_43'], globals: [] });
});

const installer = `<!DOCTYPE html><html><body>
	<div id="installData"></div><div id="installLoader"></div><div id="installDebug"></div>
	<div id="installContent"></div>
	<input type="button" id="buttonPrevious" class="installButton"><input type="button" id="buttonNext" class="installButton">
	<input type="button" id="buttonTest" class="installButton">
	<input type="button" id="buttonForums" class="installButton"><input type="button" id="buttonGithub" class="installButton">
	<input type="checkbox" id="opt_a"><input type="checkbox" id="opt_b" checked>
	<div id="headerOne"></div><div id="bodyOne">one</div>
	<div id="headerTwo"></div><div id="bodyTwo">two</div>
	<div id="sqlState"></div><div id="sqlStateBody">tables</div>
</body></html>`;

async function setupInstaller(page, posts) {
	await open(page, 'http://cacti-fixture/install/install.php', installer, async route => {
		const url = new URL(route.request().url());
		if (!url.pathname.endsWith('/step_json.php')) {
			return false;
		}
		const body = new URLSearchParams(route.request().postData() || '');
		posts.push(Object.fromEntries(body));
		const test = body.get('data[step]') !== null;
		await route.fulfill({ contentType: 'application/json', body: JSON.stringify(test ? { status: 'true' } : {
			Step: 0, Html: '<input type="text" id="path_rrdtool"><input type="text" id="other">',
			Errors: { Paths: { 'path/rrdtool': 'missing' } }, Prev: null, Next: null, Test: null,
		}) });
		return true;
	});
	await addScript(page, 'include/js/jquery.js');
	await page.evaluate(() => {
		window.csrfMagicToken = 'token';
		window.testFailed = 'Failed';
		window.testSuccessful = 'Successful';
		window.opened = [];
		window.open = (...args) => { window.opened.push(args); };
		window.waitForFinalEvent = () => {};
		window.checkForLogout = () => {};
		window.applySelectorVisibilityAndActions = () => { window.applied = true; };
		window.getPresentHTTPError = () => { window.httpError = true; };
		window.PopupError = () => {};
		$.ajaxQ = { abortAll: () => {} };
		$.fn.button = function () { return this; };
		$.fn.selectmenu = function () { return this; };
	});
	await addScript(page, 'install/install.js');
}

test('the installer helpers set fields, toggle sections and mark headings', async ({ page }) => {
	await setupInstaller(page, []);
	const result = await page.evaluate(() => {
		setFieldData({ options: { type: 'checkbox' } }, { opt_a: 1, opt_b: 0 });
		toggleHeader('#headerOne', true);
		toggleSection('#headerTwo', false);
		collapseHeadings({ sqlState: DB_STATUS_ERROR });
		$('#installData').data('installData', { Step: STEP_CHECK_DEPENDENCIES, Eula: 1, Other: 'x' });
		return {
			checked: [$('#opt_a').prop('checked'), $('#opt_b').prop('checked')],
			one: $('#bodyOne').css('display'),
			two: [$('#headerTwo').css('display'), $('#bodyTwo').css('display')],
			icon: $('#sqlState i').attr('class'),
			data: (({ Step, Eula }) => ({ Step, Eula }))(JSON.parse(prepareInstallData(STEP_INSTALL_TYPE, true))),
			globals: ['propValue', 'firstSibling', 'fa_icon', 'props', 'propName'].filter(name => Object.prototype.hasOwnProperty.call(window, name)),
		};
	});
	expect(result).toEqual({
		checked: [true, false], one: 'none', two: ['none', 'none'],
		icon: 'ti ti-thumb-down cactiInstallSqlFailure', data: { Step: 2, Eula: 1 }, globals: [],
	});
});

test('an installer step posts the token, shows the debug data and focuses the first error', async ({ page }) => {
	const posts = [];
	await setupInstaller(page, posts);
	await page.evaluate(() => {
		$('#installData').data('debug', true);
		performStep(STEP_WELCOME);
	});
	await expect(page.locator('#installDebug h5')).toContainText('"Step":0');
	await expect.poll(() => page.evaluate(() => window.applied === true)).toBe(true);
	const result = await page.evaluate(() => ({
		focused: document.activeElement && document.activeElement.id,
		debugHtml: JSON.parse($('#installDebug h5').text()).Html,
		globals: ['installJson', 'debugData', 'propArray'].filter(name => Object.prototype.hasOwnProperty.call(window, name)),
	}));
	expect(result).toEqual({ focused: 'path_rrdtool', debugHtml: '', globals: [] });
	expect(posts[0].__csrf_magic).toBe('token');
	expect(posts[0]['data[Step]']).toBe('1');
});

test('the installer connection test posts its step and enables Next on success', async ({ page }) => {
	const posts = [];
	await setupInstaller(page, posts);
	await page.evaluate(() => {
		window.enabled = [];
		$.fn.button = function (state) { if (state) window.enabled.push(this.attr('id') + ':' + state); return this; };
		performTestConnection();
	});
	await expect(page.locator('#labelTest')).toHaveText('Successful');
	expect(posts).toEqual([{ 'data[step]': '-4', __csrf_magic: 'token' }]);
	expect(await page.evaluate(() => window.enabled)).toContain('buttonNext:enable');
});

test('the installer forum and issue buttons open without an opener', async ({ page }) => {
	await setupInstaller(page, []);
	const opened = await page.evaluate(() => {
		$('#buttonForums').data('buttonData', { Step: STEP_GO_FORUMS }).trigger('click');
		$('#buttonGithub').data('buttonData', { Step: STEP_GO_GITHUB }).trigger('click');
		return window.opened;
	});
	expect(opened).toEqual([
		['https://forums.cacti.net/', '_blank', 'noopener,noreferrer'],
		['https://github.com/cacti/cacti/issues/', '_blank', 'noopener,noreferrer'],
	]);
});
