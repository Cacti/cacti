import { readFile } from 'node:fs/promises';
import { test, expect } from '@playwright/test';
import { loginFixtureUser } from './login-fixture-user';

test('an operator can select, confirm and download a seeded SNMP option', async ({ page }) => {
	await loginFixtureUser(page);
	await page.goto('/automation_snmp.php');
	const list = page.locator('form#chk');
	await list.getByRole('row').filter({ hasText: 'Default Option Set' }).getByRole('checkbox').check();
	await list.locator('[name=drp_action]').selectOption({ label: 'Export' });
	await list.getByRole('button', { name: 'Go' }).click();
	const confirm = page.getByRole('button', { name: 'Continue' });
	await expect(confirm).toBeVisible();
	const [download] = await Promise.all([page.waitForEvent('download'), confirm.click()]);
	expect(await download.failure()).toBeNull();
	const file = await download.path();
	expect(file).toBeTruthy();
	const payload = JSON.parse(await readFile(file!, 'utf8'));
	expect(download.suggestedFilename()).toBe(payload.export_name);
	expect(payload.snmp.map((option: { name: string }) => option.name)).toEqual(['Default Option Set']);
});
