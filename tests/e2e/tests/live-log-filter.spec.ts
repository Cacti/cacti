import { expect, test } from '@playwright/test';
import { loginFixtureUser } from './login-fixture-user';

for (const file of ['clog.php', 'clog_user.php']) {
	test(`${file} sets up its filter form without script errors`, async ({ page }) => {
		const errors: string[] = [];
		page.on('pageerror', error => errors.push(error.message));

		await loginFixtureUser(page);
		await page.goto(`/${file}`, { waitUntil: 'load' });
		await page.waitForLoadState('networkidle');

		expect(errors).toEqual([]);
		// A field named after a form method hides it from htmx.
		expect(await page.locator('form#logfile').evaluate(form => typeof (form as HTMLFormElement).matches)).toBe('function');

		await page.locator('#layout_edit').click();
		await page.locator('#rmatches').selectOption('0', { force: true });
		expect(await page.evaluate(() => (window as any).layoutFilterUrl())).toContain('rmatches=0');
		expect(errors).toEqual([]);
	});
}

test('the log search keeps or drops the matching lines', async ({ page }) => {
	await loginFixtureUser(page);

	// The login above writes this line.
	const line   = page.getByRole('cell', { name: 'AUTH LOGIN' });
	const search = encodeURIComponent('AUTH LOGIN');

	await page.goto(`/clog.php?rfilter=${search}&rmatches=1`);
	await expect(page.locator('#rmatches')).toHaveValue('1');
	await expect(line.first()).toBeVisible();

	await page.goto(`/clog.php?rfilter=${search}&rmatches=0`);
	await expect(page.locator('#rmatches')).toHaveValue('0');
	await expect(line).toHaveCount(0);
});
