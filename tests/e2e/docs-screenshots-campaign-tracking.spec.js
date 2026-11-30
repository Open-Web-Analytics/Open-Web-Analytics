// @ts-check
/**
 * Screenshots for the wiki's Campaign Tracking page (v2-Campaign-Tracking).
 *
 * Not a test of behaviour: it opens the Campaigns report on
 * docs_screenshots_helper.php's store site, whose newsletter links carry
 * campaign tags, and writes a PNG to docs-screenshots/campaign-tracking/.
 * Run only by the Docs screenshots workflow; see docs-screenshots.spec.js.
 */
const fs = require('fs');
const { test, expect } = require('@playwright/test');
const { adminLogin } = require('./docs-screenshots-lib.js');
const lib = require('./docs-screenshots-lib.js');
const { helper, settle, PERIOD } = lib;

const SELFHOST = process.env.OWA_E2E_SELFHOST === '1';
const SHOTS = lib.shotsDir('campaign-tracking');

const shot = (target, name, opts = {}) => lib.shot(SHOTS, target, name, opts);

test.describe('docs screenshots: campaign tracking @docs-screenshots', () => {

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
    });

    test.afterAll(() => {
        helper('cleanup');
    });

    test.beforeEach(async ({ page }) => {
        test.setTimeout(120_000);
        await adminLogin(page);
    });

    test('the Campaigns report', async ({ page }) => {
        await page.goto(`?owa_do=base.report&owa_reportId=campaigns&owa_siteId=${fx.site_id}&owa_period=${PERIOD}`,
            { waitUntil: 'networkidle' });
        await page.waitForSelector('.owa_reportGridItem svg, .owa_reportGridItem canvas', { timeout: 20_000 });
        await expect(page.locator('.owa_reportGridItem tbody tr').first()).toContainText('spring_sale');
        await settle(page);

        await shot(page, 'campaigns-report');
    });
});
