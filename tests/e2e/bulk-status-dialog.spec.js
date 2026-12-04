/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
'use strict';

const { test, expect } = require('@playwright/test');

for (const [theme, width, height] of [
    ['classic', 640, 360], ['dark', 375, 667], ['deepness', 1280, 800],
    ['midwinter', 375, 667], ['modern', 1280, 800], ['paper-plane', 640, 360],
    ['paw', 1280, 800], ['sunrise', 375, 667],
]) {
    test(`${theme} keeps the bulk status list scrollable and its buttons on screen`, async ({ page }) => {
        await page.setViewportSize({ width, height });
        await page.route('**/bulk-status-fixture', route => route.fulfill({
            contentType: 'text/html',
            body: `<!doctype html><meta charset="utf-8">
                <link rel="stylesheet" href="/include/themes/${theme}/jquery-ui.css">
                <link rel="stylesheet" href="/include/themes/${theme}/main.css">
                <script src="/include/js/jquery.js"></script>
                <script>jQuery.holdReady(true);</script>
                <script src="/include/js/jquery-ui.js"></script>
                <script src="/include/js/jquery.tablesorter.js"></script>
                <script src="/include/js/purify.js"></script>
                <script src="/include/layout.js"></script><body></body>`
        }));
        await page.goto('/bulk-status-fixture');
        await page.evaluate(() => {
            window.sessionMessageTitle = 'Operation successful';
            window.sessionMessageSave = 'Details are below.';
            window.sessionMessageOk = 'OK';
            window.sessionMessagePause = 'Pause';
            const devices = Array.from({ length: 80 }, (_, i) =>
                '<span class="deviceUp">Applied thresholds to device ' + i + '</span>');
            devices[0] = '<span class="deviceUp">' + 'a'.repeat(240) + '</span>';
            sessionMessage = { level: MESSAGE_LEVEL_INFO, message: devices.join('<br>') };
            displayMessages();
        });

        const dialog = page.getByRole('dialog');
        const list = page.locator('#messageContainer');
        const button = page.locator('#btnSessionMessageOk');
        const bounds = await dialog.boundingBox();
        expect(bounds.y).toBeGreaterThanOrEqual(0);
        expect(bounds.y + bounds.height).toBeLessThanOrEqual(height);
        expect(await list.evaluate(el => el.scrollWidth <= el.clientWidth)).toBe(true);
        expect(await list.evaluate(el => el.scrollHeight > el.clientHeight)).toBe(true);
        const device = list.getByText('Applied thresholds to device 1', { exact: true });
        expect(await device.evaluate(el => el.getClientRects().length)).toBe(1);
        await page.locator('#btnSessionMessagePause').click();
        await page.setViewportSize({ width: height, height: width });
        await expect.poll(async () => {
            const box = await dialog.boundingBox();
            return box.y >= 0 && box.x >= 0 && box.y + box.height <= width && box.x + box.width <= height;
        }).toBe(true);
        await list.evaluate(el => { el.scrollTop = el.scrollHeight; });
        const bottom = await list.locator('span').last().boundingBox();
        expect(bottom.y + bottom.height).toBeLessThanOrEqual(width);
        await expect(list.locator('span').last()).toBeInViewport();
        await button.click();
        await expect(dialog).toBeHidden();
    });
}
