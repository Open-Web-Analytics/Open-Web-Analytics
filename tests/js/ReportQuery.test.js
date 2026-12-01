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
 * base.reportQueryAjax with the filters as the constraints string, and the
 * JSON body it is posted as, the filters as parts split by kind.
 */

const ACTION = 'https://owa.test/index.php?owa_do=base.reportQueryAjax';

beforeEach(() => {
    OWA.setSetting('report_query_url', ACTION);
    OWA.setSetting('report_query_nonce', 'n1');
    OWA.setSetting('metric_names', ['pageViews', 'visits']);
    OWA.setSetting('constraint_operators', ['==', '!=', '>=', '<=', '>', '<', '=~', '!~', '=@', '!@']);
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

test('a query is a URL on the action, its filters the constraints string', () => {
    const url = new URL(OWA.reportQuery.url(QUERY));

    expect(url.origin + url.pathname).toBe('https://owa.test/index.php');
    expect(url.searchParams.get('owa_do')).toBe('base.reportQueryAjax');
    expect(url.searchParams.get('constraints')).toBe('pagePath=@/a%2Cb,pageTitle==(not set),pageViews>2');
    expect(url.searchParams.get('rowValues')).toBe('{"pagePath":["/a","/b,c"]}');
    expect(url.searchParams.has('dimensionFilters')).toBe(false);
    expect([url.searchParams.get('metrics'), url.searchParams.get('sort'), url.searchParams.get('segment')])
        .toEqual(['pageViews', 'pageViews-,pagePath', 'deviceType==mobile']);
});

test('its URL is posted as the JSON body the action takes, without the action\'s own parameters, the filters split by kind', () => {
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

test('== is left out of a part, as an author leaves it out', () => {
    expect(OWA.reportQuery.body(ACTION + '&constraints=' + encodeURIComponent('pagePath==/a,visits==3')))
        .toMatchObject({ dimensionFilters: [{ dimension: 'pagePath', value: '/a' }], metricFilters: [{ metric: 'visits', value: '3' }] });
});

test('getJSON posts the body to the action, as JSON', () => {
    const ajax = jest.spyOn($, 'ajax').mockImplementation(() => $.Deferred().promise());
    const done = () => {};

    OWA.reportQuery.getJSON(OWA.reportQuery.url({ metrics: 'visits', siteId: 's1' }), '', done);

    const opts = ajax.mock.calls[0][0];

    expect([opts.url, opts.method, opts.contentType, opts.dataType, opts.success])
        .toEqual(['https://owa.test/index.php?owa_do=base.reportQueryAjax', 'POST', 'application/json', 'json', done]);
    expect(JSON.parse(opts.data)).toEqual({ metrics: ['visits'], siteId: 's1', nonce: 'n1' });
});

test('a result set with a query has its URL, and the next and previous pages\'', () => {
    const rs = new OWA.resultSet({ query: { metrics: 'visits', page: 2 }, more: true });

    expect(rs.self).toBe(ACTION + '&metrics=visits&page=2');
    expect(rs.next).toBe(ACTION + '&metrics=visits&page=3');
    expect(rs.previous).toBe(ACTION + '&metrics=visits&page=1');

    const first = new OWA.resultSet({ query: { metrics: 'visits', page: 1 }, more: false });

    expect([first.next, first.previous]).toEqual([undefined, undefined]);
    expect(new OWA.resultSet({ query: null }).self).toBeUndefined();
});
