/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
import { test, expect } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { installThemeCss, collectThemeCoverage } from '../theme-css';

collectThemeCoverage();

const root = resolve(__dirname, '../../..');
for (const [theme, selector, property, expected] of [
	['deepness', '.graphItemGr1Cust', 'backgroundColor', 'rgb(22, 28, 37)'],
	['dark', '.cactiAuthPanel', 'padding', '4px 0px'],
	['paw', 'td .checkbox', 'marginRight', '10px'],
	['paw', 'th .checkbox', 'marginRight', '10px'],
]) {
	test(`${theme} duplicate cleanup preserves ${selector} ${property}`, async ({ page }) => {
		await page.setContent('<!DOCTYPE html><div class="graphItemGr1Cust"></div><div class="cactiAuthPanel"></div>' +
			'<table><thead><tr><th><input class="checkbox" type="checkbox"></th></tr></thead>' +
			'<tbody><tr><td><input class="checkbox" type="checkbox"></td></tr></tbody></table>');
		await installThemeCss(page, `include/themes/${theme}/main.css`);
		expect(await page.locator(selector).evaluate((element, property) => (getComputedStyle(element) as any)[property], property)).toBe(expected);
	});
}

test('modern checked radio slider retains its effective display', async ({ page }) => {
	await page.setContent('<input type="radio" checked><span class="radioSlider"></span>');
	await installThemeCss(page, 'include/themes/modern/main.css');
	expect(await page.locator('.radioSlider').evaluate(element => getComputedStyle(element, ':before').display)).toBe('block');
});

test('midwinter labels retain their cursor and whitespace behavior', async ({ page }) => {
	await page.setContent('<label>Device label</label>');
	await installThemeCss(page, 'include/themes/midwinter/css/media/core.css');
	const styles = await page.locator('label').evaluate(element => {
		const style = getComputedStyle(element);
		return { cursor: style.cursor, whiteSpace: style.whiteSpace };
	});
	expect(styles).toEqual({ cursor: 'pointer', whiteSpace: 'nowrap' });
});

test('installer code blocks keep a quoted Courier New and a monospace fallback', async ({ page }) => {
	await page.setContent('<div class="cactiInstallSectionCode">SELECT 1</div><div class="cactiInstallSqlResults">ok</div>');
	await installThemeCss(page, 'install/install.css');
	const fonts = await page.locator('div').evaluateAll(elements => elements.map(element => getComputedStyle(element).fontFamily));
	expect(fonts).toEqual(['consolas, "Courier New", monospace', 'consolas, "Courier New", monospace']);
});

test('REST API pages lay out their keys, badges, help and cards', async ({ page }) => {
	await page.setContent(`<!DOCTYPE html>
		<div class="restApiNewKey"><p>New key</p><div class="restApiTokenRow"><input class="restApiToken" value="cacti_example"></div></div>
		<pre class="restApiExample">curl</pre><span class="restApiMono restApiMuted">mono</span>
		<table class="restApiForm"><tbody><tr><td><div class="restApiScopes"><label>devices</label></div></td></tr></tbody></table>
		<span class="restApiBadge restApiBadge-active">Active</span><span class="restApiBadge restApiBadge-expiring">Expiring</span>
		<span class="restApiBadge restApiBadge-grace">Grace</span><span class="restApiBadge restApiBadge-expired">Expired</span>
		<span class="restApiBadge restApiBadge-revoked">Revoked</span>
		<button class="restApiDanger">Revoke</button>
		<table class="cactiTable"><thead><tr><th class="right">Requests</th></tr></thead><tbody><tr><td class="restApiHot">9</td><td class="restApiFields">id</td></tr></tbody></table>
		<span class="restApiHint">hint</span>
		<div class="restApiHelpBox restApiFolded"><div class="cactiTableTitleRow">About</div><table class="cactiTable"><tbody><tr><td><ul class="restApiHelp"><li>Help</li></ul></td></tr></tbody></table></div>
		<ul class="restApiHelp"><li>Help</li></ul>
		<div class="restApiCardsToolbar"></div>
		<div class="restApiCards" style="display: grid; grid-template-columns: repeat(8, 1fr)">
			<div class="ccW2"><div class="ccCardBody"><div class="ccBar"></div><span class="ccBarLabel">Label</span><form class="restApiInline"></form></div></div>
			<div class="ccW4"><div class="ccTileLabel">Requests</div><a class="restApiDashTileLink" href="#">12</a></div>
		</div>
		<div id="rest_api_cards_dialog"><div class="ccTileLabel">Errors</div></div>
		<table class="restApiKv"><tbody><tr><th>Name</th><td>Value</td></tr></tbody></table>`);
	await page.setViewportSize({ width: 1000, height: 800 });
	await installThemeCss(page, 'include/css/rest_api.css');

	const css = (selector: string, property: string) => page.locator(selector).first()
		.evaluate((element, property) => getComputedStyle(element).getPropertyValue(property), property);

	expect(await css('.restApiExample', 'font-family')).toContain('monospace');
	expect(await css('.restApiExample', 'white-space')).toBe('pre-wrap');
	expect(await css('.restApiMuted', 'opacity')).toBe('0.7');
	expect(await css('.restApiNewKey p', 'margin-top')).toBe('4px');
	expect(await css('.restApiTokenRow', 'display')).toBe('flex');
	expect(await css('.restApiForm td', 'padding-left')).toBe('6px');
	expect(await css('.restApiScopes', 'display')).toBe('grid');
	expect(await css('.restApiScopes label', 'white-space')).toBe('nowrap');
	expect(await css('.restApiDanger', 'border-top-color')).toBe('rgba(218, 54, 51, 0.7)');
	expect(await css('th.right', 'text-align')).toBe('right');
	expect(await css('.restApiHot', 'color')).toBe('rgb(215, 58, 73)');
	expect(await css('.restApiFields', 'opacity')).toBe('0.8');
	expect(await css('.restApiHint', 'cursor')).toBe('help');
	expect(await css('.restApiHelp li', 'margin-top')).toBe('3px');
	expect(await css('.restApiKv', 'border-collapse')).toBe('collapse');
	expect(await css('.restApiKv th', 'font-weight')).toBe('400');

	// each state of a key has its own colour, except that expiring and grace share one
	const badges = await page.locator('.restApiBadge').evaluateAll(all => all.map(badge => getComputedStyle(badge).backgroundColor));
	expect(badges[1]).toBe(badges[2]);
	expect(new Set(badges).size).toBe(4);

	// a folded help box keeps only its title bar
	expect(await css('.restApiHelpBox .cactiTableTitleRow', 'cursor')).toBe('pointer');
	await expect(page.locator('.restApiHelpBox .cactiTable')).toBeHidden();

	expect(await css('.restApiCards', '--cc-cols')).toBe('8');
	expect(await css('#rest_api_cards_dialog .ccTileLabel', 'text-align')).toBe('center');
	expect(await css('.ccBarLabel', 'display')).toBe('block');
	expect(await css('.restApiCards .restApiInline', 'margin-top')).toBe('6px');

	const link = page.locator('.restApiDashTileLink');
	expect(await css('.restApiDashTileLink', 'text-decoration-line')).toBe('none');
	await link.hover();
	expect(await css('.restApiDashTileLink', 'outline-width')).toBe('2px');

	// cards take more columns on a narrow page
	expect(await css('.ccW2', 'grid-column-start')).toBe('span 4');
	expect(await css('.ccW4', 'grid-column-start')).toBe('span 8');
	await page.setViewportSize({ width: 1400, height: 800 });
	expect(await css('.ccW2', 'grid-column-start')).toBe('auto');
});
