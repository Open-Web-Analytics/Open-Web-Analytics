<?php
namespace OWA\Module\Domstream\Controller;

/**
 * domstream.recordingsRowsAjax (Base's Traits\ReportRows): the recordings
 * drawn again under the reader's filters, a page of them, for the
 * Recordings report's filter pills and pager.
 */
class RecordingsRowsAjax extends \OWA\Core\Controller\Ajax {

    use \OWA\Module\Base\Controller\Traits\ReportRows;

    protected static function reportParams() {

        return [
            'pagePath' => [
                'type'        => 'string',
                'description' => 'Only the recordings of this page.',
            ],
        ];
    }

    protected function rowsController( array $params ) {

        return new ReportDomstreamsRows( $params + [ 'do' => 'domstream.reportDomstreams' ] );
    }

    protected function tableName() {

        return 'domstreams';
    }
}
