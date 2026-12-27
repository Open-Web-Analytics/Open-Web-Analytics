<?php
namespace OWA\Module\Base\Update;

/**
 * previous_page_path on every event of a page, not only on its page view
 * (Cube\PreviousPageStep), so a search term, a click or a form submit can be
 * read by the page before the one it happened on.
 *
 * No schema: the column is there since Update072. Cube rows built before this
 * hold NULL on every event but a page view until their partitions are
 * rebuilt: the update names the storage-reporting-build follow-up
 * (Cube\RebuildAfterUpdate), which queues it at the end of the run.
 *
 * down() changes nothing: there is no schema to put back, and a cube rebuilt
 * by the code before this goes back to NULL on its own.
 *
 * NOT CLI-ONLY. It changes nothing itself.
 */
class Update113 extends \OWA\Core\Update {

    public $schema_version = 113;

    public $follow_ups = [
        \OWA\Module\Base\Classes\Cube\RebuildAfterUpdate::FOLLOW_UP
            => 'Previous Page Path is empty on events other than page views',
    ];

    /**
     * @param  bool $force
     * @return bool
     */
    public function up( $force = false ) {

        return true;
    }

    /** @return bool */
    public function down() {

        return true;
    }
}
