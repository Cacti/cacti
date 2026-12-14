/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const root = path.join(__dirname, '..', '..');
const read = (file) => fs.readFileSync(path.join(root, file), 'utf8');
const classicThemes = ['cacti', 'raspberry', 'paw', 'deepness', 'emerald', 'paper-plane', 'sunrise', 'dark', 'modern'];
// The page setup the classic themes share; the page header loads it before each theme's main.js.
const shared = 'include/themes/classic.js';

// A chainable jQuery stand-in that records each call with the selector it was made on.
function fakeJQuery() {
	const calls = [];
	const $ = (selector) => {
		const key = typeof selector === 'string' ? selector : 'node';
		const chain = new Proxy({}, {
			get(_, property) {
				if (property === 'length') return 0;
				if (property === Symbol.toPrimitive) return () => 0;
				if (property === 'is') return () => false;
				return (...args) => {
					calls.push({selector: key, method: String(property), args});
					return chain;
				};
			}
		});

		return chain;
	};

	return {$, calls};
}

test('classic themes add the window resize handler once and still lay out each page', () => {
	for (const name of classicThemes) {
		const page = fakeJQuery();
		let bound = 0;
		const keepWindowSize = () => bound++;
		const noop = () => {};
		const context = new Proxy({$: page.$, window: {}, document: {}, keepWindowSize}, {
			has: () => true,
			get: (target, property) => (property in target ? target[property] : (property === Symbol.unscopables ? undefined : noop))
		});

		const resizes = () => page.calls.filter((call) => call.method === 'trigger' && call.args[0] === 'resize').length;
		const perLoad = [];

		vm.runInNewContext(read(shared) + '\n' + read(`include/themes/${name}/main.js`), vm.createContext(context));

		for (let load = 0; load < 3; load++) {
			const before = resizes();
			context.themeReady();
			perLoad.push(resizes() - before);
		}

		assert.equal(bound, 1, `${name}: one resize handler`);
		// some themes trigger resize for their own layout too; later loads add exactly one more
		assert.deepEqual(perLoad.slice(1), [perLoad[0] + 1, perLoad[0] + 1], `${name}: later page loads re-run the layout`);
	}
});

test('classic theme scripts do not assign undeclared globals or keep dead handlers', () => {
	for (const name of [...classicThemes.map((theme) => `include/themes/${theme}/main.js`), shared]) {
		const source = read(name);

		for (const line of source.split('\n')) {
			assert.doesNotMatch(line, /^\s*(id|text|color|maxWidth)\s*=/, `${name}: ${line.trim()}`);
		}

		assert.doesNotMatch(source, /\$\('\.colordropdown'\)/, `${name}: core handles color selects with dropcolor()`);
	}
});

test('the paper-plane logo uses a single icon class', () => {
	const source = read('include/themes/paper-plane/main.js');
	const icons = [...source.matchAll(/\$\('\.(cactiLoginLogo|cactiLogoutLogo)'\)\.html\("<i class='([^']*)'\/>"\)/g)];

	assert.equal(icons.length, 2);
	for (const [, , classes] of icons) {
		assert.equal(classes, 'ti ti-send');
	}
});

test('handlers bound on every page load replace their earlier copies', () => {
	const watched = {mouseenter: '.tableHeader th', mouseleave: '.tableHeader th', change: ['.import_button', '#drp_action', '#graph_type_id']};

	for (const name of classicThemes) {
		const page = fakeJQuery();
		const noop = () => {};
		const context = new Proxy({$: page.$, window: {}, document: {}, keepWindowSize: noop}, {
			has: () => true,
			get: (target, property) => (property in target ? target[property] : (property === Symbol.unscopables ? undefined : noop))
		});

		vm.runInNewContext(read(shared) + '\n' + read(`include/themes/${name}/main.js`) + '\nthemeReady();', vm.createContext(context));

		for (const call of page.calls.filter((call) => call.method === 'on' || call.method === 'rebind')) {
			const event = String(call.args[0]).split('.')[0];
			const selectors = [].concat(watched[event] || []);

			if (!selectors.includes(call.selector)) continue;

			assert.equal(call.method, 'rebind', `${name}: ${event} on ${call.selector}`);
			assert.match(String(call.args[0]), /\.theme$/, `${name}: only the theme's own handler is replaced`);
		}
	}
});

test('external links in the classic themes carry well-formed target and rel attributes', () => {
	for (const name of [...['cacti', 'raspberry', 'paw', 'deepness', 'emerald', 'paper-plane', 'sunrise'].map((theme) => `include/themes/${theme}/main.js`), shared]) {
		const source = read(name);

		for (const line of source.split('\n')) {
			if (!line.includes('target="_blank')) continue;

			assert.ok(line.includes('target="_blank" rel="noopener"'), `${name}: ${line.trim()}`);
		}
	}
});

test('menu labels that are already HTML-escaped render as their characters in every classic theme', () => {
	// The translated labels reach the page as HTML (for example &#039;), so the menus must insert them as markup.
	// With .text() a label would show the escape code, which is what emerald's own builders did.
	const labels = {treeView: 'Vue d&#039;arbre', listView: 'Liste &amp; filtres', previewView: 'Aper&ccedil;u',
		cactiHome: 'Cacti &amp; Co', cactiProjectPage: 'Page d&#039;accueil', cactiCommunityForum: 'Forum',
		cactiDocumentation: 'Docs', reportABug: 'Signaler un bug', aboutCacti: '&Agrave; propos'};

	for (const name of classicThemes) {
		const markup = [];
		const textCalls = [];
		const chain = new Proxy({}, {get: (_, property) => (...args) => {
			if (property === 'text') textCalls.push(args[0]);
			return chain;
		}});
		const $ = (selector) => {
			if (typeof selector === 'string') markup.push(selector);
			return chain;
		};
		const noop = () => {};
		const context = new Proxy({$, window: {}, document: {}, urlPath: '/', ...labels}, {
			has: () => true,
			get: (target, property) => (property in target ? target[property] : (property === Symbol.unscopables ? undefined : noop))
		});

		vm.runInNewContext(read(shared) + '\n' + read(`include/themes/${name}/main.js`), vm.createContext(context));

		const theme = {graphIds: name === 'emerald' ? true : undefined};
		context.classicThemeGraphMenu(theme);
		context.classicThemeHelpMenu();

		const html = markup.join('\n');

		for (const label of Object.values(labels)) {
			assert.ok(html.includes('>' + label + '<'), `${name}: ${label} is inserted as markup`);
		}

		assert.deepEqual(textCalls, [], `${name}: no label is set with text()`);
	}

	// emerald uses the shared builders instead of its own copies
	const emerald = read('include/themes/emerald/main.js');
	assert.doesNotMatch(emerald, /\.text\(/);
	assert.doesNotMatch(emerald, /graphMenu|helpMenu/);
});

test('cacti and raspberry share one theme script body', () => {
	for (const name of ['cacti', 'raspberry']) {
		assert.match(read(`include/themes/${name}/main.js`), /classicThemePawReady\(\{\}\)/);
	}

	assert.doesNotMatch(read('include/themes/cacti/main.js'), /cactiLoginLogo/);
	assert.doesNotMatch(read('include/themes/raspberry/main.js'), /cactiLoginLogo/);
});
