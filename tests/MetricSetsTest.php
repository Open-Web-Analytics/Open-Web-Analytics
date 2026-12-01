<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

/**
 * Which metric sets a Property offers.
 *
 * A report shows one dimension measured several ways. Those ways are metric
 * sets, and they are NOT configuration: which exist depends on the Property a
 * report is of, and a new one appears the moment somebody adds a goal. That is
 * why a report cannot enumerate them and why this is derived per Property.
 *
 * The interface draws them as tabs today. Nothing here is named after that,
 * because it is expected to change.
 */
final class MetricSetsTest extends TestCase
{
    public function testAPropertyAlwaysOffersTheDefaultSet(): void
    {
        if ( ! owa_test_db_available() ) {
            $this->markTestSkipped( 'reads site settings and goals' );
        }

        $sets = \OWA\Core\MetricSets::forProperty( 1 );

        $this->assertArrayHasKey( \OWA\Core\MetricSets::DEFAULT_KEY, $sets,
            'every Property measures usage, whatever else it has configured' );

        $default = $sets[ \OWA\Core\MetricSets::DEFAULT_KEY ];

        foreach ( [ 'label', 'metrics', 'chartMetric' ] as $key ) {
            $this->assertNotEmpty( $default[ $key ], "the default set has no $key" );
        }

        $this->assertContains( 'sessions', $default['metrics'] );
    }

    /**
     * No Property means no sets -- not a set with nothing in it, which would be
     * a default set measuring nobody.
     */
    public function testNoPropertyOffersNoSets(): void
    {
        $this->assertSame( [], \OWA\Core\MetricSets::forProperty( '' ) );
        $this->assertSame( [], \OWA\Core\MetricSets::forProperty( 0 ) );
    }

    /**
     * Every set is the same shape, whatever it came from.
     *
     * The renderer reads these keys off each one without asking where it came
     * from, so a goal-group set missing a chartMetric would chart nothing with
     * no error.
     */
    public function testEverySetHasTheSameShape(): void
    {
        if ( ! owa_test_db_available() ) {
            $this->markTestSkipped( 'reads site settings and goals' );
        }

        $sets = \OWA\Core\MetricSets::forProperty( 1 );

        $this->assertNotEmpty( $sets );

        foreach ( $sets as $key => $set ) {

            $this->assertSame( [ 'label', 'metrics', 'chartMetric' ], array_keys( $set ),
                "set '$key' is not the shape the renderer expects" );

            foreach ( [ 'label', 'chartMetric' ] as $field ) {
                $this->assertIsString( $set[ $field ], "set '$key' has a non-string $field" );
                $this->assertNotSame( '', $set[ $field ], "set '$key' has an empty $field" );
            }

            $this->assertIsList( $set['metrics'], "set '$key' has metrics that are not a list" );
            $this->assertNotSame( [], $set['metrics'], "set '$key' has no metrics" );
            $this->assertContainsOnly( 'string', $set['metrics'] );
        }
    }

    /**
     * A set carries no sort.
     *
     * The runtime sets always have, and nothing has ever read it: the one
     * template that looks does `$view->sort ?: $tab['sort']`, and all 20
     * reports with a grid declare their own sort, so the set's never applies.
     * The other 9 build no grid at all. Confirmed by blanking it in the legacy
     * shape and re-recording every report -- 55 of 55 unchanged.
     */
    public function testASetCarriesNoSort(): void
    {
        if ( ! owa_test_db_available() ) {
            $this->markTestSkipped( 'reads site settings and goals' );
        }

        foreach ( \OWA\Core\MetricSets::forProperty( 1 ) as $key => $set ) {

            $this->assertArrayNotHasKey( 'sort', $set,
                "set '$key' carries a sort, which nothing reads" );
        }
    }

    /**
     * A report is handed the sets, so a widget renderer can read them without
     * going back to the Property.
     */
    public function testAReportIsGivenItsMetricSets(): void
    {
        if ( ! owa_test_db_available() ) {
            $this->markTestSkipped( 'rendering a report loads the site list' );
        }

        $property = $this->aPropertyWithAProfile();

        $user = \OWA\Core\CoreAPI::getCurrentUser();
        $user->setRole( 'admin' );
        $user->setAuthStatus( true );

        $data = (array) ( new \OWA\Module\Base\Controller\Report(
            [ 'reportId' => 'pages', 'propertyId' => $property, 'period' => 'last_thirty_days' ] ) )->doAction();

        $this->assertArrayHasKey( 'metricSets', $data );
        $this->assertArrayHasKey( \OWA\Core\MetricSets::DEFAULT_KEY, $data['metricSets'] );
    }

    /**
     * A Property with an active goal event definition offers the Goals set, and
     * no other.
     *
     * 1.x's goal groups each added a set measuring goal{N}Completions and
     * goalValueAll, which v2 does not have -- a migrated goal put an unresolvable
     * "Sale" tab on every report. The set offered now measures goalEvents and
     * goalValue, which v2 reads off the goal event rows.
     */
    public function testAnActiveGoalEventDefinitionAddsTheGoalsSet(): void
    {
        if ( ! owa_test_db_available() ) {
            $this->markTestSkipped( 'OWA database not reachable.' );
        }

        $site = [ 'property_id' => $this->aPropertyWithAProfile() ];

        // Another active goal event on this Property already offers the set.
        $before = in_array( 'goals', array_keys( \OWA\Core\MetricSets::forProperty( $site['property_id'] ) ), true );

        $goal = \OWA\Core\CoreAPI::entityFactory( 'base.goal_event_definition' );
        $id   = $goal->generateId( 'goal_event:metric-sets-probe:' . uniqid( '', true ) );

        $goal->set( 'id', $id );
        $goal->set( 'property_id', $site['property_id'] );
        $goal->set( 'name', 'Metric sets probe' );
        $goal->set( 'goal_number', 1 );
        $goal->set( 'is_active', 1 );
        $goal->set( 'trigger_event_type', 'page_view' );
        $goal->set( 'creation_date', \OWA\Core\CoreAPI::getRequestTimestamp() );
        $goal->create();

        try {
            $keys = array_keys( \OWA\Core\MetricSets::forProperty( $site['property_id'] ) );
        } finally {
            \OWA\Core\CoreAPI::entityFactory( 'base.goal_event_definition' )->delete( $id );
        }

        $this->assertContains( 'goals', $keys );
        $this->assertSame( [], array_diff( $keys, [ 'site_usage', 'goals', 'ecommerce' ] ),
            'a set other than site usage, goals and e-commerce appeared' );

        $this->assertSame( $before,
            in_array( 'goals', array_keys( \OWA\Core\MetricSets::forProperty( $site['property_id'] ) ), true ),
            'with the probe goal event gone, the set is as it was' );
    }

    /** A Property that has a Profile, or the test is skipped. */
    private function aPropertyWithAProfile(): string
    {
        $db = \OWA\Core\CoreAPI::dbSingleton();
        $db->selectFrom( \OWA\Core\CoreAPI::entityFactory( 'base.site' )->getTableName() );
        $db->selectColumn( 'property_id' );

        foreach ( (array) $db->getAllRows() as $row ) {
            if ( ! empty( $row['property_id'] ) ) {
                return (string) $row['property_id'];
            }
        }

        $this->markTestSkipped( 'Needs a Profile with a Property.' );
    }
}
