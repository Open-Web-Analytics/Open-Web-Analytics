// @ts-check
/**
 * Screenshots for the wiki's Ecommerce Tracking page (v2-Ecommerce-Tracking).
 *
 * Not a test of behaviour: it turns on e-commerce reporting for
 * docs_screenshots_helper.php's store site and gives it a purchase for each
 * visit that reached checkout (seed-ecommerce), then writes PNGs of the
 * Ecommerce report and the Property's e-commerce settings to
 * docs-screenshots/ecommerce-tracking/. Run only by the Docs screenshots
 * workflow; see docs-screenshots.spec.js. Nothing is saved on the screens.
 */
const fs = require('fs');
const { test, expect } = require('@playwright/test');
const { adminLogin } = require('./fixtures');
const lib = require('./docs-screenshots-lib.js');
const { helper, settle, PERIOD } = lib;

const SELFHOST = process.env.OWA_E2E_SELFHOST === '1';
const SHOTS = lib.shotsDir('ecommerce-tracking');

const shot = (target, name, opts = {}) => lib.shot(SHOTS, target, name, opts);

test.describe('docs screenshots: ecommerce tracking @docs-screenshots', () => {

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
        const run = require('child_process').spawnSync('php',
            [require('path').join(__dirname, 'docs_screenshots_helper.php'), 'seed-ecommerce'], { encoding: 'utf8' });
        console.log('seed-ecommerce', run.status, run.signal, JSON.stringify(run.stdout), run.stderr);
    });

    test.afterAll(() => {
        helper('cleanup');
    });

    test.beforeEach(async ({ page }) => {
        test.setTimeout(120_000);
        await adminLogin(page);
    });

    test('the Ecommerce report', async ({ page }) => {
        await page.goto(`?owa_do=base.report&owa_reportId=ecommerce&owa_siteId=${fx.site_id}&owa_period=${PERIOD}`,
            { waitUntil: 'networkidle' });
        await page.waitForSelector('.owa_reportGridItem svg, .owa_reportGridItem canvas', { timeout: 20_000 });
        await expect(page.locator('.owa_reportGridItem tbody tr').first()).toBeVisible({ timeout: 20_000 });
        await settle(page);

        await shot(page, 'ecommerce-report');
    });

    test('the e-commerce settings on the Property', async ({ page }) => {
        await page.goto(`?owa_do=base.propertyProfile&owa_propertyId=${fx.property_id}`, { waitUntil: 'networkidle' });

        // The Property's reporting settings: e-commerce Reporting and Currency.
        const ecommerce = page.locator('[data-ui="setting:base.enableEcommerceReporting"]');
        const fieldset = page.locator('fieldset').filter({ has: ecommerce });
        await expect(fieldset.locator('[data-ui="setting:base.currencyISO3"]')).toBeVisible();
        await fieldset.scrollIntoViewIfNeeded();
        await settle(page);

        await shot(fieldset, 'property-settings');
    });
});
