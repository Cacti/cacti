/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
'use strict';

/*
 * Issue #9247: setSNMP() refreshes the select2 controls with
 * trigger('change.select2'), which runs the inline onchange="setSNMP()" of the
 * security level and protocol selects, so the device editor overflowed the call
 * stack on load and whenever the SNMP version changed.
 */

const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '../../..');
require('./fixture-coverage').collectCoverage(test);

// The SNMP functions of layout.js with their line numbers kept, so coverage maps back to the file.
function snmpSource() {
	const source = fs.readFileSync(path.join(root, 'include/layout.js'), 'utf8');
	const start = source.indexOf('var snmp_password = ');
	const end = source.indexOf('function checkSNMPPassphrase(');
	expect(start).toBeGreaterThan(-1);
	expect(end).toBeGreaterThan(start);
	return '\n'.repeat(source.slice(0, start).split('\n').length - 1) + source.slice(start, end) + '\n//# sourceURL=http://cacti-fixture/include/layout.js';
}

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
	await page.addScriptTag({ path: path.join(root, 'include/js/jquery.js') });
	await page.evaluate(() => {
		window.errors = [];
		window.toggled = 0;
		window.addEventListener('error', event => window.errors.push(event.message));
		window.defaultSNMPAuthProtocol = 'SHA';
		window.defaultSNMPPrivProtocol = 'AES';
		window.toggleFields = () => { window.toggled++; };
		window.checkSNMPPassphrase = () => {};
		$.fn.delayKeyup = function () { return this; };
		// jQuery UI is not loaded; the editor falls back to select2 when there is no selectmenu instance.
		$.fn.selectmenu = function () { return undefined; };
	});
	await page.addScriptTag({ content: snmpSource() });
}

test('setSNMP updates the SNMPv3 fields without recursing through the select2 refresh', async ({ page }) => {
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

test('changing the security level runs setSNMP once and leaves it usable', async ({ page }) => {
	await setup(page);
	await page.evaluate(() => setSNMP());
	await page.locator('#snmp_security_level').selectOption('noAuthNoPriv');
	expect(await page.evaluate(() => ({ errors: window.errors, toggled: window.toggled, auth: $('#snmp_auth_protocol').val() }))).toEqual({
		errors: [], toggled: 2, auth: '[None]',
	});
});
