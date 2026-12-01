// The explorer imports jQuery as a namespace and calls it; see DataGrid.test.js.
jest.mock('jquery', () => {
    const jq = jest.requireActual('jquery');
    jq.__esModule = true;
    return jq;
});

import { OWA } from '../../modules/Base/src/reporting/owa.format.js';

const $ = require('jquery');

global.jQuery = global.$ = $;

require('../../modules/Base/src/reporting/owa.resultSetExplorer.js');

/**
 * A report query as the widgets hold it (OWA.reportQuery): an object, posted
 * as the JSON body of base.reportQueryAjax. No URL carries one.
 */

const ACTION = 'https://owa.test/index.php?owa_do=base.reportQueryAjax';

beforeEach(() => {
    OWA.setSetting('report_query_url', ACTION);
    OWA.setSetting('report_query_nonce', 'n1');
    OWA.setSetting('metric_names', ['pageViews', 'visits']);
    OWA.setSetting('constraint_empty_tests', { empty: '==(not set)', notEmpty: '!=(not set)' });
});

afterEach(() => {
    jest.restoreAllMocks();
});

const QUERY = {
    metrics: ['pageViews'], dimensions: ['pagePath'], period: 'today', page: 2, resultsPerPage: 10,
    sort: [{ name: 'pageViews', descending: true }, { name: 'pagePath' }],
    segment: [{ dimension: 'deviceType', value: 'mobile' }],
    rowValues: { pagePath: ['/a', '/b,c'] },
    dimensionFilters: [{ dimension: 'pagePath', operator: '=@', value: '/a,b' }, { dimension: 'pageTitle', operator: 'empty' }],
    metricFilters: [{ metric: 'pageViews', operator: '>', value: '2' }],
};

test('a changed copy leaves the query as it was, and drops what is emptied', () => {
    const changed = OWA.reportQuery.with(QUERY, { page: null, dimensions: ['pageTitle'], metricFilters: [] });

    expect(changed.page).toBeUndefined();
    expect(changed.dimensions).toEqual(['pageTitle']);
    expect(changed).not.toHaveProperty('metricFilters');
    expect(changed.sort).toBe(QUERY.sort);
    expect(QUERY.page).toBe(2);
    expect(QUERY.dimensions).toEqual(['pagePath']);
});

test('a list parameter is a list, or none', () => {
    expect(OWA.reportQuery.list(QUERY, 'metrics')).toEqual(['pageViews']);
    expect(OWA.reportQuery.list(QUERY, 'nothing')).toEqual([]);
    expect(OWA.reportQuery.list(null, 'metrics')).toEqual([]);
    expect(OWA.reportQuery.list({ metrics: 'pageViews' }, 'metrics')).toEqual([]);
});

test('the body is the query, empty parameters left out, with the page\'s nonce', () => {
    expect(OWA.reportQuery.body(Object.assign({}, QUERY, { nonce: 'old', compare: '', metricFilters: [] }))).toEqual({
        metrics: ['pageViews'], dimensions: ['pagePath'], period: 'today', page: 2, resultsPerPage: 10,
        sort: [{ name: 'pageViews', descending: true }, { name: 'pagePath' }],
        segment: [{ dimension: 'deviceType', value: 'mobile' }],
        rowValues: { pagePath: ['/a', '/b,c'] },
        dimensionFilters: [{ dimension: 'pagePath', operator: '=@', value: '/a,b' }, { dimension: 'pageTitle', operator: 'empty' }],
        nonce: 'n1',
    });
});

test('its filters, as the grid edits them, and back split by kind', () => {
    const list = OWA.reportQuery.filters(QUERY);

    expect(list).toEqual([
        { name: 'pagePath', operator: '=@', value: '/a,b' },
        { name: 'pageTitle', operator: '==(not set)', value: '' },
        { name: 'pageViews', operator: '>', value: '2' },
    ]);

    const again = OWA.reportQuery.withFilters(QUERY, list.slice(0, 1).concat([{ name: 'visits', operator: '==', value: '3' }]));

    expect(again.dimensionFilters).toEqual([{ dimension: 'pagePath', operator: '=@', value: '/a,b' }]);
    expect(again.metricFilters).toEqual([{ metric: 'visits', value: '3' }]);
    expect(OWA.reportQuery.withFilters(QUERY, [])).not.toHaveProperty('dimensionFilters');
    expect(OWA.reportQuery.filters(null)).toEqual([]);
});

test('getJSON posts the body to the action, as JSON', () => {
    const ajax = jest.spyOn($, 'ajax').mockImplementation(() => $.Deferred().promise());
    const done = () => {};

    OWA.reportQuery.getJSON({ metrics: ['visits'], siteId: 's1' }, done);

    const opts = ajax.mock.calls[0][0];

    expect([opts.url, opts.method, opts.contentType, opts.dataType, opts.success])
        .toEqual(['https://owa.test/index.php?owa_do=base.reportQueryAjax', 'POST', 'application/json', 'json', done]);
    expect(JSON.parse(opts.data)).toEqual({ metrics: ['visits'], siteId: 's1', nonce: 'n1' });
});

test('a result set keeps the query it answers with, and no URL', () => {
    const rs = new OWA.resultSet({ query: { metrics: ['visits'], page: 2 }, more: true });

    expect(rs.query).toEqual({ metrics: ['visits'], page: 2 });
    expect(rs).not.toHaveProperty('self');
    expect(rs).not.toHaveProperty('next');
    expect(rs).not.toHaveProperty('previous');
});
