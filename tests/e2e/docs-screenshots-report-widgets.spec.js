// @ts-check
/**
 * Screenshots for the wiki's Report Widgets page (v2-Report-Widgets): one of
 * each widget type, cut from the custom reports docs_screenshots_helper.php
 * seeds. Writes docs-screenshots/report-widgets/. Run only by the Docs
 * screenshots workflow, as docs-screenshots.spec.js is.
 */
const fs = require('fs');
const { test, expect } = require('@playwright/test');
const { adminLogin } = require('./docs-screenshots-lib.js');
const lib = require('./docs-screenshots-lib.js');
const { helper, settle, PERIOD } = lib;

const SELFHOST = process.env.OWA_E2E_SELFHOST === '1';
const SHOTS = lib.shotsDir('report-widgets');

const shot = (target, name, opts = {}) => lib.shot(SHOTS, target, name, opts);

test.describe('docs screenshots: report widgets @docs-screenshots', () => {

    test.skip(!SELFHOST,
        'Seeds its own site and reports; runs only under the self-host e2e runner (OWA_E2E_SELFHOST=1).');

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

    async function openReport(page, key) {
        await page.goto(`?owa_do=base.report&owa_reportId=custom-${fx.reports[key]}`
            + `&owa_siteId=${fx.site_id}&owa_period=${PERIOD}`, { waitUntil: 'networkidle' });
        await page.waitForSelector('.owa_reportGridItem', { timeout: 20_000 });
        await settle(page);
    }

    /** One widget, scrolled into view and drawn. */
    async function widget(page, id) {
        const w = page.locator(`[data-ui="widget:${id}"]`);
        await expect(w).toBeVisible({ timeout: 20_000 });
        await w.scrollIntoViewIfNeeded();
        await settle(page);
        return w;
    }

    test('info boxes, a trend chart, a share chart and a table card', async ({ page }) => {
        await openReport(page, 'overview');

        // The whole report: the window made as tall as its last widget reaches.
        const last = page.locator('[data-ui="widget:overview3"]');
        await expect(last).toBeVisible({ timeout: 20_000 });
        const bottom = await last.evaluate((el) => el.getBoundingClientRect().bottom + window.scrollY);
        await page.setViewportSize({ width: 1280, height: Math.ceil(bottom) + 40 });
        await settle(page);

        await shot(page, 'report');
        await page.setViewportSize({ width: 1280, height: 800 });
        await shot(await widget(page, 'overview0'), 'info-boxes');
        await shot(await widget(page, 'overview1'), 'trend-chart');
        await shot(await widget(page, 'overview2'), 'share-chart');
        await shot(await widget(page, 'overview3'), 'table-card');
    });

    test('a trend card', async ({ page }) => {
        await openReport(page, 'blog');

        await shot(await widget(page, 'blog0'), 'trend-card');
    });

    test('a table', async ({ page }) => {
        await openReport(page, 'campaign');

        const table = await widget(page, 'campaign1');
        await expect(table.locator('[data-ui="grid-row"]').first()).toBeVisible({ timeout: 20_000 });

        await shot(table, 'table');
    });
});
