// @ts-check
/**
 * Screenshots for the wiki's User Accounts page (v2-User-Accounts).
 *
 * Not a test of behaviour: it drives the screens to the states the page shows
 * and writes a PNG of each to docs-screenshots/user-accounts/. Run only by the
 * Docs screenshots workflow; see docs-screenshots.spec.js.
 *
 * The accounts are the store's users (docs_screenshots_helper.php prepare).
 * Signed in as its admin; the edit screen shown is its analyst's, with the
 * application password docs_screenshots_helper.php seed-account gives it.
 */
const fs = require('fs');
const { test, expect } = require('@playwright/test');
const { logout } = require('./fixtures');
const lib = require('./docs-screenshots-lib.js');
const { helper, settle, adminLogin, DOCS_USERS } = lib;

const SELFHOST = process.env.OWA_E2E_SELFHOST === '1';
const SHOTS = lib.shotsDir('user-accounts');

const shot = (target, name, opts = {}) => lib.shot(SHOTS, target, name, opts);

test.describe('docs screenshots: user accounts @docs-screenshots', () => {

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

    const on = () => `&owa_siteId=${fx.site_id}`;

    test('the Users list', async ({ page }) => {
        await page.goto(`?owa_do=base.users${on()}`, { waitUntil: 'networkidle' });
        await expect(page.locator('[data-ui="users-table"]')).toBeVisible();
        await settle(page);

        await shot(page, 'users');
    });

    test('editing a user', async ({ page }) => {
        await page.goto(`?owa_do=base.usersProfile&owa_edit=1&owa_user_id=${encodeURIComponent(DOCS_USERS.analyst.id)}${on()}`,
            { waitUntil: 'networkidle' });
        await expect(page.locator('tr[data-lookup-id]', { hasText: 'Weekly report export' })).toBeVisible();
        await settle(page);

        await shot(page, 'user-edit', { fullPage: true });
    });

    test('your own profile', async ({ page }) => {
        // Tall enough for Save Profile.
        await page.setViewportSize({ width: 1280, height: 1000 });
        await page.goto(`?owa_do=base.myProfile${on()}`, { waitUntil: 'networkidle' });
        await expect(page.locator('form[name="owa_myProfile"]')).toBeVisible();
        await settle(page);

        await shot(page, 'my-profile');
    });

    test('the login form', async ({ page }) => {
        await logout(page);
        // Signed out with nothing remembered: the form as a new visitor sees it.
        await page.context().clearCookies();
        await page.setViewportSize({ width: 900, height: 520 });
        await page.goto('?owa_do=base.loginForm', { waitUntil: 'networkidle' });
        await expect(page.locator('#owa_loginUserId')).toHaveValue('');
        await expect(page.getByRole('heading', { name: 'Login' })).toBeVisible();
        await settle(page);

        await shot(page, 'login');
    });
});
