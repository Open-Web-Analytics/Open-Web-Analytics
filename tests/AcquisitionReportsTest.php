<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/PropertyFixtures.php';
require_once __DIR__ . '/ReportWidgetRunner.php';

use OWA\Core\MetricSets;
use OWA\Module\Base\Classes\Cube\Cubes;

/**
 * The acquisition reports' own widget queries, read from
 * modules/Base/reports/<id>.json, against a fixture cube.
 *
 * One Profile per report, so each report reads only the sessions written for
 * it. Every session has a session_start and a page_view at least, so a count
 * of rows is never a count of sessions.
 *
 * NO TWO ROWS OF A GRID ALIKE, and the largest is never first alphabetically
 * or last, so a wrong grouping, sort or constraint cannot pass by coincidence.
 * Where a report reads one of two similar columns (the attributed channel or
 * the session's own, the first channel or the attributed one), the fixture
 * gives them different values.
 */
final class AcquisitionReportsTest extends TestCase
{

    use ReportWidgetRunner;

    const PROPERTY = 7796000000000001;

    const VISITOR = 7796100000000000;
    const SESSION = 8896100000000000;

    /** One Profile per report, in this order (its owa_site id is PROPERTY * 10 + index). */
    const PROFILES = [ 'ads', 'channels', 'creative', 'keywords', 'model', 'referring', 'engines', 'sources', 'useracq' ];

    /** @var int the next event id */
    private static $event = 1;

    /** @var int the next session's offset from SESSION */
    private static $session = 0;

    public static function setUpBeforeClass(): void
    {

        if ( ! owa_test_db_available() ) {
            return;
        }

        self::dropFixture();

        $property = \OWA\Core\CoreAPI::entityFactory( 'base.property' );
        $property->setProperties( [
            'id'            => self::PROPERTY,
            'name'          => 'Acquisition reports fixture',
            'domain'        => owa_test_property_domain( self::PROPERTY ),
            'property_type' => \OWA\Module\Base\Entity\Property::TYPE_WEB,
            'creation_date' => time(),
        ] );

        if ( ! $property->create() ) {
            throw new \RuntimeException( 'seeding owa_property failed' );
        }

        foreach ( self::PROFILES as $i => $profile ) {

            $site = \OWA\Core\CoreAPI::entityFactory( 'base.site' );
            $site->setProperties( [
                'id'          => self::PROPERTY * 10 + $i,
                'site_id'     => self::site( $profile ),
                'property_id' => self::PROPERTY,
                'name'        => 'Acquisition reports fixture: ' . $profile,
                'domain'      => 'example.test',
            ] );

            if ( ! $site->create() ) {
                throw new \RuntimeException( "seeding owa_site $profile failed" );
            }
        }

        if ( ! Cubes::create( self::PROPERTY ) ) {
            throw new \RuntimeException( 'creating the fixture cube failed' );
        }

        self::seedAds();
        self::seedChannels();
        self::seedCreative();
        self::seedKeywords();
        self::seedModel();
        self::seedReferring();
        self::seedEngines();
        self::seedSources();
        self::seedUserAcquisition();
    }

    public static function tearDownAfterClass(): void
    {

        if ( ! owa_test_db_available() ) {
            return;
        }

        self::dropFixture();
    }

    protected function setUp(): void
    {

        if ( ! owa_test_db_available() ) {
            $this->markTestSkipped( 'OWA database not reachable; this reads a real cube.' );
        }
    }

    private static function site( string $profile ): string
    {

        return 'owa-acquisition-reports-' . $profile;
    }

    /**
     * Rows of one session, each carrying the session's columns, as a build
     * stamps them on every row.
     *
     * @param array $columns on every row of the session
     * @param array $events  event types, or [ type, columns of that row only ]
     */
    private static function session( string $profile, int $visitor, array $columns,
            array $events = [ 'session_start', 'page_view' ] ): void
    {

        $session = self::SESSION + self::$session++;
        $ts      = time() * 1000000;

        foreach ( $events as $event ) {

            [ $type, $own ] = is_array( $event ) ? $event : [ $event, [] ];

            $row = Cubes::entityFor( self::PROPERTY );

            $row->setProperties( $own + $columns + [
                'id'             => self::$event,
                'event_type'     => $type,
                'site_id'        => self::site( $profile ),
                'visitor_id'     => self::VISITOR + $visitor,
                'session_id'     => $session,
                'prior_sessions' => 0,
                'ts'             => $ts + self::$event,
                'yyyymmdd'       => (int) date( 'Ymd' ),
                'page_path'      => '/',
            ] );

            if ( ! $row->create() ) {
                throw new \RuntimeException( sprintf(
                    'seeding the fixture cube failed (%s, %s): %s', $profile, $type,
                    \OWA\Core\CoreAPI::dbSingleton()->lastQueryError() ) );
            }

            self::$event++;
        }
    }

    /** $count sessions of one visitor each, visitors numbered from $firstVisitor. */
    private static function sessions( string $profile, int $count, int $firstVisitor, array $columns,
            array $events = [ 'session_start', 'page_view' ] ): void
    {

        for ( $i = 0; $i < $count; $i++ ) {
            self::session( $profile, $firstVisitor + $i, $columns, $events );
        }
    }

    /** spring-banner 3, autumn-text 1, no ad 5 (three NULL, two ''). */
    private static function seedAds(): void
    {

        $paid = [ 'attributed_channel' => 'Paid Search', 'attributed_source' => 'google', 'attributed_medium' => 'cpc' ];

        self::sessions( 'ads', 1, 100, $paid + [ 'attributed_ad' => 'autumn-text' ] );
        self::sessions( 'ads', 3, 110, $paid + [ 'attributed_ad' => 'spring-banner' ] );
        self::sessions( 'ads', 3, 120, [ 'attributed_channel' => 'Direct', 'attributed_ad' => null ] );
        self::sessions( 'ads', 2, 130, [ 'attributed_channel' => 'Organic Search', 'attributed_ad' => '' ] );
    }

    /**
     * Attributed: Organic Search 3, Direct 2, Referral 1. One of the three
     * organic sessions arrived direct (its own channel is Direct), so grouped
     * by the session's channel the counts would be 2 and 3.
     *
     * Purchases: Organic Search one (2500), Direct three (300 each), so
     * sorted by transactions Direct would lead.
     */
    private static function seedChannels(): void
    {

        $buy = static fn ( int ...$revenue ) => array_merge( [ 'session_start', 'page_view' ],
            array_map( static fn ( $r ) => [ 'purchase', [ 'revenue' => $r ] ], $revenue ) );

        self::session( 'channels', 200, [ 'attributed_channel' => 'Referral', 'channel' => 'Referral' ] );
        self::session( 'channels', 201, [ 'attributed_channel' => 'Direct', 'channel' => 'Direct' ] );
        self::session( 'channels', 202, [ 'attributed_channel' => 'Direct', 'channel' => 'Direct' ], $buy( 300, 300, 300 ) );
        self::session( 'channels', 203, [ 'attributed_channel' => 'Organic Search', 'channel' => 'Organic Search' ] );
        self::session( 'channels', 204, [ 'attributed_channel' => 'Organic Search', 'channel' => 'Organic Search' ], $buy( 2500 ) );
        self::session( 'channels', 205, [ 'attributed_channel' => 'Organic Search', 'channel' => 'Direct' ] );
    }

    /** spring-banner on /sale 3 and /home 1, autumn-text on /sale 2; no ad on /sale 4. */
    private static function seedCreative(): void
    {

        $ad = static fn ( string $ad, string $landing ) => [
            'attributed_channel' => 'Paid Search', 'attributed_ad' => $ad, 'landing_page_path' => $landing ];

        self::sessions( 'creative', 1, 300, $ad( 'spring-banner', '/home' ) );
        self::sessions( 'creative', 2, 310, $ad( 'autumn-text', '/sale' ) );
        self::sessions( 'creative', 3, 320, $ad( 'spring-banner', '/sale' ) );
        self::sessions( 'creative', 2, 330, [ 'attributed_ad' => null, 'landing_page_path' => '/sale' ] );
        self::sessions( 'creative', 2, 340, [ 'attributed_ad' => '', 'landing_page_path' => '/sale' ] );
    }

    /**
     * Organic Search: "blue widgets" from google 3 and bing 1, "red gadgets"
     * from google 2. Four referral sessions with terms too, credited to an
     * earlier search (attributed Organic Search): the report is of the
     * session's own channel, so they are absent.
     */
    private static function seedKeywords(): void
    {

        $organic = static fn ( string $source, string $terms ) => [
            'channel' => 'Organic Search', 'source' => $source, 'medium' => 'organic', 'search_terms' => $terms,
            'attributed_channel' => 'Organic Search', 'attributed_source' => $source, 'attributed_medium' => 'organic' ];

        self::sessions( 'keywords', 1, 400, $organic( 'bing', 'blue widgets' ) );
        self::sessions( 'keywords', 2, 410, $organic( 'google', 'red gadgets' ) );
        self::sessions( 'keywords', 3, 420, $organic( 'google', 'blue widgets' ) );
        self::sessions( 'keywords', 4, 430, [
            'channel' => 'Referral', 'source' => 'forum.example', 'medium' => 'referral', 'search_terms' => 'blue widgets',
            'attributed_channel' => 'Organic Search', 'attributed_source' => 'google', 'attributed_medium' => 'organic' ] );
    }

    /**
     * Visitor 500, acquired by Organic Search: a first session that met a goal
     * (worth 250), credited to Organic Search, then a purchase of 5000 in a
     * session credited to Paid Search.
     *
     * Visitor 501, Direct throughout: one session, two purchases of 600.
     * Visitor 502, Referral throughout: three sessions, a purchase of 100 each
     * -- the most transactions and the least revenue.
     */
    private static function seedModel(): void
    {

        self::session( 'model', 500, [ 'acq_channel' => 'Organic Search', 'attributed_channel' => 'Organic Search' ], [
            'session_start', 'page_view',
            [ 'sign_up', [ 'is_goal_event' => 1, 'value' => 250, 'goal_trigger_event_name' => 'page_view' ] ],
        ] );

        self::session( 'model', 500, [ 'acq_channel' => 'Organic Search', 'attributed_channel' => 'Paid Search', 'prior_sessions' => 1 ], [
            'session_start', 'page_view', [ 'purchase', [ 'revenue' => 5000 ] ],
        ] );

        self::session( 'model', 501, [ 'acq_channel' => 'Direct', 'attributed_channel' => 'Direct' ], [
            'session_start', 'page_view', [ 'purchase', [ 'revenue' => 600 ] ], [ 'purchase', [ 'revenue' => 600 ] ],
        ] );

        foreach ( [ 0, 1, 2 ] as $prior ) {

            self::session( 'model', 502, [ 'acq_channel' => 'Referral', 'attributed_channel' => 'Referral', 'prior_sessions' => $prior ], [
                'session_start', 'page_view', [ 'purchase', [ 'revenue' => 100 ] ],
            ] );
        }
    }

    /** Referral: blog.example 3, news.example 2, forum.example 1. Organic 4 and direct 5, absent. */
    private static function seedReferring(): void
    {

        $referral = static fn ( string $host ) => [ 'channel' => 'Referral', 'source' => $host, 'medium' => 'referral' ];

        self::sessions( 'referring', 1, 600, $referral( 'forum.example' ) );
        self::sessions( 'referring', 2, 610, $referral( 'news.example' ) );
        self::sessions( 'referring', 3, 620, $referral( 'blog.example' ) );
        self::sessions( 'referring', 4, 630, [ 'channel' => 'Organic Search', 'source' => 'google', 'medium' => 'organic' ] );
        self::sessions( 'referring', 5, 640, [ 'channel' => 'Direct', 'source' => '(direct)', 'medium' => '(none)' ] );
    }

    /**
     * Organic Search: google 3, bing 2, yahoo 1. A referral 4, and paid google
     * 5 -- the same source, another channel -- absent.
     */
    private static function seedEngines(): void
    {

        $organic = static fn ( string $engine ) => [ 'channel' => 'Organic Search', 'source' => $engine, 'medium' => 'organic' ];

        self::sessions( 'engines', 1, 700, $organic( 'yahoo' ) );
        self::sessions( 'engines', 2, 710, $organic( 'bing' ) );
        self::sessions( 'engines', 3, 720, $organic( 'google' ) );
        self::sessions( 'engines', 4, 730, [ 'channel' => 'Referral', 'source' => 'forum.example', 'medium' => 'referral' ] );
        self::sessions( 'engines', 5, 740, [ 'channel' => 'Paid Search', 'source' => 'google', 'medium' => 'cpc' ] );
    }

    /**
     * Attributed source / medium, six of them, one more than a trend draws:
     *
     *   google / organic 6   newsletter / email 5   (direct) / (none) 4
     *   bing / organic 3     forum.example / referral 2   yahoo / organic 1
     *
     * Three of the google sessions arrived direct, credited to the search
     * before: their own source / medium is (direct) / (none).
     */
    private static function seedSources(): void
    {

        $credit = static fn ( string $source, string $medium ) => [
            'attributed_source' => $source, 'attributed_medium' => $medium, 'source' => $source, 'medium' => $medium ];

        self::sessions( 'sources', 1, 800, $credit( 'yahoo', 'organic' ) );
        self::sessions( 'sources', 2, 810, $credit( 'forum.example', 'referral' ) );
        self::sessions( 'sources', 3, 820, $credit( 'bing', 'organic' ) );
        self::sessions( 'sources', 4, 830, $credit( '(direct)', '(none)' ) );
        self::sessions( 'sources', 5, 840, $credit( 'newsletter', 'email' ) );
        self::sessions( 'sources', 3, 850, $credit( 'google', 'organic' ) );
        self::sessions( 'sources', 3, 860, [ 'source' => '(direct)', 'medium' => '(none)' ] + $credit( 'google', 'organic' ) );
    }

    /**
     * Visitor 900 is new, acquired by a referral from blog.example: two
     * sessions, the first with no prior session. Visitors 901 (one session)
     * and 902 (two) are returning, acquired directly.
     */
    private static function seedUserAcquisition(): void
    {

        $referral = [ 'acq_channel' => 'Referral', 'acq_source' => 'blog.example', 'acq_medium' => 'referral' ];
        $direct   = [ 'acq_channel' => 'Direct', 'acq_source' => '(direct)', 'acq_medium' => '(none)' ];

        self::session( 'useracq', 901, $direct + [ 'prior_sessions' => 3 ] );
        self::session( 'useracq', 902, $direct + [ 'prior_sessions' => 5 ] );
        self::session( 'useracq', 902, $direct + [ 'prior_sessions' => 6 ] );
        self::session( 'useracq', 900, $referral + [ 'prior_sessions' => 0 ] );
        self::session( 'useracq', 900, $referral + [ 'prior_sessions' => 1 ] );
    }

    private static function dropFixture(): void
    {

        \OWA\Core\CoreAPI::clearScopedSetting( 'property', (string) self::PROPERTY, 'base', 'enableEcommerceReporting' );

        owa_test_remove_property( self::PROPERTY );

        foreach ( [ '', '_rebuild', '_computed', '_lists' ] as $suffix ) {
            \OWA\Core\CoreAPI::dbSingleton()->query( sprintf( 'DROP TABLE IF EXISTS %s%s', Cubes::tableFor( self::PROPERTY ), $suffix ) );
        }
    }

    /**
     * Ad Performance lists the sessions credited to an ad, largest first, and
     * none that were not: five sessions with no ad, NULL or '', would be a
     * (not set) row of 5 at the top. The trend counts the same four.
     */
    public function testAdsCountsOnlySessionsCreditedToAnAd(): void
    {

        $this->assertSame( [ 'spring-banner' => 3, 'autumn-text' => 1 ],
            $this->metricByRow( $this->runWidget( 'ads', 'dim', self::site( 'ads' ) ), 'attributedAd', 'sessions' ) );

        $this->assertSame( 4, $this->metricTotal( $this->runWidget( 'ads', 'trend', self::site( 'ads' ) ), 'sessions' ),
            'the trend is of the sessions credited to an ad' );
    }

    /**
     * Channels groups by the ATTRIBUTED channel: one Organic Search session
     * arrived direct, and grouped by its own channel Direct would lead with 3.
     */
    public function testChannelsGroupsSessionsByAttributedChannelLargestFirst(): void
    {

        $this->assertSame( [ 'Organic Search' => 3, 'Direct' => 2, 'Referral' => 1 ],
            $this->metricByRow( $this->runWidget( 'channels', 'dim', self::site( 'channels' ) ), 'attributedChannel', 'sessions' ) );
    }

    /**
     * The Ecommerce tab, which the Property offers once e-commerce reporting
     * is on for it: the same rows, measured in purchases and revenue.
     *
     * @covers-setting base.enableEcommerceReporting
     */
    public function testChannelsEcommerceTabShowsTransactionsPerChannel(): void
    {

        $this->assertTrue( (bool) \OWA\Core\CoreAPI::setScopedSetting( 'property', (string) self::PROPERTY, 'base', 'enableEcommerceReporting', false ) );

        $this->assertArrayNotHasKey( 'ecommerce', MetricSets::forProperty( (string) self::PROPERTY ),
            'no Ecommerce tab while e-commerce reporting is off for the Property' );

        $this->assertTrue( (bool) \OWA\Core\CoreAPI::setScopedSetting( 'property', (string) self::PROPERTY, 'base', 'enableEcommerceReporting', true ) );

        $rows = $this->runWidget( 'channels', 'dim', self::site( 'channels' ), 'ecommerce' );

        $this->assertSame( [ 'Organic Search' => 1, 'Direct' => 3, 'Referral' => 0 ],
            $this->metricByRow( $rows, 'attributedChannel', 'transactions' ) );

        $this->assertSame( [ 'Organic Search' => 2500, 'Direct' => 900, 'Referral' => 0 ],
            $this->metricByRow( $rows, 'attributedChannel', 'transactionRevenue' ) );
    }

    /** Ad by landing page, largest first; the four sessions with no ad, all on /sale, are absent. */
    public function testCreativePerformanceCountsAdAndLandingPagePairs(): void
    {

        $this->assertSame( [
            'spring-banner | /sale' => 3,
            'autumn-text | /sale'   => 2,
            'spring-banner | /home' => 1,
        ], $this->metricByRow( $this->runWidget( 'creative-performance', 'dim', self::site( 'creative' ) ),
            'attributedAd,landingPage', 'sessions' ) );
    }

    /**
     * Terms by search engine, for organic search sessions only. The referral
     * sessions carry "blue widgets" too, four of them: counted, they would be
     * a row of their own at the top.
     */
    public function testKeywordsListsOrganicSearchTermsBySource(): void
    {

        $this->assertSame( [
            'blue widgets | google' => 3,
            'red gadgets | google'  => 2,
            'blue widgets | bing'   => 1,
        ], $this->metricByRow( $this->runWidget( 'keywords', 'dim', self::site( 'keywords' ) ),
            'sessionSearchTerms,sessionSource', 'sessions' ) );
    }

    /**
     * The first-visit model credits visitor 500's purchase to Organic Search,
     * which acquired them; the last-touch model to Paid Search, which the
     * session was credited to. Its goal stays with Organic Search in both.
     *
     * Largest revenue first in each. By transactions the order would be
     * Referral (3), Direct (2), then the 5000.
     */
    public function testModelComparisonCreditsRevenueByEachModel(): void
    {

        $first = $this->runWidget( 'model-comparison', 'firstChannel', self::site( 'model' ) );

        $this->assertSame( [ 'Organic Search' => 5000, 'Direct' => 1200, 'Referral' => 300 ],
            $this->metricByRow( $first, 'firstChannel', 'transactionRevenue' ) );
        $this->assertSame( [ 'Organic Search' => 1, 'Direct' => 2, 'Referral' => 3 ],
            $this->metricByRow( $first, 'firstChannel', 'transactions' ) );
        $this->assertSame( [ 'Organic Search' => 250, 'Direct' => 0, 'Referral' => 0 ],
            $this->metricByRow( $first, 'firstChannel', 'goalValue' ) );

        $last = $this->runWidget( 'model-comparison', 'attributedChannel', self::site( 'model' ) );

        $this->assertSame( [ 'Paid Search' => 5000, 'Direct' => 1200, 'Referral' => 300, 'Organic Search' => 0 ],
            $this->metricByRow( $last, 'attributedChannel', 'transactionRevenue' ) );
        $this->assertSame( [ 'Paid Search' => 0, 'Direct' => 0, 'Referral' => 0, 'Organic Search' => 1 ],
            $this->metricByRow( $last, 'attributedChannel', 'goalEvents' ) );
        $this->assertSame( [ 'Paid Search' => 0, 'Direct' => 0, 'Referral' => 0, 'Organic Search' => 250 ],
            $this->metricByRow( $last, 'attributedChannel', 'goalValue' ) );
    }

    /** Referring hosts with their sessions; the organic and direct sessions are absent. */
    public function testReferringSitesListsOnlyReferrals(): void
    {

        $this->assertSame( [ 'blog.example' => 3, 'news.example' => 2, 'forum.example' => 1 ],
            $this->metricByRow( $this->runWidget( 'referring-sites', 'dim', self::site( 'referring' ) ), 'sessionSource', 'sessions' ) );
    }

    /** Search engines with their organic sessions; paid google (5) is not added to google. */
    public function testSearchEnginesListsOnlyOrganicSearch(): void
    {

        $this->assertSame( [ 'google' => 3, 'bing' => 2, 'yahoo' => 1 ],
            $this->metricByRow( $this->runWidget( 'search-engines', 'dim', self::site( 'engines' ) ), 'sessionSource', 'sessions' ) );
    }

    /**
     * By attributed source / medium, largest first. Grouped by the session's
     * own, (direct) / (none) would lead with 7 and google have 3.
     */
    public function testSourcesListsAttributedSourceMediumLargestFirst(): void
    {

        $this->assertSame( [
            'google / organic'         => 6,
            'newsletter / email'       => 5,
            '(direct) / (none)'        => 4,
            'bing / organic'           => 3,
            'forum.example / referral' => 2,
            'yahoo / organic'          => 1,
        ], $this->metricByRow( $this->runWidget( 'sources', 'dim', self::site( 'sources' ) ), 'attributedSourceMedium', 'sessions' ) );
    }

    /**
     * The trend draws a line for each of the grid's top five rows
     * (OWA.GRID_ROWS_CHARTED), asked for as the area chart asks: the trend's
     * own query by date and the grid's dimension, restricted to those rows.
     *
     * The link needs a trend with a chart metric and no breakdown of its own,
     * and a grid; report_widgets.php links the first of each.
     */
    public function testSourcesTrendDrawsTheGridsTopRows(): void
    {

        $report  = $this->report( 'sources' );
        $trend   = null;
        $gridId  = null;

        foreach ( $report['widgets'] as $widget ) {

            if ( $trend === null && $widget['type'] === 'trend' ) {
                $trend = $widget;
            }

            if ( $gridId === null && $widget['type'] === 'grid' ) {
                $gridId = $widget['id'];
            }
        }

        $this->assertNotNull( $trend, 'the report has no trend' );
        $this->assertSame( 'dim', $gridId, 'the attributedSourceMedium grid is the first grid' );
        $this->assertSame( [ 'date' ], $trend['query']['dimensions'], 'a trend broken out by a dimension of its own draws no grid rows' );
        $this->assertNotFalse( $trend['plotGridRows'] ?? true, 'the trend declines to draw the grid rows' );

        $chartMetric = $trend['chartMetric']
            ?? MetricSets::forProperty( (string) self::PROPERTY )[ MetricSets::DEFAULT_KEY ]['chartMetric'];

        $this->assertSame( 'sessions', $chartMetric, 'the trend charts sessions, from the Site Usage set' );

        $top = array_slice( $this->metricByRow( $this->runWidget( 'sources', $gridId, self::site( 'sources' ) ),
            'attributedSourceMedium', $chartMetric ), 0, 5, true );

        $query = $this->widgetQuery( 'sources', $trend['id'], self::site( 'sources' ) );

        $query['dimensions']     = [ 'date', 'attributedSourceMedium' ];
        $query['sort']           = [ [ 'name' => 'date' ], [ 'name' => 'attributedSourceMedium' ] ];
        $query['resultsPerPage'] = 1000;

        $lines = [];

        foreach ( $this->runQuery( $query, self::site( 'sources' ), 'sources/trend by grid row',
                [ 'attributedSourceMedium' => array_keys( $top ) ] ) as $row ) {

            $value = (string) $row['attributedSourceMedium']['value'];

            $lines[ $value ] = ( $lines[ $value ] ?? 0 ) + (int) $row[ $chartMetric ]['value'];
        }

        ksort( $lines );
        ksort( $top );

        $this->assertSame( [
            '(direct) / (none)'        => 4,
            'bing / organic'           => 3,
            'forum.example / referral' => 2,
            'google / organic'         => 6,
            'newsletter / email'       => 5,
        ], $top, 'the five largest; yahoo / organic (1) is sixth' );

        $this->assertSame( $top, $lines, 'a line per top row, each the sessions its grid row shows' );
    }

    /**
     * New users count visitor 900 alone, total users all three, in both
     * grids, largest newUsers first. By sessions or totalUsers Direct would
     * lead.
     */
    public function testUserAcquisitionCountsNewAndTotalUsersByFirstSource(): void
    {

        $channel = $this->runWidget( 'user-acquisition', 'firstChannel', self::site( 'useracq' ) );

        $this->assertSame( [ 'Referral' => 1, 'Direct' => 0 ], $this->metricByRow( $channel, 'firstChannel', 'newUsers' ) );
        $this->assertSame( [ 'Referral' => 1, 'Direct' => 2 ], $this->metricByRow( $channel, 'firstChannel', 'totalUsers' ) );
        $this->assertSame( [ 'Referral' => 2, 'Direct' => 3 ], $this->metricByRow( $channel, 'firstChannel', 'sessions' ) );

        $sourceMedium = $this->runWidget( 'user-acquisition', 'firstSourceMedium', self::site( 'useracq' ) );

        $this->assertSame( [ 'blog.example / referral' => 1, '(direct) / (none)' => 0 ],
            $this->metricByRow( $sourceMedium, 'firstSourceMedium', 'newUsers' ) );
        $this->assertSame( [ 'blog.example / referral' => 1, '(direct) / (none)' => 2 ],
            $this->metricByRow( $sourceMedium, 'firstSourceMedium', 'totalUsers' ) );

        $trend = $this->runWidget( 'user-acquisition', 'trend', self::site( 'useracq' ) );

        $this->assertSame( 1, $this->metricTotal( $trend, 'newUsers' ) );
        $this->assertSame( 3, $this->metricTotal( $trend, 'totalUsers' ) );
    }
}
