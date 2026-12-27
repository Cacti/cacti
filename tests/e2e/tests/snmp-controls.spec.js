/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
'use strict';

const { test, expect } = require('../fixtures/layout');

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
	// The real layout.js; the page supplies the defaults and the password messages.
	const messages = {};
	for (const name of ['passwordTooShort', 'passwordPass', 'passwordMatch', 'passwordMatchTooShort', 'passwordNotMatch', 'passwordNotMatchTooShort']) {
		messages[name] = name;
	}
	await page.load({ globals: {
		notifications: 0, keyup_delay: 500,
		defaultSNMPSecurityLevel: 'authPriv', defaultSNMPAuthProtocol: 'SHA', defaultSNMPPrivProtocol: 'AES',
		...messages,
	} });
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

test('SNMPv3 without authentication keeps the username row and hides credentials', async ({ cactiPage: page }) => {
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

test('Select2 notifications re-enter setSNMP once without rendering recursively', async ({ cactiPage: page }) => {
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

test('jQuery UI selectmenus refresh after a security level change without leaking globals', async ({ cactiPage: page }) => {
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
	test(`returning from noAuthNoPriv to ${level} restores the protocols and passphrases`, async ({ cactiPage: page }) => {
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

test('changing levels preserves blank and mismatched confirmations until corrected', async ({ cactiPage: page }) => {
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

test('a device first set up at noAuthNoPriv still gets the default protocols when raised', async ({ cactiPage: page }) => {
	await setup(page, { snmp_version: '3', snmp_auth_protocol: '[None]', snmp_priv_protocol: '[None]', snmp_password: '', snmp_priv_passphrase: '' });
	expect(await page.evaluate(() => $('#snmp_security_level').val())).toBe('noAuthNoPriv');

	const raised = await page.evaluate(() => {
		$('#snmp_security_level').val('authPriv');
		setSNMP();
		return [$('#snmp_auth_protocol').val(), $('#snmp_priv_protocol').val(), $('#snmp_password').val()];
	});
	expect(raised).toEqual(['SHA', 'AES', '']);
});

test('a device saved without credentials gets the default protocols when host.php seeds [None]', async ({ cactiPage: page }) => {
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

test('the next form opened in the same page does not get the previous device credentials', async ({ cactiPage: page }) => {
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

test('Change Device Settings submits the confirmation of a ticked passphrase', async ({ cactiPage: page }) => {
	const host = require('node:fs').readFileSync(require('node:path').resolve(__dirname, '../../../host.php'), 'utf8');
	const script = host.match(/^function device_change_javascript\(\)[^]*?<script[^>]*>([^]*?)<\/script>/m)[1];
	const names = ['snmp_password', 'snmp_priv_passphrase'];
	const passwords = names.map(name => `<input type="checkbox" id="t_${name}" name="t_${name}"><input type="password" id="${name}" name="${name}"><input type="password" id="${name}_confirm" name="${name}_confirm">`).join('');
	await page.setContent(`<form id="action_confirm"><div class="confirm_actions">${passwords}</div></form>`);
	await page.load();
	await page.addScriptTag({ content: script });
	await page.evaluate(() => setupObjectChange());

	const submitted = () => page.evaluate(() => Object.fromEntries(new FormData(document.getElementById('action_confirm'))));
	expect(await submitted()).not.toHaveProperty('snmp_password');

	const expected = {};
	for (const name of names) {
		await page.locator(`#t_${name}`).check();
		await page.locator(`#${name}`).fill('typed-value');
		await expect(page.locator(`#${name}_confirm`)).toBeEnabled();
		await page.locator(`#${name}_confirm`).fill('typed-value');
		Object.assign(expected, { [`t_${name}`]: 'on', [name]: 'typed-value', [`${name}_confirm`]: 'typed-value' });
	}
	expect(await submitted()).toEqual(expected);
});
