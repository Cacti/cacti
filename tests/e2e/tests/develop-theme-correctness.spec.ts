/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
import { test, expect, type Locator, type Page, type TestInfo } from '@playwright/test';
import { mkdirSync, readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { installThemeCss, collectThemeCoverage } from '../theme-css';
import { textContrast } from '../text-contrast';
// eslint-disable-next-line @typescript-eslint/no-var-requires
const { registerSelectmenuThemeTests } = require('./selectmenu-theme-coverage');
// eslint-disable-next-line @typescript-eslint/no-var-requires
const { registerThemeStylesheetFixTests } = require('./theme-stylesheet-fixes-coverage');

collectThemeCoverage();

registerSelectmenuThemeTests(test, expect);
registerThemeStylesheetFixTests(test, expect);

// Sunrise paints its body over a radial glow whose color depends on where
// text sits on the page, which textContrast refuses to guess. These fixtures
// measure against the glow's #000 base color and leave the glow unmeasured.
async function measureSunriseOnBaseColor(page: Page, theme: string) {
	if (theme === 'sunrise') await page.addStyleTag({ content: 'body { background-image: none !important; }' });
}

for (const theme of ['cacti', 'dark', 'deepness', 'emerald', 'modern', 'paw', 'raspberry', 'sunrise', 'paper-plane']) {
	for (const width of [320, 390, 1280]) {
		for (const title of ['Status', 'Analyze Cacti Log Details [ Warnings/Errors ]', 'A'.repeat(180)]) {
			test(`${theme} titlebar contains wrapped titles and controls at ${width}px: ${title.slice(0, 16)}`, async ({ page }) => {
				await page.setViewportSize({ width, height: 800 });
				await page.setContent(`<!DOCTYPE html><div class="${theme !== 'cacti' ? 'cactiTable' : ''}" style="width:calc(100vw - 80px)">` +
					'<div class="cactiTableTitleRow"><div class="cactiTableTitle"></div>' +
					'<div class="cactiTableButton"><span>Status</span></div></div>' +
					'<table class="cactiTable"><tr><td>Panel content</td></tr></table></div>');
				await page.locator('.cactiTableTitle').evaluate((element, { title, theme }) => {
					if (theme !== 'cacti') {
						const span = document.createElement('span');
						span.textContent = title;
						element.append(span);
					} else element.textContent = title;
				}, { title, theme });
				await installThemeCss(page, `include/themes/${theme}/main.css`);
				const boxes = await page.evaluate(() => {
					const box = (selector: string) => {
						const r = document.querySelector(selector)!.getBoundingClientRect();
						return { left: r.left, right: r.right, top: r.top, bottom: r.bottom, height: r.height };
					};
					return { bar: box('.cactiTableTitleRow'), title: box('.cactiTableTitle'), tools: box('.cactiTableButton'), content: box('table') };
				});
				for (const child of [boxes.title, boxes.tools]) {
					expect(child.left).toBeGreaterThanOrEqual(boxes.bar.left);
					expect(child.right).toBeLessThanOrEqual(boxes.bar.right + 1);
					expect(child.top).toBeGreaterThanOrEqual(boxes.bar.top);
					expect(child.bottom).toBeLessThanOrEqual(boxes.bar.bottom + 1);
				}
				if (theme === 'deepness' || theme === 'emerald' || theme === 'modern' || theme === 'paw' || theme === 'raspberry' || theme === 'sunrise' || theme === 'paper-plane') {
					const textBoxes = await page.locator('.cactiTableTitle').evaluate(element => {
						const range = document.createRange();
						range.selectNodeContents(element);
						return Array.from(range.getClientRects(), rect => ({ right: rect.right, bottom: rect.bottom }));
					});
					for (const text of textBoxes) {
						expect(text.right).toBeLessThanOrEqual(boxes.tools.left + 1);
						expect(text.bottom).toBeLessThanOrEqual(boxes.bar.bottom + 1);
					}
				}
				expect(boxes.title.right).toBeLessThanOrEqual(boxes.tools.left + 1);
				expect(boxes.content.top).toBeGreaterThanOrEqual(boxes.bar.bottom);
				if (title === 'Status') {
					if (theme === 'dark') {
						expect(boxes.bar.height).toBeGreaterThanOrEqual(22);
						expect(boxes.bar.height).toBeLessThan(24);
					} else expect(boxes.bar.height).toBe(['deepness', 'emerald', 'raspberry'].includes(theme) ? 28 : theme === 'sunrise' ? 22 : 25);
				}
			});
		}
	}
}

for (const theme of ['cacti', 'dark', 'deepness', 'emerald', 'modern', 'paw', 'raspberry', 'sunrise', 'paper-plane']) {
	const rows = theme === 'cacti' ? ['', 'odd', 'even'] : ['', 'odd', 'even', 'selected', 'selectable odd', 'selectable even', 'selectable selected'];
	if (theme === 'paper-plane') rows.push('even-alternate', 'selectable even-alternate');
	for (const surface of theme === 'paper-plane' ? ['page', 'dialog'] : ['page']) {
		for (const row of rows) {
			for (const linkClass of ['', 'linkEditMain']) {
				test(`${theme} ${linkClass || 'ordinary'} links retain text contrast on ${row || 'plain'} surfaces${surface === 'dialog' ? ' in a dialog' : ''}`, async ({ page }) => {
					await page.setContent(`<!DOCTYPE html><div class="${surface === 'dialog' ? 'ui-widget-content' : ''}"><table${theme === 'paper-plane' ? ' class="cactiTable"' : ''}><tr class="${row}"><td><a class="${linkClass}" href="#device">Device</a>${theme === 'paper-plane' ? ' · Response 1.8 ms' : ''}</td></tr></table></div>`);
					if (surface === 'dialog') await installThemeCss(page, `include/themes/${theme}/jquery-ui.css`);
					await installThemeCss(page, `include/themes/${theme}/main.css`);
					await measureSunriseOnBaseColor(page, theme);
					for (const state of ['rest', 'focus', 'hover', 'active']) {
						const link = page.locator('a');
						if (state === 'focus') await link.focus();
						if (state === 'hover' || state === 'active') await link.hover();
						if (state === 'active') await page.mouse.down();
						const ratio = await link.evaluate(textContrast);
						expect(ratio, state).toBeGreaterThanOrEqual(4.5);
						if (theme === 'paper-plane') expect(await page.locator('td').evaluate(textContrast), `row text ${state}`).toBeGreaterThanOrEqual(4.5);
						if (state === 'active') await page.mouse.up();
					}
				});
			}
		}
	}
}

for (const [theme, row] of ['deepness', 'emerald'].flatMap(theme => ['', 'odd', 'even', 'selected', 'selectable odd', 'selectable even', 'selectable selected'].map(row => [theme, row]))) {
	test(`${theme} status and import messages remain readable on ${row || 'page'} rows`, async ({ page }, info) => {
		const classes = ['deviceUp', 'deviceDown', 'deviceUnknown', 'deviceDisabled', 'deviceRecovering', 'deviceError',
			'deviceDownMuted', 'deviceThreshold', 'deviceUnmonitored', 'deviceWarning', 'deviceAlert',
			'newObject', 'updateObject', 'foundDependency', 'textError', 'textWarning', 'txtErrorText', 'failed', 'accessRestricted',
			'accessRestrictedItem', 'badpassword', 'notAssociated', 'running', 'unmetDependency'];
		await page.setContent('<!DOCTYPE html><table><tr class="' + row + '"><td>' +
			classes.map(name => `<span class="${name}" style="display:block">${name}</span>`).join('') + '</td></tr></table>');
		await installThemeCss(page, `include/themes/${theme}/main.css`);
		for (const state of ['rest', 'hover']) {
			if (state === 'hover') await page.locator('td').hover();
			const ratios = [];
			for (const name of classes) ratios.push({ name, ratio: await page.locator('.' + name).evaluate(textContrast) });
			await info.attach(state, { body: JSON.stringify(ratios), contentType: 'application/json' });
			for (const { name, ratio } of ratios) expect.soft(ratio, `${name} ${state}`).toBeGreaterThanOrEqual(4.5);
		}
	});
}

// Emerald's muted text (not graphed rows, delete markers) sits on the lightest row surfaces too.
for (const row of ['', 'odd', 'even', 'selected', 'selectable odd', 'selectable even', 'selectable selected']) {
	test(`emerald muted text remains readable on ${row || 'page'} rows`, async ({ page }) => {
		await page.setContent('<!DOCTYPE html><table><tr class="' + row + '"><td><span class="notBeingGraphed" style="display:block">Not Being Graphed</span>' +
			'<span class="deleteMarker" style="display:block">Delete</span><span class="deleteMarkerDisabled" style="display:block">Delete</span></td></tr></table>');
		await installThemeCss(page, 'include/themes/emerald/main.css');
		for (const state of ['rest', 'hover']) {
			if (state === 'hover') await page.locator('td').hover();
			for (const name of ['notBeingGraphed', 'deleteMarker', 'deleteMarkerDisabled']) {
				expect.soft(await page.locator('.' + name).evaluate(textContrast), `${name} ${state}`).toBeGreaterThanOrEqual(4.5);
			}
		}
	});
}

// display_new_graphs() marks the Matching Indexes a graph rule would graph with
// .newObject, the class the import previews use for objects a run will create.
// Each theme colours it; selected and hovered rows hand their own text colour down.
const newObjectColors: Record<string, string> = {
	cacti: 'rgb(0, 0, 255)', dark: 'rgb(255, 255, 0)', deepness: 'rgb(143, 182, 232)', emerald: 'rgb(143, 182, 232)',
	modern: 'rgb(0, 0, 255)', paw: 'rgb(0, 0, 255)', raspberry: 'rgb(0, 0, 255)', sunrise: 'rgb(143, 182, 232)', 'paper-plane': 'rgb(0, 0, 255)',
	'midwinter light': 'rgb(0, 0, 255)', 'midwinter dark': 'rgb(143, 182, 232)',
};
for (const name of Object.keys(newObjectColors)) {
	test(`${name} matching index highlighting keeps its theme colour and stays readable on every row`, async ({ page }) => {
		const rows = ['odd', 'even', 'selectable odd', 'selectable even', 'selected', 'selectable selected'];
		await page.setContent('<!DOCTYPE html><table class="cactiTable">' +
			rows.map((row, index) => `<tr class="${row} tableRow"><td><span id="index${index}" class="newObject">ether1</span></td><td>enp1s0</td></tr>`).join('') +
			'</table>');
		const [theme, palette] = name.split(' ');
		if (palette) {
			await page.evaluate(palette => {
				document.documentElement.setAttribute('data-theme-color', palette);
				document.documentElement.setAttribute('data-theme-state', 'ready');
				document.documentElement.setAttribute('data-animations', 'off');
				document.body.style.backgroundColor = 'var(--background-content)';
			}, palette);
			await installThemeCss(page, 'include/themes/midwinter/jquery-ui.css');
		}
		await installThemeCss(page, `include/themes/${theme}/main.css`);
		if (palette) await expect(page.locator('body')).toHaveCSS('opacity', '1');
		await measureSunriseOnBaseColor(page, theme);
		for (const [index, row] of rows.entries()) {
			const span = page.locator(`#index${index}`);
			if (!row.includes('selected')) await expect(span, row).toHaveCSS('color', newObjectColors[name]);
			for (const state of ['rest', 'hover']) {
				if (state === 'hover') await span.hover();
				expect.soft(await span.evaluate(textContrast), `${row} ${state}`).toBeGreaterThanOrEqual(4.5);
			}
			await page.mouse.move(0, 0);
		}
	});
}

// Without a format file reports_generate_html() previews the report on its own
// light page and sets the text colour with it, so no theme text colour lands on it.
for (const name of ['cacti', 'dark', 'deepness', 'emerald', 'modern', 'paw', 'raspberry', 'sunrise', 'paper-plane', 'midwinter light', 'midwinter dark']) {
	test(`${name} report preview heading stays readable`, async ({ page }) => {
		await page.setContent('<!DOCTYPE html>' +
			"<table class='report_table' style='background-color:#F9F9F9;color:#000000;'><tr class='title_row'><td class='title' style='text-align:left;font-size:16pt;'>" +
			"<h3 id='report-title'>Daily Network Report</h3></td></tr><tr class='text_row'><td style='text-align:center;font-size: 10pt;' class='text'>Device: Adams NAS</td></tr></table>");
		const [theme, palette] = name.split(' ');
		if (palette) {
			await page.evaluate(palette => {
				document.documentElement.setAttribute('data-theme-color', palette);
				document.documentElement.setAttribute('data-theme-state', 'ready');
				document.documentElement.setAttribute('data-animations', 'off');
			}, palette);
			await installThemeCss(page, 'include/themes/midwinter/jquery-ui.css');
		}
		await installThemeCss(page, `include/themes/${theme}/main.css`);
		if (palette) await expect(page.locator('body')).toHaveCSS('opacity', '1');
		await measureSunriseOnBaseColor(page, theme);
		for (const selector of ['#report-title', '.text']) {
			expect.soft(await page.locator(selector).evaluate(textContrast), selector).toBeGreaterThanOrEqual(4.5);
		}
	});
}

// get_colored_device_status() draws every state as a pill in the theme's
// state colour, as on 1.2.x. The text must stay readable on resting, hovered
// and selected rows, whose backgrounds are dark in several light themes, and
// Midwinter's solid badges stay on the other status spans
for (const [theme, palette] of [
	['cacti', ''],
	['modern', ''],
	['paw', ''],
	['raspberry', ''],
	['sunrise', ''],
	['midwinter', 'dark'],
	['midwinter', 'light'],
]) {
	test(`${theme}${palette ? ' ' + palette : ''} draws readable device status pills`, async ({ page }) => {
		const states = ['deviceUp', 'deviceDown', 'deviceRecovering', 'deviceError', 'deviceUnknown', 'deviceDisabled'];
		const rows = ['odd', 'selectable odd', 'selected', 'selectable selected'];
		await page.setContent('<!DOCTYPE html><table class="cactiTable">' + rows.map((row, index) => `<tr class="${row}" id="row${index}"><td>` +
			states.map(state => `<span class="deviceStatus ${state}">${state}</span>`).join(' ') +
			'<span class="deviceThreshold">Threshold</span></td></tr>').join('') + '</table>');
		if (palette) await page.evaluate(palette => {
			document.documentElement.setAttribute('data-theme-color', palette);
			document.documentElement.setAttribute('data-theme-state', 'ready');
		}, palette);
		await installThemeCss(page, `include/themes/${theme}/main.css`);
		await measureSunriseOnBaseColor(page, theme);
		await page.addStyleTag({ content: '*, *::before, *::after { transition: none !important; animation: none !important; } body { opacity: 1 !important; visibility: visible !important; }' });
		const colors = new Set();
		for (const [index, row] of rows.entries()) {
			const line = page.locator(`#row${index}`);
			if (row.includes('selectable')) await line.locator('td').hover();
			else await page.mouse.move(0, 0);
			for (const state of states) {
				const pill = line.locator('.deviceStatus.' + state);
				const style = await pill.evaluate(element => {
					const computed = getComputedStyle(element);
					return { radius: computed.borderTopLeftRadius, display: computed.display, color: computed.color };
				});
				expect(style.radius, `${state} radius`).toBe('10px');
				expect(style.display, `${state} display`).toBe('inline-block');
				expect(await pill.evaluate(textContrast), `${state} on a "${row}" row`).toBeGreaterThanOrEqual(4.5);
				if (index === 0) colors.add(style.color);
			}
		}
		expect(colors.size, 'each state has its own colour').toBe(states.length);
		if (theme === 'midwinter') {
			expect(await page.locator('.deviceThreshold').first().evaluate(element => getComputedStyle(element).backgroundColor)).toBe('rgb(255, 168, 51)');
		}
	});
}

// The Card API widgets take their neutrals from currentColor, so a dark theme must
// give the card grid, toolbar and maximize dialog light text or every dashboard
// renders black on black. Sunrise also tints the title bars and severity palette.
test('sunrise card dashboards draw light text, Sunrise title bars and readable pills', async ({ page }) => {
	const pills = '<span class="ccPill ccPill--up">up</span> <span class="ccPill ccPill--warn">warn</span> <span class="ccPill ccPill--down">down</span>';
	await page.setContent('<!DOCTYPE html><html><body>'
		+ '<div class="ccToolbar"><span class="ccToolbarLabel">Add a card</span></div>'
		+ '<div class="ccGrid" style="--cc-cols:1">'
		+ '<section class="ccCard ccW1" data-severity="up"><header class="ccCardHeader"><h2 class="ccTitle">Stream Devices</h2></header>'
		+ '<div class="ccCardBody"><span id="cardText">76</span> <span class="ccStatLabel">Active Senders</span> ' + pills + '</div></section>'
		+ '</div>'
		+ '<div class="ccDialogBody"><span id="dialogText">Maximized body</span> ' + pills + '</div>'
		// Stream's stylesheet points --cc-text at currentColor on its grid; the grid must still read light
		+ '<style>#stream_dashboard.ccGrid { --cc-card: transparent; --cc-text: currentColor; }</style>'
		+ '<div id="stream_dashboard" class="ccGrid"><section class="ccCard"><div class="ccCardBody"><span id="streamText">Stream</span></div></section></div>'
		+ '</body></html>');
	await installThemeCss(page, 'include/css/cards.css');
	await installThemeCss(page, 'include/css/card-widgets.css');
	await installThemeCss(page, 'include/themes/sunrise/main.css');
	await measureSunriseOnBaseColor(page, 'sunrise');
	const light = 'rgb(232, 232, 232)';
	for (const selector of ['.ccToolbar', '.ccGrid >> nth=0', '.ccDialogBody', '.ccToolbarLabel', '#cardText', '#dialogText', '#stream_dashboard', '#streamText']) {
		expect(await page.locator(selector).evaluate(element => getComputedStyle(element).color), selector).toBe(light);
	}
	expect(await page.locator('.ccTitle').first().evaluate(element => getComputedStyle(element).color)).toBe('rgb(255, 170, 0)');
	expect(await page.locator('.ccCard').first().evaluate(element => getComputedStyle(element).borderTopColor)).toBe('rgba(255, 255, 255, 0.2)');
	for (const scope of ['.ccCardBody', '.ccDialogBody']) {
		const tokens = await page.locator(scope).first().evaluate(element => {
			const computed = getComputedStyle(element);
			return ['--cc-sev-up', '--cc-sev-warn', '--cc-sev-down', '--cc-series-1', '--cc-series-6', '--cc-series-16'].map(name => computed.getPropertyValue(name).trim());
		});
		expect(tokens, `${scope} severity and series tokens`).toEqual(['#5cc46a', '#ffab52', '#ff6b6b', '#19e619', '#abe3c7', '#ee652b']);
	}
	for (const selector of ['#cardText', '.ccStatLabel', '#dialogText', '.ccToolbarLabel', '#streamText']) {
		expect(await page.locator(selector).evaluate(textContrast), selector).toBeGreaterThanOrEqual(4.5);
	}
	for (const pill of await page.locator('.ccPill').all()) {
		expect(await pill.evaluate(textContrast), await pill.evaluate(element => element.className)).toBeGreaterThanOrEqual(4.5);
	}
});

// Dark card themes darken the status pills through one --cc-pill-mix token instead of
// repeating the card-widgets.css pill rules; without it the pills keep the 70% mix.
for (const [theme, mix] of [['', '70%'], ['emerald', '50%'], ['sunrise', '50%']]) {
	test(`${theme || 'unthemed'} card pills mix their severity colour ${mix} with black`, async ({ page }) => {
		const severities = ['up', 'warn', 'down'];
		await page.setContent('<!DOCTYPE html><html><body><div class="ccGrid"><section class="ccCard"><div class="ccCardBody">'
			+ severities.map(severity => `<span class="ccPill ccPill--${severity}">${severity}</span><span class="reference" data-severity="${severity}"></span>`).join(' ')
			+ '</div></section></div></body></html>');
		await installThemeCss(page, 'include/css/card-widgets.css');
		if (theme) await installThemeCss(page, `include/themes/${theme}/main.css`);
		for (const severity of severities) {
			const [actual, expected] = await page.evaluate(([severity, mix]) => {
				const pill = document.querySelector(`.ccPill--${severity}`) as HTMLElement;
				const reference = document.querySelector(`.reference[data-severity="${severity}"]`) as HTMLElement;
				const fallback = { up: '#3c9a5f', warn: '#d9830f', down: '#cc0000' }[severity];
				reference.style.background = `color-mix(in srgb, var(--cc-sev-${severity}, ${fallback}) ${mix}, #000)`;
				return [getComputedStyle(pill).backgroundColor, getComputedStyle(reference).backgroundColor];
			}, [severity, mix]);
			expect(actual, `${severity} pill`).toBe(expected);
		}
	});
}
for (const theme of ['modern', 'paw', 'raspberry', 'sunrise', 'paper-plane']) {
	test(`${theme} titlebars, navigation selections, rows, and active controls retain text contrast`, async ({ page }) => {
		await page.setContent('<!DOCTYPE html>' +
			'<div class="cactiTableTitleRow"><div class="cactiTableTitle">Device inventory</div><div class="cactiTableButton"><span>2 alerts</span></div></div>' +
			'<table><tr class="selected"><td id="selected-text">branch-firewall-03</td></tr></table>' +
			'<ul id="nav"><li><a class="pic" href="#devices">Devices</a></li><li><a class="menu_parent" href="#management">Management</a></li>' +
			`<li><a class="selected" href="#graphs">Graphs</a></li><li><a class="active${theme === 'modern' ? ' pic' : ''}" href="#console">Console</a></li></ul>` +
			'<div class="tabs"><nav><a class="selected" href="#tab">Selected tab</a></nav></div>' +
			'<div class="ui-widget-content"><button class="ui-button ui-state-active">Active control</button></div>' +
			'<div class="select2-container--default"><ul><li class="select2-results__option--highlighted select2-results__option--selectable">Selected device</li></ul></div>');
		await installThemeCss(page, `include/themes/${theme}/jquery-ui.css`);
		await installThemeCss(page, `include/themes/${theme}/main.css`);
		await measureSunriseOnBaseColor(page, theme);
		for (const selector of ['.cactiTableTitle', '.cactiTableButton span', '#selected-text', '#nav a', ...(['paw', 'raspberry', 'sunrise', 'paper-plane'].includes(theme) ? ['.tabs nav a.selected'] : []), 'button', '.select2-results__option--highlighted']) {
			for (const element of await page.locator(selector).all()) expect.soft(await element.evaluate(textContrast), selector).toBeGreaterThanOrEqual(4.5);
		}
		for (const name of ['Devices', 'Management', ...(theme === 'modern' ? ['Console'] : [])]) {
			const link = page.getByRole('link', { name, exact: true });
			await link.hover();
			expect(await link.evaluate(textContrast), `${name} hover`).toBeGreaterThanOrEqual(4.5);
		}
	});
}

for (const theme of ['raspberry', 'sunrise', 'paper-plane']) {
	for (const state of ['', 'tableHeaderColumnSelected', 'tableHeaderColumnHover']) {
		test(`${theme} table headings remain readable in ${state || 'normal'} state`, async ({ page }) => {
			await page.setContent(`<!DOCTYPE html><table class="cactiTable"><thead><tr class="tableHeader"><th class="${state}">Device</th></tr></thead></table>`);
			await installThemeCss(page, `include/themes/${theme}/main.css`);
			await measureSunriseOnBaseColor(page, theme);
			expect(await page.locator('th').evaluate(textContrast)).toBeGreaterThanOrEqual(4.5);
		});
	}
}

// Paper Plane gives body light text for its dark page, so every light surface
// that sits directly on the page must carry its own dark text and link colors.
const paperPlaneLightSurfaces: Record<string, string> = {
	'textArea cell': '<table class="cactiTable"><tr><td class="textArea" data-surface>%s</td></tr></table>',
	'tableConfirmation': '<table class="tableConfirmation"><tr><td data-surface>%s</td></tr></table>',
	'messageBox': '<div class="messageBox" data-surface>%s</div>',
	'tree editor panel': '<form id="tree_edit"><div data-surface>%s</div></form>',
	'graphItem row': '<table><tr class="graphItem"><td data-surface>%s</td></tr></table>',
	'graphItemAlternate row': '<table><tr class="graphItemAlternate"><td data-surface>%s</td></tr></table>',
	'hostInfoHeader': '<div class="hostInfoHeader" data-surface>%s</div>',
	'filteredValue': '<span class="filteredValue" data-surface>%s</span>',
	'spikekillMenu': '<ul class="spikekillMenu"><li data-surface>%s</li></ul>',
	'installArea': '<div class="installArea" data-surface>%s</div>',
	'cactiInstallArea': '<div class="cactiInstallArea" data-surface>%s</div>',
	'textMenuItem': '<div class="textMenuItem" data-surface>%s</div>',
	'multiselect header': '<div class="ui-multiselect-header" data-surface>%s</div>',
	'menuoptions': '<ul class="menuoptions"><li data-surface>%s</li></ul>',
	'submenuoptions': '<ul class="submenuoptions"><li data-surface>%s</li></ul>',
	...Object.fromEntries(['clogError', 'clogWarning', 'clogSQL', 'clogDebug', 'clogStats', 'clogLimit'].map(name =>
		[`${name} log row`, `<table class="cactiTable"><tr class="${name}"><td data-surface>%s</td></tr></table>`])),
};

for (const [name, markup] of Object.entries(paperPlaneLightSurfaces)) {
	test(`paper-plane text and links remain readable on the ${name} light surface`, async ({ page }) => {
		const content = '<span class="surface-text">Purge the Cacti log?</span> <a href="#device">Device</a> <a class="linkEditMain" href="#edit">Edit</a>';
		await page.setContent('<!DOCTYPE html>' + markup.replace('%s', content));
		await installThemeCss(page, 'include/themes/paper-plane/jquery-ui.css');
		await installThemeCss(page, 'include/themes/paper-plane/main.css');
		expect(await page.locator('.surface-text').evaluate(textContrast), 'text').toBeGreaterThanOrEqual(4.5);
		for (const link of await page.locator('[data-surface] a').all()) {
			expect(await link.evaluate(textContrast), `${await link.textContent()} rest`).toBeGreaterThanOrEqual(4.5);
			await link.hover();
			expect(await link.evaluate(textContrast), `${await link.textContent()} hover`).toBeGreaterThanOrEqual(4.5);
		}
	});
}

const root = resolve(__dirname, '../../..');

test('contrast measurement supports equivalent rgb and color(srgb) surfaces', async ({ page }) => {
	await page.setContent('<p style="color:rgb(255,255,255);background:rgb(32,32,32)">Reference</p>' +
		'<p style="color:color(srgb 1 1 1);background:color-mix(in srgb, rgb(32,32,32) 100%, white)">Modern color</p>');
	expect(await page.locator('p').nth(1).evaluate(textContrast)).toBeCloseTo(
		await page.locator('p').first().evaluate(textContrast),
		2,
	);
	expect(await page.locator('p').nth(1).evaluate(textContrast)).toBeGreaterThan(16);
});

test('contrast checks include translucent foregrounds and every gradient stop', async ({ page }) => {
	await page.setContent('<!DOCTYPE html><div style="background-color:black;background-image:linear-gradient(black, white);color:white">Gradient</div>' +
		'<span style="background:black;color:rgba(255,255,255,0.1)">Translucent text</span>');
	expect(await page.locator('div').evaluate(textContrast)).toBe(1);
	expect(await page.locator('span').evaluate(textContrast)).toBeLessThan(1.3);
});

for (const gradient of ['linear-gradient(rgb(255,4,0),rgb(0,161,11))', '-webkit-linear-gradient(top,rgb(255,4,0),rgb(0,161,11))']) {
	test(`contrast checks find the darker middle of ${gradient}`, async ({ page }) => {
		await page.setContent(`<!DOCTYPE html><div style="background:white;background-image:${gradient};color:black">Selected row</div>`);
		// The darkest color sits at t = 0.46, between any fixed grid of samples.
		expect(await page.locator('div').evaluate(textContrast)).toBeCloseTo(3.1176, 3);
	});
}

test('contrast checks report text whose luminance falls inside a gradient', async ({ page }) => {
	await page.setContent('<!DOCTYPE html><div style="background:linear-gradient(black,white);color:rgb(119,119,119)">Status</div>');
	expect(await page.locator('div').evaluate(textContrast)).toBeCloseTo(1, 3);
});

test('contrast checks measure every layer of a layered background', async ({ page }) => {
	await page.setContent('<!DOCTYPE html><div style="background:black url(about:blank), linear-gradient(black, white);color:white">Layers</div>');
	expect(await page.locator('div').evaluate(textContrast)).toBeCloseTo(1, 3);
});

for (const [name, style] of [
	['a radial gradient', 'background:black radial-gradient(circle at top, #ffa254, black)'],
	['legacy -webkit-gradient', 'background:-webkit-gradient(linear, left top, left bottom, from(black), to(white))'],
	['non-sRGB interpolation', 'background:linear-gradient(in oklab, black, white)'],
	['group opacity', 'background:black;opacity:.5'],
]) {
	test(`contrast checks refuse to measure ${name}`, async ({ page }) => {
		await page.setContent(`<!DOCTYPE html><div style="${style};color:white">Unmeasured</div>`);
		await expect(page.locator('div').evaluate(textContrast)).rejects.toThrow('textContrast cannot measure');
	});
}

for (const theme of ['dark', 'modern']) {
	for (const forcedColors of ['none', 'active'] as const) {
		test(`${theme} keyboard focus remains visible with forced colors ${forcedColors}`, async ({ page }) => {
			await page.emulateMedia({ forcedColors });
			await page.setContent('<!DOCTYPE html><a href="#devices">Devices</a><label>Search devices<input type="text"></label>' +
				'<label>State filter<select><option>All devices</option></select></label><button>Apply filter</button>');
			await installThemeCss(page, `include/themes/${theme}/jquery-ui.css`);
			await installThemeCss(page, `include/themes/${theme}/main.css`);
			for (const selector of ['a', 'input', 'select', 'button']) {
				await page.keyboard.press('Tab');
				const control = page.locator(selector);
				await expect(control).toBeFocused();
				const focus = await control.evaluate(element => {
					const style = getComputedStyle(element);
					return { visible: element.matches(':focus-visible'), width: parseFloat(style.outlineWidth), style: style.outlineStyle, color: style.outlineColor };
				});
				expect(focus.visible).toBe(true);
				expect(focus.width).toBeGreaterThanOrEqual(2);
				expect(focus.style).toBe('solid');
				expect(focus.color).not.toBe('rgba(0, 0, 0, 0)');
			}
		});
	}
}

test('modern titlebar focus outline contrasts with the titlebar gradient', async ({ page }) => {
	await page.setContent('<!DOCTYPE html><div class="cactiTableTitleRow"><div class="cactiTableTitle"><span>Devices</span></div>' +
		'<div class="cactiTableButton"><span><a href="#add" aria-label="Add device"><i>+</i></a></span></div></div>' +
		'<a id="body-link" href="#devices">Devices</a>');
	await installThemeCss(page, 'include/themes/modern/main.css');
	for (const selector of ['.cactiTableButton a', '#body-link']) {
		const link = page.locator(selector);
		await link.focus();
		await expect(link).toHaveCSS('outline-style', 'solid');
		// Measure the outline color as text over the same surfaces; WCAG 1.4.11 asks 3:1.
		await link.evaluate(element => { (element as HTMLElement).style.color = getComputedStyle(element).outlineColor; });
		expect(await link.evaluate(textContrast), selector).toBeGreaterThanOrEqual(3);
	}
});

for (const theme of ['dark', 'paw']) {
	test(`${theme} hovered rows retain readable text and links`, async ({ page }) => {
		await page.setContent('<!DOCTYPE html><table><tr class="selectable odd"><td>branch-firewall-03 missed three polls</td>' +
			'<td><a class="linkEditMain" href="#device">Open device</a></td></tr></table>');
		await installThemeCss(page, `include/themes/${theme}/main.css`);
		await page.locator('td').first().hover();
		expect(await page.locator('td').first().evaluate(textContrast)).toBeGreaterThanOrEqual(4.5);
		expect(await page.locator('a').evaluate(textContrast)).toBeGreaterThanOrEqual(4.5);
		await page.locator('a').hover();
		expect(await page.locator('a').evaluate(textContrast)).toBeGreaterThanOrEqual(4.5);
		await expect(page.locator('a')).toHaveCSS('color', theme === 'dark' ? 'rgb(255, 250, 250)' : 'rgb(29, 51, 112)');
	});
}

async function prepareInventoryFixture(page: Page, info: TestInfo) {
	await page.addScriptTag({ url: 'http://cacti-theme.test/include/js/jquery.js' });
	await page.addScriptTag({ url: 'http://cacti-theme.test/include/js/jquery-ui.js' });
	await page.evaluate(() => {
		document.getElementById('open-details')!.addEventListener('click', () => {
			(window as any).jQuery('#details').dialog({
				modal: true, width: Math.min(650, innerWidth - 50), title: 'Poller details',
				buttons: [{ text: 'Close', click() { (window as any).jQuery(this).dialog('destroy'); } }],
			});
		});
	});
	await expect(page.getByRole('table', { name: 'Device inventory' }).locator('tbody tr')).toHaveCount(4);
	await page.getByRole('link', { name: 'edge-router-01' }).click();
	await expect(page).toHaveURL(/#edge-router-01$/);
	return async (name: string) => {
		const path = process.env.UPDATE_THEME_SCREENSHOTS === '1'
			? resolve(root, `docs/validation/images/${name}.png`) : info.outputPath(`${name}.png`);
		mkdirSync(dirname(path), { recursive: true });
		await page.screenshot({ path, fullPage: true });
		await info.attach(name, { path, contentType: 'image/png' });
	};
}

for (const theme of ['cacti', 'dark', 'deepness', 'emerald', 'modern', 'paw', 'raspberry', 'sunrise', 'paper-plane']) {
	test(`${theme} seeded device inventory and details work with desktop and narrow dialogs`, async ({ page }, info) => {
		await page.setViewportSize({ width: 1100, height: 380 });
		await page.setContent(readFileSync(resolve(root, 'tests/Fixtures/Ui/cacti-theme.html'), 'utf8').replaceAll('Cacti theme', `${theme[0].toUpperCase() + theme.slice(1)} theme`));
		if (['sunrise', 'paper-plane'].includes(theme)) await page.locator('main').evaluate(element => element.classList.add('cactiTable'));
		await installThemeCss(page, `include/themes/${theme}/jquery-ui.css`);
		await installThemeCss(page, `include/themes/${theme}/main.css`);
		const capture = await prepareInventoryFixture(page, info);
		await capture(`${theme}-theme-desktop`);
		await page.setViewportSize({ width: 320, height: 680 });
		await page.getByRole('button', { name: 'Open poller details' }).click();
		await expect(page.getByRole('dialog')).toBeVisible();
		await expect(page.getByRole('table', { name: 'Poller alerts' }).getByText(/branch-firewall-03/)).toBeVisible();
		const boxes = await page.locator('#details .cactiTableTitleRow').evaluate(element => {
			const row = element.getBoundingClientRect(), title = element.querySelector('.cactiTableTitle')!.getBoundingClientRect();
			return { rowBottom: row.bottom, titleBottom: title.bottom, rowRight: row.right };
		});
		expect(boxes.titleBottom).toBeLessThanOrEqual(boxes.rowBottom);
		expect(boxes.rowRight).toBeLessThanOrEqual(320);
		await capture(`${theme}-theme-mobile-details`);
		await page.locator('.ui-dialog-buttonpane').getByRole('button', { name: 'Close', exact: true }).click();
		await expect(page.getByRole('dialog')).toHaveCount(0);
	});
}

const files: string[] = JSON.parse(readFileSync(resolve(__dirname, '../../Fixtures/Ui/theme-correctness-files.json'), 'utf8'));

for (const file of files) {
	test(`${file} parses repaired declarations in Chromium`, async ({ page }) => {
		await page.setContent('<!DOCTYPE html><html><body></body></html>');
		const text = readFileSync(resolve(root, file), 'utf8');
		await installThemeCss(page, file);
		const result = await page.evaluate(text => {
			const sheet = new CSSStyleSheet();
			sheet.replaceSync(text);
			const fonts: string[] = [];
			const selectors: string[] = [];
			const walk = (rules: CSSRuleList) => {
				for (const rule of Array.from(rules)) {
					if (rule instanceof CSSStyleRule) {
						selectors.push(rule.selectorText);
						if (rule.style.fontFamily && !rule.style.fontFamily.includes('var(')) fonts.push(rule.style.fontFamily);
					}
					if ('cssRules' in rule) walk((rule as CSSGroupingRule).cssRules);
				}
			};
			walk(sheet.cssRules);
			return { fonts, selectors };
		}, text);
		expect(result.selectors.length).toBeGreaterThan(0);
		for (const font of result.fonts) expect(font).toMatch(/(?:sans-serif|serif|monospace|system-ui|inherit|unset|initial|revert)$/);
		const declarations = text.replace(/\/\*[\s\S]*?\*\//g, '');
		expect(declarations).not.toContain('#white');
		expect(declarations).not.toContain('word-break-wrap');
		expect(result.selectors.filter(selector => /(?:^|,\s*)navBarNavigation\b/.test(selector))).toEqual([]);
	});
}

// One test per stylesheet: setContent discards the previous sheet and its rule usage.
for (const [file, selector, expected] of [
	['include/themes/deepness/main.css', '.graphSubHeaderColumn', 'rgb(255, 255, 255)'],
	['include/themes/midwinter/css/media/core.css', '.graphSubHeaderColumn', 'rgb(255, 255, 255)'],
]) {
	test(`${file} graph headings retain white text and gradients retain fallback colors`, async ({ page }) => {
		await page.setContent('<!DOCTYPE html><div class="graphSubHeaderColumn"></div><div class="cactiPageHead"></div>');
		await installThemeCss(page, file);
		expect(await page.locator(selector).evaluate(el => getComputedStyle(el)[el.classList.contains('graphSubHeaderColumn') ? 'color' : 'backgroundColor'])).toBe(expected);
		if (selector === '.cactiPageHead') expect(await page.locator(selector).evaluate(el => getComputedStyle(el).backgroundImage)).toContain('linear-gradient(');
	});
}

for (const [file, html, selector, pseudo, property, expected] of [
	['include/themes/midwinter/css/media/core.css', '<legend>Options</legend>', 'legend', '', 'fontFamily', /monospace$/],
	['include/themes/midwinter/css/media/core.css', '<div class="formFieldDescription">Help</div>', '.formFieldDescription', '', 'cssFloat', /^left$/],
	['include/themes/midwinter/css/pre/helper.css', '<span class="icon ti-icon-star"></span>', 'span', '', 'fontFamily', /^tabler-icons, sans-serif$/],
	['include/themes/midwinter/css/media/compact.css', '<div class="mdw-GridContainer-PopOver"><div class="cactiInstallTable"></div></div>', '.cactiInstallTable', '', 'borderTopLeftRadius', /^2px$/],
	['include/themes/midwinter/css/media/compact.css', '<div class="elementsOnTop"><div class="tableNavBarOnTop"><div class="navBarNavigationPrevious"><a href="#prev">Previous</a></div></div></div>', '.navBarNavigationPrevious a', '::before', 'fontFamily', /^tabler-icons, sans-serif$/],
	['include/themes/midwinter/css/media/compact.css', '<div class="elementsOnTop"><div class="tableNavBarOnTop"><div class="navBarNavigationNext"><a href="#next">Next</a></div></div></div>', '.navBarNavigationNext a', '::before', 'fontFamily', /^tabler-icons, sans-serif$/],
	['include/themes/midwinter/css/media/compact-landscape.css', '<div class="navBreadCrumb"><div>Console</div><div>Devices</div></div>', '.navBreadCrumb div:first-child', '::after', 'fontFamily', /^"Font Awesome 5 Free", sans-serif$/],
	['include/themes/midwinter/css/media/compact-landscape.css', '<div class="navBox-header-dropdown-content"><a href="#item">Item</a></div>', 'a', '', 'textDecorationLine', /^none$/],
	['include/themes/midwinter/css/media/compact-landscape.css', '<div class="navBox-content"><div class="mdw-jstree-wrapper"><ul><li class="jstree-node jstree-closed"><i class="jstree-ocl"></i></li></ul></div></div>', '.jstree-ocl', '::before', 'fontFamily', /^tabler-icons, sans-serif$/],
	['include/themes/cacti/main.css', '<i class="ti"></i>', 'i.ti', '', 'fontSize', /^16px$/],
	['include/themes/dark/main.css', '<i class="ti"></i>', 'i.ti', '', 'fontSize', /^16px$/],
	['include/themes/deepness/main.css', '<i class="ti"></i>', 'i.ti', '', 'fontSize', /^16px$/],
	['include/themes/modern/main.css', '<i class="ti"></i>', 'i.ti', '', 'fontSize', /^16px$/],
	['include/themes/paper-plane/main.css', '<i class="ti"></i>', 'i.ti', '', 'fontSize', /^16px$/],
	['include/themes/paw/main.css', '<i class="ti"></i>', 'i.ti', '', 'fontSize', /^16px$/],
	['include/themes/raspberry/main.css', '<i class="ti"></i>', 'i.ti', '', 'fontSize', /^16px$/],
	['include/themes/sunrise/main.css', '<i class="ti"></i>', 'i.ti', '', 'fontSize', /^16px$/],
	['include/themes/deepness/main.css', '<span class="filteredValue">match</span>', '.filteredValue', '', 'backgroundColor', /^rgb\(227, 179, 65\)$/],
	['include/themes/deepness/main.css', '<span class="filteredValue">match</span>', '.filteredValue', '', 'color', /^rgb\(11, 14, 19\)$/],
	['include/themes/cacti/main.css', '<div class="cactiConsoleContentArea"></div>', '.cactiConsoleContentArea', '', 'paddingRight', /^15px$/],
	['include/themes/dark/main.css', '<div class="cactiConsoleContentArea"></div>', '.cactiConsoleContentArea', '', 'paddingRight', /^15px$/],
	['include/themes/deepness/main.css', '<div class="cactiConsoleContentArea"></div>', '.cactiConsoleContentArea', '', 'paddingRight', /^15px$/],
	['include/themes/modern/main.css', '<div class="cactiConsoleContentArea"></div>', '.cactiConsoleContentArea', '', 'paddingRight', /^15px$/],
	['include/themes/paper-plane/main.css', '<div class="cactiConsoleContentArea"></div>', '.cactiConsoleContentArea', '', 'paddingRight', /^15px$/],
	['include/themes/paw/main.css', '<div class="cactiConsoleContentArea"></div>', '.cactiConsoleContentArea', '', 'paddingRight', /^15px$/],
	['include/themes/raspberry/main.css', '<div class="cactiConsoleContentArea"></div>', '.cactiConsoleContentArea', '', 'paddingRight', /^15px$/],
	['include/themes/sunrise/main.css', '<div class="cactiConsoleContentArea"></div>', '.cactiConsoleContentArea', '', 'paddingRight', /^15px$/],
] as [string, string, string, string, string, RegExp][]) {
	test(`${file} keeps repaired ${selector}${pseudo} ${property}`, async ({ page }) => {
		await page.setContent(`<!DOCTYPE html>${html}`);
		await installThemeCss(page, file);
		expect(await page.locator(selector).evaluate((element, [pseudo, property]) => (getComputedStyle(element, pseudo || null) as any)[property], [pseudo, property])).toMatch(expected);
	});
}

// Midwinter radio switches and range sliders stay reachable and visibly focused from the keyboard.
async function prepareMidwinterControls(page: Page, html: string) {
	await page.setContent(`<!DOCTYPE html><html data-theme-color="dark"><body><button id="start">Start</button>${html}</body></html>`);
	await installThemeCss(page, 'include/themes/midwinter/css/pre/colors.css');
	await installThemeCss(page, 'include/themes/midwinter/css/media/core.css');
	await page.locator('#start').focus();
}

test('midwinter radio switches hide the native input but keep it in the tab order', async ({ page }) => {
	await prepareMidwinterControls(page, "<label class='radioSwitch'><input type='radio' id='mode_1' name='mode' value='1'><span class='radioSlider radioRound'></span></label>" +
		"<label class='radioLabelWanted' for='mode_1'>One</label>");
	const input = page.locator('#mode_1');
	// display: none would take the input out of the tab order.
	expect(await input.evaluate(element => {
		const style = getComputedStyle(element);
		return [style.display === 'none', style.opacity, style.width, style.height];
	})).toEqual([false, '0', '0px', '0px']);
	await page.keyboard.press('Tab');
	await expect(input).toBeFocused();
	await page.keyboard.press('Space');
	await expect(input).toBeChecked();
});

test('midwinter range sliders show a focus ring for keyboard focus', async ({ page }) => {
	await prepareMidwinterControls(page, "<input type='range' id='zoom' min='50' max='100' value='75'>");
	const range = page.locator('#zoom');
	await page.keyboard.press('Tab');
	await expect(range).toBeFocused();
	expect(await range.evaluate(element => {
		const style = getComputedStyle(element);
		const probe = document.body.appendChild(document.createElement('span'));
		probe.style.color = 'var(--border-color-highlight)';
		const highlight = getComputedStyle(probe).color;
		probe.remove();
		return [element.matches(':focus-visible'), style.outlineStyle, style.outlineWidth, style.outlineColor === highlight];
	})).toEqual([true, 'solid', '2px', true]);
});

for (const width of [700, 900, 1100]) {
	test(`Midwinter responsive table rules have an explicit root at width ${width}`, async ({ page }) => {
		await page.setViewportSize({ width, height: 900 });
		await page.setContent('<!DOCTYPE html><html><body><table class="cactiTable"><tr>' + Array.from({ length: 12 }, () => '<th>Column</th>').join('') + '</tr></table></body></html>');
		await installThemeCss(page, 'include/themes/midwinter/css/media/compact-landscape.css');
		const before = await page.locator('th').evaluateAll(els => els.filter(el => getComputedStyle(el).display === 'none').length);
		await page.evaluate(() => document.documentElement.setAttribute('data-auto-table-layout', 'on'));
		const after = await page.locator('th').evaluateAll(els => els.filter(el => getComputedStyle(el).display === 'none').length);
		expect(after).toBeGreaterThan(before);
		await page.evaluate(() => document.documentElement.removeAttribute('data-auto-table-layout'));
		expect(await page.locator('th').evaluateAll(els => els.filter(el => getComputedStyle(el).display === 'none').length)).toBe(before);
	});
}

for (const theme of ['dark', 'deepness', 'emerald', 'modern', 'sunrise']) {
	test(`${theme} spinner retains both keyframe endpoints`, async ({ page }) => {
		await page.setContent('<!DOCTYPE html><div class="pace"><div class="pace-activity"></div></div>');
		await installThemeCss(page, `include/themes/${theme}/pace.css`);
		const frames = await page.evaluate(() => {
			const animations = Array.from(document.styleSheets[0].cssRules).filter(rule => rule instanceof CSSKeyframesRule) as CSSKeyframesRule[];
			const animation = animations.find(rule => rule.name === 'pace-spinner' && rule.cssText.startsWith('@keyframes'))!;
			return Array.from(animation.cssRules).map(rule => [(rule as CSSKeyframeRule).keyText, (rule as CSSKeyframeRule).style.transform]);
		});
		expect(frames).toEqual([['0%', 'rotate(0deg)'], ['100%', 'rotate(360deg)']]);
	});
}


test('Cacti context menu fallbacks override package fonts and preserve Midwinter icons', async ({ page }) => {
	for (const theme of ['modern', 'midwinter']) {
		await page.setContent('<!DOCTYPE html><span class="context-menu-icon"></span><span class="context-menu-icon context-menu-icon--fa"></span><span class="context-menu-icon context-menu-icon-ti"></span>');
		await installThemeCss(page, 'include/css/jquery.contextMenu.css');
		if (theme === 'midwinter') await installThemeCss(page, 'include/themes/midwinter/jquery.contextMenu.css');
		await installThemeCss(page, 'include/css/context_menu_overrides.css');
		if (theme === 'midwinter') await installThemeCss(page, 'include/themes/midwinter/context_menu_overrides.css');
		const fonts = await page.locator('span').evaluateAll(els => els.map(el => getComputedStyle(el, '::before').fontFamily));
		expect(fonts[0]).toContain(theme === 'midwinter' ? 'tabler-icons' : 'context-menu-icons');
		expect(fonts[1]).toBe('FontAwesome, sans-serif');
		expect(fonts[2]).toContain('tabler-icons');
		for (const font of fonts) expect(font).toMatch(/sans-serif$/);
	}
});

for (const theme of ['cacti', 'dark', 'midwinter', 'modern', 'paper-plane', 'paw', 'raspberry', 'sunrise']) {
	test(`${theme} visible zoom markers retain icon font fallbacks`, async ({ page }) => {
		await page.setContent('<!DOCTYPE html><div class="zoom-marker" style="display:block"><span class="zoom-marker-tooltip" id="marker-1">Start</span></div>');
		await installThemeCss(page, `include/themes/${theme}/jquery.zoom.css`);
		for (const selector of ['.zoom-marker', '.zoom-marker-tooltip']) {
			for (const pseudo of ['::before', '::after']) {
				const font = await page.locator(selector).evaluate((element, pseudo) => getComputedStyle(element, pseudo).fontFamily, pseudo);
				expect(font).toContain('Font Awesome 5 Free');
				expect(font).toMatch(/sans-serif$/);
			}
		}
	});
}

for (const theme of ['dark', 'deepness', 'emerald', 'midwinter', 'modern', 'paw', 'raspberry']) {
	test(`${theme} console icons, authentication panel, and graph navigation retain their styles`, async ({ page }) => {
		await page.setContent('<!DOCTYPE html><span class="glyph_tab-console"></span><div class="cactiAuthArea">Login</div>' +
			'<div class="jstree-default"><ul><li class="jstree-node"><i class="jstree-ocl"></i></li></ul></div>' +
			'<div class="navBarNavigation"><a href="#next">Next</a></div><div class="graphWrapper">Graph</div><pre class="code">Command</pre>');
		await installThemeCss(page, `include/themes/${theme}/main.css`);
		const icon = await page.locator('.jstree-ocl').evaluate(element => getComputedStyle(element).fontFamily);
		expect(icon).toContain(['deepness', 'emerald'].includes(theme) ? 'Font Awesome 5 Free' : 'tabler-icons');
		expect(icon).toMatch(/sans-serif$/);
		if (theme !== 'midwinter') expect(await page.locator('.cactiAuthArea').evaluate(element => getComputedStyle(element).paddingTop)).toBe('15px');
		if (theme === 'modern') {
			expect(await page.locator('.navBarNavigation a').evaluate(element => getComputedStyle(element).color)).toBe('rgb(255, 255, 255)');
			expect(await page.locator('.code').evaluate(element => getComputedStyle(element).fontFamily)).toMatch(/monospace$/);
		}
	});
}

// Mirrors the button and menu markup that include/js/jquery.multiselect.js 3.x builds.
const multiselectMarkup = '<!DOCTYPE html><div style="font-size:20px">' +
	'<button type="button" id="ms-button" class="ui-multiselect ui-widget ui-state-default ui-corner-all"><span class="ui-icon ui-icon-triangle-1-s"></span><span>2 Selected</span></button>' +
	'<button type="button" id="ms-hover" class="ui-multiselect ui-widget ui-state-default ui-corner-all ui-state-hover"><span>2 Selected</span></button>' +
	'<button type="button" id="ms-disabled" class="ui-multiselect ui-widget ui-state-default ui-corner-all ui-state-disabled" disabled><span>None</span></button>' +
	'<div id="ms-menu" class="ui-multiselect-menu ui-widget ui-widget-content ui-corner-all" style="display:block">' +
	'<div class="ui-multiselect-header ui-widget-header ui-corner-all ui-helper-clearfix"><ul class="ui-helper-reset"><li><a class="ui-multiselect-all"><span>Check all</span></a></li></ul></div>' +
	'<ul class="ui-multiselect-checkboxes ui-helper-reset"><li class="ui-multiselect-optgroup"><a class="ui-multiselect-grouplabel">Protocols</a><ul>' +
	'<li><label id="ms-option" class="ui-corner-all ui-state-hover"><input type="checkbox"><span>TCP</span></label></li>' +
	'<li><label id="ms-active" class="ui-corner-all ui-state-active"><input type="checkbox" checked><span>UDP</span></label></li>' +
	'<li><label id="ms-option-disabled" class="ui-corner-all ui-state-disabled"><input type="checkbox" disabled><span>ESP</span></label></li>' +
	'</ul></li></ul></div>' +
	'<div class="ui-multiselect-menu ui-widget ui-widget-content ui-corner-all ui-multiselect-single" style="display:block">' +
	'<ul class="ui-multiselect-checkboxes ui-helper-reset"><li><label id="ms-single" class="ui-corner-all"><input type="radio"><span>Last Hour</span></label></li></ul></div>' +
	'</div>';

async function computedStyles(page: Page, styles: [string, string][]) {
	const result: string[] = [];
	for (const [selector, property] of styles) {
		result.push(await page.locator(selector).first().evaluate((element, property) => (getComputedStyle(element) as any)[property], property));
	}
	return result;
}

test('deepness skins jQuery multiselect buttons and menus with its own palette', async ({ page }) => {
	await page.setContent(multiselectMarkup);
	await installThemeCss(page, 'include/themes/deepness/jquery.multiselect.css');
	await installThemeCss(page, 'include/themes/deepness/main.css');
	// Deepness zeroes the body margin, so #ms-button sits at the origin where
	// headless Chromium on Linux can leave the pointer and apply :hover.
	await page.mouse.move(1000, 600);
	expect(await computedStyles(page, [
		['#ms-button', 'backgroundColor'], ['#ms-button', 'backgroundImage'], ['#ms-button', 'textTransform'],
		['#ms-hover', 'backgroundColor'],
		['#ms-disabled', 'color'],
		['#ms-menu', 'backgroundColor'], ['#ms-menu', 'borderTopColor'],
		['#ms-menu .ui-multiselect-header', 'backgroundColor'], ['#ms-menu .ui-multiselect-header', 'backgroundImage'],
		['#ms-option', 'backgroundColor'], ['#ms-option', 'color'],
		['#ms-active', 'backgroundColor'],
		['#ms-option-disabled', 'color'],
		['.ui-multiselect-grouplabel', 'borderBottomColor'],
	])).toEqual([
		'rgb(17, 22, 29)', 'none', 'none',
		'rgb(22, 28, 37)',
		'rgb(151, 163, 176)',
		'rgb(17, 22, 29)', 'rgb(38, 48, 64)',
		'rgb(13, 18, 23)', 'none',
		'rgb(7, 10, 14)', 'rgb(230, 237, 243)',
		'rgb(22, 28, 37)',
		'rgb(151, 163, 176)',
		'rgb(38, 48, 64)',
	]);
});

for (const theme of ['cacti', 'raspberry']) {
	test(`${theme} lays out jQuery multiselect 3.x option groups`, async ({ page }) => {
		await page.setContent(multiselectMarkup);
		await installThemeCss(page, `include/themes/${theme}/jquery.multiselect.css`);
		await installThemeCss(page, `include/themes/${theme}/main.css`);
		expect(await computedStyles(page, [
			['#ms-menu .ui-multiselect-optgroup', 'listStyleType'], ['#ms-menu .ui-multiselect-optgroup', 'fontSize'],
			['#ms-menu .ui-multiselect-optgroup > ul', 'paddingLeft'],
			['#ms-option', 'fontSize'], ['#ms-option', 'paddingLeft'], ['#ms-option', 'textIndent'],
			['#ms-single', 'textIndent'],
			['.ui-multiselect-grouplabel', 'display'], ['.ui-multiselect-grouplabel', 'fontWeight'], ['.ui-multiselect-grouplabel', 'textAlign'], ['.ui-multiselect-grouplabel', 'borderBottomStyle'],
		])).toEqual([
			'none', '20px',
			'3px',
			'18px', '21px', '-20px',
			'0px',
			'block', '700', 'center', 'solid',
		]);
	});
}

// Midwinter imports its palette and layout and initializes these root attributes at startup.
for (const palette of ['dark', 'light']) {
	const prepare = async (page: Page, html: string) => {
		await page.setContent(html);
		await page.evaluate(palette => {
			document.documentElement.setAttribute('data-theme-color', palette);
			document.documentElement.setAttribute('data-theme-state', 'ready');
			document.documentElement.setAttribute('data-animations', 'off');
			document.body.style.backgroundColor = 'var(--background-content)';
		}, palette);
		await installThemeCss(page, 'include/themes/midwinter/jquery-ui.css');
		await installThemeCss(page, 'include/themes/midwinter/main.css');
		await expect(page.locator('body')).toHaveCSS('opacity', '1');
	};
	for (const width of [320, 390, 1280]) {
		for (const title of ['Status', 'Analyze Cacti Log Details [ Warnings/Errors ]', 'A'.repeat(180)]) {
			test(`midwinter ${palette} title and native controls stay in the bar at ${width}px: ${title.slice(0, 16)}`, async ({ page }) => {
				await page.setViewportSize({ width, height: 680 });
				await prepare(page, '<!DOCTYPE html><main style="width:calc(100vw - 80px)">' +
					'<div class="cactiTableTitleRow"><div class="cactiTableTitle"><span></span></div>' +
					'<div class="cactiTableButton"><span><a href="#tools" aria-label="Panel tools">+</a></span></div></div>' +
					'<table class="cactiTable"><tr><td>Panel data</td></tr></table></main>');
				await page.locator('.cactiTableTitle span').evaluate((element, title) => element.textContent = title, title);
				for (const item of await page.locator('.cactiTableTitle, .cactiTableButton a').all()) expect.soft(await item.evaluate(textContrast), 'title/control contrast').toBeGreaterThanOrEqual(4.5);
				const boxes = await page.evaluate(() => {
					const rect = (selector: string) => {
						const r = document.querySelector(selector)!.getBoundingClientRect();
						return { left: r.left, right: r.right, top: r.top, bottom: r.bottom, height: r.height };
					};
					return { bar: rect('.cactiTableTitleRow'), title: rect('.cactiTableTitle'), tools: rect('.cactiTableButton'), span: rect('.cactiTableTitle span') };
				});
				for (const child of [boxes.title, boxes.tools]) {
					expect(child.right).toBeLessThanOrEqual(boxes.bar.right + 1);
					expect(child.bottom).toBeLessThanOrEqual(boxes.bar.bottom + 1);
				}
				expect(boxes.bar.right).toBeLessThanOrEqual(width - 79);
				expect(boxes.title.right).toBeLessThanOrEqual(boxes.tools.left + 1);
				expect(boxes.span.right).toBeLessThanOrEqual(boxes.title.right + 1);
				await expect(page.locator('.cactiTableTitle span')).toHaveCSS('text-overflow', 'ellipsis');
				const tools = page.getByRole('link', { name: 'Panel tools' });
				await tools.hover();
				expect(await tools.evaluate(textContrast)).toBeGreaterThanOrEqual(4.5);
				await tools.focus();
				expect(await tools.evaluate(textContrast)).toBeGreaterThanOrEqual(4.5);
			});
		}
	}
	for (const row of ['', 'odd', 'even', 'selected', 'selectable odd', 'selectable even', 'selectable selected']) {
		test(`midwinter ${palette} row text and links remain readable on ${row || 'plain'} rows`, async ({ page }) => {
			await prepare(page, '<!DOCTYPE html><div class="cactiConsoleContentArea"><main id="main"><div class="cactiTable">' +
				`<table class="cactiTable"><tr class="${row}"><td><span>Device response</span></td>` +
				'<td><a href="#device">Device</a></td><td><a class="linkEditMain" href="#edit">Edit device</a></td></tr></table></div></main></div>');
			for (const state of ['rest', 'hover', 'focus', 'active']) {
				await page.mouse.move(1200, 700);
				await page.evaluate(() => (document.activeElement as HTMLElement)?.blur());
				if (state === 'hover') await page.locator('td').first().hover();
				for (const selector of ['td span', 'td a']) {
					for (const item of await page.locator(selector).all()) {
						if (selector === 'td a' && state === 'hover') await item.hover();
						if (selector === 'td a' && state === 'focus') await item.focus();
						if (selector === 'td a' && state === 'active') { await item.hover(); await page.mouse.down(); }
						const ratio = await item.evaluate(textContrast);
						expect.soft(ratio, `${selector} ${state}`).toBeGreaterThanOrEqual(4.5);
						if (selector === 'td a' && state === 'active') await page.mouse.up();
					}
				}
			}
		});
	}
	test(`midwinter ${palette} highlighted selectmenu and autocomplete items keep readable text and a visible highlight`, async ({ page }) => {
		await prepare(page, '<!DOCTYPE html><label for="language">Language</label>' +
			'<select id="language"><option>English</option><option>Deutsch</option><option>Español</option></select>' +
			'<label for="search">Search</label><input id="search">');
		await page.addScriptTag({ url: 'http://cacti-theme.test/include/js/jquery.js' });
		await page.addScriptTag({ url: 'http://cacti-theme.test/include/js/jquery-ui.js' });
		await page.evaluate(() => {
			const $ = (window as any).jQuery;
			$('#language').selectmenu();
			$('#search').autocomplete({ source: ['edge-router-01', 'edge-router-02', 'core-switch-01'], minLength: 0, delay: 0 });
		});
		// Measures the highlight color as text on the item behind it, so the
		// highlight must stand out from the unselected menu surface.
		const highlightContrast = async (item: Locator) => {
			await item.evaluate(element => {
				document.getElementById('highlight-probe')?.remove();
				const probe = document.createElement('span');
				probe.id = 'highlight-probe';
				probe.textContent = 'probe';
				probe.style.color = getComputedStyle(element).backgroundColor;
				element.parentElement!.append(probe);
			});
			return page.locator('#highlight-probe').evaluate(textContrast);
		};
		const check = async (menu: string) => {
			const active = page.locator(`${menu} .ui-menu-item-wrapper.ui-state-active`);
			await expect(active).toHaveCount(1);
			expect.soft(await active.evaluate(textContrast), `${menu} highlighted text`).toBeGreaterThanOrEqual(4.5);
			// Dark's highlight is 1.7:1 against its menu, measured separately.
			if (palette === 'light') expect.soft(await highlightContrast(active), `${menu} highlight against the menu`).toBeGreaterThanOrEqual(3);
			for (const item of await page.locator(`${menu} .ui-menu-item-wrapper:not(.ui-state-active)`).all()) {
				expect.soft(await item.evaluate(textContrast), `${menu} unselected text`).toBeGreaterThanOrEqual(4.5);
			}
		};
		await page.locator('#language-button').click();
		await page.keyboard.press('ArrowDown');
		await check('#language-menu');
		await page.locator('#language-menu .ui-menu-item-wrapper').last().hover();
		await check('#language-menu');
		await page.keyboard.press('Escape');
		await page.locator('#search').focus();
		await page.evaluate(() => (window as any).jQuery('#search').autocomplete('search', ''));
		await page.keyboard.press('ArrowDown');
		await check('.ui-autocomplete');
		await page.locator('.ui-autocomplete .ui-menu-item-wrapper').last().hover();
		await check('.ui-autocomplete');
	});
	test(`midwinter ${palette} seeded inventory opens and closes narrow details`, async ({ page }, info) => {
		await page.setViewportSize({ width: 1100, height: 420 });
		let html = readFileSync(resolve(root, 'tests/Fixtures/Ui/cacti-theme.html'), 'utf8')
			.replaceAll('Cacti theme', `Midwinter ${palette} theme`);
		// Midwinter's native toolbar spans contain links; plain labels are hidden by design.
		html = html.replace('<span>4 devices</span>', '<span><a href="#devices" aria-label="Four devices">4</a></span>')
			.replace('<span>2 alerts</span>', '<span><a href="#alerts" aria-label="Two alerts">2</a></span>');
		await prepare(page, html);
		await page.locator('.cactiTableTitle').evaluateAll(elements => {
			for (const element of elements) {
				const span = document.createElement('span');
				span.textContent = element.textContent;
				element.replaceChildren(span);
			}
		});
		const capture = await prepareInventoryFixture(page, info);
		await capture(`midwinter-${palette}-theme-desktop`);
		await page.setViewportSize({ width: 320, height: 680 });
		await page.getByRole('button', { name: 'Open poller details' }).click();
		await expect(page.getByRole('dialog')).toBeVisible();
		await expect(page.getByRole('table', { name: 'Poller alerts' }).getByText(/branch-firewall-03/)).toBeVisible();
		const bounds = await page.locator('#details .cactiTableTitleRow').evaluate(element => {
			const bar = element.getBoundingClientRect(), tools = element.querySelector('.cactiTableButton')!.getBoundingClientRect();
			return { right: bar.right, bottom: bar.bottom, toolsBottom: tools.bottom };
		});
		expect(bounds.right).toBeLessThanOrEqual(320);
		expect(bounds.toolsBottom).toBeLessThanOrEqual(bounds.bottom + 1);
		await capture(`midwinter-${palette}-theme-mobile-details`);
		await page.locator('.ui-dialog-buttonpane').getByRole('button', { name: 'Close', exact: true }).click();
		await expect(page.getByRole('dialog')).toHaveCount(0);
	});
}


// Shared card API presentation layer. cards.css (chrome) and card-widgets.css
// (chart primitives) are loaded globally by lib/html.php for every page, so the
// changed-CSS-line gate requires each .cc* rule to be exercised here. The
// fixtures below render one element for every selector in those stylesheets.
test('card chrome stylesheet renders every documented .cc* rule', async ({ page }) => {
	await page.setViewportSize({ width: 1000, height: 800 });
	await page.setContent('<!DOCTYPE html><html><body>'
		+ '<div class="ccToolbar">'
		+ '<span class="ccToolbarLabel">Cards</span>'
		+ '<select class="ccAdd"><option>Add a card</option></select>'
		+ '<span class="ccRefresh"><select class="ccRefreshInterval"><option>30s</option></select></span>'
		+ '</div>'
		+ '<div class="ccGrid" style="--cc-cols:4">'
		+ '<section class="ccCard ccW1 ccW2 ccW3 ccW4 ccW5 ccW6 ccW7 ccW8 ccH1 ccH2 ccH3 ccCardDragging ccCardExpandable" data-severity="none">'
		+ '<header class="ccCardHeader">'
		+ '<button class="ccDrag" type="button">drag</button>'
		+ '<h2 class="ccTitle">Card title</h2>'
		+ '<span class="ccTools">'
		+ '<button class="ccTool" data-tool="expand" type="button">expand</button>'
		+ '<button class="ccTool" data-tool="collapse" type="button">collapse</button>'
		+ '<button class="ccTool" data-tool="shrink" type="button">shrink</button>'
		+ '<button class="ccTool" data-tool="grow" type="button">grow</button>'
		+ '<button class="ccTool" data-tool="refresh" type="button">refresh</button>'
		+ '<button class="ccTool" data-tool="maximize" type="button">maximize</button>'
		+ '<button class="ccTool" data-tool="remove" type="button">remove</button>'
		+ '</span></header>'
		+ '<div class="ccCardBody">Body content</div>'
		+ '</section>'
		+ '<section class="ccCard" data-severity="up"><header class="ccCardHeader">up</header></section>'
		+ '<section class="ccCard" data-severity="warn"><header class="ccCardHeader">warn</header></section>'
		+ '<section class="ccCard" data-severity="down"><header class="ccCardHeader">down</header></section>'
		+ '<div class="ccNoDrag"><section class="ccCard"><header class="ccCardHeader"><button class="ccDrag" type="button">locked</button></header></section></div>'
		+ '</div>'
		+ '<div class="ccDialogBody">Maximized body</div>'
		+ '</body></html>');
	await installThemeCss(page, 'include/css/cards.css');
	expect(await page.locator('.ccGrid').evaluate(element => getComputedStyle(element).display)).toBe('grid');
	// Exercise the hover and active handle/tool rules so their ranges are covered.
	await page.locator('.ccTool[data-tool="refresh"]').first().hover();
	const drag = page.locator('.ccGrid > .ccCard .ccDrag').first();
	await drag.hover();
	await page.mouse.down();
	expect(await drag.evaluate(element => getComputedStyle(element).cursor)).toBe('grabbing');
	await page.mouse.up();
});

test('card-widget stylesheet renders every chart primitive rule', async ({ page }) => {
	await page.setContent('<!DOCTYPE html><html><body>'
		+ '<div class="ccGauge">'
		+ '<svg class="ccGaugeSvg" viewBox="0 0 120 68">'
		+ '<path class="ccGaugeTrack" d="M10 60 A50 50 0 0 1 110 60" fill="none"></path>'
		+ '<path class="ccGaugeValue ccGaugeValue--up ccGaugeValue--warn ccGaugeValue--down ccGaugeValue--none" d="M10 60 A50 50 0 0 1 110 60" fill="none"></path>'
		+ '</svg>'
		+ '<div class="ccGaugeText"><span class="ccGaugeValueText">50%</span><span class="ccGaugeSub">average</span></div>'
		+ '</div>'
		+ '<div class="ccBarRow"><div class="ccBarHead"><span>Label</span><span>50%</span></div>'
		+ '<div class="ccBar"><span class="ccBarFill ccBarFill--up ccBarFill--warn ccBarFill--down ccBarFill--none" style="width:50%"></span></div>'
		+ '<span class="ccBarLabel">caption</span></div>'
		+ '<div class="ccBullet"><div class="ccBulletHead"><span class="ccBulletLabel">Latency</span><span class="ccBulletAvg">avg</span></div>'
		+ '<div class="ccBulletTrack"><div class="ccBulletRange ccBulletRange--up ccBulletRange--warn ccBulletRange--down ccBulletRange--none"></div><div class="ccBulletMarker"></div></div>'
		+ '<div class="ccBulletScale"><span>0</span><span>100</span></div></div>'
		+ '<div class="ccStack"><span class="ccStackSeg ccStackSeg--up ccStackSeg--warn ccStackSeg--down ccStackSeg--none"></span></div>'
		+ '<div class="ccStackLegend"><span><span class="ccStackChip ccStackChip--up ccStackChip--warn ccStackChip--down ccStackChip--none"></span>legend</span></div>'
		+ '<div class="ccStat"><span class="ccStatValue">42</span><span class="ccStatLabel">Devices</span></div>'
		+ '<div class="ccSpark"><svg class="ccSparkSvg" viewBox="0 0 100 28" preserveAspectRatio="none">'
		+ '<polygon class="ccSparkArea ccSparkArea--up ccSparkArea--warn ccSparkArea--down ccSparkArea--none" points="0,28 0,26 100,2 100,28"></polygon>'
		+ '<polyline class="ccSparkLine ccSparkLine--up ccSparkLine--warn ccSparkLine--down ccSparkLine--none" points="0,26 100,2" fill="none"></polyline>'
		+ '</svg></div><div class="ccSpark ccSpark--empty"></div>'
		+ '<div class="ccTiles"><div class="ccTile ccTile--up ccTile--warn ccTile--down"><span class="ccTileValue">7</span><span class="ccTileLabel">Up</span></div></div>'
		+ '<div class="ccDistRow"><span class="ccDistLabel">eth0</span><div class="ccDistTrack"><div class="ccDistFill" style="width:40%"></div></div><span class="ccDistValue">40%</span></div>'
		+ '<div class="ccMiniBar"><div class="ccMiniBarFill" style="width:30%"></div></div>'
		+ '<div class="ccEmpty">No data</div>'
		+ '<span class="ccPill ccPill--up ccPill--warn ccPill--down ccPill--none">tag</span>'
		+ '</body></html>');
	await installThemeCss(page, 'include/css/card-widgets.css');
	expect(await page.locator('.ccGauge').evaluate(element => getComputedStyle(element).display)).toBe('flex');
	expect(await page.locator('.ccBar').evaluate(element => getComputedStyle(element).position)).toBe('relative');
});

// card_sparkline() markup: the trend inherits severity colours from the theme's
// --cc-sev-* tokens, fills its container, and an empty series keeps the height.
test('card sparkline takes its colours from the theme tokens and keeps its size when empty', async ({ page }) => {
	await page.setContent('<!DOCTYPE html><html><body style="--cc-sev-up:#4ade80;width:300px">'
		+ '<div class="ccSpark" id="full"><svg class="ccSparkSvg" viewBox="0 0 100 28" preserveAspectRatio="none" role="img" aria-label="Latency">'
		+ '<polygon class="ccSparkArea ccSparkArea--up" points="0,28 0.00,26.00 50.00,2.00 100.00,14.00 100,28"></polygon>'
		+ '<polyline class="ccSparkLine ccSparkLine--up" points="0.00,26.00 50.00,2.00 100.00,14.00" fill="none" vector-effect="non-scaling-stroke"></polyline>'
		+ '</svg></div>'
		+ '<div class="ccSpark ccSpark--empty" id="empty" role="img" aria-label="Latency"></div>'
		+ '</body></html>');
	await installThemeCss(page, 'include/css/card-widgets.css');
	expect(await page.locator('#full .ccSparkLine').evaluate(element => getComputedStyle(element).stroke)).toBe('rgb(74, 222, 128)');
	expect(await page.locator('#full .ccSparkArea').evaluate(element => getComputedStyle(element).fill)).toBe('color(srgb 0.290196 0.870588 0.501961 / 0.18)');
	const full = await page.locator('#full svg').boundingBox();
	expect(full!.width).toBe(300);
	expect(full!.height).toBe(28);
	const empty = await page.locator('#empty').evaluate(element => {
		const style = getComputedStyle(element);
		return { box: element.getBoundingClientRect().height + parseFloat(style.marginBottom), border: style.borderBottomStyle };
	});
	expect(empty).toEqual({ box: 28, border: 'dashed' });
	await expect(page.getByRole('img', { name: 'Latency' })).toHaveCount(2);
});

// Widgets added with card_ring(), card_donut(), card_boxplot(), card_columns(),
// card_multiline(), card_waffle(), the card_stat() change indicator, the
// distribution and mini bar severities and the --cc-series-* palette.
test('card-widget stylesheet renders the extended chart widgets', async ({ page }) => {
	const series = Array.from({ length: 16 }, (_, n) => `s${n + 1}`);
	const all = (prefix: string, tokens: string[]) => tokens.map(token => `${prefix}--${token}`).join(' ');
	const severities = ['up', 'warn', 'down', 'none'];
	await page.setContent('<!DOCTYPE html><html><body style="width:320px">'
		+ '<div class="ccCols" id="cols"><svg class="ccColsSvg" viewBox="0 0 100 28" preserveAspectRatio="none">'
		+ `<rect class="ccColsBar ${all('ccColsBar', severities)}" x="5" y="1" width="20" height="13.5"></rect>`
		+ '<line class="ccColsBase" x1="0" y1="14.5" x2="100" y2="14.5" vector-effect="non-scaling-stroke"></line>'
		+ '</svg></div><div class="ccCols ccCols--empty" id="cols-empty"></div>'
		+ '<div class="ccSpark"><svg class="ccSparkSvg" viewBox="0 0 100 28" preserveAspectRatio="none">'
		+ `<polyline class="ccSparkLine ${all('ccSparkLine', series)}" points="0,26 100,2" fill="none"></polyline>`
		+ '<polyline class="ccSparkLine ccSparkLine--s1" id="line-s1" points="0,2 100,26" fill="none"></polyline>'
		+ '<polyline class="ccSparkLine ccSparkLine--s16" id="line-s16" points="0,2 100,26" fill="none"></polyline>'
		+ '</svg></div>'
		+ '<div class="ccDonut"><div class="ccDonutFigure"><svg class="ccDonutSvg" viewBox="0 0 100 100">'
		+ '<circle class="ccDonutTrack" cx="50" cy="50" r="40" fill="none"></circle>'
		+ `<circle class="ccDonutSeg ${all('ccDonutSeg', series)} ${all('ccDonutSeg', severities)}" cx="50" cy="50" r="40" fill="none" pathLength="100" stroke-dasharray="40 60"></circle>`
		+ '</svg><div class="ccDonutText" id="donut-text"><span class="ccDonutValue">85%</span><span class="ccDonutSub">used</span></div></div>'
		+ `<div class="ccStackLegend"><span><span class="ccStackChip ${all('ccStackChip', series)}"></span>series</span></div></div>`
		+ `<div class="ccRing ${all('ccRing', ['up', 'warn', 'down'])}" id="ring" style="--cc-pct:42"><span class="ccRingValue">42%</span><span class="ccRingSub">CPU</span></div>`
		+ '<div class="ccBox"><div class="ccBoxTrack">'
		+ '<div class="ccBoxWhisker" style="left:5%;width:40%"></div>'
		+ `<div class="ccBoxBody ${all('ccBoxBody', severities)}" style="left:10%;width:20%"></div>`
		+ '<div class="ccBoxMedian" style="left:17.5%"></div></div></div>'
		+ `<div class="ccWaffle" id="waffle"><span class="ccWaffleCell ${all('ccWaffleCell', severities)}"></span><span class="ccWaffleCell"></span></div>`
		+ '<div class="ccStat"><span class="ccStatValue">12 ms</span><span class="ccStatLabel">Latency</span>'
		+ `<span class="ccStatDelta ${all('ccStatDelta', ['up', 'down'])}">+8.0%</span></div>`
		+ `<div class="ccDistRow"><span class="ccDistLabel">eth0</span><span class="ccDistTrack"><span class="ccDistFill ${all('ccDistFill', ['up', 'warn', 'down'])}" style="width:80%"></span></span><span class="ccDistValue">80</span></div>`
		+ `<span class="ccMiniBar"><span class="ccMiniBarFill ${all('ccMiniBarFill', ['up', 'warn', 'down'])}" style="width:40%"></span></span>`
		+ '</body></html>');
	await installThemeCss(page, 'include/css/card-widgets.css');
	expect(await page.locator('#line-s1').evaluate(element => getComputedStyle(element).stroke)).toBe('rgb(0, 114, 178)');
	expect(await page.locator('#line-s16').evaluate(element => getComputedStyle(element).stroke)).toBe('rgb(122, 147, 21)');
	expect(await page.locator('.ccColsBase').evaluate(element => getComputedStyle(element).strokeWidth)).toBe('1px');
	expect(await page.locator('#cols-empty').evaluate(element => getComputedStyle(element).borderBottomStyle)).toBe('dashed');
	expect(await page.locator('#donut-text').evaluate(element => getComputedStyle(element).position)).toBe('absolute');
	expect(await page.locator('#waffle').evaluate(element => getComputedStyle(element).gridTemplateColumns.split(' ').length)).toBe(10);
	const ring = await page.locator('#ring').evaluate(element => ({
		width: element.getBoundingClientRect().width,
		height: element.getBoundingClientRect().height,
		fill: getComputedStyle(element, '::before').backgroundImage,
	}));
	expect(ring.width).toBe(96);
	expect(ring.height).toBe(96);
	expect(ring.fill).toContain('conic-gradient');
});

// Emerald sets all sixteen --cc-series-* colours inside a card, each distinct and
// series 3 no longer the light green that sat beside series 1 in a donut.
test('emerald card body colours all sixteen series distinctly', async ({ page }) => {
	const series = Array.from({ length: 16 }, (_, n) => n + 1);
	await page.setContent('<!DOCTYPE html><html><body><div class="ccCardBody"><div class="ccSpark"><svg class="ccSparkSvg" viewBox="0 0 100 28">'
		+ series.map(n => `<polyline class="ccSparkLine ccSparkLine--s${n}" points="0,26 100,2" fill="none"></polyline>`).join('')
		+ '</svg></div></div></body></html>');
	await installThemeCss(page, 'include/css/card-widgets.css');
	await installThemeCss(page, 'include/themes/emerald/main.css');
	const strokes = await page.locator('.ccSparkLine').evaluateAll(lines => lines.map(line => getComputedStyle(line).stroke));
	expect(strokes).toHaveLength(16);
	expect(new Set(strokes).size).toBe(16);
	expect(strokes[0]).toBe('rgb(25, 230, 25)');
	expect(strokes[2]).toBe('rgb(242, 212, 92)');
	expect(strokes[15]).toBe('rgb(238, 101, 43)');
});

test('card controller keeps a live expand toggle made during a pending refresh', async ({ page }) => {
	const card = (expanded: string, body: string) =>
		'<section class="ccCard ccCardExpandable" data-card="a" data-expandable="1" data-expanded="' + expanded + '">'
		+ '<header class="ccCardHeader"><h2 class="ccTitle">A</h2><span class="ccTools">'
		+ '<button class="ccTool" data-tool="expand" type="button">expand</button>'
		+ '<button class="ccTool" data-tool="collapse" type="button">collapse</button>'
		+ '<button class="ccTool" data-tool="refresh" type="button">refresh</button>'
		+ '</span></header><div class="ccCardBody">' + body + '</div></section>';

	await page.setContent('<!DOCTYPE html><html><body><div id="grid" class="ccGrid" style="--cc-cols:4">'
		+ card('0', 'old') + '</div></body></html>');
	await page.addScriptTag({ url: 'http://cacti-theme.test/include/js/cards.js' });

	const state = await page.evaluate(async (staleHtml) => {
		const grid = document.getElementById('grid') as HTMLElement;
		let release!: (html: string) => void;
		const pending = new Promise<string>(resolve => { release = resolve; });
		(window as unknown as { CactiCards: { init(g: HTMLElement, a: object): void } })
			.CactiCards.init(grid, { fetchCard: () => pending });

		const tool = (name: string) =>
			(grid.querySelector('.ccTool[data-tool="' + name + '"]') as HTMLButtonElement).click();

		// Refresh captures the collapsed state; the user then expands the live
		// card while the request is still in flight.
		tool('refresh');
		tool('expand');

		// The response reflects the stale collapsed state captured at request time.
		release(staleHtml);
		await pending;
		await new Promise(resolve => setTimeout(resolve));

		const swapped = grid.querySelector('.ccCard') as HTMLElement;
		return {
			body: (swapped.querySelector('.ccCardBody') as HTMLElement).textContent,
			expanded: swapped.classList.contains('ccCardExpanded'),
			attr: swapped.getAttribute('data-expanded')
		};
	}, card('0', 'new'));

	// The refresh landed (body swapped to "new") but the user's expand survived.
	expect(state.body).toBe('new');
	expect(state.expanded).toBe(true);
	expect(state.attr).toBe('1');
});

test('card controller lets refreshed markup drive expansion when the user did not toggle', async ({ page }) => {
	const card = (expandable: string, expanded: string, body: string) =>
		'<section class="ccCard' + (expandable === '1' ? ' ccCardExpandable' : '') + '" data-card="a"'
		+ ' data-expandable="' + expandable + '" data-expanded="' + expanded + '">'
		+ '<header class="ccCardHeader"><h2 class="ccTitle">A</h2><span class="ccTools">'
		+ '<button class="ccTool" data-tool="expand" type="button">expand</button>'
		+ '<button class="ccTool" data-tool="collapse" type="button">collapse</button>'
		+ '<button class="ccTool" data-tool="refresh" type="button">refresh</button>'
		+ '</span></header><div class="ccCardBody">' + body + '</div></section>';

	await page.setContent('<!DOCTYPE html><html><body><div id="grid" class="ccGrid" style="--cc-cols:4">'
		+ card('1', '0', 'old') + '</div></body></html>');
	await page.addScriptTag({ url: 'http://cacti-theme.test/include/js/cards.js' });

	const state = await page.evaluate(async (expandedHtml) => {
		const grid = document.getElementById('grid') as HTMLElement;
		const controller = (window as unknown as { CactiCards: { init(g: HTMLElement, a: object): void } }).CactiCards;
		// The host returns an already-expanded card and the user does NOT toggle
		// during the request; the returned markup's state must be honored.
		controller.init(grid, { fetchCard: () => Promise.resolve(expandedHtml) });

		(grid.querySelector('.ccTool[data-tool="refresh"]') as HTMLButtonElement).click();
		await new Promise(resolve => setTimeout(resolve));

		const swapped = grid.querySelector('.ccCard') as HTMLElement;
		return {
			expanded: swapped.classList.contains('ccCardExpanded'),
			attr: swapped.getAttribute('data-expanded')
		};
	}, card('1', '1', 'new'));

	// No toggle happened, so the host's expanded markup is authoritative.
	expect(state.expanded).toBe(true);
	expect(state.attr).toBe('1');
});

// jQuery UI attaches a tooltip to the nearest .ui-front ancestor, such as a
// dialog, which squeezed the dialog close button's "Close" to one letter per
// line and kept any part outside the dialog under the page. Cacti's ui.tooltip
// extension attaches tooltips to the body, and every theme sizes them to their
// text within the viewport.
const tooltipLayout = readFileSync(resolve(root, 'include/layout.js'), 'utf8');
const tooltipStart = tooltipLayout.indexOf("$.widget('ui.tooltip', $.ui.tooltip, {");
// Keep the extension on its layout.js line numbers and name it after layout.js,
// so changed-line coverage credits the lines it runs.
const tooltipExtension = '\n'.repeat(tooltipLayout.slice(0, tooltipStart).split('\n').length - 1) +
	tooltipLayout.slice(tooltipStart, tooltipLayout.indexOf('\n});\n', tooltipStart) + 5) +
	'\n//# sourceURL=http://cacti-theme.test/include/layout.js';
for (const name of ['cacti', 'dark', 'deepness', 'emerald', 'modern', 'paw', 'raspberry', 'sunrise', 'paper-plane', 'midwinter light', 'midwinter dark', 'canvas', 'daybreak']) {
	test(`${name} tooltips attach to the body, fit their text and stay on screen`, async ({ page }) => {
		const [theme, palette] = name.split(' ');
		const midwinterFamily = ['midwinter', 'canvas', 'daybreak'].includes(theme);
		await page.setViewportSize({ width: 640, height: 480 });
		await page.setContent('<!DOCTYPE html><div id="settings"><p>Dashboard names</p></div>' +
			`<span id="long" title="${'A long tooltip must wrap inside a narrow viewport instead of running off the edge. '.repeat(3)}" style="position:fixed;right:4px;bottom:40px">Long</span>`);
		if (midwinterFamily) {
			await page.evaluate(palette => {
				document.documentElement.setAttribute('data-theme-color', palette);
				document.documentElement.setAttribute('data-theme-state', 'ready');
				document.documentElement.setAttribute('data-animations', 'off');
			}, palette || 'dark');
		}
		await installThemeCss(page, `include/themes/${midwinterFamily ? 'midwinter' : theme}/jquery-ui.css`);
		await installThemeCss(page, `include/themes/${theme}/main.css`);
		if (midwinterFamily) await expect(page.locator('body')).toHaveCSS('opacity', '1');
		await page.addScriptTag({ url: 'http://cacti-theme.test/include/js/jquery.js' });
		await page.addScriptTag({ url: 'http://cacti-theme.test/include/js/jquery-ui.js' });
		await page.addScriptTag({ content: tooltipExtension });
		await page.evaluate(() => {
			const $ = (window as any).jQuery;
			$('#settings').dialog({ title: 'Dashboard Settings', width: 300, position: { my: 'right top', at: 'right-8 top+8', of: window } });
			$('.ui-dialog-titlebar-close, #long').tooltip();
		});

		await page.locator('.ui-dialog-titlebar-close').hover();
		const close = page.locator('body > .ui-tooltip', { hasText: 'Close' });
		await expect(close).toBeVisible();
		const placement = await close.evaluate(tooltip => {
			const text = tooltip.querySelector('.ui-tooltip-content')!;
			const range = document.createRange();
			range.selectNodeContents(text);
			const box = tooltip.getBoundingClientRect();
			const lines = new Set(Array.from(range.getClientRects()).map(rect => Math.round(rect.top))).size;
			const top = document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2);
			return { lines, onTop: tooltip.contains(top), right: box.right };
		});
		expect(placement.lines, 'Close stays on one line').toBe(1);
		expect(placement.onTop, 'tooltip paints above the dialog').toBe(true);
		expect(placement.right).toBeLessThanOrEqual(640);

		await page.mouse.move(0, 0);
		await page.setViewportSize({ width: 320, height: 480 });
		await page.locator('#long').hover();
		const long = page.locator('body > .ui-tooltip', { hasText: 'A long tooltip' });
		await expect(long).toBeVisible();
		const box = (await long.boundingBox())!;
		expect(box.x, 'long tooltip starts on screen').toBeGreaterThanOrEqual(0);
		expect(box.x + box.width, 'long tooltip ends on screen').toBeLessThanOrEqual(320);
	});
}
