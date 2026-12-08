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

/* The date filter shows server time. 12:00 on a UTC server is this epoch. */
const serverNoon = Date.UTC(2026, 11, 8, 12, 0) / 1000;
const filterText = '2026-12-08 12:00';

function inBrowserZone(zone, callback) {
	const original = process.env.TZ;

	process.env.TZ = zone;

	try {
		/* A new context so Date picks up the zone set above. */
		const context = vm.createContext({});

		vm.runInContext(
			`${extractFunction(source, 'getTimestampFromDate')}\n${extractFunction(source, 'getGraphFilterTimestamp')}`,
			context
		);

		return callback(context);
	} finally {
		if (original === undefined) {
			delete process.env.TZ;
		} else {
			process.env.TZ = original;
		}
	}
}

for (const zone of ['UTC', 'America/New_York', 'Asia/Kolkata']) {
	test(`the server epoch is used as it is in a ${zone} browser`, () => {
		inBrowserZone(zone, (context) => {
			assert.equal(context.getGraphFilterTimestamp(serverNoon, filterText), serverNoon);
			assert.equal(context.getGraphFilterTimestamp(String(serverNoon), filterText), serverNoon);
		});
	});
}

test('reading the filter text alone moves the range in a browser west of the server', () => {
	inBrowserZone('America/New_York', (context) => {
		assert.equal(context.getTimestampFromDate(filterText) - serverNoon, 5 * 3600);
	});
});

test('the filter text is read when the page has no usable server epoch', () => {
	inBrowserZone('UTC', (context) => {
		/* get_current_graph_start() prints a negative offset before a timespan is chosen */
		for (const missing of [undefined, null, '', -86400, '-86400']) {
			assert.equal(context.getGraphFilterTimestamp(missing, filterText), serverNoon);
		}
	});
});

test('graph lists and their links take the range from the server epoch', () => {
	const initializeGraphs = extractFunction(source, 'initializeGraphs');

	assert.match(initializeGraphs, /var timestampDate1 = getGraphFilterTimestamp\(window\.graph_start, \$\('#date1'\)\.val\(\)\);/);
	assert.match(initializeGraphs, /var timestampDate2 = getGraphFilterTimestamp\(window\.graph_end, \$\('#date2'\)\.val\(\)\);/);
	assert.doesNotMatch(initializeGraphs, /getTimestampFromDate\(/);
});
