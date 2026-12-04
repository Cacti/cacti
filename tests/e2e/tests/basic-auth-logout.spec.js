/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
'use strict';

// Web Basic Single Logout (#9096): the Authentication settings tab shows the
// SLO rows only for Web Basic, and the SLO URL only while its toggle is
// checked. The Midwinter user menu Logout sends action=logout so an enabled
// SLO asks to confirm.
const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '../../..');
require('./fixture-coverage').collectCoverage(test);

const rows = ['basic_auth_logout', 'basic_auth_logout_url'];

const markup = `<!DOCTYPE html><html><body>
<select id="auth_method">${['0', '1', '2', '3', '4'].map(v => `<option value="${v}">${v}</option>`).join('')}<option value="9">other</option></select>
<select id="ldap_mode"><option value="0">0</option></select>
<input type="checkbox" id="ldap_group_require">
<input type="checkbox" id="basic_auth_logout">
${rows.map(row => `<div id="row_${row}">${row}</div>`).join('')}
</body></html>`;

// Keep the checked-in lines at their original numbers so coverage maps to the source file.
function sliceLines(file, ranges, wrap = {}) {
	const lines = fs.readFileSync(path.join(root, file), 'utf8').split('\n');
	const out = lines.map(() => '');
	for (const [start, end] of ranges) {
		expect(start).toBeGreaterThan(0);
		expect(end).toBeGreaterThan(start);
		for (let i = start; i < end; i++) {
			expect(lines[i]).not.toContain('<?');
			out[i] = lines[i];
		}
	}
	for (const [index, text] of Object.entries(wrap)) {
		out[index] = text;
	}
	return out.join('\n') + `\n//# sourceURL=http://cacti-fixture/${file}`;
}

function lineIndex(file, text, from = 0) {
	const index = fs.readFileSync(path.join(root, file), 'utf8').split('\n').findIndex((line, i) => i >= from && line === text);
	expect(index).toBeGreaterThan(-1);
	return index;
}

// The authentication tab branch of the settings ready handler, plus initSearch() through initAuth().
function settingsSource() {
	const file = 'settings.php';
	const branch = lineIndex(file, "\t\t} else if (currentTab == 'authentication') {");
	const branchEnd = lineIndex(file, "\t\t} else if (currentTab == 'path') {", branch);
	const functions = lineIndex(file, '\tfunction initSearch() {');
	const functionsEnd = lineIndex(file, '\tfunction initAvail() {', functions);
	return sliceLines(file, [[branch, branchEnd], [functions, functionsEnd]], {
		[branch - 1]: "var currentTab = 'authentication'; if (false) {",
		[branchEnd]: '}',
	});
}

// The Midwinter user menu template.
function midwinterSource() {
	const file = 'include/themes/midwinter/main.js';
	const start = lineIndex(file, '\t\t\tuser: function() {');
	const end = lineIndex(file, '\t\t\ttheme: function () {', start);
	return sliceLines(file, [[start, end]], {
		[start - 1]: 'window.mdwTemplates = {',
		[end]: '};',
	});
}

async function setup(page, { auth = '2', checked = false } = {}) {
	await page.route('http://cacti-fixture/**', route => route.fulfill({ contentType: 'text/html', body: markup }));
	await page.goto('http://cacti-fixture/settings.php?tab=authentication');
	await page.addScriptTag({ path: path.join(root, 'include/js/jquery.js') });
	await page.evaluate(([value, on]) => {
		$('#auth_method').val(value);
		$('#basic_auth_logout').prop('checked', on);
	}, [auth, checked]);
	await page.addScriptTag({ content: settingsSource() });
}

async function visible(page) {
	return page.evaluate(names => names.filter(name => $('#row_' + name).css('display') !== 'none'), rows);
}

test('Web Basic shows the SLO URL row only while the logout toggle is checked', async ({ page }) => {
	await setup(page);
	expect(await visible(page)).toEqual(['basic_auth_logout']);

	await page.locator('#basic_auth_logout').check();
	expect(await visible(page)).toEqual(rows);

	await page.locator('#basic_auth_logout').uncheck();
	expect(await visible(page)).toEqual(['basic_auth_logout']);
});

test('other authentication methods hide both SLO rows', async ({ page }) => {
	await setup(page, { checked: true });
	expect(await visible(page)).toEqual(rows);

	for (const method of ['0', '1', '3', '4', '9']) {
		await page.locator('#auth_method').selectOption(method);
		expect(await visible(page)).toEqual([]);
	}

	await page.locator('#auth_method').selectOption('2');
	expect(await visible(page)).toEqual(rows);
});

test('the Midwinter user menu Logout sends action=logout', async ({ page }) => {
	await page.route('http://cacti-fixture/**', route => route.fulfill({ contentType: 'text/html', body: '<!DOCTYPE html><html><body></body></html>' }));
	await page.goto('http://cacti-fixture/index.php');
	await page.addScriptTag({ content: midwinterSource() });
	const menu = await page.evaluate(() => {
		Object.assign(window, { urlPath: '/cacti/', cactiProfile: 'Profile', editProfile: 'Edit Profile', changePassword: 'Change Password', logout: 'Logout' });
		return window.mdwTemplates.user();
	});
	expect(menu).toContain('<a href="/cacti/logout.php?action=logout">Logout</a>');
});
