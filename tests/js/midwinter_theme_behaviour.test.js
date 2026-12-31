/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const root = path.join(__dirname, '..', '..');
const read = (file) => fs.readFileSync(path.join(root, file), 'utf8');
const theme = read('include/themes/midwinter/main.js');

test('midwinter enables default labels with or without the layout settings', () => {
	const setup = theme.slice(0, theme.indexOf('const registry'));
	const standalone = {};
	vm.runInNewContext(setup, standalone);
	assert.equal(standalone.select2Setup.displayDefaultLabel, true);

	const shared = vm.createContext({});
	vm.runInContext('let select2Setup = { displayDefaultLabel: false };', shared);
	vm.runInContext(setup, shared);
	assert.equal(vm.runInContext('select2Setup.displayDefaultLabel', shared), true);
	assert.equal(Object.hasOwn(shared, 'select2Setup'), false);
});

function extract(source, startText) {
	const start = source.indexOf(startText);
	assert.notEqual(start, -1, `${startText} must exist`);
	let depth = 0;

	for (let offset = source.indexOf('{', start); offset < source.length; offset++) {
		if (source[offset] === '{') depth++;
		if (source[offset] === '}' && --depth === 0) return source.slice(start, offset + 1);
	}

	throw new Error(`Unable to extract ${startText}`);
}

/*
 * A chainable jQuery stand-in. Every method call is recorded with the selector it
 * was made on and returns the same chain. Lengths, elements and data are looked
 * up by selector so a test can describe the page it needs.
 */
function fakeJQuery(page = {}) {
	const lengths = page.lengths || {};
	const elements = page.elements || {};
	const data = page.data || {};
	const calls = [];

	const $ = (selector) => {
		const key = typeof selector === 'string' ? selector : (selector && selector.selector) || 'node';
		const chain = new Proxy({}, {
			get(_, property) {
				if (property === 'length') return lengths[key] || 0;
				if (property === '0') return elements[key];
				if (property === 'hasClass') return () => true;
				if (property === 'is') return () => false;
				if (property === 'data') {
					return (name, value) => {
						const store = data[key] = data[key] || {};
						if (value === undefined) return store[name];
						store[name] = value;
						return chain;
					};
				}

				return (...args) => {
					calls.push({selector: key, method: String(property), args});
					return chain;
				};
			}
		});

		return chain;
	};

	return {$, calls, data};
}

function themeFunctions(names, context) {
	vm.runInNewContext(names.map((name) => extract(theme, `function ${name}(`)).join('\n'), context);
	return context;
}

test('repeated setup on the same content keeps the title, tabs and save row in the top bar', () => {
	const main = {selector: '#main', firstElementChild: {name: 'form'}};
	const page = fakeJQuery({
		lengths: {'#elementsOnTop': 1, '#main div.cactiTableTitleRow': 1, '#main div.saveRow': 1},
		elements: {'#main': main}
	});
	const context = themeFunctions(['setupDefaultElements', 'midwinterContentState', 'midwinterContentChanged'], {
		$: page.$,
		mdw: {domMap: {mdwPopOver: '#mdw-GridContainer-PopOver', cactiBreadcrumb: '#breadCrumbBar', cactiNavRight: '#navigation_right'}},
		midwinter: {navigationBox: {}},
		Storages: {localStorage: {}},
		setTimeout: () => {},
		setNavigationScroll: () => {},
		noFileSelected: ''
	});
	const emptied = () => page.calls.filter((call) => call.selector === '.elementOnTop' && call.method === 'empty').length;
	const moved = () => page.calls.filter((call) => call.selector === '#main div.saveRow' && call.method === 'detach').length;

	context.setupDefaultElements();
	assert.equal(emptied(), 1, 'the first pass lays out the page');
	assert.equal(moved(), 1);

	// a dialog fragment is added to #main and applySkin() runs again
	context.setupDefaultElements();
	assert.equal(emptied(), 1, 'the top bar must not be cleared while #main keeps its content');
	assert.equal(moved(), 1, 'a save row must not be taken from the dialog');

	// a page script replaces #main without loadUrl()
	main.firstElementChild = {name: 'new form'};
	context.setupDefaultElements();
	assert.equal(emptied(), 2, 'new content is laid out again');

	// loadUrl() advances the content version
	page.data['#main'] = {cactiContentVersion: 4};
	context.setupDefaultElements();
	assert.equal(emptied(), 3);

	for (const selector of ['.tableHeader th', '.import_button']) {
		const bindings = page.calls.filter((call) => call.selector === selector && (call.method === 'on' || call.method === 'rebind'));
		assert.ok(bindings.length > 0 && bindings.every((call) => call.method === 'rebind' && /\.theme$/.test(call.args[0])), `${selector} handlers must replace their earlier copies`);
	}

	for (const selector of ['#main div.cactiTableTitleRow', '#main div.saveRow']) {
		const filters = page.calls.filter((call) => call.selector === selector && call.method === 'not');
		assert.ok(filters.length > 0 && filters.every((call) => String(call.args[0]).includes('#cdialog *')), `${selector} must skip dialog content`);
	}
});

test('the page is revealed even when a setup step fails', () => {
	const states = [];
	const context = themeFunctions(['themeReady'], {
		setupTheme: () => { throw new Error('setup failed'); },
		themeLoader: (state) => states.push(state),
		console: {log: () => {}}
	});

	assert.throws(() => context.themeReady(), /setup failed/);
	assert.deepEqual(states, ['off']);
});

// CSS.escape() as the CSSOM specification defines it, for the vm context.
function cssEscape(value) {
	const string = String(value);
	let result = '';

	for (let i = 0; i < string.length; i++) {
		const code = string.charCodeAt(i);
		const digit = code >= 0x30 && code <= 0x39;

		if (code === 0) result += '�';
		else if ((code >= 0x1 && code <= 0x1f) || code === 0x7f || (i === 0 && digit) || (i === 1 && digit && string.charCodeAt(0) === 0x2d)) result += '\\' + code.toString(16) + ' ';
		else if (i === 0 && string.length === 1 && code === 0x2d) result += '\\-';
		else if (code >= 0x80 || code === 0x2d || code === 0x5f || digit || (code >= 0x41 && code <= 0x5a) || (code >= 0x61 && code <= 0x7a)) result += string.charAt(i);
		else result += '\\' + string.charAt(i);
	}

	return result;
}

/*
 * Reads the value of a selector's href attribute condition the way a CSS parser
 * reads a double-quoted string. Returns null when an unescaped quote ends the
 * string early or the selector does not close after it.
 */
function hrefValue(selector) {
	const start = selector.indexOf('a[href') + 'a[href'.length + 3;
	assert.equal(selector[start - 1], '"', selector);
	let value = '';

	for (let i = start; i < selector.length; i++) {
		if (selector[i] === '\\') {
			const hex = /^[0-9a-fA-F]{1,6} ?/.exec(selector.slice(i + 1));

			if (hex) {
				value += String.fromCodePoint(parseInt(hex[0], 16));
				i += hex[0].length;
			} else {
				value += selector[++i];
			}
		} else if (selector[i] === '"') {
			return selector.slice(i) === '"]' ? value : null;
		} else {
			value += selector[i];
		}
	}

	return null;
}

function breadcrumbSelectors(location, extra = {}) {
	const selectors = [];
	const context = themeFunctions(['updateNavigation'], Object.assign({
		$: (selector) => {
			selectors.push(selector);
			return {first: () => ({length: 0})};
		},
		CSS: {escape: cssEscape},
		window: {location},
		midWinterNavigation: () => {}
	}, extra));

	context.updateNavigation();
	return selectors;
}

test('the breadcrumb lookup builds complete selectors and tolerates a page without cactiAction', () => {
	const selectors = breadcrumbSelectors({pathname: '/cacti/host.php', search: '?action=edit'});
	assert.equal(selectors.length, 5);

	for (const selector of selectors) {
		assert.match(selector, /^\[class\^="mdw-ConsoleNavigationBox"\] a\[href[$^]="/, selector);
		assert.notEqual(hrefValue(selector), null, selector);
	}

	assert.equal(hrefValue(selectors[3]), '/cacti/host.php?action=');
});

test('the breadcrumb lookup escapes the page address it puts in a selector', () => {
	const location = {pathname: '/cacti/plugins/x"]y/page.php', search: '?filter=a\\b"]&x=\'1\''};
	const selectors = breadcrumbSelectors(location, {cactiAction: 'edit"]'});

	assert.deepEqual(selectors.map(hrefValue), [
		location.pathname + location.search,
		location.pathname,
		location.pathname + 'index.php',
		location.pathname + '?action=edit"]',
		location.pathname
	]);
});

test('themeLoader reads the theme state it writes', () => {
	const attributes = {'data-theme-state': 'ready'};
	const document = {documentElement: {
		getAttribute: (name) => attributes[name] ?? null,
		setAttribute: (name, value) => { attributes[name] = value; }
	}};
	const context = themeFunctions(['themeLoader', 'setDocumentAttribute', 'getDocumentAttribute'], {document});

	context.themeLoader('on');
	assert.equal(attributes['data-theme-state'], 'ready', 'a ready page is not hidden again');

	context.themeLoader('on', true);
	assert.equal(attributes['data-theme-state'], 'loading');
});

const navigation = read('include/js/navigationBox.js');

function navigationClasses(globals = {}) {
	const context = {console: {warn: () => {}, info: () => {}, error: () => {}, log: () => {}}, ...globals};
	context.window = context;
	vm.runInNewContext(navigation + '\nthis.cactiNavigation = cactiNavigation; this.cactiButton = cactiButton; this.cactiBox = cactiBox;', context);
	return context;
}

test('the hotkey dispatcher matches buttons by value and ignores events it cannot read', () => {
	let listener;
	const clicked = [];
	const buttons = [{dataset: {hotkey: 'ALT+SHIFT+C'}, name: 'color'}, {dataset: {hotkey: 'ALT+SHIFT+1'}, name: 'panels'}];
	const document = {
		activeElement: {tagName: 'BODY'},
		addEventListener: (type, handler) => { listener = handler; },
		querySelectorAll: (selector) => {
			assert.equal(selector, '[data-hotkey]');
			return buttons;
		},
		querySelector: () => { throw new Error('selectors must not be built from key names'); }
	};
	const context = {
		mdw: {actions: {}, cache: {}},
		document,
		$: (element) => ({trigger: () => clicked.push(element.name)}),
		console: {log: () => {}}
	};

	vm.runInNewContext(extract(theme, 'mdw.actions.initHotKeys = function'), context);
	context.mdw.actions.initHotKeys();

	const press = (event) => listener({preventDefault: () => {}, stopImmediatePropagation: () => {}, ...event});

	// macOS reports a composed character for Alt+Shift+C
	press({altKey: true, shiftKey: true, key: 'Ç', code: 'KeyC'});
	press({altKey: true, shiftKey: true, key: '!', code: 'Digit1'});
	assert.deepEqual(clicked, ['color', 'panels']);

	assert.doesNotThrow(() => press({}), 'autofill events carry no key');
	assert.doesNotThrow(() => press({shiftKey: true, key: '"', code: 'Quote'}));

	document.activeElement = {tagName: 'DIV', isContentEditable: true};
	press({altKey: true, shiftKey: true, key: 'C', code: 'KeyC'});
	assert.deepEqual(clicked, ['color', 'panels'], 'editable content keeps its keys');
});

test('menu links close the open box through the box manager and leave modified clicks to the browser', () => {
	let handler;
	const loaded = [];
	let closed = 0;
	const anchors = {not: () => anchors, rebind: (type, callback) => { handler = callback; return anchors; }};
	const link = {href: 'host.php'};
	const context = themeFunctions(['updateAjaxAnchors'], {
		$: (selector) => {
			if (selector === link) {
				return {attr: () => link.href, hasClass: () => false};
			}
			return typeof selector === 'string' && selector.startsWith('a.pic') ? anchors : {removeClass: () => {}};
		},
		mdw: {obj: {ctrl: {nav: {closeAllBoxes: () => closed++}}}},
		shouldCaptureClick: (event) => !(event.shiftKey || event.altKey || event.ctrlKey || event.metaKey),
		basename: (href) => href,
		loadUrl: (options) => loaded.push(options.url)
	});

	context.updateAjaxAnchors();

	let prevented = false;
	handler.call(link, {ctrlKey: true, preventDefault: () => { prevented = true; }, stopPropagation: () => {}});
	assert.equal(prevented, false, 'a ctrl-click opens a new tab');
	assert.deepEqual(loaded, []);

	handler.call(link, {preventDefault: () => {}, stopPropagation: () => {}});
	assert.deepEqual(loaded, ['host.php']);
	assert.equal(closed, 1, 'the box is closed, not only hidden');
});

test('the console button closes boxes through the box manager', () => {
	const setup = extract(theme, 'function setupTheme(');

	assert.doesNotMatch(setup, /\[class\^="cactiConsoleNavigation"\]/);
	assert.match(setup, /\$\("#navBackdrop"\)\.on\('click', function\(\) \{\s*\/\*[^*]*\*\/\s*if \(mdw\.obj\.ctrl\.nav\) \{\s*mdw\.obj\.ctrl\.nav\.closeAllBoxes\(\);/);
});

function mediaQueries(matches = false) {
	const created = [];
	const matchMedia = () => {
		const listeners = new Set();
		const query = {
			matches,
			listeners,
			addEventListener: (type, listener) => listeners.add(listener),
			removeEventListener: (type, listener) => listeners.delete(listener)
		};
		created.push(query);
		return query;
	};
	const active = () => created.reduce((total, query) => total + query.listeners.size, 0);

	return {matchMedia, active};
}

test('the system color listener is added once and can be removed again', () => {
	const media = mediaQueries(true);
	const checked = [];
	const context = themeFunctions(['detectSystemColorSetup'], {
		window: {matchMedia: media.matchMedia},
		Storages: {localStorage: {}},
		mdw: {cache: {}, session: {theme: {color: {mode: 'light'}}}},
		checkThemeColorSetup: (mode) => checked.push(mode)
	});

	context.detectSystemColorSetup('on');
	context.detectSystemColorSetup('on');
	context.detectSystemColorSetup('on');
	assert.equal(media.active(), 1, 'page loads must not add more listeners');

	context.detectSystemColorSetup('off');
	assert.equal(media.active(), 0, 'turning automatic mode off removes the listener');
	assert.deepEqual(checked, ['dark', 'dark', 'dark', 'light']);
});

test('the applied color mode is stored and the display mode listener is added once', () => {
	const media = mediaQueries();
	const stored = [];
	const graphs = [];
	const attributes = {};
	const context = themeFunctions(['checkThemeColorSetup', 'checkPWADisplayMode'], {
		window: {matchMedia: media.matchMedia},
		document: {documentElement: {getAttribute: () => 'light'}},
		mdw: {cache: {}, session: {theme: {color: {mode: 'light'}}}},
		getCookieValue: () => 'light',
		refreshLocalStorage: () => stored.push(context.mdw.session.theme.color.mode),
		setDocumentAttribute: (name, value) => { attributes[name] = value; },
		setCookieValue: () => {},
		initializeGraphs: (refresh) => graphs.push(refresh)
	});

	context.checkThemeColorSetup('dark');
	assert.deepEqual(stored, ['dark'], 'the detected mode is what gets stored');
	assert.equal(context.mdw.session.theme.color.mode, 'dark');

	context.checkPWADisplayMode();
	context.checkPWADisplayMode();
	assert.equal(media.active(), 1);
	assert.equal(attributes['theme-pwa'], 'off');
});

test('a script is recorded as loaded only when its request succeeds', () => {
	const requests = [];
	const context = themeFunctions(['loadScript'], {
		urlPath: '/cacti/',
		mdw: {cache: {classes: []}},
		$: {ajax: (options) => { requests.push(options); return {fail: () => {}}; }}
	});

	context.loadScript('config', 'include/themes/midwinter/config.js');
	assert.equal(requests.length, 1);
	assert.deepEqual([...context.mdw.cache.classes], [], 'nothing is recorded before the response');

	requests[0].success();
	assert.deepEqual([...context.mdw.cache.classes], ['config']);
});

test('theme actions replace only their own handlers and leave the graph page alone', () => {
	const page = fakeJQuery();
	const listeners = [];
	const context = themeFunctions(['setupThemeActions'], {
		$: page.$,
		document: {addEventListener: (type) => listeners.push(type)},
		fullScreenChangeHandler: () => {},
		mdw: {}
	});

	context.setupThemeActions();

	const offCalls = page.calls.filter((call) => call.method === 'off');
	// click and change for the theme controls, plus change and input for the zoom slider
	assert.equal(offCalls.length, 3);
	for (const call of offCalls) {
		assert.match(String(call.args[0]), /^(click|change)\.mdwTheme( input\.mdwTheme)?$/, 'other handlers on these elements must stay bound');
	}
	assert.equal(offCalls.filter((call) => call.args[0] === 'change.mdwTheme input.mdwTheme').length, 1);

	assert.equal(page.calls.some((call) => call.selector === '.graphPage'), false);

	// the fullscreen listener is added once, however often the theme actions are set up
	context.setupThemeActions();
	assert.deepEqual(listeners, ['fullscreenchange']);
});

test('the fullscreen handler updates the button that config.js creates', () => {
	const config = read('include/themes/midwinter/config.js');
	const helper = config.match(/helper: "(full[a-z]+)",\s*tooltip: \{ "on" : "Exit Full screen"/i)[1];
	const selectors = [];
	const icon = {removeClass: () => icon, addClass: () => icon};
	const context = themeFunctions(['fullScreenChangeHandler'], {
		document: {fullscreenElement: {}},
		$: (selector) => { selectors.push(selector); return icon; }
	});

	context.fullScreenChangeHandler();
	context.document.fullscreenElement = null;
	context.fullScreenChangeHandler();

	assert.deepEqual(selectors, Array(2).fill(`.compact_nav_icon[data-helper="${helper}"]>i`));
});

test('the shipped navigation has one tree box and every box has a button', () => {
	// config.js may encode values it reads from the page with the navigation helper
	const context = {$: () => ({text: () => ''}), document: {}, midwinter: {navigationBox: {_escape: (value) => String(value)}}};
	context.window = context;
	vm.runInNewContext(read('include/themes/midwinter/config.js') + '\nthis.uiConfig = uiConfig;', context);

	const {boxes, buttons} = context.uiConfig;
	const helpers = buttons.map((button) => button.helper);

	assert.equal(boxes.filter((box) => box.type === 'tree').length, 1);
	assert.equal(new Set(helpers).size, helpers.length, 'button helpers are unique');

	for (const box of boxes.filter((box) => !box.type)) {
		assert.ok(helpers.includes(box.helper), `${box.helper} needs a button`);
	}

	for (const box of boxes.filter((box) => box.type && box.overrides && box.overrides.helper)) {
		assert.ok(helpers.includes(box.overrides.helper), `${box.overrides.helper} needs a button`);
	}

	assert.ok(helpers.every((helper) => helper !== 'another'), 'no button without a box or action');
});

/*
 * A jQuery stand-in for the navigation classes. Each selector gets a chain whose
 * properties come from the matching entry in `page` (by exact selector or by a
 * function), and every other method records its call and returns the chain.
 */
function navigationPage(page) {
	const calls = [];
	const chain = (key, values = {}) => new Proxy({}, {
		get(_, property) {
			if (property in values) return values[property];
			if (property === 'length') return 1;
			return (...args) => {
				calls.push({selector: key, method: String(property), args});
				return chain(key);
			};
		}
	});
	const $ = (selector) => {
		if (selector && selector.__chain) return selector;
		const key = typeof selector === 'string' ? selector : 'node';
		return chain(key, typeof page === 'function' ? page(key, chain) || {} : page[key] || {});
	};
	$.contextMenu = (options) => calls.push({selector: 'contextMenu', method: 'contextMenu', args: [options]});

	return {$, calls};
}

function boxEnvironment(saved, page) {
	const storage = {container: 'mdw-SideBarContainer', dock: {enabled: true, top: true, left: true, right: true, bottom: true}, overlay: {enabled: true}, window: {enabled: false}};
	const nav = navigationPage(page);

	return Object.assign(navigationClasses({
		$: nav.$,
		Storages: {localStorage: {isSet: () => true, get: () => storage, set: () => {}}},
		localStorage: {getItem: () => JSON.stringify(saved), setItem: () => {}},
		addEventListener: () => {},
		dispatchEvent: () => {},
		CustomEvent: function() {},
		document: {querySelector: () => null}
	}), {calls: nav.calls});
}

test('a box stored as open in the sidebar starts closed, a docked box keeps its state', () => {
	const markup = [];
	const page = (key) => {
		if (key.trim().startsWith('<div class="mdw-ConsoleNavigationBox"')) {
			markup.push(key);
		}
	};
	const context = boxEnvironment({
		filter: {style: 'overlay', status: 'open'},
		docked: {style: 'dock', dock: 'top-left', status: 'open'}
	}, page);
	const boxes = new context.cactiBox();

	boxes.add({title: 'Filter', helper: 'filter', buttons: {close: false, menu: false, search: ''}});
	boxes.add({title: 'Docked', helper: 'docked', buttons: {close: false, menu: false, search: ''}});

	assert.match(markup[0], /data-status="closed"/);
	assert.match(markup[1], /data-status="open"/);
});

test('docking a box selects its button and keeps the box when the dock side is missing', () => {
	for (const docks of [true, false]) {
		const box = {dataset: {helper: 'filter', dock: 'top-left'}};
		const $box = {
			__chain: true,
			attr: (name) => ({'data-dock': 'top-left', 'class': 'mdw-ConsoleNavigationBox', 'data-helper': 'filter'})[name],
			parent: () => ({is: () => false, find: () => ({each: () => {}})}),
			detach: () => { detached++; return {appendTo: () => {}}; }
		};
		let detached = 0;
		const context = boxEnvironment({}, (key) => {
			if (key === '#mdw-DockLeft > .mdw-DockInnerTop') {
				return {length: docks ? 1 : 0, siblings: () => ({eq: () => ({find: () => ({length: 0}), toggleClass: () => {}})}), find: () => ({length: 0}), toggleClass: () => {}};
			}
		});
		const boxes = new context.cactiBox();

		boxes.add({title: 'Filter', helper: 'filter', buttons: {close: false, menu: true, search: ''}});

		const menu = context.calls.find((call) => call.method === 'contextMenu').args[0];
		menu.items.style.items.dock.callback('dock', {$trigger: {parents: () => [box], closest: () => $box}});

		const buttons = context.calls.filter((call) => call.selector.startsWith('[class^="compact_nav_icon"]') && call.method === 'toggleClass');

		if (docks) {
			assert.equal(detached, 1);
			assert.deepEqual(buttons.map((call) => call.selector), ['[class^="compact_nav_icon"][data-helper="filter"]']);
		} else {
			assert.equal(detached, 0, 'the box must stay in the document');
		}
	}

	assert.doesNotMatch(extract(navigation, '#moveToDock($box'), /console\.log/);
});

function tableLayoutPage(stored, locale) {
	const written = [];
	const table = {attributes: {}, classes: [], attr(name, value) { this.attributes[name] = value; return this; }, addClass(name) { this.classes.push(name); return this; }};
	const header = (title) => ({
		__th: true,
		hasClass: (name) => name === 'sortable',
		find: (selector) => selector === 'i:first'
			? {parent: () => ({text: () => title})}
			: {attr: () => title.toLowerCase()},
		text: () => title
	});
	const ths = [header('Name'), header('Status'), header('Hosts')];
	const headerRow = {
		length: 1,
		closest: () => table,
		find: () => ({each: (callback) => ths.forEach((th, index) => callback.call(th, index))})
	};
	const context = {
		$: (selector) => (selector && selector.__th) ? selector : {first: () => headerRow},
		window: {location: {pathname: '/cacti/host.php'}},
		sessionLocale: locale,
		Storages: {localStorage: {get: () => stored, set: (key, value) => written.push(JSON.parse(value))}},
		midwinter: {navigationBox: {registerPlugin: () => {}, _escape: (value) => String(value)}}
	};

	vm.runInNewContext(read('include/js/navigationBox.tableLayout.js'), context);

	return {html: context.midwinter.navigationBox.table.content({}), table, written};
}

test('stored hidden columns are hidden again when the table is shown', () => {
	const stored = JSON.stringify([['no-col3', 'x" onclick="'], [[1, 'name', 'Name', 1, 1], [2, 'status', 'Status', 1, 1], [3, 'hosts', 'Hosts', 1, 0]], 'en-US']);
	const {table, html, written} = tableLayoutPage(stored, 'en-US');

	assert.deepEqual(table.classes, ['no-col3'], 'only column classes are applied');
	assert.match(html, /data-column="3"\s*\n\s*\n/, 'the hidden column is shown unchecked');
	assert.deepEqual(written, [], 'nothing is rebuilt in the same language');
});

test('column titles are read again after a language change, keeping hidden columns', () => {
	const stored = JSON.stringify([['no-col2'], [[1, 'name', 'Nom', 1, 1], [2, 'status', 'Etat', 1, 0], [3, 'hosts', 'Hotes', 1, 1]], 'fr-FR']);
	const {table, html, written} = tableLayoutPage(stored, 'en-US');

	assert.equal(written.length, 1);
	assert.deepEqual(written[0][0], ['no-col2']);
	assert.deepEqual(written[0][1].map((column) => [column[2], column[4]]), [['Name', 1], ['Status', 0], ['Hosts', 1]]);
	assert.equal(written[0][2], 'en-US');
	assert.match(html, /<span>Status<\/span>/);
	assert.doesNotMatch(html, /Etat/);
	assert.deepEqual(table.classes, ['no-col2']);
});

test('moving the filter into its box leaves the rest of the page alone', () => {
	const touched = [];
	const container = {detach: () => container};
	const filter = {length: 1, first: () => filter, closest: () => container};
	const main = {length: 1, 0: {}, data: () => 1};
	const context = {
		$: (selector) => {
			touched.push(selector);
			if (selector === '#main') return main;
			if (selector === '#main .filterTable') return filter;
			// the first div of #main holds a second filter table
			return {length: 1, find: () => ({closest: () => ({length: 1})}), first: () => ({length: 1}), detach: () => ({appendTo: () => {}}), removeClass: () => {}};
		},
		midwinter: {navigationBox: {registerPlugin: () => {}}}
	};

	vm.runInNewContext(read('include/js/navigationBox.tableFilter.js'), context);

	const box = {data: (name, value) => (value === undefined ? undefined : box)};
	assert.equal(context.midwinter.navigationBox.filter.content(box), container);
	assert.deepEqual(touched, ['#main', '#main .filterTable'], 'no other element is detached or discarded');
});
