/**
 * What the reporting code reads from a result set's URL, and the URL it asks
 * for next.
 *
 * A result set's `self` is OWA.reportQuery.url() of its query: each list or
 * object as its JSON, URL-encoded once. A value is read decoded once. A
 * requery is checked by the parameters PHP reads from it, in order, with each
 * JSON one decoded, since that is what the server acts on.
 */

jest.mock( 'jquery', () => {
    const jq = jest.requireActual( 'jquery' );
    jq.__esModule = true;
    return jq;
} );

import { OWA } from '../../modules/Base/src/reporting/owa.format.js';

const $ = require( 'jquery' );

global.jQuery = global.$ = $;

require( '../../modules/Base/src/reporting/owa.kpibox.js' );
require( '../../modules/Base/src/reporting/owa.areachart.js' );
require( '../../modules/Base/src/reporting/owa.resultSetExplorer.js' );

const API = 'https://owa.test/owa/index.php?owa_do=base.reportQueryAjax';

const FILTERS = [
    { dimension: 'medium', value: 'referral' },
    { dimension: 'pageUrl', operator: '=@', value: 'a+b c' },
    { dimension: 'city', value: 'Zürich' },
    { dimension: 'pageTitle', value: '50% off, now|x:y' },
];

const QUERY = {
    metrics: [ 'visits', 'pageViews' ],
    dimensions: [ 'date', 'medium' ],
    dimensionFilters: FILTERS,
    period: 'last_seven_days',
    sort: [ { name: 'visits', descending: true } ],
    page: 3,
    resultsPerPage: 25,
};

let SELF;

beforeEach( () => {
    OWA.setSetting( 'report_query_url', API );
    OWA.setSetting( 'metric_names', [ 'visits', 'pageViews' ] );
    OWA.setSetting( 'constraint_empty_tests', { empty: '==(not set)', notEmpty: '!=(not set)' } );
    SELF = OWA.reportQuery.url( QUERY );
} );

/** The parameters PHP's $_GET holds for a URL, in order, a JSON one decoded. */
function php( url ) {
    const query = url.split( '#' )[0].split( '?' ).slice( 1 ).join( '?' );
    const dec   = ( s ) => decodeURIComponent( s.replace( /\+/g, '%20' ) );
    const out   = [];

    query.split( '&' ).forEach( ( pair ) => {
        if ( pair === '' ) {
            return;
        }
        const at    = pair.indexOf( '=' );
        const name  = dec( at === -1 ? pair : pair.slice( 0, at ) );
        const value = at === -1 ? '' : dec( pair.slice( at + 1 ) );

        out.push( [ name, OWA.reportQuery.JSON_FIELDS.indexOf( name ) !== -1 ? JSON.parse( value ) : value ] );
    } );

    return out;
}

/** SELF's parameters with these set (in place, or appended) and those removed. */
function params( set, remove = [] ) {
    const out = php( SELF ).filter( ( [ k ] ) => remove.indexOf( k ) === -1 );

    Object.keys( set ).forEach( ( k ) => {
        const at = out.findIndex( ( [ name ] ) => name === k );
        if ( at === -1 ) {
            out.push( [ k, set[k] ] );
        } else {
            out[at][1] = set[k];
        }
    } );

    return out;
}

afterEach( () => jest.restoreAllMocks() );

describe( 'a value read from a result set\'s URL', () => {

    test( 'the filters are read as the query gave them, + % , and all', () => {
        expect( OWA.dataGrid.prototype.constraints( { self: SELF } ) ).toEqual( [
            { name: 'medium', operator: '==', value: 'referral' },
            { name: 'pageUrl', operator: '=@', value: 'a+b c' },
            { name: 'city', operator: '==', value: 'Zürich' },
            { name: 'pageTitle', operator: '==', value: '50% off, now|x:y' },
        ] );
        expect( OWA.dataGrid.emptyText( { self: SELF }, null ) ).toBe( 'No data matches these filters.' );
    } );

    test( 'a URL without filters has none', () => {
        const self = OWA.reportQuery.url( { dimensions: [ 'date' ] } );

        expect( OWA.dataGrid.prototype.constraints( { self: self } ) ).toEqual( [] );
        expect( OWA.dataGrid.emptyText( { self: self }, null ) ).toBe( 'No data for this period.' );
    } );

    test( 'a widget\'s own filters are not the reader\'s', () => {
        expect( OWA.dataGrid.emptyText( { self: SELF }, { dimensionFilters: FILTERS } ) ).toBe( 'No data for this period.' );
        expect( OWA.dataGrid.emptyText( { self: SELF }, { dimensionFilters: FILTERS.slice( 1 ) } ) ).toBe( 'No data matches these filters.' );
    } );

    test( 'a grid\'s dimensions', () => {
        expect( OWA.dataGrid.prototype.getDimensions( { self: SELF } ) ).toEqual( [ 'date', 'medium' ] );
        expect( OWA.dataGrid.prototype.getDimensions( { self: OWA.reportQuery.url( { metrics: [ 'visits' ] } ) } ) ).toEqual( [] );
    } );

    test( 'a relative URL is read the same', () => {
        expect( OWA.dataGrid.prototype.getDimensions( { self: '/owa/index.php?dimensions=' + encodeURIComponent( '["date","medium"]' ) } ) )
            .toEqual( [ 'date', 'medium' ] );
    } );

    test( 'a card names its first metric and its first dimension', () => {
        const that = { options: {}, labelOf: ( rs, name ) => '[' + name + ']' };
        const rs   = { self: SELF, aggregates: { visits: { value: 5, formatted_value: '5', data_type: 'integer' } } };

        const $summary = OWA.dataGrid.prototype.cardSummary.call( that, rs );

        expect( $summary.find( '[data-ui="card-explain"]' ).text() ).toBe( '[visits] by [date]' );
    } );

    test( 'the metric boxes read the metrics', () => {
        expect( OWA.kpiBox.prototype.queryMetrics( { self: SELF } ) ).toEqual( [ 'visits', 'pageViews' ] );
        expect( OWA.kpiBox.prototype.queryMetrics( { self: OWA.reportQuery.url( { dimensions: [ 'date' ] } ) } ) ).toEqual( [] );
    } );

    test( 'the trend linked to a grid reads the grid\'s dimensions', () => {
        const row = {
            'browserType+1': { value: 'Chrome', formatted_value: 'Chrome' },
            'osType%25': { value: 'Mac', formatted_value: 'Mac' },
        };
        const self = OWA.reportQuery.url( { dimensions: [ 'browserType+1', 'osType%25' ] } );
        const g = { resultSet: { self: self, resultsRows: [ row ] }, setResultSet( rs ) { this.resultSet = rs; } };
        const trendExplorer = { areaChart: { plotRows: jest.fn() } };

        OWA.linkTrendToGrid( trendExplorer, g );

        expect( trendExplorer.areaChart.plotRows.mock.calls[0][0] ).toEqual( [ 'browserType+1', 'osType%25' ] );
    } );
} );

describe( 'the URL a grid asks for next', () => {

    let explorer;
    let requested;

    beforeEach( () => {
        document.body.innerHTML = '<div id="grid"></div>';
        explorer = new OWA.resultSetExplorer( 'grid' );
        explorer.resultSet = { self: SELF };
        requested = null;
        jest.spyOn( explorer, 'getNewResultSet' ).mockImplementation( ( u ) => { requested = u; } );
    } );

    test( 'a sort keeps the rest of the query and drops the page', () => {
        explorer.changeSort( 'pageViews', 'desc' );
        expect( requested.split( '?' )[0] ).toBe( API.split( '?' )[0] );
        expect( php( requested ) ).toEqual( params( { sort: [ { name: 'pageViews', descending: true } ] }, [ 'page' ] ) );

        explorer.changeSort( 'date', 'asc' );
        expect( php( requested ) ).toEqual( params( { sort: [ { name: 'date' } ] }, [ 'page' ] ) );
    } );

    test( 'a swapped dimension replaces it; a new one is added', () => {
        explorer.changeDimension( 'medium', 'source' );
        expect( php( requested ) ).toEqual( params( { dimensions: [ 'date', 'source' ] }, [ 'page' ] ) );

        explorer.changeDimension( '', 'browserType' );
        expect( php( requested ) ).toEqual( params( { dimensions: [ 'date', 'medium', 'browserType' ] }, [ 'page' ] ) );
    } );

    test( 'a swapped dimension on a URL with no dimensions asks for nothing, and does not throw', () => {
        explorer.resultSet = { self: OWA.reportQuery.url( { metrics: [ 'visits' ] } ) };

        expect( () => explorer.changeDimension( 'medium', 'source' ) ).not.toThrow();
        expect( requested ).toBeNull();
    } );

    test( 'a dimension list', () => {
        explorer.setDimensionList( [ 'pageUrl', 'browserType' ] );
        expect( php( requested ) ).toEqual( params( { dimensions: [ 'pageUrl', 'browserType' ] }, [ 'page' ] ) );
    } );

    test( 'filters reach the server as they were given, + & = # ; and all', () => {
        const list = [ { name: 'pageUrl', operator: '=@', value: 'a+b c' }, { name: 'n', operator: '==', value: '1;2&3=4#5*~!\'(),x' },
            { name: 'visits', operator: '>', value: '2' } ];

        explorer.changeConstraints( list );
        expect( php( requested ) ).toEqual( params( {
            dimensionFilters: [ { dimension: 'pageUrl', operator: '=@', value: 'a+b c' }, { dimension: 'n', value: '1;2&3=4#5*~!\'(),x' } ],
            metricFilters: [ { metric: 'visits', operator: '>', value: '2' } ],
        }, [ 'page' ] ) );
    } );

    test( 'a page, and a page size', () => {
        explorer.changePage( 4 );
        expect( php( requested ) ).toEqual( params( { page: '4' } ) );

        explorer.changePage( 2, 50 );
        expect( php( requested ) ).toEqual( params( { page: '2', resultsPerPage: '50' } ) );
    } );

    test( 'a relative URL is asked for on the page\'s own origin', () => {
        explorer.resultSet = { self: '/owa/index.php?dimensions=' + encodeURIComponent( '["date"]' ) + '&page=2' };

        explorer.changeSort( 'visits', 'desc' );

        expect( requested.split( '?' )[0] ).toBe( window.location.origin + '/owa/index.php' );
        expect( php( requested ) ).toEqual( [ [ 'dimensions', [ 'date' ] ], [ 'sort', [ { name: 'visits', descending: true } ] ] ] );
    } );
} );

describe( 'the URL a trend asks for next', () => {

    function chart() {
        const c = new OWA.areaChart();
        c.xDimension = 'date';
        c.explorer = { resultSet: { self: SELF }, getNewResultSet: jest.fn() };
        return c;
    }

    function capture() {
        const asked = [];
        const answers = [];
        jest.spyOn( OWA.reportQuery, 'getJSON' ).mockImplementation( ( u, d, done ) => {
            asked.push( u );
            answers.push( done );
            return $.Deferred().promise();
        } );
        return { asked, answers };
    }

    test( 'a broken-out trend\'s total is the query by its axis alone', () => {
        const { asked } = capture();

        expect( chart().totalsOf( { self: SELF }, 'date', 'visits' ) ).toBeNull();

        expect( asked ).toHaveLength( 1 );
        expect( php( asked[0] ) ).toEqual( params( { dimensions: [ 'date' ] }, [ 'page', 'sort', 'resultsPerPage' ] ) );
    } );

    test( 'the grid\'s rows, page by page', () => {
        const { asked, answers } = capture();
        const was = OWA.getSetting( 'max_results_per_page' );
        OWA.setSetting( 'max_results_per_page', 1 );

        try {
            const c = chart();
            c.plot = { dims: [ 'browserType' ], rows: [ { values: { browserType: 'Chrome' } }, { values: { browserType: 'Safari +1 %2B' } } ] };
            c.fetchRows();

            const rows = {
                dimensions: [ 'date', 'browserType' ],
                rowValues: { browserType: [ 'Chrome', 'Safari +1 %2B' ] },
                resultsPerPage: '1',
                sort: [ { name: 'date' }, { name: 'browserType' } ],
            };

            expect( asked ).toHaveLength( 1 );
            expect( php( asked[0] ) ).toEqual( params( rows, [ 'page' ] ) );

            answers[0]( { resultsRows: [ { date: { value: '20261101' }, browserType: { value: 'Chrome' } } ] } );

            expect( asked ).toHaveLength( 2 );
            expect( php( asked[1] ) ).toEqual( params( rows, [ 'page' ] ).concat( [ [ 'page', '2' ] ] ) );
        } finally {
            OWA.setSetting( 'max_results_per_page', was );
        }
    } );

    test( 'a different grain swaps the axis and sorts by it', () => {
        const c = chart();
        c.options.series = [ { x: 'date' } ];

        c.changeGranularity( 'month' );

        expect( php( c.explorer.getNewResultSet.mock.calls[0][0] ) )
            .toEqual( params( { dimensions: [ 'month', 'medium' ], sort: [ { name: 'month' } ] }, [ 'page' ] ) );
    } );

    test( 'a breakdown is the axis and that dimension, a page of up to 1000 rows', () => {
        const c = chart();
        c.options.series = [ { series: 'medium' } ];

        expect( c.changeBreakdown( 'browserType' ) ).toBe( true );

        expect( php( c.explorer.getNewResultSet.mock.calls[0][0] ) )
            .toEqual( params( { dimensions: [ 'date', 'browserType' ], resultsPerPage: '1000' }, [ 'page' ] ) );
    } );
} );
