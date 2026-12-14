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
const test = require('node:test');
const vm = require('node:vm');
const { extractLayoutFunction } = require('./layout_source.js');

function pushed(href) {
	const urls = [];
	const context = vm.createContext({
		URLSearchParams,
		statePushed: false,
		window: { history: { pushState(state, title, url) { urls.push(url); } } }
	});

	for (const name of ['stripHeaderSuppression', 'cleanHeader', 'stripClearFilterMarker', 'pushState']) {
		vm.runInContext(extractLayoutFunction(name), context);
	}

	vm.runInContext(`pushState('Devices', ${JSON.stringify(href)});`, context);

	return urls;
}

test('a filter reset does not leave clear=1 in the address bar', () => {
	assert.deepEqual(pushed('host.php?clear=1&header=false'), ['host.php']);
	assert.deepEqual(pushed('graphs.php?header=false&clear=true'), ['graphs.php']);
	assert.deepEqual(pushed('utilities.php?action=view_poller_cache&clear=1&header=false'),
		['utilities.php?action=view_poller_cache']);
});

test('other parameters of the address are kept', () => {
	assert.deepEqual(pushed('host.php?filter=a%26clear%3D1&rows=30'),
		['host.php?filter=a%26clear%3D1&rows=30']);
	assert.deepEqual(pushed('host.php?filter=nuclear=1'), ['host.php?filter=nuclear=1']);
});
