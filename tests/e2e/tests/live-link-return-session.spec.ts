import { test, expect } from '@playwright/test';
import { loginFixtureUser } from './login-fixture-user';

test('a missing link reuses the local return destination from the same session', async ({ page }) => {
	await loginFixtureUser(page);
	const target = '/graphs.php?page=2';
	const first = await page.request.get('/link.php?id=0', { headers: { Referer: target }, maxRedirects: 0 });
	expect(first.status()).toBe(302);
	expect(first.headers().location).toBe(target);
	const next = await page.request.get('/link.php?id=0', { maxRedirects: 0 });
	expect(next.status()).toBe(302);
	expect(next.headers().location).toBe(target);
});
