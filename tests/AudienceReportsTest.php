<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/PropertyFixtures.php';
require_once __DIR__ . '/ReportWidgetRunner.php';

use OWA\Module\Base\Classes\Cube\Cubes;

/**
 * The audience reports' own widget queries, read from
 * modules/Base/reports/<id>.json, against a fixture cube: Events, Visitor
 * Geolocation, Operating Systems, Page Types and Visitor Loyalty.
 *
 * One Profile per report, so each report reads only the sessions written for
 * it. NO TWO ROWS OF A GRID ALIKE, and the largest is never first
 * alphabetically or last, so a wrong grouping, sort or metric cannot pass by
 * coincidence.
 */
final class AudienceReportsTest extends TestCase
{

    use ReportWidgetRunner;

    const PROPERTY = 7797000000000001;

    const VISITOR = 7797100000000000;
    const SESSION = 8897100000000000;

    /** One Profile per report, in this order (its owa_site id is PROPERTY * 10 + index). */
    const PROFILES = [ 'events', 'geo', 'os', 'pagetypes', 'loyalty' ];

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
            'name'          => 'Audience reports fixture',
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
                'name'        => 'Audience reports fixture: ' . $profile,
                'domain'      => 'example.test',
            ] );

            if ( ! $site->create() ) {
                throw new \RuntimeException( "seeding owa_site $profile failed" );
            }
        }

        if ( ! Cubes::create( self::PROPERTY ) ) {
            throw new \RuntimeException( 'creating the fixture cube failed' );
        }

        self::seedEvents();
        self::seedGeolocation();
        self::seedOs();
        self::seedPageTypes();
        self::seedLoyalty();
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

        return 'owa-audience-reports-' . $profile;
    }

    /**
     * Rows of one session, each carrying the session's columns.
     *
     * @param array $columns on every row of the session
     * @param array $events  event types, or [ type, columns of that row only ]
     */
    private static function session( string $profile, int $visitor, array $columns, array $events ): void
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

    /**
     * Visitor 100: a session with three page views and two clicks, then one
     * with two page views and a goal (sign_up). Visitor 101: a session with
     * two page views. Visitor 102: a session_start alone.
     *
     *   name           events  sessions  users
     *   page_view        7        3        2
     *   session_start    4        4        3
     *   click            2        1        1
     *   sign_up          1        1        1
     */
    private static function seedEvents(): void
    {

        self::session( 'events', 100, [], [ 'session_start', 'page_view', 'click', 'page_view', 'click', 'page_view' ] );
        self::session( 'events', 100, [ 'prior_sessions' => 1 ], [
            'session_start', 'page_view', 'page_view',
            [ 'sign_up', [ 'is_goal_event' => 1, 'value' => 300, 'goal_trigger_event_name' => 'page_view' ] ],
        ] );
        self::session( 'events', 101, [], [ 'session_start', 'page_view', 'page_view' ] );
        self::session( 'events', 102, [], [ 'session_start' ] );
    }

    /**
     * Canada 3 sessions, Japan 2, Brazil 1. One session's address moved
     * from Canada to Japan between page views, so it is one of the Canada
     * sessions and one of the Japan ones: five sessions, six country rows.
     */
    private static function seedGeolocation(): void
    {

        $in = static fn ( string $country ) => [ 'country' => $country ];

        self::session( 'geo', 200, $in( 'Brazil' ), [ 'session_start', 'page_view' ] );
        self::session( 'geo', 201, $in( 'Japan' ), [ 'session_start', 'page_view', 'page_view' ] );
        self::session( 'geo', 202, [], [
            [ 'session_start', $in( 'Canada' ) ], [ 'page_view', $in( 'Canada' ) ], [ 'page_view', $in( 'Japan' ) ] ] );
        self::session( 'geo', 203, $in( 'Canada' ), [ 'session_start', 'page_view' ] );
        self::session( 'geo', 204, $in( 'Canada' ), [ 'session_start', 'page_view', 'page_view', 'page_view' ] );
    }

    /** iOS 3, Windows 2 (one 10, one 11), Android 1. */
    private static function seedOs(): void
    {

        $os = static fn ( string $os, string $version ) => [ 'os' => $os, 'os_version' => $version ];

        self::session( 'os', 300, $os( 'Android', '14' ), [ 'session_start', 'page_view' ] );
        self::session( 'os', 301, $os( 'Windows', '10' ), [ 'session_start', 'page_view' ] );
        self::session( 'os', 302, $os( 'Windows', '11' ), [ 'session_start', 'page_view', 'page_view' ] );

        foreach ( [ 303, 304, 305 ] as $visitor ) {
            self::session( 'os', $visitor, $os( 'iOS', '17.1' ), [ 'session_start', 'page_view' ] );
        }
    }

    /**
     * Each row carries the content group of its page:
     *
     *   group      page views  sessions
     *   Articles       5          2
     *   Products       3          3
     *   Help           1          1      and four clicks
     *
     * Every session's session_start is on its first page. Five sessions, nine
     * page views, nine other rows.
     */
    private static function seedPageTypes(): void
    {

        $on = static fn ( string $type, string $group ) => [ $type, [ 'content_group' => $group ] ];

        self::session( 'pagetypes', 400, [], [
            $on( 'session_start', 'Help' ), $on( 'page_view', 'Help' ),
            $on( 'click', 'Help' ), $on( 'click', 'Help' ), $on( 'click', 'Help' ), $on( 'click', 'Help' ) ] );
        self::session( 'pagetypes', 401, [], [ $on( 'session_start', 'Products' ), $on( 'page_view', 'Products' ) ] );
        self::session( 'pagetypes', 402, [], [ $on( 'session_start', 'Products' ), $on( 'page_view', 'Products' ) ] );
        self::session( 'pagetypes', 403, [], [
            $on( 'session_start', 'Articles' ), $on( 'page_view', 'Articles' ), $on( 'page_view', 'Articles' ) ] );
        self::session( 'pagetypes', 404, [], [
            $on( 'session_start', 'Articles' ), $on( 'page_view', 'Articles' ), $on( 'page_view', 'Articles' ),
            $on( 'page_view', 'Articles' ), $on( 'page_view', 'Products' ) ] );
    }

    /** Prior sessions 0: 3 sessions, 1: 1, 2: 2, 10: 4. */
    private static function seedLoyalty(): void
    {

        $visitor = 500;

        foreach ( [ 10 => 4, 2 => 2, 1 => 1, 0 => 3 ] as $prior => $count ) {

            for ( $i = 0; $i < $count; $i++ ) {
                self::session( 'loyalty', $visitor++, [ 'prior_sessions' => $prior ], [ 'session_start', 'page_view' ] );
            }
        }
    }

    private static function dropFixture(): void
    {

        owa_test_remove_property( self::PROPERTY );

        foreach ( [ '', '_rebuild', '_computed', '_lists' ] as $suffix ) {
            \OWA\Core\CoreAPI::dbSingleton()->query( sprintf( 'DROP TABLE IF EXISTS %s%s', Cubes::tableFor( self::PROPERTY ), $suffix ) );
        }
    }

    /**
     * Every event by name, session_start and the goal included, with its
     * sessions and users, most events first. By sessions session_start would
     * lead.
     */
    public function testEventsCountsEachNameWithItsSessionsAndUsers(): void
    {

        $rows = $this->runWidget( 'events', 'names', self::site( 'events' ) );

        $this->assertSame( [ 'page_view' => 7, 'session_start' => 4, 'click' => 2, 'sign_up' => 1 ],
            $this->metricByRow( $rows, 'eventName', 'eventCount' ) );
        $this->assertSame( [ 'page_view' => 3, 'session_start' => 4, 'click' => 1, 'sign_up' => 1 ],
            $this->metricByRow( $rows, 'eventName', 'sessions' ) );
        $this->assertSame( [ 'page_view' => 2, 'session_start' => 3, 'click' => 1, 'sign_up' => 1 ],
            $this->metricByRow( $rows, 'eventName', 'totalUsers' ) );

        $this->assertSame( 14, $this->metricTotal( $this->runWidget( 'events', 'trend', self::site( 'events' ) ), 'eventCount' ),
            'the trend counts every event, as the grid does' );
    }

    /**
     * Sessions per country, largest first, each counted in the country of its
     * own rows: the session that moved is in Canada and in Japan. The trend
     * counts it once.
     */
    public function testGeolocationCountsSessionsPerCountryOfEachEvent(): void
    {

        $this->assertSame( [ 'Canada' => 3, 'Japan' => 2, 'Brazil' => 1 ],
            $this->metricByRow( $this->runWidget( 'geolocation', 'dim', self::site( 'geo' ) ), 'country', 'sessions' ) );

        $this->assertSame( 5, $this->metricTotal( $this->runWidget( 'geolocation', 'trend', self::site( 'geo' ) ), 'sessions' ) );
    }

    /** Sessions per operating system without its version, largest first: Windows 10 and 11 are one row. */
    public function testOsCountsSessionsPerOsTypeLargestFirst(): void
    {

        $this->assertSame( [ 'iOS' => 3, 'Windows' => 2, 'Android' => 1 ],
            $this->metricByRow( $this->runWidget( 'os', 'dim', self::site( 'os' ) ), 'osType', 'sessions' ) );
    }

    /**
     * Page views and sessions by content group, most page views first. By
     * sessions Products would lead; counting every row, Help's four clicks
     * would put it above Products.
     */
    public function testPageTypesCountsPageViewsAndSessionsPerContentGroup(): void
    {

        $rows = $this->runWidget( 'page-types', 'dim', self::site( 'pagetypes' ) );

        $this->assertSame( [ 'Articles' => 5, 'Products' => 3, 'Help' => 1 ],
            $this->metricByRow( $rows, 'contentGroup', 'pageViews' ) );
        $this->assertSame( [ 'Articles' => 2, 'Products' => 3, 'Help' => 1 ],
            $this->metricByRow( $rows, 'contentGroup', 'sessions' ) );
    }

    /** The trend's chart metric is page views: nine, not the eighteen rows. */
    public function testPageTypesTrendCountsPageViewsOnly(): void
    {

        $report = $this->report( 'page-types' );

        $this->assertSame( 'pageViews', $report['widgets'][0]['chartMetric'] ?? null,
            'the trend charts page views' );

        $trend = $this->runWidget( 'page-types', $report['widgets'][0]['id'], self::site( 'pagetypes' ) );

        $this->assertSame( 9, $this->metricTotal( $trend, 'pageViews' ),
            'five session_start and four click rows are not page views' );
        $this->assertSame( 5, $this->metricTotal( $trend, 'sessions' ) );
    }

    /**
     * Sessions by the visitor's prior session count, in count order rather
     * than largest first, as numbers: 10 after 2.
     */
    public function testVisitorsLoyaltyListsPriorSessionCountsAscending(): void
    {

        $this->assertSame( [ 0 => 3, 1 => 1, 2 => 2, 10 => 4 ],
            $this->metricByRow( $this->runWidget( 'visitors-loyalty', 'dim', self::site( 'loyalty' ) ), 'priorSessionCount', 'sessions' ) );
    }
}
