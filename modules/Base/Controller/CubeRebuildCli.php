<?php
namespace OWA\Module\Base\Controller;

/**
 * Rebuild the reporting cubes from owa_event_raw, a batch of days at a time.
 *
 *   cmd=cube-rebuild                     yesterday and today
 *   cmd=cube-rebuild from=20260901       that date through to today
 *   cmd=cube-rebuild from=20260901 to=20260930
 *   cmd=cube-rebuild days=3              the last 3 days, today included
 *   cmd=cube-rebuild property=<id>       just that Property's cube
 *   cmd=cube-rebuild days=3 --dry-run    print the statements, run nothing
 *   cmd=cube-rebuild steps=1             per-step timings and counts
 *
 * ONE CUBE PER PROPERTY. Raw is shared; owa_event_<property id> is not. With no
 * property= this covers every cube that exists plus every Property that has raw
 * rows in the range -- the second half being how a cube comes to exist at all:
 * it is created here, on a Property's first data, rather than when the Property
 * is created. Seventy-odd partitions at seconds each are not worth spending on
 * a Property that has never collected anything, and creating it on the first
 * event would put that CREATE TABLE inside a beacon request.
 *
 * The cost of a cube that has stopped collecting is one empty batch per run,
 * and it is not optional: skipping it would leave rows in the cube that raw no
 * longer has.
 *
 * Convergent: a batch rebuilt twice comes out the same, so a missed run costs
 * freshness and nothing else.
 *
 * THE BUILD WORKS IN BATCHES OF DAYS (Cube\Batches): a day at a time where the
 * routine run works, a month at a time further back, cut to the dates named.
 * How a store lays out its rows is the store's affair (Store::replace()): a
 * MySQL cube exchanges a partition once every batch inside it is built.
 *
 * NAMED DATES ARE WIDENED BY A DAY EACH SIDE (resolveRange()). A build reads a
 * day either side of its batch for the sessions that cross midnight, so a
 * correction to one day can change its neighbours' exits and session totals.
 *
 * REGISTERED AS `rebuild-cube`, every five minutes at a spread offset
 * (Cron::minutelySpreadFor()). The default range is yesterday and today, and a
 * routine run skips the days that have not changed, so most runs cost a scan
 * per day and no swap. Today changes on every run, so
 * a routine run rebuilds it only once it is due: ten times its last build's
 * duration after that build began, and at least five minutes
 * (Builder::nextBuildDue()).
 *
 * TWO CADENCES ARE POSSIBLE, one job each, because they answer
 * different questions. A frequent run over today sets how stale
 * a report can be; an infrequent run over the trailing window is where a late
 * first_visit or a session that closed after the last rebuild is picked up. An
 * installation that wants them states them in owa-config.php:
 *
 *   define( 'OWA_SCHEDULED_JOBS', array(
 *       'rebuild-cube-current' => array( 'command' => 'cube-rebuild',
 *           'schedule' => '0,15,30,45 * * * *' ),
 *       'rebuild-cube-window'  => array( 'command' => 'cube-rebuild',
 *           'schedule' => '@hourly', 'params' => array( 'days' => 3 ) ),
 *   ) );
 *
 * A plain array: Settings reads the constant only when is_array() holds, so a
 * serialize()d string is ignored and neither job is scheduled.
 *
 * Written long rather than as a step expression because the step form's slash
 * would have to be escaped to survive this docblock, and Cron::parse() refuses
 * the escaped text -- so the line an operator copied would leave the job
 * silently unscheduled. The two parse identically.
 *
 * The SCHEDULER's lock is keyed on the job name, so those two are not serialised
 * against each other by it. They are serialised here instead, by a lock keyed on
 * the cube itself (JobLease 'cube-build:<table>'): the staging and computed
 * tables are named after the target, so two builds of one cube would fight over
 * them, and the two cadences overlap on today by construction.
 * Keying it on the cube makes it per Property, so two Properties still build at
 * the same time -- and a Property whose cube is locked is skipped rather than
 * failing the run, since the build in progress produces what this one would.
 *
 * @phpstan-import-type Span from \OWA\Core\Db
 * @phpstan-type DayRange array{from: int, to: int}
 * @phpstan-type Outcome array<string, int|string>
 */
class CubeRebuildCli extends \OWA\Core\Controller\Cli {

    /** May be queued (JobQueue::isQueueable()): Retention and a late beacon for a settled day queue rebuilds. */
    const QUEUEABLE = true;

    /** See \OWA\Core\Controller\Cli::usage(). */
    public static function usage() {

        return [
            'description' => 'Rebuilds the reporting cubes from the raw event table, in batches of days. With no property=, covers every existing cube and every Property with raw events in the range, creating a cube on a Property\'s first data. Named dates are widened by a day on each side, for the sessions that cross midnight.',
            'arguments'   => [
                'from' => [
                    'type'        => 'date',
                    'description' => 'First date to rebuild. With no to=, the range runs through today. With no dates at all, the range is yesterday and today, and a cube that is behind is caught up from its oldest unsettled day.',
                ],
                'to' => [
                    'type'        => 'date',
                    'not_before'  => 'from',
                    'description' => 'Last date to rebuild, inclusive. With no from=, the range starts today.',
                ],
                'days' => [
                    'type'        => 'integer',
                    'min'         => 1,
                    'description' => 'The last n days, today included. Ignored when from= or to= is given.',
                ],
                'property' => [
                    'type'        => 'property',
                    'description' => 'Rebuild only this Property\'s cube, whether or not it has collected anything in the range.',
                ],
                '--dry-run' => [
                    'type'        => 'flag',
                    'description' => 'Print each batch\'s build statement, and change nothing. Says whether a missing cube would be created.',
                ],
                '--steps' => [
                    'type'        => 'flag',
                    'description' => 'After each batch, print the time and row count of every build step.',
                ],
            ],
        ];
    }

    /**
     * How long the per-cube build lock outlives proof of life.
     *
     * Sized for ONE batch, not a whole run, because the run refreshes after
     * each. A million-row batch takes minutes; thirty is generous against
     * that and short enough that a crashed build does not
     * block the next one for a working day.
     */
    const BUILD_LEASE = 1800;

    /**
     * The scheduler's and the job queue's lease: two of the five-minute
     * cadence, refreshed after each batch. A run outliving it is not
     * duplicated, because a second run skips a cube whose BUILD_LEASE is held.
     */
    const JOB_LEASE = 600;

    /**
     * Why a batch was not built, each counted on its own, so the summary
     * names the reasons that occurred: a first build's empty years do not
     * read as batches built before.
     */
    const SKIPPED = [
        'skipped_empty'     => '%d with no data',
        'skipped_unchanged' => '%d unchanged since their last build',
        'skipped_not_due'   => '%d for today, not due yet',
        'skipped_kept'      => '%d holding days raw no longer has',
    ];

    /** @return array<string, int> every SKIPPED reason at zero */
    private static function noneSkipped(): array {

        return array_fill_keys( array_keys( self::SKIPPED ), 0 );
    }

    /**
     * The run's last line: what was built, then what was skipped and why.
     *
     * @param array<string, int> $skipped a count per SKIPPED reason
     */
    public static function summary( int $built, int $cubes, bool $dry_run, array $skipped ): string {

        $line = sprintf( '%d batch%s across %d cube%s%s.',
            $built, $built === 1 ? '' : 'es', $cubes, $cubes === 1 ? '' : 's', $dry_run ? ' (dry run)' : ' rebuilt' );

        $why = [];

        foreach ( self::SKIPPED as $key => $text ) {

            if ( ! empty( $skipped[ $key ] ) ) {

                $why[] = sprintf( $text, $skipped[ $key ] );
            }
        }

        return $why ? $line . ' Skipped: ' . implode( ', ', $why ) . '.' : $line;
    }

    public function __construct( $params ) {

        // Rewrites a partition of a fact table, as the partition commands do.
        $this->setRequiredCapability( 'edit_modules' );

        parent::__construct( $params );
    }

    public function action() {

        $db = \OWA\Core\CoreAPI::dbSingleton();

        if ( ! $db->supportsPartitioning() ) {

            return $this->refuse(
                'This database driver does not support partitioning, and a build swaps '
              . 'a partition to publish a rebuild. Nothing to do.' );
        }

        $range = $this->resolveRange();

        if ( ! $range ) {

            return $this->usageError(
                'That range ends before it starts. With no from=, the range starts today; with no to=, it runs through today.' );
        }

        $properties = $this->resolveProperties( $range );

        if ( ! $properties ) {

            $this->write(
                'No Property has a cube or has collected anything in that range. Nothing to do.', 'info' );

            return null;
        }

        $dry_run = $this->param( 'dry-run' );
        $failed  = 0;
        $built   = 0;
        $locked  = 0;
        $skipped = self::noneSkipped();
        $stopped = [];

        /*
         * A ROUTINE RUN is one given no dates: what the scheduler runs. Only it
         * catches up; a range an operator names is built exactly as named.
         */
        $routine = $this->isRoutine();

        foreach ( $properties as $property_id ) {

            $outcome = $this->rebuildProperty( $property_id, $range, $dry_run, $routine );

            $failed += $outcome['failed'];
            $built  += $outcome['built'];
            $locked += $outcome['locked'];
            foreach ( $skipped as $key => $n ) {

                $skipped[ $key ] = $n + (int) ( $outcome[ $key ] ?? 0 );
            }

            if ( ! empty( $outcome['stopped'] ) ) {

                $stopped[] = $outcome['stopped'];
            }
        }

        /*
         * Every cube in the run locked is a refusal; one of fifty is a notice
         * and the run carries on. The difference is whether anything was
         * possible -- with one Property named, or one cube in the
         * installation, "another build is already running" IS the outcome.
         */
        if ( $locked === count( $properties ) ) {

            /*
             * A NAMED RANGE IS NOT CONVERGENT WITH THE RUN HOLDING THE LOCK.
             * That one is building its own range -- the routine one, nearly
             * always -- so a queued backfill or late-day rebuild that met it
             * was marked done with its days never built. Failed, it is
             * retried after the job's back-off.
             */
            if ( ! $routine ) {

                return $this->fail( sprintf(
                    'Another build is running for %s; %d to %d was not built and will be retried.',
                    $locked === 1 ? 'that cube' : 'every cube in this run', $range['from'], $range['to'] ) );
            }

            return $this->refuse( sprintf(
                'Another build is already running for %s. Nothing to do -- a build is '
              . 'convergent, so the run in progress produces what this one would.',
                $locked === 1 ? 'that cube' : 'every cube in this run' ) );
        }

        $cubes = count( $properties ) - $locked;

        $this->write( self::summary( $built, $cubes, (bool) $dry_run, $skipped ), 'info' );

        if ( $failed ) {

            /*
             * WHERE IT STOPPED FIRST, because the scheduler keeps this message
             * (last_message, 250 characters) and it is what the cube status
             * screen shows as the reason. The next scheduled run starts again
             * from that batch.
             */
            return $this->fail( sprintf( '%s. %d cube%s stopped; the next run resumes there.',
                implode( '; ', $stopped ), count( $stopped ), \OWA\Core\Lib::plural( count( $stopped ), '', 's' ) ) );
        }
    }

    /**
     * Whether this is the scheduled run: one given no dates.
     *
     * @return bool
     */
    protected function isRoutine() {

        return $this->param( 'from' ) === null && $this->param( 'to' ) === null
            && $this->param( 'days' ) === null;
    }

    /**
     * Whose cubes this run covers.
     *
     * EVERY EXISTING CUBE, PLUS EVERY PROPERTY WITH RAW ROWS IN THE RANGE.
     *
     * The second half: a cube is created on first data, by a build.
     * The first half is why it is a union rather than just the collecting set
     * -- a Property that has stopped collecting still has to be rebuilt, or a
     * cube keeps rows that raw no longer has. A build is convergent, so a
     * cube with nothing to say costs one empty batch.
     *
     * @param DayRange $range from resolveRange()
     * @return string[]  property ids
     */
    protected function resolveProperties( array $range ) {

        $cubes = \OWA\Module\Base\Classes\Cube\Cubes::existing();
        $only  = $this->param( 'property' );

        if ( $only !== null ) {

            /*
             * Named explicitly, so it is built whether or not it has collected
             * anything -- that is what a backfill of one Property looks like,
             * and refusing it would make the command useless for the one case
             * an operator reaches for it.
             */
            return [ (string) $only ];
        }

        /*
         * The orphan count reads every raw row in the range, so it is asked
         * for by a run given dates, not by the scheduled one.
         */
        $collecting = \OWA\Module\Base\Classes\Cube\Cubes::collecting(
            $range['from'], $range['to'], ! $this->isRoutine() );

        if ( $collecting['orphan_rows'] ) {

            /*
             * Said once, because it is a real condition with no cube to put it
             * in: either a profile was deleted while its rows remain, or a
             * beacon quoted a site id nothing issued. Neither is this
             * command's to fix, and neither should be silent.
             */
            $this->write( sprintf(
                '%s raw row%s in that range belong%s to a site id no Property claims, '
              . 'so %s in no cube.', number_format( $collecting['orphan_rows'] ),
                \OWA\Core\Lib::plural( (int) $collecting['orphan_rows'], '', 's' ), (int) $collecting['orphan_rows'] === 1 ? 's' : '',
                (int) $collecting['orphan_rows'] === 1 ? 'it is' : 'they are' ), 'info' );
        }

        /*
         * AND EVERY PROPERTY THAT HAS COLLECTED BUT HAS NO CUBE YET, whatever
         * the range. A fresh install that collected before cron was set up and
         * then went quiet has raw rows only outside this window; left to
         * collecting() it would get no cube until new traffic landed inside a
         * build's range. Its first build then reads back to its first day --
         * see buildUnderLock().
         */
        $properties = array_unique( array_merge(
            array_keys( $cubes ), $collecting['properties'],
            \OWA\Module\Base\Classes\Cube\Cubes::awaitingFirstBuild() ) );

        sort( $properties, SORT_STRING );

        return $properties;
    }

    /**
     * Build one Property's cube over the range.
     *
     * @param string   $property_id
     * @param DayRange $range
     * @param bool     $dry_run
     * @param bool     $routine  no dates were named: catch up if the cube is behind
     * @return Outcome built, failed, locked, stopped, and a count per SKIPPED reason
     */
    protected function rebuildProperty( $property_id, array $range, $dry_run, $routine = false ) {

        $none  = [ 'built' => 0, 'failed' => 0, 'locked' => 0 ];
        $db    = \OWA\Core\CoreAPI::dbSingleton();
        $table = \OWA\Module\Base\Classes\Cube\Cubes::tableFor( $property_id );

        /*
         * ONE BUILD PER CUBE AT A TIME, AND THE LOCK COMES FIRST.
         *
         * The staging and computed tables are named after the target, so two
         * builds of the same cube share them: one would drop the table the
         * other is filling. The row-count check would usually catch the result
         * and refuse the swap -- so the live table is not at risk -- but the
         * failure would read as builds mysteriously failing.
         *
         * And the two cadences this command is meant to run at OVERLAP by
         * construction: a frequent run over today and an hourly
         * one over the trailing window both cover today. The scheduler's own
         * lease is keyed on the JOB NAME, which is what lets them run
         * concurrently, so it cannot be what stops them colliding.
         *
         * Taken before the cube is created, not after, because CREATING it is
         * the one step two runs could both do -- a Property's first data is
         * exactly when two cadences are most likely to meet on it.
         *
         * Keyed on the CUBE, not the command, so it is the thing they actually
         * contend for -- which makes it per Property for free, and lets two
         * Properties build at the same time.
         */
        $lock = new \OWA\Module\Base\Classes\JobLease( 'cube-build:' . $table );

        if ( ! $lock->acquire( self::BUILD_LEASE ) ) {

            $this->write( sprintf(
                'Another build of %s is already running; skipped. A build is convergent, '
              . 'so the run in progress produces what this one would.', $table ), 'info' );

            return [ 'built' => 0, 'failed' => 0, 'locked' => 1, 'stopped' => '' ] + self::noneSkipped();
        }

        try {

            /*
             * EACH STORE THE PROPERTY IS KEPT IN, the one its reports are read
             * from first. Each is built on its own: its spans, and when each
             * was built, are its own.
             */
            $stores = \OWA\Module\Base\Classes\Cube\Cubes::writeStores( $property_id );

            if ( ! $stores ) {

                $stopped = sprintf( 'Property %s has no cube store that is active and can be reached, so nothing was built',
                    $property_id );

                \OWA\Core\CoreAPI::error( $stopped . '.' );

                return [ 'built' => 0, 'failed' => 1, 'locked' => 0, 'stopped' => $stopped ] + self::noneSkipped();
            }

            $read  = array_key_first( $stores );
            $total = null;

            foreach ( $stores as $name => $store ) {

                $outcome = $this->buildUnderLock( $property_id, $table, $range, $dry_run, $lock, $routine,
                    $store, (string) $name, $name === $read );

                $total = $total === null ? $outcome : self::addOutcomes( $total, $outcome );
            }

            return $total;

        } finally {

            $lock->release();
        }
    }

    /**
     * Two stores' outcomes as one.
     *
     * @param Outcome $a
     * @param Outcome $b
     * @return Outcome
     */
    private static function addOutcomes( array $a, array $b ): array {

        foreach ( $b as $key => $value ) {

            if ( $key === 'stopped' ) {

                $a['stopped'] = implode( '; ', array_filter( [ (string) ( $a['stopped'] ?? '' ), (string) $value ] ) );

            } else {

                $a[ $key ] = (int) ( $a[ $key ] ?? 0 ) + (int) $value;
            }
        }

        return $a;
    }

    /**
     * The build of one store, with this cube's lock already held.
     *
     * @param string   $property_id
     * @param string   $table
     * @param DayRange $range
     * @param bool     $dry_run
     * @param \OWA\Module\Base\Classes\JobLease $lock
     * @param bool     $routine  no dates were named: catch up if the cube is behind
     * @param \OWA\Module\Base\Classes\Cube\Store|null $store which store, by default the one reports are read from
     * @param string   $store_name its name in Cubes::storeTypes()
     * @param bool     $is_read    whether reports are read from it
     * @return Outcome built, failed, locked, stopped, and a count per SKIPPED reason
     */
    protected function buildUnderLock( $property_id, $table, array $range, $dry_run, $lock, $routine = false,
                                       $store = null, $store_name = '', $is_read = true ) {

        if ( ! $store instanceof \OWA\Module\Base\Classes\Cube\Store ) {

            $read       = \OWA\Module\Base\Classes\Cube\Cubes::readStore( $property_id );
            $store      = $read['store'];
            $store_name = $read['name'];
        }

        // Messages name a cube outside MySQL with its store.
        $types = \OWA\Module\Base\Classes\Cube\Cubes::storeTypes();
        $table = $store_name === '' || $store_name === \OWA\Module\Base\Classes\Cube\Cubes::MYSQL
            ? $table : sprintf( '%s in %s', $store->table(), $types[ $store_name ]['label'] ?? $store_name );

        $none    = [ 'built' => 0, 'failed' => 0, 'locked' => 0, 'stopped' => '' ] + self::noneSkipped();
        $bad     = [ 'built' => 0, 'failed' => 1, 'locked' => 0,
                          'stopped' => sprintf( '%s could not be prepared', $table ) ] + self::noneSkipped();
        $created = false;

        if ( ! $store->exists() ) {

            $earliest = \OWA\Module\Base\Classes\Cube\Cubes::earliestDay( $property_id );

            // No further back than the cube's retention window: the next rotate
            // would only drop what was built before it.
            $window = \OWA\Module\Base\Classes\Retention::cutoff(
                \OWA\Module\Base\Classes\Retention::cubeMonths( $property_id ) );

            if ( $earliest && $window && $earliest < $window ) {

                $earliest = $window;
            }

            if ( $dry_run ) {

                $this->write( sprintf(
                    '%s does not exist yet and would be created%s.', $table,
                    $earliest && $earliest < $range['from']
                        ? sprintf( ', then built from %d, its first day in raw', $earliest ) : '' ) );

                return $none;
            }

            /*
             * THE BUILD CREATES THE CUBE, not ingest and not the Property
             * form. A cube is seventy-odd partitions and about 2.7 seconds, so
             * creating one for every Property that might collect something
             * spends all of it on Properties that never will -- and putting the
             * creation on the beacon path would put that CREATE TABLE inside a
             * request, with every concurrent first event of the Property racing
             * to do it. A build already runs on a schedule and already holds
             * this cube's lock.
             */
            if ( ! \OWA\Module\Base\Classes\Cube\Cubes::tableFor( $property_id ) || ! $store->create() ) {

                \OWA\Core\CoreAPI::error( sprintf(
                    'Could not create %s. Nothing was built for Property %s.',
                    $table, $property_id ) );

                return $bad;
            }

            $this->write( sprintf(
                '%s created for Property %s.', $table, $property_id ), 'notice' );

            $created = true;

            /*
             * A NEW CUBE STARTS FROM THE PROPERTY'S FIRST DAY IN RAW, not from
             * the window a routine rebuild covers. Everything collected before
             * the cube existed -- typically before cron was installed, since
             * the scheduler is what creates cubes -- belongs in it, and nothing
             * else would ever put it there: later rebuilds cover yesterday and
             * today.
             *
             * A MySQL cube is created with its lead only, so its first
             * partition starts this month; older days need dated partitions
             * first, or nothing would hold them.
             */
            if ( $earliest && $earliest < $range['from'] ) {

                $range = $this->reachBackForFirstBuild( $store, $earliest, $range );
            }
        }

        /*
         * NAMED DATES REACH BACK TOO. A MySQL cube has dated partitions only as
         * far as something gave it them -- its lead, or a first build's
         * reach-back to the first day in raw -- and a batch no partition holds
         * cannot be published. So the store is given room back to the start of
         * what was asked for, or the first day raw holds, whichever is later;
         * nothing is added where it exists.
         */
        if ( ! $dry_run && ! $routine ) {

            $first = isset( $earliest ) ? $earliest : \OWA\Module\Base\Classes\Cube\Cubes::earliestDay( $property_id );

            if ( $first ) {

                $want   = max( (int) $range['from'], (int) $first );
                $result = $store->coverFrom( $want );

                if ( ! $result['covered'] && ! $result['added'] ) {

                    \OWA\Core\CoreAPI::error( sprintf(
                        '%s: could not add partitions back to %d, so days before its oldest partition are not built.',
                        $table, $want ) );
                }
            }
        }

        $refusal = $store->replaceRefusal();

        if ( $refusal !== '' ) {

            \OWA\Core\CoreAPI::error( $refusal );

            return $bad;
        }

        /*
         * BRING THE REGISTERED COLUMNS UP TO DATE FIRST, under the lock this
         * run already holds.
         *
         * Registering a custom dimension records a row and nothing else -- the
         * ALTER is a full table rebuild and cannot happen inside the request
         * that asked for it. Doing it here means it can never be forgotten:
         * whatever else is or is not scheduled, a cube that gets built gets its
         * columns. And it MUST be under this lock rather than beside it, since
         * an ALTER landing between the staging copy and the swap makes
         * EXCHANGE PARTITION refuse the pair.
         *
         * A dry run reports and changes nothing, so it is skipped -- which
         * means a dry run of a Property with a pending registration shows the
         * statement without that column, correctly.
         */
        if ( ! $dry_run ) {

            $this->reconcileDimensions( $property_id, $table, $store, $is_read );
        }

        $builder = new \OWA\Module\Base\Classes\Cube\Builder( $property_id, $store, $store_name );

        // Batches inside a larger MySQL partition are published together, by finish() below.
        $builder->holdUntilFinish();

        /*
         * CATCH UP AFTER A GAP. A routine run covers yesterday and today, so
         * an outage, or a run that stopped at a failure, would otherwise leave
         * the days in between built by no one. Nothing records how far a build
         * got; Builder::catchUpFrom() asks the store, a batch at a time. A cube this
         * run created has already reached back to its first day.
         */
        if ( $routine && ! $created ) {

            $catch_up = $builder->catchUpFrom( $range['from'] );

            if ( $catch_up !== null ) {

                $this->write( sprintf(
                    '%s is behind: days from %d were not settled, so this run starts there.',
                    $table, $catch_up ), 'notice' );

                $range['from'] = $catch_up;
            }
        }

        $batches = $builder->batches( $range['from'], $range['to'] );

        $this->write( sprintf( '%s: %d to %d, in %d batch%s.%s',
            $table, $range['from'], $range['to'], count( $batches ), \OWA\Core\Lib::plural( count( $batches ), '', 'es' ),
            $dry_run ? ' Dry run.' : '' ), 'info' );

        $outcome = $none;

        /*
         * OLDEST FIRST, AND STOP AT THE FIRST FAILURE. batches() returns them
         * in order; stopping keeps what a run leaves built contiguous, which is
         * what lets catchUpFrom() read the next start off the store -- a run
         * that carried on past a failure would stamp newer days settled and
         * leave the failed batch behind them for good.
         */
        $raw_from = $this->rawCoversFrom();

        foreach ( $batches as $span ) {

            /*
             * THE CUBE HOLDS DAYS RAW NO LONGER HAS: raw's partitions were
             * dropped (partition-drop only=raw) and the next rotate has not
             * yet dropped the cube's (PartitionRotateCli::cutoffFor()). A
             * rebuild replaces the batch's days with what raw has, which would
             * lose them, so the batch is left as built.
             *
             * Asked of the cube's own rows, not of partition boundaries. Raw's
             * oldest partition holds everything below it, so a table that never
             * had older partitions and one whose older partitions were dropped
             * look the same; only what the cube holds tells them apart.
             */
            if ( $raw_from && (int) $span['start'] < $raw_from
                 && $store->holdsDaysBefore( $span, $raw_from ) ) {

                $this->write( sprintf(
                    '%s %s: kept as built. It holds days before %d, which raw no longer has, so a rebuild would lose them.',
                    $table, $span['name'], $raw_from ), 'info' );

                $outcome['skipped_kept']++;

                continue;
            }

            /*
             * NOTHING TO BUILD, NOTHING TO SWAP: empty in raw for this
             * Property and empty in the cube. A dormant cube's catch-up walks
             * through dozens of these, and each would otherwise be a staging
             * table and an EXCHANGE PARTITION on a shared server.
             */
            if ( ! $dry_run && ! $builder->hasRaw( $span ) && $builder->builtAt( $span ) === null ) {

                $outcome['skipped_empty']++;

                continue;
            }

            /*
             * Today, until it is due. It changes on every run and
             * its build costs more as the day's traffic grows, so its builds
             * are spaced by what the last one took. A routine run only, like
             * the skip below.
             */
            if ( ! $dry_run && $routine && \OWA\Module\Base\Classes\Cube\Builder::holdsToday( $span ) ) {

                $due = $builder->nextBuildDue( $span );

                if ( ! \OWA\Module\Base\Classes\Cube\Builder::isDue( $due, (int) round( microtime( true ) * 1000000 ) ) ) {

                    $this->write( sprintf( '%s %s: next build due at %s.', $table, $span['name'],
                        \OWA\Module\Base\Classes\JobStatus::readable( intdiv( (int) $due, 1000000 ) ) ), 'info' );

                    $outcome['skipped_not_due']++;

                    continue;
                }
            }

            /*
             * NOTHING HAS ARRIVED SINCE IT WAS BUILT, and its sessions had all
             * closed by then (Builder::isCurrent()). What lets rebuild-cube run
             * every few minutes: a quiet Property costs one scan per batch
             * and no swap. A routine run only -- a range an operator names is
             * built as named, which is how a build is forced.
             *
             * Unless a build now would SETTLE it. A day whose last beacon came
             * in the evening is current from about then, and a run that kept
             * skipping it would never build it after midnight: it stayed
             * unsettled, catchUpFrom() walked back to it on every run, and the
             * Reporting Cubes screen showed the cube behind from that day.
             */
            if ( ! $dry_run && $routine && $builder->isCurrent( $span )
                 && ( $builder->isSettled( $span, $builder->builtAt( $span ) )
                      || ! $builder->isSettled( $span, (int) round( microtime( true ) * 1000000 ) ) ) ) {

                $outcome['skipped_unchanged']++;

                continue;
            }

            $result = $builder->rebuild( $span, $dry_run );

            if ( $dry_run ) {

                $this->write( sprintf( "%s %s:\n%s",
                    $table, $span['name'], $result['sql'] ) );

                $outcome['built']++;

                continue;
            }

            if ( ! $result['ok'] ) {

                $outcome['failed']++;
                $outcome['stopped'] = sprintf( '%s stopped at %s: %s', $table, $span['name'],
                    $result['error'] !== '' ? $result['error'] : 'see the error log' );

                \OWA\Core\CoreAPI::error( $outcome['stopped'] . '. Later batches were not built.' );

                break;
            }

            $outcome['built']++;

            $this->write( sprintf(
                '  %s rebuilt: %s rows, %d steps, %d values computed.',
                $span['name'], number_format( $result['rows'] ),
                $result['steps'], $result['computed'] ), 'info' );

            $this->reportSteps( $builder );

            /*
             * Proof of life per batch, not one lease for the whole run. A
             * backfill can legitimately run for hours -- days=365 is many
             * batches -- and sizing one lease for that would leave a crashed
             * run blocking every later build until it expired. Refreshing means
             * the lease only has to outlive ONE batch.
             */
            $lock->refresh( self::BUILD_LEASE );
            $this->heartbeat();
        }

        /*
         * WHAT THE STORE KEPT IS PUBLISHED, whether the run finished or
         * stopped: a MySQL partition holding several batches is exchanged once
         * the last of them is built, with the days no batch named as they were.
         */
        if ( ! $dry_run ) {

            $finished = $builder->finish();

            if ( $finished !== \OWA\Module\Base\Classes\Cube\Store::REPLACED ) {

                $why = sprintf( '%s: publishing what was built failed: %s', $table,
                    $finished === \OWA\Module\Base\Classes\Cube\Store::BUSY ? 'the cube was in use' : $finished );

                \OWA\Core\CoreAPI::error( $why . '.' );

                $outcome['failed']  = max( 1, (int) $outcome['failed'] );
                $outcome['stopped'] = $outcome['stopped'] !== '' ? $outcome['stopped'] . '; ' . $why : $why;
            }
        }

        return $outcome;
    }

    /**
     * The oldest day raw holds, or null when raw is not partitioned or has
     * no partitions: the start of its oldest partition, or the oldest row in it
     * when that is earlier (the oldest partition holds everything below it).
     *
     * @return int|null yyyymmdd
     */
    protected function rawCoversFrom() {

        if ( $this->raw_covers_from === false ) {

            $this->raw_covers_from = \OWA\Module\Base\Classes\Retention::rawCoversFrom();
        }

        return $this->raw_covers_from;
    }

    /** @var int|null|false rawCoversFrom(), once per run of the command; false = not read yet */
    protected $raw_covers_from = false;

    /**
     * Give a just-created cube dated partitions back to $earliest, and widen
     * the range to start there.
     *
     * If the partitions cannot be added, the range is left as it was: the
     * routine window still builds, and the error says what was not.
     *
     * @param \OWA\Module\Base\Classes\Cube\Store $store
     * @param int      $earliest yyyymmdd
     * @param DayRange $range
     * @return DayRange the range to build
     */
    protected function reachBackForFirstBuild( $store, $earliest, array $range ) {

        $table  = $store->table();
        $result = $store->coverFrom( $earliest );

        if ( ! $result['covered'] && ! $result['added'] ) {

            \OWA\Core\CoreAPI::error( sprintf(
                '%s: could not add partitions back to %d, so only %d to %d is built. '
              . 'Run cmd=cube-rebuild from=%d once the partitions exist.',
                $table, $earliest, $range['from'], $range['to'], $earliest ) );

            return $range;
        }

        $this->write( sprintf(
            '%s: first build, so it reads back to %d, the first day in raw.', $table, $earliest ), 'notice' );

        $range['from'] = (int) $earliest;

        return $range;
    }

    /**
     * Apply whatever has been registered or de-registered since the last run.
     *
     * One ALTER however much has accumulated, and a failure here does NOT stop
     * the build: a column that could not be added is a dimension that is not
     * filled yet, where refusing to build would turn one bad registration into
     * a Property with no reporting at all.
     *
     * @param string $property_id
     * @param string $table  as messages name it
     * @param \OWA\Module\Base\Classes\Cube\Store|null $store which of its stores
     * @param bool   $is_read whether reports are read from it
     * @return void
     */
    protected function reconcileDimensions( $property_id, $table, $store = null, $is_read = true ) {

        $result = \OWA\Module\Base\Classes\Cube\Dimensions::reconcile( $property_id, $store, $is_read );

        if ( $result['added'] || $result['dropped'] ) {

            $this->write( sprintf( '%s: custom dimensions applied -- %s%s%s.',
                $table,
                $result['added'] ? 'added ' . implode( ', ', $result['added'] ) : '',
                $result['added'] && $result['dropped'] ? '; ' : '',
                $result['dropped'] ? 'dropped ' . implode( ', ', $result['dropped'] ) : '' ), 'notice' );
        }

        foreach ( $result['skipped'] as $column => $why ) {

            \OWA\Core\CoreAPI::error( sprintf(
                '%s: %s could not be added, so it stays unfilled. %s', $table, $column, $why ) );
        }
    }

    /**
     * What each step did, when asked for it.
     *
     * Compute steps are the one place a build spends time outside SQL, so
     * their timings are the ones worth having -- a slow callback would
     * otherwise just look like the build getting slower.
     *
     * @param \OWA\Module\Base\Classes\Cube\Builder $builder
     * @return void
     */
    protected function reportSteps( $builder ) {

        if ( ! $this->param( 'steps' ) ) {

            return;
        }

        foreach ( $builder->accounting() as $entry ) {

            $this->write( sprintf( '  %-34s %-7s %8s %9s  %s',
                $entry['step'], $entry['kind'],
                $entry['kind'] === 'compute' ? number_format( $entry['computed'] ) : '-',
                $entry['msec'] . 'ms',
                $entry['ok'] ? 'ok' : ( 'FAILED: ' . $entry['error'] ) ) );
        }
    }

    /**
     * The dates to rebuild, from whichever parameters were given.
     *
     * `from` with no `to` runs through to today rather than covering one day,
     * which is the whole point of it: a rebuild re-applies a correction or
     * picks up late arrivals, and both reach forward from a point in the past.
     *
     * @return DayRange|null from and to as yyyymmdd; null for one that ends before it starts
     */
    protected function resolveRange() {

        $today = (int) date( 'Ymd' );

        $from = $this->param( 'from' );
        $to   = $this->param( 'to' );

        if ( $from !== null || $to !== null ) {

            $from = $from !== null ? (int) $from : $today;
            $to   = $to !== null ? (int) $to : $today;

            return $from <= $to ? self::widened( $from, $to, $today ) : null;
        }

        $days = $this->param( 'days' );

        if ( $days !== null ) {

            return self::widened( (int) date( 'Ymd', strtotime( '-' . ( $days - 1 ) . ' days' ) ), $today, $today );
        }

        /*
         * YESTERDAY AND TODAY, not today. A session whose last event is on the
         * previous day and which closed after that day's final
         * build has is_exit = 0 -- correctly, it was still open at the time --
         * and nothing would ever revisit it. Its exit page would be missing for
         * good.
         *
         * The read already looks back a day for session CONTEXT; this is the
         * other end, the terminal values settling.
         *
         * One day rather than one idle timeout because a day is the smallest
         * batch, and session_length is half an hour.
         */
        return [
            'from' => (int) date( 'Ymd', strtotime( '-1 day' ) ),
            'to'   => $today,
        ];
    }

    /**
     * A named range, a day wider on each side and no later than today.
     *
     * A build reads a day either side of its batch for the sessions that run
     * across midnight (Builder::LOOKBACK_DAYS, LOOKAHEAD_DAYS), so the days
     * next to a corrected one hold exits and session totals the correction
     * can change. Rebuilding them too costs two days.
     *
     * @param int $from  yyyymmdd
     * @param int $to    yyyymmdd, inclusive
     * @param int $today yyyymmdd
     * @return DayRange
     */
    protected static function widened( $from, $to, $today ) {

        return [
            'from' => \OWA\Module\Base\Classes\Cube\Batches::dayBefore( $from ),
            'to'   => min( \OWA\Module\Base\Classes\Cube\Batches::dayAfter( $to ), (int) $today ),
        ];
    }
}
