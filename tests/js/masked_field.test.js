/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

'use strict';

/* The button next to a masked field shows its value and hides it again. */

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '..', '..', 'include', 'layout.js'), 'utf8');

/* a stand-in for the jQuery calls the handler makes, on plain objects */
function wrap(element) {
	return {
		attr(name, value) {
			if (value === undefined) return element.attributes[name];
			element.attributes[name] = value;
			return this;
		},
		find: () => wrap(element.icon),
		toggleClass(name, on) {
			element.classes[on ? 'add' : 'delete'](name);
			return this;
		}
	};
}

test('the button of a masked field toggles only its own field', () => {
	const start = source.indexOf("$('.formUnmask').rebind('click', ");
	assert.notEqual(start, -1, 'applySkin() must bind the button');

	const end = source.indexOf('\n\t});', start);
	const fields = {
		snmp_community: { attributes: { type: 'password' } },
		other: { attributes: { type: 'password' } }
	};
	const icon = { classes: new Set(['fa', 'fa-eye']) };
	const button = { attributes: { 'aria-controls': 'snmp_community', 'aria-pressed': 'false' }, icon };
	let click;

	const $ = target => target === '.formUnmask' ? { rebind: (event, handler) => { click = handler; } } : wrap(target);

	vm.runInNewContext(source.slice(start, end) + '\n});', { $, document: { getElementById: id => fields[id] } });

	click.call(button);
	assert.equal(fields.snmp_community.attributes.type, 'text');
	assert.equal(button.attributes['aria-pressed'], 'true');
	assert.deepEqual([...icon.classes], ['fa', 'fa-eye-slash']);

	click.call(button);
	assert.equal(fields.snmp_community.attributes.type, 'password');
	assert.equal(button.attributes['aria-pressed'], 'false');
	assert.deepEqual([...icon.classes], ['fa', 'fa-eye']);
	assert.equal(fields.other.attributes.type, 'password');
});
