/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');
const { layoutWindow } = require('./helpers/layout');

// Objects built inside the window have that realm's prototypes; compare plain copies.
const plain = (value) => JSON.parse(JSON.stringify(value));

const url = 'https://cacti.example/cacti/host.php';

test('cactiIsSameOrigin accepts this origin and rejects every other one', (t) => {
	const { cactiIsSameOrigin } = layoutWindow(t, { url });

	assert.equal(cactiIsSameOrigin('graph_view.php?action=tree'), true);
	assert.equal(cactiIsSameOrigin('/cacti/index.php'), true);
	assert.equal(cactiIsSameOrigin(''), true);
	assert.equal(cactiIsSameOrigin('https://cacti.example/other'), true);
	assert.equal(cactiIsSameOrigin('https://elsewhere.example/'), false);
	assert.equal(cactiIsSameOrigin('//elsewhere.example/x'), false);
	assert.equal(cactiIsSameOrigin('http://cacti.example/'), false);
	assert.equal(cactiIsSameOrigin('javascript:alert(1)'), false);
	assert.equal(cactiIsSameOrigin('http://[bad'), false);
});

test('cactiHtmlToText returns the text of the parsed body', (t) => {
	const { cactiHtmlToText } = layoutWindow(t, { url });

	assert.equal(cactiHtmlToText('<b>Not</b> Found'), 'Not Found');
	assert.equal(cactiHtmlToText(404), '404');
	assert.equal(cactiHtmlToText('<style>p{}</style><p>Error &amp; reason</p><script>var x = 1;</script>'), 'Error & reason');
});

test('cactiReturnTo only falls back to a same-origin referrer', (t) => {
	for (const [referrer, expected] of [
		['https://elsewhere.example/page', '/cacti/index.php'],
		['https://cacti.example/cacti/graphs.php', 'https://cacti.example/cacti/graphs.php'],
		['', ''],
	]) {
		const window = layoutWindow(t, { url });
		let loaded;

		Object.defineProperty(window.document, 'referrer', { value: referrer });
		window.loadUrl = (options) => { loaded = options; };

		window.cactiReturnTo();
		assert.deepEqual(plain(loaded), { url: expected, force: true }, referrer);

		window.cactiReturnTo('   ');
		assert.equal(loaded.url, expected);
	}

	const window = layoutWindow(t, { url });
	let loaded;

	Object.defineProperty(window.document, 'referrer', { value: 'https://elsewhere.example/' });
	window.loadUrl = (options) => { loaded = options; };

	window.cactiReturnTo('host.php?action=edit');
	assert.equal(loaded.url, 'host.php?action=edit');
});

test('a button with class cactiReturnTo opens its page, or reloads the current one', (t) => {
	const window = layoutWindow(t, {
		url: 'https://cacti.example/cacti/plugins/wmi/wmi_queries.php?page=2',
		html: '<button class="cactiReturnTo" data-url="maint.php"></button><button class="cactiReturnTo"></button><button class="cactiReturnTo" data-url=""></button>',
	});
	const loaded = [];

	window.ajaxAnchors();
	window.cactiReturnTo = (target) => loaded.push(target);

	let prevented = 0;
	for (const button of window.document.querySelectorAll('.cactiReturnTo')) {
		if (!button.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }))) {
			prevented++;
		}
	}

	assert.deepEqual(loaded, ['maint.php', '/cacti/plugins/wmi/wmi_queries.php?page=2', '/cacti/plugins/wmi/wmi_queries.php?page=2']);
	assert.equal(prevented, 3);
});

function loaderWindow(t) {
	const calls = { get: [], post: [], funcStart: 0, aborted: 0, setup: 0, warned: [] };
	const promise = { done() { return this; }, fail() { return this; } };
	const window = layoutWindow(t, { url });

	Object.assign(window.$, {
		toast: () => ({ reset() { calls.setup++; } }),
		ajaxQ: { abortAll() { calls.aborted++; } },
		get: (target) => { calls.get.push(target); return promise; },
		getJSON: (target) => { calls.get.push(target); return promise; },
		post: (target, data) => { calls.post.push([target, data]); return promise; },
	});
	Object.assign(window, {
		setCactiTabCookie() { calls.setup++; },
		clearAllTimeouts() { calls.setup++; },
		console: { warn(message) { calls.warned.push(message); } },
		checkFormStatus() { return true; },
		closeDateFilters() {},
		handleAjaxResponse() {},
		getPresentHTTPError() {},
		start() { calls.funcStart++; },
	});

	return { window, calls, promise };
}

test('loadUrl refuses another origin before sending a request', (t) => {
	const { window, calls, promise } = loaderWindow(t);

	assert.equal(window.loadUrl({ url: 'https://elsewhere.example/', funcStart: 'start' }), false);
	assert.equal(window.loadUrl({ url: '//elsewhere.example/x.php' }), false);
	assert.deepEqual(calls.get, []);
	assert.equal(calls.funcStart, 0);
	assert.equal(calls.aborted, 0);
	assert.equal(calls.setup, 0, 'a refused load leaves timers, toasts and cookies alone');
	assert.deepEqual(calls.warned, ['loadUrl: refusing a URL on another origin', 'loadUrl: refusing a URL on another origin']);

	assert.equal(window.loadUrl({ url: 'graph_view.php', funcStart: 'start' }), promise);
	assert.deepEqual(calls.get, ['graph_view.php']);
	assert.equal(calls.funcStart, 1);

	// sanitizeAjaxOptions() drops a non-string url, so the guard checks '' too.
	const foreignObject = { toString: () => 'https://elsewhere.example/' };
	assert.equal(window.loadUrl({ url: foreignObject }), promise);
	assert.deepEqual(calls.get, ['graph_view.php', '']);
	assert.equal(calls.warned.length, 2);
});

test('postUrl refuses another origin and keeps the token payload local', (t) => {
	const { window, calls, promise } = loaderWindow(t);
	const data = { __csrf_magic: 'token' };

	const refused = window.postUrl({ url: 'https://elsewhere.example/x.php', funcStart: 'start' }, data);
	assert.equal(refused.state(), 'rejected');
	assert.deepEqual(calls.post, []);
	assert.equal(calls.funcStart, 0);
	assert.equal(calls.aborted, 0);
	assert.equal(calls.setup, 0, 'a refused post leaves toasts and cookies alone');
	assert.deepEqual(calls.warned, ['postUrl: refusing a URL on another origin']);

	assert.equal(window.postUrl({ url: 'auth_profile.php', funcStart: 'start' }, data), promise);
	assert.deepEqual(calls.post, [['auth_profile.php', data]]);
	assert.equal(calls.funcStart, 1);
	assert.equal(calls.aborted, 1);

	const foreignObject = { toString: () => 'https://elsewhere.example/' };
	assert.equal(window.postUrl({ url: foreignObject }, data), promise);
	assert.deepEqual(calls.post, [['auth_profile.php', data], ['', data]]);
	assert.equal(calls.warned.length, 1);
});

function errorWindow(t) {
	const state = { gets: [], aborted: 0, location: undefined, dialogs: 0 };
	const window = layoutWindow(t, {
		url,
		globals: {
			errorReasonUnexpected: 'Unexpected',
			errorOnPage: 'Sorry &amp; more',
			errorNumberPrefix: 'Error:',
			errorReasonPrefix: 'Reason:',
			errorReasonTitle: 'Title',
		},
	});

	window.$.get = (target) => state.gets.push(target);
	window.$.ajaxQ = { abortAll() { state.aborted++; } };
	// The dialog widget moves the node; the tests read the node it is given.
	window.$.fn.dialog = function () { state.dialogs++; return this; };
	// A page navigation is recorded, not performed.
	Object.defineProperty(window.document, 'location', { set(value) { state.location = value; } });

	return { window, state };
}

// The text of each .text() cell, in order: the status line and the reason.
function cells(window) {
	return [...window.document.querySelectorAll('#httperror div[style="display:table-cell"]')].map((item) => item.textContent);
}

test('HTTP error dialog shows the response body only as text', (t) => {
	const { window, state } = errorWindow(t);

	window.getPresentHTTPErrorOrRedirect({
		status: 500,
		statusText: 'Internal Server Error',
		responseText: '<img src=x onerror="window.hit=1">raw reason',
	});

	const dialog = window.document.getElementById('httperror');

	assert.equal(window.document.querySelectorAll('#httperror').length, 1);
	assert.deepEqual(cells(window), [' 500 Internal Server Error', ' raw reason']);
	assert.equal(state.dialogs, 1);
	assert.equal(dialog.tagName, 'DIV');
	assert.equal(dialog.getAttribute('style'), 'display:none');
	assert.equal(dialog.querySelector('img'), null);
	assert.ok(![...dialog.querySelectorAll('*')].some((item) => item.hasAttribute('onerror')));
	assert.equal(dialog.querySelector('h4').textContent, 'Sorry & more');
	assert.deepEqual([...dialog.querySelectorAll('b')].map((item) => item.textContent), ['Error:', 'Reason:']);

	// The dialog layout is unchanged: heading, rule, then label/value rows.
	const shape = (item) => item.nodeType === 3 ? item.textContent : [item.tagName.toLowerCase(), item.getAttribute('style'), [...item.childNodes].map(shape)];
	assert.deepEqual(plain(shape(dialog)), ['div', 'display:none', [
		['h4', null, ['Sorry & more']],
		['hr', null, []],
		['div', 'padding-bottom: 5px;', [
			['div', 'display:table-cell;width:75px', [['b', null, ['Error:']]]],
			' ',
			['div', 'display:table-cell', [' 500 Internal Server Error']],
		]],
		['div', null, [
			['div', 'display:table-cell;width:75px', [['b', null, ['Reason:']]]],
			' ',
			['div', 'display:table-cell', [' raw reason']],
		]],
	]]);
});

test('HTTP error dialog reduces title, heading and paragraph captures to text', (t) => {
	const { window } = errorWindow(t);

	window.getPresentHTTPErrorOrRedirect({
		status: 200,
		statusText: 'parsererror',
		responseText: '<title>T</title><h1><i>Heading</i></h1><p><b>Para</b></p>',
	});

	assert.deepEqual(cells(window), [' 200 Heading', ' Para']);
});

test('HTTP error dialog keeps the default reason when only a title is present', (t) => {
	const { window } = errorWindow(t);

	window.getPresentHTTPErrorOrRedirect({ status: 404, statusText: 'Not Found', responseText: '<title>Missing</title>' });

	assert.deepEqual(cells(window), [' 404 Missing', ' Unexpected']);
});

test('HTTP error handling without a body or status shows nothing', (t) => {
	const { window } = errorWindow(t);

	window.getPresentHTTPErrorOrRedirect({ status: 0, statusText: 'abort' });
	window.getPresentHTTPErrorOrRedirect({});
	window.getPresentHTTPErrorOrRedirect({ status: 500, statusText: 'x', responseText: '' });

	assert.equal(window.document.querySelectorAll('#httperror').length, 1);
	assert.deepEqual(cells(window), [' 500 x', ' Unexpected']);
});

test('HTTP error redirect handling follows the status class', (t) => {
	const { window, state } = errorWindow(t);

	window.getPresentHTTPErrorOrRedirect({ status: 502, statusText: 'Bad' }, 'graph_view.php');
	assert.deepEqual(state.gets, ['/cacti/help.php?page=graph_view.php&error=502']);
	assert.equal(state.location, undefined);

	window.getPresentHTTPErrorOrRedirect({ status: 403, statusText: 'Forbidden' }, 'graph_view.php');
	assert.equal(state.gets.length, 1);
	assert.equal(state.location, undefined);

	window.getPresentHTTPErrorOrRedirect({ status: 0, statusText: 'abort' }, 'graph_view.php');
	assert.equal(state.location, undefined);
	assert.equal(state.aborted, 0);

	window.getPresentHTTPErrorOrRedirect({ status: 200, statusText: 'parsererror' }, 'graph_view.php');
	assert.equal(state.location, 'graph_view.php');
	assert.equal(state.aborted, 1);
});

test('checkPasswordFinalize keeps the server response out of the markup', (t) => {
	const window = layoutWindow(t, {
		url,
		html: '<input id="password"><div id="pass"></div>',
		globals: { passwordValid: 'Valid &amp; strong' },
	});
	let confirmed = 0;
	const replacement = () => window.document.getElementById('pass');
	const attributes = () => Object.fromEntries([...replacement().attributes].map((attribute) => [attribute.name, attribute.value]));

	window.$.fn.tooltip = function () { return this; };
	window.checkPasswordConfirm = () => { confirmed++; };

	window.checkPasswordFinalize({}, '"><img src=x onerror=alert(1)>Too short');
	assert.equal(window.document.querySelector('img'), null);
	assert.deepEqual(attributes(), { id: 'pass', style: 'float:left', 'class': 'fa fa-times badpassword', title: '">Too short' });

	window.checkPasswordFinalize({}, 'ok');
	assert.deepEqual(attributes(), { id: 'pass', style: 'float:left', 'class': 'fa fa-check goodpassword', title: 'Valid & strong' });
	assert.equal(confirmed, 2);
});
