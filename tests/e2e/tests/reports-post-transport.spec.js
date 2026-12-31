/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
'use strict';

const { test, expect } = require('../fixtures/layout');

// Serve a same-origin page so the checked-in action map is consulted; an
// about:blank origin would return before reaching it.
test.beforeEach(async ({ cactiPage: page }) => {
	await page.load({ url: 'http://cacti-fixture/cacti/index.php', html: '<!doctype html><title>fixture</title>' });
});

test('every reports.php mutation is sent as a POST', async ({ cactiPage: page }) => {
	const actions = ['save', 'actions', 'send', 'remove_history', 'ajax_dnd', 'item_moveup', 'item_movedown', 'item_remove'];
	const results = await page.evaluate(names => names.map(name => cactiIsPostActionUrl(`/cacti/reports.php?action=${name}&id=1`)), actions);
	expect(results).toEqual(actions.map(() => true));
});

test('reports.php views and other origins keep GET transport', async ({ cactiPage: page }) => {
	const hrefs = ['/cacti/reports.php?action=edit&id=1', '/cacti/reports.php?action=item_edit&id=1', '/cacti/reports.php', 'https://external.example/cacti/reports.php?action=save'];
	const results = await page.evaluate(list => list.map(href => cactiIsPostActionUrl(href)), hrefs);
	expect(results).toEqual(hrefs.map(() => false));
});
