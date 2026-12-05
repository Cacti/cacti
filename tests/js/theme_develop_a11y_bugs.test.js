'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.resolve(__dirname, '../..');

function readThemeFile(relPath) {
	return fs.readFileSync(path.join(root, 'include/themes', relPath), 'utf8');
}

function testMidwinterMainJs() {
	const src = readThemeFile('midwinter/main.js');

	// Valid JavaScript syntax
	new vm.Script(src, { filename: 'include/themes/midwinter/main.js' });

	assert.match(src, /document\.activeElement\s*&&\s*\['INPUT',\s*'TEXTAREA',\s*'SELECT'\]\.includes\(document\.activeElement\.tagName\)/);
	assert.doesNotMatch(src, /alert\(\)/);
	assert.match(src, /if\s*\(!mdw\.fullscreenListenerAdded\)/);
	assert.match(src, /const _systemColorListener\s*=/);
	assert.match(src, /if\s*\(popover\.length\s*>\s*0\s*&&\s*screenOverlay\.length\s*>\s*0\)/);
	assert.match(src, /if\s*\(popover\.length\s*>\s*0\)/);
	assert.match(src, /data-helper="fullscreen"/);
	assert.match(src, /success:\s*function\s*\(\)\s*\{\s*mdw\.cache\.classes\.push\(className\);/);
	assert.doesNotMatch(src, /a\[href[\^$]="[^"]+"\)/);
	assert.doesNotMatch(src, /<\/\s*>/);
	assert.doesNotMatch(src, /ti-user-edit""/);
	assert.doesNotMatch(src, /input\[id="filterd?"\]\s*>\s*i/);
}

function testOtherThemesJsAndCss() {
	const configJs = readThemeFile('midwinter/config.js');
	assert.doesNotMatch(configJs, /helper:\s*'another1'/);

	const colorsCss = readThemeFile('midwinter/css/pre/colors.css');
	assert.doesNotMatch(colorsCss, /hsla\([^,]+,[^,]+,[^,)]+\)/);
	assert.match(colorsCss, /--table-selected:\s*hsl\(var\(--special2-hue\),\s*69%,\s*12%\)/);

	const coreCss = readThemeFile('midwinter/css/media/core.css');
	assert.doesNotMatch(coreCss, /\.radioSwitch input\s*\{\s*display:\s*none;/);
	assert.match(coreCss, /&:focus-visible\s*\{\s*outline:\s*2px solid var\(--border-color-highlight\);/);

	const drpCss = readThemeFile('midwinter/css/media/daterangepicker.css');
	assert.doesNotMatch(drpCss, /outline:\s*0;/);

	for (const theme of ['cacti', 'deepness', 'paw', 'raspberry']) {
		const js = readThemeFile(`${theme}/main.js`);
		new vm.Script(js, { filename: `include/themes/${theme}/main.js` });
		assert.doesNotMatch(js, /cactiPageBottom"><\/a><\/div>/);
		assert.doesNotMatch(js, /\.css\('font-size:\s*20px'\)/);
		assert.doesNotMatch(js, /target="_blank\s+rel=/);
	}

	const darkJs = readThemeFile('dark/main.js');
	new vm.Script(darkJs, { filename: 'include/themes/dark/main.js' });
	assert.match(darkJs, /'background-color:#'\+color\+';width:16px;height:16px;'/);

	const paperJs = readThemeFile('paper-plane/main.js');
	new vm.Script(paperJs, { filename: 'include/themes/paper-plane/main.js' });
	assert.doesNotMatch(paperJs, /ti-pawti-send|ti-pawti\s+ti-send/);

	for (const cssPath of [
		'cacti/main.css',
		'cacti/default/style.css',
		'deepness/main.css',
		'deepness/default/style.css',
	]) {
		const css = readThemeFile(cssPath);
		assert.doesNotMatch(css, /^\s*#(background|box-shadow|z-index)/m, `${cssPath} should not contain Python-style # comments`);
	}
}

testMidwinterMainJs();
testOtherThemesJsAndCss();
console.log('theme_develop_a11y_bugs tests passed');
