/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const layoutSource = fs.readFileSync(
	path.join(__dirname, '..', '..', 'include', 'layout.js'),
	'utf8'
);

// Pull a single function's source out of layout.js by brace-matching.
function extractFunction(name) {
	const start = layoutSource.indexOf(`function ${name}(`);
	assert.notEqual(start, -1, `${name}() must exist in layout.js`);

	const bodyStart = layoutSource.indexOf('{', start);
	let depth = 0;

	for (let offset = bodyStart; offset < layoutSource.length; offset++) {
		if (layoutSource[offset] === '{') {
			depth++;
		} else if (layoutSource[offset] === '}') {
			depth--;

			if (depth === 0) {
				return layoutSource.slice(start, offset + 1);
			}
		}
	}

	throw new Error(`Unable to extract ${name}()`);
}

// The device editor renders onchange="setSNMP()" on these selects, and a
// select2 refresh (trigger('change.select2')) runs that handler. #9247.
const inlineHandlers = ['#snmp_security_level', '#snmp_auth_protocol', '#snmp_priv_protocol'];

function load() {
	const values = {
		'#snmp_version': '3',
		'#snmp_security_level': 'authPriv',
		'#snmp_auth_protocol': 'SHA',
		'#snmp_priv_protocol': 'AES',
		'#snmp_password': 'passphrase1',
		'#snmp_password_confirm': 'passphrase1',
		'#snmp_priv_passphrase': 'passphrase2',
		'#snmp_priv_passphrase_confirm': 'passphrase2',
	};
	const calls = { refreshes: [], toggles: 0 };
	const context = { calls };

	function wrap(selector) {
		const element = {
			val: (value) => (value === undefined ? values[selector] : (values[selector] = value, element)),
			prop: () => element,
			is: () => false,
			hasClass: (name) => name === 'select2-hidden-accessible',
			selectmenu: () => undefined,
			delayKeyup: () => element,
			trigger: (name) => {
				calls.refreshes.push(`${selector} ${name}`);

				// jQuery runs the inline handler for a triggered change event.
				if (name === 'change.select2' && inlineHandlers.includes(selector)) {
					context.setSNMP();
				}

				return element;
			},
		};

		return element;
	}

	context.$ = wrap;
	context.toggleFields = () => { calls.toggles++; };
	context.checkSNMPPassphrase = () => {};
	context.defaultSNMPAuthProtocol = 'SHA';
	context.defaultSNMPPrivProtocol = 'AES';

	const declaration = /^var snmp_updating = false;$/m.exec(layoutSource);
	assert.notEqual(declaration, null, 'layout.js must declare snmp_updating');

	vm.createContext(context);
	vm.runInContext([
		"var snmp_password = '', snmp_auth_protocol = '', snmp_priv_protocol = '', snmp_priv_passphrase = '', snmp_security_initialized = false;",
		declaration[0],
		extractFunction('storeSNMPSecurity'),
		extractFunction('setSNMPSecurity'),
		extractFunction('setSNMP'),
		extractFunction('updateSNMPFields'),
	].join('\n'), context);

	return context;
}

test('setSNMP refreshes select2 once when its own refresh re-enters the onchange handler', () => {
	const context = load();

	// Without a re-entry guard this overflows the call stack.
	assert.doesNotThrow(() => context.setSNMP());

	// The first run also refreshes the security level while initialising it.
	assert.deepEqual(context.calls.refreshes, [
		'#snmp_security_level change.select2',
		'#snmp_security_level change.select2',
		'#snmp_auth_protocol change.select2',
		'#snmp_priv_protocol change.select2',
	]);
	assert.equal(context.calls.toggles, 1);
});

test('setSNMP runs again after a completed update', () => {
	const context = load();

	context.setSNMP();
	context.setSNMP();

	assert.equal(context.calls.toggles, 2);
	assert.equal(context.calls.refreshes.length, 7);
});

test('setSNMP is usable again after an update throws', () => {
	const context = load();
	let fail = true;

	context.toggleFields = () => {
		if (fail) {
			fail = false;

			throw new Error('toggle failed');
		}

		context.calls.toggles++;
	};

	assert.throws(() => context.setSNMP(), /toggle failed/);
	assert.doesNotThrow(() => context.setSNMP());
	assert.equal(context.calls.toggles, 1);
});
