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
 * A change of filter or grouping requests the first page; a page change
 * keeps the rest of the query.
 */
describe('the page a requery asks for', () => {

    const query = { dimensions: ['pagePath'], page: 3, resultsPerPage: 25 };
    let explorer;
    let requested;

    beforeEach(() => {
        document.body.innerHTML = '<div id="grid"></div>';
        OWA.setSetting('baseUrl', 'https://owa.test/');
        explorer = new OWA.resultSetExplorer('grid');
        explorer.resultSet = { query: query };
        jest.spyOn(explorer, 'getNewResultSet').mockImplementation((q) => { requested = q; });
    });

    afterEach(() => {
        jest.restoreAllMocks();
    });

    test('a new filter drops the page', () => {
        explorer.changeConstraints([{ name: 'pagePath', operator: '=~', value: 'blog' }]);
        expect(requested.dimensionFilters).toEqual([{ dimension: 'pagePath', operator: '=~', value: 'blog' }]);
        expect(requested).not.toHaveProperty('page');
        expect(requested.resultsPerPage).toBe(25);
    });

    test('a new dimension list drops the page', () => {
        explorer.setDimensionList(['pagePath', 'browserType']);
        expect(requested.dimensions).toEqual(['pagePath', 'browserType']);
        expect(requested).not.toHaveProperty('page');
    });

    test('a swapped dimension drops the page', () => {
        explorer.changeDimension('', 'browserType');
        expect(requested.dimensions).toEqual(['pagePath', 'browserType']);
        expect(requested).not.toHaveProperty('page');
    });

    test('a page change keeps the filter and sets the page', () => {
        explorer.changePage(4);
        expect(requested.page).toBe(4);
        expect(requested.dimensions).toEqual(['pagePath']);
    });
});
