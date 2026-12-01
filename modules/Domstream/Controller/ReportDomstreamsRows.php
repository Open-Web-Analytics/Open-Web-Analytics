<?php
namespace OWA\Module\Domstream\Controller;

/**
 * The recordings (ReportDomstreams) under the reader's filters, as
 * domstream.recordingsRowsAjax gives them: its parameters were checked there
 * (ResultSetManager::FILTER_PARAMS). Not an action of its own.
 */
class ReportDomstreamsRows extends ReportDomstreams {

    /** The reader's filters, as the Ajax action took them. */
    protected function readerFilters() {

        return \OWA\Module\Base\Classes\ReportSegment::filtersFrom( fn ( $name ) => $this->getParam( $name ) );
    }
}
