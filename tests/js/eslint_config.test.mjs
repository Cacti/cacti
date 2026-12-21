/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
// The ESLint rules for Cacti's own browser scripts: names must be declared,
// globals must be intended, and the recorded backlog must not grow.
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { dirname, resolve } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { ESLint } from 'eslint';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const eslint = new ESLint({ cwd: root });

async function problems(code, filePath = 'include/fixture.js') {
	const [result] = await eslint.lintText(code, { filePath: resolve(root, filePath) });

	return result.messages.map(message => `${message.ruleId}: ${message.message}`);
}

test('a variable assigned without a declaration is reported', async () => {
	const found = await problems('/* exported resize */\nfunction resize() {\n\tratio = 2;\n\treturn ratio;\n}\n');

	assert.ok(found.some(message => message.startsWith("no-undef: 'ratio' is not defined")), found.join('\n'));
});

test('a new top-level function must be marked as exported', async () => {
	assert.deepEqual(await problems('/* exported shown */\nfunction shown() {\n\treturn 1;\n}\n'), []);

	const found = await problems('function hidden() {\n\treturn 1;\n}\n');

	assert.ok(found.some(message => message.startsWith('no-implicit-globals:')), found.join('\n'));
});

test('an unused local variable is reported', async () => {
	const found = await problems('/* exported run */\nfunction run() {\n\tvar unused = 1;\n}\n');

	assert.deepEqual(found, ["no-unused-vars: 'unused' is assigned a value but never used."]);
});

test('jQuery, the vendored libraries and the globals Cacti pages define are known', async () => {
	const code = [
		'/* exported useGlobals */',
		'function useGlobals() {',
		'\t$(document).trigger(jQuery.Event("ready"));',
		'\tDOMPurify.sanitize(csrfMagicToken + urlPath + sessionMessageTitle);',
		'\tPace.restart();',
		'\tStorages.localStorage.get(searchPlaceholder);',
		'\tPopupError(errorReasonTitle, errorOnPage);',
		'\trefreshPage = previousPage;',
		'\treturn window.location.href;',
		'}',
		'',
	].join('\n');

	assert.deepEqual(await problems(code), []);
});

test('a string or setting a page defines cannot be overwritten, but page state can', async () => {
	const found = await problems('/* exported reset */\nfunction reset() {\n\tcsrfMagicToken = \'\';\n\trefreshPage = previousPage;\n}\n');

	assert.deepEqual(found, [
		"no-global-assign: Read-only global 'csrfMagicToken' should not be modified.",
		'no-implicit-globals: Unexpected assignment to read-only global variable.',
	]);
});

test('a script may use the functions the other Cacti scripts define', async () => {
	const code = '/* exported stop */\nfunction stop() {\n\tstopRealtime();\n\treturn tuneFilter;\n}\n';

	assert.deepEqual(await problems(code, 'include/realtime.js'), []);
});

test('files under include/js/cacti are linted as ES modules', async () => {
	const found = await problems('export function size(height) {\n\treturn height - 2;\n}\n', 'include/js/cacti/fixture.js');

	assert.deepEqual(found, []);
	assert.equal(await eslint.isPathIgnored(resolve(root, 'include/js/jquery.js')), true);
});

test('the existing scripts pass with the recorded backlog and no unused suppressions', () => {
	const run = spawnSync('npm', ['run', '--silent', 'lint:js'], { cwd: root, encoding: 'utf8' });

	assert.equal(run.status, 0, run.stdout + run.stderr);
});
