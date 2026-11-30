// @ts-check
/**
 * Screenshots for the wiki's Reports page (v2-Reports).
 *
 * Not a test of behaviour: it drives the report screens to the states the page
 * shows and writes a PNG of each to docs-screenshots/reports/. Run only by the
 * Docs screenshots workflow, as docs-screenshots.spec.js is.
 *
 * The data is docs_screenshots_helper.php's seed. Signed in as the
 * store's admin.
 */
const fs = require('fs');
const { test, expect } = require('@playwright/test');
const { adminLogin } = require('./docs-screenshots-lib.js');
const { fieldChooser } = require('./field-chooser.js');
const lib = require('./docs-screenshots-lib.js');
const { helper, settle, PERIOD } = lib;

const SELFHOST = process.env.OWA_E2E_SELFHOST === '1';
const SHOTS = lib.shotsDir('reports');

const shot = (target, name, opts = {}) => lib.shot(SHOTS, target, name, opts);

/** The smallest box holding every locator's, with a margin, as a clip for page.screenshot(). */
async function around(page, locators, margin = 12) {
    const boxes = [];

    for (const l of locators) {
        const b = await l.boundingBox();
        if (b) boxes.push(b);
    }

    const x = Math.max(0, Math.min(...boxes.map((b) => b.x)) - margin);
    const y = Math.max(0, Math.min(...boxes.map((b) => b.y)) - margin);
    const right = Math.min(page.viewportSize().width, Math.max(...boxes.map((b) => b.x + b.width)) + margin);
    const bottom = Math.min(page.viewportSize().height, Math.max(...boxes.map((b) => b.y + b.height)) + margin);

    return { x, y, width: right - x, height: bottom - y };
}

test.describe('docs screenshots: reports @docs-screenshots', () => {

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

    const on = () => `&owa_siteId=${fx.site_id}&owa_period=${PERIOD}`;

    async function openReport(page, reportId, ready = '.owa_reportGridItem svg, .owa_reportGridItem canvas') {
        await page.goto(`?owa_do=base.report&owa_reportId=${reportId}${on()}`, { waitUntil: 'networkidle' });
        await page.waitForSelector(ready, { timeout: 20_000 });
        await settle(page);
    }

    test('the Dashboard, and the date range panel', async ({ page }) => {
        await openReport(page, 'dashboard');

        await shot(page, 'dashboard');

        await page.locator('[data-ui="period-trigger"]').click();
        const panel = page.locator('[data-ui="period-panel"]');
        await expect(panel).toBeVisible();
        await settle(page);

        await shot(panel, 'period-picker');
    });

    test('a detail report with its metric set tabs', async ({ page }) => {
        await openReport(page, 'channels');

        await shot(page, 'detail-report');
    });

    test('the table: the field chooser, a filter, the row actions', async ({ page }) => {
        await openReport(page, 'pages');

        const grid = page.locator('[data-ui="widget:dim"]');
        await expect(grid.locator('[data-ui="grid-row"]').first()).toBeVisible({ timeout: 20_000 });
        await grid.scrollIntoViewIfNeeded();

        await grid.getByRole('button', { name: 'Filter', exact: true }).click();
        const pop = page.getByRole('dialog', { name: 'Add a filter' });
        await expect(pop).toBeVisible();

        // The field chooser, open on the group of the field the filter starts on.
        await pop.locator('.owa_gridFilterField').click();
        const chooser = fieldChooser(page);
        await expect(chooser).toBeVisible();

        const content = chooser.locator('[data-key="g:dimension|content"]');
        await ((await content.count()) ? content : chooser.locator('[role="option"][data-key^="g:"]').first()).click();
        const pagePath = chooser.locator('[role="option"][data-name="pagePath"]');
        await (await pagePath.count() ? pagePath : chooser.locator('[role="option"][data-name]').first()).hover();
        await page.waitForTimeout(300);

        await shot(page, 'field-chooser', { clip: await around(page, [chooser, pop]) });

        await page.keyboard.press('Escape');
        await expect(chooser).toHaveCount(0);

        await pop.getByLabel('Value', { exact: true }).fill('/tents');
        await pop.getByRole('button', { name: 'Add filter' }).click();
        await expect(grid.locator('.owa_gridChip')).toHaveCount(1, { timeout: 15_000 });
        await expect(grid.locator('[data-ui="grid-row"]').first()).toBeVisible();
        await settle(page);

        await shot(grid, 'table');

        const row = grid.locator('[data-ui="grid-row"]', { hasText: '/tents/alpine-2' }).first();
        await row.getByRole('button', { name: /^Actions for / }).click();
        const menu = page.getByRole('menu');
        await expect(menu).toBeVisible();
        await page.waitForTimeout(200);

        await shot(page, 'row-actions', { clip: await around(page, [row, menu]) });
    });

    test('a funnel report', async ({ page }) => {
        await openReport(page, `custom-${fx.reports.funnel}`, '.owa_funnelChart');
        await expect(page.locator('[data-ui="funnel:steps"] [data-ui="grid-row"]').first()).toBeVisible({ timeout: 20_000 });
        await settle(page);

        await shot(page, 'funnel');
    });
});
