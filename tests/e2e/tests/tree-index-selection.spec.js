/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
'use strict';

const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '../../..');
require('./fixture-coverage').collectCoverage(test);

const source = fs.readFileSync(path.join(root, 'lib/html_tree.php'), 'utf8').split('\n');

// The script lines of the page that the tests run, at their own line numbers so coverage maps back to the file.
const script = source.map(() => '');

// Copy the lines from the first one that equals start up to the next one that equals end.
function keep(start, end) {
	const first = source.indexOf(start);
	const last = source.indexOf(end, first);

	if (first < 0 || last < 0) {
		throw new Error(`Missing in lib/html_tree.php: ${start.trim()}`);
	}

	for (let line = first; line <= last; line++) {
		script[line] = source[line];
	}

	return first;
}

keep('\tfunction openNodes() {', '\t}');
const onSelect = keep("\t\t\t.on('select_node.jstree', function(e, data) {", '\t\t\t})');
script[onSelect - 1] = "$('#jstree')";
script.push('//# sourceURL=http://cacti-fixture/lib/html_tree.php');

// urlencode() as lib/html_tree.php writes an index into the id of its node
const encode = index => encodeURIComponent(index).replace(/%20/g, '+');

async function setup(page, index) {
	await page.setContent(`<div id="jstree"><ul>
		<li id="tree_anchor-1"><a href="?action=tree&amp;node=tree_anchor-1">Tree</a><ul>
			<li id="tbranch-4-host-7-uid-1"><a href="?action=tree&amp;node=tbranch-4">Device</a><ul>
				<li id="tbranch-4-dq-3-uid-2"><a href="?action=tree&amp;hgd=dq:3">Query</a><ul>
					<li id="tbranch-4-dq-3-${encode(index)}0-uid-3"><a href="?action=tree&amp;hgd=other">Longer index</a></li>
					<li id="tbranch-4-dq-3-${encode(index)}-uid-4"><a href="?action=tree&amp;hgd=dqi:3:${encodeURIComponent(index)}">Index</a></li>
				</ul></li>
			</ul></li>
		</ul></li>
	</ul></div>`);
	await page.addScriptTag({ path: path.join(root, 'include/js/jquery.js') });
	await page.addScriptTag({ path: path.join(root, 'include/js/jstree.js') });
	await page.evaluate(() => {
		window.loaded = [];
		window.pageGraphFirstLoad = true;
		window.resizeTreePanel = () => {};
		window.loadUrl = options => window.loaded.push(options.url);
	});
	await page.addScriptTag({ content: script.join('\n') });
	await page.evaluate(() => new Promise(resolve => $('#jstree').on('ready.jstree', resolve).jstree({ core: { animation: 0 } })));
}

for (const index of ['eth0', 'Gi0/1', '2001:db8::1', '00:1a:2b:3c:4d:5e', 'Research & Dev']) {
	const content = [`?action=tree_content&hgd=dqi:3:${encodeURIComponent(index)}&hyper=true`];

	test(`selecting the index ${index} in the tree loads its graphs`, async ({ page }) => {
		await setup(page, index);
		await page.evaluate(id => $('#jstree').jstree('select_node', id), `tbranch-4-dq-3-${encode(index)}-uid-4`);
		await expect.poll(() => page.evaluate(() => window.loaded), { timeout: 3000 }).toEqual(content);
	});

	test(`the tree path opens the tree down to the index ${index}`, async ({ page }) => {
		await setup(page, index);
		// the names get_tree_path() returns, see TreeStructureIntegrityTest.php
		await page.evaluate(names => {
			window.nodes = names;
			openNodes();
		}, ['tree_anchor-1_anchor', 'tbranch-4', 'tbranch-4-dq-3', `tbranch-4-dq-3-${encode(index)}-uid-`]);
		await expect.poll(() => page.evaluate(() => window.loaded), { timeout: 3000 }).toEqual(content);
	});
}
