/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
'use strict';

/*
 * Issue #9298: runs the develop theme scripts in Chromium with the real jQuery
 * and checks what they do to the page. The scripts are served from their
 * checked-in paths, so coverage maps back to the files.
 */

const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '../../..');
require('./fixture-coverage').collectCoverage(test);

const origin = 'http://cacti-theme.test';

// Strings and helpers that Cacti's page header defines before a theme script runs.
const pageGlobals = {
	urlPath: '/cacti/',
	cactiHome: 'Cacti Home', cactiProjectPage: 'Cacti Project Page', cactiCommunityForum: 'User Community',
	cactiDocumentation: 'Documentation', reportABug: 'Report a bug', aboutCacti: 'About Cacti',
	treeView: 'Tree', listView: 'List', previewView: 'Preview', searchFilter: 'Search', searchRFilter: 'Search Regex',
	cactiGeneral: 'General', justCacti: 'Cacti', cactiSpine: 'Spine', cactiRRDProxy: 'RRDProxy',
	cactiContributeTo: 'Contribute', cactiDevHelp: 'Develop', cactiDonate: 'Donate', cactiTranslate: 'Translate',
	cactiProfile: 'Profile', editProfile: 'Edit Profile', changePassword: 'Change Password', logout: 'Logout',
	noFileSelected: 'No file selected', cactiAction: 'edit',
};

async function openPage(page, body) {
	await page.route(`${origin}/**`, route => {
		// The page is served from /cacti/, as urlPath says; files resolve below the repository root.
		const file = new URL(route.request().url()).pathname.slice(1).replace(/^cacti\//, '');
		if (file.endsWith('.php')) {
			return route.fulfill({ contentType: 'text/html', body: `<!DOCTYPE html><html><body>${body}</body></html>` });
		}
		const full = path.resolve(root, file);
		if (!full.startsWith(root + path.sep) || !fs.existsSync(full)) return route.fulfill({ status: 404, body: '' });
		return route.fulfill({ path: full, contentType: file.endsWith('.js') ? 'text/javascript' : undefined });
	});
	await page.goto(`${origin}/cacti/host.php?action=edit&id=1`);
	await page.evaluate(globals => {
		window.errors = [];
		window.addEventListener('error', event => window.errors.push(event.message));
		Object.assign(window, globals);
		const store = { get() { return null; }, set() {}, isSet() { return false; }, remove() {} };
		window.Storages = { localStorage: store, sessionStorage: store, cookieStorage: store };
	}, pageGlobals);
	await page.addScriptTag({ url: `${origin}/include/js/jquery.js` });
	await page.evaluate(() => {
		// jQuery UI and Cacti's layout.js helpers are not loaded; the theme scripts only call them.
		for (const name of ['button', 'controlgroup', 'draggable', 'menu', 'selectmenu', 'tooltip', 'rebind']) {
			$.fn[name] = function () { return this; };
		}
	});
}

async function loadScript(page, file) {
	await page.addScriptTag({ url: `${origin}/${file}` });
}

// The page header loads the shared classic theme setup before the theme's own script.
async function loadClassicTheme(page, theme) {
	await loadScript(page, 'include/themes/classic.js');
	await loadScript(page, `include/themes/${theme}/main.js`);
}

// The classic themes share the page setup in include/themes/classic.js; each fixed a part of it.
const classicThemes = {
	cacti: { bottom: true, logoSize: '20px', helpLinks: true },
	deepness: { bottom: true, logoSize: '20px', helpLinks: true },
	emerald: { bottom: true, helpLinks: true },
	paw: { bottom: true, logoSize: '20px', helpLinks: true },
	raspberry: { bottom: true, logoSize: '20px' },
	'paper-plane': { logoIcons: 'ti ti-send' },
	// the color dropdown icon comes from the shared dropcolor widget in layout.js, not the theme
	dark: {},
};

for (const [theme, expected] of Object.entries(classicThemes)) {
	test(`${theme} themeReady builds the page bottom, logo and help menu`, async ({ page }) => {
		await openPage(page, '<div id="cactiContent"></div><div class="cactiLoginLogo"></div><div class="cactiLogoutLogo"></div>' +
			'<div class="maintabs"><nav><ul></ul></nav></div>' +
			'<select class="colordropdown" id="color_id"><option value="1">None</option><option value="2" data-color="FF0000">Red</option></select><span id="color_id-button"></span>');
		await loadClassicTheme(page, theme);
		const result = await page.evaluate(() => {
			// Navigation helpers from layout.js, not under test here.
			window.setMenuVisibility = () => {};
			window.setNavigationScroll = () => {};
			window.ajaxAnchors = () => {};
			window.keepWindowSize = () => {};
			themeReady();
			$('#color_id').val('2').trigger('change');
			const bottom = $('#cactiPageBottom');
			const icon = $('#color_id-button .color-icon')[0];
			return {
				errors: window.errors,
				bottom: bottom.length === 1 && bottom.prev().is('#cactiContent') && bottom.children().length === 0,
				logoSize: $('.cactiLoginLogo')[0].style.fontSize,
				logoIcons: $('.cactiLoginLogo i').attr('class'),
				logoutIcons: $('.cactiLogoutLogo i').attr('class'),
				helpLinks: $('#submenu-user-help a[href^="https:"]').map((index, link) => `${link.target}|${link.rel}`).get(),
				colorIcon: icon ? [icon.style.backgroundColor, icon.style.width, icon.style.height] : null,
			};
		});

		expect(result.errors).toEqual([]);
		if (expected.bottom) expect(result.bottom).toBe(true);
		if (expected.logoSize) expect(result.logoSize).toBe(expected.logoSize);
		if (expected.logoIcons) {
			expect(result.logoIcons).toEqual(expected.logoIcons);
			expect(result.logoutIcons).toEqual(expected.logoIcons);
		}
		if (expected.helpLinks) {
			expect(result.helpLinks.length).toBeGreaterThan(0);
			expect(new Set(result.helpLinks)).toEqual(new Set(['_blank|noopener']));
		}
		if (expected.colorIcon) expect(result.colorIcon).toEqual(['rgb(255, 0, 0)', '16px', '16px']);
	});
}

// Emerald: everything themeReady() wires up, with the real storage and rebind helpers.
const layoutSource = fs.readFileSync(path.join(root, 'include/layout.js'), 'utf8');
function layoutFunction(signature) {
	const start = layoutSource.indexOf(signature);
	let depth = 0;
	for (let offset = layoutSource.indexOf('{', start); offset < layoutSource.length; offset++) {
		if (layoutSource[offset] === '{') depth++;
		if (layoutSource[offset] === '}' && --depth === 0) return layoutSource.slice(start, offset + 1) + ';';
	}
	throw new Error(`${signature} not found in include/layout.js`);
}

test('emerald themeReady decorates filters, builds the menus and keeps navigation state', async ({ page }) => {
	await openPage(page, '<div id="cactiContent"><table><tr>' +
		'<td><input type="text" id="filter"></td><td><input type="text" id="filterd"></td><td><input type="text" id="rfilter"></td></tr></table>' +
		'<table class="tableHeader"><tr><th id="sortable"><i class="fa fa-sort"></i>Name</th></tr></table></div>' +
		'<div class="maintabs"><nav><ul><li><a id="tab-graphs" class="lefttab" href="#">Graphs</a></li></ul></nav></div>' +
		'<div><ul class="menuoptions" style="display:none"><li>Profile</li></ul></div>' +
		'<div id="navigation"><div id="nav"><ul>' +
		'<li class="menuitem" id="menu-a"><a class="active" href="#a">A</a><ul><li><a class="selected">Selected</a></li></ul></li>' +
		'<li class="menuitem" id="menu-b"><a class="active" href="#b">B</a><ul><li><a>Other</a></li></ul></li>' +
		'<li class="menuitem" id="menu-c"><ul><li><a>Last</a></li></ul><a class="active" href="#c">C</a></li>' +
		'</ul></div></div>');
	await loadScript(page, 'include/js/js.storage.js');
	await page.addScriptTag({ content: layoutFunction('$.fn.rebind = function') });
	await loadClassicTheme(page, 'emerald');
	await page.evaluate(() => {
		$.fx.off = true;
		window.Storages.sessionStorage.removeAll();
		window.Storages.sessionStorage.set('menu-b', 'active');
		window.setNavigationScroll = () => {};
		window.ajaxAnchors = () => {};
		window.keepWindowSize = () => {};
		themeReady();
	});

	for (const id of ['filter', 'filterd', 'rfilter']) {
		await expect(page.locator(`#${id} + i.ti-search.filter`)).toHaveCount(1);
	}
	await expect(page.locator('#rfilter')).toHaveAttribute('placeholder', 'Search Regex');
	await expect(page.locator('#submenu-tab-graphs a')).toHaveText(['Tree', 'List', 'Preview']);
	await expect(page.locator('#tab-graphs').locator('..')).toHaveClass(/maintabs-has-submenu/);

	// A section opens only while it holds the selected page; the stored state follows it.
	await expect(page.locator('#menu-a > ul')).toBeVisible();
	await expect(page.locator('#menu-b > ul')).toBeHidden();
	expect(await page.evaluate(() => ['menu-a', 'menu-b'].map(id => window.Storages.sessionStorage.get(id)))).toEqual(['active', 'collapsed']);

	await page.locator('#menu-b > a').click();
	await expect(page.locator('#menu-b > ul')).toBeVisible();
	await expect(page.locator('#menu-a > ul')).toBeHidden();
	await page.locator('#menu-b > a').click();
	await expect(page.locator('#menu-b > ul')).toHaveAttribute('aria-expanded', 'false');
	await page.locator('#menu-c > a').click();
	expect(await page.evaluate(() => ['menu-a', 'menu-b', 'menu-c'].map(id => window.Storages.sessionStorage.get(id))))
		.toEqual(['collapsed', 'collapsed', 'collapsed']);

	await page.locator('.action-icon-user').click();
	await expect(page.locator('.menuoptions')).toBeVisible();
	await page.locator('.action-icon-user').click();
	await expect(page.locator('.menuoptions')).toBeHidden();

	await page.locator('#sortable').hover();
	await expect(page.locator('#sortable')).toHaveClass(/tableHeaderColumnHover/);
	await page.mouse.move(0, 0);
	await expect(page.locator('#sortable')).not.toHaveClass(/tableHeaderColumnHover/);
	expect(await page.evaluate(() => window.errors)).toEqual([]);
});

// What each classic theme adds to the shared page setup. bottom is the footer
// markup, ids the graph view link ids, stored whether the navigation opens the
// sections kept in session storage rather than the one holding the page.
const classicSetup = {
	cacti: { tabs: true, bottom: '', ids: ['', '', ''], resize: 1, stored: true },
	raspberry: { tabs: true, bottom: '', ids: ['', '', ''], resize: 1, stored: true },
	deepness: { tabs: true, bottom: '', ids: ['tab-graphs-tree-view', 'tab-graphs-list-view', 'tab-graphs-pre_view'], loggedInAs: true, resize: 1 },
	paw: { tabs: true, bottom: '', ids: ['tab-graphs-tree-view', 'tab-graphs-list-view', 'tab-graphs-pre_view'], loggedInAs: true, resize: 1 },
	emerald: { tabs: true, bottom: '', ids: ['tab-graphs-tree-view', 'tab-graphs-list-view', 'tab-graphs-pre_view'], loggedInAs: true, resize: 1 },
	'paper-plane': {
		tabs: true, bottom: '<a class="bottom_scroll_up action-icon-user" href="#"><i class="ti ti-circle-arrow-up"></i></a>',
		ids: ['tab-graphs-tree-view', 'tab-graphs-list-view', 'tab-graphs-pre_view'], spans: true, loggedInAs: true, resize: 0, importFile: true,
	},
	sunrise: {
		tabs: true, bottom: '<span class="cactiVersion">Version 1.3.0</span><a class="bottom_scroll_up action-icon-user" href="#"><i class="ti ti-circle-arrow-up-filled"></i></a>',
		ids: ['tab-graphs-tree-view', 'tab-graphs-list-view', 'tab-graphs-pre-view'], spans: true, loggedInAs: true, resize: 0, importFile: true,
	},
	// keepWindowSize() lays out the first page; later page loads trigger a resize
	dark: { resize: 0, importFile: true },
	modern: { resize: 0, importFile: true },
};

const classicPage = '<div class="cactiLoginLogo"></div><span class="loggedInAs" style="display:none">admin</span>' +
	'<div class="maintabs"><nav><ul><li><a id="tab-console" class="lefttab" href="#">Console</a></li><li><a id="tab-graphs" class="lefttab" href="#">Graphs</a></li></ul></nav></div>' +
	'<div><ul class="menuoptions" style="display:none"><li>Profile</li></ul></div>' +
	'<div class="cactiConsoleNavigationArea"><div id="navigation"><table><tr><td>Old menu</td></tr></table><div id="nav"><ul>' +
	'<li class="menuitem" id="menu-a"><a class="active" href="#a">A</a><ul><li><a class="selected">Selected</a></li></ul></li>' +
	'<li class="menuitem" id="menu-b"><a class="active" href="#b">B</a><ul><li><a>Other</a></li></ul></li>' +
	'</ul></div></div><div id="menu">Menu</div></div>' +
	'<div id="navigation_right" style="height:50px;overflow:scroll"><div style="height:500px">Content</div></div>' +
	'<div id="cactiContent"><table><tr><td><input type="text" id="filter"></td></tr></table>' +
	'<table><tr class="tableHeader"><th id="unsorted" class="sortable"><i class="ti ti-caret-down-filled"></i></th><th id="fasort"><i class="fa fa-sort"></i></th></tr></table>' +
	'<div class="checkboxgroup"><input type="checkbox"><br><input type="checkbox"><br></div>' +
	'<label class="import_label">Import</label><input class="import_button" type="text"><span class="import_text"></span>' +
	'<select id="drp_action"><option value="0">None</option><option value="1">Delete</option></select><button id="submit">Go</button>' +
	'<select id="graph_type_id"><option value="1">Comment</option><option value="4">Line</option><option value="5">Area</option></select><select id="alpha" disabled><option>FF</option></select>' +
	'<div class="formItemDescription">Help</div></div>';

for (const [theme, expected] of Object.entries(classicSetup)) {
	test(`${theme} wires the shared classic page setup with its own changes`, async ({ page }) => {
		await openPage(page, classicPage);
		await loadScript(page, 'include/js/js.storage.js');
		await page.addScriptTag({ content: layoutFunction('$.fn.rebind = function') });
		await loadClassicTheme(page, theme);
		await page.evaluate(() => {
			$.fx.off = true;
			$.easing.easeInOutQuart = $.easing.swing;
			window.calls = { resize: 0, keepWindowSize: 0, setNavigationScroll: 0, button: [] };
			window.cactiVersion = '1.3.0';
			window.setNavigationScroll = () => calls.setNavigationScroll++;
			window.ajaxAnchors = () => {};
			window.keepWindowSize = () => calls.keepWindowSize++;
			$.fn.button = function (action) { calls.button.push(action || this.attr('class')); return this; };
			const stop = $.fn.stop;
			$.fn.stop = function (...args) { calls.stop = (calls.stop || 0) + 1; return stop.apply(this, args); };
			$(window).on('resize', () => calls.resize++);
			window.Storages.sessionStorage.removeAll();
			window.Storages.sessionStorage.set('menu-b', 'active');
		});

		await page.evaluate(() => new Promise(resolve => { themeReady(); setTimeout(resolve, 10); }));
		const first = await page.evaluate(() => ({
			bottom: $('#cactiPageBottom').html(),
			ids: $('#submenu-tab-graphs a').map((index, link) => link.id).get(),
			spans: $('#submenu-tab-graphs a > span').length,
			help: $('#submenu-user-help a').length,
			loggedInAs: $('.loggedInAs').is(':visible'),
			oldMenu: $('#navigation > table').length,
			menu: $('#navigation > #menu').length,
			open: ['menu-a', 'menu-b'].filter(id => $(`#${id} > ul`).is(':visible')),
			filterIcon: $('#filter + i.ti-search.filter').length,
			checkboxBreaks: $('.checkboxgroup br').length,
			importText: $('.import_text').text(),
			calls: { ...window.calls },
		}));

		expect(first.bottom).toBe(expected.tabs ? expected.bottom : undefined);
		expect(first.ids).toEqual(expected.ids || []);
		expect(first.spans).toBe(expected.spans ? 3 : 0);
		expect(first.help).toBe(expected.tabs ? 6 : 0);
		expect(first.loggedInAs).toBe(expected.loggedInAs === true);
		expect([first.oldMenu, first.menu]).toEqual(expected.tabs ? [0, 1] : [1, 0]);
		expect(first.open).toEqual([expected.stored ? 'menu-b' : 'menu-a']);
		expect(first.filterIcon).toBe(1);
		expect(first.checkboxBreaks).toBe(expected.tabs ? 2 : 0);
		expect(first.importText).toBe(expected.importFile ? 'No file selected' : '');
		expect(first.calls).toEqual({ resize: expected.resize, keepWindowSize: 1, setNavigationScroll: 1, button: expected.importFile ? ['import_label'] : [] });

		// A later page load re-runs the layout instead of adding another resize handler.
		await page.evaluate(() => themeReady());
		expect(await page.evaluate(() => [calls.resize, calls.keepWindowSize, $('#cactiPageBottom').length, $('.usertabs').length]))
			.toEqual([expected.tabs ? expected.resize * 2 + 1 : 1, 1, expected.tabs ? 1 : 0, expected.tabs ? 1 : 0]);

		const actions = await page.evaluate(async () => {
			// Animations finish on the next timer tick even with $.fx.off.
			const settle = () => new Promise(resolve => setTimeout(resolve, 50));
			const result = {};
			$('.import_button').val('devices.xml').trigger('change');
			result.importText = $('.import_text').text();
			$('#unsorted').trigger('mouseenter');
			$('#fasort').trigger('mouseenter');
			result.hover = ['unsorted', 'fasort'].filter(id => $(`#${id}`).hasClass('tableHeaderColumnHover'));
			$('#unsorted, #fasort').trigger('mouseleave');
			result.left = $('.tableHeaderColumnHover').length;
			$('.action-icon-user a.pic').trigger('click');
			await settle();
			result.userMenu = [$('.menuoptions').is(':visible')];
			$('.action-icon-user a.pic').trigger('click');
			await settle();
			result.userMenu.push($('.menuoptions').is(':visible'));
			// paper-plane and sunrise stop a running slide before starting the next
			result.stops = calls.stop || 0;
			// modern sizes the pane to the window, so it may not scroll at all
			$('#navigation_right').scrollTop(100);
			const scrolled = $('#navigation_right').scrollTop();
			$('#cactiPageBottom .bottom_scroll_up').trigger('click');
			await settle();
			result.scrolledBack = scrolled > 0 && $('#navigation_right').scrollTop() === 0;
			calls.button = [];
			$('#drp_action').val('1').trigger('change');
			$('#drp_action').val('0').trigger('change');
			result.submit = calls.button;
			result.alpha = [];
			for (const type of ['4', '5']) {
				$('#alpha').prop('disabled', true);
				$('#graph_type_id').val(type).trigger('change');
				result.alpha.push($('#alpha').prop('disabled'));
			}
			return result;
		});

		expect(actions).toEqual({
			importText: expected.importFile ? 'devices.xml' : '',
			hover: expected.tabs ? ['unsorted', 'fasort'] : [],
			left: 0,
			userMenu: expected.tabs ? [true, false] : [false, false],
			stops: expected.tabs && expected.bottom ? 3 : 0,
			scrolledBack: !!expected.bottom,
			submit: expected.tabs ? [] : ['enable', 'disable'],
			alpha: [!!expected.tabs, !!expected.tabs],
		});
		expect(await page.evaluate(() => window.errors)).toEqual([]);
	});
}

// Midwinter: the theme script and its box configuration.
async function openMidwinter(page, body, { config = true } = {}) {
	await openPage(page, body);
	if (!config) {
		// main.js fetches config.js and evaluates the text, which records no coverage for the file.
		await page.route(`${origin}/cacti/include/themes/midwinter/config.js`, route => route.fulfill({ contentType: 'text/javascript', body: '' }));
	}
	await page.evaluate(() => {
		window.midwinter = { navigationBox: { _escape: value => String(value) } };
	});
	await loadScript(page, 'include/js/lzjs.js');
	await loadScript(page, 'include/themes/midwinter/main.js');
	await page.evaluate(() => {
		window.navigated = [];
		window.colorModes = [];
		window.midWinterNavigation = element => window.navigated.push(element.attr('href'));
		window.checkThemeColorSetup = mode => window.colorModes.push(mode);
		window.getPresentHTTPError = () => {};
		window.setNavigationScroll = () => {};
	});
}

test('midwinter config gives every navigation button a box to open', async ({ page }) => {
	await openMidwinter(page, '<span class="loggedInAs">admin</span>', { config: false });
	await loadScript(page, 'include/themes/midwinter/config.js');
	const missing = await page.evaluate(() => {
		const boxes = new Set(uiConfig.boxes.map(box => box.helper || (box.overrides && box.overrides.helper) || box.type));
		// Buttons for actions rather than boxes.
		const actions = new Set(['logout', 'toggleColorMode', 'kioskMode', 'fullscreen', 'displayFilterOptions', 'displayOptions']);
		return uiConfig.buttons.map(button => button.helper).filter(helper => !boxes.has(helper) && !actions.has(helper));
	});
	expect(missing).toEqual([]);
});

test('midwinter finds the navigation entry for the page, or none, without a selector error', async ({ page }) => {
	await openMidwinter(page, '<div class="mdw-ConsoleNavigationBox"><a href="/cacti/host.php?action=edit&amp;id=1">Device</a><a href="/cacti/graphs.php">Graphs</a></div>');
	const result = await page.evaluate(() => {
		const runs = [];
		const attempt = () => {
			window.navigated = [];
			try {
				updateNavigation();
				runs.push(window.navigated);
			} catch (error) {
				runs.push(String(error));
			}
		};
		attempt();
		history.replaceState(null, '', '/cacti/graphs.php?action=list');
		attempt();
		history.replaceState(null, '', '/cacti/sites.php');
		attempt();
		return runs;
	});
	expect(result).toEqual([['/cacti/host.php?action=edit&id=1'], ['/cacti/graphs.php'], []]);
});

test('midwinter hotkeys fire on the page and not while typing in a field', async ({ page }) => {
	await openMidwinter(page, '<button id="tree" data-hotkey="ALT+SHIFT+3">Tree</button><input id="name" type="text">');
	await page.evaluate(() => {
		window.clicks = 0;
		$('#tree').on('click', () => window.clicks++);
		mdw.actions.initHotKeys();
	});
	await page.keyboard.press('Alt+Shift+Digit3');
	await page.locator('#name').focus();
	await page.keyboard.press('Alt+Shift+Digit3');
	expect(await page.evaluate(() => window.clicks)).toBe(1);
});

test('midwinter theme actions add one fullscreen listener and no resize alert', async ({ page }) => {
	const dialogs = [];
	page.on('dialog', dialog => { dialogs.push(dialog.type()); dialog.dismiss(); });
	await openMidwinter(page, '<div class="graphPage"></div><div class="compact_nav_icon" data-helper="fullscreen"><i class="ti ti-maximize"></i></div>');
	const result = await page.evaluate(() => {
		let listeners = 0;
		const add = document.addEventListener;
		document.addEventListener = function (type, ...rest) {
			if (type === 'fullscreenchange') listeners++;
			return add.call(this, type, ...rest);
		};
		setupThemeActions();
		setupThemeActions();
		$('.graphPage').trigger('resize');
		return listeners;
	});
	expect(result).toBe(1);
	expect(dialogs).toEqual([]);
});

test('midwinter fullscreen icon follows the fullscreen state', async ({ page }) => {
	await openMidwinter(page, '<div class="compact_nav_icon" data-helper="fullscreen"><i class="ti ti-maximize"></i></div>');
	const icons = await page.evaluate(() => {
		let element = document.body;
		Object.defineProperty(document, 'fullscreenElement', { configurable: true, get: () => element });
		fullScreenChangeHandler();
		const entered = $('.compact_nav_icon i').attr('class');
		element = null;
		fullScreenChangeHandler();
		return [entered, $('.compact_nav_icon i').attr('class')];
	});
	expect(icons).toEqual(['ti ti-minimize', 'ti ti-maximize']);
});

test('midwinter follows the system color scheme once, and stops when automatic mode is off', async ({ page }) => {
	await page.emulateMedia({ colorScheme: 'dark' });
	await openMidwinter(page, '');
	await page.evaluate(() => { detectSystemColorSetup('on'); detectSystemColorSetup('on'); window.colorModes = []; });
	await page.emulateMedia({ colorScheme: 'light' });
	await expect.poll(() => page.evaluate(() => window.colorModes)).toEqual(['light']);
	await page.evaluate(() => { detectSystemColorSetup('off'); window.colorModes = []; });
	await page.emulateMedia({ colorScheme: 'dark' });
	await page.waitForTimeout(100);
	expect(await page.evaluate(() => window.colorModes)).toEqual([]);
});

test('midwinter pop-over opens only when its container is on the page', async ({ page }) => {
	await openMidwinter(page, '');
	const absent = await page.evaluate(() => {
		try {
			preparePopOver('<div class="cactiTableTitleRow">Title</div>');
			togglePopOver(true);
			return 'ok';
		} catch (error) {
			return String(error);
		}
	});
	expect(absent).toBe('ok');

	await page.evaluate(() => {
		$('body').append('<div id="mdw-GridContainer-Overlay"></div><div id="mdw-GridContainer-PopOver" class="mdw-PopOver hidden">' +
			'<div class="mdw-PopOverTitle"></div><div class="mdw-PopOverContent"></div><div class="mdw-PopOverFooter"></div></div>');
	});
	const shown = await page.evaluate(() => {
		preparePopOver('<div class="cactiTableTitleRow">Delete</div><p>Sure?</p><div class="saveRow"><button value="cancel">Cancel</button></div>');
		const open = !$('#mdw-GridContainer-PopOver').hasClass('hidden');
		const title = $('.mdw-PopOverTitle').text();
		$('.mdw-PopOverFooter button[value="cancel"]').trigger('click');
		return [open, title, $('#mdw-GridContainer-PopOver').hasClass('hidden')];
	});
	expect(shown).toEqual([true, 'Delete', true]);
});

test('midwinter adds one search icon to each filter however often the page is set up', async ({ page }) => {
	await openMidwinter(page, '<div id="mdw-GridContainer-PopOver" class="hidden"></div><div id="navigation_right"></div>' +
		'<table><tr><td><input id="filter" type="text"></td><td><input id="filterd" type="text"></td><td><input id="rfilter" type="text"></td></tr></table>');
	await page.evaluate(() => new Promise(resolve => {
		setupDefaultElements();
		setTimeout(() => { setupDefaultElements(); setTimeout(resolve, 10); }, 10);
	}));
	const icons = await page.evaluate(() => ['filter', 'filterd', 'rfilter'].map(id => $(`#${id}`).siblings('i.filter').length));
	expect(icons).toEqual([1, 1, 1]);
});

test('page notices remain callable and realtime restores the page refresh interval', async ({ page }) => {
	await openPage(page, '');
	await loadScript(page, 'include/js/jquery.toast.js');
	await loadScript(page, 'include/js/ui-notices.js');
	await loadScript(page, 'include/realtime.js');
	const restored = await page.evaluate(() => {
		$.fx.off = true;
		PopupWarning('Warning');
		PopupUnknown('Info');
		PopupError('Error');
		PopupNotice('Saved');
		window.originalRefresh = 30000;
		window.refreshMSeconds = 0;
		let interval;
		window.setupPageTimeout = () => { interval = window.refreshMSeconds; };
		restorePageRefresh();
		return interval;
	});
	expect(restored).toBe(30000);
	await expect(page.locator('.jq-toast-single')).toHaveCount(4);
	await expect(page.locator('.jq-toast-single')).toContainText(['Warning', 'Info', 'Error', 'Saved']);
});

test('midwinter preserves select2 settings and updates the current page on navigation', async ({ page }) => {
	await openPage(page, '<a class="console" href="graphs.php">Graphs</a>');
	await page.addScriptTag({ content: "let select2Setup = { width: '100%' };" });
	await page.evaluate(() => {
		window.midwinter = { navigationBox: { _escape: value => String(value) } };
	});
	await loadScript(page, 'include/js/lzjs.js');
	await loadScript(page, 'include/themes/midwinter/main.js');
	const result = await page.evaluate(() => {
		$.fn.rebind = $.fn.on;
		window.shouldCaptureClick = () => true;
		window.basename = path => path.split('/').pop();
		window.loadUrl = ({ url }) => { window.destination = url; };
		updateAjaxAnchors();
		$('a.console').trigger('click');
		return [select2Setup.width, select2Setup.displayDefaultLabel, window.pageName, window.destination];
	});
	expect(result).toEqual(['100%', true, 'graphs.php', 'graphs.php']);
});

test('midwinter records a loaded script only after it loads', async ({ page }) => {
	await openMidwinter(page, '');
	await page.route(`${origin}/cacti/include/js/probe.js`, route => route.fulfill({ contentType: 'text/javascript', body: 'window.probeLoaded = true;' }));
	await page.route(`${origin}/cacti/include/js/absent.js`, route => route.fulfill({ status: 404, body: '' }));
	const classes = await page.evaluate(() => {
		window.urlPath = '';
		loadScript('Absent', 'include/js/absent.js');
		loadScript('Probe', 'include/js/probe.js');
		return [mdw.cache.classes.includes('Absent'), mdw.cache.classes.includes('Probe'), window.probeLoaded === true];
	});
	expect(classes).toEqual([false, true, true]);
	expect(await page.evaluate(() => window.urlPath)).toBe('/cacti/');
});

test('midwinter help and user menus are well formed', async ({ page }) => {
	await openMidwinter(page, '');
	const menus = await page.evaluate(() => {
		const content = registry.midwinter.navigationBox.content;
		const help = $('<div>').html(content.help());
		const user = $('<div>').html(content.user());
		const external = help.find('a[href^="https:"]');
		return {
			links: external.length,
			external: new Set(external.map((index, link) => `${link.target}|${link.rel}`).get()).size,
			labels: help.find('ul ul a').map((index, link) => link.textContent).get(),
			glyph: user.find('.menu_glyph')[0].getAttributeNames(),
		};
	});
	expect(menus.links).toBe(11);
	expect(menus.external).toBe(1);
	expect(menus.labels).toEqual(['About Cacti', 'Documentation', 'Cacti Project Page', 'Cacti Home', 'Cacti', 'Documentation', 'Spine', 'RRDProxy',
		'User Community', 'Develop', 'Donate', 'Translate']);
	expect(menus.glyph).toEqual(['class']);
});

// Sortable headers: Cacti tables mark the sorted column with primarySort or
// secondarySort and show Tabler carets; tablesorter tables keep the fa-sort icons.
const sortHeader = '<table><thead><tr class="tableHeader">' +
	'<th id="sorted" class="sortable primarySort"><div class="sortinfo"><div>Name<i class="ti ti-caret-up-filled"></i></div></div></th>' +
	'<th id="secondary" class="sortable secondarySort"><div class="sortinfo"><div>Site<i class="ti ti-caret-down-filled"></i></div></div></th>' +
	'<th id="unsorted" class="sortable tableHeaderColumnSelected"><div class="sortinfo"><div>Host<i class="ti ti-caret-down-filled"></i></div></div></th>' +
	'<th id="tablesorter"><i class="fa fa-sort-down"></i></th>' +
	'</tr></thead></table>';

async function sortHeaderState(page) {
	// The rebind stub matches layout.js: off() then on() for the same events.
	return page.evaluate(() => {
		$('#unsorted').trigger('mouseenter');
		const hovered = $('#unsorted').hasClass('tableHeaderColumnHover');
		$('#unsorted').trigger('mouseleave');
		$('#sorted').trigger('mouseenter');
		return {
			sortedHover: $('#sorted').hasClass('tableHeaderColumnHover'),
			errors: window.errors,
			sorted: $('#sorted').hasClass('tableHeaderColumnSelected'),
			secondary: $('#secondary').hasClass('tableHeaderColumnSelected'),
			unsorted: $('#unsorted').hasClass('tableHeaderColumnSelected'),
			tablesorter: $('#tablesorter').hasClass('tableHeaderColumnSelected'),
			hovered,
			left: $('#unsorted').hasClass('tableHeaderColumnHover'),
		};
	});
}

const sortExpected = { sortedHover: false, errors: [], sorted: true, secondary: true, unsorted: false, tablesorter: true, hovered: true, left: false };

for (const theme of [...Object.keys(classicThemes).filter(theme => theme !== 'dark'), 'sunrise']) {
	test(`${theme} themeReady highlights the sorted column of a Cacti table`, async ({ page }) => {
		await openPage(page, `<div id="cactiContent">${sortHeader}</div>`);
		await loadClassicTheme(page, theme);
		await page.evaluate(() => {
			window.setMenuVisibility = () => {};
			window.setNavigationScroll = () => {};
			window.ajaxAnchors = () => {};
			window.keepWindowSize = () => {};
			window.cactiVersion = '1.3.0';
			$.fn.rebind = function (event, handler) { return this.off(event).on(event, handler); };
			themeReady();
		});
		expect(await sortHeaderState(page)).toEqual(sortExpected);
	});
}

test('midwinter highlights the sorted column of a Cacti table', async ({ page }) => {
	await openMidwinter(page, `<div id="mdw-GridContainer-PopOver" class="hidden"></div><div id="navigation_right"></div><div id="main">${sortHeader}</div>`);
	await page.evaluate(() => {
		$.fn.rebind = function (event, handler) { return this.off(event).on(event, handler); };
		setupDefaultElements();
	});
	expect(await sortHeaderState(page)).toEqual(sortExpected);
});

test('midwinter zoom slider updates the zoom level without inline handlers', async ({ page }) => {
	await openMidwinter(page, '<div id="settings"></div>');
	const result = await page.evaluate(() => {
		window.usePreferredColorTheme = 'Use System Color';
		$('#settings').html(registry.midwinter.navigationBox.content.theme());
		const slider = $('#mdw_themeFontSize');
		const inline = ['onchange', 'oninput'].filter(name => slider[0].hasAttribute(name));
		setupThemeActions();
		const before = document.documentElement.getAttribute('data-zoom-level');
		slider.val('60').trigger('input');
		const shown = $('#mdw_themeFontSizeValue').val();
		// Moving the slider only previews the value; releasing it applies the zoom.
		const applied = document.documentElement.getAttribute('data-zoom-level') === before;
		slider.val('70').trigger('change');
		return { errors: window.errors, inline, shown, applied, zoom: document.documentElement.getAttribute('data-zoom-level') };
	});
	expect(result).toEqual({ errors: [], inline: [], shown: '85.0 %', applied: true, zoom: '70' });
});

test('navigation options from the theme win over a stored navigation session', async ({ page }) => {
	await openPage(page, '<div id="mdw-Main"></div><div id="mdw-SideBarContainer"></div><div id="mdw-Windows"></div>');
	const session = await page.evaluate(() => {
		// A session stored by an earlier visit, before the theme limited the docks.
		const stored = {
			container: 'mdw-SideBarContainer',
			dock: { enabled: true, wrapper: 'mdw-Main', top: true, left: true, right: true, bottom: true },
			overlay: { enabled: true, left: true, right: false },
			window: { enabled: true, wrapper: 'mdw-Windows' },
		};
		const data = { navigationBox: JSON.stringify(stored) };
		window.Storages.localStorage = {
			get: key => data[key], set: (key, value) => { data[key] = value; }, isSet: key => key in data, remove: key => { delete data[key]; },
		};
		return data;
	});
	expect(session.navigationBox).toBeTruthy();
	await loadScript(page, 'include/js/navigationBox.js');
	await page.evaluate(() => {
		// jQuery UI is not loaded; the docks only call it.
		$.fn.resizable = function () { return this; };
	});
	const result = await page.evaluate(() => {
		const nav = new cactiNavigation({ dock: { top: false, bottom: false }, window: { enabled: false } });
		return {
			errors: window.errors,
			dock: nav._readConfigOption('dock'),
			window: nav._readConfigOption('window', 'enabled'),
			overlayRight: nav._readConfigOption('overlay', 'right'),
		};
	});
	expect(result.errors).toEqual([]);
	expect(result.dock).toMatchObject({ top: false, bottom: false, left: true, right: true });
	expect(result.window).toBe(false);
	// Stored state the theme does not set is kept.
	expect(result.overlayRight).toBe(false);
});
