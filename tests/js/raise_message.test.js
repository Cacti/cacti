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

const layoutSource = fs.readFileSync(
	path.join(__dirname, '..', '..', 'include', 'layout.js'),
	'utf8'
);

function extractFunction(name) {
	const start = layoutSource.indexOf(`function ${name}(`);

	assert.notEqual(start, -1, `${name}() must exist`);

	const bodyStart = layoutSource.indexOf('{', start);
	let depth = 0;

	for (let offset = bodyStart; offset < layoutSource.length; offset++) {
		if (layoutSource[offset] === '{') {
			depth++;
		} else if (layoutSource[offset] === '}') {
			depth--;

			if (depth === 0) {
				return layoutSource.slice(start, offset + 1);
			}
		}
	}

	throw new Error(`Unable to extract ${name}()`);
}

/* runs raiseMessage() with the given pending message and returns what was displayed and left pending */
function raise(pending) {
	const context = {
		MESSAGE_LEVEL_ERROR: 3,
		MESSAGE_LEVEL_MIXED: 4,
		errorReasonTitle: 'error title',
		errorOnPage: 'error header',
		mixedReasonTitle: 'mixed title',
		mixedOnPage: 'mixed header',
		sessionMessageTitle: 'title',
		sessionMessageSave: 'save',
		sessionMessage: pending,
		shown: [],
	};

	vm.createContext(context);
	vm.runInContext(`
		function displayMessages() {
			shown.push({ message: sessionMessage.message, level: sessionMessage.level, title: errorReasonTitle });
		}
		${extractFunction('raiseMessage')}
		raiseMessage('Save blocked', 'header', 'The Cron Interval must not be less than the Poller Interval.', MESSAGE_LEVEL_ERROR);
	`, context);

	return { shown: context.shown, pending: context.sessionMessage };
}

test('raiseMessage shows a message when none is pending', () => {
	const result = raise(null);

	assert.deepEqual(JSON.parse(JSON.stringify(result.shown)), [
		{ message: 'The Cron Interval must not be less than the Poller Interval.', level: 3, title: 'Save blocked' },
	]);
	assert.equal(result.pending, null);
});

test('raiseMessage leaves a pending message as it was', () => {
	const pending = { message: 'Save Successful.', level: 1 };
	const result = raise(pending);

	assert.equal(result.shown.length, 1);
	assert.equal(result.pending, pending);
	assert.deepEqual(pending, { message: 'Save Successful.', level: 1 });
});
