import { readFileSync } from 'node:fs';
import { expect, test } from '@playwright/test';
import { loginFixtureUser } from './login-fixture-user';

// tests/harness/suites/browser.sh writes the list from the application's own
// page registry. Without it there is nothing to crawl.
const listPath = process.env.CACTI_CRAWL_PAGES;

// Registered files that are not pages a browser opens with a plain GET.
const notPages: Record<string, string> = {
	'logout.php': 'ends the session the rest of the crawl needs',
	'permission_denied.php': 'the denial page itself',
	'graph_realtime.php': 'answers 403 without a graph to draw',
	'spikekill.php': 'accepts POST only',
};

// Pages that fail today. Each entry is a defect to fix, not an exemption to
// keep: remove the entry with the fix so the crawl guards the page from then on.
const knownDefects: Record<string, string> = {
	'graph_image.php': '#9166: uncaught TypeError when local_graph_id is missing',
	'graph_json.php': '#9166: uncaught TypeError when local_graph_id is missing',
	'graph_xport.php': '#9166: uncaught TypeError when local_graph_id is missing',
	'package.php': '#9167: blank page and script error when no packaging key exists',
};

// PHP prints these when display_errors is on; the log check covers the rest.
const phpOutput = /(<b>(Fatal error|Parse error|Warning|Notice|Deprecated)<\/b>:|Uncaught \w*(Error|Exception)).{0,300}/s;

test('every registered page loads without errors', async ({ page }) => {
	test.skip(!listPath, 'CACTI_CRAWL_PAGES is not set; run tests/harness/suites/browser.sh');

	const pages: string[] = JSON.parse(readFileSync(listPath!, 'utf8'));
	expect(pages.length, 'the page registry is empty').toBeGreaterThan(50);
	test.setTimeout(pages.length * 20_000);

	for (const name of [...Object.keys(notPages), ...Object.keys(knownDefects)]) {
		expect.soft(pages, `${name} is listed here but is no longer a registered page`).toContain(name);
	}

	const origin = new URL(test.info().project.use.baseURL!).origin;
	let problems: string[] = [];
	page.on('pageerror', error => problems.push(`script error: ${error.message}`));
	page.on('console', message => {
		if (message.type() === 'error') {
			problems.push(`console error: ${message.text()}`);
		}
	});
	page.on('response', response => {
		if (response.url().startsWith(origin) && response.status() >= 400) {
			problems.push(`HTTP ${response.status()}: ${response.url()}`);
		}
	});

	await loginFixtureUser(page);

	for (const file of pages.filter(name => !(name in notPages) && !(name in knownDefects))) {
		await test.step(file, async () => {
			problems = [];
			await page.goto(`/${file}`, { waitUntil: 'load' });
			// Most pages fill their content with a request after load.
			await page.waitForLoadState('networkidle', { timeout: 10_000 }).catch(() => problems.push('still loading after 10 seconds'));

			const body = await page.content();
			if (phpOutput.test(body)) {
				problems.push(`PHP error in output: ${body.match(phpOutput)![0]}`);
			}
			if (await page.locator('#login_username').count()) {
				problems.push('showed the login form');
			}
			// A denial is rendered in place, at the requested address and with status 200.
			if (await page.locator('body.logoutBody').count()) {
				problems.push('permission denied');
			}

			expect.soft(problems, file).toEqual([]);
		});
	}
});
