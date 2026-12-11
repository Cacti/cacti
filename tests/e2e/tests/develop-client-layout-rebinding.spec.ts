/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
import { test, expect, Page } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

// Runs layout.js setup code in a real browser with the vendored jQuery 4.
const layout = readFileSync(resolve(__dirname, '../../../include/layout.js'), 'utf8');
const jquery = readFileSync(resolve(__dirname, '../../../include/js/jquery.js'), 'utf8');

function block(start: number): string {
	let depth = 0;
	for (let offset = layout.indexOf('{', start); offset < layout.length; offset++) {
		if (layout[offset] === '{') depth++;
		if (layout[offset] === '}' && --depth === 0) return layout.slice(start, offset + 1);
	}
	throw new Error('Unbalanced block');
}

const fn = (name: string) => block(layout.indexOf(`function ${name}(`));
const plugin = (name: string) => block(layout.indexOf(`$.fn.${name} = function`)) + ';';

async function boot(page: Page, path: string, body: string) {
	await page.context().route('https://cacti.test/**', route => route.fulfill({
		contentType: 'text/html', body: `<!DOCTYPE html><title>Cacti</title>${body}`,
	}));
	await page.goto(`https://cacti.test/cacti/${path}`);
	await page.addScriptTag({content: jquery});
	await page.addScriptTag({content: `
		var keyup_delay = 500, shiftPressed = false;
		function shouldCaptureClick() { return true; }
		function loadUrl(options) { window.loads = (window.loads || []).concat(options.url); }
		function loadTopTab() {}
		function handleUserMenu() {}
		function userMenuNavigationExists() { return false; }
		function responsiveUI() { window.responsive = (window.responsive || 0) + 1; }
		${plugin('rebind')}
		${plugin('delayKeyup')}
		${fn('setupSortable')}
		${fn('setupBreadcrumbs')}
		${fn('setupResponsiveMenuAndTabs')}
		${fn('setGraphTabs')}
		${fn('labelGraphDrilldownIcons')}
	`});
}

test('repeated page setup leaves one handler per control', async ({ page }) => {
	await boot(page, 'host.php', `
		<table><tr><th class="sortable" id="sorter"><div class="sortinfo" sort-page="host.php" sort-column="hostname" sort-direction="ASC"></div>Name</th></tr></table>
		<ul id="breadcrumbs"><li><a href="#">Home</a></li></ul>`);

	await page.evaluate(() => {
		for (let pass = 0; pass < 3; pass++) {
			(window as any).setupSortable();
			(window as any).setupBreadcrumbs();
			(window as any).setupResponsiveMenuAndTabs();
		}
	});

	const counts = await page.evaluate(() => {
		const $ = (window as any).$;
		const events = (el: any, type: string) => (($._data(el, 'events') || {})[type] || []).length;
		return {
			sort: events(document.getElementById('sorter'), 'click'),
			crumb: events(document.querySelector('#breadcrumbs a'), 'click'),
			orientation: events(window, 'orientationchange'),
			fullscreen: events(window, 'fullscreenchange'),
			types: Object.keys($._data(window, 'events') || {}).sort(),
		};
	});
	expect(counts).toEqual({sort: 1, crumb: 1, orientation: 1, fullscreen: 1, types: ['fullscreenchange', 'orientationchange']});

	await page.locator('#sorter').click();
	expect(await page.evaluate(() => (window as any).loads)).toEqual(['host.php?sort_column=hostname&sort_direction=ASC&add=reset']);

	await page.evaluate(() => (window as any).$(window).trigger('orientationchange'));
	expect(await page.evaluate(() => (window as any).responsive)).toBe(1);
});

test('graph view tabs expose aria-selected as an attribute', async ({ page }) => {
	await boot(page, 'graph_view.php?action=list', `
		<a class="lefttab" id="tab-graphs">Graphs</a>
		<a id="preview">Preview</a><a id="listview">List</a><a id="treeview">Tree</a>`);

	await page.evaluate(() => (window as any).setGraphTabs());
	await expect(page.locator('#listview')).toHaveAttribute('aria-selected', 'true');
	await expect(page.locator('#preview')).toHaveAttribute('aria-selected', 'false');
	await expect(page.locator('#treeview')).toHaveAttribute('aria-selected', 'false');
});

test('drill-down labels work with jQuery 4, which has no jQuery.trim', async ({ page }) => {
	await boot(page, 'graph_view.php', `
		<div class="graphDrillDownToggle"><div class="iconWrapper">
			<a class="iconLink" href="#"><i class="ti ti-star"></i>  Plugin Action  </a>
		</div></div>`);

	expect(await page.evaluate(() => typeof (window as any).$.trim)).toBe('undefined');
	await page.evaluate(() => (window as any).labelGraphDrilldownIcons((window as any).$('.graphDrillDownToggle')));
	await expect(page.locator('.iconLabel')).toHaveText('Plugin Action');
});
