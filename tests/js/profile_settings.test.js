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

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const profileSource = fs.readFileSync(path.join(__dirname, '..', '..', 'auth_profile.php'), 'utf8');

/* returns the source of the named JavaScript function from auth_profile.php, unchanged */
function extractProfileFunction(name) {
	const start = profileSource.indexOf(`function ${name}(`);

	assert.notEqual(start, -1, `${name}() must exist`);

	let depth = 0;

	for (let offset = profileSource.indexOf('{', start); offset < profileSource.length; offset++) {
		if (profileSource[offset] === '{') {
			depth++;
		} else if (profileSource[offset] === '}' && --depth === 0) {
			return profileSource.slice(start, offset + 1);
		}
	}

	throw new Error(`Unable to extract ${name}()`);
}

test('Clear User Settings names the tab the server clears', () => {
	const posts = [];
	const $ = (selector) => ({ blur() {} });

	$.post = (url, data, done) => {
		posts.push({ url, data });
	};

	const clearUserSettings = new Function('$', 'csrfMagicToken', 'currentTab', 'document',
		`${extractProfileFunction('clearUserSettings')}; return clearUserSettings;`)($, 'token', 'general', {});

	clearUserSettings();

	assert.equal(posts.length, 1);
	assert.equal(posts[0].url, 'auth_profile.php?action=clear_user_settings');
	assert.deepEqual(posts[0].data, { __csrf_magic: 'token', tab: 'general' });
});
