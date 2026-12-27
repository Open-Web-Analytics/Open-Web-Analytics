<?php
namespace OWA\Module\Base\Update;

/**
 * goal_trigger_event_name arrives on owa_event_raw, and the session's tags on
 * every cube.
 *
 * RAW: goal_trigger_event_name, on a goal event the event type of the event
 * that met the goal (Classes\GoalMarking::goalEvent()). The cube's
 * is_engaged_session leaves out goal events whose trigger is session_start or
 * first_visit. The cube entity drops it (Entity\Event). Rows stored before
 * this hold NULL, and the build reads a goal row with none by its own
 * event_type. On an upgrade from 1.x raw is created from the entity in
 * Update034, before the migration fills it, so the column is already there.
 *
 * CUBES: session_tagged_source, session_tagged_medium and
 * session_tagged_campaign, the session's tags on every row of it, which the
 * Tagged Source, Tagged Medium and Tagged Campaign dimensions read; and
 * is_deepest_scroll, 1 on the deepest scroll of each page view, which the
 * Scroll Depth report counts. One rebuild per cube for all of them
 * (CubeColumn::addCubeColumns()). Existing rows hold NULL, and 0, until
 * their partitions are rebuilt:
 *
 *   php cli.php cmd=storage-reporting-build from=<first day> to=<today>
 *
 * Idempotent: a column already there is left alone, so a table created from
 * the current entity is unchanged. down() drops them, with what they hold,
 * and finds nothing to drop when run again.
 *
 * NOT CLI-ONLY. Raw takes its column instantly; each cube is rebuilt in place
 * once, which is online.
 */
class Update105 extends \OWA\Core\Update {

    use CubeColumn;

    public $schema_version = 105;

    /** Appended to owa_event_raw. */
    const RAW_COLUMNS = [ 'goal_trigger_event_name' ];

    /** Appended to every cube, in the entity's order, which is the order ADD COLUMN appends them in. */
    const CUBE_COLUMNS = [ 'session_tagged_source', 'session_tagged_medium', 'session_tagged_campaign',
        'is_deepest_scroll' ];

    /**
     * @param  bool $force
     * @return bool
     */
    public function up( $force = false ) {

        return $this->upRaw() && $this->addCubeColumns( self::CUBE_COLUMNS );
    }

    /** The exact inverse: the columns go, with what they held. */
    public function down() {

        if ( ! $this->dropCubeColumns( self::CUBE_COLUMNS ) ) {

            return false;
        }

        return $this->downRaw();
    }

    /** @return bool */
    protected function upRaw() {

        $raw = \OWA\Core\CoreAPI::entityFactory( 'base.event_raw' );

        foreach ( self::RAW_COLUMNS as $column ) {

            if ( $this->addColumnIfMissing( $raw, $column ) === false ) {

                $this->e->notice( sprintf( 'Adding %s.%s failed', $raw->getTableName(), $column ) );

                return false;
            }
        }

        return true;
    }

    /** @return bool */
    protected function downRaw() {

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
