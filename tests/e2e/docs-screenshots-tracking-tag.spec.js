// @ts-check
/**
 * Screenshots for the wiki's Tracking Tag page (v2-Tracking-Tag).
 *
 * Not a test of behaviour: it drives the Profile's Tracking tag screen to the
 * states the page shows and writes a PNG of each to
 * docs-screenshots/tracking-tag/. Run only by the Docs screenshots workflow;
 * see docs-screenshots.spec.js.
 *
 * The Profile is docs_screenshots_helper.php's store site, its bundle
 * published by the helper as the scheduler would. Signed in as the
 * store's admin. Nothing is saved.
 */
const fs = require('fs');
const { test, expect } = require('@playwright/test');
const { adminLogin } = require('./docs-screenshots-lib.js');
const lib = require('./docs-screenshots-lib.js');
const { helper, settle } = lib;

const SELFHOST = process.env.OWA_E2E_SELFHOST === '1';
const SHOTS = lib.shotsDir('tracking-tag');

const shot = (target, name, opts = {}) => lib.shot(SHOTS, target, name, opts);

test.describe('docs screenshots: tracking tag @docs-screenshots', () => {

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
        helper('publish-tracker');
    });

    test.afterAll(() => {
        helper('cleanup');
    });

    test.beforeEach(async ({ page }) => {
        test.setTimeout(120_000);
        await adminLogin(page);
    });

    test('the Tracking tag screen and its settings', async ({ page }) => {
        await page.goto(`?owa_do=base.sitesInvocation&owa_siteId=${fx.site_id}`, { waitUntil: 'networkidle' });
        await expect(page.locator('.owa-tagStatus')).toContainText('Published');
        await settle(page);

        await shot(page, 'screen');

        const settings = page.locator('section').filter({
            has: page.getByRole('heading', { name: 'Tracker Settings', exact: true }),
        });

        // One group, opened, with one of its settings overridden (not saved).
        const scroll = settings.locator('details').filter({ has: page.getByText('Scroll depth', { exact: true }) });
        await scroll.getByText('Scroll depth', { exact: true }).click();

        const thresholds = page.locator('[data-ui="setting:base.tracker_scroll_thresholds"]');
        await thresholds.getByRole('switch').check();
        await thresholds.getByRole('textbox').fill('25, 50, 75, 100');
        // No focus ring on the field in the shot.
        await page.evaluate(() => document.activeElement && document.activeElement.blur());
        await page.mouse.move(5, 795);

        await shot(scroll, 'settings');
    });
});
