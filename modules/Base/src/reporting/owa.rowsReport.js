import jQuery from 'jquery';
import { OWA } from './owa.format.js';

/**
 * A report whose rows the server computed, rather than the reporting API
 * returning them: the funnel (visualization_funnel.php), and a module's
 * report built the same way. The template hands over everything this needs:
 *
 *   <script type="application/json" data-ui="rows-report:config">
 *     { "grid": "funnel-steps-grid", "item": "funnelSteps", "table": { "resultsRows": [ ... ] },
 *       "gridOptions": { "columnFormatters": { ... } },
 *       "rows": { "url": "<its rows action>", "nonce": "...", "params": { <the report's scope> } },
 *       "filter": { "ids": "funnel", "item": "funnelConstraints",
 *                   "dimensions": [ ... ], "metrics": [ ... ],
 *                   "filters": { "dimensionFilters": [ ... ], "metricFilters": [ ... ] } },
 *       "reloadOn": [ { "input": "funnel-scope-visitor", "params": { "owa_funnelScope": "visitor" } } ],
 *       "sizedWindow": { "link": "a.owa_overlayLink", "name": "..." } }
 *   </script>
 *
 * The grid is the standard one, given the rows instead of a URL, published as
 * OWA.items[item]. When the filter pills (filter_pills.php's elements, named
 * from `ids`) change, the report is asked of its rows action again
 * (Controller\Traits\ReportRows), the filters in the JSON body -- no URL
 * carries them -- and each of the page's `[data-rows-part]` elements is
 * replaced by the answer's of the same name, the grid drawn again in them. A pager link in
 * those parts asks for its page the same way, with the filters. The pills are
 * published as OWA.items[filter.item], whose apply(parts) does what a
 * change in the pills does. Each `reloadOn` input reloads the page with its
 * parameters, or, once filters are applied, asks the report again with them
 * and sets them on the URL. A `sizedWindow` link opens in a window of its
 * data-width by data-height.
 */

/** A report's data. */
export const ROWS_REPORT_SELECTOR = '[data-ui="rows-report:config"]';

/**
 * The page's URL with these parameters set, every other one -- period,
 * site -- kept.
 *
 * @param  {string}  href
 * @param  {Object}  params     name => value
 * @return {string}
 */
export function reloadUrl( href, params ) {

    var url = new URL( href );

    Object.keys( params ).forEach( function ( k ) {

        url.searchParams.set( k, params[ k ] );
    } );

    return url.toString();
}

/** POSTs to a rows action as JSON. An object so a test can watch it. */
export var rowsRequest = {
    post: function ( url, body, done ) {
        return jQuery.ajax( {
            url:         url,
            method:      'POST',
            contentType: 'application/json',
            dataType:    'json',
            data:        JSON.stringify( body ),
            success:     done
        } );
    }
};

/** Go to a URL. An object so a test can watch it. */
export var navigate = {
    to: function ( url ) {
        window.location.href = url;
    }
};

/**
 * The standard grid, given rows instead of a URL, with its explorer controls
 * off: they re-query the result set's own URL, and these rows have none.
 *
 * @param  {string} domId
 * @param  {Object} table        a result set
 * @param  {Object} gridOptions  more of explorer.options.grid
 * @return {Object|null}         the explorer, or null with no rows
 */
export function rowsGrid( domId, table, gridOptions ) {

    if ( ! table || ! table.resultsRows || ! table.resultsRows.length ) {
        return null;
    }

    var rse = new OWA.resultSetExplorer( domId );

    rse.options.grid.showExplorerControls = false;

    Object.keys( gridOptions || {} ).forEach( function ( k ) {

        rse.options.grid[ k ] = gridOptions[ k ];
    } );

    rse.setResultSet( table );
    rse.refreshGrid();

    return rse;
}

/**
 * Filter pills that ask for the rows again when they change.
 *
 * @param  {Object}   filter    { ids, dimensions, metrics, filters }
 * @param  {Function} onFilter  given { dimensionFilters, metricFilters } on each change
 * @return {Object}             the OWA.filterPills
 */
export function filterPills( filter, onFilter ) {

    var applied = '';
    var ids     = {};

    // Each part's element id, as filter_pills.php draws them: funnelFilterCancel, ...
    [ [ 'pills', 'Filters' ], [ 'add', 'AddFilter' ], [ 'form', 'FilterForm' ],
        [ 'dimension', 'FilterDimension' ], [ 'operator', 'FilterOperator' ], [ 'value', 'FilterValue' ],
        [ 'addFilter', 'FilterAdd' ], [ 'cancel', 'FilterCancel' ] ].forEach( function ( part ) {

        ids[ part[0] ] = filter.ids + part[1];
    } );

    var pills = new OWA.filterPills( ids, OWA.filterPills.choices( filter.dimensions, filter.metrics ), function () {

        var now = JSON.stringify( pills.getParts() );

        if ( now !== applied ) {

            applied = now;
            onFilter( OWA.filterPills.byKind( pills.getParts() ) );
        }
    } );

    pills.setParts( OWA.filterPills.partsOf( filter.filters ) );
    applied = JSON.stringify( pills.getParts() );

    /** Show these parts as the pills, and ask for the rows under them. */
    pills.apply = function ( parts ) {

        pills.setParts( parts );
        applied = JSON.stringify( pills.getParts() );
        onFilter( OWA.filterPills.byKind( pills.getParts() ) );
    };

    return pills;
}

/**
 * The JSON body that asks a report's rows action for a page of rows under
 * these filters: the report's scope and own parameters, the filters, the
 * page after the first, and the action's nonce.
 *
 * @param  {Object} rows     the config's rows: { url, nonce, params }
 * @param  {Object} filters  { dimensionFilters, metricFilters }
 * @param  {number} page
 * @return {Object}
 */
export function rowsBody( rows, filters, page ) {

    return Object.assign( {}, rows.params || {}, {
        dimensionFilters: ( filters && filters.dimensionFilters ) || [],
        metricFilters:    ( filters && filters.metricFilters ) || [],
    }, page > 1 ? { page: page } : {}, { nonce: rows.nonce || '' } );
}

/**
 * Put each of the page's `[data-rows-part]` elements in place of the
 * answer's of the same name.
 *
 * @param {string} html  the report's body, as the rows action rendered it
 */
export function swapParts( html ) {

    var answer = jQuery( '<div></div>' ).append( jQuery.parseHTML( String( html || '' ) ) );

    answer.find( '[data-rows-part]' ).each( function () {

        var name = this.getAttribute( 'data-rows-part' );

        jQuery( '[data-rows-part="' + name + '"]' ).first().replaceWith( this );
    } );
}

/**
 * Ask the report's rows action for a page of rows under these filters, and
 * draw what it answers: its parts in place of the page's, and the grid in
 * them.
 *
 * @param {Object} config   see the top of this file
 * @param {Object} filters  { dimensionFilters, metricFilters }
 * @param {number} page
 */
export function requery( config, filters, page ) {

    config.applied = filters;

    return rowsRequest.post( config.rows.url, rowsBody( config.rows, filters, page ), function ( answer ) {

        var data = ( answer && answer.data ) || {};

        swapParts( data.html );

        var explorer = rowsGrid( config.grid, data.table, config.gridOptions );

        if ( config.item ) {
            OWA.items[ config.item ] = explorer;
        }

        // How many times the report has been drawn again, for a test to wait on.
        document.body.setAttribute( 'data-rows-drawn',
            String( ( parseInt( document.body.getAttribute( 'data-rows-drawn' ), 10 ) || 0 ) + 1 ) );
    } );
}

/** The page a pager link asks for: its `page` parameter, or 1. */
export function pageOf( href ) {

    var page = parseInt( new URL( href, window.location.href ).searchParams.get( 'page' ), 10 );

    return page > 0 ? page : 1;
}

/**
 * Start one report from its data.
 *
 * @param {Object} config  see the top of this file
 */
export function startRowsReport( config ) {

    var grid = rowsGrid( config.grid, config.table, config.gridOptions );

    if ( grid && config.item ) {
        OWA.items[ config.item ] = grid;
    }

    if ( config.filter ) {

        var pills = filterPills( config.filter, function ( filters ) {
            requery( config, filters, 1 );
        } );

        if ( config.filter.item ) {
            OWA.items[ config.filter.item ] = pills;
        }
    }

    /*
     * Once the filters have changed, a pager link asks for its page with them
     * rather than loading the page, which takes none.
     */
    if ( config.rows ) {

        jQuery( document ).on( 'click', '[data-rows-part] .owa_pagination a', function ( e ) {

            if ( ! config.applied ) {
                return;
            }

            e.preventDefault();
            requery( config, config.applied, pageOf( this.getAttribute( 'href' ) ) );
        } );
    }

    ( config.reloadOn || [] ).forEach( function ( on ) {

        jQuery( document.getElementById( on.input ) ).change( function () {

            // With filters applied, the report is asked again with them; the
            // URL takes the parameters, and not the filters.
            if ( config.rows && config.applied ) {

                Object.keys( on.params ).forEach( function ( k ) {
                    config.rows.params[ k.replace( /^owa_/, '' ) ] = on.params[ k ];
                } );

                window.history.replaceState( null, '', reloadUrl( window.location.href, on.params ) );
                requery( config, config.applied, 1 );

                return;
            }

            navigate.to( reloadUrl( window.location.href, on.params ) );
        } );
    } );

    /*
     * Delegated, so it keeps working when the grid redraws its rows. The window
     * is the size the link names: a replay positions events against the
     * viewport it was made in.
     */
    if ( config.sizedWindow ) {

        jQuery( document.getElementById( config.grid ) ).on( 'click', config.sizedWindow.link, function ( e ) {

            e.preventDefault();

            var link = jQuery( this );

            // noopener: the page opened is the tracked site's, and gets no
            // handle on this window.
            window.open(
                link.attr( 'href' ),
                config.sizedWindow.name,
                'menubar=yes,location=yes,resizable=no,scrollbars=yes,status=yes'
                    + ',height=' + link.data( 'height' ) + ',width=' + link.data( 'width' )
                    + ',noopener'
            );
        } );
    }
}

/** Each report starts where its template has handed its data over. */
function start() {

    Array.prototype.forEach.call( document.querySelectorAll( ROWS_REPORT_SELECTOR ), function ( el ) {

        startRowsReport( JSON.parse( el.textContent || '{}' ) );
    } );
}

if ( typeof document !== 'undefined' ) {

    if ( document.readyState === 'loading' ) {
        document.addEventListener( 'DOMContentLoaded', start );
    } else {
        start();
    }
}

export { OWA };
