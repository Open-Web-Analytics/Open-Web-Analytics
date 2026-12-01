<?php

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/RestControllerTestCase.php';
require_once __DIR__ . '/AjaxRequestTrait.php';

use OWA\Module\Base\Controller\ReportQueryAjax;

/**
 * A report query (Controller\Traits\ReportQuery), through base.reportQueryAjax:
 * its parameters, its refusals, filters as parts, and the result set with
 * its comparison. POST base/v2/reports is the same trait
 * (ReportQueryParityTest).
 */
final class ReportQueryTest extends RestControllerTestCase
{
    use AjaxRequestTrait;

    /**
     * The query answered, as the browser gets it: status, json ({ data,
     * error }), data (the result set), error, raw (the body).
     */
    private function ask(array $params, string $class = ReportQueryAjax::class): array
    {
        $this->signedInBy(\OWA\Core\CoreAPI::getCurrentUser()->isAuthenticated() ? 'cookies' : null);

        $r = $this->ajax(new $class($params + ['do' => 'base.reportQueryAjax', 'nonce' => self::nonceFor('base.reportQueryAjax')]));

        return [
            'status' => $r['status'],
            'json'   => $r['json'],
            'data'   => $r['json']['data'] ?? null,
            'error'  => $r['json']['error'] ?? null,
            'raw'    => (string) json_encode($r['json']),
        ];
    }

    public function testASignedOutRequestIsRefused(): void
    {
        $resp = $this->ask(['metrics' => [ 'pageViews' ], 'period' => 'today']);

        $this->assertSame(401, $resp['status']);
        $this->assertNull($resp['data']);
    }

    public function testResultSetQueryRequiresMetrics(): void
    {
        $this->authenticateAs('admin');

        $resp = $this->ask(['period' => 'today', 'siteId' => $this->profile(false)]);

        $this->assertSame(400, $resp['status']);
        $this->assertStringContainsString('metrics=', $resp['error']);
    }

    /**
     * A Profile of its own, and optionally a cube for its Property.
     *
     * A query names its Profile -- one naming neither propertyId nor siteId
     * is refused -- and whether it can be answered depends on that Profile's
     * Property having a cube. So each test names the Profile it means and says
     * whether its cube exists, rather than relying on whatever an earlier test
     * left behind.
     */
    private function profile(bool $with_cube): string
    {
        $site     = $this->makeSite($with_cube ? 'cubed' : 'uncubed');
        $property = \OWA\Module\Base\Classes\Cube\Cubes::propertyIdForSite($site['site_id']);

        if ($with_cube) {
            $this->assertTrue(\OWA\Module\Base\Classes\Cube\Cubes::create($property));
            $this->cubes[] = $property;
        }

        \OWA\Module\Base\Classes\Cube\Cubes::forgetExistence();

        return $site['site_id'];
    }

    /** @var string[] Properties whose cubes this test created */
    private array $cubes = [];

    protected function tearDown(): void
    {
        foreach ($this->cubes as $property) {
            foreach (['', '_rebuild', '_computed', '_lists'] as $suffix) {
                \OWA\Core\CoreAPI::dbSingleton()->query(sprintf('DROP TABLE IF EXISTS %s%s',
                    \OWA\Module\Base\Classes\Cube\Cubes::tableFor($property), $suffix));
            }
        }

        $this->cubes = [];
        \OWA\Module\Base\Classes\Cube\Cubes::forgetExistence();
        $this->signedInBy(null);

        parent::tearDown();
    }

    public function testResultSetQueryReturnsResults(): void
    {
        $this->authenticateAs('admin');

        $resp = $this->ask(['metrics' => [ 'pageViews' ], 'period' => 'today', 'siteId' => $this->profile(true)]);

        $this->assertSame(200, $resp['status'], $resp['raw']);
        $this->assertSame(['data', 'error'], array_keys($resp['json']));
        $this->assertNull($resp['error']);
        $this->assertIsArray($resp['data']['aggregates']);
    }

    /**
     * A Profile whose Property has no cube yet is answered 409 with the
     * reason, not 200 with no rows -- which is how a real zero looks.
     */
    public function testAQueryBeforeTheFirstBuildIsNotReady(): void
    {
        $this->authenticateAs('admin');

        $resp = $this->ask(['metrics' => [ 'pageViews' ], 'period' => 'today', 'siteId' => $this->profile(false)]
        );

        $this->assertSame(409, $resp['status']);
        $this->assertSame('Reporting for this Property is not ready yet.', $resp['error']);
        $this->assertNotEmpty($resp['data']['notReady'] ?? null,
            'the response says why there is nothing to answer');
    }

    /** A statement the database refuses or times out answers 503 with the reason, not 200 with rows that read as zeros. */
    public function testARefusedQueryIs503NotZeros(): void
    {
        $this->authenticateAs('admin');

        $resp = $this->ask(['metrics' => [ 'pageViews' ], 'period' => 'today', 'siteId' => $this->profile(true)],
            ReportQueryWithARefusedStatement::class);

        $this->assertSame(503, $resp['status']);
        $this->assertSame($resp['data']['unavailable'], $resp['error']);
        $this->assertNotEmpty($resp['data']['unavailable'] ?? null, 'the response says why');
        $this->assertEmpty($resp['data']['resultsRows'] ?? [], 'and carries no rows');
    }

    /**
     * A request naming neither propertyId nor siteId is refused: no
     * Property is inferred, and the last-Property cookie is not read.
     */
    public function testAQueryNamingNoPropertyIsRefused(): void
    {
        $this->authenticateAs('admin');

        $resp = $this->ask(['metrics' => [ 'pageViews' ], 'period' => 'today']
        );

        $this->assertSame(422, $resp['status'], $resp['raw']);
        $this->assertStringContainsString('Name the Property with propertyId', $resp['raw']);
    }

    public function testInvalidPeriodIsRejected(): void
    {
        $this->authenticateAs('admin');

        $resp = $this->ask(['metrics' => [ 'pageViews' ], 'period' => 'not-a-real-period-' . $this->tok, 'siteId' => $this->profile(false)]
        );

        $this->assertSame(400, $resp['status'],
            'An unknown period is not one of the period parameter\'s options.');
        $this->assertStringContainsString('period=not-a-real-period-', $resp['raw']);
    }

    /**
     * REST refuses an unusable range for the same reasons the web does, using
     * the same rule -- the two had already drifted once on what a period is.
     *
     * @dataProvider unusableRestRangeProvider
     */
    public function testUnusableDateRangeIsRejected( array $params, int $status ): void
    {
        $this->authenticateAs('admin');

        $resp = $this->ask(array_merge( ['metrics' => [ 'pageViews' ], 'siteId' => $this->profile(false)], $params )
        );

        $this->assertSame($status, $resp['status'],
            'an unusable range should be refused: ' . json_encode( $params ) );
    }

    /** An inverted range is refused by endDate's declaration (400); half a range by DateRange (422). */
    public static function unusableRestRangeProvider(): array
    {
        return [
            'end date alone'   => [ ['endDate' => '20260810'], 422 ],
            'start date alone' => [ ['startDate' => '20260801'], 422 ],
            'inverted range'   => [ ['startDate' => '20260810', 'endDate' => '20260801'], 400 ],
            'no bounds'        => [ ['period' => 'date_range'], 422 ],
        ];
    }

    /** The refusal in the JSON quotes the value as sent, not HTML-escaped. */
    public function testARefusedDateIsQuotedAsSent(): void
    {
        $this->authenticateAs('admin');

        $resp = $this->ask(['metrics' => [ 'pageViews' ], 'siteId' => $this->profile(false), 'startDate' => 'a"b', 'endDate' => '20260810']
        );

        $this->assertSame(400, $resp['status']);

        $messages = [];
        array_walk_recursive($resp['json'], static function ($v) use (&$messages) {
            if (is_string($v)) {
                $messages[] = $v;
            }
        });

        $this->assertContains('startDate=a"b: Not a date. Dates are yyyymmdd.', $messages);
    }

    /**
     * A well-formed range is still served, so the guard above has not simply
     * closed the endpoint to date ranges.
     */
    public function testAnOrderedDateRangeIsStillServed(): void
    {
        $this->authenticateAs('admin');

        $resp = $this->ask(['metrics' => [ 'pageViews' ], 'startDate' => '20260801', 'endDate' => '20260810', 'siteId' => $this->profile(true)]
        );

        $this->assertNotSame(422, $resp['status'],
            'an ordered range must still be accepted' );
    }

    /**
     * A parameter it does not declare is refused, not ignored: v1's
     * constraints string among them.
     */
    public function testAParameterItDoesNotTakeIsRefused(): void
    {
        $this->authenticateAs('admin');
        $site = $this->profile(false);

        foreach (['constraints' => 'pagePath==/a', 'report_name' => 'visit', 'format' => 'json'] as $name => $value) {
            $resp = $this->ask(['metrics' => [ 'pageViews' ], 'siteId' => $site, $name => $value]);

            $this->assertSame(400, $resp['status'], $name);
            $this->assertStringContainsString("$name is not a parameter of this route", $resp['error']);
        }
    }

    /** Filters are lists of objects with their own keys; anything else is refused (400). */
    public function testFiltersOfAnotherShapeAreRefused(): void
    {
        $this->authenticateAs('admin');
        $site = $this->profile(false);

        foreach ([
            ['dimensionFilters' => 'pagePath==/a'],
            ['dimensionFilters' => ['dimension' => 'pagePath', 'value' => '/a']],
            ['dimensionFilters' => [['dimension' => 'pagePath', 'value' => ['/a']]]],
            ['dimensionFilters' => [['name' => 'pagePath', 'value' => '/a']]],
            ['metricFilters' => [['dimension' => 'pageViews', 'operator' => '>', 'value' => '1']]],
        ] as $filters) {
            $resp = $this->ask(['metrics' => [ 'pageViews' ], 'siteId' => $site] + $filters);

            $this->assertSame(400, $resp['status'], json_encode($filters));
        }
    }

    /**
     * A filter's shape is the one check's (QueryShapeTest has the cases),
     * refused as the parameter's form (400); a dimension filter naming a
     * metric, or a metric filter naming something else, is refused by the
     * query (422).
     */
    public function testAFilterNamesItsKindWithAnOperatorAndAValue(): void
    {
        $this->authenticateAs('admin');
        $site = $this->profile(true);

        $resp = $this->ask(['metrics' => [ 'pageViews' ], 'siteId' => $site,
            'dimensionFilters' => [['dimension' => 'pagePath', 'operator' => '~~', 'value' => '/a']]]);

        $this->assertSame(400, $resp['status']);
        $this->assertStringContainsString('dimensionFilters: ~~ is not an operator a dimension filter takes.', (string) $resp['error']);

        foreach ([
            'pageViews is a metric: filter it in metricFilters.' => ['dimensionFilters' => [['dimension' => 'pageViews', 'operator' => '>', 'value' => '1']]],
            'pagePath is not a metric.'                          => ['metricFilters' => [['metric' => 'pagePath', 'value' => '/a']]],
        ] as $message => $filters) {
            $resp = $this->ask(['metrics' => [ 'pageViews' ], 'siteId' => $site] + $filters);

            $this->assertSame(422, $resp['status'], $message);
            $this->assertStringContainsString($message, (string) $resp['error']);
        }
    }

    /**
     * Filters are parts: a dimension filter keeps the rows it matches, an
     * empty test needs no value, and a metric filter keeps the groups whose
     * count matches. The result set's query carries them as given.
     */
    public function testFiltersAreParts(): void
    {
        $this->authenticateAs('admin');

        $site = $this->profile(true);
        $day  = date('Ymd');

        $this->seedPageViews($site, [[$day, '/a', 3], [$day, '/b', 1], [$day, '/b,c', 2], [$day, null, 4]]);

        $paths = function (array $filters) use ($site): array {
            $resp = $this->ask(['metrics' => [ 'pageViews' ], 'dimensions' => [ 'pagePath' ], 'sort' => [ [ 'name' => 'pagePath' ] ],
                'period' => 'today', 'siteId' => $site] + $filters);

            $this->assertSame(200, $resp['status'], $resp['raw']);

            return array_map(fn ($r) => [$r['pagePath']['value'], (int) $r['pageViews']['value']], $resp['data']['resultsRows']);
        };

        $this->assertSame([['/b,c', 2]], $paths(['dimensionFilters' => [['dimension' => 'pagePath', 'value' => '/b,c']]]));
        $this->assertSame([['/a', 3], ['/b', 1]], $paths(['dimensionFilters' => [
            ['dimension' => 'pagePath', 'operator' => '!=', 'value' => '/b,c'], ['dimension' => 'pagePath', 'operator' => 'notEmpty']]]));
        $this->assertSame([[null, 4]], $paths(['dimensionFilters' => [['dimension' => 'pagePath', 'operator' => 'empty']]]));
        $this->assertSame([[null, 4], ['/a', 3]], $paths(['metricFilters' => [['metric' => 'pageViews', 'operator' => '>', 'value' => '2']]]));

        $filters = ['dimensionFilters' => [['dimension' => 'pagePath', 'operator' => '=@', 'value' => '/b']],
                    'metricFilters'    => [['metric' => 'pageViews', 'operator' => '>=', 'value' => '2']]];
        $resp    = $this->ask(['metrics' => [ 'pageViews' ], 'dimensions' => [ 'pagePath' ], 'period' => 'today', 'siteId' => $site] + $filters);

        $this->assertSame(['/b,c'], array_map(fn ($r) => $r['pagePath']['value'], $resp['data']['resultsRows']));
        $this->assertSame($filters['dimensionFilters'], $resp['data']['query']['dimensionFilters']);
        $this->assertSame($filters['metricFilters'], $resp['data']['query']['metricFilters']);
        $this->assertArrayNotHasKey('constraints', $resp['data']['query']);
        $this->assertArrayNotHasKey('self', $resp['data'], 'a query, not a link');
    }

    /** Page views written straight into a Profile's cube: [ yyyymmdd, path, count ]. */
    private function seedPageViews(string $siteId, array $rows): void
    {
        $this->seedEvents($siteId, array_map(fn ($r) => [$r[0], $r[1], $r[2], 'page_view'], $rows));
    }

    /** Events written straight into a Profile's cube: [ yyyymmdd, path (or null), count, event_type ]. */
    private function seedEvents(string $siteId, array $rows): void
    {
        $property = \OWA\Module\Base\Classes\Cube\Cubes::propertyIdForSite($siteId);

        foreach ($rows as [$day, $path, $count, $type]) {
            for ($n = 0; $n < $count; $n++) {
                $id = ++$this->seeded;
                $event = \OWA\Module\Base\Classes\Cube\Cubes::entityFor($property);
                $event->setProperties([
                    'id'         => $id,
                    'event_type' => $type,
                    'site_id'    => $siteId,
                    'visitor_id' => 7000 + $id,
                    'session_id' => 8000 + $id,
                    'ts'         => strtotime($day . ' 12:00:00') * 1000000 + $id,
                    'yyyymmdd'   => (int) $day,
                    'page_path'  => $path,
                ]);
                $this->assertTrue((bool) $event->create(), 'seeding the cube failed');
            }
        }
    }

    /** @var int the last event id seeded */
    private int $seeded = 990000;

    /**
     * compare puts the comparison period's numbers beside the period's: in
     * the aggregates, and on each row matched by its dimension values. /c --
     * the comparison's own top page, which the period does not have -- is not
     * what /a is compared with; it is counted as a row after the period's two.
     */
    public function testAComparisonIsAnsweredBesideThePeriod(): void
    {
        $this->authenticateAs('admin');

        $site = $this->profile(true);
        $day  = date('Ymd');
        $week = date('Ymd', strtotime('-7 days'));

        $this->seedPageViews($site, [
            [$day, '/a', 3], [$day, '/b', 1],
            [$week, '/a', 1], [$week, '/b', 2], [$week, '/c', 5],
        ]);

        $resp = $this->ask(['metrics' => [ 'pageViews' ], 'dimensions' => [ 'pagePath' ], 'sort' => [ [ 'name' => 'pageViews', 'descending' => true ] ], 'resultsPerPage' => 1,
             'period' => 'date_range', 'startDate' => $day, 'endDate' => $day,
             'compare' => 'previous_period_dow', 'siteId' => $site]
        );

        $this->assertSame(200, $resp['status'], $resp['raw']);

        $data = $resp['data'];

        $this->assertSame(['previous_period_dow', $week, $week],
            [$data['compare']['compare'], $data['compare']['startDate'], $data['compare']['endDate']]);

        $total = $data['aggregates']['pageViews'];
        $this->assertSame([4, 8], [(int) $total['value'], (int) $total['compare_value']]);
        $this->assertEqualsWithDelta(-0.5, $total['change'], 1e-9);

        $this->assertCount(1, $data['resultsRows']);
        $a = $data['resultsRows'][0];
        $this->assertSame('/a', $a['pagePath']['value']);
        $this->assertSame([3, 1], [(int) $a['pageViews']['value'], (int) $a['pageViews']['compare_value']]);
        $this->assertEqualsWithDelta(2.0, $a['pageViews']['change'], 1e-9);
        $this->assertSame(3, (int) $data['totalRows'], '/a and /b, and /c only the comparison has');
    }

    public function testATrendIsComparedDayForDay(): void
    {
        $this->authenticateAs('admin');

        $site = $this->profile(true);
        $d = fn (int $ago) => date('Ymd', strtotime("-$ago days"));

        // The last two days against the two before them.
        $this->seedPageViews($site, [
            [$d(1), '/a', 2], [$d(0), '/a', 6],
            [$d(3), '/a', 1], [$d(2), '/a', 3],
        ]);

        $resp = $this->ask(['metrics' => [ 'pageViews' ], 'dimensions' => [ 'date' ], 'sort' => [ [ 'name' => 'date' ] ],
             'period' => 'date_range', 'startDate' => $d(1), 'endDate' => $d(0),
             'compare' => 'previous_period', 'siteId' => $site]
        );

        $this->assertSame(200, $resp['status'], $resp['raw']);

        $this->assertSame([[2, 1], [6, 3]], array_map(
            fn ($r) => [(int) $r['pageViews']['value'], (int) $r['pageViews']['compare_value']],
            $resp['data']['resultsRows']));

        // A refetch of the result set's own query is still compared.
        $this->assertSame('previous_period', $resp['data']['query']['compare'] ?? null);
        // The dates stand for date_range, as on a v1 link.
        $this->assertSame(['metrics', 'dimensions', 'sort', 'startDate', 'endDate', 'compare', 'siteId', 'page', 'resultsPerPage'],
            array_values(array_intersect(['metrics', 'dimensions', 'sort', 'period', 'startDate', 'endDate', 'compare', 'siteId', 'page', 'resultsPerPage'],
                array_keys($resp['data']['query']))));
    }

    /**
     * A trend with nothing in the period still carries the comparison's rows:
     * they are a line of their own. This week on a Sunday with no visits yet
     * still draws last week.
     */
    public function testAnEmptyTrendStillCarriesTheComparisonsRows(): void
    {
        $this->authenticateAs('admin');

        $site = $this->profile(true);
        $d = fn (int $ago) => date('Ymd', strtotime("-$ago days"));

        $this->seedPageViews($site, [[$d(7), '/a', 2], [$d(5), '/a', 4]]);

        $resp = $this->ask(['metrics' => [ 'pageViews' ], 'dimensions' => [ 'date' ], 'sort' => [ [ 'name' => 'date' ] ],
             'period' => 'date_range', 'startDate' => $d(0), 'endDate' => $d(0),
             'compare' => 'date_range', 'compareStartDate' => $d(7), 'compareEndDate' => $d(1), 'siteId' => $site]
        );

        $this->assertSame(200, $resp['status'], $resp['raw']);
        $this->assertSame([], $resp['data']['resultsRows'] ?? []);

        // Moved onto the period's days: the comparison's 1st and 3rd.
        $this->assertSame([[$d(0), $d(7), 2], [date('Ymd', strtotime('+2 days')), $d(5), 4]], array_map(
            fn ($r) => [(string) $r['date']['value'], (string) $r['date']['compare_period_value'], (int) $r['pageViews']['value']],
            $resp['data']['compare']['rows'] ?? []));
        $this->assertSame(6, (int) $resp['data']['aggregates']['pageViews']['compare_value']);
    }

    public function testNoComparisonLeavesTheResultAsItWas(): void
    {
        $this->authenticateAs('admin');

        $resp = $this->ask(['metrics' => [ 'pageViews' ], 'period' => 'today', 'siteId' => $this->profile(true)]
        );

        $this->assertSame(200, $resp['status']);
        $this->assertNull($resp['data']['compare']);
        $this->assertArrayNotHasKey('compare_value', $resp['data']['aggregates']['pageViews'] ?? []);
    }

    public function testAnUnknownComparisonIsRefused(): void
    {
        $this->authenticateAs('admin');

        $resp = $this->ask(['metrics' => [ 'pageViews' ], 'period' => 'today', 'compare' => 'same_month_last_year', 'siteId' => $this->profile(true)]
        );

        $this->assertSame(400, $resp['status']);
        $this->assertStringContainsString('compare=same_month_last_year', $resp['raw']);
    }

    /**
     * rowValues restricts a query to the rows a grid is showing: a trend by
     * date and page, of /a and /b only, with the comparison's rows for both.
     * A page path may contain a comma: the values are a list.
     */
    public function testRowValuesRestrictATrendToTheGridsRows(): void
    {
        $this->authenticateAs('admin');

        $site = $this->profile(true);
        $day  = date('Ymd');
        $week = date('Ymd', strtotime('-7 days'));

        $this->seedPageViews($site, [
            [$day, '/a', 3], [$day, '/b,c', 1], [$day, '/z', 9],
            [$week, '/a', 1], [$week, '/z', 4],
        ]);

        $resp = $this->ask(['metrics' => [ 'pageViews' ], 'dimensions' => [ 'date', 'pagePath' ], 'sort' => [ [ 'name' => 'date' ] ], 'resultsPerPage' => 100,
             'period' => 'date_range', 'startDate' => $day, 'endDate' => $day,
             'compare' => 'previous_period_dow', 'siteId' => $site,
             'rowValues' => ['pagePath' => ['/a', '/b,c']]]
        );

        $this->assertSame(200, $resp['status'], $resp['raw']);

        $paths = array_map(fn ($r) => $r['pagePath']['value'], $resp['data']['resultsRows']);
        sort($paths);
        $this->assertSame(['/a', '/b,c'], $paths);

        $compared = array_map(fn ($r) => [$r['date']['value'], $r['pagePath']['value'], (int) $r['pageViews']['value']],
            $resp['data']['compare']['rows']);
        $this->assertSame([[$day, '/a', 1]], $compared, 'the comparison is of the same rows, on the period\'s dates');
    }

    public function testRowValuesNamingAnotherDimensionAreRefused(): void
    {
        $this->authenticateAs('admin');

        $resp = $this->ask(['metrics' => [ 'pageViews' ], 'dimensions' => [ 'date' ], 'period' => 'today', 'siteId' => $this->profile(true),
             'rowValues' => ['pagePath' => ['/a']]]
        );

        $this->assertSame(422, $resp['status']);
    }

    /** A compared grid of page views by $dimensions: today against seven days ago. */
    private function comparedGrid(string $site, array $params = []): array
    {
        $day  = date('Ymd');

        $resp = $this->ask($params + ['metrics' => [ 'pageViews' ], 'dimensions' => [ 'pagePath' ], 'sort' => [ [ 'name' => 'pageViews', 'descending' => true ] ], 'resultsPerPage' => 10,
             'period' => 'date_range', 'startDate' => $day, 'endDate' => $day,
             'compare' => 'previous_period_dow', 'siteId' => $site]
        );

        $this->assertSame(200, $resp['status'], $resp['raw']);

        return $resp['data'];
    }

    /** Each row as [ its dimension values..., metric value, compare value ] of $metric. */
    private static function compared(array $data, string $metric = 'pageViews', array $dims = ['pagePath']): array
    {
        return array_map(function ($r) use ($metric, $dims) {
            $out = [];
            foreach ($dims as $d) {
                $out[] = $r[$d]['value'];
            }
            $out[] = $r[$metric]['value'] === null ? null : (int) $r[$metric]['value'];
            $out[] = $r[$metric]['compare_value'] === null ? null : (int) $r[$metric]['compare_value'];
            return $out;
        }, $data['resultsRows']);
    }

    /**
     * A grid lists the rows of both periods: the period's own first, then the
     * groups only the comparison has, by the sort over its numbers. In those
     * every metric is 0 and changed by -100%, a distinct count too.
     */
    public function testAComparedGridAddsTheRowsOnlyTheComparisonHas(): void
    {
        $this->authenticateAs('admin');

        $site = $this->profile(true);
        $day  = date('Ymd');
        $week = date('Ymd', strtotime('-7 days'));

        $this->seedPageViews($site, [
            [$day, '/a', 3], [$day, '/b', 1],
            [$week, '/a', 1], [$week, '/d', 2], [$week, '/c', 5],
        ]);

        $data = $this->comparedGrid($site, ['metrics' => [ 'pageViews', 'totalUsers' ]]);

        $this->assertSame([['/a', 3, 1], ['/b', 1, null], ['/c', 0, 5], ['/d', 0, 2]], self::compared($data));
        $this->assertCount(4, $data['resultsRows']);

        $c = $data['resultsRows'][2];
        $this->assertSame('0', (string) $c['pageViews']['formatted_value']);
        $this->assertEqualsWithDelta(-1.0, $c['pageViews']['change'], 1e-9);
        $this->assertSame([0, '0', 5], [$c['totalUsers']['value'], (string) $c['totalUsers']['formatted_value'],
            (int) $c['totalUsers']['compare_value']]);
        $this->assertEqualsWithDelta(-1.0, $c['totalUsers']['change'], 1e-9);

        // The totals are the periods' own.
        $this->assertSame([4, 8], [(int) $data['aggregates']['pageViews']['value'], (int) $data['aggregates']['pageViews']['compare_value']]);

        // Sorted by the path, the comparison's rows by the path too.
        $this->assertSame(['/a', '/b', '/c', '/d'], array_map(fn ($r) => $r['pagePath']['value'],
            $this->comparedGrid($site, ['sort' => [ [ 'name' => 'pagePath' ] ]])['resultsRows']));
        $this->assertSame(['/b', '/a', '/d', '/c'], array_map(fn ($r) => $r['pagePath']['value'],
            $this->comparedGrid($site, ['sort' => [ [ 'name' => 'pagePath', 'descending' => true ] ]])['resultsRows']));
    }

    /**
     * The comparison's rows page on from the period's: a page that runs past
     * the period's rows is filled from them, and a page after it is theirs
     * alone, from the right one. The total counts both.
     */
    public function testTheComparisonsRowsPageOnFromThePeriods(): void
    {
        $this->authenticateAs('admin');

        $site = $this->profile(true);
        $day  = date('Ymd');
        $week = date('Ymd', strtotime('-7 days'));

        $this->seedPageViews($site, [
            [$day, '/a', 5], [$day, '/b', 4], [$day, '/c', 3],
            [$week, '/b', 1], [$week, '/x', 9], [$week, '/y', 8], [$week, '/z', 7],
        ]);

        $page = function (int $n) use ($site): array {
            $data = $this->comparedGrid($site, ['resultsPerPage' => 2, 'page' => $n]);
            return [self::compared($data), (int) $data['totalRows'], (bool) $data['more']];
        };

        $this->assertSame([[['/a', 5, null], ['/b', 4, 1]], 6, true], $page(1));
        $this->assertSame([[['/c', 3, null], ['/x', 0, 9]], 6, true], $page(2));
        $this->assertSame([[['/y', 0, 8], ['/z', 0, 7]], 6, false], $page(3));
        $this->assertSame([[], 6, false], $page(4));

        // A card's Show more: page 1, more rows.
        $this->assertSame(['/a', '/b', '/c', '/x', '/y'], array_map(fn ($r) => $r['pagePath']['value'],
            $this->comparedGrid($site, ['resultsPerPage' => 5])['resultsRows']));
    }

    /**
     * A page is read with one row past it, and the total counted apart, up to
     * ten pages past the page: beyond that a lower bound (totalCapped).
     */
    public function testAPageReadsARowPastItAndTheTotalIsCountedApart(): void
    {
        $this->authenticateAs('admin');

        $site = $this->profile(true);
        $day  = date('Ymd');
        $this->seedPageViews($site, array_map(fn ($i) => [$day, sprintf('/p%02d', $i), 1], range(1, 25)));

        $grid = fn (int $page) => $this->ask(['metrics' => [ 'pageViews' ], 'dimensions' => [ 'pagePath' ], 'sort' => [ [ 'name' => 'pagePath' ] ], 'period' => 'today',
             'siteId' => $site, 'resultsPerPage' => 2, 'page' => $page])['data'];

        $first = $grid(1);
        $this->assertCount(2, $first['resultsRows']);
        $this->assertTrue($first['more'], 'a row past the page');
        $this->assertSame([20, true], [(int) $first['totalRows'], (bool) $first['totalCapped']],
            'counted ten pages on, and no further');

        $late = $grid(12);
        $this->assertSame([25, false], [(int) $late['totalRows'], (bool) $late['totalCapped']]);
        $this->assertSame(['/p23', '/p24'], array_map(fn ($r) => $r['pagePath']['value'], $late['resultsRows']),
            'page 12 is rows 23 and 24');

        $past = $grid(14);
        $this->assertSame([], $past['resultsRows']);
        $this->assertSame(25, (int) $past['totalRows'], 'a page past the last row counts them');
    }

    /**
     * With nothing in the period, the grid is the comparison's rows, each
     * changed to 0, and the total is 0 against the comparison's.
     */
    public function testAnEmptyPeriodListsTheComparisonsRows(): void
    {
        $this->authenticateAs('admin');

        $site = $this->profile(true);
        $week = date('Ymd', strtotime('-7 days'));

        $this->seedPageViews($site, [[$week, '/a', 2], [$week, '/b', 1]]);

        $data = $this->comparedGrid($site);

        $this->assertSame([['/a', 0, 2], ['/b', 0, 1]], self::compared($data));
        $this->assertCount(2, $data['resultsRows']);
        $this->assertSame([0, 3], [(int) $data['aggregates']['pageViews']['value'], (int) $data['aggregates']['pageViews']['compare_value']]);

        // A second page of an empty period starts where the comparison's rows do.
        $this->assertSame([['/b', 0, 1]], self::compared($this->comparedGrid($site, ['resultsPerPage' => 1, 'page' => 2])));
    }

    /**
     * A row's key is every dimension, and an unset one is a key like any
     * other: the "(not set)" row is compared with the comparison's, and a
     * group the period has under another event is not among the comparison's
     * own.
     */
    public function testUnsetValuesAndTwoDimensionsAreKeysOfTheirOwn(): void
    {
        $this->authenticateAs('admin');

        $site = $this->profile(true);
        $day  = date('Ymd');
        $week = date('Ymd', strtotime('-7 days'));

        $this->seedEvents($site, [
            [$day, null, 3, 'page_view'], [$day, '/a', 2, 'page_view'],
            [$week, null, 1, 'page_view'], [$week, '/a', 6, 'click'], [$week, '/a', 4, 'page_view'], [$week, null, 5, 'click'],
        ]);

        $data = $this->comparedGrid($site, ['metrics' => [ 'eventCount' ], 'dimensions' => [ 'pagePath', 'eventName' ], 'sort' => [ [ 'name' => 'eventCount', 'descending' => true ] ]]);

        $this->assertSame([
            [null, 'page_view', 3, 1], ['/a', 'page_view', 2, 4],
            ['/a', 'click', 0, 6], [null, 'click', 0, 5],
        ], self::compared($data, 'eventCount', ['pagePath', 'eventName']));
    }

    /**
     * A filter on a metric selects rows by the period's numbers, which the
     * comparison's own rows do not have: none are added. A filter on a
     * dimension applies to both periods.
     */
    public function testFiltersOnTheComparisonsRows(): void
    {
        $this->authenticateAs('admin');

        $site = $this->profile(true);
        $day  = date('Ymd');
        $week = date('Ymd', strtotime('-7 days'));

        $this->seedPageViews($site, [
            [$day, '/a', 3], [$day, '/b', 1],
            [$week, '/a', 1], [$week, '/c', 5], [$week, '/d', 2],
        ]);

        $this->assertSame([['/a', 3, 1], ['/b', 1, null]],
            self::compared($this->comparedGrid($site, ['metricFilters' => [['metric' => 'pageViews', 'operator' => '>=', 'value' => '1']]])));
        $this->assertSame([['/a', 3, 1], ['/b', 1, null], ['/c', 0, 5]],
            self::compared($this->comparedGrid($site, ['dimensionFilters' => [['dimension' => 'pagePath', 'operator' => '!=', 'value' => '/d']]])));
    }
}

/** The report query, with a statement the database refuses while the answer is built. */
final class ReportQueryWithARefusedStatement extends ReportQueryAjax
{
    protected function reportQueryRunner(array $values)
    {
        return new class($values) extends \OWA\Module\Base\Classes\ReportQueryRunner {

            public function getResultSet()
            {
                $rs = parent::getResultSet();
                \OWA\Core\CoreAPI::dbSingleton()->query('SELECT 1 FROM owa_no_such_table_phpunit');

                return $rs;
            }
        };
    }
}
