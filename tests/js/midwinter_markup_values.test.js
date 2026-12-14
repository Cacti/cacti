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
const navigation = read('include/js/navigationBox.js');
const tableLayout = read('include/js/navigationBox.tableLayout.js');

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

function themeContext(globals = {}) {
	const context = {window: globals, ...globals};
	const actions = theme.slice(theme.indexOf('const midwinterThemeActions'), theme.indexOf('];', theme.indexOf('const midwinterThemeActions')) + 2);

	vm.runInNewContext(
		actions.replace('const ', 'var ') + '\n' +
		extract(theme, 'function is_function(') + '\n' +
		extract(theme, 'function midwinterEscape(') + '\n' +
		extract(theme, 'function midwinterThemeSession('), context);

	return context;
}

test('midwinterEscape encodes every character that can leave text or an attribute value', () => {
	const context = themeContext();

	assert.equal(context.midwinterEscape(`<a href="x" id='y'>&\``),
		'&lt;a href=&quot;x&quot; id=&#39;y&#39;&gt;&amp;&#x60;');
	assert.equal(context.midwinterEscape(undefined), '');
	assert.equal(context.midwinterEscape(75), '75');
});

test('the navigation helper encodes the same characters', () => {
	const context = {};

	vm.runInNewContext('var helper = {' + extract(navigation, '_escape(value)') + '};', context);
	assert.equal(context.helper._escape(`"><i x='1'>&\``), '&quot;&gt;&lt;i x=&#39;1&#39;&gt;&amp;&#x60;');
	assert.equal(context.helper._escape(null), '');
});

test('stored theme preferences are rebuilt from known values only', () => {
	const context = themeContext();
	const plain = (value) => JSON.parse(JSON.stringify(value));
	const defaults = {theme: {
		boxes: {animated: 'on'}, color: {mode: 'dark', auto: 'off'},
		controls: {subTitle: 'off', tooltip: 'on'}, font: {zoom: 75}, mobile: {autoTableLayout: 'off'}
	}};

	assert.deepEqual(plain(context.midwinterThemeSession(null)), defaults);
	assert.deepEqual(plain(context.midwinterThemeSession('text')), defaults);
	assert.deepEqual(plain(context.midwinterThemeSession({theme: {font: {zoom: '"><b>'}, color: {mode: '<i>', auto: 1}, boxes: 'x'}})), defaults);

	const kept = {theme: {
		boxes: {animated: 'off'}, color: {mode: 'light', auto: 'on'},
		controls: {subTitle: 'on', tooltip: 'off'}, font: {zoom: 62.5}, mobile: {autoTableLayout: 'on'}
	}};

	assert.deepEqual(plain(context.midwinterThemeSession(kept)), kept);
	assert.equal(context.midwinterThemeSession({theme: {font: {zoom: '87.5'}}}).theme.font.zoom, 87.5);
	assert.equal(context.midwinterThemeSession({theme: {font: {zoom: 400}}}).theme.font.zoom, 75);
});

test('data-func reaches theme actions only', () => {
	const context = themeContext({toggleGuiAnimations: () => {}, loadUrl: () => {}, kioskMode: () => {}});

	assert.equal(context.is_function('toggleGuiAnimations'), true);
	assert.equal(context.is_function('loadUrl'), false);
	assert.equal(context.is_function('kioskMode'), false);
	assert.equal(context.is_function('toggleColorModeAuto'), false, 'listed but not defined');

	for (const name of theme.match(/data-func="([A-Za-z_]+)"/g).map((attribute) => attribute.slice(11, -1))) {
		assert.ok(theme.includes(`'${name}'`), `${name} is used in markup and must be listed`);
	}
});

test('page and stored values are encoded where they are joined into markup', () => {
	assert.match(theme, /href="' \+ midwinterEscape\(\$\(this\)\.attr\('href'\)\) \+ '">' \+ midwinterEscape\(\$\('\.text_' \+ id\)\.text\(\)\)/);
	assert.doesNotMatch(theme, /' \+ \$\('\.text_' \+ id\)\.text\(\) \+ '/);
	assert.match(theme, /mdw\.session = midwinterThemeSession\(stored\)/);
	assert.match(tableLayout, /const title = midwinter\.navigationBox\._escape\(storedTitle\)/);
	assert.match(navigation, /id = String\(id\)\.replace\(\/\[\^\\w-\]\/g, ''\)/);

	for (const name of ['config.status', 'layout.height', 'width', 'layout.align', 'layout.style', 'layout.dock', 'layout.overlay', 'layout.exclusive']) {
		assert.ok(navigation.includes('="${esc(' + name + ')}"'), `${name} must be encoded`);
	}
});

// Builds a cactiButton with a jQuery stand-in that records the markup of each button.
function buttonMarkup(options) {
	const markup = [];
	const button = {on: () => button, appendTo: () => button};
	const context = {
		console: {warn: () => {}, info: () => {}, error: () => {}, log: () => {}},
		$: (selector) => {
			if (typeof selector === 'string' && selector.includes('compact_nav_icon')) {
				markup.push(selector);
				return button;
			}
			return {length: 1, find: () => ({length: 0})};
		}
	};
	context.window = context;
	vm.runInNewContext(navigation + '\nthis.cactiButton = cactiButton;', context);

	const manager = new context.cactiButton();
	options.forEach((option) => manager.add(option));

	return markup;
}

test('a configured hotkey is written to its navigation button as an encoded attribute', () => {
	const markup = buttonMarkup([
		{helper: 'help', destination: '#compact_user_menu', hotkey: 'ALT+SHIFT+4'},
		{helper: 'user', destination: '#compact_user_menu'},
		{helper: 'quote', destination: '#compact_user_menu', hotkey: 'ALT+"><i>'}
	]);

	assert.match(markup[0], /data-hotkey="ALT\+SHIFT\+4"/);
	assert.doesNotMatch(markup[1], /data-hotkey/);
	assert.match(markup[2], /data-hotkey="ALT\+&quot;&gt;&lt;i&gt;"/);
});

test('button titles, helpers and tooltips are encoded for their attributes', () => {
	const [markup] = buttonMarkup([{
		title: 'Tree "A" & <b>',
		helper: 'tree"><i x=\'1\'>',
		tooltip: {off: 'Show "all" <trees>', on: 'Hide'},
		iconClass: 'ti ti-binary-tree" onclick="x',
		destination: '#compact_tab_menu'
	}]);

	assert.match(markup, /data-subtitle="Tree &quot;A&quot; &amp; &lt;b&gt;"/);
	assert.match(markup, /data-helper="tree&quot;&gt;&lt;i x=&#39;1&#39;&gt;"/);
	assert.match(markup, /aria-label="Show &quot;all&quot; &lt;trees&gt;"/);
	assert.match(markup, /<i class="ti ti-binary-tree&quot; onclick=&quot;x"><\/i>/);
	assert.doesNotMatch(markup, /<b>|<i x=|<trees>/);
});

// Builds a cactiBox with a jQuery stand-in that records the markup of the box.
function boxMarkup(options) {
	const markup = [];
	const chain = new Proxy({}, {
		get(_, property) {
			if (property === 'length') return 1;
			return () => chain;
		}
	});
	const context = {
		console: {warn: () => {}, info: () => {}, error: () => {}, log: () => {}},
		$: (selector) => {
			if (typeof selector === 'string' && selector.trim().startsWith('<div class="mdw-ConsoleNavigationBox"')) {
				markup.push(selector);
			}
			return chain;
		},
		Storages: {localStorage: {isSet: () => true, get: () => ({container: 'mdw-SideBarContainer'}), set: () => {}}},
		localStorage: {getItem: () => null, setItem: () => {}},
		addEventListener: () => {},
		dispatchEvent: () => {},
		CustomEvent: function() {},
		document: {querySelector: () => null}
	};
	context.$.contextMenu = () => {};
	context.window = context;
	vm.runInNewContext(navigation + '\nthis.cactiBox = cactiBox;', context);

	new context.cactiBox().add(options);

	return markup[0];
}

test('box titles and helpers are encoded for the box attributes', () => {
	const markup = boxMarkup({
		title: 'L&#039;aide "A" <b>',
		helper: 'dev"><u>',
		pluginType: 'tree"><s>',
		buttons: {close: true, menu: true, search: 'midwinter.navigationBox.tree.search'}
	});

	// data-title is read back with data() and written as markup, so it holds the title encoded once more
	assert.match(markup, /data-title="L&amp;#039;aide &quot;A&quot; &lt;b&gt;"/);
	assert.match(markup, /data-plugin="tree&quot;&gt;&lt;s&gt;"/);
	assert.equal(markup.match(/data-helper="dev&quot;&gt;&lt;u&gt;"/g).length, 5, 'the box and its four header controls');
	assert.doesNotMatch(markup, /<u>|<s>/);
});

test('the user box header read from the page is encoded before it becomes markup', () => {
	const context = {
		$: (selector) => ({text: () => (selector === '.loggedInAs' ? 'Logged in as <b>"admin"</b> & co' : '')}),
		midwinter: {},
		document: {fullscreenEnabled: false}
	};
	context.window = context;

	vm.runInNewContext('midwinter.navigationBox = {' + extract(navigation, '_escape(value)') + '};\n' + read('include/themes/midwinter/config.js') + '\nthis.boxes = uiConfig.boxes;', context);

	const user = context.boxes.find((box) => box.helper === 'user');

	assert.equal(user.header, 'Logged in as &lt;b&gt;&quot;admin&quot;&lt;/b&gt; &amp; co');
});
