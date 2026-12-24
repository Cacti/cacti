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
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '..', '..', 'include', 'layout.js'), 'utf8');

function extractFunction(name) {
	const start = source.indexOf(`function ${name}(`);
	assert.notEqual(start, -1, `${name}() must exist in layout.js`);
	const bodyStart = source.indexOf('{', start);
	let depth = 0;

	for (let offset = bodyStart; offset < source.length; offset++) {
		if (source[offset] === '{') depth++;
		if (source[offset] === '}' && --depth === 0) return source.slice(start, offset + 1);
	}

	throw new Error(`Unable to extract ${name}()`);
}

// Objects built inside the vm context have that realm's prototypes; compare plain copies.
const plain = (value) => JSON.parse(JSON.stringify(value));

const location = {href: 'https://cacti.example/cacti/host.php', origin: 'https://cacti.example'};

// A recording stand-in for the jQuery calls these functions make. Nodes keep
// what was passed to .html() and .text() apart, so a test can tell markup from
// text.
function node(tag, attrs) {
	return {
		tag,
		attrs: attrs || {},
		children: [],
		htmlValue: undefined,
		textValue: undefined,
		html(value) { this.htmlValue = value; return this; },
		text(value) { this.textValue = value; return this; },
		append(...items) { this.children.push(...items); return this; },
	};
}

function collect(item, out = []) {
	if (item && typeof item === 'object') {
		out.push(item);
		item.children.forEach((child) => collect(child, out));
	}

	return out;
}

// Stands in for the browser's DOMParser on the small fixtures below. Elements
// are found by scanning the string rather than with a tag regex: script and
// style elements are removable nodes, and textContent keeps the characters
// outside tags with the basic entities decoded.
function elements(markup, names) {
	const found = [];
	const lower = markup.toLowerCase();
	for (const name of names) {
		let from = 0;
		for (let open = lower.indexOf('<' + name, from); open !== -1; open = lower.indexOf('<' + name, from)) {
			const close = lower.indexOf('</' + name + '>', open);
			assert.notEqual(close, -1, `unclosed <${name}> in fixture`);
			from = close + name.length + 3;
			found.push(markup.slice(open, from));
		}
	}
	return found;
}

function text(markup) {
	let out = '';
	let inTag = false;
	for (const character of markup) {
		if (character === '<') {
			inTag = true;
		} else if (character === '>' && inTag) {
			inTag = false;
		} else if (!inTag) {
			out += character;
		}
	}
	const entities = {'&lt;': '<', '&gt;': '>', '&quot;': '"', '&#39;': "'", '&#039;': "'"};
	return out.split('&amp;').map((part) => Object.entries(entities).reduce((value, [entity, character]) => value.split(entity).join(character), part)).join('&');
}

class FakeDOMParser {
	parseFromString(html, type) {
		assert.equal(type, 'text/html');
		let markup = html;
		return {body: {
			querySelectorAll(selector) {
				assert.equal(selector, 'script, style');
				return elements(markup, ['script', 'style']).map((element) => ({remove() { markup = markup.replace(element, ''); }}));
			},
			get textContent() {
				return text(markup);
			},
		}};
	}
}

function load(names, extra) {
	const context = {URL, DOMParser: FakeDOMParser, window: {location}, ...extra};
	vm.runInNewContext(names.map(extractFunction).join('\n'), context);
	return context;
}

test('cactiIsSameOrigin accepts this origin and rejects every other one', () => {
	const {cactiIsSameOrigin} = load(['cactiIsSameOrigin']);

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

test('cactiHtmlToText returns the text of the parsed body', () => {
	const {cactiHtmlToText} = load(['cactiHtmlToText']);

	assert.equal(cactiHtmlToText('<b>Not</b> Found'), 'Not Found');
	assert.equal(cactiHtmlToText(404), '404');
	assert.equal(cactiHtmlToText('<style>p{}</style><p>Error &amp; reason</p><script>var x = 1;</script>'), 'Error & reason');
});

test('cactiReturnTo only falls back to a same-origin referrer', () => {
	for (const [referrer, expected] of [
		['https://elsewhere.example/page', '/cacti/index.php'],
		['https://cacti.example/cacti/graphs.php', 'https://cacti.example/cacti/graphs.php'],
		['', ''],
	]) {
		let loaded;
		const context = load(['cactiIsSameOrigin', 'cactiReturnTo'], {
			urlPath: '/cacti/',
			document: {referrer},
			loadUrl: (options) => { loaded = options; },
		});

		context.cactiReturnTo();
		assert.deepEqual(plain(loaded), {url: expected, force: true}, referrer);

		context.cactiReturnTo('   ');
		assert.equal(loaded.url, expected);
	}

	let loaded;
	const context = load(['cactiIsSameOrigin', 'cactiReturnTo'], {
		urlPath: '/cacti/',
		document: {referrer: 'https://elsewhere.example/'},
		loadUrl: (options) => { loaded = options; },
	});

	context.cactiReturnTo('host.php?action=edit');
	assert.equal(loaded.url, 'host.php?action=edit');
});

test('a button with class cactiReturnTo opens its page, or reloads the current one', () => {
	const handlers = [];
	const loaded = [];
	const document = {};
	const set = {not() { return set; }, rebind(events, selector, handler) { handlers.push([events, selector, handler]); return set; }};
	const context = load(['ajaxAnchors'], {
		document,
		location: {pathname: '/cacti/plugins/wmi/wmi_queries.php', search: '?page=2'},
		basename: () => '',
		cactiReturnTo: (url) => loaded.push(url),
		$: (target) => typeof target === 'string' || target === document ? set : {attr: () => target.url},
	});

	context.ajaxAnchors();
	const bound = handlers.filter(([, selector]) => selector === '.cactiReturnTo');
	assert.deepEqual(bound.map(([events]) => events), ['click.cactiReturnTo']);

	let prevented = 0;
	for (const url of ['maint.php', undefined, '']) {
		bound[0][2].call({url}, {preventDefault: () => prevented++});
	}

	assert.deepEqual(loaded, ['maint.php', '/cacti/plugins/wmi/wmi_queries.php?page=2', '/cacti/plugins/wmi/wmi_queries.php?page=2']);
	assert.equal(prevented, 3);
});

function loaderContext() {
	const calls = {get: [], post: [], funcStart: 0, aborted: 0, setup: 0, warned: []};
	const promise = {done() { return this; }, fail() { return this; }};
	const $ = () => ({empty() { return this; }, remove() { return this; }});

	$.toast = () => ({reset() { calls.setup++; }});
	$.ajaxQ = {abortAll() { calls.aborted++; }};
	$.get = (url) => { calls.get.push(url); return promise; };
	$.getJSON = (url) => { calls.get.push(url); return promise; };
	$.post = (url, data) => { calls.post.push([url, data]); return promise; };
	$.Deferred = () => {
		const state = {rejected: false};
		return {reject() { state.rejected = true; return this; }, promise() { return state; }};
	};

	const context = load(['basename', 'sanitizeAjaxOptions', 'cactiIsSameOrigin', 'loadUrl', 'postUrl', 'cactiParseUrl', 'cactiSameOriginPath', 'cactiIsViewAction', 'cactiMovePostActionToBody'], {
		$,
		setCactiTabCookie() { calls.setup++; },
		clearAllTimeouts() { calls.setup++; },
		console: {warn(message) { calls.warned.push(message); }},
		checkFormStatus() { return true; },
		closeDateFilters() {},
		cactiIsPostActionUrl() { return false; },
		handleAjaxResponse() {},
		getPresentHTTPError() {},
	});

	context.window.start = () => { calls.funcStart++; };
	return {context, calls, promise};
}

test('loadUrl refuses another origin before sending a request', () => {
	const {context, calls, promise} = loaderContext();

	assert.equal(context.loadUrl({url: 'https://elsewhere.example/', funcStart: 'start'}), false);
	assert.equal(context.loadUrl({url: '//elsewhere.example/x.php'}), false);
	assert.deepEqual(calls.get, []);
	assert.equal(calls.funcStart, 0);
	assert.equal(calls.aborted, 0);
	assert.equal(calls.setup, 0, 'a refused load leaves timers, toasts and cookies alone');
	assert.deepEqual(calls.warned, ['loadUrl: refusing a URL on another origin', 'loadUrl: refusing a URL on another origin']);

	assert.equal(context.loadUrl({url: 'graph_view.php', funcStart: 'start'}), promise);
	assert.deepEqual(calls.get, ['graph_view.php']);
	assert.equal(calls.funcStart, 1);

	// sanitizeAjaxOptions() drops a non-string url, so the guard checks '' too.
	const foreignObject = {toString: () => 'https://elsewhere.example/'};
	assert.equal(context.loadUrl({url: foreignObject}), promise);
	assert.deepEqual(calls.get, ['graph_view.php', '']);
	assert.equal(calls.warned.length, 2);
});

test('postUrl refuses another origin and keeps the token payload local', () => {
	const {context, calls, promise} = loaderContext();
	const data = {__csrf_magic: 'token'};

	const refused = context.postUrl({url: 'https://elsewhere.example/x.php', funcStart: 'start'}, data);
	assert.deepEqual(plain(refused), {rejected: true});
	assert.deepEqual(calls.post, []);
	assert.equal(calls.funcStart, 0);
	assert.equal(calls.aborted, 0);
	assert.equal(calls.setup, 0, 'a refused post leaves toasts and cookies alone');
	assert.deepEqual(calls.warned, ['postUrl: refusing a URL on another origin']);

	assert.equal(context.postUrl({url: 'auth_profile.php', funcStart: 'start'}, data), promise);
	assert.deepEqual(calls.post, [['auth_profile.php', data]]);
	assert.equal(calls.funcStart, 1);
	assert.equal(calls.aborted, 1);

	const foreignObject = {toString: () => 'https://elsewhere.example/'};
	assert.equal(context.postUrl({url: foreignObject}, data), promise);
	assert.deepEqual(calls.post, [['auth_profile.php', data], ['', data]]);
	assert.equal(calls.warned.length, 1);
});

function errorContext() {
	const state = {body: [], gets: [], aborted: 0, location: undefined, dialogs: 0};
	const $ = (selector, attrs) => {
		if (typeof selector === 'string' && selector.startsWith('<')) return node(selector, attrs);
		if (selector === 'body') return {append(item) { state.body.push(item); }};
		if (selector === '#httperror') return {remove() {}, dialog() { state.dialogs++; }};
		return {width: () => 1200};
	};

	$.get = (url) => state.gets.push(url);
	$.ajaxQ = {abortAll() { state.aborted++; }};

	const context = load(['cactiHtmlToText', 'getPresentHTTPErrorOrRedirect'], {
		$,
		urlPath: '/cacti/',
		errorReasonUnexpected: 'Unexpected',
		errorOnPage: 'Sorry &amp; more',
		errorNumberPrefix: 'Error:',
		errorReasonPrefix: 'Reason:',
		errorReasonTitle: 'Title',
		document: {
			set location(value) { state.location = value; },
		},
	});

	return {context, state};
}

function rendered(state) {
	assert.equal(state.body.length, 1);
	assert.equal(typeof state.body[0], 'object', 'the dialog must be built from nodes, not a markup string');
	return collect(state.body[0]);
}

test('HTTP error dialog shows the response body only as text', () => {
	const {context, state} = errorContext();

	context.getPresentHTTPErrorOrRedirect({
		status: 500,
		statusText: 'Internal Server Error',
		responseText: '<img src=x onerror="window.hit=1">raw reason',
	});

	const nodes = rendered(state);
	const markup = nodes.map((item) => item.htmlValue).filter((value) => value !== undefined);
	const texts = nodes.map((item) => item.textValue).filter((value) => value !== undefined);

	assert.deepEqual(plain(markup), ['Sorry &amp; more', 'Error:', 'Reason:']);
	assert.deepEqual(plain(texts), [' 500 Internal Server Error', ' raw reason']);
	assert.equal(state.dialogs, 1);
	assert.equal(nodes[0].tag, '<div>');
	assert.deepEqual(plain(nodes[0].attrs), {id: 'httperror', style: 'display:none'});
	assert.ok(nodes.every((item) => !JSON.stringify(item.attrs).includes('onerror')));

	// The dialog layout is unchanged: heading, rule, then label/value rows.
	const shape = (item) => typeof item === 'string' ? item : [item.tag, item.attrs, item.htmlValue, item.textValue, item.children.map(shape)];
	assert.deepEqual(plain(shape(state.body[0])), ['<div>', {id: 'httperror', style: 'display:none'}, null, null, [
		['<h4>', {}, 'Sorry &amp; more', null, []],
		['<hr>', {}, null, null, []],
		['<div>', {style: 'padding-bottom: 5px;'}, null, null, [
			['<div>', {style: 'display:table-cell;width:75px'}, null, null, [['<b>', {}, 'Error:', null, []]]],
			' ',
			['<div>', {style: 'display:table-cell'}, null, ' 500 Internal Server Error', []],
		]],
		['<div>', {}, null, null, [
			['<div>', {style: 'display:table-cell;width:75px'}, null, null, [['<b>', {}, 'Reason:', null, []]]],
			' ',
			['<div>', {style: 'display:table-cell'}, null, ' raw reason', []],
		]],
	]]);
});

test('HTTP error dialog reduces title, heading and paragraph captures to text', () => {
	const {context, state} = errorContext();

	context.getPresentHTTPErrorOrRedirect({
		status: 200,
		statusText: 'parsererror',
		responseText: '<title>T</title><h1><i>Heading</i></h1><p><b>Para</b></p>',
	});

	const texts = rendered(state).map((item) => item.textValue).filter((value) => value !== undefined);
	assert.deepEqual(plain(texts), [' 200 Heading', ' Para']);
});

test('HTTP error dialog keeps the default reason when only a title is present', () => {
	const {context, state} = errorContext();

	context.getPresentHTTPErrorOrRedirect({status: 404, statusText: 'Not Found', responseText: '<title>Missing</title>'});

	const texts = rendered(state).map((item) => item.textValue).filter((value) => value !== undefined);
	assert.deepEqual(plain(texts), [' 404 Missing', ' Unexpected']);
});

test('HTTP error handling without a body or status shows nothing', () => {
	const {context, state} = errorContext();

	context.getPresentHTTPErrorOrRedirect({status: 0, statusText: 'abort'});
	context.getPresentHTTPErrorOrRedirect({});
	context.getPresentHTTPErrorOrRedirect({status: 500, statusText: 'x', responseText: ''});

	assert.equal(state.body.length, 1);
	const texts = collect(state.body[0]).map((item) => item.textValue).filter((value) => value !== undefined);
	assert.deepEqual(plain(texts), [' 500 x', ' Unexpected']);
});

test('HTTP error redirect handling follows the status class', () => {
	const {context, state} = errorContext();

	context.getPresentHTTPErrorOrRedirect({status: 502, statusText: 'Bad'}, 'graph_view.php');
	assert.deepEqual(state.gets, ['/cacti/help.php?page=graph_view.php&error=502']);
	assert.equal(state.location, undefined);

	context.getPresentHTTPErrorOrRedirect({status: 403, statusText: 'Forbidden'}, 'graph_view.php');
	assert.equal(state.gets.length, 1);
	assert.equal(state.location, undefined);

	context.getPresentHTTPErrorOrRedirect({status: 0, statusText: 'abort'}, 'graph_view.php');
	assert.equal(state.location, undefined);
	assert.equal(state.aborted, 0);

	context.getPresentHTTPErrorOrRedirect({status: 200, statusText: 'parsererror'}, 'graph_view.php');
	assert.equal(state.location, 'graph_view.php');
	assert.equal(state.aborted, 1);
});

test('checkPasswordFinalize keeps the server response out of the markup', () => {
	let replacement;
	let confirmed = 0;
	const $ = (selector, attrs) => {
		if (selector === '<div>') return node(selector, attrs);
		if (selector === '#pass') return {replaceWith(item) { replacement = item; }};
		return {tooltip() {}};
	};

	const context = load(['cactiHtmlToText', 'checkPasswordFinalize'], {
		$,
		passwordValid: 'Valid &amp; strong',
		checkPasswordConfirm() { confirmed++; },
	});

	context.checkPasswordFinalize({}, '"><img src=x onerror=alert(1)>Too short');
	assert.equal(typeof replacement, 'object');
	assert.deepEqual(plain(replacement.attrs), {id: 'pass', style: 'float:left', 'class': 'fa fa-times badpassword', title: '">Too short'});

	context.checkPasswordFinalize({}, 'ok');
	assert.deepEqual(plain(replacement.attrs), {id: 'pass', style: 'float:left', 'class': 'fa fa-check goodpassword', title: 'Valid & strong'});
	assert.equal(confirmed, 2);
});
