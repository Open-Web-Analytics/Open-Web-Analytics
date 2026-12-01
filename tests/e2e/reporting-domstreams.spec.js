// @ts-check
/**
 * The recordings report (Domstream module): a recording is a recording, not a
 * chunk.
 *
 * The recorder flushes on a timer, so one recording is stored as however many
 * chunks it took, all sharing a recording_id. The list groups them back
 * together; the fixture's first recording is three chunks whose wrong
 * aggregates are each a different number from the right one.
 *
 * WHAT IS ASSERTED
 *
 * Content, not that a page rendered: one row per recording, the aggregates each
 * row carries, a Play link that points at the recorded page, and a segment
 * filter that actually narrows the list.
 */
const { test, expect } = require('@playwright/test');
const { FIXTURE, login } = require('./fixtures');
const {
    filterForm, pillButton, openFilterForm, fillFilter, offeredDimensions, requeriedBy,
} = require('./filter-pills');

const DS = FIXTURE.domstreams;

/**
 * The report, with more on the URL, and optionally a segment (dimension
 * filter parts) applied as the pills apply one: the rows asked for again,
 * the filters in the request's JSON body. No URL carries a filter.
 */
async function openDomstreams(page, filters, extra = '') {
    await page.goto(
        `?owa_do=base.report&owa_reportId=domstreams`
        + `&owa_siteId=${FIXTURE.siteId}`
        + `&owa_period=last_thirty_days`
        + extra,
        { waitUntil: 'networkidle' }
    );

    if (filters && filters.length) {
        await requeriedBy(page, () => page.evaluate(
            (parts) => window.OWA.items.domstreamConstraints.apply(parts), filters));
    }
}

/** The grid's data rows, once it has drawn. */
function rows(page) {
    return page.locator('#domstreams-grid tr.owa_gridRow');
}

/**
 * The row for one recording, found by the page it was recorded on.
 *
 * Matched on the WHOLE cell, not as a substring. One of the fixture's
 * recordings is on `/`, whose URL is a prefix of the other's `/pricing` -- a
 * substring match finds both, and the filter tests below would then pass with
 * the filter doing nothing.
 */
function rowFor(page, path) {
    const url = FIXTURE.siteDomain + path;
    const exact = new RegExp('^\\s*' + url.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '\\s*$');

    return rows(page).filter({ has: page.locator('td').filter({ hasText: exact }) });
}

/** One of a row's cells, by column name. */
function cell(row, name) {
    return row.locator(`td[data-column="${name}"]`);
}

test.describe('reporting: domstreams', () => {

    test.beforeEach(async ({ page }) => {
        await login(page);
    });

    test('lists one row per recording, not one per stored chunk', async ({ page }) => {
        await openDomstreams(page);
        await page.waitForSelector('#domstreams-grid tr.owa_gridRow', { timeout: 20_000 });

        // Four chunks are stored: three of one recording and one of the other.
        await expect(rows(page)).toHaveCount(DS.recordings);
    });

    test('a multi-chunk recording reports its whole length', async ({ page }) => {
        await openDomstreams(page);
        await page.waitForSelector('#domstreams-grid tr.owa_gridRow', { timeout: 20_000 });

        const row = rowFor(page, DS.a.page);

        await expect(row).toHaveCount(1);
        await expect(cell(row, 'length')).toHaveText(DS.a.lengthLabel);

        for (const wrong of DS.a.wrongLengthLabels) {
            await expect(row).not.toContainText(wrong);
        }
    });

    test('a recording sums its chunks\' events, clicks and key presses', async ({ page }) => {
        await openDomstreams(page);
        await page.waitForSelector('#domstreams-grid tr.owa_gridRow', { timeout: 20_000 });

        const row = rowFor(page, DS.a.page);

        await expect(cell(row, 'samples')).toHaveText(String(DS.a.events));
        await expect(cell(row, 'clicks')).toHaveText(String(DS.a.clicks));
        await expect(cell(row, 'keypresses')).toHaveText(String(DS.a.keypresses));
    });

    test('a single-chunk recording is listed too', async ({ page }) => {
        await openDomstreams(page);
        await page.waitForSelector('#domstreams-grid tr.owa_gridRow', { timeout: 20_000 });

        const row = rowFor(page, DS.b.page);

        await expect(cell(row, 'length')).toHaveText(DS.b.lengthLabel);
        await expect(cell(row, 'samples')).toHaveText(String(DS.b.events));
    });

    /**
     * Play goes to the player launcher on OWA's own origin, which mints the
     * player's token when Play is chosen and redirects to the RECORDED page
     * with the player's parameters on the fragment. That is how the overlay
     * reaches the tracker running on that page.
     */
    test('each recording has a play link that opens the recorded page', async ({ page }) => {
        await openDomstreams(page);
        await page.waitForSelector('#domstreams-grid tr.owa_gridRow', { timeout: 20_000 });

        const play = rowFor(page, DS.a.page).locator('a.owa_overlayLink');

        await expect(play).toHaveCount(1);
        await expect(play).toHaveText('Play');

        const href = await play.getAttribute('href');

        expect(href).toContain('domstream.playerLauncher');
        expect(href).not.toContain('overlayToken');

        const launched = await page.request.get(href, { maxRedirects: 0 });
        const location = launched.headers()['location'] || '';

        expect(launched.status()).toBe(302);
        expect(location).toContain(FIXTURE.siteDomain + DS.a.page);
        expect(location).toContain('#owa_overlay.');

        // The window is sized to the viewport the recording was made in,
        // because the replay positions events against that geometry.
        await expect(play).toHaveAttribute('data-width', /^[1-9][0-9]*$/);
        await expect(play).toHaveAttribute('data-height', /^[1-9][0-9]*$/);
    });

    test.describe('the segment filter', () => {

        test('narrows the list to the visits it selects', async ({ page }) => {
            await openDomstreams(page, [{ dimension: 'sessionMedium', value: DS.a.medium }]);
            await page.waitForSelector('#domstreams-grid tr.owa_gridRow', { timeout: 20_000 });

            await expect(rows(page)).toHaveCount(1);
            await expect(rowFor(page, DS.a.page)).toHaveCount(1);
            await expect(rowFor(page, DS.b.page)).toHaveCount(0);
        });

        /**
         * The other medium selects the other recording. Asserted because a
         * filter that always returned the first row would pass the test above.
         */
        test('a different segment selects a different recording', async ({ page }) => {
            await openDomstreams(page, [{ dimension: 'sessionMedium', value: DS.b.medium }]);
            await page.waitForSelector('#domstreams-grid tr.owa_gridRow', { timeout: 20_000 });

            await expect(rows(page)).toHaveCount(1);
            await expect(rowFor(page, DS.b.page)).toHaveCount(1);
        });

        /**
         * A refused constraint SAYS SO. An empty list with no explanation reads
         * as "nothing was recorded", which is a different claim.
         */
        test('says so when the constraint names nothing real', async ({ page }) => {
            await openDomstreams(page, [{ dimension: 'notADimension', value: 'x' }]);

            await expect(page.locator('.notice')).toContainText('notADimension');
            await expect(rows(page)).toHaveCount(0);
        });

        /**
         * The pills offer what the reporting stack offers, MINUS time: a date
         * in the segment picks everyone active that day and then lists their
         * recordings across the whole period. The Profile is offered, because
         * the list is of the Property.
         */
        test('offers the Profile but no time dimensions', async ({ page }) => {
            await openDomstreams(page);

            const { names, groups } = await offeredDimensions(page);

            for (const excluded of ['date', 'day', 'month', 'year']) {
                expect(names).not.toContain(excluded);
            }

            expect(groups).not.toContain('time');
            expect(names).toContain('siteId');

            // ...and it is not passing because the list is empty.
            expect(names).toContain('sessionMedium');
        });

        /**
         * A filter added in the pills asks for the list again with it as the
         * segment, from its first page; its X takes it off again.
         */
        test('a filter added with the pills narrows the list, and its X removes it', async ({ page }) => {
            // A page past the last: the new filter starts the list again.
            await openDomstreams(page, [], '&page=2');
            await expect(rows(page)).toHaveCount(0);

            await openFilterForm(page);
            await fillFilter(page, { dimension: 'sessionMedium', condition: 'is', value: DS.a.medium });

            const added = await requeriedBy(page,
                () => filterForm(page).getByRole('button', { name: 'Add filter' }).click());

            expect(added.dimensionFilters).toEqual([{ dimension: 'sessionMedium', value: DS.a.medium }]);
            expect(added.page).toBeUndefined();
            expect(new URL(page.url()).searchParams.has('owa_dimensionFilters')).toBe(false);

            await expect(rows(page)).toHaveCount(1);
            await expect(rowFor(page, DS.a.page)).toHaveCount(1);

            const removed = await requeriedBy(page,
                () => pillButton(page, 'Remove', `Medium is ${DS.a.medium}`).click());

            expect(removed.dimensionFilters).toEqual([]);
            await expect(rows(page)).toHaveCount(DS.recordings);
        });

        /** A pill is changed in place, and the list follows it. */
        test('a pill changed in place selects the other recording', async ({ page }) => {
            await openDomstreams(page, [{ dimension: 'sessionMedium', value: DS.a.medium }]);

            await pillButton(page, 'Change', `Medium is ${DS.a.medium}`).click();
            await fillFilter(page, { condition: 'is not' });

            const changed = await requeriedBy(page,
                () => filterForm(page).getByRole('button', { name: 'Update filter' }).click());

            expect(changed.dimensionFilters).toEqual([{ dimension: 'sessionMedium', operator: '!=', value: DS.a.medium }]);
            await expect(rowFor(page, DS.a.page)).toHaveCount(0);
            await expect(rowFor(page, DS.b.page)).toHaveCount(1);
        });
    });

    /**
     * The grid's own explorer controls are off: a secondary dimension and its
     * Filter both re-query the result set's URL, and these rows came from a
     * query this report ran itself, so those controls would offer choices that
     * cannot do anything.
     */
    test('the grid offers no explorer controls of its own', async ({ page }) => {
        await openDomstreams(page);
        await page.waitForSelector('#domstreams-grid tr.owa_gridRow', { timeout: 20_000 });

        await expect(page.locator('#domstreams-grid .owa_gridFilterButton')).toHaveCount(0);
        await expect(page.locator('#domstreams-grid .owa_gridDimButton')).toHaveCount(0);
    });
});
