// @ts-check
/**
 * Playwright globalSetup for the SELF-HOSTED runner (playwright.selfhost.config.js).
 *
 * Stands a throwaway OWA install up from scratch so the app-behavior specs have
 * something to run against WITHOUT this box's Apache/RDS/installed config:
 *
 *   0. Refuse a checkout without the built assets (public/, modules/Base/build/,
 *      written by `npm run build` and not in git -- a fresh worktree has none),
 *      before anything is set up: every spec that loads a page would fail on
 *      missing CSS and JS.
 *   1. selfhost_harness.php up  -- stash any live config, CREATE a scratch DB,
 *      write a config pointing at the php -S URL, run the CLI installer.
 *   2. seed_reporting_fixtures.php seed -- the same deterministic fixtures the
 *      live-server runner uses (site, users, pageviews) that the specs assert on.
 *      With OWA_E2E_DOCS_SCREENSHOTS=1, docs_screenshots_helper.php prepare
 *      instead: the wiki's screenshots show the docs store's users and
 *      Property only, so the e2e fixtures are not seeded, and the install's own
 *      admin, site and Property are deleted.
 *
 * Playwright's webServer block starts `php -S` BEFORE globalSetup runs; its router
 * (selfhost_router.php) runs nothing of OWA until `up` has written the scratch
 * config. Paired with selfhost-global-teardown.js which unseeds + tears the
 * install down (even on failure).
 *
 * Anything non-zero here throws, failing the run loudly -- a green run against a
 * half-installed or un-seeded DB would be a false pass.
 */
const { execFileSync } = require('child_process');
const fs = require('fs');
const path = require('path');

/** Build output the specs load, relative to the repo root. */
const BUILT = [
    'public/base/dist/owa.reporting-combined-min.js',
    'public/base/dist/owa.tracker.js',
    'public/base/css/owa.reporting-css-combined.css',
    'modules/Base/build/owa.tracker.manifest.json',
];

/** The files of BUILT this checkout lacks. */
function missingBuild(root) {
    return BUILT.filter((file) => !fs.existsSync(path.join(root, file)));
}

module.exports = async () => {
    const harness = path.join(__dirname, 'selfhost_harness.php');
    const seeder = path.join(__dirname, 'seed_reporting_fixtures.php');

    const missing = missingBuild(path.join(__dirname, '..', '..'));

    if (missing.length) {
        throw new Error(`The built assets are missing: ${missing.join(', ')}. Run \`npm run build\` in this checkout first.`);
    }

    // 1. Bring the scratch install up (config + DB + schema via the CLI installer).
    execFileSync('php', [harness, 'up'], { stdio: 'inherit' });

    // 2. Seed the deterministic fixtures the specs characterize.
    if (process.env.OWA_E2E_DOCS_SCREENSHOTS === '1') {
        execFileSync('php', [path.join(__dirname, 'docs_screenshots_helper.php'), 'prepare'], { stdio: 'inherit' });
    } else {
        execFileSync('php', [seeder, 'seed'], { stdio: 'inherit' });
    }
};

module.exports.missingBuild = missingBuild;
module.exports.BUILT = BUILT;
