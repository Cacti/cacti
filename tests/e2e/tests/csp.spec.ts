import { test, expect, type ConsoleMessage, type Page } from '@playwright/test';

/*
 * E2E assertions for the CSP nonce pilot. The default compose stack
 * runs in report-only mode (realistic production rollout posture).
 * The enforce-mode overlay (docker-compose.enforce.yml) flips to
 * blocking mode; tests that assert on blocking behavior set
 * E2E_CSP_ENFORCE=1 so they can exercise the overlay build.
 */

const ENFORCE = process.env.E2E_CSP_ENFORCE === '1';
const EXPECTED_CSP_HEADER = ENFORCE
    ? 'content-security-policy'
    : 'content-security-policy-report-only';

async function loginAsAdmin(page: Page): Promise<void> {
    /* Cacti's login form has a __csrf_magic hidden field that must echo
     * back with the POST. Playwright's locator.fill + click picks up
     * the hidden input automatically; no manual extraction needed. */
    await page.goto('/');
    await page.locator('input[name="login_username"]').fill('admin');
    await page.locator('input[name="login_password"]').fill('admin');
    await Promise.all([
        page.waitForLoadState('networkidle'),
        page.locator('form#login input[type="submit"]').click(),
    ]);
}

test.describe('CSP header shape', () => {
    test('root request carries CSP header with nonce token and all required directives', async ({ request }) => {
        const resp = await request.get('/', { maxRedirects: 0 });
        expect(resp.status()).toBeLessThan(400);

        const cspHeader = resp.headers()[EXPECTED_CSP_HEADER];
        expect(cspHeader, `expected header ${EXPECTED_CSP_HEADER}`).toBeTruthy();

        expect(cspHeader).toMatch(/'nonce-[A-Za-z0-9_-]+'/);
        expect(cspHeader).toContain("object-src 'none'");
        expect(cspHeader).toContain("base-uri 'self'");
        expect(cspHeader).toContain("form-action 'self'");
        expect(cspHeader).toContain("manifest-src 'self'");
        // The default report-uri is now derived from $url_path so installs
        // at /, /cacti2, or behind a rewrite still get reports. Assert the
        // directive is present and points at the expected shim filename
        // without pinning the leading base path.
        expect(cspHeader).toMatch(/report-uri\s+\S*csp_report\.php/);
        // Script-src must NOT carry 'unsafe-inline' (that's the whole point
        // of nonce mode). Style-src DOES still carry 'unsafe-inline' for
        // jQuery .css() and the legacy inline-style attributes scattered
        // across Cacti pages — narrow the assertion to script-src only.
        const scriptSrc = cspHeader!.match(/script-src[^;]*/)?.[0] ?? '';
        expect(scriptSrc).not.toContain("'unsafe-inline'");
        // jQuery interop requires strict-dynamic + unsafe-eval in nonce mode.
        expect(scriptSrc).toContain("'strict-dynamic'");
        expect(scriptSrc).toContain("'unsafe-eval'");
    });

    test('report-only mode keeps the default policy enforced beside the nonce trial', async ({ request }) => {
        const resp = await request.get('/', { maxRedirects: 0 });
        const enforce = resp.headers()['content-security-policy'];
        const reportOnly = resp.headers()['content-security-policy-report-only'];
        if (ENFORCE) {
            expect(enforce).toBeTruthy();
            expect(reportOnly).toBeUndefined();
        } else {
            /* Only the nonce script policy is on trial. The enforced policy
             * is the default one, so un-migrated inline scripts still run
             * while connect-src, object-src, base-uri and form-action keep
             * blocking. */
            expect(reportOnly).toBeTruthy();
            expect(enforce).toBeTruthy();
            expect(enforce).not.toMatch(/'nonce-/);
            expect(enforce!.match(/script-src[^;]*/)?.[0] ?? '').toContain("'unsafe-inline'");
            expect(enforce!.match(/script-src[^;]*/)?.[0] ?? '').toContain("'unsafe-eval'");
            expect(enforce).toContain("connect-src 'self'");
            expect(enforce).toContain("object-src 'none'");
        }
    });

    test('a cross-origin fetch is blocked, not just reported', async ({ page }) => {
        await page.goto('/');
        /* connect-src 'self' must be enforced in every mode. The target is
         * never contacted: an enforced violation fails the fetch before any
         * request leaves the browser, so the address only has to be another
         * origin. */
        const dispositions = await page.evaluate(async () => {
            const seen: string[] = [];
            document.addEventListener('securitypolicyviolation', (e) => {
                if (e.effectiveDirective === 'connect-src') {
                    seen.push(e.disposition);
                }
            });
            try {
                await fetch('http://192.0.2.1:9/csp-cross-origin', { mode: 'no-cors' });
            } catch {
                /* blocked or unreachable; the violation events decide */
            }
            await new Promise((resolve) => setTimeout(resolve, 200));
            return seen;
        });
        expect(dispositions).toContain('enforce');
    });
});

test.describe('Pilot pages carry matching nonces', () => {
    test('logout.php?action=timeout body nonce matches header nonce', async ({ request }) => {
        const resp = await request.get('/logout.php?action=timeout', { maxRedirects: 0 });

        const cspHeader = resp.headers()[EXPECTED_CSP_HEADER];
        expect(cspHeader).toBeTruthy();

        const nonceMatch = cspHeader!.match(/'nonce-([A-Za-z0-9_-]+)'/);
        expect(nonceMatch).not.toBeNull();
        const headerNonce = nonceMatch![1];

        const body = await resp.text();
        const bodyMatch = body.match(/<script[^>]*\bnonce=["']([A-Za-z0-9_-]+)["']/);
        expect(bodyMatch, 'logout.php must render <script nonce="...">').not.toBeNull();

        expect(bodyMatch![1]).toBe(headerNonce);
    });

    test('permission_denied.php body nonce matches header nonce (authenticated)', async ({ page }) => {
        await loginAsAdmin(page);

        /* permission_denied.php requires an authenticated session. Reuse
         * the page's storage state for a request API call so we get
         * headers AND body without redirect-following. */
        const resp = await page.context().request.get('/permission_denied.php', { maxRedirects: 0 });

        const cspHeader = resp.headers()[EXPECTED_CSP_HEADER];
        expect(cspHeader).toBeTruthy();

        const nonceMatch = cspHeader!.match(/'nonce-([A-Za-z0-9_-]+)'/);
        expect(nonceMatch).not.toBeNull();
        const headerNonce = nonceMatch![1];

        const body = await resp.text();
        const bodyMatch = body.match(/<script[^>]*\bnonce=["']([A-Za-z0-9_-]+)["']/);
        expect(bodyMatch, 'permission_denied.php must render <script nonce="...">').not.toBeNull();

        expect(bodyMatch![1]).toBe(headerNonce);
    });

    test('about.php has no inline tags so carries no nonce attributes but keeps the header', async ({ page }) => {
        await loginAsAdmin(page);

        const resp = await page.context().request.get('/about.php', { maxRedirects: 0 });

        const cspHeader = resp.headers()[EXPECTED_CSP_HEADER];
        expect(cspHeader).toBeTruthy();
        expect(cspHeader).toMatch(/'nonce-[A-Za-z0-9_-]+'/);
    });
});

test.describe('Browser behavior depends on mode', () => {
    function collectErrors(page: Page): string[] {
        const errors: string[] = [];
        page.on('console', (msg: ConsoleMessage) => {
            if (msg.type() === 'error') {
                errors.push(msg.text());
            }
        });
        page.on('pageerror', (err: Error) => {
            errors.push(err.message);
        });
        return errors;
    }

    test('login page loads: report-only permits un-migrated scripts; enforce blocks them', async ({ page }) => {
        const errors = collectErrors(page);
        const resp = await page.goto('/');
        expect(resp!.status()).toBeLessThan(500);

        const enforcingBlocks = errors.filter(
            (e) => /Refused to execute/i.test(e) && !/\[Report Only\]/i.test(e),
        );

        if (ENFORCE) {
            /* ~180 un-migrated inline tags: the browser must be blocking
             * them for the migration value proposition to hold. If this
             * assertion fails, either the CSP is too permissive or
             * unsafe-inline leaked back in. */
            expect(enforcingBlocks.length, 'enforce mode must block un-migrated scripts').toBeGreaterThan(0);
        } else {
            /* Report-only: violations go to the report-uri, browser
             * console emits "[Report Only] Refused..." as info, never
             * as error. Nothing blocks. */
            expect(enforcingBlocks).toHaveLength(0);
        }
    });
});

test('a report action warning preserves its formatting and shows the report name as text in the dialog', async ({ page }) => {
    await loginAsAdmin(page);
    await page.goto('/reports_admin.php?action=edit');
    const form = page.locator('form').filter({ has: page.locator('[name="save_component_report"]') });
    const title = 'QA <cacti-region>West</cacti-region> & East';
    await form.locator('[name="name"]').fill(title);
    await form.locator('[name="email"]').fill('report@example.invalid');
    await form.locator('[name="enabled"]').uncheck();

    // Submit the rendered form with the defaults and token from this installation.
    const fields = await form.evaluate(el =>
        Object.fromEntries(Array.from(new FormData(el as HTMLFormElement), ([key, value]) => [key, String(value)])));
    const csrf = await page.evaluate(() => (window as Window & { csrfMagicToken: string }).csrfMagicToken);
    const saved = await page.request.post('/reports_admin.php', {
        form: { ...fields, __csrf_magic: csrf }, maxRedirects: 0,
    });
    expect(saved.status()).toBe(302);
    const id = new URL(saved.headers().location, page.url()).searchParams.get('id');
    if (!id || !/^[1-9]\d*$/.test(id)) throw new Error('The saved report redirect has no report ID');

    try {
        // A device removed between selection and confirmation produces both messages.
        const result = await page.request.post('/host.php', {
            form: {
                action: 'actions', drp_action: '8', selected_items: 'a:1:{i:0;i:2147483647;}',
                report_id: id, timespan: '1', align: '1', __csrf_magic: csrf,
            }, maxRedirects: 0,
        });
        expect(result.status()).toBe(302);
        await page.goto('/host.php');
        const dialog = page.locator('#messageContainer');
        await expect(dialog.locator('.deviceDown')).toContainText('Device not found');
        // 1.2.x raise_message() escapes plain text, so the name is shown as typed and its markup is never rendered
        await expect(dialog.locator('.deviceWarning')).toContainText("Unable to add some Devices to Report 'QA <cacti-region>West</cacti-region> & East'");
        await expect(dialog.locator('cacti-region')).toHaveCount(0);
    } finally {
        const removed = await page.request.post('/reports_admin.php', {
            form: { action: 'actions', drp_action: '99', selected_items: 'a:1:{i:0;i:' + id + ';}', __csrf_magic: csrf },
            maxRedirects: 0,
        });
        expect(removed.status()).toBe(302);
    }
});
