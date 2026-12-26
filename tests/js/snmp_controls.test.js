/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');
const { layoutWindow } = require('./helpers/layout');

// The chosen option is set from `selected` once the markup is parsed (see fixture()).
function select(id, value, options) {
	return `<select id="${id}" class="select2-hidden-accessible" data-selected="${value}">${options.map((option) => `<option value="${option}">${option}</option>`).join('')}</select>`;
}

function input(id, value) {
	return `<input id="${id}" value="${value}">`;
}

function fixture(t) {
	const rows = new Map();
	let notifications = 0;
	let throwNext = false;
	const window = layoutWindow(t, {
		html: select('snmp_version', '3', ['0', '1', '2', '3']) +
			select('snmp_security_level', 'authPriv', ['noAuthNoPriv', 'authNoPriv', 'authPriv']) +
			select('snmp_auth_protocol', 'SHA', ['[None]', 'MD5', 'SHA']) +
			select('snmp_priv_protocol', 'AES', ['[None]', 'DES', 'AES']) +
			input('snmp_password', 'auth-fixture') + input('snmp_password_confirm', 'auth-fixture') +
			input('snmp_priv_passphrase', 'privacy-fixture') + input('snmp_priv_passphrase_confirm', 'privacy-fixture') +
			input('snmp_username', 'user-fixture') + input('snmp_community', 'community-fixture') + input('snmp_context', 'context-fixture'),
		globals: {
			keyup_delay: 500,
			defaultSNMPSecurityLevel: 'authPriv',
			defaultSNMPAuthProtocol: 'SHA',
			defaultSNMPPrivProtocol: 'AES',
		},
	});
	const element = (id) => window.document.getElementById(id);

	// happy-dom picks the wrong option for a parsed `selected` attribute.
	for (const item of window.document.querySelectorAll('select[data-selected]')) {
		item.value = item.getAttribute('data-selected');
	}

	const values = { get: (id) => element(id).value, set: (id, value) => { element(id).value = value; } };

	// The collaborators of the SNMP field rendering, not part of what is tested.
	Object.assign(window, {
		checkSNMPPassphrase() {},
		checkSNMPPassphraseConfirm() {},
		toggleFields(fields) { for (const [name, visible] of Object.entries(fields)) rows.set(`row_${name}`, visible); },
	});
	window.$.fn.selectmenu = function () {
		if (throwNext) { throwNext = false; throw new Error('fixture refresh failure'); }

		return undefined;
	};

	// The inline onchange the device editor renders; a namespaced trigger
	// dispatches it too, so a refresh re-enters setSNMP().
	for (const id of ['snmp_security_level', 'snmp_auth_protocol', 'snmp_priv_protocol']) {
		element(id).onchange = () => window.setSNMP();
	}

	const trigger = window.$.fn.trigger;

	window.$.fn.trigger = function (name, ...rest) {
		assert.equal(name, 'change.select2');
		if (++notifications > 20) throw new Error('Recursive SNMP change notifications');

		return trigger.call(this, name, ...rest);
	};

	return { window, values, rows, render() { notifications = 0; window.setSNMP(); return notifications; },
		failRefresh() { throwNext = true; } };
}

test('SNMP rendering bounds nested DOM0 handlers dispatched by Select2 notifications', (t) => {
	const f = fixture(t);
	assert.equal(f.render(), 4);
	assert.equal(f.window.snmp_security_initialized, true);
	assert.equal(f.rows.get('row_snmp_context'), true);
	assert.equal(f.rows.get('row_snmp_community'), false);
	assert.equal(f.values.get('snmp_password'), 'auth-fixture');
	assert.equal(f.values.get('snmp_priv_passphrase'), 'privacy-fixture');
});

test('SNMP rendering does not leak locals into the global scope', (t) => {
	const f = fixture(t);
	f.render();
	assert.equal('selectmenu' in f.window, false);
});

test('SNMP rendering releases its reentrancy guard after a refresh exception', (t) => {
	const f = fixture(t);
	f.failRefresh();
	assert.throws(() => f.render(), /fixture refresh failure/);
	assert.doesNotThrow(() => f.render());
	assert.equal(f.rows.get('row_snmp_context'), true);
});

test('SNMP version changes update applicable rows without losing configured credentials', (t) => {
	const f = fixture(t);
	f.render();
	for (const version of ['1', '2', '0', '3']) {
		f.values.set('snmp_version', version);
		f.render();
		assert.equal(f.rows.get('row_snmp_community'), version === '1' || version === '2');
		assert.equal(f.rows.get('row_snmp_context'), version === '3');
		for (const [name, value] of [['snmp_password', 'auth-fixture'], ['snmp_priv_passphrase', 'privacy-fixture'],
			['snmp_username', 'user-fixture'], ['snmp_community', 'community-fixture'], ['snmp_context', 'context-fixture']]) {
			assert.equal(f.values.get(name), value);
		}
	}
});

test('SNMP security-level changes finish rendering appropriate authentication and privacy fields', (t) => {
	const f = fixture(t);
	f.render();
	f.values.set('snmp_security_level', 'authNoPriv');
	f.render();
	assert.equal(f.values.get('snmp_auth_protocol'), 'SHA');
	assert.equal(f.values.get('snmp_password'), 'auth-fixture');
	assert.equal(f.values.get('snmp_priv_protocol'), '[None]');
	assert.equal(f.rows.get('row_snmp_password'), true);
	assert.equal(f.rows.get('row_snmp_priv_passphrase'), false);
	f.values.set('snmp_security_level', 'noAuthNoPriv');
	f.render();
	assert.equal(f.values.get('snmp_auth_protocol'), '[None]');
	assert.equal(f.rows.get('row_snmp_password'), false);
	assert.equal(f.rows.get('row_snmp_priv_passphrase'), false);
	assert.equal(f.rows.get('row_snmp_username'), true);
	assert.equal(f.values.get('snmp_username'), 'user-fixture');
});
