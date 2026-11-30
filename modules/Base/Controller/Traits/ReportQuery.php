<?php
namespace OWA\Module\Base\Controller\Traits;

use OWA\Module\Base\Classes\ConstraintParts;
use OWA\Module\Base\Classes\ReportQueryRunner;
use OWA\Module\Base\Classes\ResultSetManager;

/**
 * A report query (Classes\ReportQueryRunner): metrics by dimensions over a
 * period, of a Property or one of its Profiles.
 *
 * base.reportQueryAjax (Controller\ReportQueryAjax), which the report
 * widgets call, and POST base/v2/reports (Controller\ReportQueryRestV2).
 *
 * Filters are parts. A dimension filter keeps the rows whose value matches,
 * before the metrics are counted; a metric filter keeps the rows whose
 * counted value matches.
 *
 * view_reports, and access to the Property the request names.
 */
trait ReportQuery {

    use \OWA\Core\PropertyScopedAccess;

    /**
     * @param array<string, mixed> $params
     */
    public function __construct( $params ) {

        $this->setRequiredCapability( 'view_reports' );

        parent::__construct( $params );
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function params() {

        $time = [ 'type' => 'integer', 'min' => 0, 'value' => '<unix time>' ];

        return [
            'propertyId' => [
                'type'        => 'property',
                'description' => 'The Property the report is of. Required unless siteId is given.',
            ],
            'siteId' => [
                'type'        => 'profile',
                'description' => 'One of the Property\'s Profiles, to report on it alone. Names the Property when propertyId is not given.',
            ],
            'metrics' => [
                'type'        => 'string',
                'value'       => '<metric>[,<metric>...]',
                'required'    => true,
                'description' => 'The metrics, separated by commas.',
            ],
            'dimensions' => [
                'type'        => 'string',
                'value'       => '<dimension>[,<dimension>...]',
                'description' => 'The dimensions to break the metrics down by, separated by commas.',
            ],
            'period' => [
                'type'        => 'select',
                'options'     => ( new \OWA\Module\Base\Classes\TimePeriod() )->getValidPeriods(),
                'description' => 'The reporting period: today when neither it nor dates are given; date_range with startDate and endDate.',
            ],
            'startDate' => [
                'type'        => 'date',
                'description' => 'The first day, with endDate.',
            ],
            'endDate' => [
                'type'        => 'date',
                'not_before'  => 'startDate',
                'description' => 'The last day, with startDate.',
            ],
            'startTime' => $time + [
                'description' => 'The start of a time range in Unix time, with endTime, in place of dates.',
            ],
            'endTime' => $time + [
                'description' => 'The end of a time range in Unix time, with startTime.',
            ],
            'dimensionFilters' => [
                'type'        => 'objects',
                'keys'        => [ 'dimension', 'operator', 'value' ],
                'value'       => '[{"dimension": <name>, "operator": <operator>, "value": <value>}, ...]',
                'description' => 'Conditions on dimensions, all of which a row meets. operator is == when left out; empty and notEmpty take no value.',
            ],
            'metricFilters' => [
                'type'        => 'objects',
                'keys'        => [ 'metric', 'operator', 'value' ],
                'value'       => '[{"metric": <name>, "operator": <operator>, "value": <number>}, ...]',
                'description' => 'Conditions on the metrics\' values for each row, all of which a row meets. operator is == when left out.',
            ],
            'segment' => [
                'type'        => 'string',
                'value'       => '<name><operator><value>[,...]',
                'description' => 'A segment: the sessions or visitors to count, written out as constraints.',
            ],
            'sort' => [
                'type'        => 'string',
                'value'       => '<name>[-][,...]',
                'description' => 'The sort order: names separated by commas, each followed by - for descending.',
            ],
            'page' => [
                'type'        => 'integer',
                'min'         => 1,
                'description' => 'The page of rows.',
            ],
            'resultsPerPage' => [
                'type'        => 'integer',
                'min'         => 1,
                'max'         => ReportQueryRunner::MAX_RESULTS_PER_PAGE,
                'description' => 'Rows per page.',
            ],
            'compare' => [
                'type'        => 'select',
                'options'     => \OWA\Module\Base\Classes\TimePeriod::getValidComparePeriods(),
                'description' => 'A period to compare with; date_range with compareStartDate and compareEndDate.',
            ],
            'compareStartDate' => [
                'type'        => 'date',
                'description' => 'The comparison\'s first day, with compare=date_range.',
            ],
            'compareEndDate' => [
                'type'        => 'date',
                'not_before'  => 'compareStartDate',
                'description' => 'The comparison\'s last day, with compare=date_range.',
            ],
            'rowValues' => [
                'type'        => 'object',
                'value'       => '{<dimension>: [<value>, ...], ...}',
                'description' => 'Only the rows with these values of the query\'s dimensions, at most ' . ReportQueryRunner::ROW_VALUES_LIMIT . ' values a dimension.',
            ],
        ];
    }

    /**
     * @return void
     */
    public function validate() {

        $range = new \OWA\Core\Validation\DateRange();

        $range->setValues( [
            'period'    => $this->param( 'period' ),
            'startDate' => $this->param( 'startDate' ),
            'endDate'   => $this->param( 'endDate' ),
        ] );

        $this->setValidation( 'dateRange', $range );

        $compare = new \OWA\Core\Validation\CompareRange();

        $compare->setValues( [
            'compare'          => $this->param( 'compare' ),
            'compareStartDate' => $this->param( 'compareStartDate' ),
            'compareEndDate'   => $this->param( 'compareEndDate' ),
        ] );

        $this->setValidation( 'compareRange', $compare );
    }

    /**
     * The result set (ReportQueryRunner::run()), with its status: 422 for a
     * query it refuses, 409 before the Property's first build, 503 when the
     * database could not answer.
     *
     * @return array<string, mixed> answer()'s data
     */
    public function action() {

        if ( (string) $this->param( 'propertyId' ) === '' && (string) $this->param( 'siteId' ) === '' ) {

            return $this->answer( 422, \OWA\Core\CoreAPI::t( 'Name the Property with propertyId, or a Profile with siteId.' ) );
        }

        $dimensionFilters = (array) ( $this->param( 'dimensionFilters' ) ?? [] );
        $metricFilters    = (array) ( $this->param( 'metricFilters' ) ?? [] );
        $problems         = self::filterProblems( $dimensionFilters, $metricFilters );

        if ( $problems ) {

            return $this->answer( 422, implode( ' ', $problems ) );
        }

        $values = [];

        foreach ( array_keys( self::params() ) as $name ) {

            $values[ $name ] = $this->param( $name );
        }

        $runner = $this->reportQueryRunner( $values, self::filtersAsText( $dimensionFilters, $metricFilters ) );
        $runner->echoQuery( [ 'dimensionFilters' => $dimensionFilters, 'metricFilters' => $metricFilters ] );

        $response = $runner->run();

        return $this->answer( ReportQueryRunner::statusOf( $response ), ReportQueryRunner::errorOf( $response ), $response );
    }

    /**
     * The query of these values and filters.
     *
     * @param  array<string, mixed> $values
     * @param  string               $constraints the filters as text
     * @return ReportQueryRunner
     */
    protected function reportQueryRunner( array $values, $constraints ) {

        return new ReportQueryRunner( $values, $constraints );
    }

    /**
     * Why the filters are refused: a dimension filter on something that is
     * not a dimension, a metric filter on something that is not a metric, an
     * operator that is not one, a missing value. Empty when they are taken.
     *
     * @param  array<mixed> $dimensionFilters
     * @param  array<mixed> $metricFilters
     * @return list<string>
     */
    public static function filterProblems( array $dimensionFilters, array $metricFilters ) {

        $metrics   = \OWA\Core\CoreAPI::getAllMetrics();
        $operators = array_keys( ResultSetManager::CONSTRAINT_OPERATORS );
        $problems  = [];

        foreach ( [ 'dimension' => $dimensionFilters, 'metric' => $metricFilters ] as $kind => $parts ) {

            foreach ( $parts as $part ) {

                $part     = (array) $part;
                $name     = trim( (string) ( $part[ $kind ] ?? '' ) );
                $operator = (string) ( $part['operator'] ?? '==' );
                $isMetric = array_key_exists( $name, $metrics );

                if ( $name === '' ) {

                    $problems[] = sprintf( \OWA\Core\CoreAPI::t( 'Each of %1$s names a %2$s.' ), $kind . 'Filters', $kind );

                } elseif ( $kind === 'dimension' && $isMetric ) {

                    $problems[] = sprintf( \OWA\Core\CoreAPI::t( '%s is a metric: filter it in metricFilters.' ), $name );

                } elseif ( $kind === 'metric' && ! $isMetric ) {

                    $problems[] = sprintf( \OWA\Core\CoreAPI::t( '%s is not a metric.' ), $name );

                } elseif ( ! in_array( $operator, $operators, true )
                        && ! ( $kind === 'dimension' && isset( ConstraintParts::EMPTY_TESTS[ $operator ] ) ) ) {

                    $problems[] = sprintf( \OWA\Core\CoreAPI::t( '%1$s is not an operator a %2$s filter takes.' ), $operator, $kind );

                } elseif ( ! isset( ConstraintParts::EMPTY_TESTS[ $operator ] ) && trim( (string) ( $part['value'] ?? '' ) ) === '' ) {

                    $problems[] = sprintf( \OWA\Core\CoreAPI::t( 'The filter on %s has no value.' ), $name );
                }
            }
        }

        return $problems;
    }

    /**
     * The filters as the text ResultSetManager reads (ConstraintParts::toText()).
     *
     * @param  array<mixed> $dimensionFilters
     * @param  array<mixed> $metricFilters
     * @return string
     */
    public static function filtersAsText( array $dimensionFilters, array $metricFilters ) {

        $metricParts = array_map( static function ( $part ) {

            $part = (array) $part;
            $part['dimension'] = $part['metric'] ?? '';
            unset( $part['metric'] );

            return $part;
        }, $metricFilters );

        return implode( ',', array_filter( [
            ConstraintParts::toText( $dimensionFilters ),
            ConstraintParts::toText( $metricParts ),
        ], static fn ( $text ) => $text !== '' ) );
    }
}
