<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/PropertyFixtures.php';

use OWA\Module\Base\Classes\Cube\Cubes;

/**
 * The Scroll Depth report answers "how far down do people read".
 *
 * A page view the visitor scrolled sends a scroll event at the deepest
 * threshold reached, and another, deeper, when it is hidden, shown again and
 * scrolled further. The cube marks the deepest of them (is_deepest_scroll), and
 * the report counts only those, so grouped by scrollDepth it reads as "where
 * each page view stopped", and the rows add up to the page views that
 * scrolled. This runs the report's OWN widget queries, read from
 * reports/scroll-depth.json, against a fixture cube: a hand-copied query could
 * pass while the report itself asked for something else.
 *
 * EVERY PAGE VIEW THAT REACHED PAST 25 ALSO SENT AN EARLIER 25, unflagged, as
 * a resumed page view does. Counted, they would put seven more at 25.
 *
 * NO TWO LEVELS ALIKE, so a count landing on the wrong threshold, or a
 * constraint that let page views through, cannot pass by coincidence:
 *
 *   /a  7 views   one to 90, two to 50, three to 25, one not at all
 *   /b  5 views   four to 75, one not at all
 *
 *   site-wide     25 -> 3   50 -> 2   75 -> 4   90 -> 1
 */
final class ScrollDepthReportTest extends TestCase
{
    const SITE     = 'owa-scroll-depth-report-site';
    const PROPERTY = 7775000000000091;

    const VISITOR = 7775100000000091;
    const SESSION = 8885100000000091;

    /** page => depth each visitor reached (0 = viewed, never scrolled) */
    const READING = [
        '/a' => [ 90, 50, 50, 25, 25, 25, 0 ],
        '/b' => [ 75, 75, 75, 75, 0 ],
    ];

    public static function setUpBeforeClass(): void
    {
        if ( ! owa_test_db_available() ) {
            return;
        }

        self::dropFixture();

        $property = \OWA\Core\CoreAPI::entityFactory( 'base.property' );
        $property->setProperties( [
            'id'            => self::PROPERTY,
            'name'          => 'Scroll depth report fixture',
            'domain'        => owa_test_property_domain( self::PROPERTY ),
            'property_type' => \OWA\Module\Base\Entity\Property::TYPE_WEB,
            'creation_date' => time(),
        ] );

        if ( ! $property->create() ) {
            throw new \RuntimeException( 'seeding owa_property failed' );
        }

        $site = \OWA\Core\CoreAPI::entityFactory( 'base.site' );
        $site->setProperties( [
            'id'          => self::PROPERTY * 10,
            'site_id'     => self::SITE,
            'property_id' => self::PROPERTY,
            'name'        => 'Scroll depth report fixture profile',
            'domain'      => 'example.test',
        ] );

        if ( ! $site->create() ) {
            throw new \RuntimeException( 'seeding owa_site failed' );
        }

        if ( ! Cubes::create( self::PROPERTY ) ) {
            throw new \RuntimeException( 'creating the fixture cube failed' );
        }

        self::seedRows();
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

    /**
     * A page view per visitor, and its deepest scroll event, flagged as a build
     * flags it -- with the earlier, shallower one a resumed page view sends.
     */
    private static function seedRows(): void
    {
        $day  = (int) date( 'Ymd' );
        $ts   = time() * 1000000;
        $n    = 0;
        $who  = 0;

        foreach ( self::READING as $page => $visitors ) {

            foreach ( $visitors as $reached ) {

                $visitor = self::VISITOR + $who;
                $session = self::SESSION + $who;
                $who++;

                $rows = [ [ 'page_view', null, 0 ] ];

                // The shallower scroll a page view sent before it was hidden.
                if ( $reached > 25 ) {
                    $rows[] = [ 'scroll', 25, 0 ];
                }

                if ( $reached ) {
                    $rows[] = [ 'scroll', $reached, 1 ];
                }

                foreach ( $rows as $row ) {

                    $event = Cubes::entityFor( self::PROPERTY );

                    $event->setProperties( [
                        'id'             => 910000 + $n,
                        'event_type'     => $row[0],
                        'site_id'        => self::SITE,
                        'visitor_id'     => $visitor,
                        'session_id'     => $session,
                        'prior_sessions' => 0,
                        'ts'             => $ts + $n,
                        'yyyymmdd'       => $day,
                        'page_path'      => $page,
                        'scroll_depth'   => $row[1],
                        'is_deepest_scroll' => $row[2],
                    ] );

                    if ( ! $event->create() ) {
                        throw new \RuntimeException( sprintf(
                            'seeding the fixture cube failed (%s): %s', $row[0],
                            \OWA\Core\CoreAPI::dbSingleton()->lastQueryError() ) );
                    }

                    $n++;
                }
            }
        }
    }

    private static function dropFixture(): void
    {
        $db = \OWA\Core\CoreAPI::dbSingleton();

        $db->query( sprintf( "DELETE FROM %s WHERE site_id = '%s'",
            \OWA\Core\CoreAPI::entityFactory( 'base.site' )->getTableName(), $db->prepare( self::SITE ) ) );

        owa_test_remove_property( self::PROPERTY );

        foreach ( [ '', '_rebuild', '_computed' ] as $suffix ) {
            $db->query( sprintf( 'DROP TABLE IF EXISTS %s%s', Cubes::tableFor( self::PROPERTY ), $suffix ) );
        }
    }

    /** @return array the report definition, as shipped */
    private function report(): array
    {
        $definition = json_decode( (string) file_get_contents(
            \OWA\Core\Env::root() . '/modules/Base/reports/scroll-depth.json' ), true );

        $this->assertIsArray( $definition, 'reports/scroll-depth.json did not parse' );

        return $definition;
    }

    /** The named widget's query, run with the report's own constraints. */
    private function runWidget( string $widgetId ): array
    {
        $report = $this->report();
        $query  = null;

        foreach ( $report['widgets'] as $widget ) {
            if ( $widget['id'] === $widgetId ) {
                $query = $widget['query'];
            }
        }

        $this->assertNotNull( $query, "the report has no widget '$widgetId'" );

        $constraints = [];

        foreach ( (array) ( $report['settings']['constraints'] ?? [] ) as $c ) {
            if ( isset( $c['value'] ) ) {
                $constraints[] = $c['dimension'] . '==' . $c['value'];
            }
        }

        $rsm = new \OWA\Module\Base\Classes\ResultSetManager;

        $rsm->metrics = $rsm->metricsStringToArray( $query['metrics'] ?? $report['metrics'] );
        $rsm->setDimensions( $rsm->dimensionsStringToArray( $query['dimensions'] ) );
        $rsm->setConstraints( $rsm->parseConstraintsString( implode( ',', $constraints ) ) );
        $rsm->setTimePeriod( 'date_range', date( 'Ymd' ), date( 'Ymd' ) );
        $rsm->setSiteId( self::SITE );
        $rsm->setLimit( 100 );

        if ( ! empty( $query['sort'] ) ) {
            $rsm->setSorts( $rsm->sortStringToArray( $query['sort'] ) );
        }

        $rs = $rsm->getResults();

        $this->assertSame( [], (array) $rs->errors, "the '$widgetId' query did not resolve" );

        return (array) $rs->resultsRows;
    }

    /**
     * Where page views stopped, site-wide, shallowest first.
     *
     * Twelve page views are in the fixture and none of them may reach this: the
     * report is constrained to scroll events, and a page view counted here would
     * inflate every level.
     */
    public function testDeepestPointReachedInThresholdOrder(): void
    {
        $events = [];
        $users  = [];

        foreach ( $this->runWidget( 'depth' ) as $row ) {
            $events[ (int) $row['scrollDepth']['value'] ] = (int) $row['eventCount']['value'];
            $users[ (int) $row['scrollDepth']['value'] ]  = (int) $row['scrolledUsers']['value'];
        }

        $this->assertSame( [ 25 => 3, 50 => 2, 75 => 4, 90 => 1 ], $events,
            'each level counts the page views whose deepest point it was, shallowest first' );

        $this->assertSame( $events, $users,
            'one visitor per page view in the fixture, so scrolled users match' );
    }

    /**
     * The same per page -- which is where "how far do people read THIS" gets
     * answered. /b has only a 75 row because every scroll on it stopped there.
     */
    public function testDepthByPageSplitsTheFunnelPerPage(): void
    {
        $got = [];

        foreach ( $this->runWidget( 'pages' ) as $row ) {
            $got[ $row['pagePath']['value'] ][ (int) $row['scrollDepth']['value'] ]
                = (int) $row['eventCount']['value'];
        }

        foreach ( $got as &$levels ) {
            ksort( $levels );
        }

        ksort( $got );

        $this->assertSame( [
            '/a' => [ 25 => 3, 50 => 2, 90 => 1 ],
            '/b' => [ 75 => 4 ],
        ], $got );
    }

    /** The trend counts scroll events, not every event on the site. */
    public function testTheTrendCountsScrollEventsOnly(): void
    {
        $total = 0;

        foreach ( $this->runWidget( 'trend' ) as $row ) {
            $total += (int) $row['eventCount']['value'];
        }

        $this->assertSame( 10, $total,
            'ten deepest scroll events in the fixture; seven shallower ones and twelve page views that must not be counted' );
    }
}
