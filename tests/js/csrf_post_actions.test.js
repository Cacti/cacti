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
const { layoutWindow, root } = require('./helpers/layout');

// Cuts one function out of a PHP page; the page's inline script is not a loadable file.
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

// A page on https://cacti.example whose CSRF token is the trusted one.
function page(t, url = 'https://cacti.example/cacti/', options = {}) {
	return layoutWindow(t, { url, globals: { csrfMagicToken: 'trusted-token' }, ...options });
}

for (const name of ['links.php', 'plugins.php']) {
	test(`${name} drag-and-drop sends the serialized order and trusted CSRF token in a POST body`, (t) => {
		const pageSource = fs.readFileSync(path.join(root, name), 'utf8');
		const callback = pageSource.match(/const request = cactiPreparePostRequest\([^\n]+\);\s*postUrl\(\{url: request\.url\}, request\.data\);/);
		assert.ok(callback, 'drag-and-drop must use the POST helper');
		const window = page(t);
		let sent;

		window.$.tableDnD = { serialize: () => 'dnd%5B%5D=2&dnd%5B%5D=1' };
		window.postUrl = (options, data) => { sent = { options, data }; };
		window.eval(callback[0]);

		assert.equal(sent.options.url, `/cacti/${name}`);
		const fields = new URLSearchParams(sent.data);
		assert.equal(fields.get('action'), 'ajax_dnd');
		assert.deepEqual(fields.getAll('dnd[]'), ['2', '1']);
		assert.equal(fields.get('__csrf_magic'), 'trusted-token');
	});
}

test('state-changing URL fields move into a same-origin POST body with the trusted token', (t) => {
	const request = page(t).cactiPreparePostRequestFromUrl('/cacti/cdef.php?action=item_remove&id=7&__csrf_magic=attacker');
	const fields = new URLSearchParams(request.data);

	assert.equal(request.url, '/cacti/cdef.php');
	assert.equal(fields.get('action'), 'item_remove');
	assert.equal(fields.get('id'), '7');
	assert.equal(fields.get('__csrf_magic'), 'trusted-token');
});

test('an explicit POST body cannot override the trusted token', (t) => {
	const request = page(t).cactiPreparePostRequest('/cacti/tree.php', 'action=tree_up&__csrf_magic=attacker&id=9');
	const fields = new URLSearchParams(request.data);

	assert.equal(fields.get('__csrf_magic'), 'trusted-token');
	assert.equal(fields.get('action'), 'tree_up');
	assert.equal(fields.get('id'), '9');
	assert.doesNotMatch(request.data, /&&/);
});

test('cross-origin targets are rejected before a token is exposed', (t) => {
	assert.throws(
		() => page(t).cactiPreparePostRequestFromUrl('https://attacker.example/delete?action=item_remove'),
		/different origin/,
	);
});

test('the state-action handler survives element-level unbind calls', (t) => {
	const window = page(t, 'https://cacti.example/cacti/host.php', { html: '<a class="cactiPostAction" href="host.php?action=item_remove&id=7">remove</a>' });
	const submitted = [];
	const link = window.document.querySelector('a.cactiPostAction');

	window.ajaxAnchors();
	window.submitPageUsingPost = (href) => submitted.push(href);
	window.$('a.cactiPostAction').off('click.cactiPostAction').off('click');

	assert.equal(link.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true })), false);
	assert.deepEqual(submitted, ['host.php?action=item_remove&id=7']);
});

test('plugins.php confirmation Continue navigates the page so repeated confirmations keep opening', () => {
	const pageSource = fs.readFileSync(path.join(root, 'plugins.php'), 'utf8');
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
test('a POST built from a URL carries the action in the body, not the URL', (t) => {
	const window = page(t);
	const request = window.cactiPreparePostRequest('/cacti/host.php?action=query_reload&id=3&host_id=9', {});
	const plain   = window.cactiPreparePostRequest('/cacti/host.php?action=query_add', 'host_id=9');

	assert.equal(request.url, '/cacti/host.php?id=3&host_id=9');
	assert.equal(request.data.action, 'query_reload');
	assert.equal(request.data.__csrf_magic, 'trusted-token');
	assert.equal(plain.url, '/cacti/host.php');
	assert.equal(new URLSearchParams(plain.data).get('action'), 'query_add');
	assert.equal(new URLSearchParams(plain.data).get('host_id'), '9');
});

test('an action already in the body wins over the one in the URL', (t) => {
	const moved = page(t).cactiMovePostActionToBody('/cacti/host_templates.php?action=edit&id=5', 'action=save&id=5');

	assert.equal(moved.url, '/cacti/host_templates.php?id=5');
	assert.equal(new URLSearchParams(moved.data).getAll('action').join(), 'save');
});

test('a URL without an action, on another origin, or with opaque data is left alone', (t) => {
	const { cactiMovePostActionToBody } = page(t);
	const formData = new (class FormDataLike { append() {} })();

	assert.deepEqual({...cactiMovePostActionToBody('/cacti/graph_view.php?rows=5', 'a=1')}, {url: '/cacti/graph_view.php?rows=5', data: 'a=1'});
	assert.equal(cactiMovePostActionToBody('https://other.example/x.php?action=save', 'a=1').url, 'https://other.example/x.php?action=save');

	const opaque = cactiMovePostActionToBody('/cacti/x.php?action=import', formData);
	assert.equal(opaque.url, '/cacti/x.php?action=import');
	assert.equal(opaque.data, formData);
});

test('the jQuery prefilter moves the action out of every urlencoded POST URL, plugins included', (t) => {
	const window = page(t, 'https://cacti.example/cacti/host.php');
	const sent = [];
	const urlencoded = 'application/x-www-form-urlencoded; charset=UTF-8';

	// The prefilter runs inside jQuery.ajax(): a transport that records what
	// would go on the wire shows the registered prefilter did its work.
	window.$.ajaxTransport('+*', (options) => ({
		send: (headers, complete) => { sent.push({ url: options.url, data: options.data }); complete(200, 'OK', { text: '' }); },
		abort: () => {},
	}));

	window.$.ajax({ type: 'post', url: 'plugins/thold/thold.php?action=save&id=4', data: '__csrf_magic=t', contentType: urlencoded });
	window.$.ajax({ type: 'GET', url: 'host.php?action=edit&id=4', contentType: urlencoded });
	window.$.ajax({ type: 'POST', url: 'api.php?action=save', data: '{}', contentType: 'application/json' });
	const [post, get, json] = sent;

	assert.equal(post.url, '/cacti/plugins/thold/thold.php?id=4');
	assert.equal(new URLSearchParams(post.data).get('action'), 'save');
	assert.equal(get.url, 'host.php?action=edit&id=4');
	assert.equal(json.url, 'api.php?action=save');
});

test('postUrl() records a URL without the POST-only action in history', (t) => {
	const window = page(t, 'https://cacti.example/cacti/rrdcheck.php');
	const calls = { posted: null, handled: null };
	const request = { done: (callback) => { callback('<div>ok</div>'); return request; }, fail: () => request };

	window.$.ajaxQ = { abortAll: () => {} };
	window.$.toast = () => ({ reset: () => {} });
	window.$.post = (url, data) => { calls.posted = { url, data }; return request; };
	Object.assign(window, {
		setCactiTabCookie: () => {},
		handleAjaxResponse: (html, options) => { calls.handled = options.url; },
		getPresentHTTPError: () => {},
	});

	window.postUrl({ url: 'rrdcheck.php?action=purge' }, { __csrf_magic: 't' });

	assert.equal(calls.posted.url, '/cacti/rrdcheck.php');
	assert.equal(calls.posted.data.action, 'purge');
	assert.equal(calls.handled, '/cacti/rrdcheck.php');
});

function refusedGetPage(t, current) {
	const calls = { assign: [], replace: [] };
	const window = page(t, current);

	window.$.ajaxQ = { abortAll: () => {} };
	// A navigation is recorded, not performed.
	Object.defineProperties(window.location, {
		assign: { value: (url) => calls.assign.push(url) },
		replace: { value: (url) => calls.replace.push(url) },
	});

	return { calls, window };
}

function refusal(status, allow) {
	return { status, getResponseHeader: (name) => (name === 'Allow' ? allow : null) };
}

test('a GET refused as POST-only loads the bare script instead of a blank page', (t) => {
	const h = refusedGetPage(t, 'https://cacti.example/cacti/host.php');

	assert.equal(h.window.cactiLoadRefusedGet(refusal(405, 'POST'), 'host.php?action=reindex&host_id=1&header=false'), true);
	assert.deepEqual(h.calls.assign, ['/cacti/host.php']);
});

test('a refused history entry is replaced, so Back does not return to it', (t) => {
	const h = refusedGetPage(t, 'https://cacti.example/cacti/tree.php?action=item_moveup&id=2');

	h.window.cactiLoadRefusedGet(refusal(405, 'POST'), 'https://cacti.example/cacti/tree.php?action=item_moveup&id=2&header=false&nostate=true');

	assert.deepEqual(h.calls.replace, ['/cacti/tree.php']);
	assert.deepEqual(h.calls.assign, []);
});

test('other failures and the bare script keep the error handling', (t) => {
	const h = refusedGetPage(t, 'https://cacti.example/cacti/host.php');
	const { cactiLoadRefusedGet } = h.window;

	assert.equal(cactiLoadRefusedGet(refusal(405, 'GET'), 'host.php?action=x'), false);
	assert.equal(cactiLoadRefusedGet(refusal(404, 'POST'), 'host.php?action=x'), false);
	assert.equal(cactiLoadRefusedGet(refusal(405, 'POST'), '/cacti/spikekill.php'), false);
	assert.equal(cactiLoadRefusedGet(refusal(405, 'POST'), 'https://other.example/x.php?action=x'), false);
	assert.deepEqual(h.calls.assign, []);
});

for (const json of [false, true]) {
	test(`loadUrl() hands a refused ${json ? 'JSON ' : ''}GET to the bare-script fallback before reporting an error`, (t) => {
		const h = refusedGetPage(t, 'https://cacti.example/cacti/host.php');
		const errors = [];
		const failing = (xhr) => {
			const request = { done: () => request, fail: (callback) => { callback(xhr); return request; } };

			return request;
		};
		let xhr = refusal(405, 'POST');

		Object.assign(h.window.$, { toast: () => ({ reset: () => {} }), get: () => failing(xhr), getJSON: () => failing(xhr) });
		Object.assign(h.window, {
			setCactiTabCookie: () => {},
			clearAllTimeouts: () => {},
			checkFormStatus: () => true,
			closeDateFilters: () => {},
			getPresentHTTPError: (response) => errors.push(response.status),
		});

		h.window.loadUrl({ url: 'host.php?action=edit&id=1', json });
		assert.deepEqual(h.calls.assign, ['/cacti/host.php']);
		assert.deepEqual(errors, []);

		xhr = refusal(500, 'POST');
		h.window.loadUrl({ url: 'host.php?action=edit&id=1', json });
		assert.deepEqual(h.calls.assign, ['/cacti/host.php']);
		assert.deepEqual(errors, [500]);
	});
}
