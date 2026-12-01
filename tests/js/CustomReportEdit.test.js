// The editor imports jQuery as the default; babel-jest's interop needs jQuery
// marked an ES module and its own default for that to be callable.
jest.mock('jquery', () => {
    const jq = jest.requireActual('jquery');
    jq.__esModule = true;
    jq.default = jq;
    return jq;
});

import {
    say, names, widthWord, heightWord, typeRules, newWidget,
    reportProblem, panelProblem, applyPanel, buildDefinition, start,
} from '../../modules/Base/src/reporting/owa.customReportEdit.js';
import { OWA } from '../../modules/Base/src/reporting/owa.format.js';
import '../../modules/Base/src/reporting/owa.filterpills.js';
import '../../modules/Base/src/reporting/owa.dialog.js';

/**
 * The custom report editor's rules and the definition it builds
 * (owa.customReportEdit.js), from data shaped as custom_report_edit.php hands
 * it over; and the canvas's Move left and Move right, on the editor started
 * on the markup it needs.
 */

const CONFIG = {
    maxWidgets: 20,
    maxMetrics: 8,
    maxDimensions: 3,
    columns: 12,
    fullWidthTypes: ['grid'],
    singleFieldTypes: ['grid-card', 'pie'],
    singleMetricTypes: ['grid-card', 'pie'],
    chartTypes: ['trend', 'trend-card', 'pie'],
    ungroupedTypes: ['metric-boxes'],
    defaultColspans: { 'grid-card': 4, pie: 4, 'trend-card': 4, 'metric-boxes': 12 },
    newColspans: { 'grid-card': 6, pie: 6, 'trend-card': 6 },
    fixedDimensions: { trend: 'date', 'trend-card': 'date' },
    fixedDimensionExtra: { trend: 1 },
    timeDimensions: ['date', 'month', 'hour'],
    moreLabel: 'View Full Report »',
    linkTargets: {
        browserType: [{ id: 'browser-detail', label: 'Browser', param: 'browserType' }],
    },
};

const rules = typeRules(CONFIG);

afterEach(() => {
    delete OWA.config.strings;
});

describe('the words', () => {

    test('a pattern is filled in order, or by position', () => {
        expect(say('%1$s of %2$s', 3, 12)).toBe('3 of 12');
        expect(say('%s has %d', 'w', 2)).toBe('w has 2');
        expect(say('100%%')).toBe('100%');
    });

    test('a width and a height have a word where the card has one', () => {
        expect(widthWord(6)).toBe('Half width');
        expect(widthWord(5)).toBe('');
        expect(heightWord(2)).toBe('tall');
        expect(heightWord(3)).toBe('');
    });

    test('the words are translated where the page carries a translation', () => {
        OWA.config.strings = { 'Half width': 'Halbe Breite', 'Add at least one widget before saving.': 'Erst ein Widget.' };

        expect(widthWord(6)).toBe('Halbe Breite');
        expect(reportProblem([], 'R', '')).toBe('Erst ein Widget.');
    });

    test('a list of names, trimmed; anything else has none', () => {
        expect(names(['a', ' b', ''])).toEqual(['a', 'b']);
        expect(names('visits,pageViews')).toEqual([]);
        expect(names(undefined)).toEqual([]);
    });
});

describe('what each type decides', () => {

    test('a full-width type draws across the grid whatever it stored', () => {
        expect(rules.colspanOf({ type: 'grid', colspan: 4 })).toBe(12);
        expect(rules.colspanOf({ type: 'grid-card', colspan: 8 })).toBe(8);
        expect(rules.colspanOf({ type: 'grid-card' })).toBe(4);
        expect(rules.colspanOf({ type: 'unknown' })).toBe(12);
    });

    test('a trend picks only its breakdown; totals pick nothing', () => {
        expect(rules.picksDimensions('trend')).toBe(true);
        expect(rules.picksDimensions('trend-card')).toBe(false);
        expect(rules.picksDimensions('metric-boxes')).toBe(false);
        expect(rules.picksDimensions('grid')).toBe(true);

        expect(rules.maxDimensions('trend')).toBe(1);
        expect(rules.maxDimensions('trend-card')).toBe(0);
        expect(rules.maxDimensions('grid-card')).toBe(1);
        expect(rules.maxDimensions('grid')).toBe(3);
    });

    test('a full-width table takes its own dimension cap, the others keep theirs', () => {
        const wide = typeRules({ ...CONFIG, fullWidthMaxDimensions: 8 });

        expect(wide.maxDimensions('grid')).toBe(8);
        expect(wide.maxDimensions('grid-card')).toBe(1);
        expect(wide.maxDimensions('trend')).toBe(1);
    });

    test('a card or a pie takes one metric', () => {
        expect(rules.maxMetrics('pie')).toBe(1);
        expect(rules.maxMetrics('grid')).toBe(8);
    });

    test('a new widget is numbered, as wide as its type is added, and a trend is over its date', () => {
        expect(newWidget(rules, 0, 'grid-card')).toEqual({
            type: 'grid-card', title: 'Widget 1', rowspan: 1, colspan: 6, query: {},
        });

        expect(newWidget(rules, 2, 'grid')).toEqual({ type: 'grid', title: 'Widget 3', rowspan: 1, query: {} });

        expect(newWidget(rules, 1, 'trend')).toEqual({
            type: 'trend', title: 'Widget 2', rowspan: 1, colspan: 12,
            query: { dimensions: ['date'], sort: [{ name: 'date' }] },
        });
    });
});

describe('what stops a save', () => {

    const ready = [{ type: 'grid', title: 'Pages', query: { metrics: ['pageViews'] } }];

    test('a widget, a name, then every widget\'s metrics', () => {
        expect(reportProblem([], 'R', '')).toBe('Add at least one widget before saving.');
        expect(reportProblem(ready, '   ', '')).toBe('Give the report a name before saving.');
        expect(reportProblem(ready.concat([{ type: 'pie', query: {} }]), 'R', ''))
            .toBe('Widget 2 has no metrics.');
        expect(reportProblem(ready, 'R', '')).toBe('');
    });

    test('a stored report metric set lets a widget inherit, as the server does', () => {
        expect(reportProblem([{ type: 'grid', query: {} }], 'R', ['visits'])).toBe('');
    });

    test('the panel asks for a metric, then the one dimension a card needs', () => {
        expect(panelProblem(rules, 'pie', [], [], '')).toBe('Choose a metric.');
        expect(panelProblem(rules, 'grid', [], [], '')).toBe('Choose at least one metric.');
        expect(panelProblem(rules, 'grid-card', ['visits'], [], '')).toBe('Choose a dimension.');
        expect(panelProblem(rules, 'grid', ['visits'], [], '')).toBe('');
        expect(panelProblem(rules, 'grid', [], [], 'visits')).toBe('');
    });
});

describe('the widget the panel writes', () => {

    const panel = (over) => Object.assign({
        index: 0, title: 'Top browsers', colspan: 6, rowspan: 2,
        metrics: ['visits', 'pageViews'], dimensions: ['browserType'],
        sort: 'visits', sortDesc: true, constraints: [], linkTo: '', moreTo: '', moreLabel: '',
    }, over);

    test('a card keeps its span, its fields in the author\'s order and its sort', () => {
        const widget = applyPanel(rules, CONFIG, { type: 'grid-card', chartMetric: 'old' }, panel());

        expect(widget).toEqual({
            type: 'grid-card', title: 'Top browsers', colspan: 6, rowspan: 2,
            query: { metrics: ['visits', 'pageViews'], dimensions: ['browserType'], sort: [{ name: 'visits', descending: true }] },
        });
    });

    test('a trend is over its date first, sorted by it, and charts its first metric', () => {
        const widget = applyPanel(rules, CONFIG, { type: 'trend' },
            panel({ colspan: 0, dimensions: ['browserType'], sort: 'visits' }));

        expect(widget.query).toEqual({ metrics: ['visits', 'pageViews'], dimensions: ['date', 'browserType'], sort: [{ name: 'date' }] });
        expect(widget.chartMetric).toBe('visits');
        expect(widget.colspan).toBe(12);
    });

    test('a row of totals has no dimensions and no sort', () => {
        const widget = applyPanel(rules, CONFIG, { type: 'metric-boxes' }, panel({ colspan: 0 }));

        expect(widget.query).toEqual({ metrics: ['visits', 'pageViews'] });
        expect(widget.colspan).toBe(12);
    });

    test('a row link is derived from the one dimension and the destination\'s parameter', () => {
        const widget = applyPanel(rules, CONFIG, { type: 'grid-card' }, panel({ linkTo: 'browser-detail' }));

        expect(widget.link).toEqual({
            linkColumn: 'browserType',
            template: { do: 'base.report', reportId: 'browser-detail', browserType: '%s' },
            valueColumns: 'browserType',
        });
    });

    test('a link, filters and a full-report link the panel no longer holds are dropped', () => {
        const widget = applyPanel(rules, CONFIG, {
            type: 'grid',
            link: { linkColumn: 'x' }, dimensionFilters: [{ dimension: 'a', value: 'b' }], constraints: [], more: { reportId: 'r' },
        }, panel({ linkTo: 'browser-detail' }));

        expect(widget.link).toBeUndefined();
        expect(widget.dimensionFilters).toBeUndefined();
        expect(widget.constraints).toBeUndefined();
        expect(widget.more).toBeUndefined();
        expect(widget.colspan).toBeUndefined();
    });

    test('the filters are written as REST takes them: dimension filters, and metric filters keyed metric', () => {
        OWA.setSetting('metric_names', ['visits', 'pageViews']);

        const parts = [{ dimension: 'sessionMedium', value: 'referral' }, { dimension: 'pageViews', operator: '>', value: '5' },
            { dimension: 'sessionStartTime', operator: 'notEmpty' }];
        const widget = applyPanel(rules, CONFIG, { type: 'grid' }, panel({ constraints: parts }));

        expect(widget.dimensionFilters).toEqual([parts[0], parts[2]]);
        expect(widget.metricFilters).toEqual([{ metric: 'pageViews', operator: '>', value: '5' }]);
        expect(OWA.filterPills.partsOf(widget).map((p) => p.dimension || p.metric)).toEqual(['sessionMedium', 'sessionStartTime', 'pageViews']);
    });

    test('a full-report link says the default unless the author wrote other words', () => {
        expect(applyPanel(rules, CONFIG, { type: 'grid-card' }, panel({ moreTo: 'browsers' })).more)
            .toEqual({ reportId: 'browsers', label: 'View Full Report »' });
        expect(applyPanel(rules, CONFIG, { type: 'grid-card' }, panel({ moreTo: 'browsers', moreLabel: 'All' })).more)
            .toEqual({ reportId: 'browsers', label: 'All' });
    });

    test('a nameless widget is named by its place, in the install\'s words', () => {
        expect(applyPanel(rules, CONFIG, { type: 'grid' }, panel({ title: '', index: 3 })).title).toBe('Widget 4');

        OWA.config.strings = { 'Widget %s': 'Baustein %s' };

        expect(applyPanel(rules, CONFIG, { type: 'grid' }, panel({ title: '', index: 3 })).title).toBe('Baustein 4');
    });
});

describe('the definition posted', () => {

    test('widgets in order, addressed w1, w2..., the stored metric set passed through', () => {
        const widgets = [{ type: 'grid', title: 'A' }, { type: 'pie', title: 'B' }];

        expect(buildDefinition('My report', widgets, ['visits'])).toEqual({
            title: 'My report',
            metrics: ['visits'],
            widgets: [
                { type: 'grid', title: 'A', id: 'w1', container: 'w1' },
                { type: 'pie', title: 'B', id: 'w2', container: 'w2' },
            ],
        });

        expect(widgets[0].id).toBeUndefined();
        expect(buildDefinition('R', [], '')).toEqual({ title: 'R', widgets: [] });
    });

    test('a shipped report\'s description and filter are kept, nothing else of it', () => {
        const opened = {
            title: 'Clicks', description: 'Every click.', metrics: ['eventCount'],
            settings: { dimensionFilters: [{ dimension: 'eventName', value: 'click' }] },
            params: { pagePath: {} },
        };

        expect(buildDefinition('My clicks', [], ['eventCount'], opened)).toEqual({
            title: 'My clicks', widgets: [], metrics: ['eventCount'], description: 'Every click.',
            settings: { dimensionFilters: [{ dimension: 'eventName', value: 'click' }] },
        });
    });
});

describe('a card moves left and right', () => {

    // The parts of custom_report_edit.php the canvas and its start-up touch.
    const MARKUP = `<form id="customReportForm">
        <input id="customReportName" value="Moves"><input type="hidden" id="customReportDefinition">
        <button id="customReportSubmit">Save</button><p id="customReportBlocker"></p>
        <span id="widgetBudget"></span>
        <div id="customReportCanvas"></div><p id="customReportMoved" aria-live="polite"></p>
        <div id="typeDialog"></div>
        <div id="widgetDialog"><select id="dlgMetrics" multiple></select><select id="dlgDimensions" multiple></select>
            <div id="dlgFilters"></div><button id="dlgAddFilter"></button>
            <div id="dlgFilterForm"><select id="dlgFilterDimension"></select><select id="dlgFilterOperator"></select>
            <input id="dlgFilterValue"><button id="dlgFilterAdd"></button><button id="dlgFilterCancel"></button></div></div>
        </form>`;

    const widget = (title) => ({ type: 'grid', title, query: { metrics: ['pageViews'] } });

    function open(...titles) {
        document.body.innerHTML = MARKUP;

        start({
            ...CONFIG,
            types: { grid: 'Table' },
            metrics: [{ name: 'pageViews', label: 'Page views' }],
            dimensions: [],
            definition: { widgets: titles.map(widget) },
        });
    }

    const cards = () => Array.from(document.querySelectorAll('[data-ui="builder:block"]'));
    const left  = (i) => cards()[i].querySelector('[data-ui="builder:move-left"]');
    const right = (i) => cards()[i].querySelector('[data-ui="builder:move-right"]');

    /** The order Save posts. */
    function posted() {
        document.getElementById('customReportForm').dispatchEvent(new Event('submit'));

        return JSON.parse(document.getElementById('customReportDefinition').value).widgets.map((w) => w.title);
    }

    afterEach(() => {
        document.body.innerHTML = '';
    });

    test('every card has both buttons, named for it; the ends are disabled, not left out', () => {
        open('First', 'Second', 'Third');

        expect(cards()).toHaveLength(3);
        expect(left(1).getAttribute('aria-label')).toBe('Move Second left');
        expect(right(1).getAttribute('aria-label')).toBe('Move Second right');
        expect(left(1).querySelector('i').className).toBe('fas fa-arrow-left');
        expect(right(1).querySelector('i').className).toBe('fas fa-arrow-right');

        expect([0, 1, 2].map((i) => left(i).disabled)).toEqual([true, false, false]);
        expect([0, 1, 2].map((i) => right(i).disabled)).toEqual([false, false, true]);
        expect(left(0).getAttribute('aria-disabled')).toBe('true');
        expect(right(2).getAttribute('aria-disabled')).toBe('true');
        expect(right(0).hasAttribute('aria-disabled')).toBe(false);
    });

    test('one widget can move neither way', () => {
        open('Only');

        expect(left(0).disabled).toBe(true);
        expect(right(0).disabled).toBe(true);
    });

    test('a click moves the widget one place, in the order Save posts, and says where it went', () => {
        open('First', 'Second', 'Third');

        right(0).click();

        expect(posted()).toEqual(['Second', 'First', 'Third']);
        expect(document.getElementById('customReportMoved').textContent).toBe('First, position 2 of 3.');

        left(2).click();

        expect(posted()).toEqual(['Second', 'Third', 'First']);
        expect(left(1).getAttribute('aria-label')).toBe('Move Third left');
    });

    test('focus stays on the same button of the moved card, then the other at the end', () => {
        open('First', 'Second', 'Third');

        right(0).focus();
        right(0).click();

        expect(document.activeElement).toBe(right(1));
        expect(document.activeElement.getAttribute('aria-label')).toBe('Move First right');

        // Moved to the end: its Move right is disabled, so focus is on its Move left.
        document.activeElement.click();

        expect(posted()).toEqual(['Second', 'Third', 'First']);
        expect(right(2).disabled).toBe(true);
        expect(document.activeElement).toBe(left(2));

        left(2).click();
        left(1).click();

        expect(posted()).toEqual(['First', 'Second', 'Third']);
        expect(document.activeElement).toBe(right(0));
    });
});
