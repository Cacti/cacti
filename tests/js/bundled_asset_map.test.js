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

// A package pinned in package.json that build/sync-js.mjs never copies cannot
// be caught by regenerating and diffing include/js: nothing is regenerated, so
// Dependabot bumps would never reach the committed file.
test('every dependency in package.json has an entry in the sync map', async () => {
	const { assetMap } = await import(path.join(root, 'build', 'sync-js.mjs'));
	const manifest = JSON.parse(fs.readFileSync(path.join(root, 'package.json'), 'utf8'));
	const sources = Object.keys(assetMap);

	for (const name of Object.keys(manifest.dependencies)) {
		assert.ok(
			sources.some((source) => source.startsWith(`node_modules/${name}/`)),
			`${name} is declared in package.json but build/sync-js.mjs never copies it into include/js`
		);
	}
});

test('every sync map entry names a declared dependency and a tracked destination', async () => {
	const { assetMap } = await import(path.join(root, 'build', 'sync-js.mjs'));
	const manifest = JSON.parse(fs.readFileSync(path.join(root, 'package.json'), 'utf8'));
	const names = Object.keys(manifest.dependencies);

	for (const [source, destination] of Object.entries(assetMap)) {
		assert.ok(
			names.some((name) => source.startsWith(`node_modules/${name}/`)),
			`${source} is synced but its package is not declared in package.json`
		);
		assert.ok(fs.existsSync(path.join(root, destination)), `${destination} must be committed`);
	}
});
