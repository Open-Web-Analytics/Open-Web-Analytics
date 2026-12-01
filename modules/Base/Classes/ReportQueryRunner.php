<?php
namespace OWA\Module\Base\Classes;

/**
 * A report query: metrics by dimensions over a period, filtered, sorted and
 * paged, with an optional comparison period. What base.reportQueryAjax,
 * POST base/v2/reports (Controller\Traits\ReportQuery) and the heatmap
 * overlay's GET base/overlay/clicks (Controller\OverlayClicks) answer with.
 *
 * Built from the request's values, by the names Traits\ReportQuery
 * declares, and its filters: parts (setFilters()), or text where they came
 * on a link (the overlay's).
 */
class ReportQueryRunner {

    /** The most rows a trend's comparison query reads. */
    const COMPARE_ROW_LIMIT = 1000;

    /**
     * The most rows a request may ask for a page of. A page is read into PHP;
     * the widgets that need most ask for 1000.
     */
    const MAX_RESULTS_PER_PAGE = 1000;

    /** The most values `rowValues` may name for one dimension. */
    const ROW_VALUES_LIMIT = 25;

    /** @var array<string, mixed> name => value */
    private $values;

    /** @var string the filters as text, from a link */
    private $constraints;

    /** @var array{0: mixed, 1: mixed}|null dimension and metric filters, as parts */
    private $filters = null;

    /** @var array<string, list<array<string, string>>>|null the filters the result set's query echoes; null for links */
    private $echo_filters = null;

    /** @var int|null statements the database had refused when this query began */
    private $refused_before = null;

    /**
     * @param array<string, mixed> $values      the request's values: propertyId, siteId, metrics,
     *                                          dimensions, period, startDate, endDate, startTime,
     *                                          endTime, segment, sort, page, resultsPerPage, compare,
     *                                          compareStartDate, compareEndDate, rowValues; metrics,
     *                                          dimensions, sort and segment as lists
     *                                          (ResultSetManager::QUERY_PARAMS)
     * @param string               $constraints the filters as text, where they came on a link
     */
    public function __construct( array $values, $constraints = '' ) {

        $this->values      = $values;
        $this->constraints = (string) $constraints;
    }

    /**
     * Filter the query by parts, as ResultSetManager::setFilters() takes them.
     *
     * @param  mixed $dimensionFilters
     * @param  mixed $metricFilters
     * @return void
     */
    public function setFilters( $dimensionFilters, $metricFilters = [] ) {

        $this->filters = [ $dimensionFilters, $metricFilters ];
    }

    /**
     * The result set answers with its query (`query`, the filters as these
     * parts) in place of the v1 links (self, next, previous).
     *
     * @param  array<string, list<array<string, string>>> $filters field => parts, as the request gave them
     * @return void
     */
    public function echoQuery( array $filters ) {

        $this->echo_filters = $filters;
    }

    /**
     * A value of the request; null when not given.
     *
     * @param  string $name
     * @return mixed
     */
    private function value( $name ) {

        return $this->values[ $name ] ?? null;
    }

    /**
     * The Property the request names, or else the one its siteId belongs to; '' for neither.
     *
     * @return string
     */
    public function propertyOfRequest() {

        return (string) ( $this->value( 'propertyId' )
            ?: \OWA\Module\Base\Classes\Cube\Cubes::propertyIdForSite( (string) $this->value( 'siteId' ) ) );
    }

    /**
     * The result set: not ready when the Property has no cube yet,
     * unavailable when a statement was refused or timed out, else the rows.
     *
     * @return object
     */
    public function run() {

        $readiness = $this->value( 'propertyId' ) || $this->value( 'siteId' )
            ? \OWA\Module\Base\Classes\Cube\Status::readinessOfProperty( $this->propertyOfRequest() ) : null;

        if ( $readiness ) {

            $response = new \OWA\Module\Base\Classes\PaginatedResultSet();
            $response->notReady = $readiness;

            return $response;
        }

        $response = $this->getResultSet();

        if ( $this->wasRefused() ) {

            $response = new \OWA\Module\Base\Classes\PaginatedResultSet();
            $response->unavailable = \OWA\Core\CoreAPI::t( 'The database could not answer this report. Try again in a moment.' );
        }

        return $response;
    }

    /**
     * The status a result set answers with: 422 for a request it refused,
     * 409 before the Property's first build, 503 when the database could not
     * answer, else 200.
     *
     * @param  mixed $response
     * @return int
     */
    public static function statusOf( $response ) {

        if ( is_object( $response ) && ! empty( $response->request_errors ) ) {

            return 422;
        }

        if ( is_object( $response ) && ! empty( $response->notReady ) ) {

            return 409;
        }

        if ( is_object( $response ) && ! empty( $response->unavailable ) ) {

            return 503;
        }

        return 200;
    }

    /**
     * The message of a result set statusOf() refuses; null for none.
     *
     * @param  mixed $response
     * @return string|null
     */
    public static function errorOf( $response ) {

        if ( ! is_object( $response ) ) {

            return null;
        }

        if ( ! empty( $response->request_errors ) ) {

            return implode( ' ', array_map( 'strval', (array) $response->request_errors ) );
        }

        if ( ! empty( $response->notReady ) ) {

            return \OWA\Core\CoreAPI::t( 'Reporting for this Property is not ready yet.' );
        }

        if ( ! empty( $response->unavailable ) ) {

            return (string) $response->unavailable;
        }

        return null;
    }

    /**
     * Whether a statement of this query was refused or timed out.
     *
     * @return bool
     */
    private function wasRefused() {

        return $this->refused_before !== null
            && \OWA\Core\CoreAPI::dbSingleton()->queryErrorCount() > $this->refused_before;
    }

    /**
     * The result set, with the comparison when one is asked for; false without metrics.
     *
     * @return object|false
     */
    public function getResultSet() {

        $rsm = $this->resultSetManager();

        if ( ! $rsm ) {

            return false;
        }

        $this->refused_before = \OWA\Core\CoreAPI::dbSingleton()->queryErrorCount();

        return $this->withComparison( $rsm, $rsm->getResults() );
    }

    /**
     * A page number or page size as a whole number from 1 to $max.
     *
     * @param  mixed $value as the request carried it
     */
    public static function wholeNumber( $value, int $max = PHP_INT_MAX ): int {

        return max( 1, min( $max, (int) ( is_numeric( $value ) ? $value : 1 ) ) );
    }

    /**
     * The result set with the comparison period's numbers beside its own,
     * when the request names one (`compare`). See CompareMerger.
     *
     * A TREND's comparison is a line of its own: the comparison's rows,
     * restricted to the values of its other dimensions on the page (an `in`
     * constraint per dimension), at most COMPARE_ROW_LIMIT of them.
     *
     * A GRID's rows are those of both periods. The page's own rows are
     * compared with the same groups in the comparison (restrictToGroups()).
     * Then come the groups only the comparison has (compareOnlyRows()).
     *
     * @param \OWA\Module\Base\Classes\ResultSetManager $rsm the period's query
     * @param mixed $rs its result set
     * @return object the result set, with ->compare when one was asked for
     */
    public function withComparison( $rsm, $rs ) {

        $compare = is_object( $rs ) && empty( $rs->request_errors ) && empty( $rs->notReady ) && $rsm->timePeriod
            ? $rsm->timePeriod->getCompareFromMap( [
                'compare'          => $this->value( 'compare' ),
                'compareStartDate' => $this->value( 'compareStartDate' ),
                'compareEndDate'   => $this->value( 'compareEndDate' ),
            ] ) : null;

        if ( ! $compare ) {

            return $rs;
        }

        $over = [
            'period'         => 'date_range',
            'startDate'      => $compare['startDate'],
            'endDate'        => $compare['endDate'],
            'resultsPerPage' => self::COMPARE_ROW_LIMIT,
            'page'           => 1,
        ];

        $dims = (array) $rsm->dimensions;
        $main = [ $rsm->timePeriod->getStartDate()->getYyyymmdd(), $rsm->timePeriod->getEndDate()->getYyyymmdd() ];
        $cmp  = [ $compare['startDate'], $compare['endDate'] ];

        // The totals from a query of their own, not restricted to the page.
        $totals = $this->resultSetManager( $over + [ 'dimensions' => [], 'sort' => [] ] )->getResults();

        if ( ! $dims ) {

            return \OWA\Module\Base\Classes\CompareMerger::merge( $rs, $totals, [], $main, $cmp, $compare['compare'] );
        }

        // A trend is compared even with no rows of its own.
        if ( array_intersect( $dims, array_keys( \OWA\Module\Base\Classes\CompareMerger::TIME_AXIS ) ) ) {

            $crsm = $this->resultSetManager( $over );

            foreach ( \OWA\Module\Base\Classes\CompareMerger::restrictable( $dims ) as $dim ) {

                $values = [];

                foreach ( (array) $rs->resultsRows as $row ) {

                    $values[] = isset( $row[ $dim ] ) && is_array( $row[ $dim ] ) ? $row[ $dim ]['value'] : null;
                }

                /*
                 * Not when the request already filters this dimension (one
                 * constraint per name), or when a value is missing: IN never
                 * matches NULL. The row limit bounds the query instead.
                 */
                if ( $values && ! $crsm->getConstraint( $dim )
                        && ! in_array( null, $values, true ) && ! in_array( '', $values, true ) ) {

                    $crsm->setConstraint( $dim, array_values( array_unique( $values ) ), 'in' );
                }
            }

            $crs = $crsm->getResults();
            $crs->aggregates = $totals->aggregates;

            return \OWA\Module\Base\Classes\CompareMerger::merge( $rs, $crs, $dims, $main, $cmp, $compare['compare'] );
        }

        $crs = new \OWA\Module\Base\Classes\PaginatedResultSet();

        if ( $rs->resultsRows ) {

            $crsm = $this->resultSetManager( $over );
            $crsm->setRowsOnly();
            $crsm->restrictToGroups( array_map( function ( $row ) use ( $dims ) {
                return \OWA\Module\Base\Classes\ResultSetManager::groupKeyOf( $row, $dims );
            }, array_values( (array) $rs->resultsRows ) ) );

            $crs = $crsm->getResults();
        }

        $crs->aggregates = $totals->aggregates;

        \OWA\Module\Base\Classes\CompareMerger::merge( $rs, $crs, $dims, $main, $cmp, $compare['compare'] );

        return $this->compareOnlyRows( $rsm, $rs, $over );
    }

    /**
     * A grid's rows of groups only the comparison has, after the period's own
     * rows: ordered by the grid's sort over the comparison's numbers, and
     * paged with them. One query: the comparison's groups NOT IN the period's
     * (excludeGroupsOf()), from the row where this page's place falls past
     * the period's rows (setRowWindow()).
     *
     * The period's rows are read a row past the page (ResultSetManager); short
     * of that, where they end is known, and the rest of the page and a row
     * past it are filled from these. A page past them counts them
     * (countGroups()). The total counts them too, as far as the period's
     * count goes (ResultSetManager::COUNT_PAGES_AHEAD).
     *
     * None when the request filters on a metric: that selects rows by the
     * period's numbers, which these do not have. None either when a query of
     * this request was refused.
     *
     * @param \OWA\Module\Base\Classes\ResultSetManager $rsm the period's query
     * @param object $rs its result set
     * @param array<string, mixed> $over the comparison's values, as resultSetManager() takes them
     * @return object $rs
     */
    private function compareOnlyRows( $rsm, $rs, array $over ) {

        $per     = (int) $rsm->getLimit();
        $offset  = $per * ( max( 1, (int) $rsm->getPage() ) - 1 );
        $ahead   = $per + 1;
        $fetched = (int) $rs->resultsTotal;

        if ( $per < 1 || $rsm->metricConstraints() || $this->wasRefused() ) {

            return $rs;
        }

        // The comparison's own groups are rows of the grid: counted into its total, within the same cap.
        if ( $rs->totalRows !== null ) {

            $cap     = $offset + $per * \OWA\Module\Base\Classes\ResultSetManager::COUNT_PAGES_AHEAD;
            $counted = $this->resultSetManager( $over );
            $counted->excludeGroupsOf( $rsm );
            $n       = $rs->totalRows + $counted->countGroups( $cap );

            $rs->setTotalRows( min( $n, $cap ), $rs->totalCapped || $n > $cap );
        }

        if ( $fetched >= $ahead ) {

            return $rs;
        }

        $ends = $fetched > 0 ? $offset + $fetched : ( $offset > 0 ? $rsm->countGroups() : 0 );

        $only = $this->resultSetManager( $over );
        $only->setRowsOnly();
        $only->excludeGroupsOf( $rsm );
        $only->setRowWindow( max( 0, $offset - $ends ), $ahead - $fetched );

        $ors = $only->getResults();

        if ( ! empty( $ors->request_errors ) || empty( $ors->resultsRows ) ) {

            return $rs;
        }

        $format = function ( $data_type, $value ) use ( $rsm ) {
            return $rsm->formatValue( $data_type, $value );
        };

        $rows = [];

        foreach ( (array) $ors->resultsRows as $row ) {

            $rows[] = \OWA\Module\Base\Classes\CompareMerger::compareOnlyRow( $row, $format );
        }

        $rs->appendRows( $rows, count( $rows ) );

        return $rs;
    }

    /**
     * The query, set up and not yet run.
     *
     * @param array<string, mixed> $overrides values to use instead of the request's own: how the
     *                                        comparison's query is the same query over other dates
     * @return \OWA\Module\Base\Classes\ResultSetManager|false  false without metrics
     */
    public function resultSetManager( array $overrides = [] ) {

        $get = function ( $name ) use ( $overrides ) {
            return array_key_exists( $name, $overrides ) ? $overrides[ $name ] : $this->value( $name );
        };

        $rsm = new \OWA\Module\Base\Classes\ResultSetManager;

        if ( ! $this->value( 'metrics' ) ) {

            return false;
        }

        $rsm->setMetrics( $this->value( 'metrics' ) );

        /*
         * Whose dimensions the request's names are, before the segment and the
         * filters are checked against them: a custom dimension is one
         * Property's. The siteId filter is still set after the filters, so it
         * replaces a siteId filter the request carried.
         */
        $rsm->setVocabularyProperty( $this->propertyOfRequest() );

        if ( $get( 'dimensions' ) ) {

            $rsm->setDimensions( $get( 'dimensions' ) );
        }

        if ( $this->value( 'segment' ) ) {

            $rsm->setSegment( $this->value( 'segment' ) );
        }

        $rsm->setTimePeriod(
            $get( 'period' ) ?: 'today',
            $get( 'startDate' ),
            $get( 'endDate' ),
            $get( 'startTime' ),
            $get( 'endTime' )
        );

        if ( $this->filters !== null ) {

            $rsm->setFilters( $this->filters[0], $this->filters[1] );
        }

        if ( $this->constraints !== '' ) {

            $rsm->setConstraints( $rsm->constraintsStringToArray( $this->constraints ) );
        }

        if ( $this->value( 'propertyId' ) ) {

            $rsm->setPropertyId( $this->value( 'propertyId' ) );
        }

        if ( $this->value( 'siteId' ) ) {

            $rsm->setSiteId( $this->value( 'siteId' ) );
        }

        $this->restrictToRowValues( $rsm, $this->value( 'rowValues' ) );

        /*
         * The comparison and the row restriction travel on the result set's
         * own query, so a refetch from it is still compared and still of those
         * rows. Not on the comparison's own query.
         */
        if ( ! $overrides ) {

            foreach ( [ 'compare', 'compareStartDate', 'compareEndDate', 'rowValues' ] as $key ) {

                $value = $this->value( $key );

                if ( $value !== null && $value !== '' && $value !== [] ) {

                    $rsm->query_params[ $key ] = $value;
                }
            }

            if ( $this->echo_filters !== null ) {

                $rsm->resultSet->echoQuery( $this->echo_filters );
            }
        }

        if ( $get( 'sort' ) ) {

            $rsm->setSort( $get( 'sort' ) );
        }

        if ( $get( 'resultsPerPage' ) ) {

            $rsm->setLimit( self::wholeNumber( $get( 'resultsPerPage' ), self::MAX_RESULTS_PER_PAGE ) );
        }

        if ( $get( 'page' ) ) {

            $rsm->setPage( self::wholeNumber( $get( 'page' ) ) );
        }

        return $rsm;
    }

    /**
     * Only the rows a grid is showing: `rowValues` is an object of dimension
     * name to a list of its values (or that object as JSON text), and each
     * becomes an `in` constraint. How a trend draws a line per row of the
     * grid under it. Empty values are dropped: IN never matches NULL.
     *
     * @param  \OWA\Module\Base\Classes\ResultSetManager $rsm
     * @param  mixed $given the request's rowValues
     * @return void
     */
    private function restrictToRowValues( $rsm, $given ) {

        if ( $given === null || $given === '' || $given === false ) {

            return;
        }

        $map = is_array( $given ) ? $given : ( is_string( $given ) ? json_decode( $given, true ) : null );

        if ( ! is_array( $map ) || ! $map || array_is_list( $map ) ) {

            $rsm->addRequestError( \OWA\Core\CoreAPI::t( 'rowValues must be a JSON object of dimension names to lists of values.' ) );

            return;
        }

        $restrictable = \OWA\Module\Base\Classes\CompareMerger::restrictable( (array) $rsm->dimensions );

        foreach ( $map as $dim => $values ) {

            if ( ! in_array( (string) $dim, $restrictable, true ) ) {

                $rsm->addRequestError( sprintf( \OWA\Core\CoreAPI::t( 'rowValues names %s, which is not one of the query\'s dimensions.' ), $dim ) );

                continue;
            }

            $values = array_values( array_unique( array_filter( array_map( function ( $v ) {
                return is_scalar( $v ) ? (string) $v : '';
            }, is_array( $values ) ? $values : [] ), static fn ( $value ) => $value !== '' ) ) );

            if ( ! $values || count( $values ) > self::ROW_VALUES_LIMIT ) {

                $rsm->addRequestError( sprintf( \OWA\Core\CoreAPI::t( 'rowValues needs 1 to %d values for %s.' ), self::ROW_VALUES_LIMIT, $dim ) );

                continue;
            }

            $rsm->setConstraint( (string) $dim, $values, 'in' );
        }
    }
}
