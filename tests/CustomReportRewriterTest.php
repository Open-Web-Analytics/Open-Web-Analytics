<?php

use PHPUnit\Framework\TestCase;
use OWA\Module\Base\Classes\Migration\CustomReportRewriter;

require_once __DIR__ . '/bootstrap_owa.php';

/**
 * A 1.14 custom report rewritten into v2's names: rename what has an equivalent, drop what has none, drop a
 * widget only when what is left cannot render, and say every time.
 */
final class CustomReportRewriterTest extends TestCase
{
    private function rewrite(array $widgets, array $report = []): array
    {
        return (new CustomReportRewriter())->rewrite(['title' => 'Weekly', 'widgets' => $widgets] + $report);
    }

    public function testNamesAreRenamedDroppedAndTheSortFollows(): void
    {
        $out = $this->rewrite([[
            'type'  => 'grid',
            'query' => ['metrics' => 'visits,pageViews,actions', 'dimensions' => 'pagePath', 'sort' => 'actions-'],
        ]]);

        $query = $out['definition']['widgets'][0]['query'];

        $this->assertSame('sessions,pageViews', $query['metrics']);
        $this->assertSame('pagePathPlusQuery', $query['dimensions']);
        $this->assertArrayNotHasKey('sort', $query, 'the sort named a dropped metric');

        $this->assertContains('widget 1: visits -> sessions', $out['changes']);
        $this->assertContains('widget 1: dropped actions, which v2 does not have', $out['changes']);
        $this->assertContains('widget 1: pagePath -> pagePathPlusQuery', $out['changes']);
    }

    public function testASortOnARenamedNameKeepsItsDirection(): void
    {
        $out = $this->rewrite([['type' => 'grid',
            'query' => ['metrics' => 'visits', 'dimensions' => 'source', 'sort' => 'visits-']]]);

        $this->assertSame('sessions-', $out['definition']['widgets'][0]['query']['sort']);
    }

    public function testAWidgetWithNoMetricLeftIsDropped(): void
    {
        $out = $this->rewrite([
            ['type' => 'grid', 'query' => ['metrics' => 'actions,uniqueActions', 'dimensions' => 'actionName']],
            ['type' => 'metric-boxes', 'query' => ['metrics' => 'visits']],
        ]);

        $this->assertCount(1, $out['definition']['widgets']);
        $this->assertSame('sessions', $out['definition']['widgets'][0]['query']['metrics']);
        $this->assertStringContainsString('widget 1 dropped', implode("\n", $out['changes']));
    }

    public function testAGridThatLostEveryDimensionIsDropped(): void
    {
        $out = $this->rewrite([['type' => 'grid', 'query' => ['metrics' => 'visits', 'dimensions' => 'exitPageUrl']]]);

        $this->assertSame([], $out['definition']['widgets']);
        $this->assertStringContainsString('collapse into a single total', implode("\n", $out['changes']));
    }

    public function testConstraintsAreRenamedTranslatedOrDroppedAndADropSaysItWidens(): void
    {
        $out = $this->rewrite([['type' => 'grid', 'query' => ['metrics' => 'visits', 'dimensions' => 'source'],
            'constraints' => 'medium==organic-search,isNewVisitor==1,actionName==signup,browserType=@Chrome']]);

        // v1's medium held its classification; v2 keeps that in the channel.
        $this->assertSame('sessionChannel==Organic Search,newVsReturning==New,browserType=@Chrome',
            $out['definition']['widgets'][0]['constraints']);
        $this->assertStringContainsString('now counts more than it did', implode("\n", $out['changes']));
    }

    /**
     * v1 wrote month as date('Ym'), the day of the week as date('D') and the day
     * of the year as date('z'), from 0: each becomes v2's name and v2's values.
     */
    public function testV1DatePartsMoveToV2sNamesAndValues(): void
    {
        $out = $this->rewrite([['type' => 'grid',
            'query' => ['metrics' => 'visits', 'dimensions' => 'month,dayofweek,dayofyear', 'sort' => 'month'],
            'constraints' => 'month==202410,dayofweek==Mon,dayofweek!=sat,dayofyear>=0,dayofyear<59']]);

        $widget = $out['definition']['widgets'][0];

        $this->assertSame('yearMonth,dayOfWeek,dayOfYear', $widget['query']['dimensions']);
        $this->assertSame('yearMonth', $widget['query']['sort']);
        $this->assertSame('yearMonth==202410,dayOfWeek==2,dayOfWeek!=7,dayOfYear>=1,dayOfYear<60',
            $widget['constraints']);

        $changes = implode("\n", $out['changes']);
        $this->assertStringContainsString('dayofweek==Mon -> dayOfWeek==2', $changes);
        $this->assertStringContainsString('dayofyear>=0 -> dayOfYear>=1', $changes);
    }

    /** A value v2 cannot translate is dropped, and the drop says the widget widens. */
    public function testAnUntranslatableDatePartValueIsDropped(): void
    {
        $out = $this->rewrite([['type' => 'grid', 'query' => ['metrics' => 'visits', 'dimensions' => 'source'],
            'constraints' => 'dayofweek==Someday,dayofweek>Mon,dayofyear==first,browserType=@Chrome']]);

        $this->assertSame('browserType=@Chrome', $out['definition']['widgets'][0]['constraints']);
        $this->assertSame(3, substr_count(implode("\n", $out['changes']), 'now counts more than it did'));
    }

    public function testARedefinedNameIsKeptAndSaidToBeRedefined(): void
    {
        $out = $this->rewrite([['type' => 'metric-boxes', 'query' => ['metrics' => 'bounceRate']]]);

        $this->assertSame('bounceRate', $out['definition']['widgets'][0]['query']['metrics']);
        $this->assertContains('widget 1: bounceRate is now the share of sessions that were not engaged', $out['changes']);
    }

    public function testChartMetricsAndTheReportMetricSetAreMapped(): void
    {
        $out = $this->rewrite(
            [['type' => 'trend', 'query' => ['metrics' => 'visits,uniqueVisitors'], 'chartMetric' => 'visits,feedReaders']],
            ['metrics' => 'visits,feedRequests']);

        $this->assertSame('sessions', $out['definition']['widgets'][0]['chartMetric']);
        $this->assertSame('sessions', $out['definition']['metrics']);
    }

    public function testALinkToAGoneReportOrFromAGoneColumnIsRemoved(): void
    {
        $out = $this->rewrite([
            ['type' => 'grid', 'query' => ['metrics' => 'visits', 'dimensions' => 'pagePath'],
             'link' => ['linkColumn' => 'pagePath', 'valueColumns' => 'pagePath',
                        'template' => ['do' => 'base.report', 'reportId' => 'action-detail', 'pagePath' => '%s']],
             'more' => ['reportId' => 'feeds']],
            ['type' => 'grid', 'query' => ['metrics' => 'visits', 'dimensions' => 'pagePath'],
             'link' => ['linkColumn' => 'pagePath', 'valueColumns' => 'pagePath',
                        'template' => ['do' => 'base.report', 'reportId' => 'document', 'pagePath' => '%s']]],
        ]);

        $this->assertArrayNotHasKey('link', $out['definition']['widgets'][0]);
        $this->assertArrayNotHasKey('more', $out['definition']['widgets'][0]);

        // Page Detail is read by pagePath; the rename to pagePathPlusQuery
        // leaves the link pointing at a report that does not read it.
        $this->assertArrayNotHasKey('link', $out['definition']['widgets'][1]);
        $this->assertStringContainsString('is not read by pagePathPlusQuery', implode("\n", $out['changes']));
    }

    /**
     * v1's pagePath carried the query string, so it becomes pagePathPlusQuery;
     * Pages groups by pagePath, every query string of a path counted as it,
     * so a full-report link to Pages no longer fits and is dropped, said so.
     */
    public function testAMoreLinkToPagesIsDroppedByTheRename(): void
    {
        $out = $this->rewrite([['type' => 'grid', 'query' => ['metrics' => 'visits', 'dimensions' => 'pagePath'],
            'more' => ['reportId' => 'pages']]]);

        $this->assertArrayNotHasKey('more', $out['definition']['widgets'][0]);
        $this->assertStringContainsString('"more" link to report "pages" is removed', implode("\n", $out['changes']));
        // As the updates after Update061 leave it: filters as parts (109), the query as lists (111).
        $later = \OWA\Module\Base\Update\Update111::toNew(
            \OWA\Module\Base\Update\Update109::toParts($out['definition']),
            static fn ($name) => \OWA\Module\Base\Classes\CustomReports::isMetric($name));

        $this->assertSame('', \OWA\Module\Base\Classes\CustomReports::validate($later), 'it renders');
    }

    public function testAWidgetWhoseDimensionsDidNotChangeKeepsItsLinks(): void
    {
        $out = $this->rewrite([['type' => 'grid', 'query' => ['metrics' => 'visits', 'dimensions' => 'browserType'],
            'more' => ['reportId' => 'browsers']]]);

        $this->assertSame('browsers', $out['definition']['widgets'][0]['more']['reportId']);
    }

    public function testAReportInV2NamesIsLeftAlone(): void
    {
        $widgets = [['type' => 'grid', 'query' => ['metrics' => 'sessions', 'dimensions' => 'sessionSource']]];

        $out = $this->rewrite($widgets);

        $this->assertSame([], $out['changes']);
        $this->assertSame($widgets, $out['definition']['widgets']);
    }

    /** A sort saved as a list is a later shape than 1.14's one string: kept as it is, without a warning. */
    public function testASortAlreadyAListIsKept(): void
    {
        $sort    = [['field' => 'sessions', 'desc' => true]];
        $widgets = [['type' => 'grid', 'query' => ['metrics' => 'sessions', 'dimensions' => 'sessionSource', 'sort' => $sort]]];

        $out = $this->rewrite($widgets);

        $this->assertSame($sort, $out['definition']['widgets'][0]['query']['sort']);
    }
}
