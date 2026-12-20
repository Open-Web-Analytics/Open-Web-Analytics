// @ts-check
/**
 * Every screen renders in standards mode, and every form control on a report
 * has an id or a name.
 *
 * WHAT ONLY THIS SUITE CAN CHECK
 *
 * The rendering mode is the browser's reading of the doctype, and the report
 * controls are built by the reporting bundle after load: neither is in the
 * markup a PHP test sees.
 */
const { test, expect } = require('@playwright/test');
const { FIXTURE, login, adminLogin, openDashboard, openReport } = require('./fixtures');

/**
 * The doctype as the browser parsed it. document.compatMode cannot tell the two
 * apart: it reads CSS1Compat in limited-quirks mode too, which a doctype with a
 * public id (XHTML 1.0 Transitional) puts the page in. `<!DOCTYPE html>` with
 * no public or system id is standards mode.
 */
async function doctype(page) {
    return page.evaluate(() => {
        const d = document.doctype;

        return d ? { name: d.name, publicId: d.publicId, systemId: d.systemId } : null;
    });
}

const STANDARDS = { name: 'html', publicId: '', systemId: '' };

/** Form controls with neither an id nor a name, as markup to read in a failure. */
async function namelessControls(page) {
    return page.evaluate(() => Array.from(document.querySelectorAll('input, select, textarea'))
        .filter((el) => ! el.id && ! el.getAttribute('name'))
        .map((el) => el.outerHTML.slice(0, 160)));
}

test.describe('standards mode', () => {

    test('the sign-in page', async ({ page }) => {
        await page.goto('?owa_do=base.loginForm', { waitUntil: 'networkidle' });

        expect(await doctype(page)).toEqual(STANDARDS);
    });

    test('the dashboard', async ({ page }) => {
        await login(page);
        await openDashboard(page);

        expect(await doctype(page)).toEqual(STANDARDS);

        // An image alone on a line sits on the baseline in standards mode,
        // with the gap for descenders under it. The logo is set to the top of
        // its line, so the bar is as tall as its line and no taller.
        const logo = await page.evaluate(() => {
            const span = document.querySelector('#owa_header .owa_logo');

            return { span: span.getBoundingClientRect().height, img: span.querySelector('img').getBoundingClientRect().height };
        });
        expect(logo.span).toBe(logo.img);
    });

    test('an admin screen', async ({ page }) => {
        await adminLogin(page);
        await page.goto(`?owa_do=base.sitesProfile&owa_siteId=${FIXTURE.siteId}`, { waitUntil: 'networkidle' });

        expect(await doctype(page)).toEqual(STANDARDS);
    });
});

test.describe('report controls are named', () => {

    test.beforeEach(async ({ page }) => {
        await login(page);
    });

    test('on the dashboard', async ({ page }) => {
        await openDashboard(page);
        await expect(page.locator('.owa_chartGranularity').first()).toBeAttached();
        await expect(page.locator('.owa_gridPageSize').first()).toBeAttached();

        expect(await namelessControls(page)).toEqual([]);
    });

    test('on a dimension report', async ({ page }) => {
        await openReport(page);
        await page.waitForSelector('tr.owa_gridRow', { timeout: 20_000 });

        expect(await namelessControls(page)).toEqual([]);
    });
});
