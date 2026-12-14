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
		isPlainObject: (value) => value !== null && typeof value === 'object' && Object.getPrototypeOf(value).constructor.name === 'Object',
		param: (fields) => new URLSearchParams(fields.map(({name, value}) => [name, value])).toString(),
	},
};

vm.runInNewContext(['cactiPreparePostRequest', 'cactiPreparePostRequestFromUrl', 'cactiMovePostActionToBody', 'cactiSameOriginPath'].map((name) => extractFunction(source, name)).join('\n'), context);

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
	$.isPlainObject = (value) => value !== null && typeof value === 'object' && Object.getPrototypeOf(value).constructor.name === 'Object';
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
		'cactiMovePostActionToBody',
		'cactiSameOriginPath',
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

/*
 * A POST keeps its query string in REQUEST_URI. A CSRF timeout redirects to that
 * URL and the browser follows with a GET, so an action left in the URL reaches the
 * POST guard as a GET and the page goes blank on an empty 405.
 */
test('a POST built from a URL carries the action in the body, not the URL', () => {
	const request = context.cactiPreparePostRequest('/cacti/host.php?action=query_reload&id=3&host_id=9', {});
	const plain   = context.cactiPreparePostRequest('/cacti/host.php?action=query_add', 'host_id=9');

	assert.equal(request.url, '/cacti/host.php?id=3&host_id=9');
	assert.equal(request.data.action, 'query_reload');
	assert.equal(request.data.__csrf_magic, 'trusted-token');
	assert.equal(plain.url, '/cacti/host.php');
	assert.equal(new URLSearchParams(plain.data).get('action'), 'query_add');
	assert.equal(new URLSearchParams(plain.data).get('host_id'), '9');
});

test('a repeated URL action keeps the last value PHP would dispatch', () => {
	const moved = context.cactiMovePostActionToBody('/cacti/host.php?action=edit&id=27&action=save', 'description=router');

	assert.equal(moved.url, '/cacti/host.php?id=27');
	assert.deepEqual(new URLSearchParams(moved.data).getAll('action'), ['save']);
	assert.equal(new URLSearchParams(moved.data).get('description'), 'router');
});

test('an action already in the body wins over the one in the URL', () => {
	const moved = context.cactiMovePostActionToBody('/cacti/host_templates.php?action=edit&id=5', 'action=save&id=5');

	assert.equal(moved.url, '/cacti/host_templates.php?id=5');
	assert.equal(new URLSearchParams(moved.data).getAll('action').join(), 'save');
});

test('a repeated action moves the last one, the action PHP dispatches', () => {
	const moved = context.cactiMovePostActionToBody('/cacti/host.php?action=reindex&action=query_reload&host_id=9', '');

	assert.equal(moved.url, '/cacti/host.php?host_id=9');
	assert.equal(new URLSearchParams(moved.data).getAll('action').join(), 'query_reload');
});

test('a serializeArray() body gets the action unless it already names one', () => {
	const added = context.cactiMovePostActionToBody('/cacti/host.php?action=query_reload&host_id=9', [{name: 'id', value: '3'}]);
	const kept  = context.cactiMovePostActionToBody('/cacti/host.php?action=edit', [{name: 'action', value: 'save'}]);
	const token = context.cactiPreparePostRequest('/cacti/host.php?action=save', [{name: '__csrf_magic', value: 'attacker'}, {name: 'id', value: '3'}]);

	assert.equal(added.url, '/cacti/host.php?host_id=9');
	assert.deepEqual(Array.from(added.data, ({name, value}) => `${name}=${value}`), ['action=query_reload', 'id=3']);
	assert.equal(kept.url, '/cacti/host.php');
	assert.deepEqual(Array.from(kept.data, ({name, value}) => `${name}=${value}`), ['action=save']);
	assert.equal(token.url, '/cacti/host.php');
	assert.deepEqual(Array.from(token.data, ({name, value}) => `${name}=${value}`), ['action=save', '__csrf_magic=trusted-token', 'id=3']);
});

test('a same-origin path beginning with // keeps the origin instead of naming another host', () => {
	const href  = 'https://cacti.example//other.example/cacti/host.php?action=query_reload&host_id=9';
	const moved = context.cactiMovePostActionToBody(href, '');
	const built = context.cactiPreparePostRequestFromUrl(href);

	assert.equal(moved.url, 'https://cacti.example//other.example/cacti/host.php?host_id=9');
	assert.equal(new URL(built.url, 'https://cacti.example/cacti/').origin, 'https://cacti.example');
	assert.equal(new URLSearchParams(built.data).get('action'), 'query_reload');
});

test('a URL without an action, on another origin, or with opaque data is left alone', () => {
	const formData = new (class FormDataLike { append() {} })();

	assert.deepEqual({...context.cactiMovePostActionToBody('/cacti/graph_view.php?rows=5', 'a=1')}, {url: '/cacti/graph_view.php?rows=5', data: 'a=1'});
	assert.equal(context.cactiMovePostActionToBody('https://other.example/x.php?action=save', 'a=1').url, 'https://other.example/x.php?action=save');

	const opaque = context.cactiMovePostActionToBody('/cacti/x.php?action=import', formData);
	assert.equal(opaque.url, '/cacti/x.php?action=import');
	assert.equal(opaque.data, formData);
});

function prefilterHarness() {
	const start = source.indexOf('$.ajaxPrefilter(');
	assert.notEqual(start, -1, 'the POST prefilter must be registered');
	const fnStart = source.indexOf('function', start);
	const body = extractFunction(source.slice(fnStart).replace(/^function\s*\(/, 'function prefilter('), 'prefilter');
	const ctx = {
		URL,
		URLSearchParams,
		window: {location: {href: 'https://cacti.example/cacti/host.php', origin: 'https://cacti.example'}},
		$: {
			extend: (target, sourceValue) => Object.assign(target, sourceValue),
			isPlainObject: (value) => value !== null && typeof value === 'object' && Object.getPrototypeOf(value).constructor.name === 'Object',
		},
	};

	vm.runInNewContext(`${extractFunction(source, 'cactiMovePostActionToBody')}\n${extractFunction(source, 'cactiSameOriginPath')}\n${body}`, ctx);

	return ctx.prefilter;
}

test('the jQuery prefilter moves the action out of every urlencoded POST URL, plugins included', () => {
	const prefilter = prefilterHarness();
	const post = {type: 'post', url: 'plugins/thold/thold.php?action=save&id=4', data: '__csrf_magic=t', contentType: 'application/x-www-form-urlencoded; charset=UTF-8'};
	const get  = {type: 'GET', url: 'host.php?action=edit&id=4', contentType: 'application/x-www-form-urlencoded; charset=UTF-8'};
	const json = {type: 'POST', url: 'api.php?action=save', data: '{}', contentType: 'application/json'};

	prefilter(post);
	prefilter(get);
	prefilter(json);

	assert.equal(post.url, '/cacti/plugins/thold/thold.php?id=4');
	assert.equal(new URLSearchParams(post.data).get('action'), 'save');
	assert.equal(get.url, 'host.php?action=edit&id=4');
	assert.equal(json.url, 'api.php?action=save');
});

function refusedGetHarness(current) {
	const calls = {assign: [], replace: [], aborted: 0, dialogs: 0};
	const ctx = {
		URL,
		URLSearchParams,
		window: {location: {
			href: current,
			origin: 'https://cacti.example',
			assign: (url) => calls.assign.push(url),
			replace: (url) => calls.replace.push(url),
		}},
		$: () => { calls.dialogs++; return {remove: () => {}, append: () => {}, dialog: () => {}}; },
	};
	ctx.$.ajaxQ = {abortAll: () => { calls.aborted++; }};

	vm.runInNewContext(['cleanHeader', 'stripHeaderSuppression', 'cactiLoadRefusedGet', 'cactiComparableLocation', 'cactiSameOriginPath', 'getPresentHTTPErrorOrRedirect'].map((name) => extractFunction(source, name)).join('\n'), ctx);

	return {calls, ctx};
}

function refusal(status, allow) {
	return {status, statusText: 'Method Not Allowed', responseText: '', getResponseHeader: (name) => (name === 'Allow' ? allow : null)};
}

test('a GET refused as POST-only loads the bare script instead of a blank page', () => {
	const h = refusedGetHarness('https://cacti.example/cacti/host.php');

	h.ctx.getPresentHTTPErrorOrRedirect(refusal(405, 'POST'), 'host.php?action=reindex&host_id=1&header=false');

	assert.deepEqual(h.calls.assign, ['/cacti/host.php']);
	assert.equal(h.calls.dialogs, 0);
});

test('a refused history entry is replaced, so Back does not return to it', () => {
	const h = refusedGetHarness('https://cacti.example/cacti/tree.php?action=item_moveup&id=2');

	h.ctx.getPresentHTTPErrorOrRedirect(refusal(405, 'POST'), 'https://cacti.example/cacti/tree.php?action=item_moveup&id=2&header=false&nostate=true');

	assert.deepEqual(h.calls.replace, ['/cacti/tree.php']);
	assert.deepEqual(h.calls.assign, []);
});

test('a refused tab load is replaced even though cleanHeader() leaves an empty delimiter', () => {
	const h = refusedGetHarness('https://cacti.example/cacti/host.php?action=reindex&host_id=1');

	h.ctx.getPresentHTTPErrorOrRedirect(refusal(405, 'POST'), 'host.php?action=reindex&host_id=1&headercontent=true');

	assert.deepEqual(h.calls.replace, ['/cacti/host.php']);
	assert.deepEqual(h.calls.assign, []);
});

test('a refused path beginning with // stays on this origin', () => {
	const h = refusedGetHarness('https://cacti.example/cacti/host.php');

	h.ctx.getPresentHTTPErrorOrRedirect(refusal(405, 'POST'), 'https://cacti.example//other.example/cacti/host.php?action=query_reload');

	assert.deepEqual(h.calls.assign, ['https://cacti.example//other.example/cacti/host.php']);
});

test('other failures and the bare script keep the error handling', () => {
	const h = refusedGetHarness('https://cacti.example/cacti/host.php');

	assert.equal(h.ctx.cactiLoadRefusedGet(refusal(405, 'GET'), 'host.php?action=x'), false);
	assert.equal(h.ctx.cactiLoadRefusedGet(refusal(404, 'POST'), 'host.php?action=x'), false);
	assert.equal(h.ctx.cactiLoadRefusedGet(refusal(405, 'POST'), '/cacti/spikekill.php'), false);
	assert.equal(h.ctx.cactiLoadRefusedGet(refusal(405, 'POST'), 'https://other.example/x.php?action=x'), false);
	assert.deepEqual(h.calls.assign, []);
});
