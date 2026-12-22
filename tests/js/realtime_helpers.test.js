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
const { layoutWindow } = require('./helpers/layout');

const scripts = ['include/layout.js', 'include/realtime.js'];

test('realtimeDetectBrowser classifies the common user agents', (t) => {
	const detect = (userAgent) => {
		const window = layoutWindow(t, { scripts });

		Object.defineProperty(window.navigator, 'userAgent', { value: userAgent });

		return window.realtimeDetectBrowser();
	};

	assert.equal(detect('Mozilla/5.0 (compatible; MSIE 10.0)'), 'IE');
	assert.equal(detect('Mozilla/5.0 (X11) Chrome/120 Safari/537'), 'Chrome');
	assert.equal(detect('Mozilla/5.0 (X11; Linux) Gecko Firefox/121'), 'FF');
	assert.equal(detect('curl/8.0'), 'Other');
});

test('countRealtimeGraphs counts only the active entries', (t) => {
	const window = layoutWindow(t, { scripts });

	// realtime.js declares realtimeArray itself, so it is set once the script has run.
	window.realtimeArray = { g1: true, g2: false, g3: true, g4: true };
	assert.equal(window.countRealtimeGraphs(), 3);
	window.realtimeArray = {};
	assert.equal(window.countRealtimeGraphs(), 0);
});

test('getRealtimeSize reads the selected percentage, or null without a control (#7344)', (t) => {
	const size = (html) => layoutWindow(t, { scripts, html }).getRealtimeSize();

	assert.equal(size('<input id="size" value="50">'), 50);
	assert.equal(size('<input id="size" value="100">'), 100);
	assert.equal(size(''), null);
});

test('inline realtime refreshes omit the size when no control exists (#7344)', (t) => {
	const requests = (html) => {
		const window = layoutWindow(t, { scripts, html: `${html}<div id="wrapper_7"><img id="graph_7"></div>`, globals: { refreshMSeconds: 1000 } });
		const urls = [];
		const chain = { done: () => chain, fail: () => chain, always: () => chain };

		window.Pace = { ignore: (callback) => callback() };
		window.setTimeout = () => 1;
		window.$.getJSON = (url) => { urls.push(url); return chain; };
		window.realtimeArray = { 7: true };
		window.realtimeGrapher();

		return urls;
	};

	assert.match(requests('<input id="size" value="50">')[0], /&count=0&size=50$/);
	const [without] = requests('');

	assert.match(without, /&count=0$/);
	assert.doesNotMatch(without, /size=/);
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