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
const test = require('node:test');
const { layoutWindow } = require('./helpers/layout');

test('the button of a masked field toggles only its own field', (t) => {
	const window = layoutWindow(t, {
		html: '<input id="snmp_community" type="password"><input id="other" type="password">' +
			'<button class="formUnmask" aria-controls="snmp_community" aria-pressed="false"><i class="ti ti-eye"></i></button>',
		globals: { CsrfMagic: { end() {} }, keyup_delay: 500 },
	});
	const document = window.document;
	const button = document.querySelector('.formUnmask');
	const icon = button.querySelector('i');
	const type = (id) => document.getElementById(id).getAttribute('type');

	// The other page-behaviour steps of applySkin() are not under test here.
	for (const name of ['labelVisibleGraphActions', 'setSelectMenus', 'setGraphTabs', 'setupSortable', 'setupBreadcrumbs',
		'applyTableSizing', 'setupPageTimeout', 'setupSpecialKeys', 'setupCollapsible', 'ajaxAnchors',
		'applySelectorVisibilityAndActions', 'setupObjectChange', 'setupSelectmenuScrollClose', 'makeFiltersResponsive',
		'setupResponsiveMenuAndTabs', 'setupButtonStyle']) {
		window[name] = () => {};
	}

	window.applySkin();

	button.click();
	assert.equal(type('snmp_community'), 'text');
	assert.equal(button.getAttribute('aria-pressed'), 'true');
	assert.deepEqual([...icon.classList], ['ti', 'ti-eye-off']);

	button.click();
	assert.equal(type('snmp_community'), 'password');
	assert.equal(button.getAttribute('aria-pressed'), 'false');
	assert.deepEqual([...icon.classList], ['ti', 'ti-eye']);
	assert.equal(type('other'), 'password');
});
