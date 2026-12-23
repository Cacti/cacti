/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
'use strict';

const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '../../..');
require('./fixture-coverage').collectCoverage(test);

const layout = fs.readFileSync(path.join(root, 'include/layout.js'), 'utf8').split('\n');

// Keep every function on its original line so Chromium coverage maps onto layout.js.
function layoutFunctions(names) {
	const output = layout.map(line => /^(?:var|let) snmp_/.test(line) ? line : '');
	for (const name of names) {
		const start = layout.findIndex(line => line.startsWith(`function ${name}(`));
		const end = layout.indexOf('}', start);
		if (start < 0 || end < 0) {
			throw new Error(`Missing layout.js function: ${name}`);
		}
		for (let number = start; number <= end; number++) {
			output[number] = layout[number];
		}
	}
	return output.join('\n') + '\n//# sourceURL=http://cacti-fixture/include/layout.js';
}

const field = name => `<div class="formRow" id="row_${name}"><input id="${name}" value="${name}-fixture"></div>`;
const select = (name, values) => `<div class="formRow" id="row_${name}"><select id="${name}" onchange="window.notifications++; setSNMP()">${values.map(value => `<option value="${value}">${value}</option>`).join('')}</select></div>`;
const markup = `<div id="snmp_form">${[
	select('snmp_version', ['0', '1', '2', '3']),
	field('snmp_community'), field('snmp_username'),
	select('snmp_security_level', ['noAuthNoPriv', 'authNoPriv', 'authPriv']),
	select('snmp_auth_protocol', ['[None]', 'MD5', 'SHA']),
	field('snmp_password'), field('snmp_password_confirm'), field('snmp_auth_password'),
	select('snmp_priv_protocol', ['[None]', 'DES', 'AES']),
	field('snmp_priv_passphrase'), field('snmp_priv_passphrase_confirm'),
	...['snmp_engine_id', 'snmp_context', 'snmp_port', 'snmp_timeout', 'snmp_retries', 'max_oids', 'bulk_walk_size'].map(field),
].join('')}</div>`;

async function setup(page, values) {
	await page.setContent(markup);
	await page.addScriptTag({ path: path.join(root, 'include/js/jquery.js') });
	await page.addScriptTag({ path: path.join(root, 'include/js/jquery-ui.js') });
	await page.evaluate(() => {
		window.notifications = 0;
		window.defaultSNMPSecurityLevel = 'authPriv';
		window.defaultSNMPAuthProtocol = 'SHA';
		window.defaultSNMPPrivProtocol = 'AES';
		for (const name of ['passwordTooShort', 'passwordPass', 'passwordMatch', 'passwordMatchTooShort', 'passwordNotMatch', 'passwordNotMatchTooShort']) {
			window[name] = name;
		}
		$.fn.delayKeyup = function () {
			return this;
		};
	});
	await page.addScriptTag({ content: layoutFunctions(['storeSNMPSecurity', 'setSNMPSecurity', 'setSNMP', 'updateSNMPFields', 'checkSNMPPassphrase', 'checkSNMPPassphraseConfirm', 'toggleFields']) });
	await page.evaluate(entries => {
		for (const [name, value] of Object.entries(entries)) {
			$('#' + name).val(value);
		}
		// The first render derives the security level from the configured protocols.
		setSNMP();
		window.notifications = 0;
	}, values);
}

const credentials = {
	snmp_version: '3',
	snmp_auth_protocol: 'SHA',
	snmp_priv_protocol: 'AES',
	snmp_password: 'auth-fixture',
	snmp_password_confirm: 'auth-fixture',
	snmp_priv_passphrase: 'privacy-fixture',
	snmp_priv_passphrase_confirm: 'privacy-fixture',
};

test('SNMPv3 without authentication keeps the username row and hides credentials', async ({ page }) => {
	await setup(page, credentials);
	expect(await page.evaluate(() => $('#snmp_security_level').val())).toBe('authPriv');
	await page.evaluate(() => {
		$('#snmp_security_level').val('noAuthNoPriv');
		setSNMP();
	});
	await expect(page.locator('#row_snmp_username')).toBeVisible();
	await expect(page.locator('#row_snmp_context')).toBeVisible();
	for (const row of ['snmp_community', 'snmp_password', 'snmp_auth_protocol', 'snmp_priv_passphrase']) {
		await expect(page.locator('#row_' + row)).toBeHidden();
	}
	expect(await page.evaluate(() => [$('#snmp_auth_protocol').val(), $('#snmp_priv_protocol').val(), snmp_auth_protocol, window.snmp_updating]))
		.toEqual(['[None]', '[None]', 'SHA', false]);
});

test('Select2 notifications re-enter setSNMP once without rendering recursively', async ({ page }) => {
	await setup(page, credentials);
	const result = await page.evaluate(() => {
		let renders = 0;
		const render = window.updateSNMPFields;
		window.updateSNMPFields = function () {
			renders++;
			return render();
		};
		$('#snmp_security_level, #snmp_auth_protocol, #snmp_priv_protocol').addClass('select2-hidden-accessible');
		setSNMP();
		return { renders, notifications: window.notifications, rendering: window.snmp_updating, password: $('#snmp_password').val() };
	});
	expect(result).toEqual({ renders: 1, notifications: 3, rendering: false, password: 'auth-fixture' });
	await expect(page.locator('#row_snmp_priv_passphrase')).toBeVisible();
});

test('jQuery UI selectmenus refresh after a security level change without leaking globals', async ({ page }) => {
	await setup(page, credentials);
	await page.evaluate(() => {
		$('#snmp_security_level, #snmp_auth_protocol, #snmp_priv_protocol').selectmenu();
		$('#snmp_security_level').val('authNoPriv');
		setSNMP();
	});
	await expect(page.locator('#snmp_security_level-button')).toHaveText('authNoPriv');
	await expect(page.locator('#snmp_priv_protocol-button')).toHaveText('[None]');
	await expect(page.locator('#row_snmp_priv_passphrase')).toBeHidden();
	await expect(page.locator('#row_snmp_password')).toBeVisible();
	expect(await page.evaluate(() => ['selectmenu' in window, window.snmp_updating])).toEqual([false, false]);
});

for (const level of ['authNoPriv', 'authPriv']) {
	test(`returning from noAuthNoPriv to ${level} restores the protocols and passphrases`, async ({ page }) => {
		await setup(page, { ...credentials, snmp_auth_protocol: 'MD5', snmp_priv_protocol: 'DES' });
		const choose = value => page.evaluate(value => {
			$('#snmp_security_level').val(value);
			setSNMP();
		}, value);
		const form = () => page.evaluate(() => Object.fromEntries(['snmp_auth_protocol', 'snmp_password', 'snmp_password_confirm', 'snmp_priv_protocol', 'snmp_priv_passphrase', 'snmp_priv_passphrase_confirm']
			.map(name => [name, $('#' + name).val()])));

		await choose('noAuthNoPriv');
		expect(await form()).toMatchObject({ snmp_auth_protocol: '[None]', snmp_password: '', snmp_priv_protocol: '[None]', snmp_priv_passphrase: '' });

		await choose(level);
		const restored = { snmp_auth_protocol: 'MD5', snmp_password: 'auth-fixture', snmp_password_confirm: 'auth-fixture' };
		expect(await form()).toMatchObject(level === 'authPriv'
			? { ...restored, snmp_priv_protocol: 'DES', snmp_priv_passphrase: 'privacy-fixture', snmp_priv_passphrase_confirm: 'privacy-fixture' }
			: { ...restored, snmp_priv_protocol: '[None]', snmp_priv_passphrase: '' });
	});
}

test('changing levels preserves blank and mismatched confirmations until corrected', async ({ page }) => {
	await setup(page, credentials);
	const level = page.locator('#snmp_security_level');
	const auth = page.locator('#snmp_password_confirm');
	const privacy = page.locator('#snmp_priv_passphrase_confirm');

	await auth.fill('');
	await privacy.fill('different');
	await level.selectOption('noAuthNoPriv');
	await expect(privacy).toHaveValue('');

	await level.selectOption('authNoPriv');
	await expect(auth).toHaveValue('');
	await expect(page.locator('#authconf .badpassword')).toHaveCount(1);

	await auth.fill('incorrect');
	await level.selectOption('authPriv');
	await expect(privacy).toHaveValue('different');
	await expect(page.locator('#privconf .badpassword')).toHaveCount(1);

	await privacy.fill('');
	await level.selectOption('authNoPriv');
	await expect(auth).toHaveValue('incorrect');
	await level.selectOption('authPriv');
	await expect(privacy).toHaveValue('');

	await level.selectOption('noAuthNoPriv');
	await level.selectOption('authPriv');
	await expect(auth).toHaveValue('incorrect');
	await expect(privacy).toHaveValue('');
});

test('a device first set up at noAuthNoPriv still gets the default protocols when raised', async ({ page }) => {
	await setup(page, { snmp_version: '3', snmp_auth_protocol: '[None]', snmp_priv_protocol: '[None]', snmp_password: '', snmp_priv_passphrase: '' });
	expect(await page.evaluate(() => $('#snmp_security_level').val())).toBe('noAuthNoPriv');

	const raised = await page.evaluate(() => {
		$('#snmp_security_level').val('authPriv');
		setSNMP();
		return [$('#snmp_auth_protocol').val(), $('#snmp_priv_protocol').val(), $('#snmp_password').val()];
	});
	expect(raised).toEqual(['SHA', 'AES', '']);
});

test('a device saved without credentials gets the default protocols when host.php seeds [None]', async ({ page }) => {
	// host.php declares the remembered values from the saved device, so a device
	// without credentials starts with the literal [None].
	await setup(page, { snmp_version: '3', snmp_auth_protocol: '[None]', snmp_priv_protocol: '[None]', snmp_password: '', snmp_priv_passphrase: '' });
	const raised = await page.evaluate(() => {
		Object.assign(window, { snmp_auth_protocol: '[None]', snmp_password: '', snmp_priv_protocol: '[None]', snmp_priv_passphrase: '', snmp_security_initialized: false });
		setSNMP();
		$('#snmp_security_level').val('authPriv');
		setSNMP();
		return [$('#snmp_auth_protocol').val(), $('#snmp_priv_protocol').val()];
	});
	expect(raised).toEqual(['SHA', 'AES']);
});

test('the next form opened in the same page does not get the previous device credentials', async ({ page }) => {
	await setup(page, { ...credentials, snmp_auth_protocol: 'MD5', snmp_priv_protocol: 'DES' });
	const raised = await page.evaluate(markup => {
		// An AJAX page load replaces the form with the next device, saved without
		// credentials, and the page resets only the initialized flag.
		$('#snmp_form').replaceWith(markup);
		$('#snmp_version').val('3');
		$('#snmp_auth_protocol, #snmp_priv_protocol').val('[None]');
		$('#snmp_password, #snmp_password_confirm, #snmp_priv_passphrase, #snmp_priv_passphrase_confirm').val('');
		snmp_security_initialized = false;
		setSNMP();
		$('#snmp_security_level').val('authPriv');
		setSNMP();
		return [$('#snmp_auth_protocol').val(), $('#snmp_password').val(), $('#snmp_password_confirm').val(), $('#snmp_priv_protocol').val(), $('#snmp_priv_passphrase').val(), $('#snmp_priv_passphrase_confirm').val()];
	}, markup);
	expect(raised).toEqual(['SHA', '', '', 'AES', '', '']);
});
