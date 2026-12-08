/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 */

'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

function extractFunction(source, name) {
	const start = source.indexOf(`function ${name}(`);
	assert.notEqual(start, -1, `${name}() must exist`);
	const bodyStart = source.indexOf('{', start);
	let depth = 0;

	for (let offset = bodyStart; offset < source.length; offset++) {
		if (source[offset] === '{') depth++;
		if (source[offset] === '}' && --depth === 0) return source.slice(start, offset + 1);
	}

	throw new Error(`Unable to extract ${name}()`);
}

const source = fs.readFileSync(path.join(__dirname, '..', '..', 'include', 'layout.js'), 'utf8');
const context = {
	URL,
	URLSearchParams,
	csrfMagicToken: 'trusted-token',
	window: {location: {href: 'https://cacti.example/cacti/', origin: 'https://cacti.example'}},
	$: {
		extend: (target, sourceValue) => Object.assign(target, sourceValue),
		param: (fields) => new URLSearchParams(fields.map(({name, value}) => [name, value])).toString(),
	},
};

vm.runInNewContext(`${extractFunction(source, 'cactiPreparePostRequest')}\n${extractFunction(source, 'cactiPreparePostRequestFromUrl')}`, context);

test('state-changing URL fields move into a same-origin POST body with the trusted token', () => {
	const request = context.cactiPreparePostRequestFromUrl('/cacti/cdef.php?action=item_remove&id=7&__csrf_magic=attacker');
	const fields = new URLSearchParams(request.data);

	assert.equal(request.url, '/cacti/cdef.php');
	assert.equal(fields.get('action'), 'item_remove');
	assert.equal(fields.get('id'), '7');
	assert.equal(fields.get('__csrf_magic'), 'trusted-token');
});

test('an explicit POST body cannot override the trusted token', () => {
	const request = context.cactiPreparePostRequest('/cacti/tree.php', 'action=tree_up&id=9&__csrf_magic=attacker');
	const fields = new URLSearchParams(request.data);

	assert.equal(fields.get('__csrf_magic'), 'trusted-token');
	assert.equal(fields.get('action'), 'tree_up');
});

test('cross-origin targets are rejected before a token is exposed', () => {
	assert.throws(
		() => context.cactiPreparePostRequestFromUrl('https://attacker.example/delete?action=item_remove'),
		/different origin/,
	);
});

/*
 * A POST action link has to land on the page the handler redirects to inside
 * the running UI. Handlers redirect to a header=false URL, and a browser form
 * submit shows that bare fragment as the whole document: no menu, no styles.
 */
function postActionHarness() {
	const calls = {responseURL: '', replaced: [], menu: [], posts: [], main: [], title: [], crumbs: [], forms: 0, aborted: 0, skinned: 0, redirects: []};
	let response = '';
	let failure = null;
	let hold = false;

	function recorder(name) {
		const node = {
			empty: () => node,
			hide: () => node,
			remove: () => node,
			text: (value) => { calls.title.push(value); return node; },
			html: (value) => { if (name === '#main') calls.main.push(value); return node; },
			find: (selector) => ({length: name === '#menu' && calls.menuLinks ? 1 : 0, removeClass: () => node, addClass: () => { calls.menu.push(selector); return node; }}),
		};

		return node;
	}

	function $(arg) {
		if (arg && arg.linkData) {
			return {data: (name) => arg.linkData[name], attr: (name) => arg.linkData[name]};
		}

		if (typeof arg === 'string' && arg.charAt(0) === '<') {
			const parsed = {
				find: (selector) => ({
					html: () => {
						const id = selector.slice(1);
						const found = arg.match(new RegExp(`<div id="${id}">([\\s\\S]*?)</div>`));

						return found ? found[1] : undefined;
					},
				}),
			};

			return parsed;
		}

		return recorder(arg);
	}

	$.extend = (target, sourceValue) => Object.assign(target, sourceValue);
	$.param = (fields) => new URLSearchParams(fields.map(({name, value}) => [name, value])).toString();
	$.ajaxQ = {abortAll: () => { calls.aborted++; }};
	$.ajaxSettings = {xhr: () => ({responseURL: calls.responseURL})};
	$.ajax = (settings) => {
		calls.posts.push({url: settings.url, data: settings.data, type: settings.type});
		settings.xhr();
		const request = {
			done: (callback) => { if (!failure) callback(response); return request; },
			fail: (callback) => { if (failure) callback(failure); return request; },
			always: (callback) => { if (!hold) callback(); return request; },
		};

		return request;
	};

	const ctx = {
		cactiPostActionBusy: false,
		URL,
		URLSearchParams,
		csrfMagicToken: 'trusted-token',
		window: {location: {href: 'https://cacti.example/cacti/links.php', origin: 'https://cacti.example'}, scrollTo: () => {}, history: {replaceState: (state, title, url) => { calls.replaced.push(url); }}},
		document: {location: {href: 'https://cacti.example/cacti/links.php'}, title: 'Links'},
		isMobile: {any: () => null},
		$,
		closeDateFilters: () => {},
		clearAllTimeouts: () => {},
		applySkin: () => { calls.skinned++; },
		decodeHtmlEntities: (value) => value,
		cactiSetBreadcrumbs: (value) => { calls.crumbs.push(value); },
		checkForRedirects: (data, href) => { calls.redirects.push(href); },
		cleanHeader: (href) => href.replace('header=false&', '').replace('?header=false', '').replace('&header=false', ''),
		cactiIsSameOriginUrl: (href) => href.indexOf('https://cacti.example/') === 0,
		basename: (path) => path.split('/').pop(),
		getPresentHTTPErrorOrRedirect: (data, href) => { calls.failed = {data, href}; },
		submitPageUsingPost: () => { calls.forms++; },
	};

	const names = [
		'cactiPreparePostRequest',
		'cactiPreparePostRequestFromUrl',
		'appendHeaderSuppression',
		'loadPageUsingPostAction',
		'cactiShowPostActionLocation',
		'cactiPostActionClick',
	];
	vm.runInNewContext(names.map((name) => extractFunction(source, name)).join('\n'), ctx);

	return {
		calls,
		ctx,
		respond: (html) => { response = html; failure = null; },
		fail: (xhr) => { failure = xhr; },
		hold: () => { hold = true; },
	};
}

test('a POST action link posts through XHR with header=false and the token, not a form', () => {
	const h = postActionHarness();
	h.respond('<div id="main">list</div>');
	h.ctx.loadPageUsingPostAction('/cacti/links.php?action=move_page_up&order=2&id=5');

	assert.equal(h.calls.posts.length, 1);
	assert.equal(h.calls.forms, 0);
	assert.equal(h.calls.posts[0].url, '/cacti/links.php?header=false');

	const fields = new URLSearchParams(h.calls.posts[0].data);

	assert.equal(fields.get('action'), 'move_page_up');
	assert.equal(fields.get('id'), '5');
	assert.equal(fields.get('__csrf_magic'), 'trusted-token');
});

test('a header=false fragment replaces the content area', () => {
	const h = postActionHarness();
	h.respond('<table>rows</table>');
	h.ctx.loadPageUsingPostAction('/cacti/links.php?action=move_page_up&id=5');

	assert.deepEqual(h.calls.main, ['<table>rows</table>']);
	assert.deepEqual(h.calls.title, []);
	assert.equal(h.calls.skinned, 1);
});

test('a full page response keeps the shell and swaps the title, breadcrumbs and content', () => {
	const h = postActionHarness();
	h.respond('<html><head><title>Graph Templates</title></head><body><div id="breadcrumbs">crumbs</div><div id="main">edit</div></body></html>');
	h.ctx.loadPageUsingPostAction('/cacti/graph_templates_items.php?action=item_moveup&id=2');

	assert.deepEqual(h.calls.title, ['Graph Templates']);
	assert.deepEqual(h.calls.crumbs, ['crumbs']);
	assert.deepEqual(h.calls.main, ['edit']);
});

test('a failed POST action reports through the shared HTTP error handler', () => {
	const h = postActionHarness();
	h.fail({status: 405});
	h.ctx.loadPageUsingPostAction('/cacti/links.php?action=move_page_up&id=5');

	assert.equal(h.calls.failed.data.status, 405);
	assert.equal(h.calls.main.length, 0);
});

test('a link marked full-page still navigates with a form submit', () => {
	const h = postActionHarness();

	h.ctx.cactiPostActionClick({linkData: {url: '/cacti/plugins.php?mode=enable&id=thold', fullPage: true}});
	assert.equal(h.calls.forms, 1);
	assert.equal(h.calls.posts.length, 0);

	h.respond('<div id="main">x</div>');
	h.ctx.cactiPostActionClick({linkData: {url: '/cacti/links.php?action=move_page_up&id=5'}});
	assert.equal(h.calls.forms, 1);
	assert.equal(h.calls.posts.length, 1);
});

test('the address bar and menu follow the page a POST action redirected to', () => {
	const h = postActionHarness();
	h.calls.menuLinks = true;
	h.calls.responseURL = 'https://cacti.example/cacti/graphs.php?header=false&action=graph_edit&id=5';
	h.respond('<div id="main">edit</div>');
	h.ctx.loadPageUsingPostAction('/cacti/graphs_items.php?action=item_moveup&id=3');

	assert.deepEqual(h.calls.replaced, ['https://cacti.example/cacti/graphs.php?action=graph_edit&id=5']);
	assert.deepEqual(h.calls.menu, ["a[href*='/graphs.php']"]);
});

test('a response URL on another origin is not put in the address bar', () => {
	const h = postActionHarness();
	h.calls.responseURL = 'https://attacker.example/x.php';
	h.respond('<div id="main">x</div>');
	h.ctx.loadPageUsingPostAction('/cacti/links.php?action=move_page_up&id=5');

	assert.deepEqual(h.calls.replaced, []);
});

test('redirect and error handling use the current page, never the POST target', () => {
	const h = postActionHarness();
	h.respond('<div id="main">x</div>');
	h.ctx.loadPageUsingPostAction('/cacti/links.php?action=move_page_up&id=5');
	assert.deepEqual(h.calls.redirects, ['https://cacti.example/cacti/links.php']);

	const e = postActionHarness();
	e.fail({status: 0});
	e.ctx.loadPageUsingPostAction('/cacti/links.php?action=move_page_up&id=5');
	assert.equal(e.calls.failed.href, 'https://cacti.example/cacti/links.php');
});

test('a second click while the POST is in flight sends nothing', () => {
	const h = postActionHarness();
	h.hold();
	h.ctx.loadPageUsingPostAction('/cacti/links.php?action=move_page_up&id=5');
	h.ctx.loadPageUsingPostAction('/cacti/links.php?action=move_page_up&id=5');

	assert.equal(h.calls.posts.length, 1);
});

test('the guard is released once the POST finishes', () => {
	const h = postActionHarness();
	h.respond('<div id="main">x</div>');
	h.ctx.loadPageUsingPostAction('/cacti/links.php?action=move_page_up&id=5');
	h.ctx.loadPageUsingPostAction('/cacti/links.php?action=move_page_up&id=6');

	assert.equal(h.calls.posts.length, 2);
});
