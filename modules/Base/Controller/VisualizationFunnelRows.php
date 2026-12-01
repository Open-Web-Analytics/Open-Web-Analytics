<?php
namespace OWA\Module\Base\Controller;

/**
 * The funnel (VisualizationFunnel) under the reader's filters, as
 * base.funnelRowsAjax gives them: its parameters were checked there
 * (ResultSetManager::FILTER_PARAMS). Not an action of its own.
 */
class VisualizationFunnelRows extends VisualizationFunnel {

    /** The reader's filters, as the Ajax action took them. */
    protected function readerFilters() {

        return \OWA\Module\Base\Classes\ReportSegment::filtersFrom( fn ( $name ) => $this->getParam( $name ) );
    }
}
