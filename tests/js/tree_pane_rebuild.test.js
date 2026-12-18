/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

'use strict';

/*
 * The tree editor rebuilds the Sites, Devices and Graphs panes from the text of their
 * nodes. That text is the decoded device description, so it must be escaped again
 * before it is put back as markup.
 */

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const root = path.join(__dirname, '..', '..');
const treeSource = fs.readFileSync(path.join(root, 'tree.php'), 'utf8');
const layoutSource = fs.readFileSync(path.join(root, 'include', 'layout.js'), 'utf8');

function extractFunction(source, name) {
	const start = source.indexOf(`function ${name}(`);
	assert.notEqual(start, -1, `${name}() must exist`);

	let depth = 0;

	for (let offset = source.indexOf('{', start); offset < source.length; offset++) {
		if (source[offset] === '{') {
			depth++;
		} else if (source[offset] === '}' && --depth === 0) {
			return source.slice(start, offset + 1);
		}
	}

	throw new Error(`Unable to extract ${name}()`);
}

function rebuildPane(description) {
	const rebuilt = [];
	const node = {
		find: () => ({ text: () => description }),
		attr: name => (name === 'id' ? 'thost:81' : '{ "type" : "device"}'),
	};
	const chain = {
		jstree: () => chain,
		on: () => chain,
		html: data => { rebuilt.push(data); return chain; },
		find: selector => (selector === '.jstree-node'
			? { each: fn => fn.call(node) }
			: { hide: () => chain }),
		hasClass: () => true,
		children: () => ({ bind: () => chain }),
		show: () => chain,
	};
	const context = {
		$: target => (typeof target === 'object' ? node : chain),
		editable: false,
		reset: false,
		DOMPurify: { sanitize: value => value.replace(/ on\w+=[^\s>]+/g, '') },
	};

	vm.createContext(context);
	vm.runInContext(extractFunction(layoutSource, 'escapeString'), context);
	vm.runInContext(extractFunction(treeSource, 'draggable'), context);
	context.draggable('hosts');

	return rebuilt[0];
}

test('a device description with markup is rebuilt as text, not as an element', () => {
	const html = rebuildPane('r7_x<img src=x onerror=alert(31)>"\' (127.0.0.77)');

	assert.doesNotMatch(html, /<img/);
	assert.match(html, />r7_x&lt;img src=x onerror=alert\(31\)&gt;&quot;&#39; \(127\.0\.0\.77\)<\/li>/);
});

test('a plain device description is rebuilt unchanged', () => {
	assert.equal(rebuildPane('Router (10.0.0.1)'), "<ul><li id='thost:81' data-jstree='{ \"type\" : \"device\"}'>Router (10.0.0.1)</li></ul>");
});

test('an ampersand or a literal entity in a device description survives the rebuild as text', () => {
	assert.match(rebuildPane('R&D &amp; Ops &lt;1&gt;'), />R&amp;D &amp;amp; Ops &amp;lt;1&amp;gt;<\/li>/);
});
