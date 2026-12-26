'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const { layoutWindow, root } = require('./helpers/layout');

const page = (t) => layoutWindow(t, {
	url: 'https://cacti.example/cacti/host.php',
	globals: { csrfMagicToken: 'trusted-token' },
});

// The pages that guard their state-changing actions with csrf_require_post(),
// and the actions each guard names.
const guardPattern = /if \(in_array\(grv\('action'\), \[([^\]]*)\], true\)\) \{\s*csrf_require_post\(\);/;
const pages = fs.readdirSync(root).filter((file) => file.endsWith('.php')).map((file) => {
	const php = fs.readFileSync(path.join(root, file), 'utf8');
	const guard = php.match(guardPattern);

	return {
		file,
		guarded: guard ? Array.from(guard[1].matchAll(/'([^']+)'/g), (match) => match[1]) : [],
		handled: Array.from(php.matchAll(/case '([a-z_]+)':/g), (match) => match[1]),
	};
});

// The pages whose mutations the browser sends as a POST. Other guarded pages
// (graphs_new.php, settings.php) are reached by other means and are not part
// of this transport.
const transported = ['auth_profile.php', 'automation_templates.php', 'data_debug.php', 'graph_templates.php', 'graphs.php', 'host.php', 'links.php', 'plugins.php', 'reports.php', 'tree.php', 'utilities.php'];

// The action table in cactiIsPostActionUrl(), read as data. The real function
// still answers every request below; this only lets the test compare the
// table with the PHP guards in both directions.
function postActionTable() {
	const { Linter } = require('eslint');
	const linter = new Linter();
	const source = fs.readFileSync(path.join(root, 'include', 'layout.js'), 'utf8');

	linter.verify(source, { languageOptions: { ecmaVersion: 'latest', sourceType: 'script' } });

	const program = linter.getSourceCode().ast;
	const fn = program.body.find((node) => node.type === 'FunctionDeclaration' && node.id.name === 'cactiIsPostActionUrl');
	const declaration = fn.body.body.find((node) => node.type === 'VariableDeclaration' && node.declarations[0].id.name === 'actions');

	return Object.fromEntries(declaration.declarations[0].init.properties.map((property) => [
		property.key.value,
		property.value.elements.map((element) => element.value),
	]));
}

test('the browser POST table names exactly the guarded actions of the transported pages', (t) => {
	const table = postActionTable();
	const { cactiIsPostActionUrl } = page(t);

	assert.deepEqual(Object.keys(table).sort(), [...transported].sort());

	for (const [file, actions] of Object.entries(table)) {
		const { guarded } = pages.find((entry) => entry.file === file);

		assert.deepEqual([...actions].sort(), [...guarded].sort(), file);

		for (const action of actions) assert.equal(cactiIsPostActionUrl(`/cacti/${file}?action=${action}`), true, `${file} ${action}`);
	}
});

test('the pages with a server-side POST guard are found', () => {
	assert.deepEqual(pages.filter((entry) => transported.includes(entry.file) && entry.guarded.length > 0).map((entry) => entry.file), transported);
});

for (const { file, guarded, handled } of pages.filter((entry) => transported.includes(entry.file))) {
	test(`${file} browser transport matches its server-side guard`, (t) => {
		const { cactiIsPostActionUrl } = page(t);

		for (const action of guarded) assert.equal(cactiIsPostActionUrl(`/cacti/${file}?action=${action}&id=11`), true, action);
		// An action the page handles but does not guard stays a GET.
		for (const action of handled.filter((name) => !guarded.includes(name))) {
			assert.equal(cactiIsPostActionUrl(`/cacti/${file}?action=${action}&id=11`), false, action);
		}
	});
}

test('pages without a server-side POST guard keep GET transport', (t) => {
	const { cactiIsPostActionUrl } = page(t);

	for (const { file, handled } of pages.filter((entry) => entry.guarded.length === 0)) {
		for (const action of handled) assert.equal(cactiIsPostActionUrl(`/cacti/${file}?action=${action}`), false, `${file} ${action}`);
	}
});

test('read-only, external and plugin endpoints retain GET transport', (t) => {
	const { cactiIsPostActionUrl } = page(t);

	for (const href of ['/cacti/host.php?action=edit', '/cacti/plugins.php?action=readme', '/cacti/tree.php?action=get_node', '/cacti/utilities.php?action=view_logfile', '/cacti/plugins/fixture/tree.php?action=sortasc', 'https://external.example/cacti/links.php?action=delete_page', 'http://[invalid']) {
		assert.equal(cactiIsPostActionUrl(href), false, href);
	}
});

function transportFixture(t, allow = true) {
	const window = page(t);
	const calls = [];
	const chain = { done() { return this; }, fail() { return this; } };

	Object.assign(window.$, {
		toast: () => ({ reset() {} }),
		ajaxQ: { abortAll() {} },
		post: (url, data, callback, type) => { calls.push({ method: 'POST', url, data, type }); return chain; },
		get: (url) => { calls.push({ method: 'GET', url }); return chain; },
		getJSON: (url) => { calls.push({ method: 'GET', url }); return chain; },
	});
	Object.assign(window, {
		setCactiTabCookie() {},
		clearAllTimeouts() {},
		closeDateFilters() {},
		handleAjaxResponse() {},
		getPresentHTTPError() {},
		checkFormStatus: () => allow,
	});

	return { window, calls };
}

test('loadUrl converts mutation query fields to a token-bearing POST after the unsaved-form check', (t) => {
	const { window, calls } = transportFixture(t);
	const order = [];
	const check = window.checkFormStatus;
	const classify = window.cactiIsPostActionUrl;

	window.checkFormStatus = (...args) => { order.push('checkFormStatus'); return check(...args); };
	window.cactiIsPostActionUrl = (...args) => { order.push('cactiIsPostActionUrl'); return classify(...args); };
	window.loadUrl({ url: '/cacti/plugins.php?action=uninstall&plugin=fixture' });

	assert.deepEqual(order, ['checkFormStatus', 'cactiIsPostActionUrl']);
	assert.equal(calls[0].method, 'POST');
	assert.equal(new URLSearchParams(calls[0].data).get('__csrf_magic'), 'trusted-token');
});

test('the production loadUrl sends action fields and the trusted token in a POST body', (t) => {
	const { window, calls } = transportFixture(t);

	window.loadUrl({ url: '/cacti/plugins.php?action=uninstall&plugin=fixture&__csrf_magic=stale' });
	assert.equal(calls.length, 1);
	assert.equal(calls[0].method, 'POST');
	assert.equal(calls[0].url, '/cacti/plugins.php');
	const fields = new URLSearchParams(calls[0].data);
	assert.equal(fields.get('action'), 'uninstall');
	assert.equal(fields.get('plugin'), 'fixture');
	assert.equal(fields.get('__csrf_magic'), 'trusted-token');
});

test('cancelled navigation sends nothing and read-only navigation still uses GET', (t) => {
	const cancelled = transportFixture(t, false);
	cancelled.window.loadUrl({ url: '/cacti/utilities.php?action=clear_logfile' });
	assert.equal(cancelled.calls.length, 0);
	const read = transportFixture(t);
	read.window.loadUrl({ url: '/cacti/utilities.php?action=view_logfile' });
	assert.equal(read.calls[0].method, 'GET');
});


test('Reports item navigation sends both parent and item in a token-bearing POST', (t) => {
	const { window, calls } = transportFixture(t);

	window.loadUrl({ url: '/cacti/reports.php?action=item_moveup&id=1&item_id=12' });
	assert.equal(calls.length, 1);
	assert.equal(calls[0].method, 'POST');
	assert.equal(calls[0].url, '/cacti/reports.php');
	const fields = new URLSearchParams(calls[0].data);
	assert.equal(fields.get('action'), 'item_moveup');
	assert.equal(fields.get('id'), '1');
	assert.equal(fields.get('item_id'), '12');
	assert.equal(fields.get('__csrf_magic'), 'trusted-token');
});
