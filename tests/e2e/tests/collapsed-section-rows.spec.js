/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
'use strict';

/*
 * The Device form shows and hides its SNMP and ping rows while it opens. A row
 * of a collapsed section stays hidden until the section is opened, and only the
 * rows that apply are shown then.
 */

const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '../../..');
require('./fixture-coverage').collectCoverage(test);

const layout = fs.readFileSync(path.join(root, 'include/layout.js'), 'utf8').split('\n');

// Keep every function on its original line so Chromium coverage maps onto layout.js.
function layoutFunctions(names) {
	const output = layout.map(() => '');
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

const header = name => `<div class="spacer formHeader collapsible" id="row_${name}"><i class="ti-chevrons-up"></i></div>`;
const row = control => name => `<div class="formRow" id="row_${name}">${control(name)}</div>`;
const input = row(name => `<input id="${name}">`);
const select = (name, values) => row(() => `<select id="${name}">${values.map(value => `<option>${value}</option>`).join('')}</select>`)(name);
const markup = `<div id="host_form">${[
	header('host_snmp_head'), select('snmp_version', ['3']),
	...['snmp_community', 'snmp_username'].map(input),
	select('snmp_security_level', ['authPriv', 'authNoPriv', 'noAuthNoPriv']),
	select('snmp_auth_protocol', ['SHA', '[None]']), input('snmp_password'),
	select('snmp_priv_protocol', ['AES', '[None]']), input('snmp_priv_passphrase'),
	header('host_avail_head'), select('availability_method', ['3']), select('ping_method', ['2']),
	...['ping_port', 'ping_timeout', 'ping_retries'].map(input),
].join('')}</div>`;

for (const state of ['hide', 'show']) {
	test(`rows follow a section that opens with the state ${state}`, async ({ page }) => {
		await page.setContent(markup);
		await page.addScriptTag({ path: path.join(root, 'include/js/jquery.js') });
		await page.evaluate(saved => {
			Object.assign(window, {
				snmp_password: '', snmp_auth_protocol: '', snmp_priv_protocol: '', snmp_priv_passphrase: '',
				snmp_password_confirm: '', snmp_priv_passphrase_confirm: '',
				snmp_security_initialized: false, snmp_updating: false,
				defaultSNMPSecurityLevel: 'authPriv', defaultSNMPAuthProtocol: 'SHA', defaultSNMPPrivProtocol: 'AES',
				availabilityToggleOptions: [], checkSNMPPassphrase() {}, checkSNMPPassphraseConfirm() {},
				Storages: { sessionStorage: { isSet: () => true, get: () => saved, set() {} } },
			});
			$.fn.delayKeyup = $.fn.enableOptions = $.fn.disableOptions = function () {
				return this;
			};
			$.fn.selectmenu = function () {
				return undefined;
			};
			$.fn.rebind = $.fn.on;
			$.fx.off = true;
		}, state);
		await page.addScriptTag({ content: layoutFunctions(['storeSNMPSecurity', 'setSNMPSecurity', 'setSNMP', 'updateSNMPFields', 'setAvailability', 'setPing', 'toggleFields', 'setupCollapsible']) });

		const update = () => page.evaluate(() => {
			setSNMP();
			setAvailability();
			setPing();
		});
		await page.evaluate(() => setupCollapsible());
		await update();

		if (state === 'hide') {
			await expect(page.locator('div.formRow:visible')).toHaveCount(0);
			await page.evaluate(() => $('.collapsible').trigger('click'));
			await update();
		}

		for (const name of ['snmp_version', 'snmp_password', 'snmp_priv_passphrase', 'availability_method', 'ping_port']) {
			await expect(page.locator('#row_' + name)).toBeVisible();
		}
		await expect(page.locator('#row_snmp_community')).toBeHidden();
	});
}
