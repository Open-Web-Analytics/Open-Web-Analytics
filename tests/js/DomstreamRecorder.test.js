import { OWATracker } from '../../modules/Base/src/tracker/Tracker.js';
import { OWA_instance as OWA } from '../../modules/Base/src/common/owa.js';
import { recorderFor, EVENT_NAME, MAX_CHUNKS } from '../../modules/Domstream/src/tracker/Recorder.js';

/**
 * The domstream recorder: compiled into the tracker from the Domstream
 * module's source, registered as a plugin, and sending `domstream` chunks of
 * [ms, type, ...] tuples.
 */

function newTracker() {
    const t = new OWATracker({ cookie_domain_set: true, cookie_domain: '.rec.example' });
    t.setSiteId('recorder-site');
    return t;
}

function chunksOf(t) {
    const sent = [];
    t.logEvent = (p) => { sent.push(p); };
    return () => sent.filter((e) => e.event_type === EVENT_NAME);
}

/** A recorder started on a fixed clock, for exact tuples. */
function started(t, at = 1000) {
    const r = recorderFor(t);
    let now = at;
    r.now = () => now;
    r.tick = (ms) => { now += ms; };
    jest.spyOn(Math, 'random').mockReturnValue(0);
    r.start();
    Math.random.mockRestore();
    return r;
}

beforeEach(() => {
    OWA.setSetting('loggerPause', false);
    document.body.innerHTML = '';
});

test('it registers as a tracker plugin: the snippet command and the reserved name', () => {
    expect(typeof OWATracker.prototype.trackDomStream).toBe('function');
    expect(typeof OWATracker.prototype.setDomstreamSampleRate).toBe('function');
    expect(OWATracker.RESERVED_EVENT_NAMES).toContain('domstream');
});

test('a site may not send its own event named domstream', () => {
    const t = newTracker();
    const chunks = chunksOf(t);

    t.trackCustomEvent('domstream', { anything: 1 });

    expect(chunks()).toHaveLength(0);
});

test('outside the sample, nothing records', () => {
    const t = newTracker();
    t.setDomstreamSampleRate(10);
    jest.spyOn(Math, 'random').mockReturnValue(0.5);

    expect(t.trackDomStream()).toBe(false);

    Math.random.mockRestore();
});

test('samples are [ms since the last, type, ...] tuples; moves are relative', () => {
    const t = newTracker();
    const chunks = chunksOf(t);
    const r = started(t);

    r.tick(120);
    r.onMove({ pageX: 100, pageY: 50 });
    r.tick(150);
    r.onMove({ pageX: 110, pageY: 45 });
    r.tick(200);
    window.pageYOffset = 400;
    r.onScroll();
    r.flush();

    const sent = chunks();
    expect(sent).toHaveLength(1);
    expect(JSON.parse(sent[0].samples)).toEqual([
        [120, 'm', 100, 50],
        [150, 'm', 10, -5],
        [200, 's', 400],
    ]);
    r.stop();
});

/*
 * THAT A KEY WAS PRESSED, and where -- never which key. And nothing at all in
 * a password field.
 */
test('a key press records the field, never the key', () => {
    const t = newTracker();
    const chunks = chunksOf(t);
    const r = started(t);
    document.body.innerHTML = '<input id="email" name="email"><input type="password" id="pw">';

    r.tick(10);
    r.onKey({ key: 'a', target: document.getElementById('email') });
    r.tick(10);
    r.onKey({ key: 'b', target: document.getElementById('pw') });
    r.tick(10);
    r.onKey({ key: 'Shift', target: document.getElementById('email') });
    r.flush();

    const raw = chunks()[0].samples;
    expect(JSON.parse(raw)).toEqual([[10, 'k', 'input', 'email', 'email']]);
    expect(raw).not.toMatch(/"a"/);
    r.stop();
});

test('a click the tracker handles is recorded with its element', () => {
    const t = newTracker();
    const chunks = chunksOf(t);
    const r = started(t);
    t.setOption('logClicksAsTheyHappen', false);
    document.body.innerHTML = '<a id="buy" name="buy" href="/checkout">Buy</a>';

    r.tick(40);
    t.clickEventHandler({ target: document.getElementById('buy'), pageX: 12, pageY: 34 });
    r.flush();

    expect(JSON.parse(chunks()[0].samples)).toEqual([[40, 'c', 12, 34, 'a', 'buy', 'buy']]);
    r.stop();
});

/**
 * Through the page, not by calling the handler: the tracker binds its click
 * listener only when something asks for it, and a page that records without
 * also calling trackClicks must still have its clicks recorded.
 */
test('a click on the page is recorded without click tracking being on', () => {
    const t = newTracker();
    const sent = [];
    t.logEvent = (p) => { sent.push(p); };
    const r = started(t);
    document.body.innerHTML = '<button id="go" name="go">Go</button>';

    r.tick(10);
    document.getElementById('go').dispatchEvent(new MouseEvent('click', { bubbles: true }));
    r.flush();

    const chunks = sent.filter((e) => e.event_type === EVENT_NAME);
    const samples = JSON.parse(chunks[0].samples);

    expect(samples.map((s) => s[1])).toEqual(['c']);
    expect(samples[0].slice(4)).toEqual(['button', 'go', 'go']);
    // No click EVENT is sent: the page does not track clicks.
    expect(sent.filter((e) => e.event_type === 'click')).toHaveLength(0);
    r.stop();
});

test('with click tracking off, a recorded click on a download link sends no file_download', () => {
    const t = newTracker();
    const sent = [];
    t.logEvent = (p) => { sent.push(p); };
    const r = started(t);
    document.body.innerHTML = '<a id="file" href="/files/report.pdf">Report</a>';
    const link = document.getElementById('file');
    link.addEventListener('click', (e) => e.preventDefault());

    r.tick(10);
    link.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
    r.flush();

    expect(sent.filter((e) => e.event_type === EVENT_NAME)).toHaveLength(1);
    expect(sent.filter((e) => e.event_type === 'file_download')).toHaveLength(0);
    expect(sent.filter((e) => e.event_type === 'click')).toHaveLength(0);
    r.stop();
});

test('chunks carry the recording id, their seq and the page view they belong to', () => {
    const t = newTracker();
    const chunks = chunksOf(t);
    t.trackPageView();
    const r = started(t);

    r.tick(150); r.onMove({ pageX: 1, pageY: 1 });
    r.flush();
    r.tick(150); r.onMove({ pageX: 2, pageY: 2 });
    r.flush();

    const [first, second] = chunks();
    expect(first.recording_id).toMatch(/^\d+$/);
    expect(second.recording_id).toBe(first.recording_id);
    expect([first.seq, second.seq]).toEqual([1, 2]);
    expect(first.page_view_seq).toBeGreaterThan(0);
    r.stop();
});

test('a recording ends with the last chunk the server takes', () => {
    const t = newTracker();
    const chunks = chunksOf(t);
    const r = started(t);

    r.seq = MAX_CHUNKS - 1;
    r.tick(150); r.onMove({ pageX: 1, pageY: 1 });
    r.flush();
    r.tick(150); r.onMove({ pageX: 2, pageY: 2 });
    r.flush();

    expect(chunks().map((c) => c.seq)).toEqual([MAX_CHUNKS]);
    expect(r.recording).toBe(false);

    r.tick(150); r.onMove({ pageX: 3, pageY: 3 });
    r.flush();
    expect(chunks()).toHaveLength(1);
});

test('pointer moves closer together than domstreamMoveInterval are one sample', () => {
    const t = newTracker();
    const chunks = chunksOf(t);
    const r = started(t);

    r.tick(150); r.onMove({ pageX: 1, pageY: 1 });
    r.tick(20);  r.onMove({ pageX: 2, pageY: 2 });
    r.flush();

    expect(JSON.parse(chunks()[0].samples)).toHaveLength(1);
    r.stop();
});

test('an empty flush sends nothing', () => {
    const t = newTracker();
    const chunks = chunksOf(t);
    const r = started(t);

    expect(r.flush()).toBe(false);
    expect(chunks()).toHaveLength(0);
    r.stop();
});

test('a full chunk is sent without waiting for the timer', () => {
    const t = newTracker();
    const chunks = chunksOf(t);
    t.setOption('domstreamMaxSamples', 3);
    const r = started(t);

    for (let i = 1; i <= 4; i++) {
        r.tick(200);
        r.onMove({ pageX: i, pageY: i });
    }

    expect(chunks()).toHaveLength(1);
    expect(JSON.parse(chunks()[0].samples)).toHaveLength(3);
    r.stop();
});

test('hiding the page sends what has accrued', () => {
    const t = newTracker();
    const chunks = chunksOf(t);
    const r = started(t);

    r.tick(5);
    r.onMove({ pageX: 3, pageY: 3 });
    Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => 'hidden' });
    document.dispatchEvent(new Event('visibilitychange'));

    expect(chunks()).toHaveLength(1);
    Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => 'visible' });
    r.stop();
});

/*
 * Playback is registered by Overlay.js, compiled into the tracker itself, not by
 * the recorder: the recorder is a lazy chunk, and an overlay opens the player on
 * pages that never start recording.
 */
test('the player is an overlay mode the tracker registers, not the recorder', async () => {
    const before = OWA.overlayModes.loadPlayer;
    delete OWA.overlayModes.loadPlayer;

    try {
        await import('../../modules/Domstream/src/tracker/Recorder.js');
        expect(OWA.overlayModes.loadPlayer).toBeUndefined();

        await import('../../modules/Domstream/src/tracker/Overlay.js');
        expect(typeof OWA.overlayModes.loadPlayer).toBe('function');
    } finally {
        if (before && !OWA.overlayModes.loadPlayer) {
            OWA.overlayModes.loadPlayer = before;
        }
    }
});

/**
 * The server refuses a chunk with any text over 255 characters (Chunk::MAX_TEXT),
 * counting code points: a framework's long generated id is cut, not the chunk lost.
 */
test('an element\'s id and name are cut to 255 characters, by code point', () => {
    const t = newTracker();
    const chunks = chunksOf(t);
    const r = started(t);
    const long = 'x'.repeat(250) + '😀'.repeat(10);
    const field = document.createElement('input');
    field.id = long;
    field.setAttribute('name', long);
    document.body.appendChild(field);

    r.tick(10);
    r.onKey({ key: 'a', target: field });
    r.flush();

    const [, , , id, name] = JSON.parse(chunks()[0].samples)[0];
    expect(Array.from(id)).toHaveLength(255);
    expect(id.endsWith('😀'.repeat(5))).toBe(true);
    expect(name).toBe(id);
    r.stop();
});

/** A site's own limits are held to what the server accepts. */
test('the options are held to the server\'s limits', () => {
    const t = newTracker();
    const r = recorderFor(t);

    t.setOption('domstreamMaxSamples', 5000);
    t.setOption('domstreamMaxChars', 'lots');
    t.setOption('domstreamMaxDurationMsec', 9e9);

    expect(r.option('domstreamMaxSamples')).toBe(1000);
    expect(r.option('domstreamMaxChars')).toBe(24000);

    t.setOption('domstreamMaxChars', 64000);
    expect(r.option('domstreamMaxChars')).toBe(28000);
    expect(r.option('domstreamMaxDurationMsec')).toBe(3600000);

    t.setOption('domstreamMaxSamples', 50);
    expect(r.option('domstreamMaxSamples')).toBe(50);
});

describe('domstreamFlushInterval', () => {
    beforeEach(() => { jest.useFakeTimers(); });
    afterEach(() => { jest.useRealTimers(); });

    /** One sample, then the chunks sent after ms more. */
    function chunksAfter(t, chunks, r, ms) {
        r.tick(150);
        r.onMove({ pageX: 1, pageY: 1 });
        jest.advanceTimersByTime(ms);
        return chunks().length;
    }

    test('a chunk is sent each interval', () => {
        const t = newTracker();
        const chunks = chunksOf(t);
        t.setOption('domstreamFlushInterval', 2000);
        const r = started(t);

        expect(chunksAfter(t, chunks, r, 1999)).toBe(0);
        jest.advanceTimersByTime(1);
        expect(chunks()).toHaveLength(1);
        r.stop();
    });

    test.each(['x', 0, -1])('a value that is not a positive number (%p) is the default, 3000', (value) => {
        const t = newTracker();
        const chunks = chunksOf(t);
        t.setOption('domstreamFlushInterval', value);
        const r = started(t);

        expect(r.option('domstreamFlushInterval')).toBe(3000);
        expect(chunksAfter(t, chunks, r, 2999)).toBe(0);
        jest.advanceTimersByTime(1);
        expect(chunks()).toHaveLength(1);
        r.stop();
    });

    test('a value past the longest recording is held to it', () => {
        const t = newTracker();
        t.setOption('domstreamFlushInterval', 9e9);

        expect(recorderFor(t).option('domstreamFlushInterval')).toBe(3600000);
    });
});

test('a recording stops at domstreamMaxDurationMsec, and nothing is sent after', () => {
    const t = newTracker();
    const chunks = chunksOf(t);
    t.setOption('domstreamMaxDurationMsec', 1000);
    const r = started(t);

    r.tick(500);
    r.onMove({ pageX: 1, pageY: 1 });
    r.tick(501);
    r.onMove({ pageX: 2, pageY: 2 });

    expect(r.recording).toBe(false);
    // Stopping sends what had accrued: the sample before the limit.
    expect(chunks()).toHaveLength(1);
    expect(JSON.parse(chunks()[0].samples)).toEqual([[500, 'm', 1, 1]]);

    r.tick(200);
    r.onMove({ pageX: 3, pageY: 3 });
    r.flush();

    expect(chunks()).toHaveLength(1);
});

test('a chunk is passive: no engagement, no pending flags; the next event takes them', () => {
    const t = newTracker();
    const sent = [];
    t.logEvent = (p) => { sent.push(p); };
    t.pendingSessionStart = true;
    t.pendingVisitorCreated = true;
    t.engagementAccrued = 4000;
    t.engagementReported = 0;
    t.engagementSince = null;

    expect(OWATracker.isPassiveEventType('domstream')).toBe(true);

    const r = started(t);
    r.tick(150); r.onMove({ pageX: 1, pageY: 1 });
    r.flush();

    const chunk = sent.find((e) => e.event_type === EVENT_NAME);
    expect(chunk.engagement_msec).toBeUndefined();
    expect(chunk.is_new_session_start).toBeUndefined();
    expect(chunk.is_new_visitor_created).toBeUndefined();

    const event = t.makeEvent();
    event.setEventType('click');
    t.trackEvent(event);

    const click = sent.find((e) => e.event_type === 'click');
    expect(click.engagement_msec).toBe(4000);
    expect(click.is_new_session_start).toBe(true);
    expect(click.is_new_visitor_created).toBe(true);
    r.stop();
});

test('a chunk after the inactivity window neither restarts the session nor advances it', () => {
    const { Util } = require('../../modules/Base/src/common/Util.js');
    const now = { t: 1800000000 };
    const clock = jest.spyOn(Util, 'getCurrentUnixTimestamp').mockImplementation(() => now.t);

    try {
        const t = newTracker();
        const sent = [];
        t.logEvent = (p) => { sent.push(p); };
        t.trackPageView();
        const view = sent[0];
        const r = started(t);

        now.t += 31 * 60;
        r.tick(150); r.onMove({ pageX: 1, pageY: 1 });
        r.flush();

        const chunk = sent.find((e) => e.event_type === EVENT_NAME);
        expect(chunk.session_id).toBe(view.session_id);
        expect(chunk.is_new_session_start).toBeUndefined();

        const event = t.makeEvent();
        event.setEventType('click');
        t.trackEvent(event);

        const click = sent.find((e) => e.event_type === 'click');
        expect(click.session_id).not.toBe(view.session_id);
        expect(click.is_new_session_start).toBe(true);

        // The recording's chunks stay with the page view they belong to.
        r.tick(150); r.onMove({ pageX: 2, pageY: 2 });
        r.flush();

        const chunks = sent.filter((e) => e.event_type === EVENT_NAME);
        expect(chunks[1].session_id).toBe(view.session_id);
        expect(chunks[1].page_view_seq).toBe(chunks[0].page_view_seq);
        r.stop();
    } finally {
        clock.mockRestore();
    }
});

test.each(['25%', 'abc', '', null, NaN, {}])('a sample rate that is not a number (%p) records nothing', (rate) => {
    const t = newTracker();
    t.setDomstreamSampleRate(rate);
    const r = recorderFor(t);

    if (rate === null) {
        // Unset: the default, 100.
        expect(r.sampleRate()).toBe(100);
        return;
    }

    jest.spyOn(Math, 'random').mockReturnValue(0);
    expect(t.trackDomStream()).toBe(false);
    Math.random.mockRestore();
});

test('a sample rate outside 0-100 is held to it', () => {
    const t = newTracker();
    const r = recorderFor(t);

    t.setDomstreamSampleRate(250);
    expect(r.sampleRate()).toBe(100);
    t.setDomstreamSampleRate(-5);
    expect(r.sampleRate()).toBe(0);
    t.setDomstreamSampleRate('25');
    expect(r.sampleRate()).toBe(25);
});

test('a chunk at domstreamMaxChars fits a keepalive body once encoded', () => {
    const { Util } = require('../../modules/Base/src/common/Util.js');
    const t = newTracker();
    t.setOption('domstreamMaxChars', 999999);
    t.setOption('domstreamMaxSamples', 1000);
    t.trackPageView();
    const bodies = [];
    const counts = [];
    t.sendLargeRequest = (data) => {
        bodies.push(Util.buildPostBody(data));
        counts.push(JSON.parse(data.samples).length);
    };
    const r = started(t);
    document.body.innerHTML = '<input id="field-with-a-long-id" name="customer_address_line">';
    const field = document.getElementById('field-with-a-long-id');

    for (let i = 0; i < 2000 && bodies.length === 0; i++) {
        r.tick(i % 2 ? 1234 : 101);
        if (i % 2) {
            r.onKey({ target: field, key: 'a' });
        } else {
            r.onMove({ pageX: 1000 + i, pageY: 500 + i });
        }
    }

    expect(recorderFor(t).option('domstreamMaxChars')).toBe(28000);
    expect(bodies).toHaveLength(1);
    expect(bodies[0].length).toBeGreaterThan(28000);
    expect(bodies[0].length).toBeLessThan(OWATracker.MAX_BEACON_BODY_BYTES);
    // The characters sent it, not the sample count.
    expect(counts[0]).toBeLessThan(1000);
    r.stop();
});
