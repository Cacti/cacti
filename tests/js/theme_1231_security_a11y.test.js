'use strict';

const test   = require('node:test');
const assert = require('node:assert/strict');
const fs     = require('node:fs');
const path   = require('node:path');
const vm     = require('node:vm');

const themesRoot = path.resolve(__dirname, '../../include/themes');

test('all 1.2.31 theme main.js files parse cleanly as valid JavaScript', () => {
	for (const theme of ['classic', 'dark', 'midwinter', 'modern', 'paper-plane', 'paw', 'sunrise']) {
		const file = path.join(themesRoot, theme, 'main.js');
		const src  = fs.readFileSync(file, 'utf8');
		assert.doesNotThrow(() => new vm.Script(src, { filename: file }), `${theme}/main.js must parse`);
	}
});

test('midwinterEscape neutralizes HTML/script payloads and toggleFullscreen handles ESC safely', () => {
	const midSrc = fs.readFileSync(path.join(themesRoot, 'midwinter/main.js'), 'utf8');
	const fnMatch = midSrc.match(/function midwinterEscape\(value\)\s*\{[\s\S]*?\n\}/);
	assert.ok(fnMatch, 'midwinterEscape function must exist');

	const ctx = {};
	vm.runInNewContext(fnMatch[0], ctx);
	assert.equal(ctx.midwinterEscape('<img src=x onerror=alert(1)>'), '&lt;img src=x onerror=alert(1)&gt;');
	assert.equal(ctx.midwinterEscape('a"b\'c&d'), 'a&quot;b&#39;c&amp;d');

	assert.ok(!midSrc.includes("toggleFullscreen('')"), 'ESC must not pass empty string to toggleFullscreen');
	assert.ok(!midSrc.includes('document.msmFullscreenElement'), 'msmFullscreenElement typo must be fixed');
	assert.ok(!midSrc.includes("window.open('https://cacti.net', '_blank')"), 'window.open must include noopener,noreferrer');
	assert.ok(!midSrc.includes("$('compact_tab_menu')"), 'compact_tab_menu selector must include #');
	assert.ok(!midSrc.includes("getDocumentAttribute('data-theme-state')"), 'must not double-prefix data-theme-state');
});

test('1.2.31 themes have no global *:focus outline removal, void input child selectors, or callBack string comparisons', () => {
	for (const theme of ['dark', 'modern', 'paper-plane', 'paw', 'sunrise', 'midwinter']) {
		const js = fs.readFileSync(path.join(themesRoot, theme, 'main.js'), 'utf8');
		assert.ok(!/input\[id="[^"]+"\]\s*>\s*i/.test(js), `${theme}/main.js must not use void <input> > i child selector`);
		assert.ok(!/callBack\s*!=\s*'undefined'/.test(js), `${theme}/main.js must not compare callBack != 'undefined'`);
	}

	for (const theme of ['dark', 'modern']) {
		const css = fs.readFileSync(path.join(themesRoot, theme, 'main.css'), 'utf8');
		assert.ok(!/\*:focus\s*\{\s*outline:\s*none\s*;?\s*\}/.test(css), `${theme}/main.css must not remove focus outline globally`);
	}

	const midCoreCss = fs.readFileSync(path.join(themesRoot, 'midwinter/css/media/core.css'), 'utf8');
	assert.ok(!midCoreCss.includes('#outline'), 'midwinter core.css must not use #outline');
	assert.ok(!midCoreCss.includes('--textcolor-light'), 'midwinter core.css must use --text-color-light');
});
