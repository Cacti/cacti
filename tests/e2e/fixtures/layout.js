/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
'use strict';

/*
 * Shared fixture for specs that run the real include/layout.js (or another
 * Cacti script) in a page. The scripts are added whole, from their files, so
 * a spec exercises the code Cacti ships instead of a copy cut out of it.
 *
 *   const { test, expect } = require('../fixtures/layout');
 *   test('...', async ({ cactiPage: page }) => {
 *       await page.load({ html: '<div id="x"></div>', globals: { csrfMagicToken: 't' } });
 *   });
 *
 * cactiPage is the Playwright page with a load() helper. It also collects the
 * JS and CSS coverage that tests/tools/report_changed_coverage.py reads.
 */

const base = require('@playwright/test');
const fs = require('node:fs');
const path = require('node:path');

const root = path.resolve(__dirname, '../../..');
const libraries = ['include/js/jquery.js', 'include/js/jquery-ui.js', 'include/js/jquery.tablesorter.js'];
const origin = 'http://cacti-fixture';

/*
 * Prepare a page to run the real layout.js and add page.load(). The cactiPage
 * fixture calls this; a spec that keeps its own coverage collector can call it
 * directly before its first navigation or setContent().
 */
async function installLoader(page) {
	// layout.js reloads a page whose window has no name, to give the tab one;
	// name it here so loading the script does not navigate.
	const prepare = () => {
		if (window.name === '') {
			window.name = 'cacti-fixture';
		}
	};
	await page.addInitScript(prepare);
	await page.evaluate(prepare);

	/*
	 * load() options:
	 *   url      page URL, default http://cacti-fixture/ (served from html)
	 *   html     markup to serve at url; omitted keeps the current page
	 *   globals  window properties set before any script runs
	 *   scripts  Cacti scripts, relative to the repository root, added
	 *            after the libraries; default include/layout.js
	 *   ready    true lets layout.js run cactiReady() on a complete Cacti
	 *            page; default false replaces only that start-up function
	 *            with a no-op and runs every other ready handler, such as
	 *            a page's own script
	 */
	page.load = async ({ url = origin + '/', html, globals = {}, scripts = ['include/layout.js'], ready = false } = {}) => {
		if (html !== undefined) {
			await page.route(url, route => route.fulfill({ contentType: 'text/html', body: html }));
			await page.goto(url);
		}
		// layout.js starts the whole page from a jQuery ready handler (cactiReady),
		// which needs a complete Cacti page. Hold jQuery's ready event from the
		// moment the jQuery added below is defined, so it can be released once
		// the scripts are in. A jQuery already on the page is replaced.
		await page.evaluate(values => {
			window.name = window.name || 'cacti-fixture';
			delete window.jQuery;
			delete window.$;
			Object.defineProperty(window, 'jQuery', {
				configurable: true,
				set(value) {
					Object.defineProperty(window, 'jQuery', { configurable: true, writable: true, value });
					value.holdReady(true);
					window.__cactiHeld = true;
				}
			});
			Object.assign(window, values);
		}, globals);
		for (const script of [...libraries, ...scripts]) {
			await page.addScriptTag({ path: path.join(root, script) });
		}
		await page.evaluate(keep => {
			if (!keep && typeof cactiReady === 'function') {
				window.cactiReady = () => {};
			}
			if (window.__cactiHeld) {
				window.__cactiHeld = false;
				jQuery.holdReady(false);
			}
		}, ready);
	};
}

const test = base.test.extend({
	cactiPage: async ({ page }, use, testInfo) => {
		await page.coverage.startJSCoverage({ resetOnNavigation: false });
		await page.coverage.startCSSCoverage({ resetOnNavigation: false });
		await installLoader(page);

		await use(page);

		const data = { js: await page.coverage.stopJSCoverage(), css: await page.coverage.stopCSSCoverage() };
		const file = testInfo.outputPath('changed-coverage.json');
		fs.writeFileSync(file, JSON.stringify(data));
		await testInfo.attach('changed-coverage', { path: file, contentType: 'application/json' });
	}
});

module.exports = { test, expect: base.expect, root, installLoader };
