/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

'use strict';

/*
 * New Graphs binds the Graph Type drop down and the Set Default button of each data
 * query. On a fully loaded page layout.js unbinds every input when the document is
 * ready, so the handlers must be bound after it, and Set Default must save the query
 * of the button that was pressed.
 */

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const root = path.join(__dirname, '..', '..');
const source = fs.readFileSync(path.join(root, 'graphs_new.php'), 'utf8');

function pageScript() {
	const block = source.indexOf("if ($script != '') {");
	assert.notEqual(block, -1, 'the data query script block must exist');

	const start = source.indexOf('$script .= "', block) + '$script .= "'.length;
	const end = source.indexOf('</script>";', start);

	return source.slice(start, end);
}

function loadPage() {
	const ready = [];
	const handlers = {};
	const posted = [];
	const values = { '#sgg_16': '38', '#sgg_74': '210' };

	const wrap = target => {
		if (typeof target === 'function') {
			ready.push(target);
			return null;
		}

		if (typeof target === 'object') {
			return { attr: () => target.id, data: () => target.prefix };
		}

		return {
			on: (event, fn) => { handlers[target + ' ' + event] = fn; },
			val: () => values[target],
			tooltip: () => {},
		};
	};

	wrap.post = url => { posted.push(url); return { fail: () => {} }; };

	const context = { $: wrap, csrfMagicToken: 'x', dqUpdateDeps: id => posted.push('deps ' + id) };

	vm.createContext(context);
	vm.runInContext(pageScript(), context);

	/* layout.js: $('input, select, textarea, a').unbind() once the document is ready */
	for (const key of Object.keys(handlers)) {
		delete handlers[key];
	}

	ready.forEach(fn => fn());

	return { handlers, posted };
}

test('the graph type drop down still updates the rows after layout.js unbinds the inputs', () => {
	const page = loadPage();

	assert.equal(typeof page.handlers['.dqselect change'], 'function');

	page.handlers['.dqselect change'].call({ id: 'sgg_16', prefix: '16,12' });
	assert.deepEqual(page.posted, ['deps 16']);
});

test('Set Default saves the selection of the data query whose button was pressed', () => {
	const page = loadPage();

	page.handlers['.default click'].call({ id: 'default_74' });
	page.handlers['.default click'].call({ id: 'default_16' });

	assert.deepEqual(page.posted, [
		'graphs_new.php?action=ajax_save&query=74&item=210',
		'graphs_new.php?action=ajax_save&query=16&item=38',
	]);
});
