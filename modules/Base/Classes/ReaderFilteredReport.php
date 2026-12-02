<?php

namespace OWA\Module\Base\Classes;

/**
 * A report whose rows the server computes and draws again under the
 * reader's filters (Controller\Traits\ReportRows). The filters come checked
 * from the Ajax action's JSON body; the report's page reads none.
 */
interface ReaderFilteredReport {

    /**
     * @param  array{dimensionFilters: mixed, metricFilters: mixed} $filters
     * @return void
     */
    public function setReaderFilters( array $filters );
}
