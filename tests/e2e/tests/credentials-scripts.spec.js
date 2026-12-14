/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
'use strict';

// The credential pages: the list filters of credentials.php and
// credential_providers.php, the type warning of include/js/credentials.js that
// the credential edit form starts, and the provider edit form's type warning
// and connection test.  Every script runs on its original line numbers so
// Chromium coverage maps onto the checked-in files.
const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '../../..');
require('./fixture-coverage').collectCoverage(test);

const strings = {
	credentials: { title: 'Change Credential Type?', body: 'Discard the stored values?', continue: 'Continue', cancel: 'Cancel' },
	providers: { title: 'Change Provider Type?', body: 'Discard the stored configuration?', continue: 'Continue', cancel: 'Cancel', testing: 'Testing...', failed: 'The test request failed.' },
};

/**
 * The inline script of a PHP page that contains `marker`, keeping its line
 * numbers. Each PHP block in it is replaced by the value the first matching
 * rule gives, padded with the newlines the block spanned.
 */
function pageScript(file, marker, rules) {
	const php = fs.readFileSync(path.join(root, file), 'utf8');
	const at = php.indexOf(marker);
	expect(at).toBeGreaterThan(-1);
	const open = php.lastIndexOf('<script', at);
	const start = php.indexOf('\n', open) + 1;
	const end = php.indexOf('</script>', at);
	const body = php.slice(start, end).replace(/<\?php([\s\S]*?)\?>/g, (block, code) => {
		const rule = rules.find(([pattern]) => pattern.test(code));
		if (!rule) {
			throw new Error(`No value for the PHP block ${code.trim()}`);
		}
		return JSON.stringify(rule[1]) + '\n'.repeat(block.split('\n').length - 1);
	});
	return '\n'.repeat(php.slice(0, start).split('\n').length - 1) + body + `\n//# sourceURL=http://cacti-fixture/${file}`;
}

function credentialsJs() {
	return fs.readFileSync(path.join(root, 'include/js/credentials.js'), 'utf8') + '\n//# sourceURL=http://cacti-fixture/include/js/credentials.js';
}

async function open(page, file, markup) {
	await page.route('http://cacti-fixture/**', route => route.fulfill({ contentType: 'text/html', body: `<!DOCTYPE html><html><body>${markup}</body></html>` }));
	await page.goto(`http://cacti-fixture/${file}`);
	await page.addScriptTag({ path: path.join(root, 'include/js/jquery.js') });
	await page.addScriptTag({ path: path.join(root, 'include/js/jquery-ui.js') });
	await page.evaluate(() => {
		window.loaded = [];
		window.loadUrl = options => window.loaded.push(options);
		window.csrfMagicToken = 'fixture-token';
	});
}

const loaded = page => page.evaluate(() => window.loaded.map(options => [options.url, options.force === true]));

const filterMarkup = form => `<form id="${form}"><input id="filter" value="core switch"><select id="type"><option value="snmpv3" selected>SNMP</option></select>
<select id="rows"><option value="50" selected>50</option></select><input type="button" id="refresh"><input type="button" id="clear"><input type="submit" id="go"></form>`;

for (const [file, form, filter] of [
	['credentials.php', 'form_credentials', 'credentials.php?header=false&filter=core%20switch&type=snmpv3&rows=50&page=1'],
	['credential_providers.php', 'form_providers', 'credential_providers.php?header=false&filter=core%20switch&rows=50&page=1'],
]) {
	test(`the ${file} list filter applies, clears and submits through loadUrl`, async ({ page }) => {
		await open(page, file, filterMarkup(form));
		await page.addScriptTag({ content: pageScript(file, `strURL  = '${file}?header=false';`, [[/getNonceAttribute/, '']]) });
		await page.locator('#refresh').click();
		await page.locator('#clear').click();
		await page.locator('#go').click();
		expect(await loaded(page)).toEqual([[filter, false], [`${file}?clear=true&header=false`, false], [filter, false]]);
		expect(page.url()).toBe(`http://cacti-fixture/${file}`);
	});
}

const credentialForm = `<select id="type"><option value="userpass">User</option><option value="ssh">SSH</option><option value="snmpv3">SNMP</option></select>
<select id="provider_id"><option value="0">Local</option><option value="4">Vault</option></select>`;

function credentialEditScript(values) {
	return pageScript('credentials.php', 'credentialsInitTypeWarning();', [
		[/\$row\['id'\]/, values.id],
		[/\$row\['type'\]/, values.type],
		[/json_encode\(\$type\)/, values.type],
		[/\$provider_id/, values.provider],
		[/'title'/, strings.credentials],
	]);
}

test('the type warning ignores a page without the edit form', async ({ page }) => {
	await open(page, 'credentials.php', credentialForm);
	await page.addScriptTag({ content: credentialsJs() });
	await page.evaluate(() => credentialsInitTypeWarning());
	await page.selectOption('#type', 'ssh');
	await page.evaluate(() => {
		window.credentialsOriginalType = 'userpass';
		$('#type').remove();
		credentialsInitTypeWarning();
	});
	await page.selectOption('#provider_id', '4');
	expect(await loaded(page)).toEqual([]);
});

test('an existing credential warns before switching its type', async ({ page }) => {
	await open(page, 'credentials.php', credentialForm);
	await page.addScriptTag({ content: credentialsJs() });
	await page.addScriptTag({ content: credentialEditScript({ id: 12, type: 'userpass', provider: 0 }) });
	// the page script binds from a ready handler, after cactiReady()
	await page.waitForFunction(() => ($._data($('#type')[0], 'events') || {}).change);

	// Choosing the rendered type again changes nothing.
	await page.locator('#type').dispatchEvent('change');
	expect(await loaded(page)).toEqual([]);

	await page.selectOption('#type', 'ssh');
	await expect(page.locator('.ui-dialog')).toContainText('Discard the stored values?');
	await page.locator('.ui-dialog-buttonpane button', { hasText: 'Cancel' }).click();
	await expect(page.locator('.ui-dialog')).toHaveCount(0);
	expect(await page.locator('#type').inputValue()).toBe('userpass');

	await page.selectOption('#type', 'snmpv3');
	await page.locator('.ui-dialog-buttonpane button', { hasText: 'Continue' }).click();
	await expect(page.locator('.ui-dialog')).toHaveCount(0);
	expect(await page.locator('#type').inputValue()).toBe('snmpv3');

	await page.selectOption('#provider_id', '4');
	expect(await loaded(page)).toEqual([
		['credentials.php?action=edit&type=snmpv3&id=12&provider_id=0', true],
		['credentials.php?action=edit&type=userpass&provider_id=4&id=12', true],
	]);
});

test('a new credential switches type without a warning', async ({ page }) => {
	await open(page, 'credentials.php', credentialForm);
	await page.addScriptTag({ content: credentialsJs() });
	await page.evaluate(() => {
		window.credentialsOriginalType = '';
		credentialsInitTypeWarning();
	});
	await page.selectOption('#type', 'ssh');
	await page.selectOption('#provider_id', '4');
	expect(await page.locator('.ui-dialog').count()).toBe(0);
	expect(await loaded(page)).toEqual([
		['credentials.php?action=edit&type=ssh', true],
		['credentials.php?action=edit&type=ssh&provider_id=4', true],
	]);
});

test('the type warning falls back to English and Escape keeps the stored type', async ({ page }) => {
	await open(page, 'credentials.php', credentialForm);
	await page.addScriptTag({ content: credentialsJs() });
	await page.evaluate(() => {
		window.credentialsId = 3;
		window.credentialsOriginalType = 'userpass';
		credentialsInitTypeWarning();
		// a second form fragment rebinds without stacking handlers
		credentialsInitTypeWarning();
	});
	await page.selectOption('#type', 'ssh');
	await expect(page.locator('.ui-dialog')).toHaveCount(1);
	await expect(page.locator('.ui-dialog-title')).toHaveText('Change Credential Type?');
	await page.keyboard.press('Escape');
	await expect(page.locator('.ui-dialog')).toHaveCount(0);
	expect(await page.locator('#type').inputValue()).toBe('userpass');
	expect(await loaded(page)).toEqual([]);
});

const providerForm = `<select id="type"><option value="vault">Vault</option><option value="conjur">Conjur</option><option value="aws">AWS</option></select>
<input type="button" id="provider_test"><span id="provider_test_result"></span>`;

async function providerEdit(page, id) {
	await open(page, 'credential_providers.php', providerForm);
	await page.addScriptTag({ content: pageScript('credential_providers.php', 'function initProviderForm()', [
		[/\$row\['id'\]/, id],
		[/\$row\['type'\]/, 'vault'],
		[/'title'/, strings.providers],
		[/getNonceAttribute/, ''],
	]) });
	// the page script binds from a ready handler, after cactiReady()
	await page.waitForFunction(() => ($._data($('#provider_test')[0], 'events') || {}).click);
}

test('an existing provider warns before switching its type', async ({ page }) => {
	await providerEdit(page, 7);
	await page.locator('#type').dispatchEvent('change');

	await page.selectOption('#type', 'conjur');
	await expect(page.locator('.ui-dialog')).toContainText('Discard the stored configuration?');
	await page.locator('.ui-dialog-buttonpane button', { hasText: 'Cancel' }).click();
	await expect(page.locator('.ui-dialog')).toHaveCount(0);
	expect(await page.locator('#type').inputValue()).toBe('vault');

	await page.selectOption('#type', 'aws');
	await page.locator('.ui-dialog-buttonpane button', { hasText: 'Continue' }).click();
	await expect(page.locator('.ui-dialog')).toHaveCount(0);

	// returning to the stored type needs no warning
	await page.selectOption('#type', 'vault');
	expect(await page.locator('.ui-dialog').count()).toBe(0);
	expect(await loaded(page)).toEqual([
		['credential_providers.php?action=edit&type=aws&id=7', true],
		['credential_providers.php?action=edit&type=vault&id=7', true],
	]);
});

test('a new provider switches type without a warning', async ({ page }) => {
	await providerEdit(page, 0);
	await page.selectOption('#type', 'conjur');
	expect(await page.locator('.ui-dialog').count()).toBe(0);
	expect(await loaded(page)).toEqual([['credential_providers.php?action=edit&type=conjur', true]]);
});

test('the connection test posts the provider and shows each outcome', async ({ page }) => {
	await providerEdit(page, 7);
	const answers = [
		{ status: 200, body: JSON.stringify({ ok: true, message: 'Reached Vault' }) },
		{ status: 200, body: JSON.stringify({ ok: false, message: 'Permission denied' }) },
		{ status: 200, body: JSON.stringify({ ok: false }) },
		{ status: 500, body: 'error' },
	];
	const posted = [];
	await page.route('http://cacti-fixture/credential_providers.php?action=ajax_test', route => {
		posted.push(route.request().postData());
		route.fulfill({ contentType: 'application/json', ...answers.shift() });
	});
	const result = page.locator('#provider_test_result');

	for (const [text, color] of [['\u2714 Reached Vault', 'rgb(0, 128, 0)'], ['\u2718 Permission denied', 'rgb(255, 0, 0)'],
		['\u2718 The test request failed.', 'rgb(255, 0, 0)'], ['\u2718 The test request failed.', 'rgb(255, 0, 0)']]) {
		await result.evaluate(element => { element.textContent = ''; });
		await page.locator('#provider_test').click();
		await expect(result).toHaveText(text);
		expect(await result.evaluate(element => getComputedStyle(element).color)).toBe(color);
	}

	expect(posted).toEqual(Array(4).fill('id=7&__csrf_magic=fixture-token'));
});
