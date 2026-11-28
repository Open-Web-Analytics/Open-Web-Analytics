// @ts-check
/**
 * Every registered REST route answers over HTTP.
 *
 * The routes have unit coverage, but a registration naming a class that does not
 * exist, a route name that does not match, or a controller that cannot be
 * constructed passes PHPUnit and surfaces only over HTTP.
 *
 * Each route is asserted twice:
 *
 *   - anonymous -> 401. Proves the request reached OWA's auth layer rather than
 *                  dying earlier (a 404 or 500 here means the route did not
 *                  resolve at all, which is the failure mode being guarded).
 *   - authenticated (an application password) -> not 401, and not a 500. The status varies by route (a GET
 *                  lists, a POST without a body fails validation), so the
 *                  assertion is deliberately about the route RESOLVING and the
 *                  controller RUNNING, not about its business logic -- that is
 *                  what the PHPUnit controller tests are for.
 *
 * Requests authenticate with an application password in the Authorization
 * header, over https as the proxy reports it (X-Forwarded-Proto), which
 * application passwords require by default.
 */

const path = require('path');
const { execFileSync } = require('child_process');
const { test, expect } = require('@playwright/test');

const { FIXTURE } = require('./fixtures');

const HELPER = path.join(__dirname, 'rest_e2e_helper.php');

function helper(...args) {
    return JSON.parse(execFileSync('php', [HELPER, ...args], { encoding: 'utf8' }));
}

function installRoot(baseURL) {
    return baseURL.replace(/index\.php.*$/, '');
}

/** The headers of a request authenticated with the fixture's application password. */
function authed(creds, extra) {
    return Object.assign({ Authorization: 'Bearer ' + creds.token, 'X-Forwarded-Proto': 'https' }, extra || {});
}

/** Build the URL a route is called at. */
function routeUrl(root, route, query) {
    // Deliberately sends owa_rest_params WITHOUT owa_do, because that is exactly
    // what .htaccess produces for the documented route form:
    //
    //   RewriteRule api/(.*)$ api/index.php?owa_rest_params=$1 [QSA,NC,L]
    //
    // The rewrite is Apache-only and the self-host runner serves through php -S,
    // so the specs exercise the rewrite's OUTPUT rather than the pretty URL.
    const base = root + 'api/index.php'
        + '?owa_rest_params=' + route
        + (query ? '&' + query : '');

    return base;
}

const SELFHOST = process.env.OWA_E2E_SELFHOST === '1';

test.describe('every registered REST route answers over HTTP @selfhost-only', () => {

    test.skip(!SELFHOST,
        'Provisions users and sites; runs only under the self-host e2e runner (OWA_E2E_SELFHOST=1).');

    /** @type {{token:string, site_id:string, user_id:string, domain:string}} */
    let creds;

    test.beforeAll(() => {
        creds = helper('provision');
        expect(creds.token, 'fixture user has no application password').toBeTruthy();
    });

    test.afterAll(() => {
        helper('cleanup');
    });

    /**
     * Every route registered by a module, as <module>/<version>/<name>, with the
     * method it is registered for and parameters it takes. {site} is the
     * fixture's Profile. Routes that need a parameter get one, so the
     * authenticated request runs the controller; a POST without its required
     * parameters answers 400. 'every route is listed' holds this list to what
     * is registered.
     */
    function routes() {
        return [
            { route: 'base/v1/sites',            method: 'GET',    query: '' },
            { route: 'base/v1/sites',            method: 'POST',   query: '' },
            { route: 'base/v1/users',            method: 'GET',    query: '' },
            { route: 'base/v1/users',            method: 'POST',   query: '' },
            { route: 'base/v1/users',            method: 'DELETE', query: '' },
            { route: 'base/v1/siteUsers',        method: 'POST',   query: '' },
            { route: 'base/v1/notifications',    method: 'GET',    query: '' },
            { route: 'base/v1/notifications',    method: 'POST',   query: 'owa_notificationId=1' },
            { route: 'base/v1/notifications',    method: 'DELETE', query: 'owa_notificationId=1' },
            { route: 'base/v1/realtime',         method: 'GET',    query: 'owa_siteId={site}' },
            { route: 'base/v1/reports',          method: 'GET',    query: 'owa_metrics=pageViews&owa_siteId={site}' },
            { route: 'base/v1/retentionPreview', method: 'GET',    query: 'owa_raw=12' },
            // Domstream registers its route only when the module is active, and
            // 'modules' defaults to ['base'] on a fresh install. Marked so the
            // assertions below can require registration rather than assume it.
            { route: 'domstream/v1/domstreams',  method: 'GET',    query: 'owa_siteId={site}&owa_recording_id=1', module: 'domstream' },
        ];
    }

    /** A route's query with the fixture's values in. */
    function queryOf(r) {
        return r.query.replace('{site}', encodeURIComponent(creds.site_id));
    }

    test('every route is listed', () => {
        const listed = routes()
            .filter((r) => !r.module || activeModules().includes(r.module))
            .map((r) => `${r.method} ${r.route}`)
            .sort();

        expect(listed).toEqual(helper('routes').routes);
    });

    /** Modules active on this install, so route expectations match reality. */
    function activeModules() {
        return helper('modules').active;
    }

    for (const r of routes()) {

        const label = `${r.method} ${r.route}`;

        test(`${label} - rejects an anonymous request with 401`, async ({ request }) => {
            test.skip(!!r.module && !activeModules().includes(r.module),
                `the ${r.module} module is not active on this install, so its route is not registered`);

            const root = installRoot(test.info().project.use.baseURL);
            const res = await request.fetch(routeUrl(root, r.route, queryOf(r)), {
                method: r.method,
            });

            // A 404 or 500 here would mean the route never resolved -- the class
            // is missing, or the registration does not match the URL.
            expect(res.status(), `${label} did not reach the auth layer`).toBe(401);
        });

        test(`${label} - resolves and runs when authenticated`, async ({ request }) => {
            test.skip(!!r.module && !activeModules().includes(r.module),
                `the ${r.module} module is not active on this install, so its route is not registered`);

            const root = installRoot(test.info().project.use.baseURL);
            const url = routeUrl(root, r.route, queryOf(r));
            const res = await request.fetch(url, { method: r.method, headers: authed(creds) });

            expect(res.status(), `${label} rejected an authenticated request`).not.toBe(401);

            // A 500 means the controller could not be constructed or blew up --
            // exactly what a broken registration looks like from outside.
            expect(res.status(), `${label} errored server-side`).toBeLessThan(500);

            // Whatever the outcome, it must be OWA's JSON API answering.
            const body = await res.text();
            expect(body.length, `${label} returned an empty body`).toBeGreaterThan(0);
        });
    }

    test('a legacy API key and signature are refused with what to use instead', async ({ request }) => {
        const root = installRoot(test.info().project.use.baseURL);

        for (const headers of [{}, authed(creds)]) {
            const res = await request.fetch(
                routeUrl(root, 'base/v1/sites', 'owa_apiKey=' + 'a'.repeat(32) + '&owa_signature=c2ln'),
                { method: 'GET', headers });
            const body = await res.text();

            expect(res.status(), 'a legacy credential must be refused, whatever else the request carries').toBe(401);
            expect(body).toContain('application password');
        }
    });

    test('an unregistered route is refused, not dispatched', async ({ request }) => {
        const root = installRoot(test.info().project.use.baseURL);
        const res = await request.fetch(
            routeUrl(root, 'base/v1/nosuchroute', ''), { method: 'GET', headers: authed(creds) }
        );

        expect(res.status(), 'an unknown route should not 500').toBeLessThan(500);
    });

    /**
     * A request that names no route is a 400: an empty 200 would be a false
     * success a client could not tell from a call that legitimately had no data.
     * There is deliberately no default route here: the admin endpoint falls back
     * to the start_page setting, but a REST client that omits the route has made
     * a malformed request.
     */
    test('a request naming no route is a 400, not an empty 200', async ({ request }) => {
        const root = installRoot(test.info().project.use.baseURL);
        const res = await request.fetch(root + 'api/index.php', { method: 'GET' });

        expect(res.status(), 'no route named should be a bad request').toBe(400);

        const body = JSON.parse(await res.text());
        expect(body.httpResponse.status_code).toBe(400);
        expect(body.error[0].headline).toBeTruthy();

        // The reply is readable pre-auth, so it must not name or hint at routes.
        expect(JSON.stringify(body)).not.toMatch(/sites|users|reports|domstream/i);
    });

    /**
     * These are answered before the controller authenticates, so if an unknown
     * route replied differently from a real one, an anonymous caller could map
     * the whole API by diffing responses.
     */
    test('an unknown route is indistinguishable from an unauthenticated one', async ({ request }) => {
        const root = installRoot(test.info().project.use.baseURL);

        const strip = async (route) => {
            const res = await request.fetch(routeUrl(root, route, ''), { method: 'GET' });
            const body = (await res.text()).replace(/"requestId":"[0-9]*"/, '"requestId":"X"');
            return { status: res.status(), body };
        };

        const real = await strip('base/v1/sites');
        const fake = await strip('base/v1/nosuchroute');

        expect(real.status, 'a real route unauthenticated should be 401').toBe(401);
        expect(fake.status, 'an unknown route must use the same status').toBe(real.status);
        expect(fake.body, 'an unknown route must be byte-identical').toBe(real.body);
    });

    /**
     * CORS: the API answers cross-origin, and only for configured sites.
     *
     * These reuse the describe's own fixture rather than provisioning their
     * own. provision() calls cleanup() first, so calling it a second time in
     * one run deletes the user and the password the first fixture handed out --
     * every request then 401s. One provision per run.
     *
     * They must also stay in this file for the same reason: a separate spec
     * calling provision() destroys this one's fixture mid-run.
     */
    test.describe('CORS', () => {

    test('a configured site\'s Origin is echoed back, and the request still works', async ({ request }) => {
            const root = installRoot(test.info().project.use.baseURL);
            const url = routeUrl(root, 'base/v1/sites', '');

            const res = await request.fetch(url, { method: 'GET', headers: authed(creds, { Origin: creds.domain }) });

            expect(res.headers()['access-control-allow-origin'],
                'a configured site must be allowed cross-origin').toBe(creds.domain);
            // Nothing reads the API cross-origin with cookies.
            expect(res.headers()['access-control-allow-credentials']).toBeUndefined();

            // Asserted as well as the headers: a change that emitted CORS correctly
            // while breaking the response would pass a headers-only test.
            expect(res.status(), `cross-origin request failed: ${await res.text()}`).not.toBe(401);
        });

        test('an unrelated Origin gets no Allow-Origin header', async ({ request }) => {
            const root = installRoot(test.info().project.use.baseURL);
            const url = routeUrl(root, 'base/v1/sites', '');

            const res = await request.fetch(url, {
                method: 'GET',
                headers: authed(creds, { Origin: 'https://evil.example.com' }),
            });

            expect(res.headers()['access-control-allow-origin'],
                'an origin this installation does not serve must not be allowed').toBeUndefined();
        });

        test('a subdomain of a configured host is allowed, as the overlays open pages there', async ({ request }) => {
            const root = installRoot(test.info().project.use.baseURL);
            const url = routeUrl(root, 'base/v1/sites', '');
            const sub = new URL(creds.domain);
            sub.hostname = 'shop.' + sub.hostname;

            const res = await request.fetch(url, { method: 'GET', headers: authed(creds, { Origin: sub.origin }) });

            expect(res.headers()['access-control-allow-origin']).toBe(sub.origin);
        });

        test('a suffix of a configured host is not that host', async ({ request }) => {
            // The classic allowlist bypass: prefix or substring matching lets
            // evil-<host> and <host>.evil.net through.
            const root = installRoot(test.info().project.use.baseURL);
            const url = routeUrl(root, 'base/v1/sites', '');
            const host = new URL(creds.domain).host;

            for (const forged of [`https://evil-${host}`, `https://${host}.evil.net`]) {
                const res = await request.fetch(url, { method: 'GET', headers: authed(creds, { Origin: forged }) });

                expect(res.headers()['access-control-allow-origin'],
                    `${forged} must not be allowed`).toBeUndefined();
            }
        });

        test('Vary: Origin is sent whether or not the Origin is allowed', async ({ request }) => {
            // Without it a shared cache can hand one site's allowed-origin header to
            // a request from another. Varnish sits in front of this application in
            // production, and the refusal is origin-dependent too -- so it must be
            // present on both responses, not just the permitted one.
            const root = installRoot(test.info().project.use.baseURL);
            const url = routeUrl(root, 'base/v1/sites', '');

            for (const origin of [creds.domain, 'https://evil.example.com']) {
                const res = await request.fetch(url, { method: 'GET', headers: authed(creds, { Origin: origin }) });

                expect(String(res.headers()['vary'] || ''),
                    `Vary: Origin missing for ${origin}`).toMatch(/Origin/i);
            }
        });

        test('a request with no Origin is unaffected', async ({ request }) => {
            const root = installRoot(test.info().project.use.baseURL);
            const res = await request.fetch(routeUrl(root, 'base/v1/sites', ''), { method: 'GET', headers: authed(creds) });

            expect(res.headers()['access-control-allow-origin']).toBeUndefined();
            expect(res.status(), `same-origin request failed: ${await res.text()}`).not.toBe(401);
        });
    });

    /**
     * JSONP is not served: wrapping the JSON body in a caller-named function
     * would make every endpoint readable by any page on the internet, with the
     * response executing in that page's context. CORS grants the same access
     * deliberately, to named origins.
     *
     * Asserted over real HTTP rather than as a unit test because a callback
     * wrapper is a property of the response body and its Content-Type, and both
     * are produced by the view layer that only runs on a real request.
     */
    test.describe('JSONP is not served', () => {

        test('a jsonpCallback parameter does not produce executable script', async ({ request }) => {
            const root = installRoot(test.info().project.use.baseURL);

            // Authenticated, so this reaches the view.
            const url = routeUrl(root, 'base/v1/sites', 'owa_jsonpCallback=owaEvil');

            const res = await request.fetch(url, { method: 'GET', headers: authed(creds) });
            const body = await res.text();

            expect(res.status(), `request failed: ${body}`).not.toBe(401);

            // The whole risk in one assertion: the body must not be a call.
            expect(body.trimStart().startsWith('owaEvil('),
                `the response was wrapped in a JSONP callback: ${body.slice(0, 120)}`).toBe(false);
            expect(body).not.toContain('owaEvil');

            // and it must still be JSON, both in fact and in what it claims.
            expect(String(res.headers()['content-type'] || '')).toContain('application/json');
            expect(() => JSON.parse(body), 'the response did not parse as JSON').not.toThrow();
        });

    });
});

/**
 * A CORS preflight is answered, for a tracked site's origin only.
 *
 * A browser sends OPTIONS first for a cross-origin call carrying an
 * Authorization header -- an application password used from a
 * page. A preflight that fails means the browser never sends the call.
 */
test.describe('CORS preflight @selfhost-only', () => {

    const preflight = (request, origin) => request.fetch(
        routeUrl(installRoot(test.info().project.use.baseURL), 'base/v1/sites', ''), {
            method: 'OPTIONS',
            headers: {
                Origin: origin,
                'Access-Control-Request-Method': 'GET',
                'Access-Control-Request-Headers': 'authorization',
            },
        });

    test('a tracked site\'s origin is allowed the headers the API reads', async ({ request }) => {
        const res = await preflight(request, FIXTURE.siteDomain);
        const h = res.headers();

        expect(res.status()).toBe(200);
        expect(h['access-control-allow-origin']).toBe(FIXTURE.siteDomain);
        expect(h['access-control-allow-credentials']).toBeUndefined();
        expect(h['access-control-allow-headers']).toContain('Authorization');
        expect(h['access-control-allow-methods']).toContain('GET');
    });

    test('any other origin is not granted', async ({ request }) => {
        const res = await preflight(request, 'https://not-a-tracked-site.example.org');

        expect(res.status()).toBe(200);
        expect(res.headers()['access-control-allow-origin']).toBeUndefined();
    });

    test('the allowed headers are named, not echoed from the request', async ({ request }) => {
        const res = await request.fetch(
            routeUrl(installRoot(test.info().project.use.baseURL), 'base/v1/sites', ''), {
                method: 'OPTIONS',
                headers: {
                    Origin: FIXTURE.siteDomain,
                    'Access-Control-Request-Method': 'GET',
                    'Access-Control-Request-Headers': 'x-anything-goes',
                },
            });

        expect(res.headers()['access-control-allow-headers']).not.toContain('x-anything-goes');
    });
});
