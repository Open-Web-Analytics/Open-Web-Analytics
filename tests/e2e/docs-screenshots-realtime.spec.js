// @ts-check
/**
 * Screenshot for the wiki's Realtime page (v2-Realtime): the report with
 * visitors in the last thirty minutes. Writes docs-screenshots/realtime/.
 * Run only by the Docs screenshots workflow, as docs-screenshots.spec.js is.
 *
 * docs_screenshots_helper.php's seed and goals, then its realtime: sixteen
 * visits in the last thirty minutes, removed again afterwards.
 */
const fs = require('fs');
const { test, expect } = require('@playwright/test');
const lib = require('./docs-screenshots-lib.js');
const { helper, settle, adminLogin } = lib;

const SELFHOST = process.env.OWA_E2E_SELFHOST === '1';
const SHOTS = lib.shotsDir('realtime');

test.describe('docs screenshots: realtime @docs-screenshots', () => {

    test.skip(!SELFHOST,
        'Seeds its own site and visits; runs only under the self-host e2e runner (OWA_E2E_SELFHOST=1).');

    test.use({
        viewport: { width: 1280, height: 800 },
        colorScheme: 'light',
        reducedMotion: 'reduce',
    });

    let fx;

    test.beforeAll(() => {
        test.setTimeout(300_000);
        fs.mkdirSync(SHOTS, { recursive: true });
        fx = helper('seed');
        helper('goals');
        fx.realtime = helper('realtime');
        console.log('[docs realtime]', JSON.stringify(fx.realtime));
    });

    test.afterAll(() => {
        helper('cleanup-realtime');
        helper('cleanup');
    });

    test('the report', async ({ page }) => {
        test.setTimeout(120_000);
        await adminLogin(page);
        await page.goto(`?owa_do=base.report&owa_reportId=realtime&owa_siteId=${fx.site_id}`, { waitUntil: 'networkidle' });

        await expect.poll(async () => Number((await page.locator('.owa_realtimeUsersWindow').textContent() || '').replace(/\D/g, '')),
            { timeout: 20_000 }).toBeGreaterThan(10);
        await expect(page.locator('.owa_realtimeBar')).toHaveCount(30);
        await expect(page.locator('.owa_realtimeTable[data-card="pages"] tbody tr')).not.toHaveCount(0);
        await expect(page.locator('.owa_realtimeTable[data-card="countries"] tbody tr')).not.toHaveCount(0);

        // The screen scrolls inside its own container, so a full-page shot stops at the
        // first screen: make the window as tall as the report instead.
        const height = await page.evaluate(() =>
            Math.max(...Array.from(document.querySelectorAll('*'), (el) => el.scrollHeight)));
        await page.setViewportSize({ width: 1280, height: Math.min(height + 40, 4000) });
        await settle(page);

        await lib.shot(SHOTS, page, 'realtime');
    });
});
