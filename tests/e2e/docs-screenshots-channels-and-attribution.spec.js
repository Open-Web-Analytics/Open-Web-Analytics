// @ts-check
/**
 * Screenshots for the wiki's Channels and Attribution page
 * (v2-Channels-and-Attribution).
 *
 * Not a test of behaviour: it opens the Channels and Model Comparison reports
 * on docs_screenshots_helper.php's store site, with its purchases
 * (seed-ecommerce) so Model Comparison has revenue to credit, and writes a PNG
 * of each to docs-screenshots/channels-and-attribution/. Run only by the Docs
 * screenshots workflow; see docs-screenshots.spec.js.
 */
const fs = require('fs');
const { test, expect } = require('@playwright/test');
const { adminLogin } = require('./docs-screenshots-lib.js');
const lib = require('./docs-screenshots-lib.js');
const { helper, settle, PERIOD } = lib;

const SELFHOST = process.env.OWA_E2E_SELFHOST === '1';
const SHOTS = lib.shotsDir('channels-and-attribution');

const shot = (target, name, opts = {}) => lib.shot(SHOTS, target, name, opts);

test.describe('docs screenshots: channels and attribution @docs-screenshots', () => {

    test.skip(!SELFHOST,
        'Seeds its own site; runs only under the self-host e2e runner (OWA_E2E_SELFHOST=1).');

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
        const shop = helper('seed-ecommerce');
        expect(shop.orders, 'a purchase for each seeded checkout').toBeGreaterThan(0);
        // The goals, so Model Comparison's Goal Events column counts something.
        const goals = helper('goals');
        expect(goals.stored.length, 'goal events stored').toBeGreaterThan(0);
    });

    test.afterAll(() => {
        helper('cleanup');
    });

    test.beforeEach(async ({ page }) => {
        test.setTimeout(120_000);
        await adminLogin(page);
    });

    async function openReport(page, reportId) {
        await page.goto(`?owa_do=base.report&owa_reportId=${reportId}&owa_siteId=${fx.site_id}&owa_period=${PERIOD}`,
            { waitUntil: 'networkidle' });
        await expect(page.locator('.owa_reportGridItem tbody tr').first()).toBeVisible({ timeout: 20_000 });
        await settle(page);
    }

    test('the Channels report', async ({ page }) => {
        await openReport(page, 'channels');
        await page.waitForSelector('.owa_reportGridItem svg, .owa_reportGridItem canvas', { timeout: 20_000 });
        await settle(page);

        await shot(page, 'channels-report');
    });

    test('the Model Comparison report', async ({ page }) => {
        await openReport(page, 'model-comparison');

        await shot(page, 'model-comparison');
    });
});
