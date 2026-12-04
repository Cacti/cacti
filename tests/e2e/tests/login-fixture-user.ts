import { expect, type Page } from '@playwright/test';

export async function loginFixtureUser(page: Page) {
	await page.goto('/');
	const login = page.locator('form#auth');
	await login.locator('#login_username').fill('ldapuser');
	await login.locator('#login_password').fill('ldap-e2e-pass');
	await login.locator('#realm').selectOption('1001');
	await Promise.all([
		page.waitForNavigation(),
		login.locator('[type=submit]').click(),
	]);
	await expect(page.locator('#login_username')).toHaveCount(0);
}
