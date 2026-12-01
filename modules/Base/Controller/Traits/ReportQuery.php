<?php
namespace OWA\Module\Base\Controller\Traits;

use OWA\Module\Base\Classes\ReportQueryRunner;
use OWA\Module\Base\Classes\ResultSetManager;

/**
 * A report query (Classes\ReportQueryRunner): metrics by dimensions over a
 * period, of a Property or one of its Profiles.
 *
 * base.reportQueryAjax (Controller\ReportQueryAjax), which the report
 * widgets call, and POST base/v2/reports (Controller\ReportQueryRestV2).
 *
 * The query's parts are lists (ResultSetManager::QUERY_PARAMS), checked as
 * the PHP API checks them. A dimension filter keeps the rows whose value matches,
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
            // Declared once, where the PHP API checks them too.
            'metrics' => ResultSetManager::QUERY_PARAMS['metrics'] + [ 'required' => true ],
            ...array_diff_key( ResultSetManager::QUERY_PARAMS, [ 'metrics' => true ] ),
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

        $values = [];

        foreach ( array_keys( self::params() ) as $name ) {

            $values[ $name ] = $this->param( $name );
        }

        $runner = $this->reportQueryRunner( $values );
        $runner->setFilters( $dimensionFilters, $metricFilters );
        $runner->echoQuery( [ 'dimensionFilters' => $dimensionFilters, 'metricFilters' => $metricFilters ] );

        $response = $runner->run();

        return $this->answer( ReportQueryRunner::statusOf( $response ), ReportQueryRunner::errorOf( $response ), $response );
    }

    /**
     * The query of these values; action() gives it the filters.
     *
     * @param  array<string, mixed> $values
     * @return ReportQueryRunner
     */
    protected function reportQueryRunner( array $values ) {

        return new ReportQueryRunner( $values );
    }
}
