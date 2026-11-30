<?php
namespace OWA\Module\Base\Controller;

/**
 * GET base/v1/reports: the heatmap overlay's clicks (OverlayLauncher), a
 * report query (Classes\ReportQueryRunner) signed in by the overlay's token
 * alone. The token binds the query (Core\OverlayToken::SCOPE), its
 * constraints the resource. Reports are otherwise asked of
 * base.reportQueryAjax and POST base/v2/reports.
 *
 * report_name (also the path segment after reports/) is refused.
 */
class ReportsRest extends \OWA\Core\ReportController {

    /** A siteId filters to that Profile. */
    protected $filters_by_site = true;

    public function __construct($params) {

        parent::__construct($params);
        $this->setRequiredCapability('view_reports');

        // The overlay runs on the tracked site, which holds no OWA session.
        $this->setAuthMethods( [ 'overlay_token' ] );
    }

    /** The most rows a request may ask for a page of (ReportQueryRunner). */
    const MAX_RESULTS_PER_PAGE = \OWA\Module\Base\Classes\ReportQueryRunner::MAX_RESULTS_PER_PAGE;

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function params() {

        $text = [ 'type' => 'string', 'value' => '<text>' ];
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
            'constraints' => $text + [
                'value'       => '<name><operator><value>[,...]',
                'description' => 'Conditions on dimensions and metrics, separated by commas (Classes\\ConstraintParts).',
            ],
            'sort' => $text + [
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
            // No named report is served; a name, also the path segment after reports/, is refused.
            'report_name' => [
                'retired'     => \OWA\Core\CoreAPI::t( 'report_name is not supported. Ask for metrics and dimensions instead.' ),
            ],
            'overlayToken' => [
                'type'        => 'string',
                'value'       => '<token>',
                'description' => 'The credential of a heatmap overlay\'s link.',
            ],
        ];
    }

    /**
     * `format`, which the heatmap overlay's link carries. Every answer is JSON.
     *
     * @return array<string, string>
     */
    public static function passThroughParams() {

        return [ 'format' => 'Carried by the heatmap overlay\'s link. Every answer is JSON.' ];
    }

    public function validate() {
        
        /*
         * The same range rule the web path enforces, from the same place, so the
         * two cannot drift on what a date range is.
         *
         * Applied to every report this controller serves, not just the generic
         * resultset branch.
         */
        $range = new \OWA\Core\Validation\DateRange();

        $range->setValues( [
            'period'    => $this->param('period'),
            'startDate' => $this->param('startDate'),
            'endDate'   => $this->param('endDate'),
        ] );

        $this->setValidation( 'dateRange', $range );

        $compare = new \OWA\Core\Validation\CompareRange();

        $compare->setValues( [
            'compare'          => $this->param('compare'),
            'compareStartDate' => $this->param('compareStartDate'),
            'compareEndDate'   => $this->param('compareEndDate'),
        ] );

        $this->setValidation( 'compareRange', $compare );

        // A missing metrics, a period not in the list and any report_name are refused before this, by params().
    }
    
    /**
     * The overlay's query (ReportQueryRunner::run()).
     *
     * @return void
     */
    public function action() {

        $this->set( 'response', $this->runner()->run() );
    }

    /**
     * 200 with the result set; 422 for a query it refuses, 409 before the
     * Property's first build, 503 when the database could not answer
     * (ReportQueryRunner::statusOf()).
     *
     * @return void
     */
    public function success() {

        // set() writes the view's data; get() reads a request parameter.
        $this->restResponse( \OWA\Module\Base\Classes\ReportQueryRunner::statusOf( $this->data['response'] ?? null ), 'response' );
    }

    public function errorAction() {

        $this->restResponse( 422 );
    }

    /**
     * The request's query.
     *
     * @return \OWA\Module\Base\Classes\ReportQueryRunner
     */
    public function runner() {

        $values = [];

        foreach ( array_keys( self::params() ) as $name ) {

            if ( $name !== 'report_name' ) {

                $values[ $name ] = $this->param( $name );
            }
        }

        return new \OWA\Module\Base\Classes\ReportQueryRunner( $values, (string) $this->param( 'constraints' ) );
    }

    /**
     * The request's query, set up and not yet run (ReportQueryRunner::resultSetManager()).
     *
     * @param  array<string, mixed> $overrides
     * @return \OWA\Module\Base\Classes\ResultSetManager|false
     */
    public function resultSetManager( array $overrides = [] ) {

        return $this->runner()->resultSetManager( $overrides );
    }

    /**
     * The request's result set (ReportQueryRunner::getResultSet()).
     *
     * @return object|false
     */
    public function getResultSet() {

        return $this->runner()->getResultSet();
    }
}
