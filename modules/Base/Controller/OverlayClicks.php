<?php
namespace OWA\Module\Base\Controller;

/**
 * GET base/overlay/clicks: the heatmap overlay's clicks (OverlayLauncher), a
 * report query (Classes\ReportQueryRunner) signed in by the overlay's token
 * (Controller\Rest\Overlay). The token binds the query
 * (Core\OverlayToken::SCOPE), its pagePath or pagePathPlusQuery the
 * resource. The query is the heatmap's, of that page; no other is asked here.
 * Reports are otherwise asked of base.reportQueryAjax and POST base/v2/reports.
 *
 * view_reports, and access to the Property the request names. A siteId
 * filters to that Profile.
 */
class OverlayClicks extends \OWA\Core\Controller\Rest\Overlay {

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
            'pagePath' => [
                'type'        => 'string',
                'value'       => '<path>',
                'description' => 'The page, by its path: the clicks of every query string of it. Or pagePathPlusQuery.',
            ],
            'pagePathPlusQuery' => [
                'type'        => 'string',
                'value'       => '<path and query string>',
                'description' => 'The page, by its path and query string. Or pagePath.',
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
            'page' => [
                'type'        => 'integer',
                'min'         => 1,
                'description' => 'The page of rows.',
            ],
            'resultsPerPage' => [
                'type'        => 'integer',
                'min'         => 1,
                'max'         => \OWA\Module\Base\Classes\ReportQueryRunner::MAX_RESULTS_PER_PAGE,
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
            'overlayToken' => [
                'type'        => 'string',
                'value'       => '<token>',
                'description' => 'The credential of a heatmap overlay\'s link.',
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

        if ( (string) $this->param( 'pagePath' ) === '' && (string) $this->param( 'pagePathPlusQuery' ) === '' ) {

            return $this->answer( 422, \OWA\Core\CoreAPI::t( 'Name the page with pagePath or pagePathPlusQuery.' ) );
        }

        $response = $this->runner()->run();

        return $this->answer( \OWA\Module\Base\Classes\ReportQueryRunner::statusOf( $response ),
            \OWA\Module\Base\Classes\ReportQueryRunner::errorOf( $response ), $response );
    }

    /**
     * The request's query: a siteId is a filter.
     *
     * @return \OWA\Module\Base\Classes\ReportQueryRunner
     */
    protected function runner() {

        $values = [];

        foreach ( array_keys( self::params() ) as $name ) {

            $values[ $name ] = $this->param( $name );
        }

        // The heatmap's query, of the one page the token was minted for: its
        // clicks, by position, ordered by position alone -- a group's count
        // can change between pages when the cube is rebuilt, its position
        // cannot.
        $values['metrics']        = [ 'eventCount' ];
        $values['dimensions']     = OverlayLauncher::HEATMAP_DIMENSIONS;
        $values['sort']           = array_map( static fn ( $name ) => [ 'name' => $name ], OverlayLauncher::HEATMAP_DIMENSIONS );
        $values['resultsPerPage'] = $values['resultsPerPage'] ?? 1000;

        $page = (string) $this->param( 'pagePath' ) !== ''
            ? [ 'dimension' => 'pagePath', 'value' => (string) $this->param( 'pagePath' ) ]
            : [ 'dimension' => 'pagePathPlusQuery', 'value' => (string) $this->param( 'pagePathPlusQuery' ) ];

        $runner = new \OWA\Module\Base\Classes\ReportQueryRunner( $values );
        $runner->setFilters( [ $page, [ 'dimension' => 'eventName', 'value' => 'click' ] ] );

        return $runner;
    }
}
