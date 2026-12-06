<?php
namespace OWA\Module\Base\Update;

/**
 * hhmm arrives on owa_event_raw and every cube: the time of day of ts as HHMM
 * (2330) in the install's timezone, written beside yyyymmdd. The hour, minute
 * and date-hour dimensions read it (DimensionExpression::CLOCK_PARTS), so the
 * database server's time zone tables are no longer needed.
 *
 * RAW: the column, then every row without a value gets one, a day at a time,
 * in the timezone the install has now. PHP works out the day's UTC offsets
 * (hhmmSql()), so the UPDATE uses integer arithmetic only. Rows that already
 * have a value are left alone, so a run that stopped part way carries on from
 * where it stopped. On an upgrade from 1.x raw is created from the entity, so
 * the column is already there, and the migration writes it.
 *
 * CUBES: the column, in one rebuild per cube (CubeColumn::addCubeColumns()).
 * Existing cube rows hold NULL, and hour, minute and date-hour report them as
 * (not set), until their partitions are rebuilt. up() queues that rebuild: one
 * cube-rebuild job per cube, from the first day raw holds for its Property's
 * Profiles, keyed so a second run of up() does not queue it twice. Where a job
 * cannot be queued, the notice names the command that does it by hand.
 *
 * down() drops the column from every cube and from raw. up() computes the
 * values again.
 *
 * NOT CLI-ONLY. Raw takes the column instantly; the values are written by one
 * UPDATE per day, on the day's own key range. The cube rebuilds run later, from
 * the job queue.
 */
class Update112 extends \OWA\Core\Update {

    use CubeColumn;

    public $schema_version = 112;

    /** The raw and cube column. */
    const COLUMN = 'hhmm';

    /** Days either side of a day whose offsets are read, for rows filed under it in another zone. */
    const MARGIN_SECONDS = 172800;

    /** The queued rebuild's dedupe key, per Property. */
    const JOB_KEY = 'cube-hhmm:';

    /**
     * @param  bool $force
     * @return bool
     */
    public function up( $force = false ) {

        $raw = \OWA\Core\CoreAPI::entityFactory( 'base.event_raw' );

        if ( $this->addColumnIfMissing( $raw, self::COLUMN ) === false ) {

            $this->e->notice( sprintf( 'Adding %s.%s failed', $raw->getTableName(), self::COLUMN ) );

            return false;
        }

        $first = $this->fillRaw( $raw->getTableName() );

        if ( $first === false || ! $this->addCubeColumns( [ self::COLUMN ] ) ) {

            return false;
        }

        if ( $first !== null ) {

            $this->queueRebuilds();
        }

        return true;
    }

    /**
     * Queue a rebuild of every cube whose Property has raw rows, from its first day.
     *
     * @return int jobs queued
     */
    protected function queueRebuilds() {

        $queued = 0;

        foreach ( \OWA\Module\Base\Classes\Cube\Cubes::existing() as $property => $table ) {

            $from = \OWA\Module\Base\Classes\Cube\Cubes::earliestDay( $property );

            if ( $from === null ) {

                continue;
            }

            $job = \OWA\Core\CoreAPI::enqueueJob( 'cube-rebuild',
                [ 'property' => (string) $property, 'from' => (string) $from ], self::JOB_KEY . $property );

            if ( $job === false ) {

                $this->e->notice( sprintf( 'Hour, minute and date-hour report (not set) in %s until it is rebuilt: '
                  . 'php cli.php cmd=cube-rebuild property=%s from=%d', $table, $property, $from ) );

                continue;
            }

            $queued++;
        }

        if ( $queued ) {

            $this->e->notice( sprintf( 'Queued %d cube rebuild(s). Hour, minute and date-hour report (not set) '
              . 'for earlier days until they finish.', $queued ) );
        }

        return $queued;
    }

    /** The exact inverse: the column goes from every cube, then from raw. */
    public function down() {

        return $this->dropColumns( [ self::COLUMN ] );
    }

    /**
     * Give every raw row without an hhmm one, a day at a time.
     *
     * @param  string $table
     * @return int|null|false the first day raw holds, null when it holds none; false on failure
     */
    protected function fillRaw( $table ) {

        $db = \OWA\Core\CoreAPI::dbSingleton();

        // The key's first column: two index reads, not a scan.
        $span = $db->get_row( sprintf( 'SELECT MIN(yyyymmdd) AS lo, MAX(yyyymmdd) AS hi FROM %s', $table ) );

        if ( ! is_array( $span ) || empty( $span['lo'] ) ) {

            return null;
        }

        $zone = new \DateTimeZone( date_default_timezone_get() );
        $day  = \DateTimeImmutable::createFromFormat( '!Ymd', (string) (int) $span['lo'], $zone );
        $last = (int) $span['hi'];

        if ( $day === false ) {

            $this->e->notice( sprintf( '%s holds a day that is not a date: %s', $table, $span['lo'] ) );

            return false;
        }

        while ( (int) $day->format( 'Ymd' ) <= $last ) {

            $next = $day->modify( '+1 day' );

            $sql = sprintf( 'UPDATE %s SET %s = %s WHERE yyyymmdd = %d AND %s IS NULL',
                $table, self::COLUMN,
                self::hhmmSql( 'ts', $zone,
                    $day->getTimestamp() - self::MARGIN_SECONDS, $next->getTimestamp() + self::MARGIN_SECONDS ),
                (int) $day->format( 'Ymd' ), self::COLUMN );

            if ( $db->query( $sql ) === false ) {

                $this->e->notice( sprintf( 'Writing %s.%s for %s failed', $table, self::COLUMN, $day->format( 'Ymd' ) ) );

                return false;
            }

            $day = $next;
        }

        return (int) $span['lo'];
    }

    /**
     * SQL for a microsecond timestamp column's time of day as HHMM in $zone,
     * correct for any instant from $from to $to (Unix seconds).
     *
     * The zone's UTC offsets over that span come from PHP, as a CASE on the
     * instants they change, newest first. What is left is integer arithmetic,
     * the same reading TrackingEventHelpers::hhmm() makes at ingest.
     *
     * @param  string        $column a column or expression, in microseconds
     * @param  \DateTimeZone $zone
     * @param  int           $from
     * @param  int           $to
     * @return string
     */
    public static function hhmmSql( $column, \DateTimeZone $zone, $from, $to ) {

        $transitions = $zone->getTransitions( (int) $from, (int) $to );

        if ( ! $transitions ) {

            $transitions = [ [ 'ts' => (int) $from,
                'offset' => $zone->getOffset( new \DateTimeImmutable( '@' . (int) $from ) ) ] ];
        }

        // The first entry is the offset in force at $from; the rest are changes after it.
        $offset = (string) (int) $transitions[0]['offset'];

        foreach ( array_slice( $transitions, 1 ) as $change ) {

            $offset = sprintf( 'CASE WHEN %s >= %d THEN %d ELSE %s END',
                $column, (int) $change['ts'] * 1000000, (int) $change['offset'], $offset );
        }

        $local = sprintf( '(FLOOR(%s / 1000000) + %s)', $column, $offset );

        return sprintf( 'FLOOR(MOD(%1$s, 86400) / 3600) * 100 + FLOOR(MOD(%1$s, 3600) / 60)', $local );
    }
}
