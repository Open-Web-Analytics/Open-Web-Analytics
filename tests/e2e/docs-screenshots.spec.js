// @ts-check
/**
 * Screenshots for the wiki's Custom Reports page (v2-Custom-Reports).
 *
 * Not a test of behaviour: it drives the screens to the states the page shows
 * and writes a PNG of each to docs-screenshots/custom-reports/. Run only by the
 * Docs screenshots workflow (.github/workflows/docs-screenshots.yml), which sets
 * OWA_E2E_DOCS_SCREENSHOTS=1; playwright.selfhost.config.js leaves the
 * @docs-screenshots tag out of every other run.
 *
 * The data is docs_screenshots_helper.php's: a store's site with four weeks of
 * traffic and the reports a team built on it. Signed in as the admin fixture
 * user. The wiki references each file by the name given to shot() below, under
 * images/v2/custom-reports/.
 */
const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');
const { test, expect } = require('@playwright/test');
const { adminLogin } = require('./fixtures');
const { pickField, selectCondition } = require('./field-chooser.js');

const SELFHOST = process.env.OWA_E2E_SELFHOST === '1';
const HELPER = path.join(__dirname, 'docs_screenshots_helper.php');
const SHOTS = path.join(__dirname, '..', '..', 'docs-screenshots', 'custom-reports');
const PERIOD = 'last_thirty_days';

function helper(cmd) {
    return JSON.parse(execFileSync('php', [HELPER, cmd], { encoding: 'utf8' }));
}

/** Write a screenshot of the page, or of one element, as <name>.png. */
async function shot(target, name, opts = {}) {
    await target.screenshot({
        path: path.join(SHOTS, `${name}.png`),
        animations: 'disabled',
        caret: 'hide',
        ...opts,
    });
}

/**
 * Wait for a screen to finish drawing: its requests, the widgets' loading
 * images, its fonts, and then the charts, which draw after their data arrives.
 * The pointer is moved off the page's controls so no tooltip is captured.
 */
async function settle(page) {
    await page.mouse.move(5, 795);
    await page.waitForLoadState('networkidle');
    await expect(page.locator('img.loading:visible')).toHaveCount(0, { timeout: 20_000 });
    await page.evaluate(() => document.fonts.ready);
    await page.evaluate(() => new Promise((resolve) =>
        requestAnimationFrame(() => requestAnimationFrame(resolve))));
    // The area charts and share bars draw in after a frame; give them time to finish.
    await page.waitForTimeout(750);
}

/** Wait until the page's success message has faded, so a shot does not capture it. */
async function noFlash(page) {
    await expect(page.locator('.owa_transientStatus:visible')).toHaveCount(0, { timeout: 15_000 });
}

async function clickAndWait(page, locator) {
    await Promise.all([
        page.waitForNavigation({ waitUntil: 'networkidle' }),
        locator.click(),
    ]);
}

test.describe('docs screenshots: custom reports @docs-screenshots', () => {

    test.skip(!SELFHOST,
        'Seeds its own site and reports; runs only under the self-host e2e runner (OWA_E2E_SELFHOST=1).');

    test.use({
        viewport: { width: 1280, height: 800 },
        colorScheme: 'light',
        reducedMotion: 'reduce',
    });

    let fx;

    test.beforeAll(() => {
        // Four weeks of page views through logEvent, then the cube build.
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

    async function openReport(page, reportId) {
        await page.goto(`?owa_do=base.report&owa_reportId=${reportId}${on()}`, { waitUntil: 'networkidle' });
        await page.waitForSelector('.owa_reportGridItem', { timeout: 20_000 });
        await page.waitForSelector('.owa_reportGridItem svg, .owa_reportGridItem canvas', { timeout: 20_000 });
        await settle(page);
    }

    async function openEditor(page, params = '') {
        await page.goto(`?owa_do=base.customReportEdit${params}${on()}`, { waitUntil: 'networkidle' });
        await page.waitForSelector('#customReportForm', { timeout: 20_000 });
        await settle(page);
    }

    test('the list and the New menu', async ({ page }) => {
        await page.goto(`?owa_do=base.customReports${on()}`, { waitUntil: 'networkidle' });
        await expect(page.locator('.owa_customReportRoster tbody tr')).toHaveCount(6);
        await settle(page);

        await shot(page, 'list');

        await page.locator('.owa_titleActions .owa_newCustomReport').click();
        await expect(page.locator('[data-ui="dialog:new-report"]')).toBeVisible();

        await shot(page, 'new-menu');
    });

    test('a new report: empty, choosing a widget, its settings, the layout', async ({ page }) => {
        await openEditor(page);
        await page.fill('#customReportName', 'Product pages');
        await expect(page.locator('#customReportEmpty')).toBeVisible();

        await shot(page, 'editor-empty');

        await page.click('#addWidget');
        await expect(page.locator('#typeDialog')).toBeVisible();

        await shot(page, 'editor-add-widget');

        await page.locator('.owa_typeChoice[data-type="grid-card"]').click();
        await expect(page.locator('#widgetDialog')).toBeVisible();

        await page.fill('#dlgTitle', 'Top tents');
        await pickField(page, page.locator('#dlgMetricsAdd'), 'pageViews');
        await pickField(page, page.locator('#dlgDimensionsAdd'), 'pageTitle');

        await page.click('#dlgAddFilter');
        await pickField(page, page.locator('#dlgFilterDimension'), 'pagePath');
        await selectCondition(page.locator('#dlgFilterOperator'), 'contains');
        await page.fill('#dlgFilterValue', '/tents');
        await page.click('#dlgFilterAdd');
        await settle(page);

        await shot(page, 'editor-widget-settings');

        await page.click('#dlgApply');
        await expect(page.locator('#widgetDialog')).toBeHidden();

        await page.click('#addWidget');
        await page.locator('.owa_typeChoice[data-type="trend-card"]').click();
        await expect(page.locator('#widgetDialog')).toBeVisible();
        await page.fill('#dlgTitle', 'Product page views');
        await pickField(page, page.locator('#dlgMetricsAdd'), 'pageViews');
        await page.click('#dlgApply');
        await expect(page.locator('#widgetDialog')).toBeHidden();
        await expect(page.locator('.owa_builderBlock')).toHaveCount(2);

        await shot(page, 'editor-layout');

        // Left unsaved: the list stays as seeded.
    });

    test('a saved report, its star, sharing, and deleting', async ({ page }) => {
        await openReport(page, `custom-${fx.reports.overview}`);
        await expect(page.locator('.owa_reportTitle .owa_titleTag', { hasText: 'Shared' })).toBeVisible();

        await shot(page, 'report');
        await shot(page.locator('.owa_reportHead'), 'report-title');

        await clickAndWait(page, page.locator('.owa_reportTitle a.owa_titleActionMark[aria-label="Edit report"]'));
        await page.waitForSelector('#customReportForm', { timeout: 20_000 });
        await settle(page);
        await expect(page.getByRole('switch', { name: 'Shared in everyone\'s list' })).toBeChecked();

        await noFlash(page);
        await shot(page, 'editor-saved');
        await shot(page.locator('.owa_editorHead'), 'editor-sharing');

        await page.locator('.owa_editorFoot').scrollIntoViewIfNeeded();
        await page.locator('.owa_builderDelete').click();
        await expect(page.locator('#owa_confirmDialog')).toBeVisible();

        await shot(page, 'delete-confirm');

        // Not deleted.
        await page.locator('.owa_confirmCancel').click();
        await expect(page.locator('#owa_confirmDialog')).toBeHidden();
    });

    test('the funnel editor', async ({ page }) => {
        await page.goto(`?owa_do=base.visualizationEdit&owa_visualizationId=${fx.reports.funnel}${on()}`,
            { waitUntil: 'networkidle' });
        await expect(page.locator('#owa_funnelPreview .owa_funnelPreviewStep')).toHaveCount(4, { timeout: 20_000 });
        await settle(page);

        await shot(page, 'funnel-editor');
    });

    /*
     * Last, as it changes the Dashboard for the admin fixture user until Reset.
     *
     * The Edited tag is a soft check: in v2 at b7393079 a saved version is
     * stored but not drawn (ConfiguredReport::action() reads the Property from
     * the request, where it is never set), so the tag never appears. The shot of
     * it is taken only when it does; the Reset shots are taken either way.
     */
    test('your version of a shipped report, and Reset', async ({ page }) => {
        await openReport(page, 'dashboard');

        const pencil = page.locator('.owa_reportTitle a.owa_titleActionMark[aria-label="Edit your version of this report"]');
        const edited = page.locator('.owa_reportTitle .owa_titleTag', { hasText: 'Edited' });

        await clickAndWait(page, pencil);
        await page.waitForSelector('#customReportForm', { timeout: 20_000 });
        await settle(page);
        await expect(page.locator('[data-ui="custom-report-editor:override-note"]')).toBeVisible();

        await shot(page, 'shipped-editor');

        await page.locator('.owa_builderBlock', { hasText: 'Most Recent Visits' }).locator('.owa_builderRemove').click();
        await clickAndWait(page, page.locator('#customReportSubmit'));
        await expect(page.locator('.owa_transientStatus')).toContainText('Your version of this report is saved.');

        // Opened again on the screenshots' date range, which the save's redirect does not keep.
        await openReport(page, 'dashboard');
        await expect.soft(edited, 'the saved version is drawn, tagged Edited').toBeVisible();

        if (await edited.isVisible()) {
            await shot(page, 'shipped-edited');
        }

        await clickAndWait(page, pencil);
        await page.waitForSelector('#customReportForm', { timeout: 20_000 });
        await expect(page.locator('[data-ui="custom-report-editor:reset"]')).toBeVisible();
        await page.locator('.owa_editorFoot').scrollIntoViewIfNeeded();
        await settle(page);

        await shot(page, 'shipped-reset');

        await page.locator('[data-ui="custom-report-editor:reset"]').click();
        await expect(page.locator('#owa_confirmDialog')).toBeVisible();

        await shot(page, 'reset-confirm');

        await clickAndWait(page, page.locator('.owa_confirmProceed'));
        await expect(page.locator('.owa_transientStatus')).toContainText('This report is back to its default.');
        await expect(edited).toHaveCount(0);
    });
});
