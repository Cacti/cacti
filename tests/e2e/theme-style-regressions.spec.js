/* Cacti 1.2 theme regressions: browser parsing, computed rendering and
 * animation endpoints for every CSS rule changed by this fix. */
'use strict';

const { test, expect } = require('@playwright/test');
const path = require('node:path');
const { execFileSync } = require('node:child_process');

async function stylesheet(page, file) {
    await page.goto('/tests/e2e/theme-style-regressions.html');
    await page.evaluate(async (file) => {
        const link = document.createElement('link');
        link.rel = 'stylesheet';
        link.href = '/include/themes/' + file;
        const loaded = new Promise((resolve, reject) => {
            link.addEventListener('load', resolve, { once: true });
            link.addEventListener('error', reject, { once: true });
        });
        document.head.append(link);
        await loaded;
    }, file);
}

async function style(page, selector, property) {
    return page.locator(selector).evaluate((element, property) => getComputedStyle(element)[property], property);
}

test('installer headings and layout fit desktop and narrow screens', async ({ page }) => {
    await page.setContent('<!DOCTYPE html><h2>Prerequisites</h2><h3>Database</h3><div class="cactiInstallTable">Installer</div>');
    await page.addStyleTag({ path: path.resolve(__dirname, '../../install/install.css') });
    expect(await style(page, 'h2', 'fontSize')).toBe('20.8px');
    expect(await style(page, 'h3', 'fontSize')).toBe('19.2px');
    for (const width of [1440, 375, 320]) {
        await page.setViewportSize({ width, height: 700 });
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
    }
    await page.setViewportSize({ width: 1440, height: 700 });
    expect(await style(page, '.cactiInstallTable', 'width')).toBe('900px');
});

for (const theme of ['deepness', 'emerald', 'paper-plane', 'paw', 'sunrise']) {
    test(`${theme} graph headings use valid white text`, async ({ page }) => {
        await stylesheet(page, `${theme}/main.css`);
        expect(await style(page, '.graphSubHeaderColumn', 'color')).toBe('rgb(255, 255, 255)');
    });
}

test('Midwinter graph heading, alignment and description remain valid', async ({ page }) => {
    await stylesheet(page, 'midwinter/css/media/core.css');
    expect(await style(page, '.graphSubHeaderColumn', 'color')).toBe('rgb(255, 255, 255)');
    expect(await style(page, '.graphSubHeaderColumn', 'textAlign')).toBe('left');
    expect(await style(page, '.formFieldDescription', 'overflowWrap')).toBe('normal');
    expect(await style(page, '.formFieldDescription', 'textAlign')).toBe('left');
});

for (const theme of ['deepness', 'emerald', 'classic', 'midwinter', 'modern', 'paw']) {
    test(`${theme} retains the tree icon font with a generic fallback`, async ({ page }) => {
        await stylesheet(page, `${theme}/main.css`);
        expect(await style(page, '.jstree-ocl', 'fontFamily')).toBe('"Font Awesome 5 Free", sans-serif');
        expect(await style(page, '.jstree-ocl', 'fontWeight')).toBe('900');
    });
}

for (const theme of ['deepness', 'emerald', 'dark', 'modern', 'sunrise']) {
    test(`${theme} spinner keeps its full rotation and prefixed compatibility rules`, async ({ page }) => {
        await stylesheet(page, `${theme}/pace.css`);
        const frames = await page.evaluate(() => {
            const rules = Array.from(document.styleSheets[0].cssRules);
            const animations = rules.filter(rule => rule instanceof CSSKeyframesRule);
            const standard = animations.find(rule => rule.name === 'pace-spinner' && rule.cssText.startsWith('@keyframes'));
            return {
                frames: Array.from(standard.cssRules).map(rule => [rule.keyText, rule.style.transform]),
                prefixed: animations.filter(rule => rule.cssText.startsWith('@-webkit-keyframes')).map(rule => rule.name),
            };
        });
        expect(frames.frames).toEqual([['0%', 'rotate(0deg)'], ['100%', 'rotate(360deg)']]);
        expect(frames.prefixed).toContain('pace-spinner');
        const endpoints = await page.locator('.pace-activity').evaluate(element => {
            const animation = element.getAnimations().find(animation => animation.animationName === 'pace-spinner');
            animation.pause();
            animation.currentTime = 0;
            const first = getComputedStyle(element).transform;
            animation.currentTime = 500;
            const half = getComputedStyle(element).transform;
            return [first, half];
        });
        expect(endpoints[0]).toBe('matrix(1, 0, 0, 1, 0, 0)');
        expect(endpoints[1]).not.toBe(endpoints[0]);
    });
}

for (const theme of ['modern', 'paw']) {
    test(`${theme} login/logout cards retain gradients and a white fallback`, async ({ page }) => {
        await stylesheet(page, `${theme}/main.css`);
        for (const selector of ['.loginCenter', '.logoutCenter']) {
            expect(await style(page, selector, 'backgroundColor')).toBe('rgb(255, 255, 255)');
            expect(await style(page, selector, 'backgroundImage')).toContain('linear-gradient(');
            expect(await style(page, selector, 'borderRadius')).toBe('10px');
        }
        // Verify the no-gradient fallback, using the real rule's parsed
        // longhand. Legacy prefixed declarations remain in source.
        const fallback = await page.evaluate(() => {
            const rule = Array.from(document.styleSheets[0].cssRules).find(rule =>
                rule instanceof CSSStyleRule && rule.selectorText === '.loginCenter, .logoutCenter');
            rule.style.removeProperty('background-image');
            return getComputedStyle(document.querySelector('.loginCenter')).backgroundColor;
        });
        expect(fallback).toBe('rgb(255, 255, 255)');
    });
}

test('Modern navigation matches its hover and visited class selectors', async ({ page }) => {
    await stylesheet(page, 'modern/main.css');
    const link = page.locator('.navBarNavigation a');
    await link.hover();
    expect(await style(page, '.navBarNavigation a', 'color')).toBe('rgb(255, 255, 255)');
    const selectors = await page.evaluate(() => Array.from(document.styleSheets[0].cssRules)
        .filter(rule => rule instanceof CSSStyleRule && rule.selectorText.includes('.navBarNavigation a,'))
        .map(rule => rule.selectorText));
    expect(selectors).toContain('.navBarNavigation a, .navBarNavigation a:hover, .navBarNavigation a:visited');
});

test('Modern retains breadcrumb limits, table display and code fallback', async ({ page }) => {
    await stylesheet(page, 'modern/main.css');
    expect(await style(page, '#breadcrumbs', 'maxWidth')).toBe('60%');
    expect(await style(page, '.cactiTable', 'display')).toBe('table');
    expect(await style(page, '.code', 'fontFamily')).toBe('Consolas, "Courier New", monospace');
});

test('Classic form heading remains left aligned', async ({ page }) => {
    await stylesheet(page, 'classic/main.css');
    expect(await style(page, '.formHeader', 'textAlign')).toBe('left');
});

for (const mode of ['landscape', 'portrait']) {
    test(`Midwinter compact ${mode} TODO is a comment, without invalid CSS declarations`, async ({ page }) => {
        await stylesheet(page, `midwinter/css/media/compact-${mode}.css`);
        const properties = await page.evaluate(() => {
            const rule = Array.from(document.styleSheets[0].cssRules).find(rule =>
                rule instanceof CSSStyleRule && rule.selectorText === 'html[data-theme-mode="compact"] .cactiConsoleNavigationArea .menuitem span');
            return rule.style.cssText;
        });
        expect(properties).toBe('');
        expect(await style(page, '.menuitem span', 'display')).toBe('inline');
    });
}

// Self-contained so Playwright can evaluate it in the browser.
function textContrast(element) {
    // Computed color-mix() values can use color(srgb ...), not only rgb().
    const canvas = document.createElement('canvas');
    canvas.width = canvas.height = 1;
    const context = canvas.getContext('2d', { willReadFrequently: true });
    const rgba = (value) => {
        context.clearRect(0, 0, 1, 1);
        context.fillStyle = value;
        context.fillRect(0, 0, 1, 1);
        const pixel = context.getImageData(0, 0, 1, 1).data;
        return [pixel[0], pixel[1], pixel[2], pixel[3] / 255];
    };
    const over = (fg, bg) => bg.map((v, i) => fg[i] * fg[3] + v * (1 - fg[3]));
    let surfaces = [[255, 255, 255]];
    const ancestors = [];
    for (let e = element; e; e = e.parentElement) ancestors.unshift(e);
    for (const e of ancestors) {
        const c = rgba(getComputedStyle(e).backgroundColor);
        surfaces = surfaces.map(bg => over(c, bg));
        // Sample stops and intermediate sRGB colors; raster textures use their fallback color.
        const image = getComputedStyle(e).backgroundImage;
        if (image.startsWith('linear-gradient(') || image.startsWith('-webkit-linear-gradient(')) {
            const stops = (image.match(/rgba?\([^)]+\)/g) || []).map(rgba);
            const samples = stops.flatMap((stop, index) => index === 0 ? [stop] :
                [.25, .5, .75, 1].map(t => stop.map((v, channel) => stops[index - 1][channel] * (1 - t) + v * t)));
            surfaces = surfaces.flatMap(bg => samples.map(stop => over(stop, bg)));
        }
    }
    const lum = (c) => c.slice(0, 3).map(v => {
        v /= 255;
        return v <= .04045 ? v / 12.92 : ((v + .055) / 1.055) ** 2.4;
    }).reduce((sum, v, i) => sum + v * [.2126, .7152, .0722][i], 0);
    const color = rgba(getComputedStyle(element).color);
    return Math.min(...surfaces.map(bg => {
        const fg = lum(over(color, bg)), surface = lum(bg);
        return (Math.max(fg, surface) + .05) / (Math.min(fg, surface) + .05);
    }));
}

async function accessibilityFixture(page, theme, title = 'Status', mode = 'dark') {
    const html = JSON.parse(execFileSync(process.env.CACTI_TEST_PHP || 'php', [
        '-d', 'display_errors=stderr', path.resolve(__dirname, '../fixtures/Core/TableColumnSizing.php'),
        '{}', 'table', title, '#add',
    ], { encoding: 'utf8' })).html;
    await page.goto('/tests/e2e/theme-style-regressions.html');
    await page.setContent('<!doctype html><html data-theme-color="' + mode + '" data-theme-mode="compact" data-theme-state="ready"><body>' +
        '<main style="width:calc(100vw - 80px);margin:20px">' + html +
        '<tbody><tr class="odd tableRow"><td>router-01</td><td>Up</td></tr></tbody></table></div></main></body></html>');
    for (const file of ['include/fa/css/all.min.css', `include/themes/${theme}/jquery-ui.css`, `include/themes/${theme}/main.css`]) {
        await page.addStyleTag({ url: '/' + file });
    }
    await page.evaluate(async () => {
        await document.fonts.ready;
        await Promise.all(document.getAnimations().filter(animation => animation.animationName === 'fadeInAnimation').map(animation => animation.finished));
    });
}

const maintainedThemes = ['dark', 'deepness', 'emerald', 'modern', 'paw', 'sunrise', 'paper-plane'];
for (const theme of maintainedThemes) {
    for (const width of [320, 390, 1280]) {
        test(`${theme} native titlebars wrap without losing controls at ${width}px`, async ({ page }) => {
            await page.setViewportSize({ width, height: 800 });
            for (const title of ['Status', 'Analyze Cacti Log Details [ Warnings/Errors ]', 'A'.repeat(180)]) {
                await accessibilityFixture(page, theme, title);
                await page.locator('.cactiTableButton').evaluate(element => {
                    for (const [className, icon] of [['cactiHelp', 'fa-question-circle'], ['cactiSwitchConstraintWrapper', 'fa-expand']]) {
                        const control = element.firstElementChild.cloneNode(true);
                        control.className = className;
                        control.querySelector('a').href = '#help';
                        control.querySelector('i').className = 'fa ' + icon;
                        element.append(control);
                    }
                });
                const bounds = await page.evaluate(() => {
                    const box = selector => {
                        const r = document.querySelector(selector).getBoundingClientRect();
                        return { left: r.left, right: r.right, top: r.top, bottom: r.bottom, height: r.height };
                    };
                    const range = document.createRange();
                    range.selectNodeContents(document.querySelector('.cactiTableTitle span'));
                    return {
                        outer: box('main'), bar: box('.cactiTableTitleRow'), title: box('.cactiTableTitle'),
                        controls: box('.cactiTableButton'), table: box('table'),
                        text: [...range.getClientRects()].map(r => ({ left: r.left, right: r.right, bottom: r.bottom })),
                    };
                });
                expect(bounds.bar.right).toBeLessThanOrEqual(bounds.outer.right + 1);
                for (const child of [bounds.title, bounds.controls, ...bounds.text]) {
                    expect(child.left).toBeGreaterThanOrEqual(bounds.bar.left - 1);
                    expect(child.right).toBeLessThanOrEqual(bounds.bar.right + 1);
                    expect(child.bottom).toBeLessThanOrEqual(bounds.bar.bottom + 1);
                }
                expect(bounds.title.right).toBeLessThanOrEqual(bounds.controls.left + 1);
                expect(bounds.table.top).toBeGreaterThanOrEqual(bounds.bar.bottom - 1);
                await expect(page.locator('.cactiFilterAdd a')).toBeVisible();
                await page.locator('.cactiFilterAdd a').focus();
                await page.keyboard.press('Enter');
                await expect(page).toHaveURL(/#add$/);
                if (title === 'Status') expect(bounds.bar.height).toBeLessThan(35);
            }
        });
    }
}

for (const theme of ['dark', 'modern']) {
    for (const forcedColors of ['none', 'active']) {
        test(`${theme} keyboard focus remains visible with forced colors ${forcedColors}`, async ({ page }) => {
            await page.emulateMedia({ forcedColors });
            await accessibilityFixture(page, theme);
            await page.locator('main').evaluate(element => {
                element.innerHTML = '<a href="#next">Devices</a><label>Filter<input></label><label>State<select><option>All</option></select></label><button>Go</button>';
            });
            for (const selector of ['a', 'input', 'select', 'button']) {
                await page.keyboard.press('Tab');
                const control = page.locator('main ' + selector);
                await expect(control).toBeFocused();
                const focus = await control.evaluate(element => {
                    const css = getComputedStyle(element);
                    return { width: parseFloat(css.outlineWidth), style: css.outlineStyle, color: css.outlineColor };
                });
                expect(focus.width).toBeGreaterThanOrEqual(2);
                expect(focus.style).toBe('solid');
                expect(focus.color).not.toBe('rgba(0, 0, 0, 0)');
            }
        });
    }
}

for (const theme of ['dark', 'deepness', 'emerald', 'modern', 'paw', 'paper-plane']) {
    test(`${theme} table links remain readable through row and interaction states`, async ({ page }) => {
        await accessibilityFixture(page, theme);
        for (const row of ['odd', 'even', 'selected', 'selectable odd', 'selectable even', 'selectable selected']) {
            for (const linkClass of ['', 'linkEditMain']) {
                await page.locator('tbody').evaluate((body, { row, linkClass }) => {
                    body.innerHTML = '<tr><td>router-01</td><td><a href="#device">Open device</a></td></tr>';
                    body.firstElementChild.className = row;
                    body.querySelector('a').className = linkClass;
                }, { row, linkClass });
                const link = page.locator('tbody a');
                for (const state of ['rest', 'focus', 'row-hover', 'hover', 'active']) {
                    await page.mouse.move(0, 0);
                    await link.evaluate(element => element.blur());
                    if (state === 'focus') await link.focus();
                    if (state === 'row-hover') await page.locator('tbody td').first().hover();
                    if (state === 'hover' || state === 'active') await link.hover();
                    if (state === 'active') await page.mouse.down();
                    expect(await link.evaluate(textContrast), `${row} ${linkClass} ${state}`).toBeGreaterThanOrEqual(4.5);
                    if (theme === 'paper-plane' || (theme === 'dark' && state === 'row-hover')) {
                        expect(await page.locator('tbody td').first().evaluate(textContrast), `${row} ${state} text`).toBeGreaterThanOrEqual(4.5);
                    }
                    if (state === 'active') await page.mouse.up();
                }
            }
        }
    });
}

test('Deepness status messages remain readable on normal, selected and hovered rows', async ({ page }) => {
    await accessibilityFixture(page, 'deepness');
    const statuses = ['badpassword', 'notAssociated', 'running', 'newObject', 'updateObject', 'unmetDependency',
        'foundDependency', 'failed', 'accessRestricted', 'accessRestrictedItem', 'deviceDown', 'deviceUnknown',
        'deviceError', 'deviceWarning', 'deviceAlert', 'textError', 'txtErrorText'];
    for (const row of ['odd', 'even', 'selected', 'selectable odd']) {
        await page.locator('tbody').evaluate((body, { row, statuses }) => {
            body.innerHTML = '<tr><td></td></tr>';
            body.firstElementChild.className = row;
            for (const status of statuses) {
                const span = document.createElement('span');
                span.className = status;
                span.textContent = status + ' ';
                body.querySelector('td').append(span);
            }
        }, { row, statuses });
        if (row.startsWith('selectable')) await page.locator('td').hover();
        for (const status of statuses) {
            expect(await page.locator('tbody .' + status).evaluate(textContrast), `${row} ${status}`).toBeGreaterThanOrEqual(4.5);
        }
    }
});

for (const theme of ['classic', ...maintainedThemes, 'midwinter']) {
    test(`${theme} native short titles and jQuery UI details remain usable`, async ({ page }, info) => {
        await page.setViewportSize({ width: 390, height: 800 });
        await accessibilityFixture(page, theme);
        await page.addScriptTag({ url: '/include/js/jquery.js' });
        await page.addScriptTag({ url: '/include/js/jquery-ui.js' });
        await page.evaluate(() => {
            const details = document.createElement('div');
            details.id = 'details';
            details.innerHTML = document.querySelector('main').innerHTML.replaceAll('monitor1', 'details1');
            document.body.append(details);
            window.jQuery(details).dialog({ title: 'Poller details', modal: true, width: 300,
                buttons: [{ text: 'Close', click() { window.jQuery(this).dialog('destroy'); } }] });
        });
        await expect(page.getByRole('dialog')).toBeVisible();
        await expect(page.locator('#details .cactiFilterAdd a')).toBeVisible();
        const bounds = await page.locator('#details').evaluate(element => {
            const dialog = element.getBoundingClientRect();
            const controls = element.querySelector('.cactiTableButton').getBoundingClientRect();
            return { right: dialog.right, controlsRight: controls.right };
        });
        expect(bounds.controlsRight).toBeLessThanOrEqual(bounds.right + 1);
        await page.screenshot({ path: info.outputPath(`${theme}-details.png`) });
        await page.getByRole('button', { name: 'Close', exact: true }).last().click();
        await expect(page.getByRole('dialog')).toHaveCount(0);
    });
}

test('Modern title gradients, active controls and navigation retain text contrast', async ({ page }) => {
    await accessibilityFixture(page, 'modern');
    expect(await page.locator('.cactiTableTitle span').evaluate(textContrast)).toBeGreaterThanOrEqual(4.5);
    await page.locator('main').evaluate(element => {
        element.insertAdjacentHTML('beforeend', '<ul id="nav"><li><a class="active pic" href="#devices">Devices</a></li></ul>' +
            '<button class="ui-button ui-state-active">Active</button>');
    });
    for (const selector of ['#nav a', '.ui-state-active']) {
        for (const state of ['rest', 'focus', 'hover']) {
            await page.mouse.move(0, 0);
            const element = page.locator(selector);
            if (state === 'focus') await element.focus();
            if (state === 'hover') await element.hover();
            expect(await element.evaluate(textContrast), `${selector} ${state}`).toBeGreaterThanOrEqual(4.5);
        }
    }
});

test('Paw selected tabs retain text contrast', async ({ page }) => {
    await accessibilityFixture(page, 'paw');
    await page.locator('main').evaluate(element => {
        element.innerHTML = '<div class="tabs"><nav><a class="selected" href="#devices">Devices</a></nav></div>';
    });
    expect(await page.locator('.selected').evaluate(textContrast)).toBeGreaterThanOrEqual(4.5);
});

test('Paper Plane table headings and white dialog links retain text contrast', async ({ page }) => {
    await accessibilityFixture(page, 'paper-plane');
    await page.locator('table').evaluate(element => {
        element.insertAdjacentHTML('afterbegin', '<thead><tr class="tableHeader"><th>Device</th></tr></thead>');
    });
    expect(await page.locator('th').evaluate(textContrast)).toBeGreaterThanOrEqual(4.5);
    await page.locator('main').evaluate(element => {
        element.innerHTML = '<div class="ui-widget-content"><a href="#device">Device</a> <a class="linkEditMain" href="#edit">Edit</a></div>';
    });
    for (const link of await page.locator('.ui-widget-content a').all()) {
        for (const state of ['rest', 'focus', 'hover', 'active']) {
            await page.mouse.move(0, 0);
            await link.evaluate(element => element.blur());
            if (state === 'focus') await link.focus();
            if (state === 'hover' || state === 'active') await link.hover();
            if (state === 'active') await page.mouse.down();
            expect(await link.evaluate(textContrast), state).toBeGreaterThanOrEqual(4.5);
            if (state === 'active') await page.mouse.up();
        }
    }
});

for (const mode of ['dark', 'light']) {
    test(`Midwinter ${mode} details title and affected row states remain readable`, async ({ page }) => {
        await page.setViewportSize({ width: 320, height: 800 });
        await accessibilityFixture(page, 'midwinter', 'Analyze Cacti Log Details [ Warnings/Errors ]', mode);
        const layout = await page.evaluate(() => {
            const bar = document.querySelector('.cactiTableTitleRow').getBoundingClientRect();
            const title = document.querySelector('.cactiTableTitle').getBoundingClientRect();
            const controls = document.querySelector('.cactiTableButton').getBoundingClientRect();
            return { barRight: bar.right, titleRight: title.right, controlsLeft: controls.left,
                controlsRight: controls.right, barBottom: bar.bottom, controlsBottom: controls.bottom };
        });
        expect(layout.titleRight).toBeLessThanOrEqual(layout.controlsLeft + 1);
        expect(layout.controlsRight).toBeLessThanOrEqual(layout.barRight + 1);
        expect(layout.controlsBottom).toBeLessThanOrEqual(layout.barBottom + 1);
        expect(await page.locator('.cactiTableTitle span').evaluate(textContrast)).toBeGreaterThanOrEqual(4.5);
        await expect(page.locator('.cactiTableTitle')).toHaveCSS('text-overflow', 'ellipsis');
        for (const row of ['odd', 'even', 'selected', 'selectable odd', 'selectable selected']) {
            await page.locator('tbody').evaluate((body, row) => {
                body.innerHTML = '<tr><td>router-01</td><td><a href="#device" class="linkEditMain">Open device</a></td></tr>';
                body.firstElementChild.className = row + ' tableRow';
            }, row);
            // Unselected resting links retain the maintenance palette; this backport
            // changes selected rows and hover colors, not the full light palette.
            const states = row.includes('selected') ? ['rest', 'focus', 'hover', 'active'] : ['hover', 'active'];
            for (const state of states) {
                await page.mouse.move(0, 0);
                const link = page.locator('tbody a');
                await link.evaluate(element => element.blur());
                if (state === 'focus') await link.focus();
                if (state === 'hover' || state === 'active') await link.hover();
                if (state === 'active') await page.mouse.down();
                expect(await link.evaluate(textContrast), `${row} ${state}`).toBeGreaterThanOrEqual(4.5);
                if (row.includes('selected') || (row.includes('selectable') && state === 'hover')) {
                    expect(await page.locator('tbody td').first().evaluate(textContrast), `${row} ${state} text`).toBeGreaterThanOrEqual(4.5);
                }
                if (state === 'active') await page.mouse.up();
            }
        }
    });
}

for (const theme of maintainedThemes) {
    test(`${theme} preserves standalone debug and permissions title layouts`, async ({ page }) => {
        await accessibilityFixture(page, theme);
        await page.locator('.cactiTableTitleRow').evaluate(element => element.className = '');
        await expect(page.locator('.cactiTableTitle')).toHaveCSS('float', 'left');
        await expect(page.locator('.cactiTableButton')).toHaveCSS('float', 'right');
        const widths = await page.locator('.cactiTableTitle').evaluate(element => ({
            title: element.getBoundingClientRect().width,
            parent: element.parentElement.getBoundingClientRect().width,
        }));
        expect(widths.title / widths.parent).toBeGreaterThan(0.69);
        expect(widths.title / widths.parent).toBeLessThan(0.73);
    });
}

for (const [theme, rgb] of [
    ['classic', 'rgb(0, 67, 140)'],
    ['paper-plane', 'rgb(92, 184, 92)'],
    ['paw', 'rgb(63, 117, 162)'],
]) {
    test(`${theme} pace progress bar parses box-shadow and opacity`, async ({ page }) => {
        await page.goto('/tests/e2e/theme-style-regressions.html');
        await page.setContent('<!doctype html><head><style>.pace .pace-progress-inner { opacity: 0.2; }</style></head>' +
            '<body><div class="pace"><div class="pace-progress"><div class="pace-progress-inner"></div></div></div></body>');
        await page.addStyleTag({ url: `/include/themes/${theme}/pace.css` });
        expect(await style(page, '.pace-progress-inner', 'boxShadow')).toContain(rgb);
        expect(await style(page, '.pace-progress-inner', 'opacity')).toBe('1');
    });
}

test('Dark deviceUnknown, deviceError and moveArrow rules parse and stay readable', async ({ page }) => {
    await accessibilityFixture(page, 'dark');
    await page.locator('tbody').evaluate(body => {
        body.innerHTML =
            '<tr class="odd tableRow"><td><span class="deviceUnknown">Unknown</span></td><td><span class="deviceError">Error</span></td></tr>' +
            '<tr class="even tableRow"><td><span class="deviceUnknown">Unknown</span></td><td><span class="deviceError">Error</span></td></tr>';
    });
    for (const row of ['odd', 'even']) {
        const unknown = page.locator(`tbody tr.${row} .deviceUnknown`);
        const error = page.locator(`tbody tr.${row} .deviceError`);
        await expect(unknown).toHaveCSS('color', 'rgb(116, 180, 226)');
        await expect(error).toHaveCSS('color', 'rgb(207, 143, 214)');
        expect(await unknown.evaluate(textContrast), `dark ${row} .deviceUnknown`).toBeGreaterThanOrEqual(4.5);
        expect(await error.evaluate(textContrast), `dark ${row} .deviceError`).toBeGreaterThanOrEqual(4.5);
    }
    await page.locator('main').evaluate(element => {
        element.insertAdjacentHTML('beforeend', '<a class="moveArrow" href="#move" style="width: 40px">Move</a>');
    });
    const moveWidth = parseFloat(await style(page, '.moveArrow', 'width'));
    expect(moveWidth).toBeGreaterThan(11);
    expect(moveWidth).toBeLessThan(12.5);
    const widthPriority = await page.evaluate(() => {
        for (const sheet of Array.from(document.styleSheets)) {
            if (!sheet.href || !sheet.href.endsWith('/dark/main.css')) continue;
            for (const rule of Array.from(sheet.cssRules)) {
                if (rule instanceof CSSStyleRule && rule.selectorText === '.moveArrow') {
                    return rule.style.getPropertyPriority('width');
                }
            }
        }
        return '';
    });
    expect(widthPriority).toBe('important');
});

test('Paper Plane header and footer retain box-shadow, background color and gradient', async ({ page }) => {
    await page.goto('/tests/e2e/theme-style-regressions.html');
    await page.setContent('<!doctype html><body><div class="cactiPageHead"></div><div class="cactiPageBottom"></div></body>');
    await page.addStyleTag({ url: '/include/themes/paper-plane/main.css' });
    for (const selector of ['.cactiPageHead', '.cactiPageBottom']) {
        expect(await style(page, selector, 'boxShadow'), selector).not.toBe('none');
        expect(await style(page, selector, 'backgroundColor'), selector).toBe('rgb(16, 0, 0)');
        expect(await style(page, selector, 'backgroundImage'), selector).toContain('linear-gradient(');
    }
});

test('Sunrise header declarations and unknown device status color stay valid and readable', async ({ page }) => {
    await page.goto('/tests/e2e/theme-style-regressions.html');
    await page.setContent('<!doctype html><body>' +
        '<div class="cactiPageHead"></div>' +
        '<div id="sunrise-surface" style="background-color:#04335b"><span class="deviceUnknown">Unknown</span></div>' +
        '</body>');
    await page.addStyleTag({ url: '/include/themes/sunrise/main.css' });
    expect(await style(page, '.cactiPageHead', 'boxShadow')).not.toBe('none');
    expect(await style(page, '.cactiPageHead', 'backgroundColor')).toBe('rgb(0, 0, 0)');
    expect(await style(page, '.cactiPageHead', 'backgroundImage')).toContain('linear-gradient(');
    const unknown = page.locator('#sunrise-surface .deviceUnknown');
    await expect(unknown).toHaveCSS('color', 'rgb(143, 182, 232)');
    expect(await unknown.evaluate(textContrast)).toBeGreaterThanOrEqual(4.5);
});

test('Midwinter fade-in fallback, checkbox focus-visible ring, unknown status contrast and zoom tooltip', async ({ page }) => {
    const failedThemeRequests = [];
    page.on('response', response => {
        if (response.url().includes('/include/themes/midwinter/') && response.status() >= 400) {
            failedThemeRequests.push(`${response.status()} ${response.url()}`);
        }
    });

    await page.goto('/tests/e2e/theme-style-regressions.html');
    await page.setContent('<!doctype html><html data-theme-color="dark" data-theme-mode="compact"><body>' +
        '<div id="cactiContent"><div id="main">' +
        '<button id="before-cb" type="button">Before</button>' +
        '<input id="mw-checkbox" type="checkbox"><label id="mw-label" for="mw-checkbox">Enable</label>' +
        '<span class="deviceUnknown">Unknown</span>' +
        '<div class="zoom-marker-tooltip" style="display:block"><span class="zoom-marker-tooltip-value">12:00</span></div>' +
        '</div></div></body></html>');
    await page.addStyleTag({ url: '/include/themes/midwinter/main.css' });
    await page.addStyleTag({ url: '/include/themes/midwinter/jquery.zoom.css' });

    expect(failedThemeRequests).toEqual([]);

    // No-script fallback before data-theme-state="ready" is set.
    expect(await style(page, 'body', 'animationName')).toBe('fadeInAnimation');
    expect(await style(page, 'body', 'animationDelay')).toBe('3s');
    expect(await style(page, 'body', 'animationFillMode')).toBe('forwards');

    // @keyframes fadeInAnimation has no 50% opacity-0 hold.
    const keyframeStops = await page.evaluate(() => {
        const stops = [];
        const walk = (sheet) => {
            for (const rule of Array.from(sheet.cssRules)) {
                if (rule instanceof CSSImportRule && rule.styleSheet) {
                    walk(rule.styleSheet);
                } else if (rule instanceof CSSKeyframesRule && rule.name === 'fadeInAnimation') {
                    for (const frame of Array.from(rule.cssRules)) {
                        stops.push([frame.keyText, frame.style.opacity]);
                    }
                }
            }
        };
        for (const sheet of Array.from(document.styleSheets)) walk(sheet);
        return stops;
    });
    expect(keyframeStops).toEqual([['0%', '0'], ['100%', '1']]);

    // Ready state switches to fast 0.2s fade-in and reveals the page.
    await page.evaluate(() => {
        document.documentElement.setAttribute('data-theme-state', 'ready');
    });
    await expect(page.locator('body')).toHaveCSS('animation-duration', '0.2s');
    await expect(page.locator('body')).toHaveCSS('opacity', '1');

    // Dark surface uses readable #8fb6e8; light surface keeps #0000ff.
    const unknown = page.locator('.deviceUnknown');
    await expect(unknown).toHaveCSS('color', 'rgb(143, 182, 232)');
    expect(await unknown.evaluate(textContrast), 'midwinter dark .deviceUnknown').toBeGreaterThanOrEqual(4.5);

    await page.evaluate(() => document.documentElement.setAttribute('data-theme-color', 'light'));
    await expect(unknown).toHaveCSS('color', 'rgb(0, 0, 255)');
    expect(await unknown.evaluate(textContrast), 'midwinter light .deviceUnknown').toBeGreaterThanOrEqual(4.5);
    await page.evaluate(() => document.documentElement.setAttribute('data-theme-color', 'dark'));

    // Keyboard focus on the visually hidden checkbox outlines label::before.
    await page.locator('#before-cb').focus();
    await page.keyboard.press('Tab');
    await expect(page.locator('#mw-checkbox')).toBeFocused();
    const checkboxOutline = await page.locator('#mw-label').evaluate(label => {
        const pseudo = getComputedStyle(label, '::before');
        return { style: pseudo.outlineStyle, width: pseudo.outlineWidth };
    });
    expect(checkboxOutline).toEqual({ style: 'solid', width: '2px' });

    // jquery.zoom.css tooltip parses both padding and border after missing semicolon fix.
    expect(await style(page, '.zoom-marker-tooltip-value', 'paddingTop')).toBe('6px');
    expect(await style(page, '.zoom-marker-tooltip-value', 'paddingLeft')).toBe('6px');
    expect(await style(page, '.zoom-marker-tooltip-value', 'borderTopWidth')).toBe('1px');
    expect(await style(page, '.zoom-marker-tooltip-value', 'borderTopStyle')).toBe('solid');
    expect(await style(page, '.zoom-marker-tooltip-value', 'borderRadius')).toBe('4px');
});

test('Midwinter print stylesheet releases viewport-height constraints and hides navigation chrome', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 600 });
    await page.goto('/tests/e2e/theme-style-regressions.html');
    await page.setContent('<!doctype html><html data-theme-color="dark" data-theme-mode="compact"><body>' +
        '<div id="cactiPageHead">Header</div>' +
        '<div id="breadCrumbBar">Breadcrumbs</div>' +
        '<div id="navigation">Navigation</div>' +
        '<div class="cactiShadow">Shadow</div>' +
        '<div id="cactiContent" class="cactiContent" style="height:500px;max-height:500px;overflow:hidden">' +
        '<div id="navigation_right"><div id="main"><div style="height:1600px">Tall report</div></div></div>' +
        '</div>' +
        '<div id="cactiPageBottom">Footer</div>' +
        '</body></html>');
    await page.addStyleTag({ url: '/include/themes/midwinter/main.css' });

    await page.emulateMedia({ media: 'print' });

    await expect(page.locator('body')).toHaveCSS('background-color', 'rgb(255, 255, 255)');
    await expect(page.locator('body')).toHaveCSS('color', 'rgb(17, 17, 17)');
    await expect(page.locator('body')).toHaveCSS('opacity', '1');
    await expect(page.locator('body')).toHaveCSS('animation-name', 'none');

    for (const selector of ['html', 'body', '#cactiContent', '#navigation_right', '#main']) {
        expect(await style(page, selector, 'overflow'), `${selector} overflow`).toBe('visible');
        expect(await style(page, selector, 'maxHeight'), `${selector} maxHeight`).toBe('none');
    }

    const contentHeight = await page.locator('#cactiContent').evaluate(element => element.getBoundingClientRect().height);
    expect(contentHeight).toBeGreaterThanOrEqual(1600);

    for (const selector of ['#cactiPageHead', '#breadCrumbBar', '#navigation', '.cactiShadow', '#cactiPageBottom']) {
        expect(await style(page, selector, 'display'), `${selector} display`).toBe('none');
    }
});

// display_new_graphs() marks the Matching Objects a graph rule would graph with
// .newObject, the class the import previews use for objects a run will create.
// Each theme colours it; selected and hovered rows hand their own text colour down.
const newObjectColors = {
    classic: 'rgb(0, 0, 255)', dark: 'rgb(255, 255, 0)', deepness: 'rgb(143, 182, 232)', emerald: 'rgb(143, 182, 232)',
    modern: 'rgb(0, 0, 255)', paw: 'rgb(0, 0, 255)', 'paper-plane': 'rgb(0, 0, 255)', sunrise: 'rgb(143, 182, 232)',
    'midwinter light': 'rgb(0, 0, 255)', 'midwinter dark': 'rgb(143, 182, 232)',
};
for (const name of Object.keys(newObjectColors)) {
    test(`${name} matching object highlighting keeps its theme colour and stays readable on every row`, async ({ page }) => {
        const [theme, mode] = name.split(' ');
        await accessibilityFixture(page, theme, 'Matching Objects', mode || 'dark');
        for (const row of ['odd', 'even', 'selectable odd', 'selectable even', 'selected', 'selectable selected']) {
            await page.locator('tbody').evaluate((body, row) => {
                body.innerHTML = '<tr><td><span class="newObject">ether1</span></td><td>enp1s0</td></tr>';
                body.firstElementChild.className = row + ' tableRow';
            }, row);
            const span = page.locator('tbody .newObject');
            await page.mouse.move(0, 0);
            if (!row.includes('selected')) await expect(span, row).toHaveCSS('color', newObjectColors[name]);
            for (const state of ['rest', 'row-hover']) {
                await page.mouse.move(0, 0);
                if (state === 'row-hover') await page.locator('tbody td').last().hover();
                expect(await span.evaluate(textContrast), `${row} ${state}`).toBeGreaterThanOrEqual(4.5);
            }
        }
    });
}

// Without a format file reports_generate_html() previews the report on its own
// light page and sets the text colour with it, so no theme text colour lands on it.
for (const name of ['classic', ...maintainedThemes, 'midwinter light', 'midwinter dark']) {
    test(`${name} report preview heading stays readable`, async ({ page }) => {
        const [theme, mode] = name.split(' ');
        await accessibilityFixture(page, theme, 'Report Preview', mode || 'dark');
        await page.locator('main').evaluate(main => {
            main.insertAdjacentHTML('beforeend', "<table class='report_table' style='background-color:#F9F9F9;color:#000000;'><tr class='title_row'>" +
                "<td class='title' style='text-align:left;font-size:16pt;'><h3 id='report-title'>Daily Network Report</h3></td></tr><tr class='text_row'>" +
                "<td style='text-align:center;font-size: 10pt;' class='text'>Device: Adams NAS</td></tr></table>");
        });
        for (const selector of ['#report-title', '.report_table .text']) {
            expect(await page.locator(selector).evaluate(textContrast), selector).toBeGreaterThanOrEqual(4.5);
        }
    });
}

// Both leave room for the absolutely positioned sort arrow, so right-aligned titles do not run into it.
for (const [theme, padding] of [['deepness', '16px'], ['emerald', '16px']]) {
    test(`${theme} sortable table headers pad their label once`, async ({ page }) => {
        await stylesheet(page, `${theme}/main.css`);
        await page.locator('body').evaluate(body => body.insertAdjacentHTML('beforeend',
            '<table class="cactiTable"><thead><tr class="tableHeader"><th class="sortable left">' +
            '<div class="sortinfo"><div class="textSubHeaderDark">User ID<i class="fa fa-sort"></i></div></div></th></tr></thead></table>'));
        expect(await style(page, '.sortinfo', 'paddingRight')).toBe(padding);
        expect(await style(page, '.sortinfo .textSubHeaderDark', 'paddingRight')).toBe('0px');
    });
}

// Loads a theme stylesheet ahead of main.css, the order lib/html.php uses.
async function themeSheetBeforeMain(page, file) {
    await page.evaluate(async (href) => {
        const link = document.createElement('link');
        link.rel = 'stylesheet';
        link.href = href;
        const loaded = new Promise((resolve, reject) => {
            link.addEventListener('load', resolve, { once: true });
            link.addEventListener('error', reject, { once: true });
        });
        Array.from(document.querySelectorAll('link')).find(main => main.href.endsWith('/main.css')).before(link);
        await loaded;
    }, '/include/themes/' + file);
}

test('midwinter light buttons, inputs, links, pager and selected tree node stay readable', async ({ page }) => {
    await accessibilityFixture(page, 'midwinter', 'Devices', 'light');
    await themeSheetBeforeMain(page, 'midwinter/default/style.css');
    await page.locator('main').evaluate(main => main.insertAdjacentHTML('beforeend',
        '<input id="go" type="button" class="ui-button ui-corner-all ui-widget" value="Go">' +
        '<input id="filter" type="text" class="ui-state-default ui-corner-all" value="router">' +
        '<a id="edit" class="linkEditMain" href="#edit">router-01</a>' +
        '<div class="tabs"><nav><ul><li><a id="tab" href="#general">General</a></li></ul></nav></div>' +
        '<div class="ui-dialog ui-widget ui-widget-content"><div class="ui-dialog-titlebar ui-widget-header">' +
        '<span id="dialog-title" class="ui-dialog-title">Action failed</span></div></div>' +
        '<ul class="pagination"><li><a id="page" class="active" href="#page1">1</a></li></ul>' +
        '<div class="cactiTreeNavigationArea" style="display:block"><div class="jstree jstree-default"><ul class="jstree-wholerow-ul jstree-container-ul">' +
        '<li class="jstree-node"><div class="jstree-wholerow jstree-wholerow-clicked"></div>' +
        '<a id="clicked" class="jstree-anchor jstree-clicked deviceUp" href="#n1">Local Linux Machine</a></li>' +
        '<li class="jstree-node"><a id="up" class="jstree-anchor deviceUp" href="#n2">r2L_dev1</a></li></ul></div></div>'));
    for (const selector of ['#go', '#filter', '#edit', '#tab', '#dialog-title', '#page', '#clicked', '#up']) {
        expect(await page.locator(selector).evaluate(textContrast), selector).toBeGreaterThanOrEqual(4.5);
    }
});

for (const theme of ['classic', 'paper-plane']) {
    test(`${theme} date picker days keep their own background over .ui-state-default`, async ({ page }) => {
        await accessibilityFixture(page, theme, 'Graph Filters');
        await themeSheetBeforeMain(page, `${theme}/jquery.timepicker.css`);
        await page.locator('main').evaluate(main => main.insertAdjacentHTML('beforeend',
            '<div class="ui-datepicker ui-widget ui-widget-content"><table class="ui-datepicker-calendar"><tbody><tr>' +
            '<td><a id="day" class="ui-state-default" href="#d11">11</a></td>' +
            '<td class="ui-datepicker-current-day"><a id="active" class="ui-state-default ui-state-active" href="#d12">12</a></td>' +
            '<td class="ui-datepicker-today"><a id="today" class="ui-state-default ui-state-highlight" href="#d13">13</a></td>' +
            '</tr></tbody></table></div>'));
        for (const selector of ['#day', '#active', '#today']) {
            expect(await page.locator(selector).evaluate(textContrast), selector).toBeGreaterThanOrEqual(4.5);
        }
    });
}

for (const theme of ['classic', 'modern', 'paw']) {
    test(`${theme} up device tree nodes stay readable`, async ({ page }) => {
        await accessibilityFixture(page, theme, 'Tree');
        await themeSheetBeforeMain(page, `${theme}/default/style.css`);
        await page.locator('main').evaluate(main => main.insertAdjacentHTML('beforeend',
            '<div class="cactiTreeNavigationArea"><div class="jstree jstree-default"><ul class="jstree-wholerow-ul jstree-container-ul">' +
            '<li class="jstree-node"><a id="up" class="jstree-anchor deviceUp" href="#n1">r2L_dev1</a></li>' +
            '<li class="jstree-node"><div class="jstree-wholerow jstree-wholerow-clicked"></div>' +
            '<a id="clicked" class="jstree-anchor jstree-clicked deviceUp" href="#n2">Local Linux Machine</a></li></ul></div></div>'));
        expect(await page.locator('#up').evaluate(textContrast)).toBeGreaterThanOrEqual(4.5);
        if (theme === 'paw') {
            // the selected node's text sits on the blue whole-row highlight
            await expect(page.locator('#clicked')).toHaveCSS('color', 'rgb(255, 255, 255)');
        }
    });
}

test('linklight graph template item groups keep dark rows under light text', async ({ page }) => {
    await accessibilityFixture(page, 'linklight', 'Graph Template Items');
    await page.locator('tbody').evaluate(body => {
        body.innerHTML = '<tr class="tableRowGraph bold graphItem"><td><a id="item1" class="linkEditMain" href="#i1">Item # 1</a></td>' +
            '<td id="source1">Inbound</td></tr><tr class="tableRowGraph bold graphItemAlternate">' +
            '<td><a id="item2" class="linkEditMain" href="#i2">Item # 2</a></td><td id="source2">Outbound</td></tr>';
    });
    for (const selector of ['#item1', '#source1', '#item2', '#source2']) {
        expect(await page.locator(selector).evaluate(textContrast), selector).toBeGreaterThanOrEqual(4.5);
    }
});

for (const theme of ['classic', 'dark', 'deepness', 'emerald', 'modern', 'paper-plane', 'paw', 'sunrise']) {
    test(`${theme} wraps a long submenu label inside the console menu`, async ({ page }) => {
        await stylesheet(page, `${theme}/main.css`);
        await page.locator('body').evaluate(body => body.insertAdjacentHTML('beforeend',
            '<div id="navigation" style="width:100px;overflow:hidden"><ul style="margin:0;padding:0"><li class="menuitem">' +
            '<a class="menu_parent" href="#"><i class="menu_glyph fa fa-database"></i><span>Data Collection</span></a>' +
            '<ul style="margin:0;padding:0"><li><a id="longItem" class="pic" href="#">Programme zur Datenabfrage</a></li></ul></li></ul></div>'));
        const label = await page.locator('#longItem').evaluate(a => {
            const text = document.createRange();
            text.selectNodeContents(a);
            const lines = new Set(Array.from(text.getClientRects(), rect => Math.round(rect.top)));
            return { lines: lines.size, right: text.getBoundingClientRect().right, edge: document.getElementById('navigation').getBoundingClientRect().right };
        });
        expect(label.lines).toBeGreaterThan(1);
        expect(label.right).toBeLessThanOrEqual(label.edge + 0.5);
    });
}
