// @ts-check
/**
 * Screenshots for the wiki's Heatmaps and Recordings page
 * (v2-Heatmaps-and-Recordings): a heatmap drawn over a page, the Recordings
 * report, and the player replaying a recording. Writes
 * docs-screenshots/heatmaps-and-recordings/. Run only by the Docs screenshots
 * workflow, as docs-screenshots.spec.js is.
 *
 * Both overlays draw on the tracked site's own page. The seeded site is
 * www.example.com, so its pages are served here by page.route(): a store's
 * pages carrying the tag of this install, as a tracked site's would.
 *
 * The clicks and the recordings are seeded on the elements of those pages:
 * beforeAll opens each page (without the tag), measures where its buttons and
 * links are, and hands the boxes to docs_screenshots_helper.php, with each
 * element's anchor as the tracker computes it (ElementAnchor.js).
 */
const fs = require('fs');
const { join } = require('path');
const { test, expect } = require('@playwright/test');
const { adminLogin } = require('./docs-screenshots-lib.js');
const lib = require('./docs-screenshots-lib.js');
const { helper, settle, PERIOD } = lib;

const SELFHOST = process.env.OWA_E2E_SELFHOST === '1';
const SHOTS = lib.shotsDir('heatmaps-and-recordings');
const SITE = 'www.example.com';

const shot = (target, name, opts = {}) => lib.shot(SHOTS, target, name, opts);

function installRoot(baseURL) {
    return baseURL.replace(/index\.php.*$/, '');
}

/** The store's stylesheet. */
const CSS = `
* { box-sizing: border-box; }
body { margin: 0; font: 15px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; color: #1f2a24; background: #fbfaf7; }
a { color: inherit; text-decoration: none; }
header { display: flex; align-items: center; gap: 32px; height: 64px; padding: 0 40px; background: #24453a; color: #fff; }
header .brand { font-weight: 700; font-size: 19px; letter-spacing: .01em; }
header nav { display: flex; gap: 24px; flex: 1; }
header nav a { opacity: .9; }
header .cart { border: 1px solid rgba(255,255,255,.5); border-radius: 18px; padding: 5px 14px; }
.wrap { width: 1200px; margin: 0 auto; padding: 24px 0 60px; }
.crumbs { font-size: 13px; color: #6b746f; margin-bottom: 8px; }
h1 { font-size: 30px; margin: 0 0 18px; }
.promo { display: flex; align-items: center; justify-content: space-between; background: #e9efe4; border-radius: 10px; padding: 16px 22px; margin-bottom: 26px; }
.btn { display: inline-block; border: 0; border-radius: 6px; padding: 11px 20px; font: inherit; font-weight: 600; cursor: pointer; background: #2f6b4f; color: #fff; }
.btn.ghost { background: transparent; color: #2f6b4f; border: 1px solid #2f6b4f; }
.cols { display: flex; gap: 32px; }
aside { width: 220px; flex: none; }
aside h3 { font-size: 14px; text-transform: uppercase; letter-spacing: .06em; color: #6b746f; margin: 0 0 8px; }
aside label { display: block; margin: 4px 0; }
aside .group { margin-bottom: 22px; }
.grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 24px; flex: 1; }
.card { background: #fff; border: 1px solid #e3e1da; border-radius: 10px; overflow: hidden; }
.card .img, .gallery .main, .thumbs span { background: linear-gradient(160deg, #cfe0d6, #9fbfae); position: relative; }
.card .img { display: block; height: 180px; }
.tent { position: absolute; left: 50%; bottom: 18%; width: 46%; height: 52%; transform: translateX(-50%); background: #e0793b; clip-path: polygon(50% 0, 100% 100%, 0 100%); }
.tent.blue { background: #3b6fa8; }
.tent.sand { background: #c9a66b; }
.card .body { padding: 14px 16px 18px; }
.card h2 { font-size: 17px; margin: 0 0 4px; }
.price { font-weight: 700; margin: 4px 0 12px; }
.muted { color: #6b746f; }
.product { display: flex; gap: 48px; }
.gallery { width: 620px; flex: none; }
.gallery .main { display: block; height: 440px; border-radius: 12px; }
.thumbs { display: flex; gap: 12px; margin-top: 12px; }
.thumbs span { width: 90px; height: 70px; border-radius: 8px; }
.info { flex: 1; }
.info .price { font-size: 24px; }
.swatches { display: flex; gap: 10px; margin: 8px 0 22px; }
.swatch { border: 1px solid #c9c6bd; border-radius: 6px; padding: 8px 14px; background: #fff; font: inherit; cursor: pointer; }
.swatch.on { border-color: #2f6b4f; box-shadow: 0 0 0 1px #2f6b4f; }
.actions { display: flex; gap: 12px; margin-bottom: 24px; }
.specs { border-top: 1px solid #e3e1da; margin-top: 8px; padding-top: 16px; }
.specs dt { float: left; width: 140px; color: #6b746f; }
.specs dd { margin: 0 0 6px 140px; }
`;

const HEADER = `<header>
  <a class="brand" href="/">Example Outdoor Supply</a>
  <nav><a href="/tents" id="nav-tents">Tents</a><a href="/backpacks">Backpacks</a><a href="/sleeping-bags">Sleeping Bags</a><a href="/blog">Blog</a></nav>
  <a class="cart" href="/cart" id="nav-cart">Cart (0)</a>
</header>`;

const PAGES = {
    '/tents': `
<div class="wrap">
  <div class="crumbs">Home / Tents</div>
  <h1>Tents</h1>
  <div class="promo"><span><b>Spring sale:</b> 15% off every tent for newsletter readers.</span><a class="btn ghost" href="/blog" id="newsletter">Sign up</a></div>
  <div class="cols">
    <aside>
      <div class="group"><h3>Sleeps</h3><label><input type="checkbox" id="f-2"> 1–2 people</label><label><input type="checkbox" id="f-4"> 3–4 people</label><label><input type="checkbox"> 5 or more</label></div>
      <div class="group"><h3>Season</h3><label><input type="checkbox"> 3-season</label><label><input type="checkbox"> 4-season</label></div>
      <div class="group"><h3>Weight</h3><label><input type="checkbox"> Under 2 kg</label><label><input type="checkbox"> 2–4 kg</label></div>
    </aside>
    <div class="grid">
      <div class="card"><a class="img" href="/tents/alpine-2"><span class="tent"></span></a><div class="body"><h2>Alpine 2 Backpacking Tent</h2><div class="muted">2 people · 1.6 kg</div><div class="price">$289.00</div><a class="btn" href="/tents/alpine-2" id="view-alpine-2">View</a></div></div>
      <div class="card"><a class="img" href="/tents/basecamp-4"><span class="tent blue"></span></a><div class="body"><h2>Basecamp 4 Family Tent</h2><div class="muted">4 people · 6.2 kg</div><div class="price">$349.00</div><a class="btn" href="/tents/basecamp-4" id="view-basecamp-4">View</a></div></div>
      <div class="card"><a class="img" href="/tents"><span class="tent sand"></span></a><div class="body"><h2>Ridge 1 Solo Shelter</h2><div class="muted">1 person · 0.9 kg</div><div class="price">$199.00</div><a class="btn" href="/tents" id="view-ridge-1">View</a></div></div>
    </div>
  </div>
</div>`,
    '/tents/alpine-2': `
<div class="wrap">
  <div class="crumbs">Home / Tents / Alpine 2</div>
  <div class="product">
    <div class="gallery"><a class="main" href="#gallery" id="gallery"><span class="tent" style="width:40%;height:50%"></span></a><div class="thumbs"><span></span><span></span><span></span><span></span></div></div>
    <div class="info">
      <h1>Alpine 2 Backpacking Tent</h1>
      <div class="muted">★★★★☆ <a href="#reviews" id="reviews-link">128 reviews</a></div>
      <div class="price">$289.00</div>
      <div>Colour</div>
      <div class="swatches"><button class="swatch on" id="colour-forest">Forest</button><button class="swatch" id="colour-sand">Sand</button></div>
      <div class="actions"><button class="btn" id="add-to-cart">Add to cart</button><button class="btn ghost" id="wish-list">Add to wish list</button></div>
      <p>A two-person, three-season tent that packs down to the size of a water bottle. Two doors, two vestibules and a single pole hub that pitches in under three minutes.</p>
      <dl class="specs" id="reviews"><dt>Sleeps</dt><dd>2 people</dd><dt>Weight</dt><dd>1.6 kg</dd><dt>Packed size</dt><dd>45 × 15 cm</dd><dt>Seasons</dt><dd>3</dd></dl>
    </div>
  </div>
</div>`,
};

/** The store's Profile id, from docs_screenshots_helper.php seed. */
let siteId = '';

/** A page of the store, with this install's tag when `root` is given. */
function storePage(path, root) {
    const tag = root ? `
<script>
  window.owa_track_automated_browsers = true;
  window.owa_baseUrl = ${JSON.stringify(root)};
  window.owa_cmds = window.owa_cmds || [];
  window.owa_cmds.push(['setSiteId', ${JSON.stringify(siteId)}]);
  (function () {
    var s = document.createElement('script');
    s.async = true;
    s.src = window.owa_baseUrl + 'public/base/dist/owa.tracker.js';
    (document.head || document.documentElement).appendChild(s);
  }());
</script>` : '';

    return `<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Example Outdoor Supply</title>
<style>${CSS}</style>${tag}</head><body>${HEADER}${PAGES[path]}</body></html>`;
}

/** Serve the store's pages, on http and https, from storePage(). */
async function routeStore(page, root) {
    await page.route(new RegExp(`^https?://${SITE.replace(/\./g, '\\.')}/`), (route) => {
        const path = new URL(route.request().url()).pathname;
        return PAGES[path]
            ? route.fulfill({ status: 200, contentType: 'text/html', body: storePage(path, root) })
            : route.fulfill({ status: 404, contentType: 'text/plain', body: 'Not found' });
    });
}

/** The tracker's ElementAnchor module, as a script that sets window.ElementAnchor. */
const ELEMENT_ANCHOR = fs.readFileSync(
    join(__dirname, '..', '..', 'modules', 'Base', 'src', 'tracker', 'ElementAnchor.js'), 'utf8')
    .replace('export const ElementAnchor =', 'window.ElementAnchor =');

/** The page boxes of a page's elements, by name: {x, y, w, h, tag, id, href, anchor}. */
async function measure(page, pagePath, ids) {
    await page.goto(`http://${SITE}${pagePath}`, { waitUntil: 'load' });
    await page.addScriptTag({ content: ELEMENT_ANCHOR });

    return page.evaluate((wanted) => {
        const out = {};
        for (const [name, id] of Object.entries(wanted)) {
            const el = document.getElementById(id);
            if (!el) continue;
            const r = el.getBoundingClientRect();
            out[name] = {
                x: Math.round(r.left + scrollX), y: Math.round(r.top + scrollY),
                w: Math.round(r.width), h: Math.round(r.height),
                tag: el.tagName.toLowerCase(), id, href: el.getAttribute('href') || '',
                anchor: window.ElementAnchor.hash(window.ElementAnchor.path(el)),
            };
        }
        return out;
    }, ids);
}

/*
 * The store's pages are on www.example.com and fetch from the install on
 * 127.0.0.1; Chrome's Local Network Access check refuses that before CORS is
 * consulted (see overlay-cross-origin.spec.js). Top-level: it is a launch option.
 */
test.use({
    launchOptions: { args: ['--disable-features=LocalNetworkAccessChecks'] },
});

test.describe('docs screenshots: heatmaps and recordings @docs-screenshots', () => {

    test.skip(!SELFHOST,
        'Seeds its own site, clicks and recordings; runs only under the self-host e2e runner (OWA_E2E_SELFHOST=1).');

    test.use({
        viewport: { width: 1280, height: 800 },
        colorScheme: 'light',
        reducedMotion: 'reduce',
    });

    let fx;

    test.beforeAll(async ({ browser }) => {
        test.setTimeout(300_000);
        fs.mkdirSync(SHOTS, { recursive: true });
        fx = helper('seed');
        siteId = fx.site_id;

        const context = await browser.newContext({ viewport: { width: 1280, height: 800 } });
        const page = await context.newPage();
        await routeStore(page, null);

        const tents = await measure(page, '/tents', {
            alpine: 'view-alpine-2', basecamp: 'view-basecamp-4', ridge: 'view-ridge-1',
            signup: 'newsletter', nav: 'nav-tents', cart: 'nav-cart', two: 'f-2', four: 'f-4',
        });
        const product = await measure(page, '/tents/alpine-2', {
            gallery: 'gallery', forest: 'colour-forest', sand: 'colour-sand',
            cart: 'add-to-cart', wish: 'wish-list', reviews: 'reviews-link',
        });

        await context.close();

        const weights = { alpine: 14, basecamp: 8, ridge: 3, signup: 5, nav: 2, cart: 2, two: 4, four: 3 };
        const points = Object.entries(tents).map(([name, box]) => ({ ...box, weight: weights[name] || 1 }));

        fx.clicks = helper('clicks', JSON.stringify(points));
        fx.recordings = helper('recordings', JSON.stringify({ '/tents': tents, '/tents/alpine-2': product }));
    });

    test.afterAll(() => {
        helper('cleanup');
    });

    test.beforeEach(async ({ page }) => {
        test.setTimeout(150_000);
        await adminLogin(page);
    });

    /** Where a launcher link sends the browser: the store page, on http, with the overlay's fragment. */
    async function launched(page, href) {
        const response = await page.request.get(href, { maxRedirects: 0 });
        const location = response.headers()['location'];

        expect(location, `the launcher did not redirect (status ${response.status()})`).toBeTruthy();

        return location.replace(/^https:/, 'http:');
    }

    test('a heatmap over the Tents page', async ({ page }, testInfo) => {
        await page.goto(`?owa_do=base.report&owa_reportId=pages&owa_siteId=${fx.site_id}&owa_period=${PERIOD}`,
            { waitUntil: 'networkidle' });

        await page.locator('[data-ui="widget:dim"]')
            .getByRole('button', { name: 'Actions for /tents', exact: true }).click();
        const href = await page.locator('[role="menu"] a[data-action="pathHeatmap"]').getAttribute('href');

        await routeStore(page, installRoot(testInfo.project.use.baseURL));
        await page.goto(await launched(page, new URL(href, page.url()).href), { waitUntil: 'load' });

        await expect(page.locator('[data-ui="overlay:panel"]')).toBeVisible({ timeout: 20_000 });

        await expect.poll(() => page.evaluate(() => {
            const c = document.querySelector('#owa_heatmap');
            if (!c || !c.width || !c.height) return 0;
            const d = c.getContext('2d').getImageData(0, 0, c.width, c.height).data;
            let painted = 0;
            for (let k = 3; k < d.length; k += 16) if (d[k] > 0) painted++;
            return painted;
        }), { timeout: 20_000, message: 'the heatmap drew nothing' }).toBeGreaterThan(0);

        await page.getByRole('button', { name: 'Stats' }).click();
        await expect(page.locator('[data-ui="overlay:stats"]')).toBeVisible();
        await page.mouse.move(5, 795);
        await page.waitForTimeout(500);

        await shot(page, 'heatmap');
    });

    test('the Recordings report, and the player', async ({ page }, testInfo) => {
        await page.goto(`?owa_do=base.report&owa_reportId=domstreams&owa_siteId=${fx.site_id}&owa_period=${PERIOD}`,
            { waitUntil: 'networkidle' });
        await expect(page.locator('[data-ui="grid-row"]')).toHaveCount(fx.recordings.recordings.length, { timeout: 20_000 });
        await settle(page);

        await shot(page, 'recordings');

        const row = page.locator('[data-ui="grid-row"]', { hasText: `${SITE}/tents/alpine-2` }).first();
        const href = await row.getByRole('link', { name: 'Play' }).getAttribute('href');

        await routeStore(page, installRoot(testInfo.project.use.baseURL));
        await page.goto(await launched(page, new URL(href, page.url()).href), { waitUntil: 'load' });

        const status = page.locator('[data-ui="overlay:status"]');
        await expect(status).toHaveText('Ready.', { timeout: 20_000 });

        await page.getByRole('button', { name: 'Play', exact: true }).click();
        await expect(page.locator('[data-ui="overlay:click-marker"]').first()).toBeVisible({ timeout: 60_000 });
        await page.waitForTimeout(400);
        await page.mouse.move(5, 795);

        await shot(page, 'player');
    });
});
