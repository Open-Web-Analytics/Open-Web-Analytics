// @ts-check
/**
 * Screenshots for the wiki's Goals page (v2-Goals): the goal event
 * definitions of a Property, the form, and the Goals report. Writes
 * docs-screenshots/goals/. Run only by the Docs screenshots workflow, as
 * docs-screenshots.spec.js is.
 *
 * docs_screenshots_helper.php's seed, then its goals: three definitions and
 * the events they count, added to the seeded sessions.
 */
const fs = require('fs');
const { test, expect } = require('@playwright/test');
const { adminLogin } = require('./docs-screenshots-lib.js');
const { fieldChooser } = require('./field-chooser.js');
const lib = require('./docs-screenshots-lib.js');
const { helper, settle, PERIOD } = lib;

const SELFHOST = process.env.OWA_E2E_SELFHOST === '1';
const SHOTS = lib.shotsDir('goals');

const shot = (target, name, opts = {}) => lib.shot(SHOTS, target, name, opts);

test.describe('docs screenshots: goals @docs-screenshots', () => {

    test.skip(!SELFHOST,
        'Seeds its own site and goals; runs only under the self-host e2e runner (OWA_E2E_SELFHOST=1).');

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
        fx.goals = helper('goals');
        console.log('[docs goals]', JSON.stringify(fx.goals));
    });

    test.afterAll(() => {
        helper('cleanup');
    });

    test.beforeEach(async ({ page }) => {
        test.setTimeout(120_000);
        await adminLogin(page);
    });

    test('the list', async ({ page }) => {
        await page.goto(`?owa_do=base.goalEventDefinitions&owa_siteId=${fx.site_id}`, { waitUntil: 'networkidle' });
        await expect(page.locator('table.management tbody tr')).toHaveCount(3);
        await settle(page);

        await shot(page, 'list');
    });

    test('a new goal event definition', async ({ page }) => {
        await page.goto(`?owa_do=base.goalEventDefinitionEdit&owa_siteId=${fx.site_id}`, { waitUntil: 'networkidle' });
        await settle(page);

        await page.getByLabel('Name', { exact: true }).fill('Basket_Viewed');

        const condition = page.locator('.owa_goalEventCondition li.constraintRow').first();
        await condition.locator('.owa_goalPropertyButton').click();
        const chooser = fieldChooser(page);
        await chooser.getByRole('combobox').pressSequentially('Page path');
        await chooser.getByRole('option', { name: 'Page path', exact: true }).click();
        await expect(chooser).toHaveCount(0);

        await page.selectOption('select[name="conditionOperator[]"]', 'exact');
        await page.fill('input[name="conditionValue[]"]', '/cart');
        await page.selectOption('select[name="countMode"]', 'once_per_session');
        await page.mouse.move(5, 795);
        await page.waitForTimeout(300);

        await shot(page, 'editor');

        // Left unsaved.
    });

    test('the Goals report', async ({ page }) => {
        await page.goto(`?owa_do=base.report&owa_reportId=goals&owa_siteId=${fx.site_id}&owa_period=${PERIOD}`,
            { waitUntil: 'networkidle' });
        await page.waitForSelector('.owa_reportGridItem svg, .owa_reportGridItem canvas', { timeout: 20_000 });
        await settle(page);

        await shot(page, 'report');
    });
});
