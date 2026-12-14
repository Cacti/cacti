import { test, expect } from '@playwright/test';
import { loginFixtureUser } from './login-fixture-user';

test('SNMP search preserves its input and clear restores the seeded row', async ({ page }) => {
	await loginFixtureUser(page);
	await page.goto('/automation_snmp.php');
	const filter = page.locator('form#snmp_form');
	const option = page.getByRole('link', { name: 'Default Option Set', exact: true });
	await expect(option).toBeVisible();
	const search = 'switch & router';
	await filter.locator('[name=filter]').fill(search);
	await filter.locator('#go').click();
	await expect(option).toHaveCount(0);
	await expect(filter.locator('[name=filter]')).toHaveValue(search);
	await filter.locator('#clear').click();
	await expect(option).toBeVisible();
	await expect(filter.locator('[name=filter]')).toHaveValue('');
});
