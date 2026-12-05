'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.resolve(__dirname, '../..');
const midwinterJs = fs.readFileSync(path.join(root, 'include/themes/midwinter/main.js'), 'utf8');

function extractFunction(src, name) {
	const marker = `function ${name}(`;
	const start = src.indexOf(marker);
	assert.notEqual(start, -1, `Missing function ${name}`);
	let depth = 0;
	let inBody = false;
	for (let i = start; i < src.length; i++) {
		if (src[i] === '{') {
			depth++;
			inBody = true;
		} else if (src[i] === '}') {
			depth--;
			if (inBody && depth === 0) {
				return src.slice(start, i + 1);
			}
		}
	}
	throw new Error(`Unclosed function ${name}`);
}

function testMidwinterBehavioralFunctions() {
	const listenerRegistry = { change: [] };
	let themeSetupCalls = [];
	const classesAdded = [];
	const classesRemoved = [];

	const fakeQueryResult = (selector) => {
		const obj = {
			length: selector === '#mdw-GridContainer-PopOver' ? 0 : 1,
			removeClass(cls) { classesRemoved.push(cls); return obj; },
			addClass(cls) { classesAdded.push(cls); return obj; },
			attr() { return obj; },
			css() { return obj; },
			removeAttr() { return obj; },
		};
		return obj;
	};

	const context = {
		mdw: {
			cache: { classes: [] },
			session: { theme: { color: { mode: 'dark' } } },
			fullscreenListenerAdded: false,
		},
		urlPath: '/cacti/',
		document: {
			fullscreenElement: { id: 'main' },
			activeElement: null,
			addEventListener() {},
		},
		window: {
			matchMedia() {
				return {
					matches: true,
					addEventListener(type, fn) { listenerRegistry[type].push(fn); },
					removeEventListener(type, fn) {
						listenerRegistry[type] = listenerRegistry[type].filter((f) => f !== fn);
					},
				};
			},
		},
		$: Object.assign(fakeQueryResult, {
			ajax(opts) {
				// Simulate async success callback NOT invoked immediately
				context._pendingAjax = opts;
				return { fail() {} };
			},
		}),
		checkThemeColorSetup(mode) { themeSetupCalls.push(mode); },
	};

	const snippet = [
		'const _systemColorListener = (e) => { checkThemeColorSetup((e.matches) ? \'dark\' : \'light\'); };',
		extractFunction(midwinterJs, 'detectSystemColorSetup'),
		extractFunction(midwinterJs, 'fullScreenChangeHandler'),
		extractFunction(midwinterJs, 'loadScript'),
	].join('\n\n');

	vm.runInNewContext(snippet, context);

	// 1. detectSystemColorSetup registers once and removes cleanly
	context.detectSystemColorSetup('on');
	context.detectSystemColorSetup('on');
	assert.equal(listenerRegistry.change.length, 1);
	context.detectSystemColorSetup('off');
	assert.equal(listenerRegistry.change.length, 0);
	assert.deepEqual(themeSetupCalls, ['dark', 'dark', 'dark']);

	// 2. fullScreenChangeHandler toggles minimize when fullscreenElement is set
	context.fullScreenChangeHandler();
	assert.ok(classesRemoved.includes('ti-maximize'));
	assert.ok(classesAdded.includes('ti-minimize'));

	// 3. loadScript only pushes className inside AJAX success callback
	context.loadScript('Chart', 'js/chart.js');
	assert.deepEqual(context.mdw.cache.classes, []);
	assert.equal(typeof context._pendingAjax.success, 'function');
	context._pendingAjax.success();
	assert.deepEqual(context.mdw.cache.classes, ['Chart']);
}

testMidwinterBehavioralFunctions();
console.log('theme_develop_application tests passed');
