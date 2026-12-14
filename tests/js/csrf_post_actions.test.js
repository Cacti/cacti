/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

function extractFunction(source, name) {
	const start = source.indexOf(`function ${name}(`);
	assert.notEqual(start, -1, `${name}() must exist`);
	const bodyStart = source.indexOf('{', start);
	let depth = 0;

	for (let offset = bodyStart; offset < source.length; offset++) {
		if (source[offset] === '{') depth++;
		if (source[offset] === '}' && --depth === 0) return source.slice(start, offset + 1);
	}

	throw new Error(`Unable to extract ${name}()`);
}

const source = fs.readFileSync(path.join(__dirname, '..', '..', 'include', 'layout.js'), 'utf8');
const context = {
	URL,
	URLSearchParams,
	csrfMagicToken: 'trusted-token',
	window: {location: {href: 'https://cacti.example/cacti/', origin: 'https://cacti.example'}},
	$: {
		extend: (target, sourceValue) => Object.assign(target, sourceValue),
		isPlainObject: (value) => value !== null && typeof value === 'object' && Object.getPrototypeOf(value).constructor.name === 'Object',
		param: (fields) => new URLSearchParams(fields.map(({name, value}) => [name, value])).toString(),
	},
};

// The helpers cactiMovePostActionToBody() calls.
const postHelpers = ['cactiParseUrl', 'cactiSameOriginPath', 'cactiIsViewAction', 'cactiMovePostActionToBody'];

vm.runInNewContext(['cactiPreparePostRequest', 'cactiPreparePostRequestFromUrl', ...postHelpers].map((name) => extractFunction(source, name)).join('\n'), context);

for (const page of ['links.php', 'plugins.php']) {
	test(`${page} drag-and-drop sends the serialized order and trusted CSRF token in a POST body`, () => {
		const pageSource = fs.readFileSync(path.join(__dirname, '..', '..', page), 'utf8');
		const callback = pageSource.match(/const request = cactiPreparePostRequest\([^\n]+\);\s*postUrl\(\{url: request\.url\}, request\.data\);/);
		assert.ok(callback, 'drag-and-drop must use the POST helper');
		let sent;
		const callbackContext = {...context,
			$: {...context.$, tableDnD: {serialize: () => 'dnd%5B%5D=2&dnd%5B%5D=1'}},
			postUrl: (options, data) => { sent = {options, data}; },
		};
		vm.runInNewContext(callback[0], callbackContext);
		assert.equal(sent.options.url, `/cacti/${page}`);
		const fields = new URLSearchParams(sent.data);
		assert.equal(fields.get('action'), 'ajax_dnd');
		assert.deepEqual(fields.getAll('dnd[]'), ['2', '1']);
		assert.equal(fields.get('__csrf_magic'), 'trusted-token');
	});
}

test('state-changing URL fields move into a same-origin POST body with the trusted token', () => {
	const request = context.cactiPreparePostRequestFromUrl('/cacti/cdef.php?action=item_remove&id=7&__csrf_magic=attacker');
	const fields = new URLSearchParams(request.data);

	assert.equal(request.url, '/cacti/cdef.php');
	assert.equal(fields.get('action'), 'item_remove');
	assert.equal(fields.get('id'), '7');
	assert.equal(fields.get('__csrf_magic'), 'trusted-token');
});

test('an explicit POST body cannot override the trusted token', () => {
	const request = context.cactiPreparePostRequest('/cacti/tree.php', 'action=tree_up&__csrf_magic=attacker&id=9');
	const fields = new URLSearchParams(request.data);

	assert.equal(fields.get('__csrf_magic'), 'trusted-token');
	assert.equal(fields.get('action'), 'tree_up');
	assert.equal(fields.get('id'), '9');
	assert.doesNotMatch(request.data, /&&/);
});

test('cross-origin targets are rejected before a token is exposed', () => {
	assert.throws(
		() => context.cactiPreparePostRequestFromUrl('https://attacker.example/delete?action=item_remove'),
		/different origin/,
	);
});

test('the state-action handler survives element-level unbind calls', () => {
	assert.match(source, /\$\(document\)\.rebind\('click\.cactiPostAction', 'a\.cactiPostAction'/);
	assert.doesNotMatch(source, /\$\('a\.cactiPostAction'\)\.off\('click\.cactiPostAction'/);
});

test('plugins.php confirmation Continue navigates the page so repeated confirmations keep opening', () => {
	const pageSource = fs.readFileSync(path.join(__dirname, '..', '..', 'plugins.php'), 'utf8');
	const dialog = extractFunction(pageSource, 'displayDialog');

	// Without an inline #dialogForm the Continue button must navigate the whole
	// page via submitPageUsingPost(). An Ajax loadUrl()/postUrl() here leaves the
	// jQuery UI dialog detached under <body>, so the second confirmation's
	// remove().append() builds into a detached node and never opens.
	assert.match(dialog, /else\s*\{[^}]*submitPageUsingPost\(url\);/);
	assert.doesNotMatch(dialog, /else\s*\{\s*(?:loadUrl|postUrl)\(/);
});


/*
 * A POST keeps its query string in REQUEST_URI, and postUrl() records its URL in
 * history. A CSRF timeout redirect or a reload then sends an action left in the
 * URL as a GET, which the POST guard answers with an empty 405: a blank page.
 */
test('a POST built from a URL carries the action in the body, not the URL', () => {
	const request = context.cactiPreparePostRequest('/cacti/host.php?action=query_reload&id=3&host_id=9', {});
	const plain   = context.cactiPreparePostRequest('/cacti/host.php?action=query_add', 'host_id=9');

	assert.equal(request.url, '/cacti/host.php?id=3&host_id=9');
	assert.equal(request.data.action, 'query_reload');
	assert.equal(request.data.__csrf_magic, 'trusted-token');
	assert.equal(plain.url, '/cacti/host.php');
	assert.equal(new URLSearchParams(plain.data).get('action'), 'query_add');
	assert.equal(new URLSearchParams(plain.data).get('host_id'), '9');
});

test('an action already in the body wins over the one in the URL', () => {
	const moved = context.cactiMovePostActionToBody('/cacti/host_templates.php?action=edit&id=5', 'action=save&id=5');

	assert.equal(moved.url, '/cacti/host_templates.php?id=5');
	assert.equal(new URLSearchParams(moved.data).getAll('action').join(), 'save');
});

test('a URL without an action, on another origin, or with opaque data is left alone', () => {
	const formData = new (class FormDataLike { append() {} })();

	assert.deepEqual({...context.cactiMovePostActionToBody('/cacti/graph_view.php?rows=5', 'a=1')}, {url: '/cacti/graph_view.php?rows=5', data: 'a=1'});
	assert.equal(context.cactiMovePostActionToBody('https://other.example/x.php?action=save', 'a=1').url, 'https://other.example/x.php?action=save');

	const opaque = context.cactiMovePostActionToBody('/cacti/x.php?action=import', formData);
	assert.equal(opaque.url, '/cacti/x.php?action=import');
	assert.equal(opaque.data, formData);
});

function prefilterHarness() {
	assert.match(source, /^\$\.ajaxPrefilter\(cactiPostActionPrefilter\);$/m, 'the POST prefilter must be registered');
	const ctx = {
		URL,
		URLSearchParams,
		window: {location: {href: 'https://cacti.example/cacti/host.php', origin: 'https://cacti.example'}},
		$: {
			extend: (target, sourceValue) => Object.assign(target, sourceValue),
			isPlainObject: (value) => value !== null && typeof value === 'object' && Object.getPrototypeOf(value).constructor.name === 'Object',
		},
	};

	vm.runInNewContext([...postHelpers, 'cactiPostActionPrefilter'].map((name) => extractFunction(source, name)).join('\n'), ctx);

	return ctx.cactiPostActionPrefilter;
}

test('the jQuery prefilter moves the action out of every urlencoded POST URL, plugins included', () => {
	const prefilter = prefilterHarness();
	const post = {type: 'post', url: 'plugins/thold/thold.php?action=save&id=4', data: '__csrf_magic=t', contentType: 'application/x-www-form-urlencoded; charset=UTF-8'};
	const get  = {type: 'GET', url: 'host.php?action=edit&id=4', contentType: 'application/x-www-form-urlencoded; charset=UTF-8'};
	const json = {type: 'POST', url: 'api.php?action=save', data: '{}', contentType: 'application/json'};

	prefilter(post);
	prefilter(get);
	prefilter(json);

	assert.equal(post.url, '/cacti/plugins/thold/thold.php?id=4');
	assert.equal(new URLSearchParams(post.data).get('action'), 'save');
	assert.equal(get.url, 'host.php?action=edit&id=4');
	assert.equal(json.url, 'api.php?action=save');
});

test('postUrl() records a URL without the POST-only action in history', () => {
	const calls = {posted: null, handled: null};
	const request = {done: (cb) => { cb('<div>ok</div>'); return request; }, fail: () => request};
	const $ = () => ({});
	$.extend = (target, sourceValue) => Object.assign(target, sourceValue);
	$.isPlainObject = (value) => value !== null && typeof value === 'object' && Object.getPrototypeOf(value).constructor.name === 'Object';
	$.ajaxQ = {abortAll: () => {}};
	$.toast = () => ({reset: () => {}});
	$.post = (url, data) => { calls.posted = {url, data}; return request; };
	const ctx = {
		URL,
		URLSearchParams,
		$,
		window: {location: {href: 'https://cacti.example/cacti/rrdcheck.php', origin: 'https://cacti.example'}},
		cactiIsSameOrigin: () => true,
		setCactiTabCookie: () => {},
		sanitizeAjaxOptions: (options) => Object.assign({funcStart: ''}, options),
		handleAjaxResponse: (html, options) => { calls.handled = options.url; },
		getPresentHTTPError: () => {},
	};

	vm.runInNewContext([...postHelpers, 'postUrl'].map((name) => extractFunction(source, name)).join('\n'), ctx);
	ctx.postUrl({url: 'rrdcheck.php?action=purge'}, {__csrf_magic: 't'});

	assert.equal(calls.posted.url, '/cacti/rrdcheck.php');
	assert.equal(calls.posted.data.action, 'purge');
	assert.equal(calls.handled, '/cacti/rrdcheck.php');
});

function refusedGetHarness(current) {
	const calls = {assign: [], replace: []};
	const ctx = {
		URL,
		URLSearchParams,
		window: {location: {
			href: current,
			pathname: new URL(current).pathname,
			search: new URL(current).search,
			origin: 'https://cacti.example',
			assign: (url) => calls.assign.push(url),
			replace: (url) => calls.replace.push(url),
		}},
		$: {ajaxQ: {abortAll: () => {}}},
	};

	vm.runInNewContext(['cactiParseUrl', 'cactiSameOriginPath', 'cactiHistoryQuery', 'cactiLoadRefusedGet'].map((name) => extractFunction(source, name)).join('\n'), ctx);

	return {calls, ctx};
}

function refusal(status, allow) {
	return {status, getResponseHeader: (name) => (name === 'Allow' ? allow : null)};
}

test('a GET refused as POST-only loads the bare script instead of a blank page', () => {
	const h = refusedGetHarness('https://cacti.example/cacti/host.php');

	assert.equal(h.ctx.cactiLoadRefusedGet(refusal(405, 'POST'), 'host.php?action=reindex&host_id=1&header=false'), true);
	assert.deepEqual(h.calls.assign, ['/cacti/host.php']);
});

test('a refused history entry is replaced, so Back does not return to it', () => {
	const h = refusedGetHarness('https://cacti.example/cacti/tree.php?action=item_moveup&id=2');

	h.ctx.cactiLoadRefusedGet(refusal(405, 'POST'), 'https://cacti.example/cacti/tree.php?action=item_moveup&id=2&header=false&nostate=true');

	assert.deepEqual(h.calls.replace, ['/cacti/tree.php']);
	assert.deepEqual(h.calls.assign, []);
});

test('other failures and the bare script keep the error handling', () => {
	const h = refusedGetHarness('https://cacti.example/cacti/host.php');

	assert.equal(h.ctx.cactiLoadRefusedGet(refusal(405, 'GET'), 'host.php?action=x'), false);
	assert.equal(h.ctx.cactiLoadRefusedGet(refusal(404, 'POST'), 'host.php?action=x'), false);
	assert.equal(h.ctx.cactiLoadRefusedGet(refusal(405, 'POST'), '/cacti/spikekill.php'), false);
	assert.equal(h.ctx.cactiLoadRefusedGet(refusal(405, 'POST'), 'https://other.example/x.php?action=x'), false);
	assert.deepEqual(h.calls.assign, []);
});

test('loadUrl() hands a refused GET to the bare-script fallback before reporting an error', () => {
	const loader = extractFunction(source, 'loadUrl');

	assert.equal((loader.match(/cactiLoadRefusedGet\(html, options\.url\)/g) || []).length, 2);
});
