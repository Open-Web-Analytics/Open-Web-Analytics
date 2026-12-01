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
 * A report query as the widgets hold it (OWA.reportQuery): a URL on
 * base.reportQueryAjax with each list as its JSON, and the JSON body it is
 * posted as.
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

test('a query is a URL on the action, each list its JSON', () => {
    const url = new URL(OWA.reportQuery.url(QUERY));

    expect(url.origin + url.pathname).toBe('https://owa.test/index.php');
    expect(url.searchParams.get('owa_do')).toBe('base.reportQueryAjax');
    expect(JSON.parse(url.searchParams.get('dimensionFilters'))).toEqual(QUERY.dimensionFilters);
    expect(JSON.parse(url.searchParams.get('sort'))).toEqual(QUERY.sort);
    expect(url.searchParams.get('metrics')).toBe('["pageViews"]');
    expect(url.searchParams.get('rowValues')).toBe('{"pagePath":["/a","/b,c"]}');
    expect(url.searchParams.has('constraints')).toBe(false);
});

test('an empty list is left off', () => {
    expect(new URL(OWA.reportQuery.url({ metrics: ['visits'], metricFilters: [] })).searchParams.has('metricFilters')).toBe(false);
});

test('its URL is posted as the JSON body the action takes, without the action\'s own parameters', () => {
    expect(OWA.reportQuery.body(OWA.reportQuery.url(QUERY) + '&nonce=old')).toEqual({
        metrics: ['pageViews'], dimensions: ['pagePath'], period: 'today', page: '2', resultsPerPage: '10',
        sort: [{ name: 'pageViews', descending: true }, { name: 'pagePath' }],
        segment: [{ dimension: 'deviceType', value: 'mobile' }],
        rowValues: { pagePath: ['/a', '/b,c'] },
        dimensionFilters: [{ dimension: 'pagePath', operator: '=@', value: '/a,b' }, { dimension: 'pageTitle', operator: 'empty' }],
        metricFilters: [{ metric: 'pageViews', operator: '>', value: '2' }],
        nonce: 'n1',
    });
});

test('its filters, as the grid edits them, and back on its URL split by kind', () => {
    const href = OWA.reportQuery.url(QUERY);
    const list = OWA.reportQuery.filters(href);

    expect(list).toEqual([
        { name: 'pagePath', operator: '=@', value: '/a,b' },
        { name: 'pageTitle', operator: '==(not set)', value: '' },
        { name: 'pageViews', operator: '>', value: '2' },
    ]);

    const again = OWA.reportQuery.withFilters(href, list.slice(0, 1).concat([{ name: 'visits', operator: '==', value: '3' }]));

    expect(OWA.reportQuery.param(again, 'dimensionFilters')).toEqual([{ dimension: 'pagePath', operator: '=@', value: '/a,b' }]);
    expect(OWA.reportQuery.param(again, 'metricFilters')).toEqual([{ metric: 'visits', value: '3' }]);
    expect(new URL(OWA.reportQuery.withFilters(href, [])).searchParams.has('dimensionFilters')).toBe(false);
});

test('getJSON posts the body to the action, as JSON', () => {
    const ajax = jest.spyOn($, 'ajax').mockImplementation(() => $.Deferred().promise());
    const done = () => {};

    OWA.reportQuery.getJSON(OWA.reportQuery.url({ metrics: ['visits'], siteId: 's1' }), '', done);

    const opts = ajax.mock.calls[0][0];

    expect([opts.url, opts.method, opts.contentType, opts.dataType, opts.success])
        .toEqual(['https://owa.test/index.php?owa_do=base.reportQueryAjax', 'POST', 'application/json', 'json', done]);
    expect(JSON.parse(opts.data)).toEqual({ metrics: ['visits'], siteId: 's1', nonce: 'n1' });
});

test('a result set with a query has its URL, and the next and previous pages\'', () => {
    const rs = new OWA.resultSet({ query: { metrics: ['visits'], page: 2 }, more: true });
    const m  = '&metrics=' + encodeURIComponent('["visits"]');

    expect(rs.self).toBe(ACTION + m + '&page=2');
    expect(rs.next).toBe(ACTION + m + '&page=3');
    expect(rs.previous).toBe(ACTION + m + '&page=1');

    const first = new OWA.resultSet({ query: { metrics: ['visits'], page: 1 }, more: false });

    expect([first.next, first.previous]).toEqual([undefined, undefined]);
    expect(new OWA.resultSet({ query: null }).self).toBeUndefined();
});
