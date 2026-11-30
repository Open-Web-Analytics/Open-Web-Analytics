// @ts-check
/**
 * Screenshots for the wiki's Custom Events page (v2-Custom-Events).
 *
 * Not a test of behaviour: see docs-screenshots.spec.js for how these run.
 * The data is docs_screenshots_helper.php's seed, plus its `admin` parts
 * (events). Signed in as the store's admin. The wiki references each
 * file by the name given to shot() below, under images/v2/custom-events/.
 */
const fs = require('fs');
const { test, expect } = require('@playwright/test');
const { adminLogin } = require('./docs-screenshots-lib.js');
const lib = require('./docs-screenshots-lib.js');
const { helper, settle, noFlash, PERIOD } = lib;

const SELFHOST = process.env.OWA_E2E_SELFHOST === '1';
const SHOTS = lib.shotsDir('custom-events');

const shot = (target, name, opts = {}) => lib.shot(SHOTS, target, name, opts);

test.describe('docs screenshots: custom-events @docs-screenshots', () => {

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
        helper('admin', 'events');
    });

    test.afterAll(() => {
        helper('cleanup');
    });

    test.beforeEach(async ({ page }) => {
        test.setTimeout(120_000);
        await adminLogin(page);
    });

    /** An admin screen, of the seeded Property or Profile, drawn and settled. */
    async function open(page, action, params = '') {
        await page.goto(`?owa_do=${action}${params}&owa_period=${PERIOD}`, { waitUntil: 'networkidle' });
        await expect(page.locator('.panel_headline').first()).toBeVisible();
        await settle(page);
        await noFlash(page);
    }

    const property = () => `&owa_propertyId=${fx.property_id}`;
    const profile = () => `&owa_siteId=${fx.site_id}`;

    /** A fieldset of a settings screen, by its id. */
    const fieldset = (page, id) => page.locator(`fieldset[id="${id}"]`);

    /** A fieldset of the System Health screen, by its legend. */
    const healthSection = (page, title) => page.locator('#panel > fieldset', {
        has: page.locator('legend', { hasText: title }),
    });

    test('the Events report', async ({ page }) => {
        // Tall enough for the chart and the table: the content column scrolls, not the page.
        await page.setViewportSize({ width: 1280, height: 1400 });
        await page.goto(`?owa_do=base.report&owa_reportId=events${profile()}&owa_period=${PERIOD}`,
            { waitUntil: 'networkidle' });
        await page.waitForSelector('.owa_gridTable', { timeout: 20_000 });
        await expect(page.locator('.owa_gridTable')).toContainText('newsletter_signup');
        await page.waitForSelector('.owa_reportGridItem svg, .owa_reportGridItem canvas', { timeout: 20_000 });
        await settle(page);

        await shot(page, 'events-report');
    });
});
