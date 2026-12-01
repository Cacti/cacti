// Copyright (C) 2026 The Cacti Group. GPL-2.0-or-later.
import { expect } from '@playwright/test';
import { withConsole } from './live-console.mjs';

await withConsole(async page => {
	await page.goto('/host.php');
	await expect(page.locator('link[rel=stylesheet][href*="/themes/midwinter/main.css"]').first()).toBeAttached();
	const kiosk = page.getByRole('button', { name: 'Enable Kiosk Mode' });
	await kiosk.click();
	await expect(page.locator('html')).toHaveAttribute('data-kiosk-mode', 'on');
	await page.keyboard.press('Escape');
	await expect(page.locator('html')).toHaveAttribute('data-kiosk-mode', 'off');
});
