/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
'use strict';

// The shared loader runs the real include/layout.js, so a test exercises the
// file a browser loads and coverage maps to its own lines.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const { layoutWindow } = require('./helpers/layout');

const layout = path.resolve(__dirname, '../../include/layout.js');

test('the real layout.js loads with its libraries and defines its functions', (t) => {
	const window = layoutWindow(t);

	assert.equal(typeof window.jQuery.fn.rebind, 'function');
	assert.equal(window.escapeString('<b>'), '&lt;b&gt;');
});

test('an error inside a layout.js function points at its real line', (t) => {
	const window = layoutWindow(t);
	const line = fs.readFileSync(layout, 'utf8').split('\n').findIndex((text) => text.startsWith('function escapeString(')) + 1;
	const value = { toString() { throw new Error('probe'); } };

	assert.ok(line > 0);
	assert.throws(() => window.escapeString(value), (error) => {
		const frame = error.stack.split('\n').find((text) => text.includes(layout));

		assert.ok(frame, error.stack);
		assert.ok(Number(frame.match(/:(\d+):\d+\)?$/)[1]) >= line, frame);

		return true;
	});
});

test('page globals are set before the script runs, and each window is separate', (t) => {
	const first = layoutWindow(t, { globals: { urlPath: '/monitor/' } });
	const second = layoutWindow(t);

	assert.equal(first.graphPage, '/monitor/graph_view.php');
	assert.equal(second.graphPage, '/cacti/graph_view.php');
	first.myRefresh = 'changed';
	assert.notEqual(second.myRefresh, 'changed');
});

test('markup given to the loader is in the document the script sees', (t) => {
	const window = layoutWindow(t, { html: '<table id="t"><tr><th>a</th></tr></table>' });

	assert.equal(window.$('#t th').length, 1);
});

test('a jQuery set built from an array of elements holds exactly those elements', (t) => {
	const window = layoutWindow(t, { html: '<p id="a"></p><p id="b"></p>' });
	const set = window.$([window.document.getElementById('a'), window.document.getElementById('b')]);

	assert.equal(set.length, 2);
	assert.deepEqual([...set].map((element) => element.id), ['a', 'b']);
});
