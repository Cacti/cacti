// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
import { chromium, expect } from '@playwright/test';

export async function withConsole(check) {
	const browser = await chromium.launch({ executablePath: process.env.PLAYWRIGHT_CHROME_PATH });
	try {
		const page = await browser.newPage({ baseURL: process.env.CACTI_TEST_URL });
		await page.goto('/index.php');
		await page.locator('#login_username').fill('admin');
		await page.locator('#login_password').fill(process.env.CACTI_TEST_PASSWORD);
		await page.locator('form').filter({ has: page.locator('#login_username') }).locator('[type=submit]').click();
		await expect(page.locator('#login_username')).toHaveCount(0);
		await check(page);
	} finally {
		await browser.close();
	}
}
