/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');
const { layoutWindow } = require('./helpers/layout');

// The device editor renders onchange="setSNMP()" on these selects, and a
// select2 refresh (trigger('change.select2')) runs that handler. #9247.
const inlineHandlers = ['snmp_security_level', 'snmp_auth_protocol', 'snmp_priv_protocol'];

function field(id, value, markup = 'input') {
	return markup === 'select'
		? `<select id="${id}" class="select2-hidden-accessible" data-selected="${value}"><option value="authNoPriv">authNoPriv</option><option value="${value}">${value}</option></select>`
		: `<input id="${id}" value="${value}">`;
}

function load(t) {
	const calls = { refreshes: [], toggles: 0 };
	const window = layoutWindow(t, {
		html: field('snmp_version', '3') + field('snmp_security_level', 'authPriv', 'select') +
			field('snmp_auth_protocol', 'SHA', 'select') + field('snmp_priv_protocol', 'AES', 'select') +
			field('snmp_password', 'passphrase1') + field('snmp_password_confirm', 'passphrase1') +
			field('snmp_priv_passphrase', 'passphrase2') + field('snmp_priv_passphrase_confirm', 'passphrase2'),
		globals: { keyup_delay: 500 },
	});

	// happy-dom picks the wrong option for a parsed `selected` attribute.
	for (const item of window.document.querySelectorAll('select[data-selected]')) {
		item.value = item.getAttribute('data-selected');
	}

	// The collaborators of the SNMP field rendering, not part of what is tested.
	Object.assign(window, {
		toggleFields: () => { calls.toggles++; },
		checkSNMPPassphrase: () => {},
		defaultSNMPAuthProtocol: 'SHA',
		defaultSNMPPrivProtocol: 'AES',
	});

	// The inline onchange handler the device editor renders.
	for (const id of inlineHandlers) {
		window.document.getElementById(id).onchange = () => window.setSNMP();
	}

	// Record each trigger, then let jQuery run it (including the DOM0 onchange).
	const trigger = window.$.fn.trigger;

	window.$.fn.trigger = function (name, ...rest) {
		calls.refreshes.push(`#${this[0].id} ${typeof name === 'string' ? name : name.type}`);

		return trigger.call(this, name, ...rest);
	};

	return { window, calls };
}

test('setSNMP refreshes select2 once when its own refresh re-enters the onchange handler', (t) => {
	const { window, calls } = load(t);

	// Without a re-entry guard this overflows the call stack.
	assert.doesNotThrow(() => window.setSNMP());

	// The first run also refreshes the security level while initialising it.
	assert.deepEqual(calls.refreshes, [
		'#snmp_security_level change.select2',
		'#snmp_security_level change.select2',
		'#snmp_auth_protocol change.select2',
		'#snmp_priv_protocol change.select2',
	]);
	assert.equal(calls.toggles, 1);
});

test('setSNMP runs again after a completed update', (t) => {
	const { window, calls } = load(t);

	window.setSNMP();
	window.setSNMP();

	assert.equal(calls.toggles, 2);
	assert.equal(calls.refreshes.length, 7);
});

test('setSNMP is usable again after an update throws', (t) => {
	const { window, calls } = load(t);
	let fail = true;

	window.toggleFields = () => {
		if (fail) {
			fail = false;

			throw new Error('toggle failed');
		}

		calls.toggles++;
	};

	assert.throws(() => window.setSNMP(), /toggle failed/);
	assert.doesNotThrow(() => window.setSNMP());
	assert.equal(calls.toggles, 1);
});
