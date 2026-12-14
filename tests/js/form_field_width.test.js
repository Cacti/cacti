/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 | Licensed under the GNU General Public License, version 2 or later.     |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');
const vm = require('node:vm');
const { extractLayoutFunction } = require('./layout_source.js');

function box(width, outer, extra = {}) {
	return Object.assign({ length: 1, width: () => width, outerWidth: () => outer }, extra);
}

function maxWidth({ column, cell, sizing, width, outer }) {
	const field = box(width, outer, {
		css: () => sizing,
		closest: () => cell || { length: 0 }
	});
	const context = vm.createContext({ field, column: { prop: () => column } });

	vm.runInContext(extractLayoutFunction('formFieldMaxWidth'), context);

	return vm.runInContext('formFieldMaxWidth(field, column)', context);
}

test('a text field fits inside the padding of its form cell', () => {
	/* Midwinter: a 574px column, a cell with 55px of padding and a field with 6px of border and padding */
	assert.equal(maxWidth({ column: 574, cell: box(574, 629), sizing: 'content-box', width: 574, outer: 580 }), 513);
	assert.equal(maxWidth({ column: 574, cell: box(574, 629), sizing: 'border-box', width: 574, outer: 574 }), 519);
});

test('a field outside a form cell may use the whole column', () => {
	assert.equal(maxWidth({ column: 574, cell: null, sizing: 'border-box', width: 600, outer: 600 }), 574);
});

test('responsiveUI caps the fields with that width', () => {
	assert.match(extractLayoutFunction('responsiveUI'), /formFieldMaxWidth\(\$\(this\), \$column\)/);
});
