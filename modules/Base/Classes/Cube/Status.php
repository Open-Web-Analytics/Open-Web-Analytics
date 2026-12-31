<?php
namespace OWA\Module\Base\Classes\Cube;

/**
 * The health of each Property's reporting cube, as the Reporting Cubes screen
 * shows it.
 *
 * NOTHING HERE IS STORED. Every answer is read from what already exists: the
 * cube's partitions and their built_at, raw, the rebuild-cube job's row, and
 * the custom dimension registry. So the screen cannot disagree with what a
 * build will do -- "behind from" is Builder::catchUpFrom(), the same walk the
 * next scheduled build takes, and the scheduler verdict is JobStatus, the same
 * one cmd=schedule-status prints.
 *
 * Each cube gets a list of checks, each GREEN, YELLOW or RED with one line
 * saying why, and a level that is the worst of them:
 *
 *   red     reports are wrong or will stop updating unless someone acts
 *   yellow  something is off that the next scheduled build, or time, resolves
 *   green   nothing to do
 *
 * @phpstan-import-type Row from \OWA\Core\Db
 * @phpstan-import-type Span from \OWA\Core\Db
 * @phpstan-import-type JobState from \OWA\Module\Base\Classes\JobStatus
 * @phpstan-type Check array{key: string, label: string, level: string, detail: string}
 * @phpstan-type Summary array{property_id: string, name: string, table: string, exists: bool, checks: list<Check>, behind_from: int|null, scheduler: JobState, level: string}
 * @phpstan-type DayRow array{day: int, raw: int, cube: int, partition: string, built_at: int|null, settled: bool, next_build: int|null}
 * @phpstan-type PartitionFacts array{count: int, first: int|null, lead_end: int|null, daily_through: int|null, today_daily: bool, catch_all: string, catch_all_rows: int}
 * @phpstan-type Readiness array{state: string, headline: string, message: string, cron: string, property_id: string}
 * @phpstan-type StoreState array{name: string, label: string, default: bool, state: string, level: string, behind_from: int|null, built_through: int|null, detail: string}
 *
 * A Check's level is GREEN, YELLOW or RED.
 */
class Status {

    const GREEN  = 'green';
    const YELLOW = 'yellow';
    const RED    = 'red';

    /** The job whose runs build every cube. */
    const JOB = 'rebuild-cube';

    /** How many recent days the detail screen tabulates. */
    const DAYS = 14;

    /** Lead left before rows reach the catch-all: red under the first, yellow under the second. */
    const LEAD_RED_DAYS    = 7;
    const LEAD_YELLOW_DAYS = 30;

    /**
     * Every cube, plus every Property that has collected but has no cube yet,
     * worst first.
     *
     * @return list<Summary> one summary() per Property
     */
    public static function all() {

        $job = \OWA\Module\Base\Classes\JobStatus::forJob( self::JOB );
        $ids = array_unique( array_merge( array_keys( Cubes::kept() ), Cubes::awaitingFirstBuild() ) );
        $out = [];

        foreach ( $ids as $property_id ) {

            $out[] = self::summary( (string) $property_id, $job );
        }

        $rank = [ self::RED => 0, self::YELLOW => 1, self::GREEN => 2 ];

        usort( $out, function ( $a, $b ) use ( $rank ) {

            return [ $rank[ $a['level'] ], $a['name'] ] <=> [ $rank[ $b['level'] ], $b['name'] ];
        } );

        return $out;
    }

    /**
     * One Property's cube: its checks and the worst of them.
     *
     * @param string     $property_id
     * @param JobState|null $job  JobStatus::forJob( self::JOB ), passed in by all() so it is read once
     * @return Summary
     */
    public static function summary( $property_id, $job = null ) {

        $job   = $job ?? \OWA\Module\Base\Classes\JobStatus::forJob( self::JOB );
        $table = Cubes::tableFor( $property_id );

        $out = [
            'property_id' => (string) $property_id,
            'name'        => self::propertyName( $property_id ),
            'table'       => $table,
            'exists'      => $table !== '' && Cubes::store( $property_id )->exists(),
            'checks'      => [],
            'behind_from' => null,
            'scheduler'   => $job,
        ];

        $scheduler = self::schedulerCheck( $job );

        $out['checks'][] = $scheduler;

        if ( ! $out['exists'] ) {

            $earliest = Cubes::earliestDay( $property_id );

            $out['checks'][] = self::check( 'cube', \OWA\Core\CoreAPI::t( 'Cube' ),
                $scheduler['level'] === self::RED ? self::RED : self::YELLOW,
                $earliest
                    ? sprintf( \OWA\Core\CoreAPI::t( 'Not created yet. Raw holds data from %s; the next scheduled reporting update creates '
                             . 'the cube and fills it from that day.' ), self::day( $earliest ) )
                    : \OWA\Core\CoreAPI::t( 'Not created yet, and nothing has been collected.' ) );

            $out = self::withOtherStores( $out, $property_id, $scheduler['level'] === self::RED );

            $out['level'] = self::worst( $out['checks'] );

            return $out;
        }

        $last = self::lastBuildCheck( $job, $table );

        $out['checks'][] = $last;

        $builder = new Builder( $property_id );

        $out['behind_from'] = $builder->catchUpFrom( (int) date( 'Ymd', strtotime( '-1 day' ) ) );

        $out['checks'][] = self::builtCheck( $out['behind_from'],
            $scheduler['level'] === self::RED || $last['level'] === self::RED );

        $out['checks'][] = self::partitionsCheck( $property_id );
        $out['checks'][] = self::dimensionsCheck( $property_id );

        foreach ( self::cubeVersionChecks( $property_id ) as $check ) {

            $out['checks'][] = $check;
        }

        $out = self::withOtherStores( $out, $property_id,
            $scheduler['level'] === self::RED || $last['level'] === self::RED );

        $out['level'] = self::worst( $out['checks'] );

        return $out;
    }

    /**
     * A check for each of the Property's reporting stores whose cube version
     * differs from the code's (Schema): yellow while its steps are due, red
     * when a newer release put it ahead.
     *
     * @param string $property_id
     * @return list<array<string, mixed>>
     */
    public static function cubeVersionChecks( $property_id ) {

        $required = Schema::required();
        $types    = Cubes::storeTypes();
        $out      = [];

        foreach ( Cubes::activeStores( $property_id ) as $name ) {

            $recorded = Schema::recorded( $property_id, $name );

            if ( $recorded === $required ) {

                continue;
            }

            $out[] = self::check( 'cube_version_' . $name,
                sprintf( \OWA\Core\CoreAPI::t( 'Cube version, %s' ), $types[ $name ]['label'] ?? $name ),
                $recorded < $required ? self::YELLOW : self::RED,
                $recorded < $required
                    ? sprintf( \OWA\Core\CoreAPI::t( 'At version %1$d of %2$d. The scheduled update-cube-schema job applies the steps between; until then it is not loaded or read.' ), $recorded, $required )
                    : sprintf( \OWA\Core\CoreAPI::t( 'At version %1$d, ahead of the %2$d this release expects, so it is not loaded or read. Roll it back with the newer release\'s cmd=storage-reporting-update-schema rollback=base.%1$d.' ), $recorded, $required ) );
        }

        return $out;
    }

    /**
     * A summary with a check for each other store the Property is kept in.
     *
     * @param  array<string, mixed> $out
     * @param  string $property_id
     * @param  bool   $stuck the scheduler or the last build is red
     * @return array<string, mixed>
     */
    protected static function withOtherStores( array $out, $property_id, $stuck ) {

        $read = Cubes::readStore( $property_id )['name'];

        foreach ( self::stores( $property_id, $stuck ) as $state ) {

            if ( $state['name'] !== $read ) {

                $out['checks'][] = self::check( 'store_' . $state['name'], $state['label'], $state['level'], $state['detail'] );
            }
        }

        return $out;
    }

    /**
     * Each of a Property's reporting stores: whether its cube is there and up to
     * date, and the newest day it holds a build of.
     *
     * A store that cannot be reached is red when reports should be read from
     * it, since they are read from another meanwhile; yellow otherwise.
     *
     * @param  string $property_id
     * @param  bool   $stuck the scheduler or the last build is red
     * @return list<StoreState> in Cubes::storeTypes() order
     */
    public static function stores( $property_id, $stuck = false ) {

        $types     = Cubes::storeTypes();
        $default   = Cubes::defaultStore( $property_id );
        $yesterday = (int) date( 'Ymd', strtotime( '-1 day' ) );
        $out       = [];

        foreach ( Cubes::activeStores( $property_id ) as $name ) {

            $row = [
                'name'          => $name,
                'label'         => $types[ $name ]['label'] ?? $name,
                'default'       => $name === $default,
                'state'         => '',
                'level'         => self::GREEN,
                'behind_from'   => null,
                'built_through' => null,
                'detail'        => '',
            ];

            $store = Cubes::storeNamed( $name, $property_id );

            if ( ! $store ) {

                $row['state']  = 'unreachable';
                $row['level']  = $row['default'] ? self::RED : self::YELLOW;
                $row['detail'] = $row['default']
                    ? \OWA\Core\CoreAPI::t( 'Cannot be reached, so reports are read from another store and nothing is built here. Check its settings.' )
                    : \OWA\Core\CoreAPI::t( 'Cannot be reached, so nothing is built here. Check its settings.' );

            } elseif ( ! $store->exists() ) {

                $row['state']  = 'missing';
                $row['level']  = $stuck ? self::RED : self::YELLOW;
                $row['detail'] = \OWA\Core\CoreAPI::t( 'Not created yet. The next scheduled reporting update creates it and fills it from the first day of data.' );

            } else {

                $builder              = new Builder( $property_id, $store, $name );
                $row['behind_from']   = $builder->catchUpFrom( $yesterday );
                $row['built_through'] = self::builtThrough( $builder, $property_id );

                if ( $row['behind_from'] === null ) {

                    $row['state']  = 'current';
                    $row['detail'] = $row['built_through']
                        ? sprintf( \OWA\Core\CoreAPI::t( 'Up to date. Built through %s.' ), self::day( $row['built_through'] ) )
                        : \OWA\Core\CoreAPI::t( 'Up to date.' );

                } else {

                    $row['state']  = 'behind';
                    $row['level']  = $stuck ? self::RED : self::YELLOW;
                    $row['detail'] = sprintf( \OWA\Core\CoreAPI::t( 'Behind from %s. The next scheduled reporting update catches up from there.' ),
                        self::day( $row['behind_from'] ) );
                }
            }

            $out[] = $row;
        }

        return $out;
    }

    /**
     * The newest day a store holds a build of: the last day of the newest
     * batch it holds a build of, no later than today.
     *
     * @param  Builder $builder
     * @param  string  $property_id
     * @return int|null yyyymmdd
     */
    protected static function builtThrough( Builder $builder, $property_id ) {

        $today = (int) date( 'Ymd' );
        $first = Cubes::earliestDay( $property_id );
        $spans = $first ? $builder->batches( min( (int) $first, $today ), $today ) : [];

        for ( $i = count( $spans ) - 1; $i >= 0; $i-- ) {

            if ( (int) $spans[ $i ]['start'] > $today ) {

                continue;
            }

            if ( $builder->builtAt( $spans[ $i ] ) !== null ) {

                $last = (int) date( 'Ymd', (int) strtotime( (string) $spans[ $i ]['less_than'] . ' -1 day' ) );

                return min( $last, $today );
            }
        }

        return null;
    }

    /**
     * summary(), plus what the detail screen tabulates.
     *
     * @param string $property_id
     * @return array{property_id: string, name: string, table: string, exists: bool, checks: list<Check>, behind_from: int|null, scheduler: JobState, level: string, days: list<DayRow>, partitions: PartitionFacts|array{}, dimensions: list<Row>, stores: list<StoreState>}  summary() plus the tables
     */
    public static function detail( $property_id ) {

        $out = self::summary( $property_id );

        $out['days']       = [];
        $out['partitions'] = [];
        $out['dimensions'] = Dimensions::forProperty( $property_id );
        $out['stores']     = self::stores( $property_id );

        if ( ! $out['exists'] ) {

            return $out;
        }

        $out['partitions'] = self::partitionFacts( $property_id );
        $out['days']       = self::recentDays( $property_id );

        return $out;
    }

    /**
     * Per recent day: raw rows for the Property, cube rows, the partition that
     * holds the day and when the day was last built. A gap is raw above zero with
     * the cube at zero, or the two disagreeing on a settled day. Today's row
     * also says when a routine run rebuilds it next (Builder::nextBuildDue()),
     * the others null.
     *
     * @param  string $property_id
     * @return list<DayRow> newest first
     */
    public static function recentDays( $property_id ) {

        $to   = (int) date( 'Ymd' );
        $from = (int) date( 'Ymd', strtotime( '-' . ( self::DAYS - 1 ) . ' days' ) );

        $raw  = self::countsByDay(
            \OWA\Core\CoreAPI::entityFactory( 'base.event_raw' )->getTableName(),
            $from, $to, Cubes::siteIds( $property_id ) );
        $store = Cubes::store( $property_id );
        $cube  = $store->countsByDay( $from, $to );

        $builder = new Builder( $property_id );
        $spans   = $store->spans();
        $rows    = [];

        for ( $i = 0; $i < self::DAYS; $i++ ) {

            $day   = (int) date( 'Ymd', strtotime( "-$i days" ) );
            $span  = self::spanFor( $spans, $day );
            $batch = self::spanFor( $builder->batches( $day, $day ), $day );

            $built_at = $batch ? $builder->builtAt( $batch ) : null;

            $rows[] = [
                'day'        => $day,
                'raw'        => (int) ( $raw[ $day ] ?? 0 ),
                'cube'       => (int) ( $cube[ $day ] ?? 0 ),
                'partition'  => $span ? $span['name'] : '',
                'built_at'   => $built_at,
                'settled'    => $batch ? $builder->isSettled( $batch, $built_at ) : false,
                'next_build' => $i === 0 && $batch && $built_at !== null
                    ? Builder::dueAt( $built_at, $builder->buildMsec( $batch, $built_at ) ) : null,
            ];
        }

        return $rows;
    }

    /**
     * Whether a Property can be reported on, and if not, what to tell the
     * reader. Null when the Property's cube exists.
     *
     * This answers "is reporting ready?", not "is the tag working?" -- that is
     * the Tracking Tag screen's question (SitesInvocation::lastEventReceived()).
     * So it never reads raw: a cube is created only by a scheduled build, and
     * what stands between a Property and its first cube is either the scheduler
     * or the next build.
     *
     * @param string $property_id '' when there is none
     * @return Readiness|null
     */
    public static function readinessOfProperty( $property_id ) {

        $property_id = (string) $property_id;

        // Before exists(): a cube at another version is not read at all.
        if ( $property_id !== '' && ! Schema::readable( $property_id ) ) {

            return self::readinessUpdating( $property_id );
        }

        if ( $property_id !== '' && Cubes::exists( $property_id ) ) {

            return null;
        }

        $health = \OWA\Module\Base\Classes\SchedulerHealth::problem();
        $next   = null;

        if ( $property_id !== '' && ! $health ) {

            $next = \OWA\Module\Base\Classes\JobStatus::forJob( self::JOB )['next'];
        }

        return self::readinessFor( $property_id, (bool) $health, $next );
    }

    /**
     * Reports while the store they are read from is not at the code's cube
     * version (Schema): its steps are queued, or it was put back from a newer
     * release.
     *
     * @param string $property_id
     * @return Readiness
     */
    public static function readinessUpdating( $property_id ) {

        $behind = Schema::recorded( $property_id, Cubes::readStore( $property_id )['name'] ) < Schema::required();

        return [
            'state'       => 'updating',
            'headline'    => \OWA\Core\CoreAPI::t( 'Reports are being updated.' ),
            'message'     => $behind
                ? \OWA\Core\CoreAPI::t( 'This release changes the reporting cube, and this Property\'s cube has not been updated yet. Reports return once the scheduled update has run.' )
                : \OWA\Core\CoreAPI::t( 'This Property\'s reporting cube was updated by a newer release than this one. Reports return once the newer release rolls it back.' ),
            'cron'        => '',
            'property_id' => (string) $property_id,
        ];
    }

    /**
     * The message for each way reporting can be not ready. Pure, so each can be
     * asserted without an installation in that state.
     *
     * @param string   $property_id  '' when the Profile has no Property
     * @param bool     $scheduler_down
     * @param int|null $next         when the next scheduled build is due
     * @return Readiness
     */
    public static function readinessFor( $property_id, $scheduler_down, $next ) {

        if ( $property_id === '' ) {

            return [
                'state'       => 'no_property',
                'headline'    => \OWA\Core\CoreAPI::t( 'This Profile belongs to no Property.' ),
                'message'     => \OWA\Core\CoreAPI::t( 'Reports are built per Property. Assign this Profile to a Property.' ),
                'cron'        => '',
                'property_id' => '',
            ];
        }

        if ( $scheduler_down ) {

            return [
                'state'       => 'scheduler',
                'headline'    => \OWA\Core\CoreAPI::t( 'Reports need the job scheduler.' ),
                'message'     => \OWA\Core\CoreAPI::t( 'Scheduled jobs build the reporting data and are not running. Add this line to the crontab of the user that owns the OWA files:' ),
                'cron'        => \OWA\Module\Base\Classes\SchedulerHealth::cronLine(),
                'property_id' => (string) $property_id,
            ];
        }

        return [
            'state'       => 'waiting',
            'headline'    => \OWA\Core\CoreAPI::t( 'No reporting data yet.' ),
            'message'     => ( $next
                ? sprintf( \OWA\Core\CoreAPI::t( 'Reports appear after the first scheduled reporting update with data. The next one is due %s.' ),
                    \OWA\Module\Base\Classes\JobStatus::readable( $next ) )
                : \OWA\Core\CoreAPI::t( 'Reports appear after the first scheduled reporting update with data.' ) )
                . ' ' . \OWA\Core\CoreAPI::t( 'Each Observation Profile\'s Tracking Tag page shows whether data has arrived.' ),
            'cron'        => '',
            'property_id' => (string) $property_id,
        ];
    }

    /**
     * Why a report's "Data as of" time will not move on its own, or ''.
     *
     * The stamp is the newest build time among the rows a report read, so it
     * can look recent while a day is missing -- a catch-up that stopped leaves
     * the partitions before the failure freshly built. So the warning is not
     * read off the stamp: it is whether the scheduler is running, and whether
     * its last build stopped on this cube. Both are cheap -- the first is the
     * header banner's memoised answer, the second one row of a four-row table
     * -- because this is asked on report pages.
     *
     * @param string $property_id
     * @return string
     */
    public static function asOfWarning( $property_id ) {

        if ( \OWA\Module\Base\Classes\SchedulerHealth::problem() ) {

            return self::asOfWarningFor( true, '', '', '' );
        }

        $job = \OWA\Core\CoreAPI::entityFactory( 'base.scheduled_job' );
        $job->getByColumn( 'job_name', self::JOB );

        return self::asOfWarningFor( false, (string) $job->get( 'last_status' ),
            (string) $job->get( 'last_message' ), Cubes::tableFor( $property_id ) );
    }

    /**
     * asOfWarning()'s answer from its inputs. Pure, so each case can be
     * asserted without an installation in that state.
     *
     * @param bool   $scheduler_down
     * @param string $last_status   the rebuild-cube job's
     * @param string $last_message  the rebuild-cube job's
     * @param string $table         this Property's cube
     * @return string
     */
    public static function asOfWarningFor( $scheduler_down, $last_status, $last_message, $table ) {

        if ( $scheduler_down ) {

            return \OWA\Core\CoreAPI::t( 'the scheduled reporting update is not running' );
        }

        if ( $table !== '' && $last_status === 'failed'
                && strpos( $last_message, $table . ' stopped at' ) !== false ) {

            return \OWA\Core\CoreAPI::t( 'the last reporting update stopped on this Property\'s cube' );
        }

        return '';
    }

    /**
     * How far the cube's partitions reach, and what is in the catch-all.
     *
     * @param string $property_id
     * @return PartitionFacts
     */
    public static function partitionFacts( $property_id ) {

        $store = Cubes::store( $property_id );
        $spans = $store->spans();
        $today = (int) date( 'Ymd' );

        $out = [
            'count'          => count( $spans ),
            'first'          => $spans ? (int) $spans[0]['start'] : null,
            'lead_end'       => $spans ? (int) end( $spans )['less_than'] : null,
            'daily_through'  => null,
            'today_daily'    => false,
            'catch_all'      => '',
            'catch_all_rows' => 0,
        ];

        foreach ( $spans as $span ) {

            if ( self::isOneDay( $span ) && (int) $span['less_than'] > $today ) {

                $out['daily_through'] = (int) date( 'Ymd', strtotime( $span['less_than'] . ' -1 day' ) );

                if ( (int) $span['start'] === $today ) {

                    $out['today_daily'] = true;
                }
            }
        }

        $outside = $store->outsideSpans();

        $out['catch_all']      = $outside['name'];
        $out['catch_all_rows'] = $outside['rows'];

        return $out;
    }

    /**
     * Whether the scheduled build is running on time, as cmd=schedule-status judges it.
     *
     * @param  JobState $job
     * @return Check
     */
    protected static function schedulerCheck( array $job ) {

        $health = \OWA\Module\Base\Classes\SchedulerHealth::problem();

        if ( $health ) {

            return self::check( 'scheduler', \OWA\Core\CoreAPI::t( 'Scheduled reporting update' ), self::RED,
                sprintf( \OWA\Core\CoreAPI::t( '%1$s Cubes are built only by the scheduler, so reports will not '
                    . 'update until it runs. Add this cron entry: %2$s' ),
                    $health['headline'], \OWA\Module\Base\Classes\SchedulerHealth::cronLine() ) );
        }

        if ( $job['running'] ) {

            return self::check( 'scheduler', \OWA\Core\CoreAPI::t( 'Scheduled reporting update' ), self::GREEN, \OWA\Core\CoreAPI::t( 'Running now.' ) );
        }

        if ( $job['reason'] !== null ) {

            return self::check( 'scheduler', \OWA\Core\CoreAPI::t( 'Scheduled reporting update' ), self::RED, $job['reason'] );
        }

        return self::check( 'scheduler', \OWA\Core\CoreAPI::t( 'Scheduled reporting update' ), self::GREEN, $job['next']
            ? sprintf( \OWA\Core\CoreAPI::t( 'On schedule. Next run %s.' ), \OWA\Module\Base\Classes\JobStatus::readable( $job['next'] ) )
            : \OWA\Core\CoreAPI::t( 'On schedule.' ) );
    }

    /**
     * Whether the last scheduled run stopped on THIS cube.
     *
     * The run's message is where the builder records it -- "<table> stopped at
     * <partition>: <reason>", first failure first -- and the scheduler keeps it
     * in last_message.
     *
     * @param  JobState $job
     * @param  string   $table  this Property's cube
     * @return Check
     */
    protected static function lastBuildCheck( array $job, $table ) {

        $row = $job['row'];

        if ( ! $row || empty( $row['last_run_at'] ) ) {

            return self::check( 'last_build', \OWA\Core\CoreAPI::t( 'Last update' ), self::YELLOW,
                \OWA\Core\CoreAPI::t( 'The scheduled reporting update has never run.' ) );
        }

        $when    = \OWA\Module\Base\Classes\JobStatus::readable( $row['last_run_at'] );
        $message = (string) ( $row['last_message'] ?? '' );

        if ( ( $row['last_status'] ?? '' ) === 'failed' && strpos( $message, $table . ' stopped at' ) !== false ) {

            $mine = substr( $message, strpos( $message, $table . ' stopped at' ) );
            $mine = strtok( $mine, ';' );

            return self::check( 'last_build', \OWA\Core\CoreAPI::t( 'Last update' ), self::RED, sprintf(
                \OWA\Core\CoreAPI::t( 'Stopped at %s: %s. The next scheduled reporting update resumes there; it is retried at every run.' ),
                $when, rtrim( substr( $mine, strlen( $table . ' stopped at ' ) ), '. ' ) ) );
        }

        return self::check( 'last_build', \OWA\Core\CoreAPI::t( 'Last update' ), self::GREEN, sprintf(
            ( $row['last_status'] ?? '' ) === 'failed' ? \OWA\Core\CoreAPI::t( '%s, failed on another cube.' ) : \OWA\Core\CoreAPI::t( '%s, ok.' ),
            $when ) );
    }

    /**
     * Whether everything before yesterday is settled.
     *
     * @param  int|null $behind_from  Builder::catchUpFrom()'s answer
     * @param  bool     $stuck        the scheduler or the last build is red
     * @return Check
     */
    protected static function builtCheck( $behind_from, $stuck ) {

        if ( $behind_from === null ) {

            return self::check( 'built', \OWA\Core\CoreAPI::t( 'Built through' ), self::GREEN,
                \OWA\Core\CoreAPI::t( 'Up to date: every day before yesterday is settled.' ) );
        }

        return self::check( 'built', \OWA\Core\CoreAPI::t( 'Built through' ), $stuck ? self::RED : self::YELLOW, sprintf( $stuck
                ? \OWA\Core\CoreAPI::t( 'Behind from %s. The scheduled reporting update is not reaching it -- see above.' )
                : \OWA\Core\CoreAPI::t( 'Behind from %s. The next scheduled reporting update catches up from there.' ),
            self::day( $behind_from ) ) );
    }

    /**
     * Rows in the catch-all, how far the lead reaches, and whether today is a daily partition.
     *
     * @param  string $property_id
     * @return Check
     */
    protected static function partitionsCheck( $property_id ) {

        $facts = self::partitionFacts( $property_id );

        if ( $facts['catch_all_rows'] > 0 ) {

            return self::check( 'partitions', \OWA\Core\CoreAPI::t( 'Partitions' ), self::RED, sprintf(
                \OWA\Core\CoreAPI::tn( '%s row is in the catch-all partition %s, which no reporting update can rewrite. The dated '
              . 'partitions have run out: run cmd=storage-reporting-optimize.', '%s rows are in the catch-all partition %s, which no reporting update can rewrite. The dated '
              . 'partitions have run out: run cmd=storage-reporting-optimize.', $facts['catch_all_rows'] ),
                \OWA\Core\Strings::formatNumber( $facts['catch_all_rows'] ), $facts['catch_all'] ) );
        }

        $lead_days = $facts['lead_end']
            ? (int) floor( ( strtotime( (string) $facts['lead_end'] ) - strtotime( date( 'Ymd' ) ) ) / 86400 )
            : 0;

        if ( $lead_days < self::LEAD_RED_DAYS ) {

            return self::check( 'partitions', \OWA\Core\CoreAPI::t( 'Partitions' ), self::RED, sprintf(
                \OWA\Core\CoreAPI::tn( 'Dated partitions end %s, %d day away; after that rows land in the catch-all. '
              . 'Run cmd=storage-reporting-optimize, which the optimize-reporting job does daily.',
                'Dated partitions end %s, %d days away; after that rows land in the catch-all. '
              . 'Run cmd=storage-reporting-optimize, which the optimize-reporting job does daily.', $lead_days ),
                $facts['lead_end'] ? self::day( $facts['lead_end'] ) : \OWA\Core\CoreAPI::t( 'now' ), $lead_days ) );
        }

        if ( $lead_days < self::LEAD_YELLOW_DAYS ) {

            return self::check( 'partitions', \OWA\Core\CoreAPI::t( 'Partitions' ), self::YELLOW, sprintf(
                \OWA\Core\CoreAPI::tn( 'Dated partitions end %s, %d day away. The optimize-reporting job normally keeps a year '
              . 'ahead; check that it is running.', 'Dated partitions end %s, %d days away. The optimize-reporting job normally keeps a year '
              . 'ahead; check that it is running.', $lead_days ), self::day( $facts['lead_end'] ), $lead_days ) );
        }

        if ( ! $facts['today_daily'] ) {

            return self::check( 'partitions', \OWA\Core\CoreAPI::t( 'Partitions' ), self::YELLOW,
                \OWA\Core\CoreAPI::t( 'Today is not in a daily partition, so every reporting update of today copies the rest of its period. '
              . 'cmd=storage-reporting-optimize carves the daily front back.' ) );
        }

        return self::check( 'partitions', \OWA\Core\CoreAPI::t( 'Partitions' ), self::GREEN, sprintf(
            \OWA\Core\CoreAPI::tn( '%d partition, from %s; daily through %s; dated through %s; catch-all empty.',
                '%d partitions, from %s; daily through %s; dated through %s; catch-all empty.', $facts['count'] ),
            $facts['count'], self::day( $facts['first'] ), self::day( $facts['daily_through'] ),
            self::day( (int) date( 'Ymd', strtotime( $facts['lead_end'] . ' -1 day' ) ) ) ) );
    }

    /**
     * Custom dimensions whose column is not on the cube yet, or could not be added.
     *
     * @param  string $property_id
     * @return Check
     */
    protected static function dimensionsCheck( $property_id ) {

        $failed  = 0;
        $pending = 0;
        $all     = Dimensions::forProperty( $property_id );

        foreach ( $all as $dimension ) {

            if ( $dimension['state'] === 'failed' ) {

                $failed++;

            } elseif ( $dimension['state'] !== 'applied' ) {

                $pending++;
            }
        }

        if ( $failed ) {

            return self::check( 'dimensions', \OWA\Core\CoreAPI::t( 'Custom dimensions' ), self::YELLOW, sprintf(
                \OWA\Core\CoreAPI::tn( '%d could not be added to the cube; the Custom Dimensions screen says why.',
                    '%d could not be added to the cube; the Custom Dimensions screen says why.', $failed ), $failed ) );
        }

        if ( $pending ) {

            return self::check( 'dimensions', \OWA\Core\CoreAPI::t( 'Custom dimensions' ), self::YELLOW, sprintf(
                \OWA\Core\CoreAPI::tn( '%d waiting for its column, added at the next reporting update or within fifteen minutes.',
                    '%d waiting for their column, added at the next reporting update or within fifteen minutes.', $pending ), $pending ) );
        }

        return self::check( 'dimensions', \OWA\Core\CoreAPI::t( 'Custom dimensions' ), self::GREEN,
            $all ? sprintf( \OWA\Core\CoreAPI::tn( '%d registered, reportable.', '%d registered, all reportable.', count( $all ) ), count( $all ) )
                 : \OWA\Core\CoreAPI::t( 'None registered.' ) );
    }

    /**
     * Row counts per day, for a table with (site_id, yyyymmdd) indexed.
     *
     * @param string        $table
     * @param int           $from
     * @param int           $to
     * @param string[]|null $sites  null for every row (a cube holds one Property's)
     * @return array<int, int> yyyymmdd => count
     */
    protected static function countsByDay( $table, $from, $to, $sites ) {

        $db     = \OWA\Core\CoreAPI::dbSingleton();
        $where  = sprintf( 'yyyymmdd >= %d AND yyyymmdd <= %d', (int) $from, (int) $to );
        $params = [];

        if ( $sites !== null ) {

            if ( ! $sites ) {

                return [];
            }

            $params = array_map( 'strval', array_values( $sites ) );
            $where .= ' AND site_id IN (' . \OWA\Core\Db::placeholders( count( $params ) ) . ')';
        }

        $out = [];

        foreach ( (array) $db->get_results( sprintf(
                'SELECT yyyymmdd, COUNT(*) AS n FROM %s WHERE %s GROUP BY yyyymmdd', $table, $where ), $params ) as $row ) {

            $out[ (int) $row['yyyymmdd'] ] = (int) $row['n'];
        }

        return $out;
    }

    /**
     * The partition holding a day, or null.
     *
     * @param  list<Span> $spans
     * @param  int $day  yyyymmdd
     * @return Span|null
     */
    protected static function spanFor( array $spans, $day ) {

        foreach ( $spans as $span ) {

            if ( (int) $span['start'] <= $day && $day < (int) $span['less_than'] ) {

                return $span;
            }
        }

        return null;
    }

    /**
     * @param  Span $span
     * @return bool
     */
    protected static function isOneDay( array $span ) {

        return date( 'Ymd', strtotime( $span['start'] . ' +1 day' ) ) === (string) $span['less_than'];
    }

    /**
     * @param  string $property_id
     * @return string its name, or the id when it has none
     */
    protected static function propertyName( $property_id ) {

        $property = \OWA\Core\CoreAPI::entityFactory( 'base.property' );
        $property->load( $property_id );

        return (string) ( $property->get( 'name' ) ?: $property_id );
    }

    /**
     * yyyymmdd as a person reads it.
     *
     * @param  int|string|null $yyyymmdd
     * @return string
     */
    public static function day( $yyyymmdd ) {

        $ts = strtotime( (string) $yyyymmdd );

        return $ts ? \OWA\Core\Strings::formatDate( $ts, 'dMMMy', 'j M Y' ) : (string) $yyyymmdd;
    }

    /**
     * @param  string $key
     * @param  string $label
     * @param  string $level  GREEN, YELLOW or RED
     * @param  string $detail
     * @return Check
     */
    protected static function check( $key, $label, $level, $detail ) {

        return [ 'key' => $key, 'label' => $label, 'level' => $level, 'detail' => $detail ];
    }

    /**
     * The worst level among the checks.
     *
     * @param  array<array{level: string}> $checks
     * @return string
     */
    public static function worst( array $checks ) {

        $level = self::GREEN;

        foreach ( $checks as $check ) {

            if ( $check['level'] === self::RED ) {

                return self::RED;
            }

            if ( $check['level'] === self::YELLOW ) {

                $level = self::YELLOW;
            }
        }

        return $level;
    }
}
