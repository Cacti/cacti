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

const settingsSource = fs.readFileSync(path.join(__dirname, '..', '..', 'settings.php'), 'utf8');

/* returns the source of the named JavaScript function from settings.php, unchanged */
function extractSettingsFunction(name) {
	const start = settingsSource.indexOf(`function ${name}(`);

	assert.notEqual(start, -1, `${name}() must exist`);

	let depth = 0;

	for (let offset = settingsSource.indexOf('{', start); offset < settingsSource.length; offset++) {
		if (settingsSource[offset] === '{') {
			depth++;
		} else if (settingsSource[offset] === '}' && --depth === 0) {
			return settingsSource.slice(start, offset + 1);
		}
	}

	throw new Error(`Unable to extract ${name}()`);
}

/* a jQuery stand-in that keeps the value of each field and whether each row is shown */
function formWith(values) {
	const shown = {};
	const $ = (selector) => ({
		val: () => values[selector.slice(1)],
		show: () => { shown[selector.slice(5)] = true; },
		hide: () => { shown[selector.slice(5)] = false; },
		toggle: (state) => { shown[selector.slice(5)] = state; },
	});

	return { $, shown };
}

function run(name, values) {
	const form = formWith(values);

	new Function('$', `${extractSettingsFunction(name)}; ${name}();`)(form.$);

	return form.shown;
}

test('the ping rows follow the Availability method and the Ping Type', () => {
	assert.deepEqual(run('initAvail', { availability_method: '7', ping_method: '2' }),
		{ ping_method: false, ping_port: false, ping_timeout: false, ping_retries: false });
	assert.deepEqual(run('initAvail', { availability_method: '1', ping_method: '1' }),
		{ ping_method: true, ping_port: false, ping_timeout: true, ping_retries: true });
	assert.deepEqual(run('initAvail', { availability_method: '3', ping_method: '3' }),
		{ ping_method: true, ping_port: true, ping_timeout: true, ping_retries: true });
});

test('the Syslog/Eventlog items are shown only when the log goes there', () => {
	assert.deepEqual(run('initLogDestination', { log_destination: '1' }), { poller_log: false });
	assert.deepEqual(run('initLogDestination', { log_destination: '2' }), { poller_log: true });
});
