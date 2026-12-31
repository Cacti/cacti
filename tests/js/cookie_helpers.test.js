/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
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
const { layoutWindow } = require('./helpers/layout');

// Cuts one function out of a theme script; themes are not loaded by the shared loader.
function extractFunction(source, name) {
	const start = source.indexOf(`function ${name}(`);
	assert.notEqual(start, -1, `${name}() must exist`);

	const bodyStart = source.indexOf('{', start);
	let depth = 0;

	for (let offset = bodyStart; offset < source.length; offset++) {
		if (source[offset] === '{') {
			depth++;
		} else if (source[offset] === '}') {
			depth--;

			if (depth === 0) {
				return source.slice(start, offset + 1);
			}
		}
	}

	throw new Error(`Unable to extract ${name}()`);
}

const themeSource = fs.readFileSync(path.join(__dirname, '..', '..', 'include', 'themes', 'midwinter', 'main.js'), 'utf8');

// The cookie string each write to document.cookie sends, in order.
function recordCookies(window) {
	const writes = [];

	Object.defineProperty(window.document, 'cookie', { set: (value) => writes.push(value), get: () => '' });

	return writes;
}

test('tab cookie is transient scoped and secure on HTTPS', (t) => {
	for (const protocol of ['http:', 'https:']) {
		const window = layoutWindow(t, { url: `${protocol}//cacti.example/cacti/index.php` });
		const writes = recordCookies(window);

		window.sessionStorage.tab = 'tab-7';
		window.setCactiTabCookie();

		assert.equal(writes.length, 1);
		assert.match(writes[0], /^CactiTab=tab-7; Max-Age: -1;/);
		assert.match(writes[0], / Path=\/cacti\/$/);
		assert.match(writes[0], protocol === 'https:' ? /SameSite=None; Secure;/ : /SameSite=Strict;/);
	}
});

test('timezone cookies are transient strict scoped and HTTPS-only secure', (t) => {
	for (const protocol of ['http:', 'https:']) {
		const window = layoutWindow(t, { url: `${protocol}//cacti.example/cacti/index.php` });
		const writes = recordCookies(window);

		window.setZoneInfo();

		assert.equal(writes.length, 2);
		for (const cookie of writes) {
			assert.match(cookie, /Max-Age: -1; path=\/cacti\/; SameSite=Strict;/);
			assert.equal(cookie.endsWith(' Secure;'), protocol === 'https:');
		}
	}
});

test('theme cookie uses the configured path lifetime and transport security', () => {
	const calls = [];
	const jquery = { cookie: (...args) => { calls.push(args); return args.length === 1 ? 'dark' : undefined; } };
	const context = { $: jquery, urlPath: '/cacti/', window: { location: { protocol: 'https:' } } };

	vm.runInNewContext(`${extractFunction(themeSource, 'setCookieValue')}\n${extractFunction(themeSource, 'getCookieValue')}`, context);
	context.setCookieValue('CactiColorMode', 'dark');

	assert.equal(calls[0][0], 'CactiColorMode');
	assert.equal(calls[0][1], 'dark');
	assert.equal(calls[0][2].expires, 365);
	assert.equal(calls[0][2].path, '/cacti/;SameSite=Lax');
	assert.equal(calls[0][2].secure, true);
	assert.equal(context.getCookieValue('CactiColorMode'), 'dark');
});
