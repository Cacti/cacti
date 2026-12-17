import { test, expect } from '@playwright/test';

// The stack serves the checkout with Apache, so these requests run the shipped .htaccess files.
for (const path of [
	'build/sync-js.mjs',
	'cli/md5sum.php',
	'formats/default.format',
	'lib/functions.php',
	'misc/fail2ban/cacti.conf',
	'resource/snmp_queries/interface.xml',
	'service/cactid.service',
]) {
	test(`${path} is not served`, async ({ request }) => {
		expect((await request.get(`/${path}`, { maxRedirects: 0 })).status()).toBe(403);
	});
}

for (const path of [
	'include/layout.js',
	'include/themes/modern/main.css',
	'include/vendor/lipis/flag-icons/css/flag-icons.css',
	'include/vendor/lipis/flag-icons/flags/4x3/us.svg',
	'images/cacti_logo.svg',
	'install/install.js',
	'index.php',
]) {
	test(`${path} is served`, async ({ request }) => {
		expect((await request.get(`/${path}`)).status()).toBe(200);
	});
}

test('a CSP report still reaches its endpoint in lib', async ({ request }) => {
	// 405 is the endpoint's own answer to a GET; Apache would answer 403.
	expect((await request.get('/csp_report.php', { maxRedirects: 0 })).status()).toBe(405);
});
