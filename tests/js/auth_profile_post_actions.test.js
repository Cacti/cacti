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


/*
 * Runs the real loadUrl() from include/layout.js with the Clear User Settings
 * and Reset handlers from auth_profile.php, and checks what reaches the wire:
 * both must send a same-origin POST carrying the trusted CSRF token.
 */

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

const root = path.join(__dirname, '..', '..');
const layout = fs.readFileSync(path.join(root, 'include', 'layout.js'), 'utf8');
const profile = fs.readFileSync(path.join(root, 'auth_profile.php'), 'utf8');

// Browser boundary: jQuery records the requests it would send; nothing else is faked.
function browser() {
	const sent = [];
	const pending = {done: () => pending, fail: () => pending};
	const element = {empty: () => element, remove: () => element, blur: () => element, attr: () => undefined};
	const $ = () => element;

	Object.assign($, {
		post: (url, data) => { sent.push({method: 'POST', url, data}); return pending; },
		get: (url) => { sent.push({method: 'GET', url}); return pending; },
		getJSON: (url) => { sent.push({method: 'GET', url}); return pending; },
		extend: (target, value) => Object.assign(target, value),
		param: (fields) => new URLSearchParams(fields.map(({name, value}) => [name, value])).toString(),
		toast: () => ({reset: () => {}}),
		ajaxQ: {abortAll: () => {}},
	});

	const context = {
		URL,
		URLSearchParams,
		$,
		csrfMagicToken: 'trusted-token',
		window: {location: {href: 'https://cacti.example/cacti/auth_profile.php?action=edit', origin: 'https://cacti.example'}},
		basename: (value) => value.split('/').pop(),
		setCactiTabCookie: () => {},
		clearAllTimeouts: () => {},
		checkFormStatus: () => true,
		closeDateFilters: () => {},
		currentTab: 'general',
		sent,
	};

	vm.runInNewContext(['loadUrl', 'cactiIsSameOrigin', 'sanitizeAjaxOptions', 'cactiIsPostActionUrl', 'cactiPreparePostRequest', 'cactiPreparePostRequestFromUrl', 'cactiParseUrl', 'cactiSameOriginPath', 'cactiIsViewAction', 'cactiMovePostActionToBody']
		.map((name) => extractFunction(layout, name)).join('\n'), context);

	return context;
}

function assertTokenPost(sent, action) {
	assert.equal(sent.length, 1);
	assert.equal(sent[0].method, 'POST');
	assert.equal(sent[0].url, '/cacti/auth_profile.php');

	const fields = new URLSearchParams(sent[0].data);
	assert.equal(fields.get('action'), action);
	assert.equal(fields.get('__csrf_magic'), 'trusted-token');

	return fields;
}

test('Clear User Settings sends a POST carrying the CSRF token', () => {
	const context = browser();

	vm.runInNewContext(`${extractFunction(profile, 'clearUserSettings')}\nclearUserSettings();`, context);

	assertTokenPost(context.sent, 'clear_user_settings');
});

test('resetting one setting sends a POST carrying the CSRF token', () => {
	const context = browser();
	const handler = profile.match(/(var resetOptions = \{[\s\S]*?loadUrl\(resetOptions\);)/);
	assert.ok(handler, 'the reset handler must build its request with loadUrl()');

	vm.runInNewContext(`var id = 'default_view_mode';\n${handler[1]}`, context);

	assert.equal(assertTokenPost(context.sent, 'reset_default').get('name'), 'default_view_mode');
});
