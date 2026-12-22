/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');
const { layoutWindow } = require('./helpers/layout');

test('escapeString neutralises the HTML metacharacters used for XSS', (t) => {
	const { escapeString } = layoutWindow(t);

	assert.equal(escapeString('<script>'), '&lt;script&gt;');
	assert.equal(escapeString(`"'` + '`'), '&quot;&#39;&#x60;');
	assert.equal(escapeString('a & b'), 'a & b'); // ampersand is intentionally left alone
	assert.equal(escapeString('plain'), 'plain');
	assert.equal(escapeString(42), '42'); // coerces non-strings
});

test('basename returns the file portion of a path', (t) => {
	const { basename } = layoutWindow(t);

	assert.equal(basename('/usr/local/graph_view.php'), 'graph_view.php');
	assert.equal(basename('graph_view.php?action=edit'), 'graph_view.php');
	assert.equal(basename('/x/y/report.php', '.php'), 'report');
	assert.equal(basename('graphs.php'), 'graphs.php');
	assert.equal(basename('/trailing/'), 'index.php'); // empty result falls back
});

test('getTreeSearchWidth keeps the search box within bounds', (t) => {
	const { getTreeSearchWidth } = layoutWindow(t);

	assert.equal(getTreeSearchWidth(200), 130); // navWidth - 70
	assert.equal(getTreeSearchWidth(100), 40);  // clamped to the 40 floor
	assert.equal(getTreeSearchWidth(50), 40);
});

test('getTimestampFromDate converts a MySQL datetime to epoch seconds', (t) => {
	const { getTimestampFromDate } = layoutWindow(t);

	const expected = new Date(2020, 0, 15, 13, 30).getTime() / 1000;
	assert.equal(getTimestampFromDate('2020-01-15 13:30:00'), expected);
	assert.equal(getTimestampFromDate(undefined), '');
});

test('getQueryString reads a named parameter from the query string', (t) => {
	const { getQueryString } = layoutWindow(t, { url: 'http://cacti.example/cacti/host.php?action=edit&id=42&q=a+b' });

	assert.equal(getQueryString('action'), 'edit');
	assert.equal(getQueryString('id'), '42');
	assert.equal(getQueryString('q'), 'a b'); // + decodes to space
	assert.equal(getQueryString('missing'), null);
});

test('base64_encode round-trips UTF-8 text through btoa', (t) => {
	const { base64_encode } = layoutWindow(t);

	assert.equal(base64_encode('Cacti'), 'Q2FjdGk=');
	assert.equal(base64_encode(''), '');
	// multi-byte characters survive the encodeURIComponent/unescape dance
	assert.equal(base64_encode('café'), Buffer.from('café', 'utf8').toString('base64'));
});

test('countHiddenCols counts the header cells hidden with display:none', (t) => {
	const { countHiddenCols } = layoutWindow(t, {
		html: '<table id="atable"><tr><th style="display:none">a</th><th>b</th><th style="display:none">c</th><th style="display:block">d</th></tr></table>' +
			'<table id="empty"><tr></tr></table>',
	});

	assert.equal(countHiddenCols('#atable'), 2);
	assert.equal(countHiddenCols('#empty'), 0);
});
