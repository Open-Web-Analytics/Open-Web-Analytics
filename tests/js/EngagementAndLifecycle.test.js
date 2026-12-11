import { OWATracker } from '../../modules/Base/src/tracker/Tracker.js';
import { OWA_instance as OWA } from '../../modules/Base/src/common/owa.js';

/**
 * Engagement deltas and the page lifecycle.
 *
 * The tracker bound NONE of these events before -- visibilitychange, pagehide,
 * pageshow, popstate and hashchange had zero occurrences in Tracker.js -- so
 * there was no engagement measurement, no SPA page view and no bfcache
 * handling. These pin the three decisions that are easy to undo: that what goes
 * on the wire is a DELTA, that hidden time does not count, and that a route
 * change is a page view while a bfcache restore is not.
 */

function newTracker() {
    const t = new OWATracker({ cookie_domain_set: true, cookie_domain: '.eng.example' });
    t.setSiteId('engagement-site');
    return t;
}

/** Capture what reaches the innermost send, without a transport. */
function captureSends(t) {
    const sent = [];
    t.logEvent = (properties) => { sent.push(properties); };
    return sent;
}

/** Move the tracker's clock without waiting for real time to pass. */
function atTime(t, ms) {
    t.getTime = () => ms;
}

let hidden;

beforeEach(() => {
    OWA.setSetting('loggerPause', false);

    hidden = 'visible';
    // jsdom answers false; a page being read has focus.
    document.hasFocus = () => true;
    Object.defineProperty(document, 'visibilityState', {
        configurable: true,
        get() { return hidden; },
    });
});

describe('engagement deltas', () => {

    test('the delta is consumed, so the same milliseconds cannot ride two beacons', () => {
        const t = newTracker();

        atTime(t, 1000);
        t.resetEngagement();

        atTime(t, 4000);
        expect(t.consumeEngagementDelta()).toBe(3000);

        // Nothing new has accrued.
        expect(t.consumeEngagementDelta()).toBe(0);

        atTime(t, 4500);
        expect(t.consumeEngagementDelta()).toBe(500);
    });

    test('hidden time does not count', () => {
        const t = newTracker();

        atTime(t, 1000);
        t.resetEngagement();

        atTime(t, 3000);
        t.pauseEngagement();

        // An hour in a background tab.
        atTime(t, 3000 + 3600000);
        t.startEngagement();

        atTime(t, 3000 + 3600000 + 500);

        expect(t.consumeEngagementDelta()).toBe(2500,
            'Two seconds before the hide and half a second after it -- not the hour between.');
    });

    test('the residue is delivered once, at hide, as a user_engagement event', () => {
        const t = newTracker();
        const sent = captureSends(t);

        atTime(t, 1000);
        t.resetEngagement();
        atTime(t, 9000);

        t.trackEngagement();

        expect(sent).toHaveLength(1);
        expect(sent[0].event_type).toBe('user_engagement');
        expect(sent[0].engagement_msec).toBe(8000);

        // A second hide with nothing accrued sends nothing: the residue is
        // delivered once, and an empty one is not an event.
        t.trackEngagement();
        expect(sent).toHaveLength(1);
    });

    test('an ordinary event carries the delta too, so losing one beacon costs one increment', () => {
        const t = newTracker();
        const sent = captureSends(t);

        atTime(t, 1000);
        t.resetEngagement();
        atTime(t, 2500);

        t.trackCustomEvent('signup');

        expect(sent[0].engagement_msec).toBe(1500);
    });

    /*
     * What accrues before the first page view is the gap between the tracker
     * being built and the snippet asking for one -- not reading time. The clock
     * restarts there.
     */
    test('the first page view carries no engagement, and the clock restarts at it', () => {
        const t = newTracker();
        const sent = captureSends(t);

        atTime(t, 1000);
        t.resetEngagement();
        atTime(t, 2500);

        t.trackPageView('https://eng.example/a');
        expect(sent[0].engagement_msec).toBeUndefined();

        atTime(t, 4000);
        t.trackCustomEvent('signup');
        expect(sent[1].engagement_msec).toBe(1500, 'counted from the page view, not from 1000');
    });

    test('a later page view carries what accrued since the last report', () => {
        const t = newTracker();
        const sent = captureSends(t);

        atTime(t, 0);
        t.resetEngagement();
        t.trackPageView('https://eng.example/a');

        atTime(t, 3000);
        t.trackPageView('https://eng.example/b');

        expect(sent[1].engagement_msec).toBe(3000);
    });

    /*
     * UNDER A SECOND IS NOT AN EVENT. The residue is not dropped, though: it
     * stays unreported and the next event carries it.
     */
    test('a residue under one second sends nothing, and rides the next event', () => {
        const t = newTracker();
        const sent = captureSends(t);

        atTime(t, 0);
        t.resetEngagement();

        atTime(t, 500);
        t.trackEngagement();
        expect(sent).toHaveLength(0);

        t.startEngagement();
        atTime(t, 1500);
        t.trackCustomEvent('signup');

        expect(sent[0].engagement_msec).toBe(1500, 'the 500 ms before the hide, and the second after it');
    });

    test('one second exactly is sent', () => {
        const t = newTracker();
        const sent = captureSends(t);

        atTime(t, 0);
        t.resetEngagement();
        atTime(t, 1000);
        t.trackEngagement();

        expect(sent).toHaveLength(1);
        expect(sent[0].engagement_msec).toBe(1000);
    });

    test('an event carries no engagement when none has accrued', () => {
        const t = newTracker();
        const sent = captureSends(t);

        atTime(t, 1000);
        t.resetEngagement();

        t.trackPageView('https://eng.example/a');

        expect(sent[0].engagement_msec).toBeUndefined();
    });
});

describe('page lifecycle', () => {

    /*
     * THE HELD DEPTH GOES WITH THE PAGE: on hide, since a phone may never fire
     * pagehide, and on pagehide for a browser that unloads without hiding.
     */
    test('hiding the page sends the deepest depth reached', () => {
        const t = newTracker();
        const sent = captureSends(t);

        t.getScrollingPosition = () => ({ x: 0, y: 0 });
        t.resetScrollDepth();
        t.getScrollingPosition = () => ({ x: 0, y: 600 });
        t.getScrollDepth = () => 78;
        t.checkScrollDepth();

        hidden = 'hidden';
        document.dispatchEvent(new Event('visibilitychange'));
        window.dispatchEvent(new Event('pagehide'));

        expect(sent.filter(e => e.event_type === 'scroll').map(e => e.scroll_depth)).toEqual([75]);
    });

    /*
     * A visible window behind another application, or on a second monitor, is
     * not being read. Blur pauses the clock and sends nothing; focus resumes it.
     */
    test('blur pauses the clock without sending; focus resumes it', () => {
        const t = newTracker();
        const sent = captureSends(t);

        atTime(t, 0);
        t.resetEngagement();

        atTime(t, 3000);
        window.dispatchEvent(new Event('blur'));
        expect(sent).toHaveLength(0, 'a blur is a pause, not a report');

        atTime(t, 13000);
        window.dispatchEvent(new Event('focus'));

        atTime(t, 15000);
        hidden = 'hidden';
        document.dispatchEvent(new Event('visibilitychange'));

        expect(sent).toHaveLength(1);
        expect(sent[0].engagement_msec).toBe(5000, 'three seconds before the blur and two after the focus');
    });

    test('a page loaded without focus does not count until it gets focus', () => {
        document.hasFocus = () => false;

        let now = 0;
        const clock = jest.spyOn(OWATracker.prototype, 'getTime').mockImplementation(() => now);

        try {
            const t = newTracker();
            const sent = captureSends(t);

            now = 10000;
            window.dispatchEvent(new Event('focus'));

            now = 12000;
            hidden = 'hidden';
            document.dispatchEvent(new Event('visibilitychange'));

            expect(sent[0].engagement_msec).toBe(2000, 'counted from the focus, not from the load');
        } finally {
            clock.mockRestore();
        }
    });

    /*
     * THE PRODUCTION PATH. A tracker built the way a page builds it -- the
     * constructor and the snippet's commands, nothing else -- must measure
     * engagement. Nothing called bindPageLifecycleEvents() outside these tests,
     * which called it by hand, so on a real page the clock never started and no
     * user_engagement was ever sent.
     */
    test('a tracker built the way a page builds it sends the residue on hide', () => {
        let now = 1000;
        const clock = jest.spyOn(OWATracker.prototype, 'getTime').mockImplementation(() => now);

        try {
            const t = newTracker();
            const sent = captureSends(t);

            for (const cmd of ['trackPageView', 'trackClicks', 'trackForms', 'trackScroll', 'trackSiteSearch']) {
                t[cmd]();
            }

            now = 31000;
            hidden = 'hidden';
            document.dispatchEvent(new Event('visibilitychange'));

            const engagement = sent.filter(e => e.event_type === 'user_engagement');
            expect(engagement).toHaveLength(1);
            expect(engagement[0].engagement_msec).toBe(30000);
        } finally {
            clock.mockRestore();
        }
    });

    test('binding is once per tracker, so a hide is not sent twice', () => {
        const t = newTracker();
        const sent = captureSends(t);

        atTime(t, 0);
        t.resetEngagement();
        t.bindPageLifecycleEvents();
        t.bindPageLifecycleEvents();

        atTime(t, 4000);
        hidden = 'hidden';
        document.dispatchEvent(new Event('visibilitychange'));

        expect(sent.filter(e => e.event_type === 'user_engagement')).toHaveLength(1);
    });

    test('hiding the page delivers the residue; showing it restarts the clock', () => {
        const t = newTracker();
        const sent = captureSends(t);

        atTime(t, 0);
        t.resetEngagement();

        atTime(t, 5000);
        hidden = 'hidden';
        document.dispatchEvent(new Event('visibilitychange'));

        expect(sent).toHaveLength(1);
        expect(sent[0].event_type).toBe('user_engagement');
        expect(sent[0].engagement_msec).toBe(5000);

        // Away for a while, then back.
        atTime(t, 60000);
        hidden = 'visible';
        document.dispatchEvent(new Event('visibilitychange'));

        atTime(t, 62000);
        hidden = 'hidden';
        document.dispatchEvent(new Event('visibilitychange'));

        expect(sent).toHaveLength(2);
        expect(sent[1].engagement_msec).toBe(2000,
            'The 55 seconds the page was hidden are not reading time.');
    });

    test('a bfcache restore resumes the clock and does NOT count a page view', () => {
        const t = newTracker();
        const sent = captureSends(t);

        atTime(t, 0);
        t.resetEngagement();

        atTime(t, 1000);
        window.dispatchEvent(new Event('pagehide'));
        sent.length = 0;

        const restore = new Event('pageshow');
        Object.defineProperty(restore, 'persisted', { value: true });

        atTime(t, 30000);
        window.dispatchEvent(restore);

        expect(sent).toHaveLength(0,
            'The URL has not changed and the session has not restarted -- counting a page '
          + 'view here would inflate pageviews on every back button.');

        atTime(t, 33000);
        expect(t.consumeEngagementDelta()).toBe(3000,
            'The clock restarted at the restore, not at the hide.');
    });

    test('a fresh pageshow that is not a restore does nothing', () => {
        const t = newTracker();
        const sent = captureSends(t);

        t.resetEngagement();
        window.dispatchEvent(new Event('pageshow'));

        expect(sent).toHaveLength(0);
    });
});

describe('SPA route changes', () => {

    // The page store is shared by every tracker in the file; a title one test
    // sets is not another test's.
    beforeEach(() => { jest.useFakeTimers(); OWA.clearState('d'); });
    afterEach(() => { jest.useRealTimers(); });

    /** Let a route change settle, which is when its page view is sent. */
    const settle = () => jest.advanceTimersByTime(OWATracker.ROUTE_SETTLE_MSEC);

    test('pushState is a page view, once the URL has settled', () => {
        const t = newTracker();
        const sent = captureSends(t);

        t.trackRouteChanges();

        window.history.pushState({}, '', '/route-b');

        expect(sent.filter(e => e.event_type === 'page_view')).toHaveLength(0);

        settle();

        const views = sent.filter(e => e.event_type === 'page_view');
        expect(views).toHaveLength(1);
        expect(views[0].page_location).toContain('/route-b');
    });

    test('a replaceState that does not change the URL is not a route change', () => {
        const t = newTracker();

        window.history.pushState({}, '', '/route-c');

        const sent = captureSends(t);
        t.trackRouteChanges();

        window.history.replaceState({ filter: 'x' }, '', '/route-c');
        settle();

        expect(sent.filter(e => e.event_type === 'page_view')).toHaveLength(0,
            'replaceState is used to store UI state, and each of those is not a page view.');
    });

    test('the engagement of the route being LEFT is sent at the moment of leaving', () => {
        const t = newTracker();

        window.history.pushState({}, '', '/route-d');

        const sent = captureSends(t);
        atTime(t, 0);
        t.resetEngagement();
        t.trackRouteChanges();

        atTime(t, 7000);
        window.history.pushState({}, '', '/route-e');

        expect(sent).toHaveLength(1);
        expect(sent[0].event_type).toBe('user_engagement');
        expect(sent[0].engagement_msec).toBe(7000);

        settle();
        expect(sent[1].event_type).toBe('page_view');

        atTime(t, 7500);
        expect(t.consumeEngagementDelta()).toBe(500,
            'The new route starts its own clock at zero.');
    });

    test('binding twice does not double every route change', () => {
        const t = newTracker();

        window.history.pushState({}, '', '/route-f');

        const sent = captureSends(t);
        t.trackRouteChanges();
        t.trackRouteChanges();

        window.history.pushState({}, '', '/route-g');
        settle();

        expect(sent.filter(e => e.event_type === 'page_view')).toHaveLength(1);
    });

    /*
     * Frameworks set document.title AFTER pushState. A page view sent from
     * inside the patched call carried the previous screen's title.
     */
    test('the title is read when the page view is sent, not when the URL changed', () => {
        const t = newTracker();
        document.title = 'Screen One';
        window.history.pushState({}, '', '/screen-one');

        const sent = captureSends(t);
        t.trackRouteChanges();

        window.history.pushState({}, '', '/screen-two');
        jest.advanceTimersByTime(100);
        document.title = 'Screen Two';
        settle();

        const views = sent.filter(e => e.event_type === 'page_view');
        expect(views).toHaveLength(1);
        expect(views[0].page_title).toBe('Screen Two');
    });

    test('pushes inside the settle window are one page view, for the URL they settle on', () => {
        const t = newTracker();
        window.history.pushState({}, '', '/start');

        const sent = captureSends(t);
        t.trackRouteChanges();

        window.history.pushState({}, '', '/redirecting');
        jest.advanceTimersByTime(50);
        window.history.pushState({}, '', '/destination');
        settle();

        const views = sent.filter(e => e.event_type === 'page_view');
        expect(views).toHaveLength(1);
        expect(views[0].page_location).toContain('/destination');
        expect(sent.filter(e => e.event_type === 'user_engagement').length).toBeLessThanOrEqual(1,
            'the page left is left once');
    });

    test('leaving and coming back inside the window is no page view', () => {
        const t = newTracker();
        window.history.pushState({}, '', '/stay');

        const sent = captureSends(t);
        t.trackRouteChanges();

        window.history.pushState({}, '', '/elsewhere');
        window.history.replaceState({}, '', '/stay');
        settle();

        expect(sent.filter(e => e.event_type === 'page_view')).toHaveLength(0);
    });

    /*
     * THE CONTENT GROUP IS PAGE-SCOPED, and a route is a page. It is a global
     * event property on the tracker, so it rode every route after the one that
     * set it until something ended it.
     */
    test('a content group set on one route is not on the next route\'s events', () => {
        const t = newTracker();
        window.history.pushState({}, '', '/group-a');

        const sent = captureSends(t);
        t.setContentGroup('Guides');
        t.trackRouteChanges();

        window.history.pushState({}, '', '/group-b');
        settle();
        t.trackCustomEvent('newsletter_signup', {});

        const view = sent.find(e => e.event_type === 'page_view');
        const custom = sent.find(e => e.event_type === 'newsletter_signup');
        expect(view.page_location).toContain('/group-b');
        expect(view).not.toHaveProperty('content_group');
        expect(custom).not.toHaveProperty('content_group');
    });

    test('the engagement of the route being left keeps that route\'s group', () => {
        const t = newTracker();
        window.history.pushState({}, '', '/group-c');

        const sent = captureSends(t);
        atTime(t, 0);
        t.resetEngagement();
        t.setContentGroup('Guides');
        t.trackRouteChanges();

        atTime(t, 4000);
        window.history.pushState({}, '', '/group-d');

        const engagement = sent.find(e => e.event_type === 'user_engagement');
        expect(engagement.content_group).toBe('Guides');
    });

    test('a group the next route sets after the pushState rides its page view', () => {
        const t = newTracker();
        window.history.pushState({}, '', '/group-e');

        const sent = captureSends(t);
        t.setContentGroup('Guides');
        t.trackRouteChanges();

        window.history.pushState({}, '', '/group-f');
        jest.advanceTimersByTime(100);
        t.setContentGroup('Pricing');
        settle();

        const view = sent.find(e => e.event_type === 'page_view');
        expect(view.content_group).toBe('Pricing');
    });

    test('leaving and coming back inside the window keeps the page\'s group', () => {
        const t = newTracker();
        window.history.pushState({}, '', '/group-stay');

        const sent = captureSends(t);
        t.setContentGroup('Guides');
        t.trackRouteChanges();

        window.history.pushState({}, '', '/group-elsewhere');
        window.history.replaceState({}, '', '/group-stay');
        settle();
        t.trackCustomEvent('newsletter_signup', {});

        expect(sent.filter(e => e.event_type === 'page_view')).toHaveLength(0);
        expect(sent.find(e => e.event_type === 'newsletter_signup').content_group).toBe('Guides');
    });

    /*
     * THE PAGE TITLE AND TYPE ARE PAGE-SCOPED too, and they live in the 'd'
     * store, which nothing ended on a route change: a title set on one route
     * overrode document.title on every route after it.
     */
    test('a page title and type set on one route are not on the next route\'s events', () => {
        const t = newTracker();
        document.title = 'From The Document';
        window.history.pushState({}, '', '/title-a');

        const sent = captureSends(t);
        t.setPageTitle('Guides');
        t.setPageType('article');
        t.trackRouteChanges();
        t.trackCustomEvent('newsletter_signup', {});

        window.history.pushState({}, '', '/title-b');
        settle();
        t.trackCustomEvent('newsletter_signup', {});

        const [before, after] = sent.filter(e => e.event_type === 'newsletter_signup');
        expect(before.page_title).toBe('Guides');
        expect(before.content_group).toBe('article');

        const view = sent.find(e => e.event_type === 'page_view');
        expect(view.page_location).toContain('/title-b');
        expect(view.page_title).toBe('From The Document');
        expect(view).not.toHaveProperty('content_group');
        expect(after.page_title).toBe('From The Document');
        expect(after).not.toHaveProperty('content_group');
    });

    test('the engagement of the route being left keeps that route\'s title and type', () => {
        const t = newTracker();
        document.title = 'From The Document';
        window.history.pushState({}, '', '/title-c');

        const sent = captureSends(t);
        atTime(t, 0);
        t.resetEngagement();
        t.setPageTitle('Guides');
        t.setPageType('article');
        t.trackRouteChanges();

        atTime(t, 4000);
        window.history.pushState({}, '', '/title-d');

        const engagement = sent.find(e => e.event_type === 'user_engagement');
        expect(engagement.page_title).toBe('Guides');
        expect(engagement.content_group).toBe('article');
    });

    test('a title and type the next route sets after the pushState ride its page view', () => {
        const t = newTracker();
        window.history.pushState({}, '', '/title-e');

        const sent = captureSends(t);
        t.setPageTitle('Guides');
        t.setPageType('article');
        t.trackRouteChanges();

        window.history.pushState({}, '', '/title-f');
        jest.advanceTimersByTime(100);
        t.setPageTitle('Pricing');
        t.setPageType('landing');
        settle();

        const view = sent.find(e => e.event_type === 'page_view');
        expect(view.page_title).toBe('Pricing');
        expect(view.content_group).toBe('landing');
    });

    test('leaving and coming back inside the window keeps the page\'s title and type', () => {
        const t = newTracker();
        document.title = 'From The Document';
        window.history.pushState({}, '', '/title-stay');

        const sent = captureSends(t);
        t.setPageTitle('Guides');
        t.setPageType('article');
        t.trackRouteChanges();

        window.history.pushState({}, '', '/title-elsewhere');
        window.history.replaceState({}, '', '/title-stay');
        settle();
        t.trackCustomEvent('newsletter_signup', {});

        const custom = sent.find(e => e.event_type === 'newsletter_signup');
        expect(sent.filter(e => e.event_type === 'page_view')).toHaveLength(0);
        expect(custom.page_title).toBe('Guides');
        expect(custom.content_group).toBe('article');
    });

    /*
     * setUserName() writes the same 'd' store, but it names the person, and a
     * route change does not change who is reading.
     */
    test('a user name set on one route is still on the next route\'s events', () => {
        const t = newTracker();
        document.title = 'From The Document';
        window.history.pushState({}, '', '/user-a');

        const sent = captureSends(t);
        t.setUserName('someone');
        t.setPageTitle('Guides');
        t.trackRouteChanges();

        window.history.pushState({}, '', '/user-b');
        settle();
        t.trackCustomEvent('newsletter_signup', {});

        const view = sent.find(e => e.event_type === 'page_view');
        const custom = sent.find(e => e.event_type === 'newsletter_signup');
        expect(view.page_title).toBe('From The Document');
        expect(view.vps_user_name).toBe('someone');
        expect(custom.vps_user_name).toBe('someone');
    });

    /*
     * TWO TRACKERS SHARE THE 'd' STORE, and one navigation runs both trackers'
     * route handlers in turn. The first to run takes the title off the store
     * before the second has sent its engagement for the route being left.
     */
    test('with two trackers, each leaves the route under its title and the next route has none', () => {
        const first = newTracker();
        const second = new OWATracker({ cookie_domain_set: true, cookie_domain: '.eng.example' });
        second.setSiteId('engagement-site-two');
        document.title = 'From The Document';
        window.history.pushState({}, '', '/two-a');

        const sentFirst = captureSends(first);
        const sentSecond = captureSends(second);
        atTime(first, 0);
        atTime(second, 0);
        first.resetEngagement();
        second.resetEngagement();
        first.setPageTitle('Guides');
        first.trackRouteChanges();
        second.trackRouteChanges();

        atTime(first, 4000);
        atTime(second, 4000);
        window.history.pushState({}, '', '/two-b');

        expect(sentFirst.find(e => e.event_type === 'user_engagement').page_title).toBe('Guides');
        expect(sentSecond.find(e => e.event_type === 'user_engagement').page_title).toBe('Guides');

        settle();

        expect(sentFirst.find(e => e.event_type === 'page_view').page_title).toBe('From The Document');
        expect(sentSecond.find(e => e.event_type === 'page_view').page_title).toBe('From The Document');
        expect(OWA.getState('d', 'page_title')).toBeUndefined();
    });

    test('with two trackers, leaving and coming back keeps the title for both', () => {
        const first = newTracker();
        const second = new OWATracker({ cookie_domain_set: true, cookie_domain: '.eng.example' });
        second.setSiteId('engagement-site-two');
        document.title = 'From The Document';
        window.history.pushState({}, '', '/two-stay');

        const sentFirst = captureSends(first);
        const sentSecond = captureSends(second);
        first.setPageTitle('Guides');
        first.trackRouteChanges();
        second.trackRouteChanges();

        window.history.pushState({}, '', '/two-elsewhere');
        window.history.replaceState({}, '', '/two-stay');
        settle();
        first.trackCustomEvent('newsletter_signup', {});
        second.trackCustomEvent('newsletter_signup', {});

        expect(sentFirst.find(e => e.event_type === 'newsletter_signup').page_title).toBe('Guides');
        expect(sentSecond.find(e => e.event_type === 'newsletter_signup').page_title).toBe('Guides');
    });

    /*
     * The referrer of a route is the route before it. document.referrer names
     * the page the DOCUMENT loaded from, and repeating it on every route said
     * each screen had been reached from the external site.
     */
    test('a route page view names the previous route as its referrer', () => {
        const t = newTracker();
        window.history.pushState({}, '', '/first?x=1');

        const sent = captureSends(t);
        t.trackRouteChanges();

        window.history.pushState({}, '', '/second');
        settle();

        const view = sent.find(e => e.event_type === 'page_view');
        expect(view.HTTP_REFERER).toBe(window.location.origin + '/first?x=1');
    });

    test('...and so does every later event on that route', () => {
        const t = newTracker();
        window.history.pushState({}, '', '/third');

        const sent = captureSends(t);
        t.trackRouteChanges();

        window.history.pushState({}, '', '/fourth');
        settle();

        t.trackCustomEvent('newsletter_signup', {});

        const custom = sent.find(e => e.event_type === 'newsletter_signup');
        expect(custom.HTTP_REFERER).toBe(window.location.origin + '/third');
    });

    test('before any route change the referrer is the document\'s', () => {
        const t = newTracker();

        expect(t.getPageReferrer()).toBe(document.referrer);
    });

    /*
     * A ROUTE'S SCROLL IS A PAGE'S SCROLL: measured from where the route sits
     * once its page view is out, and nothing for a route that fits the window.
     */
    test('a route that fits the viewport sends no scroll', () => {
        const t = newTracker();
        window.history.pushState({}, '', '/long-page');

        const sent = captureSends(t);
        t.getScrollingPosition = () => ({ x: 0, y: 0 });
        t.getScrollDepth = () => 0;
        t.trackScroll();
        t.trackRouteChanges();

        window.history.pushState({}, '', '/short-route');
        t.getScrollDepth = () => 100;
        settle();
        t.flushScrollDepth();

        const names = sent.map(e => e.event_type).filter(n => n !== 'user_engagement');
        expect(names).toEqual(['page_view']);
    });

    test('scrolling while a route settles counts from where its page view leaves it', () => {
        const t = newTracker();
        window.history.pushState({}, '', '/before-settle');

        const sent = captureSends(t);
        t.getScrollingPosition = () => ({ x: 0, y: 0 });
        t.getScrollDepth = () => 0;
        t.trackScroll();
        t.trackRouteChanges();

        window.history.pushState({}, '', '/settling');
        t.getScrollingPosition = () => ({ x: 0, y: 400 });
        t.getScrollDepth = () => 60;
        t.checkScrollDepth();

        expect(sent.filter(e => e.event_type === 'scroll')).toHaveLength(0);

        settle();
        t.checkScrollDepth();
        t.flushScrollDepth();
        expect(sent.filter(e => e.event_type === 'scroll')).toHaveLength(0);

        t.getScrollingPosition = () => ({ x: 0, y: 900 });
        t.getScrollDepth = () => 80;
        t.checkScrollDepth();
        t.flushScrollDepth();

        expect(sent.filter(e => e.event_type === 'scroll').map(e => e.scroll_depth)).toEqual([75]);
    });

    test('leaving a route sends its deepest depth, and the next route starts again', () => {
        const t = newTracker();
        window.history.pushState({}, '', '/read-halfway');

        const sent = captureSends(t);
        t.getScrollingPosition = () => ({ x: 0, y: 0 });
        t.getScrollDepth = () => 0;
        t.trackScroll();
        t.trackRouteChanges();

        t.getScrollingPosition = () => ({ x: 0, y: 500 });
        t.getScrollDepth = () => 55;
        t.checkScrollDepth();
        expect(sent.filter(e => e.event_type === 'scroll')).toHaveLength(0);

        window.history.pushState({}, '', '/next-route');
        const scrolls = () => sent.filter(e => e.event_type === 'scroll');
        expect(scrolls().map(e => e.scroll_depth)).toEqual([50]);

        t.getScrollingPosition = () => ({ x: 0, y: 0 });
        t.getScrollDepth = () => 30;
        settle();
        expect(t.scrollDeepest).toBe(0);
        expect(t.scrollMoved).toBe(false);

        t.getScrollingPosition = () => ({ x: 0, y: 200 });
        t.checkScrollDepth();
        t.flushScrollDepth();
        expect(scrolls().map(e => e.scroll_depth)).toEqual([50, 25]);
    });

    test('without scroll tracking, a route change sends no scroll event', () => {
        const t = newTracker();
        window.history.pushState({}, '', '/no-scroll-a');

        const sent = captureSends(t);
        t.getScrollDepth = () => 100;
        t.trackRouteChanges();

        window.history.pushState({}, '', '/no-scroll-b');
        settle();

        expect(sent.filter(e => e.event_type === 'scroll')).toHaveLength(0);
    });

    /*
     * A route page view still waiting when the page goes away is sent then,
     * not lost with the timer.
     */
    test('a pending route page view is sent when the page is hidden', () => {
        const t = newTracker();
        window.history.pushState({}, '', '/before-hide');

        const sent = captureSends(t);
        t.trackRouteChanges();

        window.history.pushState({}, '', '/hidden-soon');
        hidden = 'hidden';
        document.dispatchEvent(new Event('visibilitychange'));

        const views = sent.filter(e => e.event_type === 'page_view');
        expect(views).toHaveLength(1);
        expect(views[0].page_location).toContain('/hidden-soon');

        settle();
        expect(sent.filter(e => e.event_type === 'page_view')).toHaveLength(1,
            'and the timer does not send it a second time');
    });
});

/*
 * An app's in-app browser can report no focus for the page on screen, never
 * fire focus, and close with neither visibilitychange nor pagehide. Its
 * visitors' time was not counted, and what was counted was not sent.
 */
describe('in-app browsers', () => {

    /** A device whose primary input is touch, or not. */
    const touchScreen = (touch) => {
        window.matchMedia = (q) => ({ matches: touch && q === '(hover: none), (pointer: coarse)' });
    };

    afterEach(() => { delete window.matchMedia; });

    test('on a touch screen, a page loaded visible without focus counts from the load', () => {
        document.hasFocus = () => false;
        touchScreen(true);

        let now = 0;
        const clock = jest.spyOn(OWATracker.prototype, 'getTime').mockImplementation(() => now);

        try {
            const t = newTracker();
            const sent = captureSends(t);

            now = 12000;
            hidden = 'hidden';
            document.dispatchEvent(new Event('visibilitychange'));

            expect(sent[0].engagement_msec).toBe(12000);
        } finally {
            clock.mockRestore();
        }
    });

    test('on a touch screen, a blur still pauses the clock', () => {
        document.hasFocus = () => false;
        touchScreen(true);

        let now = 0;
        const clock = jest.spyOn(OWATracker.prototype, 'getTime').mockImplementation(() => now);

        try {
            const t = newTracker();
            const sent = captureSends(t);

            now = 3000;
            window.dispatchEvent(new Event('blur'));

            now = 20000;
            hidden = 'hidden';
            document.dispatchEvent(new Event('visibilitychange'));

            expect(sent[0].engagement_msec).toBe(3000);
        } finally {
            clock.mockRestore();
        }
    });

    test('on a desktop, a window loaded without focus still waits for focus', () => {
        document.hasFocus = () => false;
        touchScreen(false);

        let now = 0;
        const clock = jest.spyOn(OWATracker.prototype, 'getTime').mockImplementation(() => now);

        try {
            const t = newTracker();
            const sent = captureSends(t);

            now = 10000;
            window.dispatchEvent(new Event('focus'));

            now = 12000;
            hidden = 'hidden';
            document.dispatchEvent(new Event('visibilitychange'));

            expect(sent[0].engagement_msec).toBe(2000, 'counted from the focus, not from the load');
        } finally {
            clock.mockRestore();
        }
    });
});

/*
 * Engaged time is sent at marks while the page stays open, so a browser that
 * closes without notice loses only the time since the last one.
 */
describe('engagement sent while the page is open', () => {

    beforeEach(() => { jest.useFakeTimers(); OWA.clearState('d'); });
    afterEach(() => { jest.useRealTimers(); });

    const engagement = (sent) => sent.filter(e => e.event_type === 'user_engagement').map(e => e.engagement_msec);

    /** A tracker whose page view has been sent, with nothing captured yet. */
    function readPage() {
        const t = newTracker();
        const sent = captureSends(t);
        t.trackPageView('https://eng.example/a');
        sent.length = 0;
        return { t, sent };
    }

    test('what has accrued is sent at each mark, and the marks stop', () => {
        const { sent } = readPage();

        jest.advanceTimersByTime(9999);
        expect(engagement(sent)).toEqual([], 'nothing before the first mark');

        jest.advanceTimersByTime(1);
        expect(engagement(sent)).toEqual([10000]);

        jest.advanceTimersByTime(3600000 - 10000);
        expect(engagement(sent)).toEqual([10000, 20000, 30000, 60000, 180000],
            'one send per mark, each the time since the last, and none after five minutes');
    });

    test('the hide sends only what accrued after the last mark', () => {
        const { sent } = readPage();

        jest.advanceTimersByTime(14000);

        hidden = 'hidden';
        document.dispatchEvent(new Event('visibilitychange'));

        expect(engagement(sent)).toEqual([10000, 4000]);
    });

    test('time another event carried is not sent again at the mark', () => {
        const { t, sent } = readPage();

        jest.advanceTimersByTime(9500);
        t.trackCustomEvent('signup');
        expect(sent[0].engagement_msec).toBe(9500);

        jest.advanceTimersByTime(500);
        expect(engagement(sent)).toEqual([], 'half a second left at the mark rides the next event');

        jest.advanceTimersByTime(20000);
        expect(engagement(sent)).toEqual([20500]);
    });

    test('time the clock was stopped does not move the marks', () => {
        const { sent } = readPage();

        jest.advanceTimersByTime(6000);
        window.dispatchEvent(new Event('blur'));

        jest.advanceTimersByTime(60000);
        expect(engagement(sent)).toEqual([], 'a blurred window reaches no mark');

        window.dispatchEvent(new Event('focus'));
        jest.advanceTimersByTime(3999);
        expect(engagement(sent)).toEqual([]);

        jest.advanceTimersByTime(1);
        expect(engagement(sent)).toEqual([10000]);
    });

    test('a hidden page sends nothing at the marks', () => {
        const { sent } = readPage();

        jest.advanceTimersByTime(2000);
        hidden = 'hidden';
        document.dispatchEvent(new Event('visibilitychange'));
        sent.length = 0;

        jest.advanceTimersByTime(600000);
        expect(sent).toEqual([]);
    });

    test('nothing is sent before the first page view', () => {
        const t = newTracker();
        const sent = captureSends(t);

        jest.advanceTimersByTime(600000);
        expect(sent).toEqual([]);
    });

    test('the held scroll depth is sent at the mark, carrying the engagement', () => {
        const { t, sent } = readPage();

        t.getScrollingPosition = () => ({ x: 0, y: 0 });
        t.resetScrollDepth();
        t.getScrollingPosition = () => ({ x: 0, y: 600 });
        t.getScrollDepth = () => 55;
        t.checkScrollDepth();
        expect(sent).toEqual([], 'below the last threshold the depth is held');

        jest.advanceTimersByTime(10000);

        expect(sent.map(e => [e.event_type, e.scroll_depth, e.engagement_msec]))
            .toEqual([['scroll', 50, 10000]], 'one beacon: the scroll carries the time, so no user_engagement');

        jest.advanceTimersByTime(20000);
        expect(sent.filter(e => e.event_type === 'scroll')).toHaveLength(1, 'a depth already sent is not sent again');
        expect(engagement(sent)).toEqual([20000]);

        t.getScrollDepth = () => 80;
        t.checkScrollDepth();
        jest.advanceTimersByTime(30000);
        expect(sent.filter(e => e.event_type === 'scroll').map(e => e.scroll_depth)).toEqual([50, 75],
            'scrolling further sends the deeper depth at the next mark');
    });

    test('a route change starts the marks again', () => {
        const { t, sent } = readPage();
        t.trackRouteChanges();

        jest.advanceTimersByTime(35000);
        expect(engagement(sent)).toEqual([10000, 20000]);

        history.pushState({}, '', '/b');
        jest.advanceTimersByTime(OWATracker.ROUTE_SETTLE_MSEC);
        sent.length = 0;

        // Its clock started when the last route was left; its page view carried the settling.
        jest.advanceTimersByTime(10000 - OWATracker.ROUTE_SETTLE_MSEC - 1);
        expect(engagement(sent)).toEqual([]);

        jest.advanceTimersByTime(1);
        expect(engagement(sent)).toEqual([10000 - OWATracker.ROUTE_SETTLE_MSEC],
            'the new route reaches its own first mark, not the last route\'s next one');
    });
});

describe('a click that leaves the page', () => {

    beforeEach(() => { jest.useFakeTimers(); OWA.clearState('d'); });
    afterEach(() => { jest.useRealTimers(); document.body.innerHTML = ''; });

    /** A page scrolled to 30% (25% held), click logging on, 4s read. */
    function scrolledPage() {
        const t = newTracker();
        const sent = captureSends(t);
        t.setOption('logClicksAsTheyHappen', true);
        t.trackPageView();
        t.getScrollingPosition = () => ({ x: 0, y: 0 });
        t.resetScrollDepth();
        t.getScrollingPosition = () => ({ x: 0, y: 600 });
        t.getScrollDepth = () => 30;
        t.checkScrollDepth();
        jest.advanceTimersByTime(4000);
        sent.length = 0;
        return { t, sent };
    }

    function link(href, attrs = {}) {
        const a = document.createElement('a');
        a.setAttribute('href', href);
        Object.keys(attrs).forEach(k => a.setAttribute(k, attrs[k]));
        a.textContent = 'Go';
        document.body.appendChild(a);
        return a;
    }

    function click(t, target, init = {}, linksOnly = false) {
        t.clickEventHandler(Object.assign(
            { target, pageX: 1, pageY: 2, clientX: 1, clientY: 2, detail: 0, defaultPrevented: false }, init), linksOnly);
    }

    const types = (sent) => sent.map(e => e.event_type);

    test('a link to another site sends the held depth before the click, with the engaged time', () => {
        const { t, sent } = scrolledPage();

        click(t, link('https://shop.elsewhere.example/book', { target: '_blank' }));

        expect(types(sent)).toEqual(['scroll', 'click']);
        expect(sent[0].scroll_depth).toBe(25);
        expect(sent[0].engagement_msec).toBe(4000);
        expect(sent[1].engagement_msec || 0).toBe(0, 'the scroll took the time up to the click');
    });

    test('a link to another page of this site does the same', () => {
        const { t, sent } = scrolledPage();

        click(t, link('/another-page'));

        expect(types(sent)).toEqual(['scroll', 'click']);
    });

    test('a click inside a link counts as the link', () => {
        const { t, sent } = scrolledPage();
        const a = link('https://shop.elsewhere.example/book');
        const span = document.createElement('span');
        a.appendChild(span);

        click(t, span);

        expect(types(sent)).toEqual(['scroll', 'click']);
    });

    test('clicks that stay on the page send only the click', () => {
        const { t, sent } = scrolledPage();
        const here = window.location.pathname + window.location.search;
        const div = document.createElement('div');
        document.body.appendChild(div);

        click(t, link('#order'));
        click(t, link(here + '#order'));
        click(t, div);
        click(t, link('mailto:someone@example.com'));
        click(t, link('tel:+15550100'));
        click(t, link('/files/report.pdf'));
        click(t, link('/files/notes', { download: '' }));
        click(t, link('/another-page'), { metaKey: true });
        click(t, link('/another-page'), { ctrlKey: true });
        click(t, link('/another-page'), { defaultPrevented: true });
        click(t, link('/another-page'), { button: 1 }, true);

        expect(types(sent).filter(type => type !== 'click' && type !== 'file_download')).toEqual([]);
    });

    test('with no depth held, only the click is sent', () => {
        const t = newTracker();
        const sent = captureSends(t);
        t.setOption('logClicksAsTheyHappen', true);
        t.trackPageView();
        sent.length = 0;

        click(t, link('https://shop.elsewhere.example/book'));

        expect(types(sent)).toEqual(['click']);
    });

    test('the hide after it sends only a deeper depth', () => {
        const { t, sent } = scrolledPage();

        click(t, link('https://shop.elsewhere.example/book'));
        hidden = 'hidden';
        document.dispatchEvent(new Event('visibilitychange'));
        expect(sent.filter(e => e.event_type === 'scroll').map(e => e.scroll_depth)).toEqual([25],
            'the depth sent with the click is not sent again');

        hidden = 'visible';
        document.dispatchEvent(new Event('visibilitychange'));
        t.getScrollDepth = () => 55;
        t.checkScrollDepth();
        hidden = 'hidden';
        document.dispatchEvent(new Event('visibilitychange'));
        expect(sent.filter(e => e.event_type === 'scroll').map(e => e.scroll_depth)).toEqual([25, 50]);
    });
});
