import { CommandQueue as OwaCommandQueue } from './CommandQueue.js';
import { OWATracker } from './Tracker.js';
import { Util as OwaUtil } from '../common/Util.js';
import { OWA_instance as OwaInstance } from '../common/owa.js';

// Pin webpack's runtime publicPath to the public/ asset tree.
//
// The tracker's async chunks (the admin overlays and the lazy plugins, loaded
// via import()) live in public/base/dist/, NOT beside this file. By default webpack derives the chunk base from
// document.currentScript.src, which is WRONG for an old embed that is 301'd from
// modules/base/dist/ to public/ (currentScript.src reports the pre-redirect URL,
// so chunks would be requested from the dead module path). owa_baseUrl is the same
// page global the tracker already reads for the log endpoint, so feed it to chunk
// resolution too: every chunk then loads from <baseUrl>public/base/dist/ regardless
// of where owa.tracker.js itself was served from. owa_assetsUrl, set by the tag or
// the bundle when OWA_ASSETS_URL serves public/ from elsewhere (a CDN), replaces
// <baseUrl>public/. Left as webpack's auto default (currentScript.src) only in the
// unsupported case where neither is set.
if ( typeof window !== 'undefined' && ( window.owa_assetsUrl || window.owa_baseUrl ) ) {
    __webpack_public_path__ = ( window.owa_assetsUrl || window.owa_baseUrl + 'public/' ) + 'base/dist/';
}


/*
 * A PRERENDERED PAGE RUNS NOTHING UNTIL IT IS SHOWN. A browser can load a page
 * in the background before anyone asks for it (document.prerendering), and
 * one it never shows is no visit. The queue runs on prerenderingchange, the
 * moment it is shown, so its page view, its cookies and its engagement clock
 * all start then; commands pushed meanwhile are run with the rest. The older
 * visibilityState 'prerender' is read the same way.
 */
function owaIsPrerendering() {

    if ( typeof document === 'undefined' ) {

        return false;
    }

    return 'prerendering' in document
        ? document.prerendering === true
        : document.visibilityState === 'prerender';
}

function owaBoot() {

    // The tracker is already running on this page: a second copy of the bundle
    // (two tags, or a tag and a plugin) finds the live queue in owa_cmds, and
    // every command pushed to it has been applied as it arrived.
    if ( typeof owa_cmds !== 'undefined' && owa_cmds && ! Array.isArray( owa_cmds )
         && typeof owa_cmds.process === 'function' ) {

        return;
    }

    // execute commands global owa_cmds command queue
    if ( typeof owa_cmds === 'undefined' ) {
        var q = new OwaCommandQueue();
    } else {
        if ( Array.isArray(owa_cmds) ) {
            var q = new OwaCommandQueue();
            q.loadCmds( owa_cmds );
        }
    }

    /*
     * honorPrivacySignals is read from the loaded queue, before process() runs
     * any command, so a site that turns it off does so with the same setOption
     * every other tracker option uses:
     *
     *   owa_cmds.push(['setOption', 'honorPrivacySignals', false]);
     *
     * Loading the queue sends nothing; when a signal is honoured, owa_cmds is
     * left as the page's plain array, no command runs, and the tracker's own
     * cookies are erased (Util.eraseTrackerCookies()). A browser refused only
     * for being automated keeps its cookies.
     *
     * A page opened on an overlay link (Util.opensOverlay()) in a browser that
     * is not tracked runs the queue for the overlay, with OWA's sendsNothing
     * setting on: every tracker it makes sends no event (OWATracker
     * sendsNothing), and no feature is started. The tracker's cookies are
     * erased after the queue has run, as for any honoured signal.
     */
    var honorPrivacySignals = q
        ? q.optionFor( 'OWATracker', 'honorPrivacySignals' ) !== false
        : true;

    var trackable = OwaUtil.isBrowserTrackable( honorPrivacySignals );
    var overlay   = ! trackable && !! q && OwaUtil.opensOverlay();

    if ( trackable ) {

        window['owa_cmds'] = q;
        window['owa_cmds'].process();

        // Every tracker's default features, now the queued commands have set
        // the options they read (Tracker.startFeatures()): the default tracker
        // and any named one the commands created.
        q.startFeatures();

    } else if ( overlay ) {

        var signalled = honorPrivacySignals && OwaUtil.sendsPrivacySignal();

        if ( signalled ) {

            OwaUtil.eraseTrackerCookies();
        }

        OwaInstance.setSetting( 'sendsNothing', true );

        window['owa_cmds'] = q;
        window['owa_cmds'].process();

        if ( signalled ) {

            OwaUtil.eraseTrackerCookies();
        }

    } else if ( honorPrivacySignals && OwaUtil.sendsPrivacySignal() ) {

        OwaUtil.eraseTrackerCookies();

    } else if ( typeof navigator !== 'undefined' && navigator.webdriver === true
        && typeof console !== 'undefined' && console.log ) {

        // Only for the automation case, and only here.
        //
        // A privacy signal stays silent deliberately: it is a request from the
        // person, it is expected, and announcing it every time would be noise.
        // Automation is different -- it is nearly always a crawler, but when it
        // is not, it is a developer driving their own site and wondering why
        // nothing is recorded. Silence is the wrong failure for them, and this
        // turns "the tracker is broken" into one line naming the cause.
        //
        // console rather than OWA.debug: the bootstrap has not run, so there is
        // no configured debug setting to consult.
        console.log(
            'OWA: not tracking. navigator.webdriver is true, so this browser is under ' +
            'automation and is treated as a crawler. Set window.owa_track_automated_browsers ' +
            '= true before the tracker loads if these visits should be recorded.'
        );
    }

    /*
     * A browser that is not tracked still gets an OWATracker, whose methods do
     * nothing (OWATracker.untrackedStub()), so a page calling it directly does
     * not throw and its cross-domain links still navigate.
     */
    if ( ! trackable && ! overlay && typeof window.OWATracker === 'undefined' ) {

        window.OWATracker = OWATracker.untrackedStub();
    }
}

if ( owaIsPrerendering() ) {

    var owaShown = function () {

        if ( owaIsPrerendering() ) {

            return;
        }

        document.removeEventListener( 'prerenderingchange', owaShown );
        document.removeEventListener( 'visibilitychange', owaShown );

        owaBoot();
    };

    document.addEventListener( 'prerenderingchange', owaShown );
    document.addEventListener( 'visibilitychange', owaShown );

} else {

    owaBoot();
}
