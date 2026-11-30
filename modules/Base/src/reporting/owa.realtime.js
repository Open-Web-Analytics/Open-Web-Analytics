// The realtime screen: a site's last thirty minutes, from raw (Classes\Realtime).
//
// Plain DOM, and every value from the server is written with textContent. The
// map is OWA.worldMap (owa.worldmap.js).
// Page titles, paths and campaign names are what visitors' browsers sent, so
// none of it may reach innerHTML.
import { OWA } from './owa.format.js';
import { postAjax } from './owa.ajax.js';
import './owa.worldmap.js';

OWA.realtime = function ( root, options ) {

    this.root     = root;
    // base.realtimeAjax, its nonce, and the Property it reports on.
    this.apiUrl   = options.apiUrl;
    this.nonce    = options.nonce || '';
    this.propertyId = String( options.propertyId || '' );
    this.timezone = options.timezone || undefined;
    this.interval = options.interval || 15000;
    // The window's length, for the words; Classes\Realtime::WINDOW_MINUTES.
    this.minutes  = options.minutes || 30;
    this.timer    = null;
    this.visitor  = null;
    this.last     = null;
    this.map      = new OWA.worldMap( root.querySelector( '.owa_realtimeMap' ), { url: options.mapUrl } );
};

OWA.realtime.prototype = {

    start: function () {

        var self = this;

        this.load();

        // Again once the map is in: the country table takes its names from it.
        this.map.load().then( function () {

            if ( self.last && ! self.visitor ) {

                self.render( self.last );
            }
        } );

        this.timer = setInterval( function () {

            // Hidden tabs do not poll: nobody is looking, and every viewer is
            // a query per card on the site's newest rows.
            if ( document.visibilityState === 'visible' ) {

                self.load();
            }
        }, this.interval );

        document.addEventListener( 'visibilitychange', function () {

            if ( document.visibilityState === 'visible' && self.timer ) {

                self.load();
            }
        } );

        this.root.addEventListener( 'click', function ( e ) {

            var row = e.target.closest( '[data-visitor]' );

            if ( row ) {

                self.showVisitor( row.getAttribute( 'data-visitor' ) );
            }

            if ( e.target.closest( '.owa_realtimeBack' ) ) {

                self.visitor = null;
                self.render( self.last );
            }
        } );
    },

    stop: function ( message ) {

        clearInterval( this.timer );
        this.timer = null;
        this.status( message, true );
    },

    /** What every request names: the Property. */
    query: function () {

        return this.propertyId ? { propertyId: this.propertyId } : {};
    },

    load: function () {

        var self = this;

        return postAjax( this.apiUrl, this.nonce, this.query() )
            .then( function ( r ) {

                // The page's nonce is good for two to four hours. Past that
                // every refresh is refused, so stop and say so rather than
                // leave a screen that looks live and is not.
                if ( r.status === 401 || r.status === 403 ) {

                    self.stop( OWA.l( 'This view has been open a long time. Reload the page to continue.' ) );

                    return null;
                }

                if ( ! r.ok ) {

                    throw new Error( 'HTTP ' + r.status );
                }

                return r.json;
            } )
            .then( function ( json ) {

                if ( ! json ) {

                    return;
                }

                self.last = json.data || json;
                self.status( '' );

                if ( ! self.visitor ) {

                    self.render( self.last );
                }
            } )
            .catch( function () {

                self.status( OWA.l( 'Could not refresh. Trying again shortly.' ) );
            } );
    },

    // ---- rendering ---------------------------------------------------------

    render: function ( d ) {

        if ( ! d ) {

            return;
        }

        this.show( 'summary' );

        this.text( '.owa_realtimeUsersWindow', this.number( d.activeUsers.window ) );
        this.text( '.owa_realtimeUsersRecent', this.number( d.activeUsers.recent ) );

        this.bars( d.perMinute || [] );
        this.map.shade( d.countries || [] );

        this.table( 'pages', d.pages, function ( r ) {

            return [ r.title || r.path, r.views, r.users ];
        }, function ( r ) { return r.path; } );

        // No captured acquisition is (unknown), as in a report; an empty
        // medium or campaign is (not set).
        this.table( 'sources', d.sources, function ( r ) {

            return [ r.source === null ? OWA.l( '(unknown)' ) : r.source, r.medium, r.campaign, r.users ];
        } );

        this.table( 'events', d.events, function ( r ) { return [ r.name, r.count ]; } );

        this.text( '.owa_realtimeGoalTotal', this.number( d.goals ? d.goals.total : 0 ) );
        this.table( 'goals', d.goals ? d.goals.byGoal : [], function ( r ) { return [ r.name, r.count ]; } );

        // The map's name for the code: raw holds the name as the geo lookup
        // wrote it, lowercase.
        var map = this.map;

        this.table( 'countries', ( d.countries || [] ).slice( 0, 10 ), function ( r ) {

            return [ map.nameOf( r.code ) || r.name || r.code, r.users ];
        } );

        this.table( 'devices', d.devices, function ( r ) { return [ r.type, r.users ]; } );

        this.events( '.owa_realtimeRecent', d.recent || [], true );

        var unknown = d.activeUsers.window - ( d.located || 0 );
        var note    = '';

        if ( d.activeUsers.window > 0 && ! d.located ) {

            note = OWA.l( 'No locations: they need the MaxMind GeoIP module.' );

        } else if ( unknown > 0 ) {

            note = OWA.util.sprintf(
                OWA.ln( '%1$s of %2$s users has no known location.', '%1$s of %2$s users have no known location.', unknown ),
                this.number( unknown ), this.number( d.activeUsers.window ) );
        }

        this.text( '.owa_realtimeMapNote', note );

        this.root.querySelector( '.owa_realtimeQueued' ).hidden = ! d.queued;
    },

    /** Users per minute, oldest on the left; the last bar is this minute so far. */
    bars: function ( perMinute ) {

        var slot = this.root.querySelector( '.owa_realtimeBars' );
        var max  = Math.max.apply( null, perMinute.concat( [ 1 ] ) );
        var self = this;

        slot.textContent = '';

        perMinute.forEach( function ( n, i ) {

            var bar  = document.createElement( 'span' );
            var ago  = perMinute.length - 1 - i;

            bar.className    = 'owa_realtimeBar';
            bar.style.height = Math.round( 100 * n / max ) + '%';
            bar.title        = OWA.util.sprintf( OWA.ln( '%1$s user, %2$s', '%1$s users, %2$s', n ), self.number( n ), self.ago( ago ) );

            slot.appendChild( bar );
        } );
    },

    table: function ( name, rows, cells, tip ) {

        var body = this.root.querySelector( '.owa_realtimeTable[data-card="' + name + '"] tbody' );
        var self = this;

        if ( ! body ) {

            return;
        }

        body.textContent = '';

        if ( ! rows || ! rows.length ) {

            var empty = document.createElement( 'tr' );
            var cell  = document.createElement( 'td' );

            cell.colSpan     = body.parentNode.querySelectorAll( 'thead th' ).length || 1;
            cell.className   = 'owa_realtimeEmpty';
            cell.textContent = OWA.util.sprintf( OWA.l( 'None in the last %s minutes' ), this.minutes );
            empty.appendChild( cell );
            body.appendChild( empty );

            return;
        }

        rows.forEach( function ( r ) {

            var tr = document.createElement( 'tr' );

            cells( r ).forEach( function ( v ) {

                var td = document.createElement( 'td' );

                if ( typeof v === 'number' ) {

                    td.className   = 'n';
                    td.textContent = self.number( v );

                } else {

                    // NULL is absent, and is labelled at the edge.
                    td.textContent = v === null || v === undefined || v === '' ? OWA.l( '(not set)' ) : String( v );
                }

                tr.appendChild( td );
            } );

            if ( tip ) {

                tr.title = String( tip( r ) || '' );
            }

            body.appendChild( tr );
        } );
    },

    events: function ( selector, rows, linkVisitors ) {

        var list = this.root.querySelector( selector );
        var self = this;

        list.textContent = '';

        if ( ! rows.length ) {

            var li = document.createElement( 'li' );

            li.className   = 'owa_realtimeEmpty';
            li.textContent = OWA.util.sprintf( OWA.l( 'No events in the last %s minutes' ), this.minutes );
            list.appendChild( li );

            return;
        }

        rows.forEach( function ( e ) {

            var li    = document.createElement( 'li' );
            var time  = document.createElement( 'time' );
            var type  = document.createElement( 'span' );
            var page  = document.createElement( 'span' );
            var where = document.createElement( 'span' );

            time.textContent  = self.clock( e.ts );
            type.className    = 'owa_realtimeType';
            type.textContent  = e.type;
            page.className    = 'owa_realtimePage';
            page.textContent  = e.title || e.path || '';
            page.title        = e.path || '';
            where.className   = 'owa_realtimeWhere';
            where.textContent = [ e.city, e.country ].filter( Boolean ).join( ', ' );

            li.appendChild( time );
            li.appendChild( type );
            li.appendChild( page );
            li.appendChild( where );

            if ( linkVisitors ) {

                li.setAttribute( 'data-visitor', e.visitor );
                li.title = OWA.l( 'Show this visitor’s events' );
            }

            list.appendChild( li );
        } );
    },

    /** One visitor's last thirty minutes. */
    showVisitor: function ( id ) {

        var self = this;

        this.visitor = id;

        return postAjax( this.apiUrl, this.nonce, Object.assign( this.query(), { visitorId: String( id ) } ) )
            .then( function ( r ) { return r.ok ? r.json : null; } )
            .then( function ( json ) {

                if ( ! json || self.visitor !== id ) {

                    return;
                }

                var d = json.data || json;

                self.show( 'visitor' );
                self.text( '.owa_realtimeVisitorId', OWA.util.sprintf( OWA.l( 'Visitor %s' ), id ) );
                self.events( '.owa_realtimeVisitorEvents', d.events || [], false );
            } );
    },

    // ---- helpers -----------------------------------------------------------

    show: function ( panel ) {

        this.root.querySelector( '.owa_realtimeSummary' ).hidden = panel !== 'summary';
        this.root.querySelector( '.owa_realtimeVisitor' ).hidden = panel !== 'visitor';
    },

    status: function ( message, sticky ) {

        var el = this.root.querySelector( '.owa_realtimeStatus' );

        el.textContent = message || '';
        el.hidden      = ! message;
        el.classList.toggle( 'is-stopped', !! sticky );
    },

    text: function ( selector, value ) {

        var el = this.root.querySelector( selector );

        if ( el ) {

            el.textContent = value;
        }
    },

    /** A count in the install's locale. */
    number: function ( n ) {

        return OWA.util.formatNumber( Number( n || 0 ) );
    },

    /** Minutes before this one, in the install's locale: "this minute", "3 minutes ago". */
    ago: function ( minutes ) {

        return new Intl.RelativeTimeFormat( OWA.locale(), { numeric: 'auto' } ).format( -minutes, 'minute' );
    },

    /** A raw ts (microseconds) as a wall-clock time in the installation's zone, in the install's locale. */
    clock: function ( usec ) {

        return new Date( Math.floor( usec / 1000 ) ).toLocaleTimeString( OWA.locale(), { timeZone: this.timezone } );
    }
};

/**
 * The realtime report starts from the data report_realtime.php hands over:
 *
 *   <script type="application/json" data-ui="realtime:config">{ "apiUrl", "nonce", "propertyId", "mapUrl", "timezone", "minutes", "interval" }</script>
 */
export const REALTIME_SELECTOR = '[data-ui="realtime:config"]';

/**
 * Start the report under #owa_realtime, when its data is on the page.
 *
 * @return {Object|null} the OWA.realtime started
 */
export function startRealtime() {

    var holder = document.querySelector( REALTIME_SELECTOR );

    if ( ! holder ) {
        return null;
    }

    var realtime = new OWA.realtime( document.getElementById( 'owa_realtime' ), JSON.parse( holder.textContent || '{}' ) );

    realtime.start();

    return realtime;
}

if ( typeof document !== 'undefined' ) {

    if ( document.readyState === 'loading' ) {
        document.addEventListener( 'DOMContentLoaded', startRealtime );
    } else {
        startRealtime();
    }
}

export { OWA };
