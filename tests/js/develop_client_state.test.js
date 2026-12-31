/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');
const { layoutWindow, root } = require('./helpers/layout');

function source(file) {
	return fs.readFileSync(path.join(root, file), 'utf8');
}

function functionAt(text, start) {
	assert.ok(start >= 0);
	const body = text.indexOf('{', start);
	let depth = 0;
	for (let offset = body; offset < text.length; offset++) {
		if (text[offset] === '{') depth++;
		if (text[offset] === '}' && --depth === 0) return text.slice(start, offset + 1);
	}
	throw new Error('Unclosed production function');
}

function load(file, names, globals) {
	const text = source(file);
	const context = vm.createContext(globals);
	for (const name of names) {
		vm.runInContext(functionAt(text, text.indexOf(`function ${name}(`)), context);
	}
	return context;
}

test('fullscreen controls reconcile state after successful and rejected requests', async () => {
	for (const fullscreen of [false, true]) {
		for (const rejected of [false, true]) {
			let entries = 0;
			let exits = 0;
			let updates = 0;
			const result = () => rejected ? Promise.reject(new Error('Browser denied request')) : Promise.resolve();
			const context = load('include/themes/midwinter/main.js', ['fullScreen'], {
				document: {
					fullscreenElement: fullscreen,
					documentElement: { requestFullscreen: () => { entries++; return result(); } },
					exitFullscreen: () => { exits++; return result(); },
				},
				fullScreenChangeHandler: () => { updates++; },
			});
			context.fullScreen({});
			await new Promise(resolve => setImmediate(resolve));
			assert.equal(entries, fullscreen ? 0 : 1);
			assert.equal(exits, fullscreen ? 1 : 0);
			assert.equal(updates, 1);
		}
	}
	const context = load('include/themes/midwinter/main.js', ['fullScreen'], {
		document: { fullscreenElement: true },
	});
	assert.doesNotThrow(() => context.fullScreen({}));
});

test('toast accepts primitive and boxed strings without leaking global state', () => {
	const text = source('include/js/ui-notices.js');
	const start = text.indexOf('function(options)');
	let rendered;
	const jquery = {
		extend: (...options) => Object.assign({}, ...options),
		toast: options => { rendered = options; return options; },
	};
	const toast = vm.runInNewContext(`(${functionAt(text, start)})`, { $: jquery, String });
	for (const value of ['plain', new String('boxed'), { text: 'configured' }, undefined]) {
		toast(value);
		assert.equal(typeof rendered.text, 'string');
		assert.equal(rendered.text, value === undefined ? 'No text was set, please check the usage of showToast' : typeof value === 'object' && !(value instanceof String) ? value.text : String(value));
	}
});

test('realtime requests stop Pace for countdown, initial load and refresh', (t) => {
	for (const action of ['countdown', 'initial', 'refresh']) {
		let stops = 0;
		let requested;
		const window = layoutWindow(t, {
			html: '<input id="graph_start" value="60"><input id="ds_step" value="5"><input id="size" value="50"><input id="local_graph_id" value="42">',
			scripts: ['include/layout.js', 'include/realtime.js'],
			globals: { Pace: { stop: () => { stops++; } } },
		});

		window.$.getJSON = (url) => { requested = url; return { done: () => ({ fail: () => {} }) }; };
		window.imageOptionsChanged(action);
		assert.equal(stops, 1);
		assert.match(requested, new RegExp(`action=${action}&`));
		assert.match(requested, /local_graph_id=42&/);
		assert.match(requested, /&size=50(&|$)/);
	}
});

test('Sunrise scroll indicator covers horizontal and vertical scrolling', () => {
	const text = source('include/themes/sunrise/main.js');
	const marker = ".rebind('scroll', ";
	const start = text.indexOf(marker) + marker.length;
	for (const x of [0, 10]) {
		for (const y of [0, 10]) {
			let color;
			const callback = vm.runInNewContext(`(${functionAt(text, start)})`, {
				$: selector => selector === '#navigation_right'
					? { scrollLeft: () => x, scrollTop: () => y }
					: { css: styles => { color = styles.color; } },
			});
			callback({});
			assert.equal(color, x === 0 && y === 0 ? '' : '#93CEFF');
		}
	}
});

test('navigation membership handles the console, matching and absent links', (t) => {
	const window = layoutWindow(t, { html: '<div id="navigation"><a href="host.php"></a><a href="graphs.php"></a></div>' });

	for (const [url, expected] of [['index.php', true], ['/cacti/index.php', true], ['graphs.php', true], ['missing.php', false]]) {
		assert.equal(window.userMenuNavigationExists(url), expected);
	}
});

test('wide tables restore hidden cells even when their column indexes exceed nine', (t) => {
	const shown = [0, 1, 10, 11];
	const locked = [0, 10];
	const indexes = Array.from({ length: 12 }, (_, index) => index);
	const window = layoutWindow(t, {
		html: '<table id="wide"><tr>' + indexes.map((index) => `<th${locked.includes(index) ? ' class="noHide"' : ''}${index === 11 ? ' class="tableSubHeaderCheckbox"' : ''}${shown.includes(index) ? '' : ' style="display:none"'}>h${index}</th>`).join('') + '</tr>' +
			'<tr>' + indexes.map((index) => `<td${shown.includes(index) ? '' : ' style="display:none"'}>c${index}</td>`).join('') + '</tr></table>',
		globals: { hScroll: false },
	});
	const hidden = (selector) => [...window.document.querySelectorAll(selector)].filter((cell) => cell.style.display === 'none');

	// happy-dom has no layout engine and does not evaluate :visible/:hidden: give
	// jQuery a table width, a text width and a visibility rule based on the
	// inline display these cells carry.
	const is = window.$.fn.is;

	window.$.fn.width = () => 300;
	window.$.textMetrics = () => ({ width: 5 });
	window.$.fn.is = function (selector) {
		if ((selector === ':visible' || selector === ':hidden')) {
			return (this[0].style.display !== 'none') === (selector === ':visible');
		}

		return is.call(this, selector);
	};

	assert.equal(hidden('th').length, 8);
	assert.equal(hidden('td').length, 8);
	window.tuneTable(window.$('#wide'), 500);
	assert.equal(hidden('th').length, 0);
	assert.equal(hidden('td').length, 0);
});

test('realtime shutdown restores snapshots populated by the layout click handler', (t) => {
	const initial = '<img id="graph_42" alt="Traffic graph">';
	const window = layoutWindow(t, {
		html: '<input id="date1" value="2020-01-15 13:30:00"><input id="date2" value="2020-01-15 14:30:00">' +
			'<a id="graph_42_realtime"><span class="iconLabel">Realtime</span></a><div id="wrapper_42">' + initial + '</div>',
		scripts: ['include/layout.js', 'include/realtime.js'],
		globals: { realtimeLabel: 'Realtime', realtimeStopLabel: 'Stop Realtime', pageName: 'graph_view.php' },
	});
	const wrapper = window.document.getElementById('wrapper_42');
	const label = window.document.querySelector('#graph_42_realtime .iconLabel');
	let filters = 0;
	let closed = 0;
	let labelRefreshes = 0;

	Object.assign(window, {
		closeGraphDrilldown: () => { closed++; },
		labelVisibleGraphActions: () => { labelRefreshes++; },
		setFilters: () => { filters++; },
		tuneFilter: () => {},
		realtimeGrapher: () => {},
	});
	window.$.ajaxQ = { abortAll: () => {} };
	window.$.fn.tooltip = function () { return this; };
	window.$.fn.zoom = function () { return this; };

	window.initializeGraphs();
	filters = 0;
	labelRefreshes = 0;
	window.$('#graph_42_realtime').trigger(window.$.Event('click', { which: 1 }));
	assert.equal(window.realtimeArray[42], true);
	assert.equal(window.keepRealtime[42], wrapper.innerHTML);
	assert.equal(wrapper.querySelector('#graph_42').getAttribute('alt'), 'Traffic graph');
	assert.equal(label.textContent, 'Stop Realtime');
	assert.equal(closed, 1);

	const snapshot = wrapper.innerHTML;

	wrapper.innerHTML = 'realtime frame';
	window.stopRealtime();
	assert.equal(wrapper.innerHTML, snapshot);
	assert.equal(window.realtimeArray[42], false);
	assert.equal(label.textContent, 'Realtime');
	assert.equal(filters, 2);
	assert.equal(labelRefreshes, 2);
});
