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
const vm = require('node:vm');

const realtimeSource = fs.readFileSync(
	path.join(__dirname, '..', '..', 'include', 'realtime.js'),
	'utf8'
);

function extractFunction(name) {
	const start = realtimeSource.indexOf(`function ${name}(`);
	assert.notEqual(start, -1, `${name}() must exist in realtime.js`);

	const bodyStart = realtimeSource.indexOf('{', start);
	let depth = 0;

	for (let offset = bodyStart; offset < realtimeSource.length; offset++) {
		if (realtimeSource[offset] === '{') {
			depth++;
		} else if (realtimeSource[offset] === '}') {
			depth--;

			if (depth === 0) {
				return realtimeSource.slice(start, offset + 1);
			}
		}
	}

	throw new Error(`Unable to extract ${name}()`);
}

function load(name, context = {}) {
	return vm.runInNewContext(`${extractFunction(name)}\n${name};`, context);
}

test('realtimeDetectBrowser classifies the common user agents', () => {
	const detect = (ua) => load('realtimeDetectBrowser', { navigator: { userAgent: ua } })();

	assert.equal(detect('Mozilla/5.0 (compatible; MSIE 10.0)'), 'IE');
	assert.equal(detect('Mozilla/5.0 (X11) Chrome/120 Safari/537'), 'Chrome');
	assert.equal(detect('Mozilla/5.0 (X11; Linux) Gecko Firefox/121'), 'FF');
	assert.equal(detect('curl/8.0'), 'Other');
});

test('countRealtimeGraphs counts only the active entries', () => {
	const countRealtimeGraphs = load('countRealtimeGraphs', {
		realtimeArray: { g1: true, g2: false, g3: true, g4: true },
	});

	assert.equal(countRealtimeGraphs(), 3);
	assert.equal(load('countRealtimeGraphs', { realtimeArray: {} })(), 0);
});

test('getRealtimeSize reads the selected percentage, or null without a control (#7344)', () => {
	const size = (value) => load('getRealtimeSize', { $: () => ({ val: () => value }), Number })();

	assert.equal(size('50'), 50);
	assert.equal(size('100'), 100);
	assert.equal(size(null), null);
	assert.equal(size(undefined), null);
});

test('inline realtime refreshes omit the size when no control exists (#7344)', () => {
	const grapher = extractFunction('realtimeGrapher');

	assert.match(grapher, /sizeOption\s*=\s*size == null \? '' : `&size=\$\{size\}`/);
	assert.match(grapher, /&count=\$\{count\}\$\{sizeOption\}/);
	assert.doesNotMatch(realtimeSource, /size = 100;/);
});

test('the shared Preview and Tree realtime filter offers the persisted size (#7344)', () => {
	const source = fs.readFileSync(path.join(__dirname, '..', '..', 'lib', 'html_graph.php'), 'utf8');
	const start = source.indexOf('function inject_realtime_form(');
	const form = source.slice(start, source.indexOf('\n}\n', start));

	assert.notEqual(start, -1);
	assert.match(form, /cacti_sanitize_realtime_size\(\$_SESSION\['sess_realtime_size'\] \?\? read_user_setting\('realtime_size'\)\)/);
	assert.match(form, /<select name='size' id='size' onChange='realtimeGrapher\(\)'/);
	assert.match(form, /foreach \(\$realtime_sizes as \$size => \$text\)/);
});

test('graph_realtime.php validates sizes against the shared list and 50 percent default (#7344)', () => {
	const root = path.join(__dirname, '..', '..');
	const arrays = fs.readFileSync(path.join(root, 'include', 'global_arrays.php'), 'utf8');
	const endpoint = fs.readFileSync(path.join(root, 'graph_realtime.php'), 'utf8');

	assert.match(arrays, /\$realtime_default_size = 50;/);
	assert.doesNotMatch(endpoint, /read_user_setting\('realtime_size', 100\)/);
	assert.doesNotMatch(endpoint, /\$sizes = \[/);
	assert.match(endpoint, /foreach \(\$realtime_sizes as \$key => \$value\)/);
	assert.equal((endpoint.match(/\$size = cacti_sanitize_realtime_size\(grv\('size'\)\);/g) || []).length, 2);
});