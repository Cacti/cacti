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
 * Runs the real loadUrl() from include/layout.js (through the shared loader)
 * with the Clear User Settings and Reset handlers from auth_profile.php, and checks what reaches the wire:
 * both must send a same-origin POST carrying the trusted CSRF token.
 */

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

const profile = fs.readFileSync(path.join(root, 'auth_profile.php'), 'utf8');

// Browser boundary: jQuery records the requests it would send; nothing else is faked.
function browser(t) {
	const sent = [];
	const pending = { done: () => pending, fail: () => pending };
	const window = layoutWindow(t, {
		url: 'https://cacti.example/cacti/auth_profile.php?action=edit',
		globals: { csrfMagicToken: 'trusted-token', currentTab: 'general' },
	});

	Object.assign(window.$, {
		post: (url, data) => { sent.push({ method: 'POST', url, data }); return pending; },
		get: (url) => { sent.push({ method: 'GET', url }); return pending; },
		getJSON: (url) => { sent.push({ method: 'GET', url }); return pending; },
		toast: () => ({ reset: () => {} }),
		ajaxQ: { abortAll: () => {} },
	});
	Object.assign(window, {
		setCactiTabCookie: () => {},
		clearAllTimeouts: () => {},
		checkFormStatus: () => true,
		closeDateFilters: () => {},
	});

	return { window, sent };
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

test('Clear User Settings sends a POST carrying the CSRF token', (t) => {
	const { window, sent } = browser(t);

	window.eval(`${extractFunction(profile, 'clearUserSettings')}\nclearUserSettings();`);

	assertTokenPost(sent, 'clear_user_settings');
});

test('resetting one setting sends a POST carrying the CSRF token', (t) => {
	const { window, sent } = browser(t);
	const handler = profile.match(/(var resetOptions = \{[\s\S]*?loadUrl\(resetOptions\);)/);
	assert.ok(handler, 'the reset handler must build its request with loadUrl()');

	window.eval(`var id = 'default_view_mode';\n${handler[1]}`);

	assert.equal(assertTokenPost(sent, 'reset_default').get('name'), 'default_view_mode');
});
