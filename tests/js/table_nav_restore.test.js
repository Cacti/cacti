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

/* draws a nav bar holding the given links and returns the pages it loaded */
function runTableNav(links) {
	const loads = [];

	function wrap(elements) {
		return {
			each(callback) {
				elements.forEach((element) => callback.call(element));

				return this;
			},
			find() {
				return this;
			},
			first() {
				return wrap(elements.slice(0, 1));
			},
			on(event, handler) {
				elements.forEach((element) => {
					element.handlers[event] = (element.handlers[event] || []).concat(handler);
				});

				return this;
			},
			off() {
				return this;
			},
			trigger(event) {
				elements.forEach((element) => {
					(element.handlers[event] || []).forEach((handler) => handler.call(element, { preventDefault() {} }));
				});

				return this;
			},
			data(key) {
				return elements[0].data[key];
			}
		};
	}

	function jquery(selector) {
		if (typeof selector !== 'string') {
			return wrap([selector]);
		}

		if (selector.includes('.navBarNavigationNone')) {
			return wrap(links);
		}

		if (selector === 'a.navBarNavigationRestore') {
			return wrap(links.filter((link) => link.restore));
		}

		return wrap([]);
	}

	jquery.get = (url) => loads.push(url);

	vm.runInNewContext(extractFunction('handleTableNav') + '\nhandleTableNav();', { $: jquery, document: {} });

	return loads;
}

function link(url, restore = false) {
	return { data: { url, return: 'main' }, handlers: {}, restore };
}

test('a nav bar drawn for a page past the last one loads the last page', () => {
	assert.deepEqual(
		runTableNav([link('tree.php?page=1', true), link('tree.php?page=1', true)]),
		['tree.php?page=1&header=false']
	);
});

test('a nav bar for a page in range loads nothing by itself', () => {
	assert.deepEqual(runTableNav([link('host.php?page=2'), link('host.php?page=3')]), []);
});
