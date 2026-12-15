/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 | Licensed under the GNU General Public License, version 2 or later.     |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const root = path.join(__dirname, '..', '..');
const header = fs.readFileSync(path.join(root, 'lib', 'html.php'), 'utf8');

// Page scripts call these plugins from their ready handlers, which can run
// before an async script has loaded; a TypeError there also stops the rest of
// the handler, such as the delete dialog of the CDEF items.
for (const [file, plugin, page] of [
	['jquery.tablednd.js', 'tableDnD', 'cdef.php'],
	['jquery.zoom.js', 'zoom', 'graph.php'],
	['jquery.colorpicker.js', 'colorpicker', 'color.php']
]) {
	test(`${file} loads before the page scripts that call ${plugin}()`, () => {
		const include = header.match(new RegExp(`get_md5_include_js\\('include/js/${file.replace(/\./g, '\\.')}'([^)]*)\\)`));

		assert.ok(include, `${file} must be included by the page header`);
		assert.equal(include[1].trim(), '', `${file} must not be loaded async`);
		assert.match(fs.readFileSync(path.join(root, page), 'utf8'), new RegExp(`\\.${plugin}\\(`));
	});
}
