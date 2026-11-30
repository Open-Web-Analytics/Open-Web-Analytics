/**
 * A report widget's query as the browser sends it: a POST to
 * base.reportQueryAjax with a JSON body, its filters as parts.
 */

/** Whether a request is a report widget's query. */
const isReportQuery = (r) => /[?&](owa_)?do=base\.reportQueryAjax(&|$)/.test(r.url());

/** A report query's JSON body. */
const queryOf = (r) => JSON.parse(r.postData() || '{}');

/** A report query's filters as a link writes them: `name<op>value`, comma separated. */
const filtersOf = (body) => [
    ...(body.dimensionFilters || []).map((p) => [p.dimension, p]),
    ...(body.metricFilters || []).map((p) => [p.metric, p]),
].map(([name, p]) => name + ({ empty: '==(not set)', notEmpty: '!=(not set)' }[p.operator]
    || (p.operator || '==') + (p.value === undefined ? '' : p.value))).join(',');

module.exports = { isReportQuery, queryOf, filtersOf };
