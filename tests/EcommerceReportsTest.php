<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/PropertyFixtures.php';
require_once __DIR__ . '/ReportWidgetRunner.php';

use OWA\Module\Base\Classes\Cube\Cubes;

/**
 * The ecommerce reports -- Average Order Value, Conversion Rate and Total
 * Revenue -- each a trend by day and a grid by attributed channel. This runs
 * their own widget queries, from reports/<id>.json, against a fixture cube.
 *
 * Nine sessions in three channels, each with a page view:
 *
 *   Organic Search  4 sessions   one with purchases of 3000 and 4000; one with
 *                                9999 of revenue on its page view; one with a
 *                                refund of 500
 *   Referral        3 sessions   one with a purchase of 5000
 *   Direct          2 sessions   no purchase
 *
 *   revenue          Organic 7000, Referral 5000
 *   order value      Referral 5000, Organic 3500 -- the other order
 *   conversion rate  Referral 1/3, Organic 1/4, Direct 0
 *
 * Organic's two purchases are in ONE session, so transactions over sessions
 * would give it 2/4 and put it above Referral.
 */
final class EcommerceReportsTest extends TestCase
{

    use ReportWidgetRunner;

    const SITE     = 'owa-ecommerce-reports-site';
    const PROPERTY = 7775000000000144;

    const VISITOR = 7775100000000144;
    const SESSION = 8885100000000144;

    /** channel => each session's events beyond its page view: [event_type, revenue] */
    const SESSIONS = [
        'Organic Search' => [
            [ [ 'purchase', 3000 ], [ 'purchase', 4000 ] ],
            [ [ 'page_view', 9999 ] ],
            [ [ 'refund', 500 ] ],
            [],
        ],
        'Referral' => [
            [ [ 'purchase', 5000 ] ],
            [],
            [],
        ],
        'Direct' => [
            [],
            [],
        ],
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
            'name'          => 'Ecommerce reports fixture',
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
            'name'        => 'Ecommerce reports fixture profile',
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

    /** A page view per session, then its other events, all stamped with its channel. */
    private static function seedRows(): void
    {

        $day = (int) date( 'Ymd' );
        $ts  = time() * 1000000;
        $n   = 0;
        $who = 0;

        foreach ( self::SESSIONS as $channel => $sessions ) {

            foreach ( $sessions as $events ) {

                $visitor = self::VISITOR + $who;
                $session = self::SESSION + $who;
                $who++;

                foreach ( array_merge( [ [ 'page_view', null ] ], $events ) as [ $type, $revenue ] ) {

                    $event = Cubes::entityFor( self::PROPERTY );

                    $event->setProperties( [
                        'id'                 => 920000 + $n,
                        'event_type'         => $type,
                        'site_id'            => self::SITE,
                        'visitor_id'         => $visitor,
                        'session_id'         => $session,
                        'prior_sessions'     => 0,
                        'ts'                 => $ts + $n,
                        'yyyymmdd'           => $day,
                        'page_path'          => $type === 'purchase' ? '/checkout' : '/shop',
                        'revenue'            => $revenue,
                        'attributed_channel' => $channel,
                    ] );

                    if ( ! $event->create() ) {
                        throw new \RuntimeException( sprintf(
                            'seeding the fixture cube failed (%s): %s', $type,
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

        foreach ( [ '', '_rebuild', '_computed', '_lists' ] as $suffix ) {
            $db->query( sprintf( 'DROP TABLE IF EXISTS %s%s', Cubes::tableFor( self::PROPERTY ), $suffix ) );
        }
    }

    /**
     * The grid's rows in the order the report gives them, as
     * [channel, value of each metric].
     *
     * @return list<array{0: string, 1: array<string, float>}>
     */
    private function grid( string $reportId, array $metrics ): array
    {

        $out = [];

        foreach ( $this->runWidget( $reportId, 'dim', self::SITE ) as $row ) {

            $values = [];

            foreach ( $metrics as $metric ) {
                $values[ $metric ] = (float) $row[ $metric ]['value'];
            }

            $out[] = [ (string) $row['attributedChannel']['value'], $values ];
        }

        return $out;
    }

    /** The trend's one day: the fixture is all today. */
    private function trendValue( string $reportId, string $metric ): float
    {

        $rows = $this->runWidget( $reportId, 'trend', self::SITE );

        $this->assertCount( 1, $rows, 'one day of fixture' );

        return (float) $rows[0][ $metric ]['value'];
    }

    /**
     * Revenue over purchases, per channel, highest first: Referral's one
     * purchase of 5000, then Organic's 7000 over two. The 9999 on a page view
     * and the 500 refund are not purchases and change neither.
     */
    public function testAverageOrderValueIsRevenueOverTransactionsPerChannel(): void
    {

        $this->assertSame( [
            [ 'Referral', [ 'revenuePerTransaction' => 5000.0 ] ],
            [ 'Organic Search', [ 'revenuePerTransaction' => 3500.0 ] ],
        ], $this->grid( 'avg-order-value', [ 'revenuePerTransaction' ] ) );

        $this->assertSame( 4000.0, $this->trendValue( 'avg-order-value', 'revenuePerTransaction' ),
            '12000 over three purchases' );
    }

    /**
     * Purchasing sessions over sessions, per channel, highest first. Organic
     * is 1/4, not 2/4: its two purchases are in one session.
     */
    public function testConversionRateCountsSessionsThatPurchased(): void
    {

        $this->assertSame( [
            [ 'Referral', [ 'sessions' => 3.0, 'ecommerceConversionRate' => 0.3333 ] ],
            [ 'Organic Search', [ 'sessions' => 4.0, 'ecommerceConversionRate' => 0.25 ] ],
            [ 'Direct', [ 'sessions' => 2.0, 'ecommerceConversionRate' => 0.0 ] ],
        ], $this->grid( 'ecommerce-conversion-rate', [ 'sessions', 'ecommerceConversionRate' ] ) );

        $this->assertSame( 0.2222, $this->trendValue( 'ecommerce-conversion-rate', 'ecommerceConversionRate' ),
            'two purchasing sessions of nine' );
    }

    /**
     * Revenue per channel, highest first, from purchases only. Organic is
     * 7000: the refund is neither subtracted (6500) nor added (7500), and the
     * page view's 9999 is not counted.
     */
    public function testRevenueSumsPurchasesPerChannel(): void
    {

        $this->assertSame( [
            [ 'Organic Search', [ 'transactionRevenue' => 7000.0 ] ],
            [ 'Referral', [ 'transactionRevenue' => 5000.0 ] ],
        ], $this->grid( 'revenue', [ 'transactionRevenue' ] ) );

        $this->assertSame( 12000.0, $this->trendValue( 'revenue', 'transactionRevenue' ) );
    }
}
