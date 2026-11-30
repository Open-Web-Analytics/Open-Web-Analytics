// @ts-check
/**
 * Custom reports: build one, save it, open it, and find it on the roster.
 *
 * WHAT ONLY THIS SUITE CAN CHECK
 *
 * The access rules. A report needs `view_reports` and access to its
 * Property, so passing it needs a REAL user with a real grant on the site
 * being looked at. A unit test can give a user a role
 * but not a grant, so the interesting cases -- an analyst opening a report an
 * admin built, and an analyst being refused the builder -- can only be driven
 * here, where the fixture users are real.
 *
 * The other half is the builder itself: it assembles the report definition in
 * the browser and posts it as one field, so nothing server-side ever sees the
 * form's shape. If the assembly is wrong, every server test still passes.
 */
const { test, expect } = require('@playwright/test');
const { FIXTURE, login, loginAs, ui } = require('./fixtures');
const { fieldChooser, pickField, selectCondition } = require('./field-chooser.js');
const { isReportQuery, queryOf, filtersOf } = require('./report-query.js');

/** A name unique to this run, so reruns do not collide on the roster. */
const reportName = (label) => `E2E ${label} ${Date.now()}`;

/**
 * The builder, opened ON THE FIXTURE SITE.
 *
 * The site matters: makeLink carries the current request's params, so the site
 * the author is looking at travels into the form, into the save, and into the
 * URL the author lands on -- which is the URL they then share. Building on a
 * site the recipient cannot see produces a link that only works for its author.
 */
async function openBuilder(page) {
    await page.goto(`?owa_do=base.customReportEdit&owa_siteId=${FIXTURE.siteId}`,
        { waitUntil: 'networkidle' });
    await page.waitForSelector('#customReportForm', { timeout: 20_000 });
}

/**
 * The builder, with one grid block added and its modal OPEN.
 *
 * A new report starts empty, so a test about what the widget modal contains has
 * to put a widget there first.
 */
async function openBuilderOnGrid(page) {
    await openBuilder(page);
    await startWidget(page, 'grid');
}

/** The roster of the fixture Property, which the reports here are saved on and listed on alone. */
async function openRoster(page) {
    await page.goto(`?owa_do=base.customReports&owa_siteId=${FIXTURE.siteId}`, { waitUntil: 'networkidle' });
}

/**
 * Write a filter in the panel's filter form, opening the form if it is shut.
 *
 * The field is picked in the field chooser, opened from the form's field
 * button (field-chooser.js).
 *
 * @param dimension the dimension's machine name
 * @param operator  the condition's words, e.g. 'contains' or 'has a value'
 */
async function fillFilter(page, { dimension, operator, value }) {
    if (!(await page.locator('#dlgFilterForm').isVisible())) {
        await page.click('#dlgAddFilter');
    }

    if (dimension) {
        await pickField(page, page.locator('#dlgFilterDimension'), dimension);
    }

    if (operator) { await selectCondition(page.locator('#dlgFilterOperator'), operator); }
    if (value !== undefined) { await page.fill('#dlgFilterValue', value); }
}

/**
 * Build and save a report with one grid widget.
 * @returns {Promise<string>} the name it was saved under
 */
async function buildOne(page, label, shared = false) {
    const name = reportName(label);

    await openBuilder(page);
    await page.fill('#customReportName', name);

    if (shared) {
        await page.getByRole('switch', { name: 'Shared in everyone\'s list' }).check();
    }

    // A new report starts EMPTY, so the widget has to be added. There is
    // nothing to configure until one is.
    await addWidget(page, 'grid', { metrics: ['pageViews'], dimensions: ['pagePath'] });

    await page.click('#customReportSubmit');
    await page.waitForLoadState('networkidle');

    return name;
}

/**
 * Add a field to the widget's Metrics or Dimensions, by driving the control:
 * "+ Add" opens the field chooser, which is searched and the name clicked
 * (field-chooser.js). The hidden <select> that holds the choice is then read,
 * so a click on the wrong field cannot pass.
 */
async function chooseField(page, selectId, name) {
    await pickField(page, page.locator(`#${selectId}Add`), name);

    await expect(page.locator(`#${selectId} option[value="${name}"]`))
        .toHaveJSProperty('selected', true);
}

/** The widget panel's Apply and Cancel. */
function dialogSave(page) {
    return page.locator('#dlgApply');
}

function dialogCancel(page) {
    return page.locator('#dlgCancel');
}

/** The chips a Metrics or Dimensions field shows, one per field picked. */
function fieldChips(page, selectId) {
    return page.locator(`#${selectId}Chips`).getByRole('listitem');
}

/**
 * Add a widget of a given type, through the plus.
 *
 * The type is chosen BEFORE the widget modal opens -- the modal is built for a
 * type, so there has to be one first, which is why every caller names one.
 *
 * startWidget() is the same thing stopping one step earlier, with the modal
 * left OPEN: a test about what the modal CONTAINS needs a widget there and
 * needs it not filled in.
 */
async function startWidget(page, type) {
    await page.click('#addWidget');

    await expect(page.locator('#typeDialog')).toBeVisible();
    await page.locator(`.owa_typeChoice[data-type="${type}"]`).click();

    // Choosing lands straight in the widget panel, on the card just added.
    await expect(page.locator('#widgetDialog')).toBeVisible();
}

async function addWidget(page, type, opts = {}) {
    await startWidget(page, type);

    await fillWidget(page, opts);
}

/**
 * One widget of a given type, and nothing else.
 *
 * The assertion is what makes every caller's later `.first()` unambiguous.
 */
async function onlyWidget(page, type, opts = {}) {
    await addWidget(page, type, opts);

    await expect(page.locator('.owa_builderBlock')).toHaveCount(1);
}

/** Fill the widget panel that is already open, and close it with Apply. */
async function fillWidget(page, opts) {
    if (opts.title !== undefined) { await page.fill('#dlgTitle', opts.title); }
    // The labels, not the radios: the radios are hidden under the segmented control.
    if (opts.colspan)             { await page.click(`label[for="dlgWidth-${opts.colspan}"]`); }
    if (opts.rowspan)             { await page.click(`label[for="dlgHeight-${opts.rowspan}"]`); }

    for (const metric of opts.metrics || [])       { await chooseField(page, 'dlgMetrics', metric); }
    for (const dim of opts.dimensions || [])       { await chooseField(page, 'dlgDimensions', dim); }

    // AFTER the dimensions: the row-link destinations are per dimension, so
    // the select is rebuilt every time one changes.
    if (opts.link !== undefined)      { await page.selectOption('#dlgLinkReport', opts.link); }
    if (opts.more !== undefined)      { await page.selectOption('#dlgMoreReport', opts.more); }
    if (opts.moreLabel !== undefined) { await page.fill('#dlgMoreLabel', opts.moreLabel); }

    if (opts.sort !== undefined) {
        await page.selectOption('#dlgSortBy', opts.sort.replace(/-$/, ''));
        await page.selectOption('#dlgSortDir', opts.sort.endsWith('-') ? 'desc' : 'asc');
    }

    await dialogSave(page).click();
    await expect(page.locator('#widgetDialog')).toBeHidden();
}

test.describe('custom reports', () => {

    test.describe('as an author', () => {

        test.beforeEach(async ({ page }) => {
            await loginAs(page, FIXTURE.adminUserId, FIXTURE.adminPassword);
        });

        test('the builder offers the buildable widget types and nothing else', async ({ page }) => {
            await openBuilder(page);

            // Asked at the plus, before the widget modal: the modal is built
            // FOR a type, so there has to be one before it can open.
            await page.click('#addWidget');
            await expect(page.locator('#typeDialog')).toBeVisible();

            const types = await page.locator('.owa_typeChoice')
                .evaluateAll((els) => els.map((e) => e.getAttribute('data-type')));

            // Two table types, deliberately: a full-width explorable grid and a
            // quarter-width card. See CustomReports::FULL_WIDTH_TYPES.
            expect(types.slice().sort()).toEqual(
                ['grid', 'grid-card', 'metric-boxes', 'pie', 'trend', 'trend-card']);

            // `pie` is the stored key; it draws ranked bars and says so.
            await expect(page.locator('.owa_typeChoice[data-type="pie"] .owa_typeChoiceName'))
                .toHaveText('Share chart');
            await expect(page.locator('.owa_typeChoice[data-type="pie"] i.fa-chart-bar')).toHaveCount(1);

            // Each says what it is for -- "Table" beside "Table card" is a
            // distinction nobody can make from the names alone.
            for (const hint of await page.locator('.owa_typeChoiceHint').allInnerTexts()) {
                expect(hint.trim().length).toBeGreaterThan(10);
            }
        });

        /**
         * THE CHOOSER IS STYLED, which it had not been.
         *
         * jQuery UI lifts a dialog to <body> by default, and every rule for
         * what is inside these modals is written `.owa .owa_...`, the way the
         * rest of the reporting stylesheet is. So the moment the dialog was
         * built, none of them matched: the chooser rendered with browser
         * defaults -- a block list of bare buttons -- and so did the widget
         * form. Both dialogs are appended into .owa now.
         *
         * Asserted through COMPUTED STYLE rather than by looking for the class,
         * because the class was always there. What was missing was any rule
         * that matched it.
         */
        test('the type chooser is laid out as a gallery, not a bare list', async ({ page }) => {
            await openBuilder(page);

            await page.click('#addWidget');
            await expect(page.locator('#typeDialog')).toBeVisible();

            const state = await page.evaluate(() => {

                const list = document.querySelector('.owa_typeChoices');
                const tiles = [...document.querySelectorAll('.owa_typeChoice')];
                const tops = tiles.map((t) => Math.round(t.getBoundingClientRect().top));

                return {
                    // The reason the rules apply at all.
                    insideOwa: !!list.closest('.owa'),
                    display: getComputedStyle(list).display,
                    tiles: tiles.length,
                    rows: new Set(tops).size,
                    perRow: tops.filter((t) => t === tops[0]).length,
                    // The icon sits in its 40px square at the tile's top left.
                    artSquare: tiles.every((t) => {
                        const art = t.querySelector('.owa_typeChoiceArt');
                        if (!art) {
                            return false;
                        }
                        const a = art.getBoundingClientRect();
                        const b = t.getBoundingClientRect();
                        return Math.round(a.width) === 40 && Math.round(a.height) === 40
                            && a.left - b.left < 24 && a.top - b.top < 24;
                    }),
                };
            });

            expect(state.insideOwa,
                'the dialog is outside .owa, so none of its styling applies').toBe(true);

            expect(state.display, 'the choices are not laid out as a grid').toBe('grid');

            // Cascading left to right across more than one row.
            expect(state.tiles).toBe(6);
            expect(state.perRow, 'the tiles are not two to a row').toBe(2);
            expect(state.rows, 'the tiles are all on one row').toBeGreaterThan(1);

            expect(state.artSquare, 'an icon is not in its square at the top left').toBe(true);
        });

        /**
         * ...and changed from the panel through the same gallery, not a select
         * in the form: a select there made one form every form at once.
         *
         * What the new type cannot use is dropped -- a card keeps one metric
         * and one dimension and may be narrowed -- and the rest stays: the
         * name, the filters. Cancel puts the old type back.
         */
        test("a widget's type changes from its panel, keeping what the new type can use",
            async ({ page }) => {

            await openBuilder(page);
            await page.fill('#customReportName', reportName('ChangedType'));

            await addWidget(page, 'grid', {
                title: 'Pages',
                metrics: ['pageViews', 'sessions'],
                dimensions: ['pagePath', 'pageTitle'],
            });

            const card = page.locator('.owa_builderBlock').first();

            // Changed, then cancelled: still a table.
            await card.locator('.owa_builderEdit').click();
            await expect(page.locator('#dlgType')).toHaveCount(0);
            await page.click('#dlgChangeType');
            await expect(page.getByRole('dialog', { name: 'Change the widget type' })).toBeVisible();
            await expect(page.locator('.owa_typeChoice.is-current')).toHaveAttribute('data-type', 'grid');
            await page.locator('.owa_typeChoice[data-type="grid-card"]').click();
            await expect(page.locator('#dlgTypePill')).toHaveText('Table card');
            await dialogCancel(page).click();
            await expect(card.locator('.owa_builderBlockType')).toHaveText('Table');

            // Changed and applied: a card of the first metric by the first dimension.
            await card.locator('.owa_builderEdit').click();
            await page.click('#dlgChangeType');
            await page.locator('.owa_typeChoice[data-type="grid-card"]').click();

            await expect(page.locator('#dlgChangeType')).toBeFocused();
            await expect(page.locator('#dlgTitle')).toHaveValue('Pages');
            await expect(fieldChips(page, 'dlgMetrics')).toHaveCount(1);
            await expect(fieldChips(page, 'dlgDimensions')).toHaveCount(1);
            await expect(page.locator('#dlgColspanField')).toBeVisible();
            await expect(page.locator('#dlgWidth-6')).toBeChecked();

            await dialogSave(page).click();
            await expect(card.locator('.owa_builderBlockType')).toHaveText('Table card');

            const definition = await page.evaluate(() => {
                document.getElementById('customReportForm')
                    .dispatchEvent(new Event('submit'));
                return document.getElementById('customReportDefinition').value;
            });

            const widget = JSON.parse(definition).widgets[0];

            expect(widget.type).toBe('grid-card');
            expect(widget.colspan).toBe(6);
            expect(widget.query.metrics).toBe('pageViews');
            expect(widget.query.dimensions).toBe('pagePath');
        });

        /**
         * The choices come from the reporting registry, not from a list in the
         * template -- so a name the author picks is one the validator will
         * accept. An empty picker would make every save fail for a reason the
         * author could not see.
         */
        test('the pickers are populated from the registry', async ({ page }) => {
            await openBuilderOnGrid(page);

            expect(await page.locator('#dlgMetrics option').count()).toBeGreaterThan(10);
            expect(await page.locator('#dlgDimensions option').count()).toBeGreaterThan(10);

            // Named options, not just a count: the value is what reaches the
            // definition, so it has to be the registry NAME.
            await expect(page.locator('#dlgMetrics option[value="pageViews"]')).toHaveCount(1);
            await expect(page.locator('#dlgDimensions option[value="pagePath"]')).toHaveCount(1);
        });

        /**
         * The pickers are chips and "+ Add", which opens the field chooser on
         * the group names. The <select> that holds the choice is hidden.
         */
        test('the metric picker is chips and an Add button that opens the field chooser', async ({ page }) => {
            await openBuilderOnGrid(page);

            await expect(page.locator('#dlgMetrics')).toBeHidden();

            const add = page.getByRole('button', { name: '+ Add metric' });

            await expect(add).toBeVisible();
            await add.click();
            await expect(fieldChooser(page).getByRole('option').first()).toBeVisible();
        });

        /** Typing filters the list, and choosing turns the value into a pill. */
        test('choosing a metric turns it into a pill that can be removed', async ({ page }) => {
            await openBuilderOnGrid(page);

            await expect(fieldChips(page, 'dlgMetrics')).toHaveCount(0);

            await chooseField(page, 'dlgMetrics', 'pageViews');
            await expect(fieldChips(page, 'dlgMetrics')).toHaveCount(1);

            // Several pills in the one field, which is the point of it.
            await chooseField(page, 'dlgMetrics', 'sessions');
            await expect(fieldChips(page, 'dlgMetrics')).toHaveCount(2);

            // Each chip carries its own remove.
            await fieldChips(page, 'dlgMetrics').first().getByRole('button', { name: /^Remove / }).click();
            await expect(fieldChips(page, 'dlgMetrics')).toHaveCount(1);
        });

        /**
         * THE REPORT METRIC SET IS NOT ASKED FOR: every widget names its own.
         *
         * Asserted on the CONTROL rather than on the label, because the label
         * could be renamed and the picker left behind -- and the picker is the
         * half that would still be posting a set.
         */
        test('the builder does not ask for a report metric set', async ({ page }) => {
            await openBuilder(page);

            await expect(page.locator('#reportMetricSet')).toHaveCount(0);
            await expect(page.locator('#reportMetricSet_chosen')).toHaveCount(0);

            // The report's name is still the only thing asked for up here.
            await expect(page.locator('#customReportName')).toBeVisible();
        });

        /*
         * ------------------------------------------------------------------
         * A NEW REPORT STARTS EMPTY
         * ------------------------------------------------------------------
         *
         * The first thing on the screen is the choice that actually
         * starts a report, and Save is unavailable until it has been made.
         */
        test('a new report starts with no widgets and cannot be saved', async ({ page }) => {
            await openBuilder(page);

            await expect(ui(page, 'builder:block')).toHaveCount(0);

            // The plus is there, and it is the only thing to press.
            await expect(page.locator('#addWidget')).toBeVisible();

            // ...beside a sentence saying what is missing. The plus alone is a
            // control, not an instruction.
            await expect(page.locator('#customReportEmpty')).toBeVisible();
            await expect(page.locator('#customReportEmpty'))
                .toContainText('cannot be saved empty');

            await expect(page.locator('#customReportSubmit')).toBeDisabled();

            // The budget counts from nought.
            await expect(page.locator('#widgetBudget')).toContainText('0 of');
        });

        /**
         * ...and a named report with a configured widget is saveable.
         *
         * Both halves, because Save waits for every rule: the widget makes the
         * canvas non-empty, and the name is the other thing the server
         * requires.
         */
        test('adding a widget and a name enables the save button', async ({ page }) => {
            await openBuilder(page);

            await expect(page.locator('#customReportSubmit')).toBeDisabled();

            await page.fill('#customReportName', reportName('Enables'));
            await addWidget(page, 'grid', { metrics: ['pageViews'], dimensions: ['pagePath'] });

            await expect(page.locator('.owa_builderBlock')).toHaveCount(1);
            await expect(page.locator('#customReportEmpty')).toBeHidden();
            await expect(page.locator('#customReportSubmit')).toBeEnabled();
        });

        /**
         * The disabled Save is not the whole guard.
         *
         * Enter in a text field submits a form whether or not there is a submit
         * button to press, so an empty report could still be posted -- and the
         * refusal would come back as a message about a definition the author
         * never assembled.
         */
        test('pressing enter on an empty report does not post it', async ({ page }) => {
            await openBuilder(page);

            await page.fill('#customReportName', reportName('EnterKey'));
            await page.locator('#customReportName').press('Enter');

            // Still on the builder, with the sentence still saying why.
            await expect(page.locator('#customReportForm')).toBeVisible();
            await expect(page.locator('#customReportEmpty')).toBeVisible();
            await expect(ui(page, 'builder:block')).toHaveCount(0);
        });

        /**
         * WHICH FIELDS HAVE TO BE ANSWERED IS SAID ON THE FIELD.
         *
         * Every one of these was discoverable only by pressing Save and reading
         * the refusal. The report name is the worst of them: it carries an
         * "Untitled report" placeholder, which reads as a value already
         * supplied rather than as an example, so an empty one does not look
         * empty.
         *
         * The marks are asserted PER TYPE, because that is the half that can
         * rot. Metrics are required on every widget; a dimension is required
         * only where the type draws exactly one -- a card and a pie -- and
         * marking it everywhere would be telling an author to fill a field a
         * grid may legitimately leave alone.
         */
        test('the required fields say so', async ({ page }) => {
            await openBuilder(page);

            const nameField = page.locator('.owa_editorName');

            await expect(nameField.locator('.owa_builderRequired')).toBeVisible();
            await expect(nameField.locator('.owa_builderRequired')).toHaveText(/required/i);

            // A grid: metrics have to be named, dimensions need not be.
            await startWidget(page, 'grid');
            await expect(page.locator('#dlgMetricsRequired')).toBeVisible();
            await expect(page.locator('#dlgDimensionsRequired')).toBeHidden();
            await dialogCancel(page).click();

            // A card and a pie draw exactly one of each, and are refused
            // without either -- see CustomReports::SINGLE_FIELD_TYPES.
            for (const type of ['grid-card', 'pie']) {
                await startWidget(page, type);
                await expect(page.locator('#dlgMetricsRequired')).toBeVisible();
                await expect(page.locator('#dlgDimensionsRequired')).toBeVisible();
                await dialogCancel(page).click();
            }

            // A trend's breakdown is an addition to a chart that draws without
            // one, so it is optional -- but its metrics are not.
            await startWidget(page, 'trend');
            await expect(page.locator('#dlgMetricsRequired')).toBeVisible();
            await expect(page.locator('#dlgDimensionsRequired')).toBeHidden();
            await dialogCancel(page).click();

            // Info boxes have no dimension field at all, so there is nothing to
            // mark -- the mark must not be showing beside a hidden control.
            await startWidget(page, 'metric-boxes');
            await expect(page.locator('#dlgMetricsRequired')).toBeVisible();
            await expect(page.locator('#dlgDimensionsField')).toBeHidden();
            await expect(page.locator('#dlgDimensionsRequired')).toBeHidden();
        });

        /**
         * A FILTER STARTED AND NOT ADDED DOES NOT VANISH.
         *
         * A half-written filter dropped without a word gives a widget with no
         * filter on it and nothing to say so. Apply does not go while the
         * filter form is open; Add filter waits for a dimension and a value.
         */
        test('a filter started and not added stops Apply', async ({ page }) => {

            await openBuilder(page);
            await page.fill('#customReportName', reportName('Constraint'));

            await startWidget(page, 'grid');
            await chooseField(page, 'dlgMetrics', 'pageViews');

            // A dimension and a condition, and deliberately no value.
            await fillFilter(page, { dimension: 'sessionMedium', operator: 'is' });

            await expect(page.locator('#dlgFilterAdd')).toBeDisabled();
            await expect(dialogSave(page)).toBeDisabled();
            await expect(page.locator('#dlgError')).toContainText('Add the filter you started');

            // A comma would split the stored list, so it is not accepted.
            await fillFilter(page, { value: 'a,b' });
            await expect(page.locator('#dlgFilterAdd')).toBeDisabled();
            await expect(page.locator('#dlgError')).toContainText('comma');

            // Filling it in lets the filter be added, as a pill, and the
            // widget applied; the filter reaches the definition.
            await fillFilter(page, { value: 'organic' });
            await page.click('#dlgFilterAdd');

            await expect(page.locator('#dlgFilterForm')).toBeHidden();
            await expect(page.locator('#dlgFilters .owa_filterPill')).toHaveCount(1);
            await expect(page.locator('#dlgFilters .owa_filterPill')).toContainText(/is\s+organic/);

            await expect(dialogSave(page)).toBeEnabled();
            await dialogSave(page).click();
            await expect(page.locator('#widgetDialog')).toBeHidden();

            const definition = await page.evaluate(() => {
                document.getElementById('customReportForm')
                    .dispatchEvent(new Event('submit'));
                return document.getElementById('customReportDefinition').value;
            });

            expect(JSON.parse(definition).widgets[0].constraints)
                .toEqual([{ dimension: 'sessionMedium', value: 'organic' }]);
        });

        /**
         * "has a value" takes no value and stores the empty test.
         *
         * The value field hides, the filter is complete without one, and the
         * part written is `notEmpty` -- which the server reads as "has a
         * value", not as a comparison with the label.
         */
        test('a "has a value" filter needs no value and stores the empty test', async ({ page }) => {
            await openBuilder(page);
            await page.fill('#customReportName', reportName('IsSet'));

            await startWidget(page, 'grid');
            await chooseField(page, 'dlgMetrics', 'pageViews');

            await fillFilter(page, { dimension: 'sessionCampaign', operator: 'has a value' });

            await expect(page.locator('#dlgFilterValue')).toBeHidden();
            await page.click('#dlgFilterAdd');

            await expect(ui(page.getByRole('dialog', { name: 'Widget settings' }), 'filter:pills')).toContainText('has a value');
            await expect(dialogSave(page)).toBeEnabled();
            await dialogSave(page).click();
            await expect(page.locator('#widgetDialog')).toBeHidden();

            const definition = await page.evaluate(() => {
                document.getElementById('customReportForm')
                    .dispatchEvent(new Event('submit'));
                return document.getElementById('customReportDefinition').value;
            });

            expect(JSON.parse(definition).widgets[0].constraints)
                .toEqual([{ dimension: 'sessionCampaign', operator: 'notEmpty' }]);
        });

        /** A widget with no filters stores none. */
        test('a widget with no filters stores no constraints', async ({ page }) => {
            await openBuilder(page);
            await page.fill('#customReportName', reportName('BlankRow'));

            await addWidget(page, 'grid', { metrics: ['pageViews'], dimensions: ['pagePath'] });

            await expect(page.locator('#customReportSubmit')).toBeEnabled();

            const definition = await page.evaluate(() => {
                document.getElementById('customReportForm')
                    .dispatchEvent(new Event('submit'));
                return document.getElementById('customReportDefinition').value;
            });

            expect(JSON.parse(definition).widgets[0]).not.toHaveProperty('constraints');
        });

        /**
         * SAVE WAITS FOR EVERY RULE THE SERVER APPLIES, and says which one, so
         * the author learns it without a round trip.
         *
         * Each rule asserted with the ONE reason it should give: a disabled
         * button that does not say what is missing is the worst of both, and a
         * message that named the wrong rule would send an author to fix
         * something that was already right.
         */
        test('save says which rule it is waiting for, one at a time', async ({ page }) => {
            await openBuilder(page);

            // Nothing at all: the widget is the first thing to fix.
            await expect(page.locator('#customReportSubmit')).toBeDisabled();
            await expect(page.locator('#customReportBlocker'))
                .toContainText('Add at least one widget');

            // A configured widget -- the modal will not let an unconfigured one
            // onto the canvas -- so the only rule left is the name.
            await addWidget(page, 'grid', { metrics: ['pageViews'] });

            await expect(page.locator('#customReportSubmit')).toBeDisabled();
            await expect(page.locator('#customReportBlocker')).toContainText('name');

            await page.fill('#customReportName', reportName('Gate'));

            // ...and now it can go.
            await expect(page.locator('#customReportSubmit')).toBeEnabled();
            await expect(page.locator('#customReportBlocker')).toBeHidden();
            await expect(page.locator('.owa_builderBlockIncomplete')).toHaveCount(0);
        });

        /*
         * ------------------------------------------------------------------
         * THE PANEL IS WHERE A WIDGET IS FINISHED
         * ------------------------------------------------------------------
         *
         * Apply refuses an unfinished widget. The canvas marking and the Save
         * gate STAY too, because a definition can
         * arrive already broken from a report saved before these rules or from
         * a refusal round-trip. They are the backstop, not the first line.
         */
        test('apply will not close on a widget that is not finished', async ({ page }) => {
            await openBuilder(page);

            await startWidget(page, 'grid');

            // Not refused on click -- never clickable. The reason is in the
            // panel beside it.
            await expect(dialogSave(page)).toBeDisabled();
            await expect(page.locator('#dlgError')).toContainText('at least one metric');

            await chooseField(page, 'dlgMetrics', 'pageViews');

            await expect(dialogSave(page)).toBeEnabled();
            await expect(page.locator('#dlgError')).toBeHidden();

            await dialogSave(page).click();
            await expect(page.locator('#widgetDialog')).toBeHidden();
        });

        /**
         * ...and a type that draws exactly one dimension is not finished
         * without it either. SINGLE_FIELD_TYPES, the server's own list.
         */
        test('a pie is not finished until it has a dimension too', async ({ page }) => {
            await openBuilder(page);

            await startWidget(page, 'pie');
            await chooseField(page, 'dlgMetrics', 'pageViews');

            await expect(dialogSave(page)).toBeDisabled();
            await expect(page.locator('#dlgError')).toContainText('dimension');

            await chooseField(page, 'dlgDimensions', 'pagePath');

            await expect(dialogSave(page)).toBeEnabled();
            await dialogSave(page).click();
            await expect(page.locator('#widgetDialog')).toBeHidden();
        });

        /**
         * THE SORT IS ONE OF THE WIDGET'S OWN METRICS OR DIMENSIONS, AND A
         * DIRECTION.
         *
         * Not free text, so an author cannot type a name the registry does not
         * know. A new widget is sorted
         * by its first metric, largest first, as soon as it has one.
         */
        test('the sort is chosen from what the widget shows, with a direction', async ({ page }) => {
            await openBuilder(page);
            await page.fill('#customReportName', reportName('Sorted'));

            await startWidget(page, 'grid');

            await chooseField(page, 'dlgMetrics', 'pageViews');
            await chooseField(page, 'dlgDimensions', 'pagePath');

            await expect(page.locator('#dlgSortBy')).toHaveValue('pageViews');
            await expect(page.locator('#dlgSortDir')).toHaveValue('desc');
            await expect(page.locator('#dlgSortDir option[value="desc"]')).toHaveText('Highest first');

            const offered = await page.locator('#dlgSortBy option').evaluateAll(
                (opts) => opts.map((o) => o.value));

            expect(offered).toEqual(['', 'pageViews', 'pagePath']);

            // A dimension reads A to Z.
            await page.selectOption('#dlgSortBy', 'pagePath');
            await expect(page.locator('#dlgSortDir option[value="asc"]')).toHaveText('A to Z');
            await page.selectOption('#dlgSortDir', 'asc');

            await dialogSave(page).click();
            await expect(page.locator('#widgetDialog')).toBeHidden();

            const definition = await page.evaluate(() => {
                document.getElementById('customReportForm')
                    .dispatchEvent(new Event('submit'));
                return document.getElementById('customReportDefinition').value;
            });

            expect(JSON.parse(definition).widgets[0].query.sort).toBe('pagePath');
        });

        /** A trend is always by date, so it has no sort to choose. */
        test('a trend has no sort to choose', async ({ page }) => {
            await openBuilder(page);
            await startWidget(page, 'trend');

            await expect(page.locator('#dlgSortField')).toBeHidden();
        });

        /**
         * BACKING OUT OF A NEW WIDGET UNDOES THE ADD.
         *
         * The type chooser pushes the widget onto the canvas before the panel
         * opens, so without this Cancel leaves exactly the unconfigured card
         * Apply refuses to produce -- the rule would be reachable around, and
         * so would be decoration.
         *
         * Asserted through the X and Escape as well, because they are the same
         * decision made with different controls and they are the ones that get
         * missed.
         */
        test('cancelling a widget that was never configured removes it', async ({ page }) => {
            await openBuilder(page);

            await startWidget(page, 'grid');
            await dialogCancel(page).click();

            await expect(ui(page, 'builder:block')).toHaveCount(0);
            await expect(page.locator('#customReportEmpty')).toBeVisible();

            // The same, closed with the X rather than the button...
            await startWidget(page, 'grid');
            await page.click('#dlgClose');

            await expect(ui(page, 'builder:block')).toHaveCount(0);

            // ...and with Escape.
            await startWidget(page, 'grid');
            await page.locator('#dlgTitle').press('Escape');

            await expect(page.locator('#widgetDialog')).toBeHidden();
            await expect(ui(page, 'builder:block')).toHaveCount(0);
        });

        /**
         * ...but cancelling an EDIT keeps the widget.
         *
         * Cancel means "I did not mean to add this" only at the moment a widget
         * is being added. On one that already exists it means "leave it as it
         * was", and dropping it there would delete work on a keystroke.
         */
        test('cancelling an edit of a configured widget keeps it', async ({ page }) => {
            await openBuilder(page);

            await addWidget(page, 'grid', { metrics: ['pageViews'], dimensions: ['pagePath'] });
            await expect(page.locator('.owa_builderBlock')).toHaveCount(1);

            await page.locator('.owa_builderBlock').first().locator('.owa_builderEdit').click();
            await page.fill('#dlgTitle', 'Should not stick');
            await dialogCancel(page).click();

            await expect(page.locator('.owa_builderBlock')).toHaveCount(1);
            await expect(page.locator('.owa_builderBlockName').first()).toHaveText('Widget 1');
        });

        /**
         * A REFUSED REPORT IS STILL EDITABLE, block by block.
         *
         * The refusal page is rebuilt by CustomReportSave::refuse(), which
         * delegates to the builder rather than rendering a page of its own --
         * so everything the canvas does has to survive that hand-off: the
         * blocks come back from the SUBMITTED definition, the dialog is
         * initialised, and Edit opens the widget the message is about.
         *
         * Asserted REPEATEDLY, on both blocks and through both ways of closing,
         * because the failure this guards against is a canvas that draws and
         * then does nothing -- which looks identical to a working one in a
         * screenshot.
         */
        test('every block stays editable after a refusal, and the fix saves',
            async ({ page }) => {

            await openBuilder(page);
            await page.fill('#customReportName', reportName('Refused'));

            await addWidget(page, 'grid', {
                metrics: ['pageViews'], dimensions: ['pagePath'],
            });

            await addWidget(page, 'grid-card', {
                metrics: ['pageViews'], dimensions: ['pagePath'],
            });

            /*
             * A sort the registry cannot resolve, on the SECOND widget -- put
             * there by POSTING it, not by typing it.
             *
             * The panel offers only the widget's own fields as a sort, so this
             * cannot be built in the editor; a save-time refusal is
             * not reachable through the UI at all. It is still reachable from a
             * stale tab, a direct post, or a report stored before these rules,
             * which is exactly why the refusal page still has to work.
             */
            await Promise.all([
                page.waitForNavigation({ waitUntil: 'load' }),
                page.evaluate(() => {
                    const form = document.getElementById('customReportForm');
                    form.dispatchEvent(new Event('submit'));

                    const built = JSON.parse(
                        document.getElementById('customReportDefinition').value);

                    built.widgets[1].query.sort = 'notARealMetric-';

                    document.getElementById('customReportDefinition').value =
                        JSON.stringify(built);

                    HTMLFormElement.prototype.submit.call(form);
                }),
            ]);

            await expect(page.locator('.notice')).toContainText('notARealMetric');

            // Both blocks came back, from the definition that was posted.
            await expect(page.locator('.owa_builderBlock')).toHaveCount(2);

            for (const index of [1, 0, 1]) {
                await page.locator('.owa_builderBlock').nth(index)
                    .locator('.owa_builderEdit').click();

                await expect(page.locator('#widgetDialog')).toBeVisible();

                await dialogCancel(page).click();
                await expect(page.locator('#widgetDialog')).toBeHidden();
            }

            // ...and the widget the message named can actually be fixed here,
            // which is the whole point of coming back to the builder.
            await page.locator('.owa_builderBlock').nth(1).locator('.owa_builderEdit').click();
            await expect(page.locator('#widgetDialog')).toBeVisible();
            // The stored sort is kept as a choice until it is changed.
            await expect(page.locator('#dlgSortBy')).toHaveValue('notARealMetric');
            await page.selectOption('#dlgSortBy', 'pageViews');
            await page.selectOption('#dlgSortDir', 'desc');
            await dialogSave(page).click();

            await page.click('#customReportSubmit');
            await page.waitForLoadState('networkidle');

            // Saved: on the report, with no refusal on the page.
            await expect(page.locator('.owa_reportTitle')).toBeVisible();
            await expect(page.locator('.notice')).toHaveCount(0);
        });

        /**
         * A REFUSAL RAISED BY validate() RENDERS A PAGE: Save with the name left
         * empty (the field carries a placeholder, so an empty one does not look
         * empty).
         *
         * Driven PAST the client-side gate on purpose. The gate stops this in a
         * browser, but a stale tab, a second window, or anything posting the form
         * directly still reaches it, and a blank page is the one response that
         * tells nobody anything.
         */
        test('a save refused for a missing name renders the builder, not a blank page',
            async ({ page }) => {

            await openBuilder(page);

            // The widget is added but deliberately NOT finished -- the modal
            // would refuse to close on it, which is the point: this test is
            // about what the SERVER does with a post the builder would never
            // make, the way a stale tab or a direct post can.
            await startWidget(page, 'grid');

            await Promise.all([
                page.waitForNavigation({ waitUntil: 'load' }),
                page.evaluate(() => {
                    // Bypass the submit handler AND the disabled button, the
                    // way a direct post does.
                    document.getElementById('customReportDefinition').value = JSON.stringify({
                        title: '',
                        widgets: [{
                            type: 'grid', id: 'w1', container: 'w1',
                            query: { metrics: 'pageViews', dimensions: 'pagePath' },
                        }],
                    });
                    document.getElementById('customReportName').value = '';

                    HTMLFormElement.prototype.submit.call(
                        document.getElementById('customReportForm'));
                }),
            ]);

            // A PAGE, with the reporting chrome on it -- the blank one had none
            // of this. Asserted on rendered text rather than on the response
            // body, because the body was never the empty part.
            const body = page.locator('body');

            await expect(body).not.toHaveText('');
            await expect(body).toContainText('Custom Report');

            // A MESSAGE, and a specific one. "A broken error page with no msg"
            // is the whole symptom, so an empty notice is as much a failure
            // here as no page at all.
            await expect(page.locator('.notice')).toContainText('needs a name');
            await expect(page.locator('.notice')).not.toHaveText('');
            // Says the save did not happen, not only why.
            await expect(page.locator('.notice')).toContainText('Not saved.');

            // ...and the builder is back, so the author can fix it here.
            await expect(page.locator('#customReportForm')).toBeVisible();

            // THE WORK IS STILL THERE. The blocks come back from the submitted
            // definition, not from the stored row -- there is no stored row --
            // so a refusal that redrew an empty canvas would have thrown away
            // everything the author had built.
            await expect(page.locator('.owa_builderBlock')).toHaveCount(1);

            // ...and the screen is correctly gated on arrival, saying which
            // rule is unmet rather than offering a Save that will fail again.
            await expect(page.locator('#customReportSubmit')).toBeDisabled();
            await expect(page.locator('#customReportBlocker')).toContainText('name');
        });

        /**
         * The same refusal, driven with a BARE TREND.
         *
         * A trend is the one type whose query is non-empty before the author
         * has chosen anything -- newWidget() fills in the fixed date dimension
         * and its sort -- so it is the type most likely to look configured to
         * code that only checks whether `query` has anything in it. It reaches
         * the refusal with no metrics and no report name, which is the shape
         * that has to come back legible.
         */
        test('a bare trend refused for a missing name comes back with its block',
            async ({ page }) => {

            await openBuilder(page);

            // Left unfinished on purpose; the modal would refuse to close on
            // it. What is under test is the SERVER's answer to that shape.
            await startWidget(page, 'trend');

            await Promise.all([
                page.waitForNavigation({ waitUntil: 'load' }),
                page.evaluate(() => {
                    document.getElementById('customReportDefinition').value = JSON.stringify({
                        title: '',
                        widgets: [{
                            type: 'trend', title: 'Widget 1', rowspan: 1, colspan: 6,
                            query: { dimensions: 'date', sort: 'date' },
                            id: 'w1', container: 'w1',
                        }],
                    });
                    document.getElementById('customReportName').value = '';

                    HTMLFormElement.prototype.submit.call(
                        document.getElementById('customReportForm'));
                }),
            ]);

            await expect(page.locator('.notice')).toContainText('needs a name');
            await expect(page.locator('.owa_builderBlock')).toHaveCount(1);
            await expect(page.locator('.owa_builderBlockType')).toHaveText('Trend chart');

            // The trend names no metrics, so it is marked as unfinished too --
            // the canvas says which block, not just that something is wrong.
            await expect(page.locator('.owa_builderBlockIncomplete')).toHaveCount(1);
            await expect(page.locator('#customReportSubmit')).toBeDisabled();

            // ...and it can be opened and fixed from here.
            await page.locator('.owa_builderBlock').first().locator('.owa_builderEdit').click();
            await expect(page.locator('#widgetDialog')).toBeVisible();
        });

        /**
         * Filters are PILLS, not a string the author types.
         *
         * The STORED format is unchanged, which is the thing worth pinning: the
         * pills have to serialise to exactly what the definition already holds,
         * and parse that same string back when the widget is reopened.
         *
         * Round-tripped through a real save, so the assertion is about what
         * reached the database rather than what the form is holding.
         */
        test('a filter survives a save and reopens as a pill', async ({ page }) => {
            const name = reportName('constraint-rows');

            await openBuilder(page);
            await page.fill('#customReportName', name);

            await startWidget(page, 'grid');

            await chooseField(page, 'dlgMetrics', 'sessions');
            await chooseField(page, 'dlgDimensions', 'browserType');

            await fillFilter(page, { dimension: 'sessionMedium', operator: 'contains', value: 'organic' });
            await page.click('#dlgFilterAdd');

            await dialogSave(page).click();
            await expect(page.locator('#widgetDialog')).toBeHidden();

            await page.click('#customReportSubmit');
            await page.waitForLoadState('networkidle');

            // Saving lands on the report itself; its own edit control is the
            // way back into the builder.
            await expect(page.locator('.owa_reportTitle')).toContainText(name);
            await page.locator('.owa_reportTitle a[href*="customReportEdit"]').click();
            await page.waitForSelector('#customReportForm', { timeout: 20_000 });

            await page.locator('.owa_builderBlock').first().locator('.owa_builderEdit').click();
            await expect(page.locator('#widgetDialog')).toBeVisible();

            const pill = page.locator('#dlgFilters .owa_filterPill');

            await expect(pill).toHaveCount(1);
            await expect(pill).toContainText('contains');
            await expect(pill.locator('strong')).toHaveText('organic');

            // ...and the card says it is filtered.
            await expect(page.locator('.owa_builderBlockSummary').first())
                .toContainText('filtered:');

            // A pill's X removes it, and Apply stores no constraint.
            await pill.locator('.owa_filterPillRemove').click();
            await expect(pill).toHaveCount(0);
            await dialogSave(page).click();

            const definition = await page.evaluate(() => {
                document.getElementById('customReportForm')
                    .dispatchEvent(new Event('submit'));
                return document.getElementById('customReportDefinition').value;
            });

            expect(JSON.parse(definition).widgets[0]).not.toHaveProperty('constraints');
        });

        /**
         * TWO filters on a table widget, and more added on the report.
         *
         * Reported as "adding a second filter to a table grid widget doesn't
         * work". Every step is checked where it lands: two pills in the panel,
         * both clauses in the stored definition, and the report's grid asking
         * for both -- and then for a third and a fourth added from the grid's
         * own Filter button, each added to those already there.
         */
        test('a table widget takes a second filter, and its grid adds more', async ({ page }) => {
            const name = reportName('two-filters');
            const asked = [];

            page.on('request', (r) => {
                if (isReportQuery(r)) { asked.push(filtersOf(queryOf(r))); }
            });

            const askedFor = (...clauses) => expect.poll(
                () => asked.some((u) => clauses.every((c) => u.includes(c))),
                { timeout: 15_000, message: `a grid request with ${clauses.join(' and ')}` }).toBe(true);

            await openBuilder(page);
            await page.fill('#customReportName', name);
            await startWidget(page, 'grid');
            await chooseField(page, 'dlgMetrics', 'pageViews');
            await chooseField(page, 'dlgDimensions', 'pagePath');

            // Every seeded page view is Chrome, and every path has a slash.
            await fillFilter(page, { dimension: 'pagePath', operator: 'contains', value: '/' });
            await page.click('#dlgFilterAdd');
            await fillFilter(page, { dimension: 'browserType', operator: 'is', value: 'Chrome' });
            await page.click('#dlgFilterAdd');

            await expect(page.locator('#dlgFilters .owa_filterPill')).toHaveCount(2);

            await dialogSave(page).click();
            await expect(page.locator('#widgetDialog')).toBeHidden();

            const definition = await page.evaluate(() => {
                document.getElementById('customReportForm').dispatchEvent(new Event('submit'));
                return document.getElementById('customReportDefinition').value;
            });

            expect(JSON.parse(definition).widgets[0].constraints).toEqual([
                { dimension: 'pagePath', operator: '=@', value: '/' },
                { dimension: 'browserType', value: 'Chrome' },
            ]);

            await page.click('#customReportSubmit');
            await page.waitForLoadState('networkidle');
            await expect(page.locator('.owa_reportTitle')).toContainText(name);

            const grid = page.locator('.owa_grid').first();

            await askedFor('pagePath=@/', 'browserType==Chrome');
            await expect(grid.locator('tr.owa_gridRow').first()).toBeVisible({ timeout: 15_000 });

            // The grid shows every filter its query has as a chip, the widget's too.
            await expect(grid.locator('.owa_gridChip')).toHaveCount(2);

            // A third, from the grid's Filter: added to the widget's two.
            await grid.locator('.owa_gridFilterButton').click();

            let pop = grid.locator('.owa_gridPop');

            await pickField(page, pop.locator('.owa_gridFilterField'), 'pageViews');
            await pop.locator('.owa_gridFilterOps input[value=">"]').check();
            await pop.getByLabel('Value', { exact: true }).fill('0');
            await pop.locator('.owa_gridPrimary').click();

            await askedFor('pagePath=@/', 'browserType==Chrome', 'pageViews>0');
            await expect(grid.locator('.owa_gridChip')).toHaveCount(3, { timeout: 15_000 });

            // A fourth: the grid's second filter of its own.
            await grid.locator('.owa_gridFilterButton').click();
            pop = grid.locator('.owa_gridPop');

            await pickField(page, pop.locator('.owa_gridFilterField'), 'browserType');
            await pop.locator('.owa_gridFilterOps input[value="!="]').check();
            await pop.getByLabel('Value', { exact: true }).fill('Firefox');
            await pop.locator('.owa_gridPrimary').click();

            await askedFor('pagePath=@/', 'browserType==Chrome', 'pageViews>0', 'browserType!=Firefox');
            await expect(grid.locator('.owa_gridChip')).toHaveCount(4, { timeout: 15_000 });
            await expect(grid.locator('tr.owa_gridRow').first()).toBeVisible();
        });

        test('a report can be built, saved, and opens showing its own name', async ({ page }) => {
            const name = await buildOne(page, 'Built');

            // Saving lands on the report itself -- the author's next question
            // is always whether it looks right.
            await expect(page.locator('body')).toContainText(name);

            expect(page.url()).toContain('custom-');
        });

        /**
         * The roster's own header: New on the title's line, filled as the
         * screen's main action, and the count beside the filter.
         */
        test('the roster titles itself with a New button and counts its rows', async ({ page }) => {
            await buildOne(page, 'Header');
            await openRoster(page);

            await expect(page.locator('.owa_titleCount')).toHaveCount(0);

            const rows = await page.locator('table.owa_customReportRoster tbody tr').count();

            await expect(page.locator('.owa_rosterCount')).toHaveText(
                rows === 1 ? '1 report' : `${rows} reports`);

            const button = page.locator('.owa_titleActions a.is-primary', { hasText: 'New' });

            await expect(button).toHaveCount(1);
            await expect(button.locator('i.fa')).toHaveCount(1);
            await expect(button).toHaveCSS('background-color', 'rgb(24, 116, 205)');

            // On the title's LINE, not under it: same vertical centre.
            const titleBox  = await page.locator('.owa_reportTitle').boundingBox();
            const buttonBox = await button.boundingBox();

            expect(Math.abs((titleBox.y + titleBox.height / 2)
                - (buttonBox.y + buttonBox.height / 2))).toBeLessThan(25);
        });

        /**
         * The roster is a list of reports, not a report of a time range, so it
         * offers neither a period nor a "Data as of" line -- it reads no cube
         * data for either to describe.
         */
        test('the roster has no date picker and no as-of line', async ({ page }) => {
            await openRoster(page);

            await expect(page.locator('#owa_timePeriodControl')).toHaveCount(0);
            await expect(page.locator('#owa_reportAsOf')).toHaveCount(0);

            // ...but it IS inside the reporting UI, so the nav is there.
            await expect(page.locator('#owa_navShell')).toHaveCount(1);
        });

        /** Columns sort, and the active one says which way. */
        test('the roster sorts by a column when its heading is clicked', async ({ page }) => {
            await buildOne(page, 'SortA');
            await openRoster(page);

            await page.locator('th a', { hasText: 'Report' }).click();
            await page.waitForLoadState('networkidle');

            const sorted = page.locator('th.owa_sorted');

            await expect(sorted).toHaveCount(1);
            await expect(sorted).toContainText('Report');
            await expect(sorted.locator('.owa_sortIndicator')).toHaveCount(1);

            // Clicking the active column reverses it rather than doing nothing.
            const first = await sorted.locator('.owa_sortIndicator').getAttribute('class');

            await page.locator('th a', { hasText: 'Report' }).click();
            await page.waitForLoadState('networkidle');

            const second = await page.locator('th.owa_sorted .owa_sortIndicator').getAttribute('class');

            expect(second).not.toBe(first);
        });

        test('the saved report appears on the roster with its author', async ({ page }) => {
            const name = await buildOne(page, 'Rostered');

            await openRoster(page);

            const row = page.locator('table.owa_customReportRoster tr').filter({ hasText: name });

            await expect(row).toHaveCount(1);
            // The reader's own are "you"; anyone else's by their user id.
            await expect(row.locator('td').nth(3)).toHaveText('you');
            await expect(row.locator('td.owa_rosterType')).toHaveText('Report');
        });

        /** The roster link is the shareable URL, and it must actually open. */
        test('the roster links to the report', async ({ page }) => {
            const name = await buildOne(page, 'Linked');

            await openRoster(page);

            await page.locator('table.owa_customReportRoster a').filter({ hasText: name }).click();
            await page.waitForLoadState('networkidle');

            expect(page.url()).toContain('custom-');
            await expect(page.locator('body')).toContainText(name);
        });

        /**
         * A custom report gets the SAME chrome as every other report, because
         * it renders through the same dispatcher rather than supplying its own.
         */
        test('a custom report has the site filter and the date picker', async ({ page }) => {
            await buildOne(page, 'Chrome');

            await expect(page.locator('.owa_periodTrigger')).toHaveCount(1);
            // The site filter is the site control above the left nav, part of the
            // chrome every report gets for free.
            await expect(page.locator('#owa_siteControl')).toHaveCount(1);
        });

        /**
         * The cap is enforced in the browser too, so an author is stopped at
         * ten rather than told at save time that the eleventh was too many.
         */
        test('the plus adds blocks, and stops at ten', async ({ page }) => {
            await openBuilder(page);

            // From NOUGHT: a new report starts with no block.
            await expect(ui(page, 'builder:block')).toHaveCount(0);

            // The plus asks what KIND now, so each one is a choice as well as
            // a click -- and the chooser is modal, so the next plus is behind
            // its overlay until it closes.
            for (let i = 0; i < 10; i++) {
                await addWidget(page, 'grid', { metrics: ['pageViews'] });
            }

            await expect(page.locator('.owa_builderBlock')).toHaveCount(10);

            // The plus is GONE at the cap, not merely disabled: a control that
            // is present and does nothing reads as broken.
            await expect(page.locator('#addWidget')).toHaveCount(0);
        });

        /**
         * The builder's CSS is actually LOADED, and its blocks are painted.
         *
         * THE BUG THIS EXISTS FOR
         *
         * The builder's rules went into owa.report.css, and the builder is an
         * OPTIONS page -- View/Options.php loads owa.admin.css and nothing
         * else, so owa.report.css never reached it. Every structural test in
         * this file still passed: the markup was correct and none of it was
         * painted, which is what "I don't see the changes" turned out to mean.
         *
         * So this asks the browser for a COMPUTED style rather than for a
         * class. A class assertion cannot tell a loaded stylesheet from a
         * missing one, which is exactly the distinction that was wrong.
         */
        test('the builder is actually styled', async ({ page }) => {
            await openBuilder(page);

            // A block to look at: the canvas starts empty now.
            await addWidget(page, 'grid', { metrics: ['pageViews'] });

            const canvas = page.locator('#customReportCanvas');

            // The canvas is a CSS grid. Unstyled it would be a plain block.
            await expect(canvas).toHaveCSS('display', 'grid');

            const block = page.locator('.owa_builderBlock').first();

            // A styled block has the border and background the rules give it;
            // an unstyled div has neither.
            await expect(block).toHaveCSS('border-top-style', 'solid');

            const bg = await block.evaluate((el) => getComputedStyle(el).backgroundColor);

            expect(bg).not.toBe('rgba(0, 0, 0, 0)');
        });

        /**
         * A widget's settings are a panel at the right, with the layout still
         * in view beside it and the card being edited marked. No overlay: the
         * layout is what the panel is about.
         */
        test('the widget panel sits at the right, beside the layout', async ({ page }) => {
            await openBuilder(page);
            await addWidget(page, 'grid', { metrics: ['pageViews'] });

            await page.locator('.owa_builderBlock').first().locator('.owa_builderEdit').click();

            const panel = page.locator('#widgetDialog');

            await expect(panel).toBeVisible();
            await expect(panel).toHaveCSS('position', 'fixed');

            const box = await panel.boundingBox();
            const viewport = page.viewportSize();

            expect(Math.round(box.x + box.width)).toBe(viewport.width);
            expect(Math.round(box.width)).toBe(440);

            await expect(page.locator('.owa_builderBlock').first()).toHaveClass(/is-editing/);
            // A panel beside the layout, not a modal over it.
            await expect(page.locator('dialog[open]')).toHaveCount(0);

            // Focus goes to the name, and back to the pencil on Cancel.
            await expect(page.locator('#dlgTitle')).toBeFocused();
            await dialogCancel(page).click();
            await expect(page.locator('.owa_builderBlock').first().locator('.owa_builderEdit')).toBeFocused();
            await expect(page.locator('.owa_builderBlock').first()).not.toHaveClass(/is-editing/);
        });

        /**
         * The gallery dims the page behind it, so it reads as the only thing
         * to answer: a modal <dialog>, its backdrop dark enough that the page
         * does not look live underneath.
         */
        test('the gallery dims the page behind it', async ({ page }) => {
            await openBuilder(page);
            await page.click('#addWidget');

            const dialog = page.getByRole('dialog', { name: 'Add a widget' });

            await expect(dialog).toBeVisible();

            const backdrop = await dialog.evaluate((el) => ({
                modal: el.matches(':modal'),
                alpha: Number((getComputedStyle(el, '::backdrop').backgroundColor.match(/[\d.]+(?=\))/) || ['0'])[0]),
            }));

            expect(backdrop.modal).toBe(true);
            expect(backdrop.alpha).toBeGreaterThan(0.2);
        });

        /**
         * The gallery is a modal: Escape puts it away and focus goes back to
         * the plus, with nothing added; choosing a type closes it.
         */
        test('the gallery closes on Escape and returns focus to the plus', async ({ page }) => {
            await openBuilder(page);

            const plus = page.getByRole('button', { name: 'Add a widget', exact: true });
            const gallery = page.getByRole('dialog', { name: 'Add a widget' });

            await plus.click();
            await expect(gallery).toBeVisible();
            await expect(ui(page, 'dialog:widget-type').getByRole('button').first(), 'focus is in the gallery').toBeFocused();

            await page.keyboard.press('Escape');
            await expect(gallery).toBeHidden();
            await expect(plus).toBeFocused();
            await expect(ui(page, 'builder:block')).toHaveCount(0);

            await plus.click();
            await gallery.getByRole('button', { name: /^Trend chart/ }).click();
            await expect(gallery).toBeHidden();
            await expect(page.getByRole('dialog', { name: 'Widget settings' })).toBeVisible();
            await expect(ui(page, 'builder:block')).toHaveCount(1);
        });

        /** The metric picker offers nothing past its cap. */
        test('the pickers stop at six', async ({ page }) => {
            await openBuilderOnGrid(page);

            for (const m of ['sessions', 'totalUsers', 'pageViews', 'engagedSessions', 'engagementRate', 'eventCount']) {
                await chooseField(page, 'dlgMetrics', m);
            }

            await expect(fieldChips(page, 'dlgMetrics')).toHaveCount(6);

            // Nothing further is offered, rather than offered and then refused
            // on save.
            const left = await page.locator('#dlgMetrics option').evaluateAll(
                (opts) => opts.filter((o) => !o.selected).length);

            expect(left).toBe(0);
        });

        /**
         * A block carries a default name, so a report under construction is
         * never a row of unlabelled boxes.
         */
        test('an added block has a default name and its type', async ({ page }) => {
            await openBuilder(page);

            await addWidget(page, 'grid', { metrics: ['pageViews'] });

            const block = page.locator('.owa_builderBlock').first();

            await expect(block.locator('.owa_builderBlockName')).toHaveText('Widget 1');
            await expect(block.locator('.owa_builderBlockType')).toHaveText('Table');
        });

        /**
         * The panel's width and height reach the card, which is the point of
         * showing them there: the canvas is the layout, so a span the author
         * sets has to be visible on it before they save.
         */
        test('the width and height set in the panel are shown on the card', async ({ page }) => {
            await openBuilder(page);

            await onlyWidget(page, 'trend', {
                title: 'Revenue by day',
                colspan: 4,
                rowspan: 2,
                metrics: ['pageViews'],
            });

            const block = page.locator('.owa_builderBlock').first();

            await expect(block.locator('.owa_builderBlockName')).toHaveText('Revenue by day');
            await expect(block.locator('.owa_builderBlockType')).toHaveText('Trend chart');
            await expect(block.locator('.owa_builderBlockSpan')).toHaveText('One third · tall');

            // ...and the block is physically narrower than a full-width one,
            // which is the claim the canvas is making.
            await expect(block).toHaveClass(/owa_builderSpan-4/);
        });

        /**
         * The cards are the report's order, and moving one moves the widget:
         * by dragging it onto another card, or with its handle and the arrow
         * keys. The saved definition follows.
         */
        test('a card moves by dragging and by the arrow keys', async ({ page }) => {
            await openBuilder(page);
            await page.fill('#customReportName', reportName('Moved'));

            for (const title of ['First', 'Second', 'Third']) {
                await addWidget(page, 'grid', { title, metrics: ['pageViews'] });
            }

            const names = () => page.locator('.owa_builderBlockName').allInnerTexts();

            await expect(page.locator('#widgetBudget')).toContainText('drag or use the arrows to reorder');

            // Third dragged onto First takes its place. Both in view first: the
            // page scrolls inside its content column, and a scroll Playwright
            // makes in the middle of a drag leaves the pointer over the card
            // beside the one it aimed at.
            await page.locator('.owa_builderBlock').nth(0).scrollIntoViewIfNeeded();
            await expect(page.locator('.owa_builderBlock').nth(2)).toBeInViewport();
            await page.locator('.owa_builderBlock').nth(2)
                .dragTo(page.locator('.owa_builderBlock').nth(0));

            expect(await names()).toEqual(['Third', 'First', 'Second']);

            // The handle and the arrow keys; focus stays on the moved card.
            const handle = page.locator('.owa_builderBlock').nth(0).locator('.owa_builderMove');

            await expect(handle).toHaveAttribute('aria-label', 'Move Third');
            await handle.focus();
            await page.keyboard.press('ArrowRight');
            await page.keyboard.press('ArrowDown');

            expect(await names()).toEqual(['First', 'Second', 'Third']);
            await expect(page.locator('.owa_builderBlock').nth(2).locator('.owa_builderMove')).toBeFocused();
            await expect(page.locator('#customReportMoved')).toHaveText('Third, position 3 of 3.');

            // Past the end is no move.
            await page.keyboard.press('ArrowRight');
            expect(await names()).toEqual(['First', 'Second', 'Third']);

            const definition = await page.evaluate(() => {
                document.getElementById('customReportForm')
                    .dispatchEvent(new Event('submit'));
                return document.getElementById('customReportDefinition').value;
            });

            expect(JSON.parse(definition).widgets.map((w) => w.title)).toEqual(['First', 'Second', 'Third']);
        });

        /**
         * Each card's Move left and Move right move it one place in the order;
         * at the ends they are disabled. The order is saved and comes back.
         */
        test('a card moves with its Move left and Move right, and the order is saved', async ({ page }) => {
            const name = reportName('Stepped');

            await openBuilder(page);
            await page.fill('#customReportName', name);

            for (const title of ['First', 'Second', 'Third']) {
                await addWidget(page, 'grid', { title, metrics: ['pageViews'] });
            }

            await expect(page.locator('#widgetBudget')).toContainText('drag or use the arrows to reorder');

            // The cards in order, by the name their Move left carries.
            const order = () => ui(page, 'builder:move-left')
                .evaluateAll((buttons) => buttons.map((b) => b.getAttribute('aria-label')));

            expect(await order()).toEqual(['Move First left', 'Move Second left', 'Move Third left']);

            await expect(page.getByRole('button', { name: 'Move First left' })).toBeDisabled();
            await expect(page.getByRole('button', { name: 'Move Third right' })).toBeDisabled();
            await expect(page.getByRole('button', { name: 'Move Second left' })).toBeEnabled();

            await page.getByRole('button', { name: 'Move First right' }).click();

            expect(await order()).toEqual(['Move Second left', 'Move First left', 'Move Third left']);
            await expect(page.getByRole('button', { name: 'Move First right' })).toBeFocused();
            await expect(page.locator('#customReportMoved')).toHaveText('First, position 2 of 3.');
            await expect(page.getByRole('button', { name: 'Move Second left' })).toBeDisabled();

            await page.click('#customReportSubmit');
            await page.waitForLoadState('networkidle');

            await page.getByRole('link', { name: 'Edit report', exact: true }).click();
            await page.waitForSelector('#customReportCanvas');

            expect(await order()).toEqual(['Move Second left', 'Move First left', 'Move Third left']);
        });

        /**
         * A card says what its widget shows in words: the metrics by the
         * dimensions, by their labels, then its filters and where its rows go.
         */
        test('a card summarises its widget in words', async ({ page }) => {
            await openBuilder(page);

            await startWidget(page, 'grid-card');
            await page.fill('#dlgTitle', 'Top pages');
            await chooseField(page, 'dlgMetrics', 'pageViews');
            await chooseField(page, 'dlgDimensions', 'pagePath');
            await fillFilter(page, { dimension: 'pagePath', operator: 'contains', value: '/blog/' });
            await page.click('#dlgFilterAdd');
            await dialogSave(page).click();

            const card = page.locator('.owa_builderBlock').first();

            await expect(card.locator('.owa_builderBlockType')).toHaveText('Table card');
            await expect(card.locator('.owa_builderBlockSummary'))
                .toHaveText(/^Page Views by .+ · filtered: .+ contains \/blog\/$/);
            await expect(card.locator('.owa_builderBlockSpan')).toHaveText('Half width · short');
            await expect(card.locator('.owa_builderEdit')).toHaveAttribute('aria-label', 'Edit Top pages');
            await expect(card.locator('.owa_builderRemove')).toHaveAttribute('aria-label', 'Remove Top pages');
        });

        /**
         * The editor is its own screen: no report title above it, the name is
         * the header, and Cancel and Save sit beside it. Cancel goes back to
         * the list for a new report and to the report for an existing one.
         */
        test('the editor header holds the name, Shared, Cancel and Save', async ({ page }) => {
            await openBuilder(page);

            await expect(page.locator('.owa_reportHead')).toHaveCount(0);

            const head = page.locator('.owa_editorHead');

            await expect(head.locator('#customReportName')).toBeVisible();
            await expect(head.locator('#isShared')).toHaveAttribute('role', 'switch');
            await expect(head.locator('label[for="isShared"]')).toContainText("Shared in everyone's list");
            await expect(head.locator('#customReportSubmit')).toHaveValue('Save report');
            expect(await head.locator('#customReportCancel').getAttribute('href')).toContain('customReports');

            const name = await buildOne(page, 'HeaderCancel');

            await page.locator('.owa_reportTitle a[href*="customReportEdit"]').click();
            await page.waitForSelector('#customReportForm');

            await expect(page.locator('#customReportName')).toHaveValue(name);

            const href = await page.locator('#customReportCancel').getAttribute('href');

            expect(href).toContain('base.report');
            expect(href).toContain('custom-');
        });

        /*
         * ------------------------------------------------------------------
         * A table's width and its controls are one decision
         * ------------------------------------------------------------------
         *
         * A grid draws a control bar -- a dimension picker and a filter -- and
         * every control on it adds width. Narrowed to a quarter of the row that
         * bar stopped fitting, and .owa_reportGridItem carries overflow-x, so
         * the widget grew a horizontal scrollbar instead.
         *
         * So the type decides both: a grid is full width and explorable, a
         * grid-card is a quarter wide with one metric against one dimension and
         * no controls at all.
         */
        test('a grid has no column span to set, and says why', async ({ page }) => {
            await openBuilderOnGrid(page);

            await expect(page.locator('#dlgColspanField')).toBeHidden();
            await expect(page.locator('#dlgWidthNote')).toContainText('always full width');

            // The height is still the author's -- only the width is decided.
            await expect(page.locator('#dlgHeight')).toBeVisible();

            await dialogCancel(page).click();

            // ...and a card has a width to choose.
            await startWidget(page, 'grid-card');

            await expect(page.locator('#dlgColspanField')).toBeVisible();
            await expect(page.locator('#dlgWidthNote')).toBeHidden();

            // Third, Half, Two thirds, Full; a new card is added at Half.
            await expect(page.locator('#dlgWidth label')).toHaveText(['Third', 'Half', 'Two thirds', 'Full']);
            await expect(page.locator('#dlgWidth-6')).toBeChecked();
            await expect(page.locator('#dlgHeight label')).toHaveText(['Short', 'Tall']);
        });

        /**
         * A row of totals has nothing to group by either, but for a different
         * reason -- and the sentence says which.
         */
        test('metric boxes ask for no dimension, because they are totals', async ({ page }) => {
            await openBuilder(page);

            await startWidget(page, 'metric-boxes');

            await expect(page.locator('#dlgDimensionsField')).toBeHidden();
            await expect(page.locator('#dlgDimensionNote')).toContainText('totals for the period');
        });

        /**
         * A trend card names its own metrics and has nothing to group by.
         *
         * Both follow from the width: half a row has no room for a legend of
         * six lines, so it cannot be broken out. The help says the metrics are
         * required, and offers no report metric set to leave them empty for.
         */
        test('a trend card names its own metrics and is not broken out', async ({ page }) => {
            await openBuilder(page);

            await startWidget(page, 'trend-card');

            // Several metrics, so the field is plural -- unlike a card or a pie.
            await expect(page.locator('#dlgMetricsLabel')).toHaveText('Metrics');

            // Nothing offers an inheritance from a report metric set.
            await expect(page.locator('#dlgMetricsHelp')).not.toContainText('Leave empty');
            await expect(page.locator('#dlgMetricsHelp')).not.toContainText('report metric set');
            await expect(page.locator('#dlgMetricsHelp')).toContainText('Required');

            // The boxes are above the chart, and the form says which.
            await expect(page.locator('#dlgMetricsHelp')).toContainText('above');

            // Nothing to group by: its axis is fixed and it adds none.
            await expect(page.locator('#dlgDimensionsField')).toBeHidden();
        });

        /**
         * ...and it saves and renders, with its boxes above its chart.
         *
         * The end-to-end shape of the type: chosen in the builder, stored,
         * and drawn by the renderer the other side of a round trip.
         */
        test('a trend card renders with its boxes above its chart', async ({ page }) => {
            await openBuilder(page);
            await page.fill('#customReportName', reportName('Carded'));

            // A new report starts with a grid block; this report is one card.
            await onlyWidget(page, 'trend-card', { title: 'Visits', metrics: ['sessions'] });

            await page.click('#customReportSubmit');
            await page.waitForLoadState('networkidle');

            expect(page.url()).toContain('custom-');

            const boxes = page.locator('[id$="-metrics"].owa_trendCardMetrics');
            await expect(boxes).toHaveCount(1);

            // ABOVE: both are blocks in one column, so the order in the
            // document is the whole of what "above" means.
            const boxBox   = await boxes.boundingBox();
            const chartBox = await page.locator('.owa_reportGridItem .owa_areaChart').first().boundingBox();

            expect(boxBox).not.toBeNull();
            expect(chartBox).not.toBeNull();
            expect(boxBox.y).toBeLessThan(chartBox.y);

            /*
             * No box round the figure: the only edge is the 2px rule under it,
             * which is in the chart's blue on the charted metric -- the first
             * one -- and clear on the others, so the row does not step when
             * the reader picks another.
             */
            const edges = await boxes.locator('.owa_metricInfobox').evaluateAll((els) => els.map((el) => {
                const cs = getComputedStyle(el);
                return { left: cs.borderLeftWidth, right: cs.borderRightWidth, top: cs.borderTopWidth,
                         bottom: cs.borderBottomWidth, colour: cs.borderBottomColor };
            }));

            for (const e of edges) {
                expect([e.left, e.right, e.top, e.bottom]).toEqual(['0px', '0px', '0px', '2px']);
            }

            expect(edges[0].colour).toBe('rgb(24, 116, 205)');

            if (edges.length > 1) {
                expect(edges[1].colour).toBe('rgba(0, 0, 0, 0)');
            }

            // Half a row by default, without the author choosing a width.
            await expect(page.locator('.owa_reportGridItem.owa_span-6')).toHaveCount(1);
        });

        /**
         * The order an author picks fields in is the order they mean.
         *
         * ORDER IS MEANING in a definition: the first metric is what a trend
         * charts, and the first dimension is what a grid is grouped by. The
         * builder was throwing it away -- narrowMetrics() rebuilds the option
         * list on every change, `$select.val()` answers in OPTION order, and
         * the options were in registry order. So picking visits, then unique
         * visitors, then page views stored `pageViews,totalUsers,visits`:
         * the author's first choice became the last box, and the chart drew the
         * one they picked last.
         *
         * Asserted at three points, because the bug was silent at the first
         * two: the pills the author is looking at, the order the boxes render
         * in, and which one the chart draws.
         *
         * ...and four metrics fit ONE row on a card, which is the other half of
         * why this test builds four. A card is half a row and the metric count
         * is the author's, so the boxes share the width rather than each taking
         * a fixed 150px slice -- at which four became two rows of two.
         */
        test('a card keeps the order its metrics were chosen in, four to a row', async ({ page }) => {
            await openBuilder(page);
            await page.fill('#customReportName', reportName('Ordered'));

            // Deliberately NOT alphabetical: registry order is
            // pageViews < uniqueVisitors < visits, so an alphabetised list is
            // the exact reverse of this and the assertions can tell them apart.
            const CHOSEN = ['sessions', 'totalUsers', 'pageViews', 'bounceRate'];

            await onlyWidget(page, 'trend-card', { title: 'Ordered', metrics: CHOSEN });

            await page.click('#customReportSubmit');
            await page.waitForLoadState('networkidle');

            expect(page.url()).toContain('custom-');

            const boxes = page.locator('.owa_trendCardMetrics .owa_metricInfobox');
            await expect(boxes).toHaveCount(4);

            // The boxes read in the order they were chosen.
            expect(await boxes.evaluateAll(els => els.map(e => e.getAttribute('data-metric'))))
                .toEqual(CHOSEN);

            // ...and the chart draws the FIRST of them, not the last.
            const charted = await boxes.evaluateAll(els => els
                .filter(e => e.classList.contains('owa_metricInfoboxCharted'))
                .map(e => e.getAttribute('data-metric')));

            expect(charted).toEqual(['sessions']);

            // One row: every box shares a top edge.
            const tops = await boxes.evaluateAll(els =>
                els.map(e => Math.round(e.getBoundingClientRect().top)));

            expect(new Set(tops).size,
                `four boxes wrapped onto ${new Set(tops).size} rows`).toBe(1);
        });

        /**
         * SAVING MUST NOT STRAND THE AUTHOR.
         *
         * The left-hand navigation is how you leave a report, and it vanished
         * after every save: makeNavigationMenu() returns false without the
         * report's scope, and the save redirect carried none, because the
         * builder had been opened without one and its hidden field was empty.
         *
         * The report drew its title and all its chrome, so nothing looked
         * broken. There was simply no way off the page except the back button.
         *
         * ReportController::pre() resolves a default Property now, which fixes the
         * whole chain in one place -- the builder is a ReportController too, so
         * its hidden field is filled, the save carries it, and the report it
         * redirects to has one.
         */
        test('the navigation survives saving a report', async ({ page }) => {
            // Opened with NO scope, which is how the nav's own link reaches it
            // and the state the bug needed.
            await page.goto('?owa_do=base.customReportEdit', { waitUntil: 'networkidle' });

            const navLinks = page.locator('#owa_navShell .owa_railItem');

            // The builder itself is a reporting screen and needs its nav too.
            expect(await navLinks.count(),
                'the builder opened without a navigation').toBeGreaterThan(5);

            // The Property it resolved travels with the form, which is what
            // carries it through the save.
            await expect(page.locator('input[name="propertyId"]')).not.toHaveValue('');

            await page.fill('#customReportName', reportName('Navigated'));
            await onlyWidget(page, 'trend-card', { title: 'N', metrics: ['sessions'] });

            await page.click('#customReportSubmit');
            await page.waitForLoadState('networkidle');

            // Landed on the report...
            expect(page.url()).toContain('custom-');
            await expect(page.locator('.owa_reportTitle')).toBeVisible();

            // ...and can still get anywhere from it.
            expect(await navLinks.count(),
                'the navigation vanished after saving').toBeGreaterThan(5);
        });

        /**
         * AN ADMIN MAY EDIT SOMEBODY ELSE'S REPORT, AND IS OFFERED IT.
         *
         * A test that builds a report and then opens it is always looking at its
         * OWN -- where mayEdit() succeeds through the ownership branch and the
         * capability branch is never exercised at all.
         *
         * Report::doAction() is overridden and deliberately runs no capability
         * check of its own, delegating so the target's check governs -- which
         * means authentication happens INSIDE $target->doAction(). An edit
         * control decided before that call would see the default role
         * 'everyone', so isCapable('edit_users') would always be false.
         *
         * So the fixture seeds a report owned by a user nobody signs in as.
         */
        test("an admin is offered the edit control on another author's report", async ({ page }) => {
            await openRoster(page);

            const link = page.locator(
                `table.owa_customReportRoster a:text-is("${FIXTURE.othersReportName}")`);

            await expect(link,
                'the third-party fixture report is missing -- re-run the seeder').toHaveCount(1);

            await link.click();
            await page.waitForLoadState('networkidle');

            // Confirm the premise: this really is somebody else's report.
            await expect(page.locator('.owa_reportTitle')).toContainText(FIXTURE.othersReportName);

            const edit = page.locator('.owa_reportTitle a[href*="customReportEdit"]');

            await expect(edit,
                'an admin was not offered the edit control on a report they did not create')
                .toHaveCount(1);

            // ...and it actually opens the builder, rather than a refusal.
            await edit.click();
            await page.waitForSelector('#customReportForm', { timeout: 20_000 });
        });

        /**
         * A card draws ONE metric, a table several -- and the field says which
         * by being singular or plural.
         *
         * Both are required now: neither can be left empty, because there is no
         * report metric set for either to fall back to. What separates them is
         * the count, which is what these labels are for.
         */
        test('a card asks for one metric, a table for several', async ({ page }) => {
            await openBuilderOnGrid(page);

            await expect(page.locator('#dlgMetricsLabel')).toHaveText('Metrics');
            await expect(page.locator('#dlgMetricsHelp')).toContainText('Up to');
            await expect(page.locator('#dlgMetricsHelp')).toContainText('Required');
            await dialogCancel(page).click();

            await startWidget(page, 'grid-card');

            await expect(page.locator('#dlgMetricsLabel')).toHaveText('Metric');
            await expect(page.locator('#dlgDimensionsLabel')).toHaveText('Dimension');
            await expect(page.locator('#dlgMetricsHelp')).toContainText('The one metric');
            await expect(page.locator('#dlgMetricsHelp')).toContainText('Required');
        });

        test('a card takes one metric and one dimension and then offers no more',
            async ({ page }) => {

            await openBuilder(page);

            await startWidget(page, 'grid-card');

            await chooseField(page, 'dlgMetrics', 'pageViews');
            await chooseField(page, 'dlgDimensions', 'pagePath');

            await expect(fieldChips(page, 'dlgMetrics')).toHaveCount(1);
            await expect(fieldChips(page, 'dlgDimensions')).toHaveCount(1);

            /*
             * At the cap the pickers offer NOTHING further, rather than
             * offering a second and refusing it on save. Asserted on the
             * options the select holds, because that is what the field chooser
             * offers -- an option left in place but unusable would still turn
             * up in it.
             */
            const spare = async (id) => page.locator(`#${id} option`).evaluateAll(
                (opts) => opts.filter((o) => !o.selected).length);

            expect(await spare('dlgMetrics')).toBe(0);
            expect(await spare('dlgDimensions')).toBe(0);
        });

        /*
         * ------------------------------------------------------------------
         * Where a widget can lead
         * ------------------------------------------------------------------
         */

        /**
         * The row-link destinations are per dimension, and derived.
         *
         * A detail report declares the constraint it is read under, so a card
         * grouped by pagePath is offered the reports that read a pagePath and
         * nothing else -- offering "Browser Detail" would build a link to a
         * report that answers 400 for a parameter it never gets.
         */
        test('a card is offered only the reports its dimension can reach', async ({ page }) => {
            await openBuilder(page);

            await startWidget(page, 'grid-card');

            // Nothing to link from yet.
            await expect(page.locator('#dlgLinkField')).toBeHidden();

            await chooseField(page, 'dlgMetrics', 'pageViews');
            await chooseField(page, 'dlgDimensions', 'pagePath');

            await expect(page.locator('#dlgLinkField')).toBeVisible();

            const offered = await page.locator('#dlgLinkReport option')
                .evaluateAll((opts) => opts.map((o) => o.value).filter(Boolean));

            // Both reports that declare they are read under a pagePath.
            expect(offered.sort()).toEqual(['document', 'dom-clicks']);
        });

        /**
         * The link BELOW the widget follows the same rule, minus the constraint.
         *
         * Scoped to the dimension the same way -- a card of top pages leads to
         * the full Top Pages report -- but the destination must read no value,
         * because this link carries none. So the detail reports the row link
         * exists for are exactly the ones this must not offer.
         */
        test('the full-report link is scoped to the dimension too', async ({ page }) => {
            await openBuilder(page);

            await startWidget(page, 'grid-card');

            // Nothing shown yet, so there is no "more of the same thing".
            await expect(page.locator('#dlgMoreField')).toBeHidden();

            await chooseField(page, 'dlgMetrics', 'pageViews');
            await chooseField(page, 'dlgDimensions', 'pagePath');

            await expect(page.locator('#dlgMoreField')).toBeVisible();

            const offered = await page.locator('#dlgMoreReport option')
                .evaluateAll((opts) => opts.map((o) => o.value).filter(Boolean));

            // Pages groups by the page path: a card of paths is what it is
            // the full report of.
            expect(offered).toContain('pages');

            // Reads a pagePath: that is the ROW link's business.
            expect(offered).not.toContain('document');

            // ...and a report about something else is not a fuller version.
            expect(offered).not.toContain('browsers');
        });

        /**
         * Each link, end to end: configured in the modal, stored, and rendered.
         *
         * The full-report link here, the row link in the next test: Pages is
         * the full report of a card grouped by pagePath, and Page Detail reads
         * one.
         */
        test('a card can carry a full-report link', async ({ page }) => {
            const name = reportName('More');

            await openBuilder(page);
            await page.fill('#customReportName', name);

            await onlyWidget(page, 'grid-card', {
                title: 'Top pages',
                metrics: ['pageViews'],
                dimensions: ['pagePath'],
                more: 'pages',
            });

            await page.click('#customReportSubmit');
            await page.waitForLoadState('networkidle');

            const url = new URL(page.url());
            url.searchParams.set('period', 'last_thirty_days');
            await page.goto(url.toString(), { waitUntil: 'networkidle' });

            const card = page.locator('.owa_reportGridItem.owa_span-6').first();

            await expect(card.locator('tr.owa_gridRow').first()).toBeVisible({ timeout: 20_000 });

            // The link at the card's foot, with the wording the builder gives
            // it when the author gives none.
            const more = card.getByRole('link', { name: 'View Full Report' });

            await expect(card.locator('[data-ui="card-full-report"]')).toHaveCount(1);

            await expect(more).toHaveCount(1);
            await expect(more).toContainText('View Full Report');
            expect(await more.getAttribute('href')).toContain('reportId=pages');
        });

        test('a card can link its rows', async ({ page }) => {
            const name = reportName('Linked');

            await openBuilder(page);
            await page.fill('#customReportName', name);

            await onlyWidget(page, 'grid-card', {
                title: 'Top pages',
                metrics: ['pageViews'],
                dimensions: ['pagePath'],
                link: 'document',
            });

            await page.click('#customReportSubmit');
            await page.waitForLoadState('networkidle');

            const url = new URL(page.url());
            url.searchParams.set('period', 'last_thirty_days');
            await page.goto(url.toString(), { waitUntil: 'networkidle' });

            // A new card is added at half the row (CustomReports::NEW_WIDGET_COLSPANS).
            const card = page.locator('.owa_reportGridItem.owa_span-6').first();

            await expect(card.locator('tr.owa_gridRow').first()).toBeVisible({ timeout: 20_000 });

            // The rows are links into the report that details a page, carrying
            // the row's own value.
            const rowLink = card.locator('tr.owa_gridRow a').first();

            await expect(rowLink).toBeVisible();

            const href = await rowLink.getAttribute('href');

            expect(href).toContain('reportId=document');
            expect(href).toMatch(/pagePath=/);

            // ...and the value is the row's, not the literal %s.
            expect(href).not.toContain('%s');
        });

        /**
         * A share chart draws ONE metric and has to be told which.
         *
         * It was not: the builder wrote chartMetric for a trend and not for a
         * pie, so a pie built here came out with its metric empty and drew
         * nothing at all -- which looks like a site with no data.
         */
        test('a share chart built here charts the metric it was given', async ({ page }) => {
            const name = reportName('Share');

            await openBuilder(page);
            await page.fill('#customReportName', name);

            await onlyWidget(page, 'pie', {
                title: 'Pages',
                metrics: ['pageViews'],
                dimensions: ['pagePath'],
            });

            await page.click('#customReportSubmit');
            await page.waitForLoadState('networkidle');

            const url = new URL(page.url());
            url.searchParams.set('period', 'last_thirty_days');
            await page.goto(url.toString(), { waitUntil: 'networkidle' });

            // The definition names the metric...
            const charted = await page.evaluate(() => {
                const key = Object.keys(window).find((k) => /^w1$/.test(k));
                return key ? window[key].options.shareChart.metric : null;
            });

            expect(charted).toBe('pageViews');

            // ...and it drew ranked rows with their shares, which an empty
            // metric would not.
            const rows = page.locator('.owa_shareChart .owa_shareRow');

            await expect(rows.first()).toBeVisible({ timeout: 20_000 });
            await expect(rows.first().locator('.owa_shareValue')).toHaveText(/^\d+%$/);
            await expect(page.locator('.owa_shareChart')).toContainText('/');
        });

        /*
         * ------------------------------------------------------------------
         * A trend broken out by a dimension
         * ------------------------------------------------------------------
         *
         * A trend charts ONE metric. What varies is the dimension: given one,
         * each of its values becomes a line, and the filled area behind them is
         * their total. Given none, the metric itself is that filled area, which
         * is what every shipped trend still is.
         *
         * The metric list is NOT the series list -- a trend also draws a box
         * per metric under its chart, which is what a report metric set is for,
         * so it carries the set and names which one of it to plot.
         */
        test('a trend offers a breakdown, and refuses time as the thing to break out by',
            async ({ page }) => {

            await openBuilder(page);

            await startWidget(page, 'trend');

            // The axis is settled; what is offered is the breakdown.
            await expect(page.locator('#dlgDimensionsField')).toBeVisible();
            await expect(page.locator('#dlgDimensionsLabel')).toHaveText('Break out by');
            await expect(page.locator('#dlgDimensionsHelp')).toContainText('always over date');

            // Metrics stay PLURAL: the chart draws one, the boxes under it
            // draw all of them.
            await expect(page.locator('#dlgMetricsLabel')).toHaveText('Metrics');

            /*
             * A trend is drawn against time, so time cannot also be what it is
             * broken out by -- visits by month, over months, is not a chart
             * anybody meant to ask for.
             */
            const offered = await page.locator('#dlgDimensions option')
                .evaluateAll((o) => o.map((e) => e.value));

            for (const t of ['date', 'day', 'month', 'year', 'weekofyear']) {
                expect(offered).not.toContain(t);
            }

            // ...and it does offer ordinary ones.
            expect(offered).toContain('sessionMedium');
        });

        test('a broken-out trend draws a line per value over a filled total',
            async ({ page }) => {

            const name = reportName('Broken');

            await openBuilder(page);
            await page.fill('#customReportName', name);

            await onlyWidget(page, 'trend', {
                title: 'Visits by medium',
                metrics: ['sessions'],
                dimensions: ['sessionMedium'],
            });

            // Stored as the axis first, then the breakdown: the chart reads the
            // first as what it plots against and the second as its lines.
            const stored = await page.evaluate(() => {
                document.querySelector('#customReportForm')
                    .dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
                return JSON.parse(document.querySelector('#customReportDefinition').value);
            });

            expect(stored.widgets[0].query.dimensions).toBe('date,sessionMedium');
            expect(stored.widgets[0].chartMetric).toBe('sessions');

            await page.click('#customReportSubmit');
            await page.waitForLoadState('networkidle');

            const url = new URL(page.url());
            url.searchParams.set('period', 'last_thirty_days');
            await page.goto(url.toString(), { waitUntil: 'networkidle' });

            await expect.poll(async () => page.evaluate(
                () => (window.w1 && window.w1.areaChart) ? window.w1.areaChart.dataseries.length : 0),
                { timeout: 20_000 }).toBeGreaterThan(1);

            const chart = await page.evaluate(() => {
                const ac = window.w1.areaChart;
                return {
                    labels: ac.dataseries.map((s) => s.label),
                    fills: ac.dataseries.map((s) => !!(s.lines && s.lines.fill)),
                    colors: ac.dataseries.map((s) => s.color),
                    firstPoints: ac.dataseries.map((s) => s.data[0][1]),
                    lengths: ac.dataseries.map((s) => s.data.length),
                };
            });

            // The total comes first, and it is the only filled one: it is the
            // shape of the whole thing, and the lines are what it is made of.
            expect(chart.labels[0]).toBe('Total');
            expect(chart.fills[0]).toBe(true);
            expect(chart.fills.slice(1).every((f) => f === false)).toBe(true);

            // The seeded mediums each got a line.
            expect(chart.labels).toContain('(none)');
            expect(chart.labels).toContain('organic');

            /*
             * A colour each, from the shared palette (OWA.chartColors), in
             * order, with the total keeping the blue a trend has always been.
             */
            expect(new Set(chart.colors).size).toBe(chart.colors.length);

            const palette = await page.evaluate(() => window.OWA.chartColors);

            expect(chart.colors.slice(1)).toEqual(palette.slice(0, chart.colors.length - 1));

            /*
             * The legend sits at the left edge, with the chart's y-axis labels,
             * so it does not move sideways when a series is added or a label
             * changes length.
             */
            const legend = await page.evaluate(() => {
                const box = document.querySelector('#w1 > .owa_chartLegend');
                const table = box.querySelector('table');
                return {
                    gap: Math.round(table.getBoundingClientRect().left - box.getBoundingClientRect().left),
                    align: getComputedStyle(box.querySelector('.legendLabel')).textAlign,
                };
            });

            expect(legend.gap).toBeLessThanOrEqual(1);
            expect(legend.align).toBe('left');

            /*
             * The total is the sum of the lines at each point, and every series
             * covers every x -- a value with no rows on a day is a ZERO, not a
             * gap. A gap would make flot join the days either side of it,
             * drawing a line straight over an absence.
             */
            const [total, ...parts] = chart.firstPoints;

            /*
             * The total is the sum of EVERY row, not of the drawn lines. Only
             * the six largest values get a line, so the two agree exactly here
             * -- the fixture seeds three mediums -- and the total would be the
             * larger of them on a dimension with more values than that.
             */
            expect(chart.labels.length - 1).toBeLessThanOrEqual(6);
            expect(total).toBe(parts.reduce((a, b) => a + b, 0));
            expect(new Set(chart.lengths).size).toBe(1);
        });

        /**
         * Day or month is a question about how you want to READ a trend, not
         * about what the report is -- so it is a reader's control, and the
         * stored query is untouched by it.
         *
         * The regrouping happens in SQL. A month's value is not the sum of the
         * days that came back, it is the sum of the days that exist, so this
         * refetches rather than recomputing.
         */
        test('a trend can be switched between day and month', async ({ page }) => {
            const name = reportName('Grain');

            await openBuilder(page);
            await page.fill('#customReportName', name);
            await onlyWidget(page, 'trend', { metrics: ['sessions'], dimensions: ['sessionMedium'] });
            await page.click('#customReportSubmit');
            await page.waitForLoadState('networkidle');

            const url = new URL(page.url());
            url.searchParams.set('period', 'last_thirty_days');
            await page.goto(url.toString(), { waitUntil: 'networkidle' });

            const control = page.locator('.owa_chartGranularity');

            await expect(control).toBeVisible({ timeout: 20_000 });
            await expect(control.locator('option')).toHaveCount(2);
            await expect(control).toHaveValue('date');

            await control.selectOption('yearMonth');

            /*
             * Waited on the RESULT SET, not on the chart's idea of its axis.
             *
             * changeGranularity() sets xDimension before it fetches, so polling
             * that is polling something already true -- the assertions below
             * would then read the URL of the request still in flight.
             */
            await expect.poll(async () => page.evaluate(
                () => decodeURIComponent(window.w1.resultSet.self)), { timeout: 20_000 })
                .toContain('dimensions=yearMonth');

            /*
             * ...and on the Total. Sessions is a distinct count, so the Total
             * is not the sum of the lines: it is null until the trend's own
             * query by month alone has answered (OWA.areaChart totalsOf()).
             */
            await expect.poll(async () => page.evaluate(
                () => window.w1.areaChart.dataseries[0].data[0][1]), { timeout: 20_000 })
                .not.toBeNull();

            const after = await page.evaluate(() => ({
                url: window.w1.resultSet.self,
                x: window.w1.areaChart.xDimension,
                timeformat: window.w1.areaChart.flotOptions.xaxis.timeformat,
                firstX: window.w1.areaChart.dataseries[0].data[0][0],
                total: window.w1.areaChart.dataseries[0].data[0][1],
                parts: window.w1.areaChart.dataseries.slice(1).map((s) => s.data[0][1]),
            }));

            expect(after.x).toBe('yearMonth');

            // The QUERY changed, and the sort with it -- a sort naming a
            // dimension the query no longer has is one the server cannot
            // resolve.
            expect(decodeURIComponent(after.url)).toContain('dimensions=yearMonth,sessionMedium');
            expect(decodeURIComponent(after.url)).toContain('sort=yearMonth');

            // A month axis labelled with days would repeat the same day number
            // every tick.
            expect(after.timeformat).toBe('%b %Y');

            // The month column stores yyyymm, so a month point is the first of
            // that month rather than the number 1 to 12.
            expect(new Date(after.firstX).getUTCDate()).toBe(1);

            // ...and it is still a real total of its parts.
            expect(after.total).toBe(after.parts.reduce((a, b) => a + b, 0));
        });

        /**
         * A block can be removed, and removing the LAST one leaves the canvas
         * empty rather than putting another block back: the plus is right
         * there.
         */
        test('removing the last block empties the canvas and disables save',
            async ({ page }) => {

            await openBuilder(page);

            // Named and configured, so that the ONLY thing Save is waiting for
            // by the end of this test is the emptiness of the canvas.
            await page.fill('#customReportName', reportName('Removing'));
            await addWidget(page, 'grid', { metrics: ['pageViews'], dimensions: ['pagePath'] });
            await addWidget(page, 'grid', { metrics: ['pageViews'], dimensions: ['pagePath'] });
            await expect(page.locator('.owa_builderBlock')).toHaveCount(2);

            await page.locator('.owa_builderBlock').first().locator('.owa_builderRemove').click();
            await expect(page.locator('.owa_builderBlock')).toHaveCount(1);
            await expect(page.locator('#customReportSubmit')).toBeEnabled();

            await page.locator('.owa_builderBlock').first().locator('.owa_builderRemove').click();

            await expect(ui(page, 'builder:block')).toHaveCount(0);
            await expect(page.locator('#customReportEmpty')).toBeVisible();
            await expect(page.locator('#customReportSubmit')).toBeDisabled();

            // ...and the plus is still there, which is why the emptiness is not
            // a dead end.
            await expect(page.locator('#addWidget')).toBeVisible();
        });

        /**
         * The span survives the round trip through the definition -- it is
         * stored, and the report is actually drawn with it.
         */
        test('a span is saved and comes back on reopening the builder', async ({ page }) => {
            const name = reportName('Spanned');

            await openBuilder(page);
            await page.fill('#customReportName', name);
            // A share chart, because a grid has no width to set -- it is full width by
            // type. This test is about a span surviving the round trip, so it
            // uses a type that still has one.
            await onlyWidget(page, 'pie', {
                colspan: 4, rowspan: 2,
                metrics: ['pageViews'], dimensions: ['pagePath'],
            });
            await page.click('#customReportSubmit');
            await page.waitForLoadState('networkidle');

            // The rendered report honours it.
            await expect(page.locator('.owa_reportGridItem.owa_span-4').first()).toHaveCount(1);

            /*
             * Back in through the ROSTER and then the report, because that is
             * the only way in: the roster row links to the report, and the report
             * carries the pencil.
             */
            await openRoster(page);
            await page.locator('table.owa_customReportRoster tr').filter({ hasText: name })
                .locator('td.owa_rosterName a').click();
            await page.waitForLoadState('networkidle');

            await page.locator('.owa_reportTitle a[href*="customReportEdit"]').click();
            await page.waitForSelector('#customReportCanvas');

            await expect(page.locator('.owa_builderBlockSpan').first()).toHaveText('One third · tall');
        });

        /**
         * A custom report's widgets actually LOAD.
         *
         * THE BUG THIS EXISTS FOR
         *
         * A custom report declaring no report-level metrics inherited the
         * SITE's metric sets, which put the renderer into multi-set mode. In
         * that mode widgets deliberately do not load themselves -- they are
         * registered with the tab machinery, which loads whichever tab is
         * active. A custom report therefore rendered a tab per site metric set,
         * showing the same widgets in each, and fetched nothing into any of
         * them: containers, charts and boxes all empty.
         *
         * The site's metric sets are a property of the SITE, and a shipped
         * report with no metrics of its own opts into them. A custom report is
         * the other kind by construction -- its author chose every widget and
         * what each measures -- so it renders once.
         *
         * Asserted on RENDERED DATA rather than on markup: the containers were
         * always there, and that is exactly what made this invisible to every
         * structural test.
         */
        test('every widget on a custom report renders data', async ({ page }) => {
            const name = reportName('Loads');

            await openBuilder(page);
            await page.fill('#customReportName', name);

            // A grid...
            await addWidget(page, 'grid', {
                title: 'Pages',
                metrics: ['pageViews'],
                dimensions: ['pagePath'],
            });

            // ...and a metric-boxes widget, which was the first one noticed.
            await addWidget(page, 'metric-boxes', {
                title: 'Totals',
                metrics: ['sessions'],
            });

            await page.click('#customReportSubmit');
            await page.waitForLoadState('networkidle');

            await expect(page.locator('body')).toContainText(name);

            /*
             * Re-opened over a period the fixture covers. Saving lands on the
             * report with the installation's default period, which is correct
             * -- the builder runs no query and so has no period of its own --
             * but it is not necessarily one the seeded pageviews fall in, and
             * this test is about whether the widgets FETCH, not about which
             * dates they fetch.
             */
            const url = new URL(page.url());
            url.searchParams.set('period', 'last_thirty_days');
            await page.goto(url.toString(), { waitUntil: 'networkidle' });

            // No tabs: a custom report is not rendered per site metric set.
            await expect(page.locator('#report-tabs')).toHaveCount(0);

            // The grid fetched rows, and the boxes drew.
            await expect(page.locator('tr.owa_gridRow').first()).toBeVisible({ timeout: 20_000 });
            await expect(page.locator('.owa_metricInfobox').first()).toBeVisible({ timeout: 20_000 });
        });

        /**
         * The rendered outcome of the type split, measured.
         *
         * A grid is full width and carries its control bar; a card is added at
         * half the row and carries none. Asserted on the RENDERED widgets rather
         * than on the definition: a definition saying colspan 6 says nothing
         * about whether the renderer draws a full-width bar inside it.
         */
        test('a grid renders full width with controls, a card renders narrow with none',
            async ({ page }) => {

            const name = reportName('TableAndCard');

            await openBuilder(page);
            await page.fill('#customReportName', name);

            await addWidget(page, 'grid', {
                title: 'Pages',
                metrics: ['pageViews'],
                dimensions: ['pagePath'],
            });

            await addWidget(page, 'grid-card', {
                title: 'Top pages',
                metrics: ['pageViews'],
                dimensions: ['pagePath'],
            });

            await page.click('#customReportSubmit');
            await page.waitForLoadState('networkidle');

            const url = new URL(page.url());
            url.searchParams.set('period', 'last_thirty_days');
            await page.goto(url.toString(), { waitUntil: 'networkidle' });

            const grid = page.locator('.owa_reportGridItem.owa_span-12').first();
            // A new card is added at half the row (CustomReports::NEW_WIDGET_COLSPANS).
            const card = page.locator('.owa_reportGridItem.owa_span-6').first();

            await expect(grid).toHaveCount(1);
            await expect(card).toHaveCount(1);

            // Both drew a table: a card is a table, just a small one with no
            // controls -- not a different renderer.
            await expect(grid.locator('tr.owa_gridRow').first()).toBeVisible({ timeout: 20_000 });
            await expect(card.locator('tr.owa_gridRow').first()).toBeVisible({ timeout: 20_000 });

            // The bar is on the grid and NOT on the card. This is the whole
            // point of the split.
            await expect(grid.locator('.owa_gridFilterButton')).toHaveCount(1);
            await expect(card.locator('.owa_gridFilterButton')).toHaveCount(0);

            /*
             * And the card does not scroll sideways, which is the symptom that
             * started this. Compared against its own client width rather than a
             * fixed number, so it holds at any viewport.
             */
            const overflow = await card.evaluate(
                (el) => el.scrollWidth - el.clientWidth);

            expect(overflow).toBeLessThanOrEqual(1);

            // ...and it really is narrower than the grid, so span-6 is doing
            // something rather than merely being in the class list.
            const gridBox = await grid.boundingBox();
            const cardBox = await card.boundingBox();

            expect(cardBox.width).toBeLessThan(gridBox.width / 2);
        });

        /**
         * Metric boxes cascade left to right, not down the page.
         *
         * Asserted on measured POSITIONS: a full-width float takes a row each,
         * and the markup alone cannot tell the two layouts apart.
         */
        test('metric boxes lay out across the widget, not down it', async ({ page }) => {
            const name = reportName('Boxes');

            await openBuilder(page);
            await page.fill('#customReportName', name);

            await onlyWidget(page, 'metric-boxes', {
                title: 'Totals',
                metrics: ['sessions', 'totalUsers', 'pageViews'],
            });

            await page.click('#customReportSubmit');
            await page.waitForLoadState('networkidle');

            const url = new URL(page.url());
            url.searchParams.set('period', 'last_thirty_days');
            await page.goto(url.toString(), { waitUntil: 'networkidle' });

            const boxes = page.locator('.owa_metricInfobox');

            await expect(boxes.first()).toBeVisible({ timeout: 20_000 });
            await expect(boxes).toHaveCount(3);

            const first  = await boxes.nth(0).boundingBox();
            const second = await boxes.nth(1).boundingBox();
            const third  = await boxes.nth(2).boundingBox();

            // Side by side: each starts to the right of the one before...
            expect(second.x).toBeGreaterThan(first.x);
            expect(third.x).toBeGreaterThan(second.x);

            // ...and on the same row, which is what stacking would break.
            expect(Math.abs(second.y - first.y)).toBeLessThan(10);
            expect(Math.abs(third.y - first.y)).toBeLessThan(10);

            // Each box is labelled with its metric; the title is the heading.
            const labels = await page.locator('.owa_metricInfoboxLabel').allInnerTexts();
            expect(labels).toHaveLength(3);
            expect(labels).not.toContain('Totals');
            await expect(page.locator('.owa_reportSectionTitle', { hasText: 'Totals' })).toBeVisible();
        });

        /**
         * Editing is a thing you do TO the report, so it sits ON the title --
         * an icon, immediately after the words naming what it edits.
         */
        test('a custom report offers an edit icon on its title', async ({ page }) => {
            await buildOne(page, 'Commanded');

            const edit = page.locator('.owa_reportTitle a[href*="customReportEdit"]');

            await expect(edit).toHaveCount(1);

            // An ICON: a glyph, and no text of its own. The label survives for
            // anyone who cannot see the glyph.
            await expect(edit.locator('i.fa-pencil-alt')).toHaveCount(1);
            await expect(edit).toHaveText('');
            await expect(edit).toHaveAttribute('aria-label', 'Edit report');
            await expect(edit).toHaveAttribute('title', 'Edit report');

            // On the title's line, not floated off to the right past the period
            // picker -- an icon with nothing beside it edits something unstated.
            const title = await page.locator('.owa_reportTitle').boundingBox();
            const icon  = await edit.boundingBox();

            expect(icon.y).toBeGreaterThanOrEqual(title.y - 2);
            expect(icon.y + icon.height).toBeLessThanOrEqual(title.y + title.height + 2);

            // And there is no command bar.
            await expect(page.locator('.owa_reportCommands')).toHaveCount(0);

            await edit.click();
            await page.waitForSelector('#customReportForm', { timeout: 20_000 });
        });

        /**
         * A definition naming something that does not resolve is refused, and
         * the author is told which name -- with what they typed still in the
         * form, because a redirect would hand back an empty one.
         */
        test('an unresolvable name is refused by name, and the work is kept', async ({ page }) => {
            const name = reportName('Refused');

            await openBuilder(page);
            await page.fill('#customReportName', name);

            await addWidget(page, 'grid', { metrics: ['pageViews'] });

            /*
             * POSTED, not typed: the modal resolves a sort against the registry,
             * so a refusal cannot be built through the UI at all.
             *
             * The refusal still has to work, because a definition can arrive
             * from a stale tab, a direct post, or a report stored before these
             * rules -- and what it has to do is name the thing that did not
             * resolve and keep the author's work.
             */
            await Promise.all([
                page.waitForNavigation({ waitUntil: 'load' }),
                page.evaluate(() => {
                    const form = document.getElementById('customReportForm');
                    form.dispatchEvent(new Event('submit'));

                    const built = JSON.parse(
                        document.getElementById('customReportDefinition').value);

                    built.widgets[0].query.sort = 'notARealMetric-';

                    document.getElementById('customReportDefinition').value =
                        JSON.stringify(built);

                    HTMLFormElement.prototype.submit.call(form);
                }),
            ]);

            await expect(page.locator('.notice')).toContainText('notARealMetric');

            await expect(page.locator('#customReportName')).toHaveValue(name);
        });

        test.describe('favorites', () => {

            /*
             * The star is beside the report's title, and in the roster's first
             * column; each comes back to where it was pressed.
             */

            async function openReportNamed(page, name) {
                await openRoster(page);
                await page.locator('.owa_customReportRoster tbody tr', { hasText: name })
                    .locator('td.owa_rosterName a').click();
                await page.waitForLoadState('networkidle');
            }

            test('the star sits beside the title and toggles', async ({ page }) => {
                const name = await buildOne(page, 'Starrable');

                await openReportNamed(page, name);

                const star = page.locator('.owa_titleActionMark[href*="customReportMarkFavorite"]');

                await expect(star).toBeVisible();
                // Not shared, so no tag beside the title.
                await expect(page.locator('.owa_reportTitle .owa_titleTag')).toHaveCount(0);
                // OUTLINE when it is not yours: FA5 splits solid from regular, and
                // the FA4 spelling (fa-star-o) is defined nowhere in 5.13 -- it
                // rendered an empty box, which is how this shipped invisible.
                await expect(star.locator('i.far.fa-star')).toHaveCount(1);

                /*
                 * And it has to actually DRAW. A class naming an icon the stylesheet
                 * does not define renders at zero width, and a glyph that is not there
                 * has no bounding box, so visibility is what catches it.
                 */
                await expect(star.locator('i.far.fa-star')).toBeVisible();
                const box = await star.locator('i.far.fa-star').boundingBox();
                expect(box.width).toBeGreaterThan(0);

                await star.click();
                await page.waitForLoadState('networkidle');

                // Back on the report, now starred.
                const starred = page.locator('.owa_titleActionMark[href*="customReportMarkFavorite"]');
                await expect(starred.locator('i.fas.fa-star')).toHaveCount(1);
                // Gold when it is on, as on the list.
                await expect(starred.locator('i.fas.fa-star')).toHaveCSS('color', 'rgb(166, 124, 0)');

                // And again, to clear it -- it is a toggle, not a one-way mark.
                await starred.click();
                await page.waitForLoadState('networkidle');
                await expect(
                    page.locator('.owa_titleActionMark[href*="customReportMarkFavorite"] i.far.fa-star')
                ).toHaveCount(1);
            });

            test('the roster star toggles and comes back to the roster', async ({ page }) => {
                const name = await buildOne(page, 'RosterStar');

                // Sorted by name, so the round trip has an order to keep.
                await page.goto(`?owa_do=base.customReports&owa_siteId=${FIXTURE.siteId}&rosterSort=name&rosterDesc=0`,
                    { waitUntil: 'networkidle' });

                const row  = page.locator('.owa_customReportRoster tbody tr', { hasText: name });
                const star = row.locator('a.owa_rosterStar');

                await expect(star).toHaveAttribute('aria-label', 'Add to favorites');
                await expect(star.locator('i.far.fa-star')).toBeVisible();

                await star.click();
                await page.waitForLoadState('networkidle');

                await expect(page).toHaveURL(/do=base\.customReports/);
                await expect(page).toHaveURL(/rosterSort=name/);
                await expect(row.locator('a.owa_rosterStar.is-on i.fas.fa-star')).toBeVisible();

                // A favorite is in the column, under Favorites, with a star.
                await expect(page.locator('#owa_navColumn .owa_navColumnHeading', { hasText: 'Favorites' }))
                    .toBeVisible();
                await expect(page.locator('#owa_navColumn a', { hasText: name }).locator('i.fa-star'))
                    .toHaveCount(1);

                await row.locator('a.owa_rosterStar').click();
                await page.waitForLoadState('networkidle');

                await expect(row.locator('a.owa_rosterStar')).toHaveAttribute('aria-label', 'Add to favorites');
                await expect(page.locator('#owa_navColumn a', { hasText: name })).toHaveCount(0);
            });

            test('a starred report sorts to the top and the filter finds it', async ({ page }) => {
                const plain   = await buildOne(page, 'AAA Unstarred');
                const starred = await buildOne(page, 'ZZZ Starred');

                await openReportNamed(page, starred);
                await page.locator('.owa_titleActionMark[href*="customReportMarkFavorite"]').click();
                await page.waitForLoadState('networkidle');

                await openRoster(page);

                // Starred outranks the alphabetical sort.
                const names = await page.locator('.owa_customReportRoster tbody tr td.owa_rosterName')
                    .allInnerTexts();
                const starredAt = names.findIndex((n) => n.includes(starred));
                const plainAt   = names.findIndex((n) => n.includes(plain));

                expect(starredAt).toBeGreaterThanOrEqual(0);
                expect(plainAt).toBeGreaterThanOrEqual(0);
                expect(starredAt).toBeLessThan(plainAt);

                // And the third state of the filter narrows to it.
                await page.locator('.owa_rosterFilter a', { hasText: 'Favorites' }).click();
                await page.waitForLoadState('networkidle');

                await expect(page).toHaveURL(/rosterFavorites=1/);

                const filtered = await page.locator('.owa_customReportRoster tbody tr td.owa_rosterName')
                    .allInnerTexts();

                expect(filtered.some((n) => n.includes(starred))).toBe(true);
                expect(filtered.some((n) => n.includes(plain))).toBe(false);
            });
        });

        test.describe('sharing and the roster filter', () => {

            /*
             * Sharing puts a report on others' lists and opens it for them
             * (CustomReports::mayView()). These drive the roster; who may open
             * a report is tested in CustomReportPropertyTest.
             */

            test('a new report is private, and the checkbox says what sharing does', async ({ page }) => {
                await openBuilder(page);

                const box = page.locator('#isShared');

                await expect(box).toBeVisible();
                await expect(box).not.toBeChecked();

                // The label names the list it puts the report on.
                await expect(page.locator('label[for="isShared"]')).toContainText(/list/i);
            });

            test('sharing survives the round trip and marks the row', async ({ page }) => {
                const name = reportName('Shared');

                await openBuilder(page);
                await page.fill('#customReportName', name);
                await page.getByRole('switch', { name: 'Shared in everyone\'s list' }).check();
                await addWidget(page, 'grid', { metrics: ['pageViews'], dimensions: ['pagePath'] });
                await page.click('#customReportSubmit');
                await page.waitForLoadState('networkidle');

                // Saving lands on the report, which says Shared beside its title.
                await expect(page.locator('.owa_reportTitle .owa_titleTag')).toHaveText('Shared');

                await openRoster(page);

                const row = page.locator('.owa_customReportRoster tbody tr', { hasText: name });

                await expect(row).toHaveCount(1);
                await expect(row.locator('.owa_rosterTag', { hasText: 'Shared' })).toBeVisible();
            });

            test('the builder comes back with the box still ticked', async ({ page }) => {
                const name = reportName('StillTicked');

                await openBuilder(page);
                await page.fill('#customReportName', name);
                await page.getByRole('switch', { name: 'Shared in everyone\'s list' }).check();
                await addWidget(page, 'grid', { metrics: ['pageViews'], dimensions: ['pagePath'] });
                await page.click('#customReportSubmit');
                await page.waitForLoadState('networkidle');

                await openRoster(page);
                await page.locator('.owa_customReportRoster tbody tr', { hasText: name })
                    .locator('td.owa_rosterName a').click();
                await page.waitForLoadState('networkidle');

                // Edit is the pencil on the report itself, not a roster column.
                await page.locator('.owa_editReport, a[href*="customReportEdit"]').first().click();
                await page.waitForSelector('#customReportForm', { timeout: 20_000 });

                await expect(page.locator('#isShared')).toBeChecked();
            });

            test('"just mine" narrows the roster and survives a sort', async ({ page }) => {
                await buildOne(page, 'MineFilter');

                await openRoster(page);
                await expect(page.locator('.owa_rosterFilter')).toBeVisible();

                await page.locator('.owa_rosterFilter a', { hasText: 'Just mine' }).click();
                await page.waitForLoadState('networkidle');

                await expect(page).toHaveURL(/rosterMine=1/);
                await expect(
                    page.locator('.owa_rosterFilter a.owa_rosterFilterActive')
                ).toHaveText('Just mine');

                /*
                 * Sorting must CARRY the filter. A sort link that dropped it would
                 * hand back a longer list than was asked for, which reads as the
                 * filter having failed rather than as the link having lost it.
                 */
                await page.locator('.owa_customReportRoster thead th a').first().click();
                await page.waitForLoadState('networkidle');

                await expect(page).toHaveURL(/rosterMine=1/);
            });

        });
    });

    /**
     * The filter has to survive producing NOTHING, or there is no control
     * left to choose "All" with.
     *
     * Favorites, emptied first with the roster's own stars, from the reader's
     * side: their "Just mine" holds the funnel the fixture made for them, and
     * the author's favourites depend on what earlier tests starred in a
     * database they all share.
     */
    test('the roster filter is still there when it matches nothing',
        async ({ page, browser }) => {

        // Somebody else's SHARED report, so the unfiltered roster is not empty
        // and "All" has something to come back to.
        await loginAs(page, FIXTURE.adminUserId, FIXTURE.adminPassword);

        const name = reportName('EmptyFilter');

        await openBuilder(page);
        await page.fill('#customReportName', name);
        await page.getByRole('switch', { name: 'Shared in everyone\'s list' }).check();
        await addWidget(page, 'grid', { metrics: ['pageViews'], dimensions: ['pagePath'] });
        await page.click('#customReportSubmit');
        await page.waitForLoadState('networkidle');

        const reader = await browser.newContext();
        const theirs = await reader.newPage();

        try {
            await login(theirs);          // the analyst fixture user
            await openRoster(theirs);

            const rows = theirs.locator('.owa_customReportRoster tbody tr');

            await expect(rows.filter({ hasText: name })).toHaveCount(1);

            await theirs.locator('.owa_rosterFilter a', { hasText: 'Favorites' }).click();
            await theirs.waitForLoadState('networkidle');

            // Unstarring from the filtered list comes back to it, one fewer.
            for (let left = await rows.count(); left > 0; left--) {
                await theirs.locator('a.owa_rosterStar').first().click();
                await expect(rows).toHaveCount(left - 1);
            }

            const filter = theirs.locator('.owa_rosterFilter');

            await expect(filter).toBeVisible();
            await expect(filter.locator('a.owa_rosterFilterActive')).toHaveText('Favorites');
            await expect(theirs.locator('.owa_rosterEmpty')).toContainText('No favorites');

            // ...and the way back out is a link on the page, not the back button.
            await filter.locator('a', { hasText: 'All' }).click();
            await theirs.waitForLoadState('networkidle');

            await expect(rows.filter({ hasText: name })).toHaveCount(1);
        } finally {
            await reader.close();
        }
    });

    test.describe('as a reader who cannot author', () => {

        test.beforeEach(async ({ page }) => {
            await login(page);   // the analyst fixture user
        });

        /**
         * edit_reports is admin-only by default, and an analyst does not have
         * it. This is the case the unit tests cannot reach: the analyst is a
         * REAL user with a REAL site grant, so being refused here is about
         * edit_reports and not about site access.
         */
        test('the builder is refused', async ({ page }) => {
            await page.goto('?owa_do=base.customReportEdit', { waitUntil: 'networkidle' });

            await expect(page.locator('#customReportForm')).toHaveCount(0);
        });

        /**
         * ...and the other side of the capability.
         *
         * Editing is NARROWER than viewing: a reader with view_reports opens a
         * custom report its author has shared. Changing it takes the creator,
         * or edit_users. The fixture report is shared.
         *
         * The companion to the admin test above. That one proves the capability
         * branch GRANTS; this proves it still refuses, so a fix for the first
         * cannot be "offer it to everybody".
         */
        test("a reader is not offered the edit control on somebody else's report",
            async ({ page, browser }) => {

            /*
             * The roster lists only your OWN reports unless you may see
             * everything, so an analyst cannot reach this one from it. They
             * reach it the way anyone reaches a report somebody sent them: by
             * URL. Which is the case being tested.
             *
             * The URL is looked up as the admin, in a context of its own,
             * rather than assembled from an id this file would have to be told.
             */
            const adminContext = await browser.newContext();
            const adminPage = await adminContext.newPage();

            await loginAs(adminPage, FIXTURE.adminUserId, FIXTURE.adminPassword);
            // On the fixture Property, which the report is of and is listed on alone.
            await adminPage.goto(`?owa_do=base.customReports&owa_siteId=${FIXTURE.siteId}`, { waitUntil: 'networkidle' });

            const href = await adminPage
                .locator(`table.owa_customReportRoster a:text-is("${FIXTURE.othersReportName}")`)
                .first().getAttribute('href');

            await adminContext.close();

            expect(href, 'the third-party fixture report is missing -- re-run the seeder')
                .toBeTruthy();

            /*
             * The ID from that link, and the ANALYST'S OWN SITE.
             *
             * view_reports is satisfied against a particular site, so the
             * admin's link -- which carries whichever site the admin was on --
             * is refused for a reader with no grant on it. Following it
             * verbatim tested site access, not the edit control, and reported
             * the wrong thing as the failure.
             */
            const reportId = (href.match(/reportId=(custom-[0-9]+)/) || [])[1];

            expect(reportId, `no report id in the roster link: ${href}`).toBeTruthy();

            await page.goto(
                `?owa_do=base.report&owa_reportId=${reportId}&owa_siteId=${FIXTURE.siteId}`,
                { waitUntil: 'networkidle' });

            /*
             * They really did open it. Without this the assertion below passes
             * on an error page, a login redirect, or anything else with no
             * title -- which is the whole family of ways a "nothing is here"
             * test lies.
             */
            await expect(page.locator('.owa_reportTitle'))
                .toContainText(FIXTURE.othersReportName);

            // ...and are offered no way to change what they can read.
            await expect(page.locator('.owa_reportTitle a[href*="customReportEdit"]'))
                .toHaveCount(0);
        });

        test('the roster opens, without the authoring controls', async ({ page }) => {
            await openRoster(page);

            // The page is theirs to read -- asserted on the roster's own table
            // or its empty-state text, not on a string the NAV also contains.
            await expect(page.locator('table.owa_customReportRoster, .owa_reportSectionContent').first())
                .toBeVisible();

            // ...but there is nothing on it to author with. The New button
            // lives on the title's line now, offered only to an author, and
            // so does the modal it opens.
            await expect(page.locator('.owa_titleActions')).toHaveCount(0);
            await expect(page.locator('#customReportNewDialog')).toHaveCount(0);
        });
    });

    /**
     * A shared report built by one person opens for another, who could not
     * have built it themselves; an unshared one does not.
     *
     * The second reader gets their own CONTEXT rather than the first one's with
     * the cookies cleared. Clearing cookies mid-test leaves the page on a
     * document that belongs to the previous session, and the next request goes
     * out from it; a fresh context is how Playwright models "a different person
     * at a different computer", which is what is being tested.
     */
    test('a report built by an admin opens for an analyst who was sent the link',
        async ({ page, browser }) => {

        await loginAs(page, FIXTURE.adminUserId, FIXTURE.adminPassword);

        const name = await buildOne(page, 'Shared', true);

        // The URL the author lands on IS the share link, and it carries the
        // Property -- view_reports is only ever satisfied against a particular one.
        const url = page.url();

        expect(url).toContain('propertyId');

        const privateName = await buildOne(page, 'Private');
        const privateUrl = page.url();

        const reader = await browser.newContext();
        const theirs = await reader.newPage();

        try {
            await login(theirs);
            await theirs.goto(url, { waitUntil: 'networkidle' });

            await expect(theirs.locator('body')).toContainText(name);

            // Not shared: not found for them, link or no link -- the page a
            // report of another Property gets.
            const refused = await theirs.goto(privateUrl, { waitUntil: 'networkidle' });

            expect(refused.status()).toBe(404);
            await expect(theirs.locator('body')).toContainText('The page could not be found.');
            await expect(theirs.getByRole('heading', { name: privateName })).toHaveCount(0);
            await expect(theirs.locator('body')).not.toContainText(privateName);
        } finally {
            await reader.close();
        }
    });

    /**
     * ...and the roster lists another author's report only once it is shared,
     * so the analyst does not see an unshared one LISTED.
     */
    test('an unshared report is not listed on the roster of someone who did not make it',
        async ({ page, browser }) => {

        await loginAs(page, FIXTURE.adminUserId, FIXTURE.adminPassword);

        const name = await buildOne(page, 'NotListed');

        const reader = await browser.newContext();
        const theirs = await reader.newPage();

        try {
            await login(theirs);
            await openRoster(theirs);

            await expect(theirs.locator('table.owa_customReportRoster tr').filter({ hasText: name }))
                .toHaveCount(0);
        } finally {
            await reader.close();
        }
    });
});
