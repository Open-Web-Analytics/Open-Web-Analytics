<?php
namespace OWA\Module\Base\Update;

/**
 * next_page_path on every event of a page, not only on its page view
 * (Cube\NextPageStep), so a click on a session's last page carries (exit) and
 * the links a session left by can be read off it.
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
class Update114 extends \OWA\Core\Update {

    public $schema_version = 114;

    public $follow_ups = [
        \OWA\Module\Base\Classes\Cube\RebuildAfterUpdate::FOLLOW_UP
            => 'Next Page Path is empty on events other than page views',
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
