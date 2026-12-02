<?php
namespace OWA\Core;

/**
 * The metric sets a Property offers.
 *
 * A report shows one dimension measured several ways -- site usage, and
 * e-commerce where the Property has it. Those are METRIC SETS. The interface currently draws them as
 * tabs; that is a presentation choice and is expected to change, so nothing
 * here is named after it.
 *
 * They are NOT configuration and a report cannot enumerate them: which sets
 * exist depends on the Property a report is of. So they are derived here, per
 * Property, and merged with whatever a report declares.
 *
 *
 * @phpstan-type MetricSet array{label: string, metrics: list<string>, chartMetric: string}
 *         metrics is a list of metric names, as a report query takes it
 */
class MetricSets {

    /**
     * The set every site has.
     *
     * Named rather than inlined because it is also the answer to "what does a
     * report show when the site has nothing else configured".
     */
    const DEFAULT_KEY = 'site_usage';

    /**
     * Every metric set, in the order a report shows them. forProperty() says
     * which of them a Property has; SHOWN_WHEN says it in words.
     *
     * Each is: label, metrics, chartMetric.
     */
    const SETS = [
        self::DEFAULT_KEY => [
            'label'       => 'Site Usage',
            'metrics'     => [ 'sessions', 'engagementRate', 'pageViewsPerSession', 'averageEngagementTimePerSession', 'totalUsers' ],
            'chartMetric' => 'sessions',
        ],
        'goals' => [
            'label'       => 'Goals',
            'metrics'     => [ 'sessions', 'goalEvents', 'goalValue', 'goalEventsPerSession' ],
            'chartMetric' => 'goalEvents',
        ],
        'ecommerce' => [
            'label'       => 'Ecommerce',
            'metrics'     => [ 'sessions', 'transactions', 'transactionRevenue', 'revenuePerSession', 'revenuePerTransaction', 'ecommerceConversionRate' ],
            'chartMetric' => 'transactions',
        ],
    ];

    /**
     * When a Property has each set: the conditions forProperty() tests, in
     * the words of the screens. A setting is named by its label.
     */
    const SHOWN_WHEN = [
        self::DEFAULT_KEY => 'Always',
        'goals'           => 'The Property has an active goal event definition',
        'ecommerce'       => '**e-commerce Reporting** is on for the Property',
    ];

    /**
     * One of SETS with its label in the locale in use. The labels are a
     * Strings::LABEL_TABLES table, catalogued from SETS.
     *
     * @param  string $key
     * @return MetricSet
     */
    public static function translatedSet( $key ) {

        $set          = self::SETS[ $key ];
        $set['label'] = \OWA\Core\Strings::translate( $set['label'] );

        return $set;
    }

    /**
     * Every metric set available for a Property, keyed by name.
     *
     * Each is: label, metrics, chartMetric.
     *
     * `sort` is deliberately absent: every report with a grid declares its own
     * sort.
     *
     * @param string|int $propertyId
     * @return array<string, MetricSet>
     */
    public static function forProperty( $propertyId ) {

        $sets = [];

        if ( ! $propertyId ) {

            return $sets;
        }

        $sets[ self::DEFAULT_KEY ] = self::translatedSet( self::DEFAULT_KEY );

        /*
         * Goal events, when the Property has an active goal event definition to
         * add them. goalEvents counts the is_goal_event rows the marking added,
         * one per definition an event met.
         */
        if ( self::hasActiveGoalEventDefinition( $propertyId ) ) {

            $sets['goals'] = self::translatedSet( 'goals' );
        }

        if ( \OWA\Core\CoreAPI::getSetting( 'base', 'enableEcommerceReporting', 'property', (string) $propertyId ) ) {

            $sets['ecommerce'] = self::translatedSet( 'ecommerce' );
        }

        return $sets;
    }

    /**
     * Whether a Property has at least one active goal event definition.
     *
     * @param string|int $propertyId
     * @return bool
     */
    protected static function hasActiveGoalEventDefinition( $propertyId ) {

        $row = \OWA\Core\CoreAPI::dbSingleton()->get_row(
            sprintf( 'SELECT 1 AS present FROM %s WHERE property_id = ? AND is_active = 1 LIMIT 1',
                \OWA\Core\CoreAPI::entityFactory( 'base.goal_event_definition' )->getTableName() ),
            [ (string) $propertyId ] );

        return ! empty( $row['present'] );
    }

}
