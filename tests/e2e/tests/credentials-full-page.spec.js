/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
'use strict';

// The credential and provider edit forms after a full page load (a reload or
// a new tab).  The document is the one the console serves: the real common
// header with include/layout.js and every other console script, then the edit
// form rendered by the unchanged page function with the real form helpers
// (tests/fixtures/Credentials/RenderEditForm.php).  On document ready
// cactiReady() unbinds every form control, so the page scripts must bind
// after it, and the fields must sit in the single form the page opens.
const { test, expect } = require('@playwright/test');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '../../..');

const origin = 'http://cacti-fixture';
const types = { '.js': 'application/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.png': 'image/png', '.woff2': 'font/woff2' };

// The sentinel is bound while the page parses, as the edit form scripts were;
// cactiReady() must have removed it by the time the page has loaded.
const sentinel = "<script>$('#name').on('click.sentinel', function () {});</script>";

async function fullPage(page, kind, id) {
	const html = execFileSync(process.env.CACTI_TEST_PHP || 'php', ['tests/fixtures/Credentials/RenderEditForm.php', kind, String(id)], { cwd: root, encoding: 'utf8' });
	const file = kind === 'credentials' ? 'credentials.php' : 'credential_providers.php';
	const errors = [];
	page.on('pageerror', error => errors.push(error.message));

	await page.route(origin + '/**', route => {
		const url = new URL(route.request().url());
		if (url.pathname === '/cacti/' + file && route.request().method() === 'GET') {
			return route.fulfill({ contentType: 'text/html', body: html.replace('</body>', sentinel + '</body>') });
		}
		const local = path.join(root, url.pathname.replace(/^\/cacti\//, ''));
		if (url.pathname.startsWith('/cacti/include/') && local.startsWith(root + path.sep) && fs.existsSync(local) && fs.statSync(local).isFile()) {
			return route.fulfill({ contentType: types[path.extname(local)] || 'application/octet-stream', body: fs.readFileSync(local) });
		}
		return route.fulfill({ status: 404, body: '' });
	});
	await page.goto(`${origin}/cacti/${file}?action=edit&id=${id}`);

	expect(await page.evaluate(() => typeof cactiReady)).toBe('function');
	expect(await page.evaluate(() => (($._data($('#name')[0], 'events') || {}).click || []).filter(handler => handler.namespace === 'sentinel').length)).toBe(0);
	await page.evaluate(() => {
		window.loaded = [];
		window.loadUrl = options => window.loaded.push([options.url, options.force === true]);
	});

	return { html, errors };
}

// One form, and every field of the edit form posts with it.
async function expectOneForm(page, html, id, fields) {
	expect(html.match(/<form\b/g)).toHaveLength(1);
	expect(await page.locator('form').count()).toBe(1);
	// the form has a field named id, so read the attribute rather than form.id
	expect(await page.evaluate(names => names.map(name => document.getElementById(name)?.form?.getAttribute('id') ?? null), fields))
		.toEqual(fields.map(() => id));
}

const change = (page, select, value) => page.evaluate(([select, value]) => $(select).val(value).trigger('change'), [select, value]);

test('the credential edit form works after a full page load', async ({ page }) => {
	const { html, errors } = await fullPage(page, 'credentials', 1);
	await expectOneForm(page, html, 'credentials_edit', ['name', 'description', 'type', 'provider_id', 'enabled', 'username', 'password', 'id', 'save_component_credential']);

	// switching the Secret Provider reloads the form for it
	await change(page, '#provider_id', '2');
	expect(await page.evaluate(() => window.loaded)).toEqual([['credentials.php?action=edit&type=userpass&provider_id=2&id=1', true]]);

	// switching the type of a stored credential asks first
	await change(page, '#type', 'ssh');
	await expect(page.locator('.ui-dialog')).toBeVisible();
	await expect(page.locator('.ui-dialog-title')).toHaveText('Change Credential Type?');
	await page.locator('.ui-dialog-buttonpane button', { hasText: 'Continue' }).click();
	expect(await page.evaluate(() => window.loaded[1])).toEqual(['credentials.php?action=edit&type=ssh&id=1&provider_id=0', true]);
	expect(errors.filter(message => /credential|provider/i.test(message))).toEqual([]);
});

test('the provider edit form works after a full page load', async ({ page }) => {
	const { html, errors } = await fullPage(page, 'providers', 2);
	await expectOneForm(page, html, 'provider_edit', ['name', 'description', 'type', 'enabled', 'address', 'token', 'id', 'save_component_provider']);

	const posted = [];
	// layout.js moves the query of a POST into its body, as Cacti's pages expect
	await page.route(url => url.pathname === '/cacti/credential_providers.php', route => {
		const body = new URLSearchParams(route.request().postData() || '');
		if (route.request().method() !== 'POST' || body.get('action') !== 'ajax_test') {
			return route.fallback();
		}
		posted.push(Object.fromEntries(body));
		return route.fulfill({ contentType: 'application/json', body: JSON.stringify({ ok: true, message: 'Reached Vault' }) });
	});
	await page.locator('#provider_test').click();
	await expect(page.locator('#provider_test_result')).toHaveText('\u2714 Reached Vault');
	expect(posted).toHaveLength(1);
	expect(posted[0]).toMatchObject({ action: 'ajax_test', id: '2' });
	expect(posted[0]).toHaveProperty('__csrf_magic');

	await change(page, '#type', 'conjur');
	await expect(page.locator('.ui-dialog-title')).toHaveText('Change Provider Type?');
	await page.locator('.ui-dialog-buttonpane button', { hasText: 'Continue' }).click();
	expect(await page.evaluate(() => window.loaded)).toEqual([['credential_providers.php?action=edit&type=conjur&id=2', true]]);
	expect(errors.filter(message => /credential|provider/i.test(message))).toEqual([]);
});
