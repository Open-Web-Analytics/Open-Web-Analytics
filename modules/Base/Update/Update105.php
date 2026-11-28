<?php
namespace OWA\Module\Base\Update;

/**
 * goal_trigger_event_name arrives on owa_event_raw: on a goal event, the event
 * type of the event that met the goal (Classes\GoalMarking::goalEvent()). The
 * cube's is_engaged_session leaves out goal events whose trigger is
 * session_start or first_visit.
 *
 * RAW ONLY: the cube entity drops it (Entity\Event). Rows stored before this
 * hold NULL, and the build reads a goal row with none by its own event_type.
 *
 * On an upgrade from 1.x raw is created from the entity in Update034, before
 * the migration fills it, so the column is already there and this adds nothing.
 *
 * Idempotent: a column already there is left alone. down() drops it, with what
 * it holds, and finds nothing to drop when run again.
 *
 * NOT CLI-ONLY. One nullable column appended to raw.
 */
class Update105 extends \OWA\Core\Update {

    public $schema_version = 105;

    /** Appended to owa_event_raw. */
    const RAW_COLUMNS = [ 'goal_trigger_event_name' ];

    /**
     * @param  bool $force
     * @return bool
     */
    public function up( $force = false ) {

        $raw = \OWA\Core\CoreAPI::entityFactory( 'base.event_raw' );

        foreach ( self::RAW_COLUMNS as $column ) {

            if ( $this->addColumnIfMissing( $raw, $column ) === false ) {

                $this->e->notice( sprintf( 'Adding %s.%s failed', $raw->getTableName(), $column ) );

                return false;
            }
        }

        return true;
    }

    /** The exact inverse: the column goes, with what it held. */
    public function down() {

        $raw = \OWA\Core\CoreAPI::entityFactory( 'base.event_raw' );

        foreach ( array_reverse( self::RAW_COLUMNS ) as $column ) {

            if ( $this->dropColumnIfPresent( $raw, $column ) === false ) {

                $this->e->notice( sprintf( 'Dropping %s.%s failed', $raw->getTableName(), $column ) );

                return false;
            }
        }

        return true;
    }
}
