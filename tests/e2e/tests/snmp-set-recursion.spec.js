/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
'use strict';

/*
 * Issue #9247: setSNMP() refreshes the select2 controls with
 * trigger('change.select2'), which runs the inline onchange="setSNMP()" of the
 * security level and protocol selects, so the device editor overflowed the call
 * stack on load and whenever the SNMP version changed.
 */

const { test, expect } = require('../fixtures/layout');

const markup = `<!DOCTYPE html><html><body>
	<select id="snmp_version" onchange="setSNMP()"><option value="3" selected>3</option></select>
	<select id="snmp_security_level" class="select2-hidden-accessible" onchange="setSNMP()">
		<option value="noAuthNoPriv">noAuthNoPriv</option><option value="authNoPriv">authNoPriv</option><option value="authPriv" selected>authPriv</option>
	</select>
	<select id="snmp_auth_protocol" class="select2-hidden-accessible" onchange="setSNMP()"><option value="[None]">[None]</option><option value="SHA" selected>SHA</option></select>
	<select id="snmp_priv_protocol" class="select2-hidden-accessible" onchange="setSNMP()"><option value="[None]">[None]</option><option value="AES" selected>AES</option></select>
	<input id="snmp_password" value="passphrase1"><input id="snmp_password_confirm" value="passphrase1">
	<input id="snmp_priv_passphrase" value="passphrase2"><input id="snmp_priv_passphrase_confirm" value="passphrase2">
</body></html>`;

async function setup(page) {
	await page.route('http://cacti-fixture/**', route => route.fulfill({ contentType: 'text/html', body: markup }));
	await page.goto('http://cacti-fixture/host.php?action=edit');
	// The real layout.js. The page-level services below are outside this change.
	await page.load({ globals: { errors: [], toggled: 0, keyup_delay: 500, defaultSNMPAuthProtocol: 'SHA', defaultSNMPPrivProtocol: 'AES' } });
	await page.evaluate(() => {
		window.addEventListener('error', event => window.errors.push(event.message));
		window.toggleFields = () => { window.toggled++; };
		window.checkSNMPPassphrase = () => {};
	});
}

test('setSNMP updates the SNMPv3 fields without recursing through the select2 refresh', async ({ cactiPage: page }) => {
	await setup(page);
	// The page script runs setSNMP() once when the editor loads.
	const result = await page.evaluate(() => {
		try {
			setSNMP();
			return { error: null, toggled: window.toggled };
		} catch (error) {
			return { error: String(error), toggled: window.toggled };
		}
	});
	expect(result).toEqual({ error: null, toggled: 1 });
});

test('changing the security level runs setSNMP once and leaves it usable', async ({ cactiPage: page }) => {
	await setup(page);
	await page.evaluate(() => setSNMP());
	await page.locator('#snmp_security_level').selectOption('noAuthNoPriv');
	expect(await page.evaluate(() => ({ errors: window.errors, toggled: window.toggled, auth: $('#snmp_auth_protocol').val() }))).toEqual({
		errors: [], toggled: 2, auth: '[None]',
	});
});
