// @ts-check
/**
 * Screenshots for the wiki's Application Passwords page (v2-Application-Passwords).
 *
 * Not a test of behaviour: it drives the screens to the states the page shows
 * and writes a PNG of each to docs-screenshots/application-passwords/. Run only
 * by the Docs screenshots workflow; see docs-screenshots.spec.js.
 *
 * Signed in as the store's admin, whose passwords docs_screenshots_helper.php
 * seed-account makes. The dialog is filled in and left without creating one.
 */
const fs = require('fs');
const { test, expect } = require('@playwright/test');
const { adminLogin } = require('./docs-screenshots-lib.js');
const lib = require('./docs-screenshots-lib.js');
const { helper, settle } = lib;

const SELFHOST = process.env.OWA_E2E_SELFHOST === '1';
const SHOTS = lib.shotsDir('application-passwords');

const shot = (target, name, opts = {}) => lib.shot(SHOTS, target, name, opts);

test.describe('docs screenshots: application passwords @docs-screenshots', () => {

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

    test('the list, and the Add dialog', async ({ page }) => {
        await page.goto(`?owa_do=base.myAppPasswords&owa_siteId=${fx.site_id}`, { waitUntil: 'networkidle' });
        await expect(page.locator('tr[data-lookup-id]')).toHaveCount(3);
        await settle(page);

        await shot(page, 'list');

        await page.getByRole('button', { name: 'Add Application Password' }).click();

        const modal = page.getByRole('dialog', { name: 'Add an application password' });
        await expect(modal).toBeVisible();

        await modal.getByRole('textbox', { name: 'Name' }).fill('Spreadsheet import');
        await modal.getByLabel('Access').selectOption({ label: 'Read only' });
        await modal.getByLabel('Your password').fill('example-password');
        await page.mouse.move(5, 795);

        await shot(modal, 'add-dialog');

        // Nothing made.
        await modal.getByRole('button', { name: 'Cancel' }).click();
        await expect(modal).toBeHidden();
    });
});
