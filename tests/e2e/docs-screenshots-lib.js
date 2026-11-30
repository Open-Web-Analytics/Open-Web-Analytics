// @ts-check
/**
 * What the docs screenshot specs (docs-screenshots*.spec.js) share: the seed
 * helper, writing a shot, and waiting for a screen to finish drawing.
 * See docs-screenshots.spec.js for how they run.
 */
const path = require('path');
const { execFileSync } = require('child_process');
const { expect } = require('@playwright/test');
const { loginAs } = require('./fixtures');

const HELPER = path.join(__dirname, 'docs_screenshots_helper.php');
const PERIOD = 'last_thirty_days';

/**
 * The store's users, as docs_screenshots_helper.php prepare makes them
 * (docsUsers() there). The e2e fixture users are not seeded for these runs.
 */
const DOCS_USERS = {
    admin: { id: 'admin@example.test', password: 'docs-Admin-Pass-1!' },
    analyst: { id: 'marketing@example.test', password: 'docs-Marketing-Pass-1!' },
};

/** Sign in as the store's admin. */
async function adminLogin(page) {
    await loginAs(page, DOCS_USERS.admin.id, DOCS_USERS.admin.password);
}

/** Run a docs_screenshots_helper.php command and return its JSON. */
function helper(cmd, ...args) {
    return JSON.parse(execFileSync('php', [HELPER, cmd, ...args], { encoding: 'utf8' }));
}

/** The directory a page's shots are written to: docs-screenshots/<page>/. */
function shotsDir(page) {
    return path.join(__dirname, '..', '..', 'docs-screenshots', page);
}

/** Write a screenshot of the page, or of one element, as <dir>/<name>.png. */
async function shot(dir, target, name, opts = {}) {
    await target.screenshot({
        path: path.join(dir, `${name}.png`),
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

module.exports = { helper, shotsDir, shot, settle, noFlash, clickAndWait, adminLogin, DOCS_USERS, PERIOD };
