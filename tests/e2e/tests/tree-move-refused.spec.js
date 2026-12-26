/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
'use strict';

// A tree move the server refuses with 409 (#10095) leaves the dropped node where
// the user put it, so the editor reloads the tree from the stored order instead
// of keeping a position that was never saved. A move the server accepts only
// reloads the dropped node's parent. The checked-in handler runs in Chromium.
const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '../../..');
require('./fixture-coverage').collectCoverage(test);

const origin = 'http://cacti-fixture';

// The move_node.jstree handler of tree.php, keeping its line numbers so coverage
// maps back to the page. Only the line that attaches it and the line that closes
// it are rewritten; every line between them is the production source.
function moveHandlerSource() {
	const lines = fs.readFileSync(path.join(root, 'tree.php'), 'utf8').split('\n');
	const first = lines.findIndex(line => line.includes(".on('move_node.jstree', function (e, data) {"));
	expect(first).toBeGreaterThan(-1);
	const last = lines.findIndex((line, index) => index > first && /^\t+\}\)$/.test(line) && line.search(/\S/) === lines[first].search(/\S/));
	expect(last).toBeGreaterThan(first);
	const body = lines.slice(first, last + 1);
	body[0] = body[0].replace(".on('move_node.jstree', ", 'window.moveNode = ');
	body[body.length - 1] = body[body.length - 1].replace(/\)$/, ';');
	expect(body.join('\n')).not.toContain('<?php');

	return '\n'.repeat(first) + body.join('\n') + '\n//# sourceURL=' + origin + '/tree.php';
}

async function setup(page, status) {
	const posted = [];
	await page.route(origin + '/**', route => {
		if (route.request().method() === 'POST') {
			posted.push(Object.fromEntries(new URLSearchParams(route.request().postData())));

			return route.fulfill({ status, body: '' });
		}

		return route.fulfill({ contentType: 'text/html', body: '<!DOCTYPE html><html><body><input type="hidden" id="id" value="1"></body></html>' });
	});
	await page.goto(origin + '/tree.php?action=edit&id=1');
	await page.addScriptTag({ path: path.join(root, 'include/js/jquery.js') });
	await page.addScriptTag({ content: moveHandlerSource() });
	await page.evaluate(() => {
		window.csrfMagicToken = 'fixture-token';
		window.calls = [];
		window.dropped = {
			node: { id: 'tbranch:3' }, parent: 'tbranch:2', position: 1,
			instance: {
				refresh: () => window.calls.push('refresh'),
				get_state: () => { window.calls.push('get_state'); return { open: ['tbranch:2'] }; },
				get_parent: id => 'parent-of-' + id,
				load_node: (node, done) => { window.calls.push('load_node:' + node); done.call({ set_state: state => window.calls.push('set_state:' + state.open) }); },
			},
		};
		window.moveNode({}, window.dropped);
	});

	return posted;
}

test('a refused move reloads the tree from the stored order', async ({ page }) => {
	const posted = await setup(page, 409);
	await expect.poll(() => page.evaluate(() => window.calls)).toEqual(['refresh']);
	expect(posted).toEqual([{ id: 'tbranch:3', tree_id: '1', parent: 'tbranch:2', position: '1', __csrf_magic: 'fixture-token' }]);
});

test('an accepted move reloads only the parent of the dropped node', async ({ page }) => {
	const posted = await setup(page, 200);
	await expect.poll(() => page.evaluate(() => window.calls)).toEqual(['get_state', 'load_node:parent-of-tbranch:3', 'set_state:tbranch:2']);
	expect(posted).toHaveLength(1);
});
