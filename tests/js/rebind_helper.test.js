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

// rebind() against real jQuery: the observable contract is that a second
// rebind replaces the first handler instead of stacking beside it.
function page(t) {
	const window = layoutWindow(t, { html: '<div id="box"><span class="item"></span><span class="other"></span></div>' });

	return { window, $: window.$, item: window.document.querySelector('.item'), other: window.document.querySelector('.other'), box: window.document.getElementById('box') };
}

test('rebind unbinds then binds a direct handler and returns the set', (t) => {
	const { $, box } = page(t);
	const runs = [];
	const set = $(box);

	assert.equal(set.rebind('click', () => runs.push('first')), set);
	assert.equal(set.rebind('click', () => runs.push('second')), set);
	box.click();

	assert.deepEqual(runs, ['second']);
});

test('rebind preserves the selector for delegated handlers', (t) => {
	const { $, box, item, other } = page(t);
	const runs = [];

	$(box).on('click', () => runs.push('direct'));
	$(box).rebind('click', '.item', () => runs.push('first'));
	$(box).rebind('click', '.item', () => runs.push('second'));
	$(box).rebind('click', '.other', () => runs.push('other'));
	item.click();
	other.click();

	// The direct handler and the .other handler survive rebinding .item.
	assert.deepEqual(runs, ['second', 'direct', 'other', 'direct']);
});

test('rebind preserves the selector for the two-argument event-map overload', (t) => {
	const { $, box, item } = page(t);
	const runs = [];

	$(box).on('click', () => runs.push('direct'));
	// jQuery's off() with an event map removes those very handlers, so binding the
	// same map again must not stack a second copy.
	const map = { click: () => runs.push('mapped') };

	$(box).rebind(map, '.item');
	$(box).rebind(map, '.item');
	item.click();

	assert.deepEqual(runs, ['mapped', 'direct']);
});

test('rebind treats a non-string second argument as handler data, not a selector', (t) => {
	const { $, box } = page(t);
	const runs = [];

	$(box).rebind('click', () => runs.push('first'));
	$(box).rebind('click', { count: 1 }, (event) => runs.push(['second', event.data.count]));
	box.click();

	assert.deepEqual(runs, [['second', 1]]);
});
