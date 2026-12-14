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

const root = path.join(__dirname, '..', '..');
const fontAwesome = fs.readFileSync(path.join(root, 'include', 'fa', 'css', 'all.css'), 'utf8');

test('the scroll to top link of every theme draws an icon Font Awesome has', () => {
	for (const theme of fs.readdirSync(path.join(root, 'include', 'themes'))) {
		const script = path.join(root, 'include', 'themes', theme, 'main.js');

		if (!fs.existsSync(script)) {
			continue;
		}

		const link = fs.readFileSync(script, 'utf8').match(/bottom_scroll_up[^>]*><i class="([^"]+)"/);

		if (link === null) {
			continue;
		}

		const icon = link[1].split(/\s+/).find((name) => name.startsWith('fa-'));

		assert.ok(fontAwesome.includes(`.${icon}:before`), `${theme} uses ${icon}, which Font Awesome 5 does not have`);
	}
});
