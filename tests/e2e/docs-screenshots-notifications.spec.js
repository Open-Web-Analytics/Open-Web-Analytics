// @ts-check
/**
 * Screenshots for the wiki's Notifications page (v2-Notifications).
 *
 * Not a test of behaviour: it opens the bell and writes a PNG of it to
 * docs-screenshots/notifications/. Run only by the Docs screenshots workflow;
 * see docs-screenshots.spec.js.
 *
 * The notifications are docs_screenshots_helper.php seed-account's: a release
 * announcement, an update installed, and an application password notice the
 * admin fixture user has read. The e2e fixture notifications are dismissed for
 * that user until cleanup-account.
 */
const fs = require('fs');
const { test, expect } = require('@playwright/test');
const { adminLogin } = require('./fixtures');
const lib = require('./docs-screenshots-lib.js');
const { helper, settle, PERIOD } = lib;

const SELFHOST = process.env.OWA_E2E_SELFHOST === '1';
const SHOTS = lib.shotsDir('notifications');

const shot = (target, name, opts = {}) => lib.shot(SHOTS, target, name, opts);

test.describe('docs screenshots: notifications @docs-screenshots', () => {

    test.skip(!SELFHOST,
        'Seeds its own site and notifications; runs only under the self-host e2e runner (OWA_E2E_SELFHOST=1).');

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

    test('the bell', async ({ page }) => {
        test.setTimeout(120_000);
        await adminLogin(page);

        await page.goto(`?owa_do=base.report&owa_reportId=dashboard&owa_siteId=${fx.site_id}&owa_period=${PERIOD}`,
            { waitUntil: 'networkidle' });
        await page.waitForSelector('.owa_reportGridItem', { timeout: 20_000 });
        await settle(page);

        const panel = page.locator('#owa_notificationPanel');

        await expect(page.locator('#owa_notificationBadge')).toHaveText('2');
        await page.locator('#owa_notificationToggle').click();
        await expect(panel.locator('.owa_notification')).toHaveCount(3);
        await page.mouse.move(5, 795);

        // The panel, and the header above it from the bell to the account menu.
        const box = await panel.boundingBox();
        const vp = page.viewportSize();
        const x = Math.max(0, box.x - 24);

        await shot(page, 'bell', {
            clip: { x, y: 0, width: vp.width - x, height: Math.min(vp.height, box.y + box.height + 16) },
        });
    });
});
