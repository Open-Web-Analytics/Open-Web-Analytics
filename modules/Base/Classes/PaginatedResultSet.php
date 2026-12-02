<?php
namespace OWA\Module\Base\Classes;

/**
 * A result set: what a report query answers (ResultSetManager::getResults(),
 * base.reportQueryAjax, POST base/v2/reports).
 *
 * Its response is FIELDS and nothing else (jsonSerialize()): each declared
 * once, here, with its type and what it holds. OWA.resultSet copies the same
 * names, tests/fixtures/result_set_contract.json pins them, and the wiki's
 * table of them is generated from FIELDS.
 *
 * Page N is rows (N - 1) * resultsPerPage + 1 to N * resultsPerPage.
 *
 * @phpstan-import-type PeriodInfo from \OWA\Module\Base\Classes\TimePeriod
 * @phpstan-import-type Readiness from \OWA\Module\Base\Classes\Cube\Status
 * @phpstan-type Cell array<string, mixed>
 * @phpstan-type ResultRow array<string, Cell>
 * @phpstan-type RelatedDimensions array<string, list<array{name: string, label: string, description: string, group_label: string, data_type: string}>>
 * @phpstan-type RelatedMetrics array<string, list<array{name: string, label: string, description: string, group: string, group_label: string, metric_type: string}>>
 */
class PaginatedResultSet implements \JsonSerializable {

    /**
     * The response's fields: name => [type, description], in the order a
     * reader meets them.
     */
    const FIELDS = [
        'page'              => [ 'type' => 'integer', 'description' => 'This page, from 1: rows (page - 1) * resultsPerPage + 1 to page * resultsPerPage.' ],
        'resultsPerPage'    => [ 'type' => 'integer|null', 'description' => 'Rows a page. null when the result set is not paged.' ],
        'more'              => [ 'type' => 'boolean|null', 'description' => 'true when a row exists past this page.' ],
        'totalRows'         => [ 'type' => 'integer|null', 'description' => 'The rows of the result, counted up to ten pages past this one. null when the result set is not paged.' ],
        'totalCapped'       => [ 'type' => 'boolean', 'description' => 'true when the count stopped ten pages past this one, and totalRows is a lower bound.' ],
        'aggregates'        => [ 'type' => 'object', 'description' => 'The totals over every row: metric name => cell.' ],
        'resultsRows'       => [ 'type' => 'list', 'description' => 'The rows of this page, each name => cell. Empty without dimensions.' ],
        'query'             => [ 'type' => 'object|null', 'description' => 'The request as it was taken, the defaults filled: its parameters, with page and resultsPerPage. Post it again with another page for that page.' ],
        'timePeriod'        => [ 'type' => 'object|null', 'description' => 'period, startDate, endDate, startTime, endTime, label, currentHour, axisEndDate.' ],
        'labels'            => [ 'type' => 'object|null', 'description' => 'Name => label for each metric and dimension of the query, rows or none.' ],
        'compare'           => [ 'type' => 'object|null', 'description' => 'The comparison, when compare was asked for: compare, startDate, endDate and its aggregates.' ],
        'asOf'              => [ 'type' => 'integer|null', 'description' => 'When the cube rows read were built, Unix time. null with no rows.' ],
        'currencyExponent'  => [ 'type' => 'integer', 'description' => 'How many digits of a currency value are below the major unit, for the Property\'s currency.' ],
        'relatedDimensions' => [ 'type' => 'object', 'description' => 'The dimensions that could be added to this query, by group.' ],
        'relatedMetrics'    => [ 'type' => 'object', 'description' => 'The metrics that could be added to this query, by group.' ],
        'notReady'          => [ 'type' => 'object|null', 'description' => 'Why the Property has no cube yet. null otherwise.' ],
        'unavailable'       => [ 'type' => 'string|null', 'description' => 'Why the database could not answer. null otherwise.' ],
        'errors'            => [ 'type' => 'list|null', 'description' => 'Messages about the query, the request errors among them.' ],
        'request_errors'    => [ 'type' => 'list', 'description' => 'The messages that refused the query: it was not run.' ],
        'guid'              => [ 'type' => 'string|null', 'description' => 'A hash of the result set, which changes when its content does.' ],
    ];

    /**
     * Unique hash of result set used by front end
     * to see if there are any changes.
     *
     * @var string|null
     */
    public $guid;
    
    /**
     * Time period of the results
     *
     * @var PeriodInfo|null
     */
    public $timePeriod;
    
    /** @var int|null */
    public $resultsPerPage = 25;
    
    /**
     * How many rows the query read for this page: a row past the page at
     * most, which is how `more` is known. Not in the response.
     *
     * @var int
     */
    public $rowsRead = 0;

    /**
     * Aggregate values for metrics
     *
     * @var ResultRow name => cell
     */
    public $aggregates = [];
    
    /**
     * Data set rows
     *
     * @var array<int, ResultRow> each row name => cell
     */
    public $resultsRows = [];
    
    /**
     * Labels for metrics and dimensions
     *
     * @var array<string, string|null>|null
     */
    public $labels;
    
    /**
     * Convienence flag set when there are
     * additional pages of results
     *
     * @var bool|null
     */
    public $more;
    
    /** @var int|null */
    public $page = 1;

    /**
     * The query that produced these results, as base.reportQueryAjax and
     * POST base/v2/reports take it, with this page and page size
     * (setQuery()). Null before generate().
     *
     * @var array<string, mixed>|null
     */
    public $query = null;

    /**
     * The list of related dimensions that can be added to the result set
     *
     * @var RelatedDimensions family => dimensions
     */
    public $relatedDimensions = [];

    /**
     * The list of related metrics that can be added to the result set
     *
     * @var RelatedMetrics group => metrics
     */
    public $relatedMetrics = [];
    
    /**
     * When the newest data this result reads was built, as unix seconds: the
     * cube moves only when a build runs, so this is what the numbers are "as
     * of". Null with no rows, or where it does not apply.
     *
     * @var int|null
     */
    public $asOf = null;

    /**
     * Why there is no data to query, when there is none: the Property's cube
     * does not exist yet. Classes\Cube\Status::readinessOfProperty(). Null otherwise.
     *
     * Set instead of querying, so a client can tell "not ready" from a real
     * zero -- an empty result set alone cannot say which.
     *
     * @var Readiness|null
     */
    public $notReady = null;

    /**
     * Why there are no numbers, when the database refused or timed out a
     * statement the answer was built from: in place of the rows, which would
     * read as zeros. Null otherwise.
     *
     * @var string|null
     */
    public $unavailable = null;

    /**
     * The ISO 4217 exponent of the Property's currency (Currency::exponent()):
     * how many digits of a currency value are below the major unit. A chart
     * divides by 10 to this, as the server's own formatting does: 0 for JPY,
     * 3 for KWD.
     *
     * @var int
     */
    public $currencyExponent = Currency::DEFAULT_EXPONENT;

    /**
     * How many rows the query has in all, counted apart from the page
     * (ResultSetManager::countPages()), and whether that is a lower bound:
     * the count stops COUNT_PAGES_AHEAD pages past this one. Null where the
     * query is not paged.
     *
     * @var int|null
     */
    public $totalRows = null;

    /** @var bool whether there are more rows than totalRows */
    public $totalCapped = false;

    /**
     * The comparison period, when the request asked for one (`compare`): its
     * key, startDate, endDate and aggregates. Each metric cell then carries
     * compare_value, compare_formatted_value and change. See CompareMerger.
     *
     * @var array<string, mixed>|null
     */
    public $compare = null;

    /** @var list<string>|null */
    public $errors;

    /**
     * The subset of $errors that mean the REQUEST was malformed.
     *
     * Separate because $errors can hold routine entries, such as an unknown
     * sort column. Only these should turn a response into a failure.
     *
     * @var list<string>
     */
    public $request_errors = [];


    public function __construct() {

    }

    /**
     * @param  int|null $limit
     * @return void
     */
    public function setLimit($limit) {

        $this->resultsPerPage = $limit;
    }

    /**
     * @param  int|null $page
     * @return void
     */
    public function setPage($page) {

        $this->page = $page;
    }

    /**
     * @return void
     */
    public function setMorePages() {

        $this->more = true;
    }

    /**
     * @return int
     */
    public function calculateOffset() {

        return $this->resultsPerPage * ($this->page - 1);
    }

    /**
     * @param  array<mixed>|null $results
     * @return void
     */
    public function countResults( $results = [] ) {

        $this->rowsRead = count( $results ?: [] );

        if ( $this->resultsPerPage && $this->rowsRead > $this->resultsPerPage ) {

            $this->setMorePages();
        }
    }

    /**
     * @param  int  $rows
     * @param  bool $capped there are more
     * @return void
     */
    public function setTotalRows( $rows, $capped ) {

        $this->totalRows   = max( 0, (int) $rows );
        $this->totalCapped = (bool) $capped;
    }

    /**
     * Rows from another query after this page's own: as many as the page has
     * room for. $fetched is how many that query read, a row past the page at most,
     * and is counted with this page's (countResults()), so `more` reaches them.
     *
     * @param array<ResultRow> $rows
     * @param int   $fetched
     * @return void
     */
    public function appendRows( array $rows, $fetched ) {

        $room = max( 0, (int) $this->resultsPerPage - count( (array) $this->resultsRows ) );

        $this->resultsRows = array_merge( array_values( (array) $this->resultsRows ), array_slice( array_values( $rows ), 0, $room ) );
        $this->rowsRead    = (int) $this->rowsRead + (int) $fetched;

        if ( $this->resultsPerPage && $this->rowsRead > $this->resultsPerPage ) {

            $this->setMorePages();
        }

        $this->createResultSetHash();
    }

    /**
     * @return int the rows of this page
     */
    public function getRowCount() {

        return count( (array) $this->resultsRows );
    }

    /**
     * @param  array<int, ResultRow> $results
     * @param  array<string, mixed>  $query_params
     * @param  array{resultsPerPage?: int|null, page?: int|null} $options
     * @return array<int, ResultRow> the rows of this page
     */
    public function generate( $results, $query_params, $options = []) {
        
        $defaults = [
            
            'resultsPerPage'    => 10,
            'page'              => 1
        ];
        
        if ( ! empty( $results ) ) {
            
            $options = \OWA\Core\Lib::setDefaultParams( $defaults, $options );
            
            $this->setPage( $options['page'] );
        
            $this->setLimit( $options['resultsPerPage'] );
        
            $this->countResults( $results );

            if ( $options['resultsPerPage'] ) {
        
                $this->resultsRows = array_slice($results, 0, $options['resultsPerPage'], true);
                
            } else {
        
                $this->resultsRows = $results;
            }
        }

        $this->setQuery( $query_params );
        
        // geenrated a unique hash of the results
        $this->createResultSetHash();

        return $this->resultsRows;
    }
    
    /**
     * The query that produced these results (`query`), as base.reportQueryAjax
     * and POST base/v2/reports take it, with this page and page size. A
     * reader asks for another page by sending it again with another `page`.
     *
     * @param  array<string, mixed> $query_params
     * @return void
     */
    public function setQuery( $query_params ) {

        $this->query = (array) $query_params;

        if ( $this->page ) {

            $this->query['page'] = (int) $this->page;
        }

        if ( $this->resultsPerPage ) {

            $this->query['resultsPerPage'] = (int) $this->resultsPerPage;
        }
    }

    /**
     * @param  array<string, string|null> $labels
     * @return void
     */
    public function setLabels($labels) {

        $this->labels = $labels;
    }

    /**
     * @param  PeriodInfo $info
     * @return void
     */
    public function setPeriodInfo($info) {
        $this->timePeriod = $info;
    }

    /**
     * @param  string $key
     * @return string|null|void
     */
    public function getLabel($key) {

        if (array_key_exists($key, $this->labels)) {
            return $this->labels[$key];
        }
    }


    /**
     * @return array<int, ResultRow>
     */
    public function getResultsRows() {
        return $this->resultsRows;
    }

    /**
     * @param  string $name
     * @return mixed|void
     */
    public function getAggregateMetric($name) {

        if ( array_key_exists( $name, $this->aggregates ) ) {
            return $this->aggregates[$name]['value'];
        } else {
            \OWA\Core\CoreAPI::debug( "No aggregate metric called $name found." );
        }
    }

    /**
     * @param  string      $name
     * @param  mixed       $value
     * @param  string|null $label
     * @param  string|null $data_type
     * @param  mixed       $formatted_value
     * @return void
     */
    public function setAggregateMetric($name, $value, $label, $data_type, $formatted_value = '') {

        $this->aggregates[$name] = ['result_type' => 'metric', 'name' => $name, 'value' => $value, 'label' => $label, 'data_type' => $data_type, 'formatted_value' => $formatted_value];
    }

    /**
     * @param  int         $row_num
     * @param  string      $type      metric or dimension
     * @param  string      $name
     * @param  mixed       $value
     * @param  string|null $label
     * @param  string|null $data_type
     * @param  mixed       $formatted_value
     * @return void
     */
    public function appendRow($row_num, $type, $name, $value, $label, $data_type, $formatted_value = '') {

        $this->resultsRows[$row_num][$name] = [
            'result_type'         => $type,
            'name'                 => $name,
            'value'             => $value,
            'label'             => $label,
            'data_type'         => $data_type,
            'formatted_value'     => $formatted_value
        ];
    }

    /**
     * @param  string $name
     * @return void
     */
    public function removeMetric($name) {

        if (array_key_exists($name, $this->aggregates)) {

            unset($this->aggregates[$name]);
        }

        if ($this->getRowCount() > 0) {

            foreach ($this->resultsRows as $k => $row) {

                if (array_key_exists($name, $row)) {

                    unset($this->resultsRows[$k][$name]);
                }
            }
        }
    }

    /**
     * The guid: a hash of what the result set holds, by which the grid skips
     * redrawing a refresh that brought nothing new. Not of the field
     * catalogue (relatedDimensions, relatedMetrics), which every result set
     * carries and which is the same for every one of a Property.
     *
     * @return void
     */
    public function createResultSetHash() {

        $content = get_object_vars( $this );
        unset( $content['guid'], $content['relatedDimensions'], $content['relatedMetrics'] );

        $this->guid = md5( serialize( $content ) );
    }

    /**
     * The response: FIELDS, each as this result set holds it, and nothing
     * else.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array {

        $out = [];

        foreach ( array_keys( self::FIELDS ) as $name ) {

            $out[ $name ] = $this->$name;
        }

        return $out;
    }

    /**
     * @param  RelatedDimensions|'' $dims
     * @return void
     */
    public function setRelatedDimensions( $dims = '' ) {

        if ( $dims ) {
            $this->relatedDimensions = $dims;
        }
    }

    /**
     * @param  RelatedMetrics|'' $metrics
     * @return void
     */
    public function setRelatedMetrics( $metrics = '' ) {

        if ( $metrics ) {
            $this->relatedMetrics = $metrics;
        }
    }
}
