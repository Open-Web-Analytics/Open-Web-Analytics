/**
 * What the reporting code reads from a result set's query, and the query it
 * asks for next.
 *
 * A result set answers with the query that made it (resultSet.query), an
 * object, and a control asks for a changed copy of it, posted as JSON
 * (OWA.reportQuery.getJSON()). No URL carries a query.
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

beforeEach( () => {
    OWA.setSetting( 'metric_names', [ 'visits', 'pageViews' ] );
    OWA.setSetting( 'constraint_empty_tests', { empty: '==(not set)', notEmpty: '!=(not set)' } );
} );

/** QUERY with these set and those removed. */
function params( set, remove = [] ) {
    const out = Object.assign( {}, QUERY, set );

    remove.forEach( ( k ) => delete out[k] );

    return out;
}

afterEach( () => jest.restoreAllMocks() );

describe( 'a value read from a result set\'s query', () => {

    test( 'the filters are read as the query gave them, + % , and all', () => {
        expect( OWA.dataGrid.prototype.constraints( { query: QUERY } ) ).toEqual( [
            { name: 'medium', operator: '==', value: 'referral' },
            { name: 'pageUrl', operator: '=@', value: 'a+b c' },
            { name: 'city', operator: '==', value: 'Zürich' },
            { name: 'pageTitle', operator: '==', value: '50% off, now|x:y' },
        ] );
        expect( OWA.dataGrid.emptyText( { query: QUERY }, null ) ).toBe( 'No data matches these filters.' );
    } );

    test( 'a query without filters has none', () => {
        const query = { dimensions: [ 'date' ] };

        expect( OWA.dataGrid.prototype.constraints( { query: query } ) ).toEqual( [] );
        expect( OWA.dataGrid.emptyText( { query: query }, null ) ).toBe( 'No data for this period.' );
    } );

    test( 'a widget\'s own filters are not the reader\'s', () => {
        expect( OWA.dataGrid.emptyText( { query: QUERY }, { dimensionFilters: FILTERS } ) ).toBe( 'No data for this period.' );
        expect( OWA.dataGrid.emptyText( { query: QUERY }, { dimensionFilters: FILTERS.slice( 1 ) } ) ).toBe( 'No data matches these filters.' );
    } );

    test( 'a grid\'s dimensions; computed rows have no query and none', () => {
        expect( OWA.dataGrid.prototype.getDimensions( { query: QUERY } ) ).toEqual( [ 'date', 'medium' ] );
        expect( OWA.dataGrid.prototype.getDimensions( { query: { metrics: [ 'visits' ] } } ) ).toEqual( [] );
        expect( OWA.dataGrid.prototype.getDimensions( { resultsRows: [] } ) ).toEqual( [] );
    } );

    test( 'a card names its first metric and its first dimension', () => {
        const that = { options: {}, labelOf: ( rs, name ) => '[' + name + ']' };
        const rs   = { query: QUERY, aggregates: { visits: { value: 5, formatted_value: '5', data_type: 'integer' } } };

        const $summary = OWA.dataGrid.prototype.cardSummary.call( that, rs );

        expect( $summary.find( '[data-ui="card-explain"]' ).text() ).toBe( '[visits] by [date]' );
    } );

    test( 'the metric boxes read the metrics', () => {
        expect( OWA.kpiBox.prototype.queryMetrics( { query: QUERY } ) ).toEqual( [ 'visits', 'pageViews' ] );
        expect( OWA.kpiBox.prototype.queryMetrics( { query: { dimensions: [ 'date' ] } } ) ).toEqual( [] );
    } );

    test( 'the trend linked to a grid reads the grid\'s dimensions', () => {
        const row = {
            'browserType+1': { value: 'Chrome', formatted_value: 'Chrome' },
            'osType%25': { value: 'Mac', formatted_value: 'Mac' },
        };
        const g = { resultSet: { query: { dimensions: [ 'browserType+1', 'osType%25' ] }, resultsRows: [ row ] }, setResultSet( rs ) { this.resultSet = rs; } };
        const trendExplorer = { areaChart: { plotRows: jest.fn() } };

        OWA.linkTrendToGrid( trendExplorer, g );

        expect( trendExplorer.areaChart.plotRows.mock.calls[0][0] ).toEqual( [ 'browserType+1', 'osType%25' ] );
    } );
} );

describe( 'the query a grid asks for next', () => {

    let explorer;
    let requested;

    beforeEach( () => {
        document.body.innerHTML = '<div id="grid"></div>';
        explorer = new OWA.resultSetExplorer( 'grid' );
        explorer.resultSet = { query: QUERY };
        requested = null;
        jest.spyOn( explorer, 'getNewResultSet' ).mockImplementation( ( q ) => { requested = q; } );
    } );

    test( 'a sort keeps the rest of the query and drops the page', () => {
        explorer.changeSort( 'pageViews', 'desc' );
        expect( requested ).toEqual( params( { sort: [ { name: 'pageViews', descending: true } ] }, [ 'page' ] ) );

        explorer.changeSort( 'date', 'asc' );
        expect( requested ).toEqual( params( { sort: [ { name: 'date' } ] }, [ 'page' ] ) );
        expect( QUERY.page ).toBe( 3 );
    } );

    test( 'a swapped dimension replaces it; a new one is added', () => {
        explorer.changeDimension( 'medium', 'source' );
        expect( requested ).toEqual( params( { dimensions: [ 'date', 'source' ] }, [ 'page' ] ) );

        explorer.changeDimension( '', 'browserType' );
        expect( requested ).toEqual( params( { dimensions: [ 'date', 'medium', 'browserType' ] }, [ 'page' ] ) );
        expect( QUERY.dimensions ).toEqual( [ 'date', 'medium' ] );
    } );

    test( 'a swapped dimension on a query with no dimensions asks for nothing, and does not throw', () => {
        explorer.resultSet = { query: { metrics: [ 'visits' ] } };

        expect( () => explorer.changeDimension( 'medium', 'source' ) ).not.toThrow();
        expect( requested ).toBeNull();
    } );

    test( 'a dimension list', () => {
        explorer.setDimensionList( [ 'pageUrl', 'browserType' ] );
        expect( requested ).toEqual( params( { dimensions: [ 'pageUrl', 'browserType' ] }, [ 'page' ] ) );
    } );

    test( 'filters reach the server as they were given, + & = # ; and all', () => {
        const list = [ { name: 'pageUrl', operator: '=@', value: 'a+b c' }, { name: 'n', operator: '==', value: '1;2&3=4#5*~!\'(),x' },
            { name: 'visits', operator: '>', value: '2' } ];

        explorer.changeConstraints( list );
        expect( requested ).toEqual( params( {
            dimensionFilters: [ { dimension: 'pageUrl', operator: '=@', value: 'a+b c' }, { dimension: 'n', value: '1;2&3=4#5*~!\'(),x' } ],
            metricFilters: [ { metric: 'visits', operator: '>', value: '2' } ],
        }, [ 'page' ] ) );
    } );

    test( 'a page, and a page size', () => {
        explorer.changePage( 4 );
        expect( requested ).toEqual( params( { page: 4 } ) );

        // Another page size starts again at page one.
        explorer.changePage( 2, 50 );
        expect( requested ).toEqual( params( { page: 1, resultsPerPage: 50 } ) );

        explorer.changePage( 2, 25 );
        expect( requested ).toEqual( params( { page: 2 } ) );
    } );
} );

describe( 'the query a trend asks for next', () => {

    function chart() {
        const c = new OWA.areaChart();
        c.xDimension = 'date';
        c.explorer = {
            resultSet: { query: QUERY },
            getNewResultSet: jest.fn(),
            queryWith: OWA.resultSetExplorer.prototype.queryWith,
        };
        return c;
    }

    function capture() {
        const asked = [];
        const answers = [];
        jest.spyOn( OWA.reportQuery, 'getJSON' ).mockImplementation( ( q, done ) => {
            asked.push( q );
            answers.push( done );
            return $.Deferred().promise();
        } );
        return { asked, answers };
    }

    test( 'a broken-out trend\'s total is the query by its axis alone', () => {
        const { asked } = capture();

        expect( chart().totalsOf( { query: QUERY }, 'date', 'visits' ) ).toBeNull();

        expect( asked ).toHaveLength( 1 );
        expect( asked[0] ).toEqual( params( { dimensions: [ 'date' ] }, [ 'page', 'sort', 'resultsPerPage' ] ) );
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
                resultsPerPage: 1,
                sort: [ { name: 'date' }, { name: 'browserType' } ],
            };

            expect( asked ).toHaveLength( 1 );
            expect( asked[0] ).toEqual( params( rows, [ 'page' ] ) );

            answers[0]( { resultsRows: [ { date: { value: '20261101' }, browserType: { value: 'Chrome' } } ] } );

            expect( asked ).toHaveLength( 2 );
            expect( asked[1] ).toEqual( params( Object.assign( {}, rows, { page: 2 } ) ) );
        } finally {
            OWA.setSetting( 'max_results_per_page', was );
        }
    } );

    test( 'a different grain swaps the axis and sorts by it', () => {
        const c = chart();
        c.options.series = [ { x: 'date' } ];

        c.changeGranularity( 'month' );

        expect( c.explorer.getNewResultSet.mock.calls[0][0] )
            .toEqual( params( { dimensions: [ 'month', 'medium' ], sort: [ { name: 'month' } ] }, [ 'page' ] ) );
    } );

    test( 'a breakdown is the axis and that dimension, a page of up to 1000 rows', () => {
        const c = chart();
        c.options.series = [ { series: 'medium' } ];

        expect( c.changeBreakdown( 'browserType' ) ).toBe( true );

        expect( c.explorer.getNewResultSet.mock.calls[0][0] )
            .toEqual( params( { dimensions: [ 'date', 'browserType' ], resultsPerPage: 1000 }, [ 'page' ] ) );
    } );
} );
