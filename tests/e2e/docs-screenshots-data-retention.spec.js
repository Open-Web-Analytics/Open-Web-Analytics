// @ts-check
/**
 * Screenshots for the wiki's Data Retention page (v2-Data-Retention).
 *
 * Not a test of behaviour: see docs-screenshots.spec.js for how these run.
 * The data is docs_screenshots_helper.php's seed. Signed in as the
 * store's admin. The wiki references each file by the name given to shot()
 * below, under images/v2/data-retention/.
 */
const fs = require('fs');
const { test, expect } = require('@playwright/test');
const { adminLogin } = require('./docs-screenshots-lib.js');
const lib = require('./docs-screenshots-lib.js');
const { helper, settle, noFlash, PERIOD } = lib;

const SELFHOST = process.env.OWA_E2E_SELFHOST === '1';
const SHOTS = lib.shotsDir('data-retention');

const shot = (target, name, opts = {}) => lib.shot(SHOTS, target, name, opts);

test.describe('docs screenshots: data-retention @docs-screenshots', () => {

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

    test('the install-wide Data retention screen, and the warning before data is deleted', async ({ page }) => {
        await open(page, 'base.optionsRetention', property());

        await shot(page, 'install');

        await page.locator('[name$="config[base.raw_retention_months]"]').fill('1');
        await page.getByRole('button', { name: 'Save', exact: true }).click();
        const dialog = page.locator('#owa_confirmDialog');
        await expect(dialog).toBeVisible();
        await expect(dialog).toContainText('event data older than 1 month');
        await settle(page);

        await shot(page, 'delete-confirm');

        // Not saved.
        await page.locator('.owa_confirmCancel').click();
        await expect(dialog).toBeHidden();
    });

    test("a Property's Data retention screen", async ({ page }) => {
        await open(page, 'base.propertyRetention', property());

        await shot(page, 'property');
    });
});
