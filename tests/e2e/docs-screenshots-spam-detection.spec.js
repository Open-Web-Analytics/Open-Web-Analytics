// @ts-check
/**
 * Screenshots for the wiki's Spam Detection page (v2-Spam-Detection).
 *
 * Not a test of behaviour: see docs-screenshots.spec.js for how these run.
 * The data is docs_screenshots_helper.php's seed, plus its `admin` parts
 * (spam). Signed in as the store's admin. The wiki references each
 * file by the name given to shot() below, under images/v2/spam-detection/.
 */
const fs = require('fs');
const { test, expect } = require('@playwright/test');
const { adminLogin } = require('./docs-screenshots-lib.js');
const lib = require('./docs-screenshots-lib.js');
const { helper, settle, noFlash, PERIOD } = lib;

const SELFHOST = process.env.OWA_E2E_SELFHOST === '1';
const SHOTS = lib.shotsDir('spam-detection');

const shot = (target, name, opts = {}) => lib.shot(SHOTS, target, name, opts);

test.describe('docs screenshots: spam-detection @docs-screenshots', () => {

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
        helper('admin', 'spam');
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

    test('the spam settings', async ({ page }) => {
        await open(page, 'base.optionsGeneral', property());
        const set = fieldset(page, 'base.tracking');
        await set.scrollIntoViewIfNeeded();
        await settle(page);

        // The legend and the two spam settings, not the rest of the fieldset.
        const top = await set.boundingBox();
        const last = await set.locator('[data-ui="setting:base.spam_threshold"]').boundingBox();
        await shot(page, 'settings', {
            clip: { x: top.x, y: top.y, width: top.width, height: last.y + last.height - top.y + 12 },
        });
    });

    test('blocked beacons on System health', async ({ page }) => {
        await open(page, 'base.systemHealth', property());
        const section = healthSection(page, 'Tracker ingest');
        await expect(section).toContainText('Blocked as spam');
        await section.scrollIntoViewIfNeeded();
        await settle(page);

        await shot(section, 'system-health');
    });
});
