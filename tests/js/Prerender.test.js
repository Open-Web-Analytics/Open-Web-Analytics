/**
 * A prerendered page runs the queue only once it is shown: a page loaded in
 * the background and never shown sends nothing and sets no cookie.
 */

global.__webpack_public_path__ = '';

const BASE_URL = 'https://owa.example.test/';

let sent = [];
let restore = [];

function spyOnTransports() {
    sent = [];

    const OrigImage = global.Image;
    global.Image = class {
        set src(v) { sent.push(String(v)); }
    };

    const origFetch = global.fetch;
    global.fetch = (url, init) => {
        sent.push(String(url) + '?' + String((init && init.body) || ''));
        return Promise.resolve({ ok: true, json: () => ({}) });
    };

    const origBeacon = Object.getOwnPropertyDescriptor(navigator, 'sendBeacon');
    Object.defineProperty(navigator, 'sendBeacon', {
        configurable: true,
        value: (url, body) => { sent.push(String(url) + '?' + String(body || '')); return true; },
    });

    restore = [
        () => { global.Image = OrigImage; },
        () => { global.fetch = origFetch; },
        () => {
            if (origBeacon) { Object.defineProperty(navigator, 'sendBeacon', origBeacon); } else { delete navigator.sendBeacon; }
        },
    ];
}

let site = 'prerender-site';
let siteNumber = 0;

function pageViews() {
    return sent.filter((s) => /[?&]e_t=page_view(&|$)/.test(s)
        && new RegExp('[?&]site=' + site + '(&|$)').test(s));
}


function load(cmds) {
    global.owa_cmds = cmds;
    window.owa_cmds = cmds;
    require('../../modules/Base/src/tracker/tracker-dom.js');
}

function queue() {
    return [['setSiteId', site], ['trackPageView']];
}

/** document.prerendering, as a browser loading the page in the background reports it. */
function setPrerendering(value) {
    Object.defineProperty(document, 'prerendering', { configurable: true, get: () => value });
}


beforeEach(() => {
    siteNumber += 1;
    site = 'prerender-site-' + siteNumber;
    window.owa_baseUrl = BASE_URL;
    Object.defineProperty(document, 'domain', { configurable: true, get() { return 'prerender.example'; } });
    spyOnTransports();
});

afterEach(() => {
    restore.forEach((fn) => fn());
    document.cookie.split(';').forEach((c) => {
        const name = c.split('=')[0].trim();
        if (name) { document.cookie = name + '=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/'; }
    });
    delete document.prerendering;
    delete window.owa_baseUrl;
    delete window.owa_cmds;
    delete global.owa_cmds;
    delete window.OWATracker;
    jest.resetModules();
});

describe('a prerendered page', () => {

    test('sends nothing and sets no cookie while it is not shown', () => {
        setPrerendering(true);

        load(queue());

        expect(pageViews()).toHaveLength(0);
        expect(Array.isArray(window.owa_cmds)).toBe(true);
        expect(document.cookie).not.toMatch(/owa_/);
    });

    test('runs the queue when it is shown, commands pushed meanwhile included', () => {
        setPrerendering(true);

        load(queue());
        window.owa_cmds.push(['setOption', 'unusedByThisTest', true]);

        setPrerendering(false);
        document.dispatchEvent(new Event('prerenderingchange'));

        expect(pageViews()).toHaveLength(1);
        expect(typeof window.owa_cmds.process).toBe('function');
    });

    test('a second prerenderingchange does not run it again', () => {
        setPrerendering(true);

        load(queue());

        setPrerendering(false);
        document.dispatchEvent(new Event('prerenderingchange'));
        document.dispatchEvent(new Event('prerenderingchange'));
        document.dispatchEvent(new Event('visibilitychange'));

        expect(pageViews()).toHaveLength(1);
    });

    test('a visibilitychange while still prerendering runs nothing', () => {
        setPrerendering(true);

        load(queue());
        document.dispatchEvent(new Event('visibilitychange'));

        expect(pageViews()).toHaveLength(0);
    });
});

describe('a browser that reports prerendering as a visibility state', () => {

    afterEach(() => { delete document.visibilityState; });

    test('runs the queue once the page is visible', () => {
        let state = 'prerender';
        Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => state });

        load(queue());
        expect(pageViews()).toHaveLength(0);

        state = 'visible';
        document.dispatchEvent(new Event('visibilitychange'));

        expect(pageViews()).toHaveLength(1);
    });
});

describe('a page that is not prerendered', () => {

    test('runs the queue at once', () => {
        setPrerendering(false);

        load(queue());

        expect(pageViews()).toHaveLength(1);
    });
});
