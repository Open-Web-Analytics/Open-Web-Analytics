// @ts-check
/**
 * Screenshots for the wiki's Organizations, Properties and Profiles page
 * (v2-Organizations-Properties-and-Profiles).
 *
 * Not a test of behaviour: it drives the screens to the states the page shows
 * and writes a PNG of each to docs-screenshots/organizations-properties-and-profiles/.
 * Run only by the Docs screenshots workflow; see docs-screenshots.spec.js.
 *
 * The Property is docs_screenshots_helper.php's store, which seed-account
 * grants to the store's analyst. Signed in as the store's admin.
 * Nothing is saved.
 */
const fs = require('fs');
const { test, expect } = require('@playwright/test');
const { adminLogin } = require('./docs-screenshots-lib.js');
const lib = require('./docs-screenshots-lib.js');
const { helper, settle, PERIOD } = lib;

const SELFHOST = process.env.OWA_E2E_SELFHOST === '1';
const SHOTS = lib.shotsDir('organizations-properties-and-profiles');

const shot = (target, name, opts = {}) => lib.shot(SHOTS, target, name, opts);

/** A clip around every element given, with a margin, for a shot of part of the page. */
async function around(page, locators, margin = 16) {
    const boxes = [];

    for (const l of locators) {
        boxes.push(await l.boundingBox());
    }

    const vp = page.viewportSize();
    const x = Math.max(0, Math.min(...boxes.map((b) => b.x)) - margin);
    const y = Math.max(0, Math.min(...boxes.map((b) => b.y)) - margin);
    const right = Math.min(vp.width, Math.max(...boxes.map((b) => b.x + b.width)) + margin);
    const bottom = Math.min(vp.height, Math.max(...boxes.map((b) => b.y + b.height)) + margin);

    return { x, y, width: right - x, height: bottom - y };
}

test.describe('docs screenshots: organizations, properties and profiles @docs-screenshots', () => {

    test.skip(!SELFHOST,
        'Seeds its own site and accounts data; runs only under the self-host e2e runner (OWA_E2E_SELFHOST=1).');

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
        helper('seed-account');
    });

    test.afterAll(() => {
        helper('cleanup-account');
        helper('cleanup');
    });

    test.beforeEach(async ({ page }) => {
        test.setTimeout(120_000);
        await adminLogin(page);
    });

    test('the Property chooser', async ({ page }) => {
        await page.goto(`?owa_do=base.report&owa_reportId=dashboard&owa_siteId=${fx.site_id}&owa_period=${PERIOD}`,
            { waitUntil: 'networkidle' });
        await page.waitForSelector('.owa_reportGridItem', { timeout: 20_000 });
        await settle(page);

        const summary = page.locator('[data-ui="site-control:summary"]');
        const panel = page.locator('#owa_siteControlPanel');

        await summary.click();
        await expect(panel).toBeVisible();
        await page.mouse.move(5, 795);

        await shot(page, 'chooser', { clip: await around(page, [summary, panel]) });
    });

    test('Property Details', async ({ page }) => {
        await page.goto(`?owa_do=base.propertyProfile&owa_propertyId=${fx.property_id}`, { waitUntil: 'networkidle' });
        await expect(page.locator('#owa_propertyName')).toHaveValue('Example Outdoor Supply');
        await settle(page);

        await shot(page, 'property-details');
    });

    test('Property Access', async ({ page }) => {
        await page.goto(`?owa_do=base.propertyAccess&owa_propertyId=${fx.property_id}`, { waitUntil: 'networkidle' });
        await expect(page.locator('.owa-allowed-users')).toBeVisible();
        await settle(page);

        await shot(page, 'property-access');
    });

    test('adding a Profile', async ({ page }) => {
        await page.goto(`?owa_do=base.sitesProfile&owa_propertyId=${fx.property_id}`, { waitUntil: 'networkidle' });
        await expect(page.locator('#owa_profilePropertyId')).toBeVisible();
        await settle(page);

        await shot(page, 'profile-add');
    });

    test('a Profile\'s Details', async ({ page }) => {
        await page.goto(`?owa_do=base.sitesProfile&owa_siteId=${fx.site_id}&owa_edit=1`, { waitUntil: 'networkidle' });
        await expect(page.locator('#owa_profileName')).toBeVisible();
        await settle(page);

        await shot(page, 'profile-details', { fullPage: true });
    });
});
