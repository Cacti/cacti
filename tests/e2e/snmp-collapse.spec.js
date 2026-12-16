/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */
'use strict';

const { test, expect } = require('@playwright/test');

test('a collapsed SNMP section stays hidden after the device form reloads (#9827)', async ({ page }) => {
    await page.route('**/snmp-fixture', route => route.fulfill({
        contentType: 'text/html',
        body: `<!doctype html><meta charset="utf-8">
            <script src="/include/js/jquery.js"></script>
            <script>jQuery.holdReady(true);</script>
            <script src="/include/js/jquery-ui.js"></script>
            <script src="/include/js/js.storage.js"></script>
            <script src="/include/js/jquery.tablesorter.js"></script>
            <script src="/include/js/purify.js"></script>
            <script src="/include/layout.js"></script>
            <div class="spacer collapsible" id="row_host_snmp_head"><i class="fa-angle-double-up"></i>SNMP</div>
            <div class="formRow" id="row_snmp_version"><select id="snmp_version">
                <option value="0">Off</option><option value="2" selected>Version 2</option>
            </select></div>
            <div class="formRow" id="row_snmp_community">Community</div>
            <div class="formRow" id="row_snmp_username">Username</div>
            <div class="formRow" id="row_snmp_port">Port</div>
            <div class="spacer">Availability</div>
            <div class="formRow" id="row_ping_method">Ping method</div>
            <script>
                window.defaultSNMPSecurityLevel = 'authPriv';
                $.fx.off = true;
                $('#snmp_version').on('change', setSNMP);
                setupCollapsible();
                setSNMP();
            </script>`
    }));
    await page.goto('/snmp-fixture');
    const header = page.locator('#row_host_snmp_head');
    const version = page.locator('#snmp_version');
    const community = page.locator('#row_snmp_community');
    const port = page.locator('#row_snmp_port');
    await expect(community).toBeVisible();
    await header.click();
    await expect(version).toBeHidden();
    await page.reload();
    await expect(version).toBeHidden();
    await expect(community).toBeHidden();
    await expect(port).toBeHidden();
    await expect(page.locator('#row_ping_method')).toBeVisible();

    await header.click();
    await expect(version).toBeVisible();
    await expect(community).toBeVisible();
    await expect(port).toBeVisible();
    await expect(page.locator('#row_snmp_username')).toBeHidden();
    await version.selectOption('0');
    await expect(community).toBeHidden();
    await expect(port).toBeHidden();
});
