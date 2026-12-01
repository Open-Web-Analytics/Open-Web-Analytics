<?php
namespace OWA\Module\Base\Classes;

/**
 * A segment: WHICH people a report is drawn for.
 *
 * WHAT A SEGMENT IS, AND WHAT IT IS NOT
 *
 * It selects SUBJECTS -- visitors or visits -- through an outer query, and the
 * report is then drawn over everything those subjects did. It is deliberately
 * not a filter on the report's own rows, and the difference is not academic.
 *
 * Constraining a funnel's own rows with `medium==organic` would drop
 * every step a subject reached on some other medium, and the funnel would
 * collapse for reasons that have nothing to do with the funnel. Constraining a
 * list of a visitor's activity the same way would hide exactly the activity of
 * the people the segment asked for. So a segment picks the users and then shows all of
 * their activity.
 *
 * WHY IT RUNS THROUGH ResultSetManager
 *
 * Because a dimension does not resolve to a column on any one table. `medium`
 * is denormalized onto the fact row, but `browserType` resolves to
 * ua_via_.browser_type and `city` to location_dim_via_.city -- each needing a
 * join the result-set manager already knows how to build. Hand-rolling the
 * segment SQL would mean reimplementing that, and it would drift.
 *
 * It also means a segment accepts exactly the filters every other report
 * does: validated against the registry, resolved through the same joins, and
 * refused the same way when a name does not exist.
 */
class ReportSegment {

    /**
     * The request parameters that scope a report drawn by its rows action
     * (Controller\Traits\ReportRows): the Property or Profile and the dates.
     */
    const SCOPE = [ 'propertyId', 'siteId', 'period', 'startDate', 'endDate',
        'startTime', 'endTime', 'compare', 'compareStartDate', 'compareEndDate' ];


    /**
     * How many subjects a segment may select before it refuses.
     *
     * The ids travel back into the report's own query as an IN list, so this
     * bounds the statement rather than expressing a view about how big a
     * segment is allowed to be.
     */
    const LIMIT = 10000;

    /**
     * Dimension groups the picker does not offer.
     *
     * `site` IS offered: a report is of a Property, so "the people seen on this
     * Profile" is a segment worth asking for.
     *
     * `time`: the reporting period already bounds the report, and a date inside
     * the SEGMENT means something almost nobody intends -- the segment selects
     * PEOPLE, so `date==20260825` picks everyone active that day and then shows
     * their activity across the whole period. It reads like "the report for
     * that day" and is not.
     */
    const EXCLUDED_GROUPS = [ 'time' ];

    /** The dimension that names each kind of subject. */
    const SUBJECT_DIMENSIONS = [
        'visitor' => 'clientId',
        'session' => 'sessionId',
    ];

    /** @var string */
    private $propertyId;
    /** @var string|null a period name */
    private $period;
    /** @var string|null yyyymmdd */
    private $startDate;
    /** @var string|null yyyymmdd */
    private $endDate;
    /** @var array{dimensionFilters: mixed, metricFilters: mixed} the filters that select the subjects, as parts */
    private $filters;

    /** @var string|null Why the segment selected nobody, when that was a refusal rather than a result. */
    private $error = null;

    /**
     * @param string      $propertyId  the Property the report is of
     * @param string|null $period      a period name
     * @param string|null $startDate   yyyymmdd
     * @param string|null $endDate     yyyymmdd
     * @param array<mixed> $filters    dimensionFilters and metricFilters, as parts (ResultSetManager::setFilters())
     */
    public function __construct( $propertyId, $period, $startDate, $endDate, array $filters = [] ) {

        $this->propertyId  = (string) $propertyId;
        $this->period      = $period;
        $this->startDate   = $startDate;
        $this->endDate     = $endDate;
        $this->filters     = [
            'dimensionFilters' => $filters['dimensionFilters'] ?? [],
            'metricFilters'    => $filters['metricFilters'] ?? [],
        ];
    }

    /**
     * The reader's filters as a rows action's JSON body gives them:
     * dimensionFilters and metricFilters, each a list of parts. Anything else
     * is kept as it came, for the query to refuse (ResultSetManager::
     * setFilters()). A report page reads none: its rows are fetched again,
     * filtered, by its rows action.
     *
     * @param  callable(string): mixed $param a request parameter by name
     * @return array{dimensionFilters: mixed, metricFilters: mixed}
     */
    public static function filtersFrom( callable $param ) {

        $out = [];

        foreach ( [ 'dimensionFilters', 'metricFilters' ] as $field ) {

            $value         = $param( $field );
            $out[ $field ] = $value === null || $value === '' || $value === false ? [] : $value;
        }

        return $out;
    }

    /**
     * Whether the reader has actually asked for a segment.
     *
     * @return bool
     */
    public function isApplied() {

        return $this->filters['dimensionFilters'] !== [] || $this->filters['metricFilters'] !== [];
    }

    /**
     * The filters that select the subjects: dimensionFilters and metricFilters.
     *
     * @return array{dimensionFilters: mixed, metricFilters: mixed}
     */
    public function getFilters() {

        return $this->filters;
    }

    /**
     * Why the segment came back empty, if it was refused rather than unmatched.
     *
     * A report must say so instead of quietly drawing itself unsegmented, and
     * equally instead of drawing zeroes that read as "nobody did this".
     *
     * @return string|null
     */
    public function getError() {

        return $this->error;
    }

    /**
     * What the filter control may constrain on.
     *
     * The authority is the reporting stack, not a list written out here: a list
     * of our own would offer names the segment then refuses.
     *
     * The query layer's own lists (ResultSetManager::relatedDimensions(),
     * relatedMetrics()), from the registry for this Property: no query.
     *
     * @return array{dimensions: array<mixed>, metrics: array<mixed>} in the shape the picker reads
     */
    public function options() {

        $rsm = new ResultSetManager;
        $rsm->setPropertyId( $this->propertyId );

        try {

            $dimensions = $rsm->relatedDimensions();
            $metrics    = $rsm->relatedMetrics();

        } catch ( \Throwable $e ) {

            // A picker is decoration: it must never be the reason a report cannot render.
            \OWA\Core\CoreAPI::notice( 'Could not build segment filter options: ' . $e->getMessage() );

            return [ 'dimensions' => [], 'metrics' => [] ];
        }

        foreach ( self::EXCLUDED_GROUPS as $group ) {

            unset( $dimensions[ $group ] );
        }

        return [
            'dimensions' => $dimensions,
            'metrics'    => $metrics,
        ];
    }

    /**
     * The subjects this segment selects.
     *
     * Three distinct answers, and a caller must tell them apart:
     *
     *   null     no segment was asked for -- do not restrict anything
     *   array()  a segment was asked for and selected nobody, OR was refused
     *            (getError() says which)
     *   ids      restrict to these
     *
     * The cap REFUSES rather than truncating. A silently shortened id list
     * would answer with a report that looks complete and covers a fraction of
     * the people in it, which is the wrong-but-plausible number that is worse
     * than an error.
     *
     * @param string $scope visitor|session
     * @return list<mixed>|null
     */
    public function subjects( $scope ) {

        $this->error = null;

        if ( ! $this->isApplied() ) {

            return null;
        }

        $dimension = isset( self::SUBJECT_DIMENSIONS[ $scope ] )
                   ? self::SUBJECT_DIMENSIONS[ $scope ]
                   : self::SUBJECT_DIMENSIONS['visitor'];

        $rsm = new ResultSetManager;

        $rsm->setMetrics( [ 'sessions' ] );
        $rsm->setDimensions( [ $dimension ] );
        $rsm->setPropertyId( $this->propertyId );
        $rsm->setTimePeriod( $this->period, $this->startDate, $this->endDate );
        $rsm->setFilters( $this->filters['dimensionFilters'], $this->filters['metricFilters'] );
        // One more than the cap, and no more: a page's limit reads ten pages
        // ahead (ResultSetManager), 100,010 subjects into PHP to tell 10,001.
        $rsm->setRowWindow( 0, self::LIMIT + 1 );

        $results = $rsm->getResults();

        // The constraint itself was refused -- an unknown dimension, a missing
        // value. Say so instead of quietly showing an unsegmented report.
        if ( ! empty( $results->request_errors ) ) {

            $this->error = implode( ' ', $results->request_errors );

            return [];
        }

        $ids = [];

        foreach ( (array) $results->resultsRows as $row ) {

            if ( isset( $row[ $dimension ]['value'] ) ) {

                $ids[] = $row[ $dimension ]['value'];
            }
        }

        if ( count( $ids ) > self::LIMIT ) {

            $this->error = sprintf(
                $scope === 'session'
                    ? \OWA\Core\CoreAPI::t( 'This segment selects more than %s sessions. Narrow it -- a report drawn from '
                        . 'part of them would look complete and cover a fraction of the people in it.' )
                    : \OWA\Core\CoreAPI::t( 'This segment selects more than %s visitors. Narrow it -- a report drawn from '
                        . 'part of them would look complete and cover a fraction of the people in it.' ),
                number_format( self::LIMIT )
            );

            return [];
        }

        return $ids;
    }

    /**
     * The reporting period as yyyymmdd bounds.
     *
     * Resolved through timePeriod, the same class the result-set manager uses,
     * so a report and one beside it cannot disagree about what "last thirty
     * days" means.
     *
     * @return array{start: int|string, end: int|string}|null
     */
    public function bounds() {

        $timePeriod = new \OWA\Module\Base\Classes\TimePeriod();

        if ( $this->startDate && $this->endDate ) {

            $timePeriod->set( 'date_range', [
                'startDate' => $this->startDate,
                'endDate'   => $this->endDate,
            ] );

        } elseif ( $this->period ) {

            $timePeriod->set( $this->period );

        } else {

            return null;
        }

        $start = $timePeriod->startDate->get( 'yyyymmdd' );
        $end   = $timePeriod->endDate->get( 'yyyymmdd' );

        return ( $start && $end ) ? [ 'start' => $start, 'end' => $end ] : null;
    }
}
