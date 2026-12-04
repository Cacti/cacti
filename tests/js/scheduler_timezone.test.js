/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const source = fs.readFileSync(
	path.join(__dirname, '..', '..', 'lib', 'api_scheduler.php'),
	'utf8'
);

/*
 * Issue #7385: start_at is stored as server wall time, so the timepicker's Now
 * action must use the server offset rather than the browser's.
 */
test('the scheduler start_at picker receives the current server offset (#7385)', () => {
	const picker = source.match(/\$\('#start_at'\)\.datetimepicker\(\{[\s\S]*?\}\);/);

	assert.notEqual(picker, null, 'start_at datetimepicker configuration must exist');
	assert.match(
		picker[0],
		/timezone\s*:\s*<\?php\s+print\s+intval\s*\(\s*date\s*\(\s*'Z'\s*\)\s*\/\s*60\s*\)\s*;\s*\?>\s*,/
	);
});