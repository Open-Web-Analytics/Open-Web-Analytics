<?php
namespace OWA\Module\Base\Controller\Traits;

use OWA\Module\Base\Classes\ResultSetManager;

/**
 * A report whose rows the server computes (owa.rowsReport.js), drawn again
 * under the reader's filters: an Ajax action (Core\Controller\Ajax) taking
 * the report's scope and the filters in its JSON body. No URL carries a
 * filter, and the report's page reads none.
 *
 * The report's own controller computes the rows (rowsController()), given
 * the filters (setReaderFilters()), and its subview is rendered as the page
 * renders it.
 * Answers {data: {html, table}}: the report's body, to be put in place of
 * the page's `[data-ui="rows-report:body"]`, and the grid's rows.
 */
trait ReportRows {

    public function __construct( $params ) {

        $this->setRequiredCapability( 'view_reports' );

        parent::__construct( $params );
    }

    /**
     * The report's scope as its page's link state carries it, the page of
     * rows, and the reader's filters as every query takes them
     * (ResultSetManager::FILTER_PARAMS).
     *
     * @return array<string, array<string, mixed>>
     */
    public static function params() {

        $query = \OWA\Module\Base\Controller\ReportQueryAjax::params();

        return array_intersect_key( $query,
                array_flip( array_merge( \OWA\Module\Base\Classes\ReportSegment::SCOPE, [ 'page' ] ) ) )
            + ResultSetManager::FILTER_PARAMS
            + static::reportParams();
    }

    /**
     * The report's own parameters, besides its scope.
     *
     * @return array<string, array<string, mixed>>
     */
    abstract protected static function reportParams();

    /**
     * The report's controller, for these parameters.
     *
     * @param  array<string, mixed> $params
     * @return \OWA\Module\Base\Controller\VisualizationFunnel|\OWA\Module\Domstream\Controller\ReportDomstreams
     */
    abstract protected function rowsController( array $params );

    /**
     * @return string the name the report's rows are set under
     */
    abstract protected function tableName();

    /**
     * @return array<string, mixed> answer()'s data
     */
    public function action() {

        $given = [];

        foreach ( array_keys( static::params() ) as $name ) {

            $value = $this->param( $name );

            if ( $value !== null && $value !== '' ) {

                $given[ $name ] = $value;
            }
        }

        $report = $this->rowsController( array_diff_key( $given, ResultSetManager::FILTER_PARAMS ) );
        $report->setReaderFilters( [
            'dimensionFilters' => $given['dimensionFilters'] ?? [],
            'metricFilters'    => $given['metricFilters'] ?? [],
        ] );

        $data = (array) $report->doAction();

        if ( empty( $data['subview'] ) ) {

            return $this->answer( 422, (string) ( $data['error_msg'] ?? \OWA\Core\CoreAPI::t( 'The report could not be drawn.' ) ) );
        }

        $subview = \OWA\Core\CoreAPI::subViewFactory( $data['subview'], $data );
        $subview->setData( $data );

        return $this->answer( 200, null, [
            'html'  => (string) $subview->assembleSubView( $data ),
            'table' => $data[ $this->tableName() ] ?? null,
        ] );
    }
}
