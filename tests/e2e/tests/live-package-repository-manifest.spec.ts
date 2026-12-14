import { test, expect } from '@playwright/test';
import { loginFixtureUser } from './login-fixture-user';

test('the local repository lists a package from the shipped manifest', async ({ page }) => {
	await loginFixtureUser(page);
	await page.goto('/package_import.php?package_location=1');
	await expect(page.locator('#package_location option:checked')).toHaveText('Local Packages');
	const row = page.getByRole('row').filter({ has: page.getByRole('cell', { name: 'ACME', exact: true }) });
	await expect(row).toContainText('The Cacti Group');
	await expect(row.getByRole('checkbox')).toHaveCount(1);
});
