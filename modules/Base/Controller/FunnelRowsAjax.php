<?php
namespace OWA\Module\Base\Controller;

/**
 * base.funnelRowsAjax (Traits\ReportRows): a funnel drawn again under the
 * reader's filters, for its page's filter pills.
 */
class FunnelRowsAjax extends \OWA\Core\Controller\Ajax {

    use \OWA\Module\Base\Controller\Traits\ReportRows;

    protected static function reportParams() {

        return [
            'reportId' => [
                'type'        => 'string',
                'required'    => true,
                'description' => 'The funnel, as its report link names it.',
            ],
            'funnelScope' => [
                'type'        => 'select',
                'options'     => [ 'visitor', 'session' ],
                'description' => 'What the funnel counts.',
            ],
        ];
    }

    protected function rowsController( array $params ) {

        return new VisualizationFunnelRows( $params + [ 'do' => 'base.visualizationFunnel' ] );
    }

    protected function tableName() {

        return 'funnel_table';
    }
}
