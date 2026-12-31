/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
'use strict';

/*
 * applySkin() runs after every partial page load. Its handlers must replace
 * themselves rather than stack up, and the jQuery 4 and accessibility fixes in
 * the same setup code must hold. The production functions run in Chromium with
 * the vendored jQuery 4, jQuery UI, select2 and DOMPurify.
 */

const { test, expect } = require('../fixtures/layout');
const origin = 'http://cacti-fixture';
// Page services applySkin() calls that are outside this change.
const services = ['labelVisibleGraphActions', 'clearPinnedTooltip', 'setSelectMenus', 'checkPassword',
	'checkPasswordConfirm', 'themeReady', 'setupSpecialKeys', 'setupSelectmenuScrollClose', 'setupPageTimeout',
	'setupObjectChange', 'setupCollapsible', 'setupButtonStyle', 'sessionMessageDisplay', 'renderLanguages',
	'makeFiltersResponsive', 'keepWindowSize', 'getCactiHelp', 'form_callback', 'executeFunctionByName',
	'copyToClipboard', 'blinkMe', 'applyTableSizing', 'applySelectorVisibilityAndActions', 'ajaxAnchors',
	'loadTopTab', 'handleUserMenu', 'userMenuNavigationExists', 'PopupNotice', 'PopupUnknown', 'PopupError',
	'PopupWarning'];

async function boot(page, file, body) {
	await page.route(origin + '/**', route => route.fulfill({
		contentType: 'text/html', body: `<!DOCTYPE html><html><head><title>Cacti</title></head><body>${body}</body></html>`,
	}));
	await page.goto(origin + '/' + file);
	// The real include/layout.js, after select2 and DOMPurify, which it uses; the
	// page services below are replaced once it has loaded.
	await page.load({ scripts: ['include/js/select2.js', 'include/js/purify.js', 'include/layout.js'] });
	await page.addScriptTag({ content: `
		var theme, pageName, shiftPressed = false, pinnedTooltipElement = null, keyup_delay = 500;
		var select2SearchRows = 10, multiSelectAllText = 'All', multiSelectCountText = 'selected';
		var errorReasonTitle = 'Error', errorOnPage = 'Error page', mixedReasonTitle = 'Mixed', mixedOnPage = 'Mixed page';
		var sessionMessageTitle = 'Saved', sessionMessageSave = 'Saved page', sessionMessage = null, sessionNotices;
		var displayed = [], notices = [], loads = [], responsive = 0;
		function shouldCaptureClick() { return true; }
		function loadUrl(options) { loads.push(options.url); }
		function responsiveUI() { responsive++; }
		var CsrfMagic = {end() {}};
	` });
	await page.addScriptTag({ content: `${services.map(name => `function ${name}() {}`).join('\n')}
		function sessionMessageDisplay() { displayed.push(sessionMessage && sessionMessage.message); }
		function PopupNotice(message, title) { notices.push([message, title]); }
	` });
}

const skinPage = `
	<form id="edit"><input type="password" id="password"><input type="password" id="password_confirm">
		<input type="submit" value="Save"></form>
	<table><tr><th class="sortable"><div class="sortinfo" sort-page="host.php" sort-column="hostname" sort-direction="ASC"></div>Name</th></tr></table>
	<ul id="breadcrumbs"><li><a href="host.php">Devices</a></li></ul>
	<select class="select2-multi-count" multiple><option value="1">One</option><option value="2">Two</option></select>
	<i id="icon" title="Help">?</i>
	<div id="main"></div>`;

function handlerCounts() {
	const events = (el, type, namespace) => ((window.$._data(el, 'events') || {})[type] || [])
		.filter(handler => namespace === undefined || handler.namespace === namespace).length;
	const select = document.querySelector('select.select2-multi-count');
	return {
		submit: events(document.getElementById('edit'), 'submit', 'cactiDebounce'),
		tooltipFocus: events(document.getElementById('icon'), 'focus', 'cactiTooltipClose'),
		tooltipClick: events(document.getElementById('icon'), 'click', 'cactiTooltipClose'),
		shiftUp: events(document, 'keyup', 'cactiShift'),
		shiftDown: events(document, 'keydown', 'cactiShift'),
		pinClick: events(document, 'click', 'cactiTooltipPin'),
		pinKeyup: events(document, 'keyup', 'cactiTooltipPin'),
		password: events(document.getElementById('password'), 'keyup', 'cactiCheckPass'),
		confirm: events(document.getElementById('password_confirm'), 'keyup', 'cactiCheckPassConfirm'),
		count: events(select, 'change', 'cactiCount') + events(select, 'select2:select', 'cactiCount'),
		sort: events(document.querySelector('th.sortable'), 'click', 'cactiSort'),
		crumb: events(document.querySelector('#breadcrumbs a'), 'click', 'cactiBreadcrumb'),
		orientation: events(window, 'orientationchange', 'cactiResponsive'),
		fullscreen: events(window, 'fullscreenchange', 'cactiResponsive'),
		windowTypes: Object.keys(window.$._data(window, 'events') || {}).sort(),
	};
}

test('reapplying the skin updates only the conditional controls in the changed form', async ({ cactiPage: page }) => {
	const body = `
		<form id="device">
			<select name="version"><option>2</option><option>3</option></select>
			<input name="enabled" type="checkbox">
			<div class="formRow"><input id="username" data-cacti-when='{"version":["3"],"enabled":["on"]}'></div>
			<input id="locked" disabled data-cacti-when='{"version":["3"]}'>
		</form>
		<input id="outside" data-cacti-when='{"version":["3"]}'>`;
	await boot(page, 'host.php', skinPage + body);
	await page.evaluate(() => { applySkin(); applySkin(); });
	const user = page.locator('#username');
	await expect(user).toBeHidden();
	await expect(user).toBeDisabled();
	await page.selectOption('[name="version"]', '3');
	await expect(user).toBeDisabled();
	await page.check('[name="enabled"]');
	await expect(user).toBeVisible();
	await expect(user).toBeEnabled();
	await expect(page.locator('#locked')).toBeDisabled();
	await expect(page.locator('#outside')).toBeEnabled();
	await page.uncheck('[name="enabled"]');
	await expect(user).toBeDisabled();
});

test('repeated applySkin passes leave one handler per control', async ({ cactiPage: page }) => {
	await boot(page, 'host.php', skinPage);

	// The first pass takes the no-theme branch and sets the theme; the later
	// passes take the themed branch, as they do after a partial page load.
	await page.evaluate(() => { applySkin(); setupSortable(); setupBreadcrumbs(); setupResponsiveMenuAndTabs(); });
	const once = await page.evaluate(handlerCounts);
	await page.evaluate(() => {
		for (let pass = 0; pass < 3; pass++) {
			applySkin(); setupSortable(); setupBreadcrumbs(); setupResponsiveMenuAndTabs();
		}
	});
	const after = await page.evaluate(handlerCounts);

	expect(after).toEqual(once);
	expect(after).toEqual({
		submit: 1, tooltipFocus: 1, tooltipClick: 1, shiftUp: 1, shiftDown: 1, pinClick: 2, pinKeyup: 1,
		password: 1, confirm: 1, count: 2, sort: 1, crumb: 1, orientation: 1, fullscreen: 1,
		windowTypes: ['fullscreenchange', 'orientationchange'],
	});

	// The remaining handlers still do their job, once each.
	await page.locator('th.sortable').click();
	expect(await page.evaluate(() => loads)).toEqual(['host.php?sort_column=hostname&sort_direction=ASC&add=reset']);
	await page.evaluate(() => $(window).trigger('orientationchange'));
	expect(await page.evaluate(() => responsive)).toBe(1);
	await page.keyboard.down('Shift');
	expect(await page.evaluate(() => shiftPressed)).toBe(true);
	await page.keyboard.up('Shift');
	await page.evaluate(() => $('select.select2-multi-count').val(['1']).trigger('change'));
	await expect(page.locator('.select2-count-label')).toHaveText('1 selected');
});

for (const [action, selected] of [['tree', '#treeview'], ['list', '#listview'], ['preview', '#preview']]) {
	test(`graph view ${action} tab exposes aria-selected as an attribute`, async ({ cactiPage: page }) => {
		await boot(page, `graph_view.php?action=${action}`, `
			<a class="lefttab" id="tab-graphs">Graphs</a>
			<a id="preview">Preview</a><a id="listview">List</a><a id="treeview">Tree</a>`);
		await page.evaluate(() => setGraphTabs());
		for (const id of ['#preview', '#listview', '#treeview']) {
			await expect(page.locator(id)).toHaveAttribute('aria-selected', id === selected ? 'true' : 'false');
		}
	});
}

test('password checks run once after typing pauses, and plain delayKeyup still adds handlers', async ({ cactiPage: page }) => {
	await boot(page, 'user_admin.php', skinPage + '<input id="filter">');
	await page.evaluate(() => {
		window.checks = [];
		window.checkPassword = url => checks.push(url);
		window.checkPasswordConfirm = () => checks.push('confirm');
		applySkin();
		applySkin();
	});
	await page.locator('#password').pressSequentially('secret');
	await page.locator('#password_confirm').pressSequentially('secret');
	await expect.poll(() => page.evaluate(() => checks.length), { timeout: 3000 }).toBe(2);
	expect(await page.evaluate(() => checks)).toEqual([origin + '/user_admin.php?action=checkpass', 'confirm']);

	// Without a namespace each call adds its own handler, as page scripts expect.
	const counted = await page.evaluate(() => {
		window.typed = 0;
		$('#filter').delayKeyup(() => typed++, 500).delayKeyup(() => typed++, 500);
		return $._data(document.getElementById('filter'), 'events').keyup.length;
	});
	expect(counted).toBe(2);
	await page.locator('#filter').press('a');
	await expect.poll(() => page.evaluate(() => typed), { timeout: 3000 }).toBe(2);
});

test('the button of a masked field shows and hides only its own value', async ({ cactiPage: page }) => {
	await boot(page, 'host.php', skinPage + `<input type="password" id="snmp_community" value="public">
		<button type="button" class="formUnmask" aria-controls="snmp_community" aria-pressed="false"><i class="ti ti-eye"></i></button>`);
	// A partial page load runs applySkin() again. One click must still toggle once.
	await page.evaluate(() => { applySkin(); applySkin(); });
	const button = page.locator('.formUnmask');

	await button.click();
	await expect(page.locator('#snmp_community')).toHaveAttribute('type', 'text');
	await expect(button).toHaveAttribute('aria-pressed', 'true');
	await expect(button.locator('i')).toHaveClass('ti ti-eye-off');
	await expect(page.locator('#password')).toHaveAttribute('type', 'password');

	await button.click();
	await expect(page.locator('#snmp_community')).toHaveAttribute('type', 'password');
	await expect(button).toHaveAttribute('aria-pressed', 'false');
	await expect(button.locator('i')).toHaveClass('ti ti-eye');
});

test('raiseMessage shows its own message once and keeps the pending one', async ({ cactiPage: page }) => {
	await boot(page, 'settings.php', '');
	// With nothing pending, and then with a pending message that must survive.
	await page.evaluate(() => raiseMessage('Title', 'Header', 'first', MESSAGE_LEVEL_INFO));
	expect(await page.evaluate(() => sessionMessage)).toBeNull();
	await page.evaluate(() => {
		sessionMessage = { message: 'pending', level: MESSAGE_LEVEL_INFO };
		raiseMessage('Title', 'Header', 'second', MESSAGE_LEVEL_ERROR);
	});
	expect(await page.evaluate(() => displayed)).toEqual(['first', 'second']);
	expect(await page.evaluate(() => sessionMessage)).toEqual({ message: 'pending', level: 1 });
});

test('session notices keep their titles', async ({ cactiPage: page }) => {
	await boot(page, 'host.php', '');
	await page.evaluate(() => {
		sessionNotices = [{ message: 'Saved', title: 'Device Saved', level: MESSAGE_LEVEL_INFO }];
		sessionNoticesDisplay();
	});
	expect(await page.evaluate(() => notices)).toEqual([['Saved', 'Device Saved']]);
});

test('untyped session notices, such as the created graphs list, open the Operation successful dialog', async ({ cactiPage: page }) => {
	await boot(page, 'graphs_new.php', '');
	const shown = await page.evaluate(() => {
		const seen = [];
		window.sessionMessageDisplay = () => seen.push([sessionMessage.message, sessionMessage.level, sessionMessageTitle, sessionMessageSave]);
		sessionNotices = [
			{ id: 'debug_message', message: 'Created: Router - Traffic', title: null, level: MESSAGE_LEVEL_NONE },
			{ message: 'Other', title: 'Own Title', level: MESSAGE_LEVEL_NONE },
		];
		sessionNoticesDisplay();
		return { seen, notices, title: sessionMessageTitle, pending: sessionMessage };
	});
	expect(shown).toEqual({
		seen: [
			['Created: Router - Traffic', 0, 'Saved', 'Saved page'],
			['Other', 0, 'Own Title', 'Saved page'],
		],
		notices: [],
		title: 'Saved',
		pending: null,
	});
});

test('drill-down labels work with jQuery 4, which has no jQuery.trim', async ({ cactiPage: page }) => {
	await boot(page, 'graph_view.php', `
		<div class="graphDrillDownToggle"><span class="graphDrillDownMenu" role="button" tabindex="0">Menu</span><div class="iconWrapper">
			<a class="iconLink" href="#"><i class="ti ti-star"></i>  Plugin Action  </a>
		</div></div>`);
	expect(await page.evaluate(() => typeof $.trim)).toBe('undefined');
	// Opening the strip labels its icons; that code is local to initGraphDrilldown().
	await page.evaluate(() => { initGraphDrilldown(); $('.graphDrillDownMenu').trigger('click'); });
	await expect(page.locator('.iconLabel')).toHaveText('Plugin Action');
});

for (const [tree, action] of [[false, 'view-preview'], [true, 'view-tree']]) {
	test(`MRTG links carry a query string in the ${action} view`, async ({ cactiPage: page }) => {
		await boot(page, 'graph_view.php', `${tree ? '<div id="navigation"></div>' : ''}<a id="graph_5_mrtg" href="#">MRTG</a>`);
		await page.evaluate(() => {
			window.urlPath = '/cacti/';
			window.pageName = 'graph_view.php';
			$.ajaxQ = { abortAll() {} };
			$.getJSON = () => ({ done() { return this; }, fail() { return this; } });
			window.getTimestampFromDate = Number;
			window.getMainWidth = () => 1200;
			window.closeDateFilters = window.responsiveResizeGraphs = window.setFilters = window.realtimeGrapher = () => {};
			initializeGraphs();
		});
		await expect(page.locator('#graph_5_mrtg')).toHaveAttribute('href', `/cacti/graph_view.php?action=${action}&local_graph_id=5`);
	});
}
