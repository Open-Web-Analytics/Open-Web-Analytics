<?php
namespace OWA\Module\Base\Update;

/**
 * Meta's utm_source=fb is a social source (conf/channels.php), so fb with a
 * paid medium is Paid Social and without one Organic Social.
 *
 * No schema. The channel is worked out when a cube partition is built, so
 * sessions built before this keep Paid Other or Unassigned until rebuilt: the
 * update names the storage-reporting-build follow-up (Cube\RebuildAfterUpdate).
 *
 * ttclid, read as tiktok / cpc from now on (TrackingEventHelpers::CLICK_IDS),
 * is not back-filled: the session's tags are stored on its raw landing rows
 * at ingest, and a rebuild reads them as they were stored.
 *
 * down() changes nothing: there is no schema to put back, and a cube rebuilt
 * by the code before this goes back to the old channels on its own.
 *
 * NOT CLI-ONLY. It changes nothing itself.
 */
class Update115 extends \OWA\Core\Update {

    public $schema_version = 115;

    public $follow_ups = [
        \OWA\Module\Base\Classes\Cube\RebuildAfterUpdate::FOLLOW_UP
            => 'Sessions tagged fb are in Paid Other or Unassigned instead of Paid Social or Organic Social',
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
