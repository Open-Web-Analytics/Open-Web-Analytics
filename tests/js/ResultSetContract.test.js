// The explorer imports jQuery as a namespace and calls it; see DataGrid.test.js.
jest.mock('jquery', () => {
    const jq = jest.requireActual('jquery');
    jq.__esModule = true;
    return jq;
});

import { OWA } from '../../modules/Base/src/reporting/owa.format.js';

const fs = require('fs');
const path = require('path');
const $ = require('jquery');

global.jQuery = global.$ = $;

require('../../modules/Base/src/reporting/owa.resultSetExplorer.js');

/**
 * OWA.resultSet takes the fields PaginatedResultSet::FIELDS declares, as
 * tests/fixtures/result_set_contract.json records them (ResultSetContractTest
 * pins the PHP side to the same file), and no others.
 */

const FIXTURE = JSON.parse(fs.readFileSync(path.join(__dirname, '../fixtures/result_set_contract.json'), 'utf8'));

test('its fields are the declared fields, in order', () => {
    expect(OWA.resultSet.FIELDS).toEqual(Object.keys(FIXTURE));
});

test('it copies those from an answer, and nothing else', () => {
    const answer = {};

    Object.keys(FIXTURE).forEach((name, i) => { answer[name] = i; });

    const rs = new OWA.resultSet(Object.assign({}, answer, { self: 'x', total_pages: 3, resultsTotal: 4 }));

    expect(Object.assign({}, rs)).toEqual(answer);
    expect(typeof rs.getMetricLabel).toBe('function');
});
