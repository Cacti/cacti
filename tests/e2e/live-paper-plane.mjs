// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
import { expect } from '@playwright/test';
import { withConsole } from './live-console.mjs';

await withConsole(async page => {
	await page.goto('/index.php');
	await expect(page.locator('link[rel=stylesheet][href*="/themes/paper-plane/main.css"]')).toHaveCount(1);
	const banner = page.locator('#cactiPageHead');
	await expect(banner).toBeVisible();
	await expect(banner).toHaveCSS('background-color', 'rgb(16, 0, 0)');
	await expect(banner).toHaveCSS('box-shadow', /inset/);
});
