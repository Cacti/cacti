// Copyright (C) 2026 The Cacti Group. GPL-2.0-or-later.
import { expect } from '@playwright/test';
import { withConsole } from './live-console.mjs';

await withConsole(async page => {
	await page.goto('/user_admin.php?action=user_edit&tab=realms&id=1');
	await expect(page.locator('link[rel=stylesheet][href*="/themes/cacti/main.css"]').first()).toBeAttached();
	const permissions = page.locator('.flexContainer').filter({ has: page.locator('.flexChild') }).first();
	await expect(permissions).toBeVisible();
	await expect(permissions).toHaveCSS('display', 'flex');
	await page.setViewportSize({ width: 480, height: 800 });
	await expect(permissions).toHaveCSS('flex-wrap', 'wrap');
	await expect(permissions.locator('.flexChild').first()).toHaveCSS('min-width', '200px');
});
