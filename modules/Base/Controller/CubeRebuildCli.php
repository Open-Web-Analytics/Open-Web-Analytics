<?php
namespace OWA\Module\Base\Controller;

/**
 * Rebuild the reporting cubes from owa_event_raw, a batch of days at a time.
 *
 *   cmd=storage-reporting-build                     yesterday and today
 *   cmd=storage-reporting-build from=20260901       that date through to today
 *   cmd=storage-reporting-build from=20260901 to=20260930
 *   cmd=storage-reporting-build days=3              the last 3 days, today included
 *   cmd=storage-reporting-build property=<id>       just that Property's cube
 *   cmd=storage-reporting-build days=3 --dry-run    print the statements, run nothing
 *   cmd=storage-reporting-build steps=1             per-step timings and counts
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
 *       'rebuild-cube-current' => array( 'command' => 'storage-reporting-build',
 *           'schedule' => '0,15,30,45 * * * *' ),
 *       'rebuild-cube-window'  => array( 'command' => 'storage-reporting-build',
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
                '--queue-loads' => [
                    'type'        => 'flag',
                    'description' => 'Queue each store\'s load (cmd=storage-reporting-load) instead of loading the stores before the command returns. The scheduled rebuild-cube job runs with it.',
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

        $cubes = \OWA\Module\Base\Classes\Cube\Cubes::kept();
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
             * EVERY STORE THE PROPERTY IS KEPT IN, the one its reports are
             * read from first. Each batch is built once, for all of them, and
             * each store then loads it in a job of its own (cmd=storage-reporting-load).
             */
            $stores = \OWA\Module\Base\Classes\Cube\Cubes::writeStores( $property_id );

            if ( ! $stores ) {

                $stopped = sprintf( 'Property %s has no cube store that is active and can be reached, so nothing was built',
                    $property_id );

                \OWA\Core\CoreAPI::error( $stopped . '.' );

                return [ 'built' => 0, 'failed' => 1, 'locked' => 0, 'stopped' => $stopped ] + self::noneSkipped();
            }

            $outcome = $this->buildUnderLock( $property_id, $table, $range, $dry_run, $lock, $routine, $stores );

        } finally {

            $lock->release();
        }

        /*
         * THEN THE LOADS, each store on its own, with the build's lock let go.
         * Queued for the scheduler's run, so that a slow store holds up
         * neither the next build nor the other stores; run here when the
         * command was run by hand, which expects its cubes loaded when it
         * returns.
         */
        if ( ! $dry_run ) {

            if ( $this->param( 'queue-loads' ) ) {

                $this->queueLoads( $property_id, $stores );

            } else {

                $outcome = $this->runLoads( $property_id, $table, $stores, $outcome );
            }
        }

        return $outcome;
    }

    /**
     * Load each store now, as cmd=storage-reporting-load would. A store already being
     * loaded is left to that load; one that fails has its load queued, to be
     * retried as a job, and stops the run's outcome.
     *
     * @param string  $property_id
     * @param string  $table
     * @param array<string, \OWA\Module\Base\Classes\Cube\Store> $stores
     * @param Outcome $outcome
     * @return Outcome
     */
    protected function runLoads( $property_id, $table, array $stores, array $outcome ) {

        foreach ( $stores as $name => $store ) {

            if ( ! \OWA\Module\Base\Classes\Cube\Outputs::pendingFor( $property_id, $store, (string) $name ) ) {

                continue;
            }

            $lock = CubeLoadCli::lockFor( $property_id, (string) $name );

            if ( ! $lock->acquire( CubeLoadCli::LOAD_LEASE ) ) {

                $this->write( sprintf( '%s is being loaded by another run, which loads these batches too.',
                    $this->label( $table, $store, (string) $name ) ), 'info' );

                continue;
            }

            try {

                $loaded = \OWA\Module\Base\Classes\Cube\Loads::run( $property_id, $store, (string) $name );

            } finally {

                $lock->release();
            }

            $this->write( sprintf( '%s: %d %s loaded.', $this->label( $table, $store, (string) $name ), $loaded['loaded'],
                \OWA\Core\Lib::plural( $loaded['loaded'], 'batch', 'batches' ) ), 'info' );

            if ( $loaded['error'] !== '' ) {

                \OWA\Core\CoreAPI::error( $loaded['error'] . '. Its load is queued to try again.' );

                $this->queueLoads( $property_id, [ $name => $store ] );

                $outcome['failed']  = (int) $outcome['failed'] + 1;
                $outcome['stopped'] = trim( $outcome['stopped'] . '; ' . $loaded['error'], '; ' );
            }
        }

        return $outcome;
    }

    /**
     * Queue a load (cmd=storage-reporting-load) for each store with an output still to
     * load, once per store: a load already queued covers what this run built.
     *
     * @param string $property_id
     * @param array<string, \OWA\Module\Base\Classes\Cube\Store> $stores
     * @return void
     */
    protected function queueLoads( $property_id, array $stores ) {

        foreach ( $stores as $name => $store ) {

            if ( ! \OWA\Module\Base\Classes\Cube\Outputs::pendingFor( $property_id, $store, (string) $name ) ) {

                continue;
            }

            if ( \OWA\Core\CoreAPI::enqueueJob( 'storage-reporting-load', [ 'property' => (string) $property_id, 'store' => (string) $name ],
                    'storage-reporting-load:' . $property_id . ':' . $name ) === false ) {

                \OWA\Core\CoreAPI::error( sprintf( 'Queuing the load of Property %s into %s failed; the next run queues it.', $property_id, $name ) );
            }
        }
    }

    /**
     * The build of a Property's cube for its stores, with this cube's lock
     * already held.
     *
     * @param string   $property_id
     * @param string   $table
     * @param DayRange $range
     * @param bool     $dry_run
     * @param \OWA\Module\Base\Classes\JobLease $lock
     * @param bool     $routine  no dates were named: catch up if the cube is behind
     * @param array<string, \OWA\Module\Base\Classes\Cube\Store>|null $stores by name, the read store first;
     *                 by default the one reports are read from
     * @return Outcome built, failed, locked, stopped, and a count per SKIPPED reason
     */
    protected function buildUnderLock( $property_id, $table, array $range, $dry_run, $lock, $routine = false, $stores = null ) {

        if ( ! $stores ) {

            $read   = \OWA\Module\Base\Classes\Cube\Cubes::readStore( $property_id );
            $stores = [ $read['name'] !== '' ? $read['name'] : \OWA\Module\Base\Classes\Cube\Cubes::MYSQL => $read['store'] ];
        }

        $none    = [ 'built' => 0, 'failed' => 0, 'locked' => 0, 'stopped' => '' ] + self::noneSkipped();
        $created = false;
        $ready   = [];
        $wanted  = $range;

        $taker = '';

        foreach ( $stores as $name => $store ) {

            /*
             * ONE STORE TAKES A BUILD'S TABLE: its EXCHANGE PARTITION consumes
             * it. A second would find it gone, so it is not built for.
             */
            if ( $store->takesTable() && $taker !== '' ) {

                \OWA\Core\CoreAPI::error( sprintf( '%s reads a build\'s table in this database, as %s does, and only one store can. Nothing is built for it.',
                    $this->label( $table, $store, (string) $name ), $taker ) );

                continue;
            }

            if ( $store->takesTable() ) {

                $taker = (string) $name;
            }

            $prepared = $this->prepareStore( $property_id, $this->label( $table, $store, (string) $name ), $store, (string) $name,
                $range, $dry_run, $routine, $name === array_key_first( $stores ) );

            if ( $prepared === null ) {

                continue;
            }

            if ( $prepared === false ) {

                return [ 'built' => 0, 'failed' => 1, 'locked' => 0,
                         'stopped' => sprintf( '%s could not be prepared', $this->label( $table, $store, (string) $name ) ) ] + self::noneSkipped();
            }

            $ready[ $name ] = $store;
            $created        = $created || $prepared['created'];
            $wanted['from'] = min( $wanted['from'], $prepared['from'] );
        }

        if ( ! $ready ) {

            return $none;
        }

        $range   = $wanted;
        $builder = \OWA\Module\Base\Classes\Cube\Builder::forStores( $property_id, $ready );

        // Each store loads in a job of its own, queued once the batches are built.
        $builder->loadLater();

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
             * dropped (storage-events-prune) and the next prune has not
             * yet dropped the cube's (PartitionRotateCli::cutoffFor()). A
             * rebuild replaces the batch's days with what raw has, which would
             * lose them, so the batch is left as built.
             *
             * Asked of the cube's own rows, not of partition boundaries. Raw's
             * oldest partition holds everything below it, so a table that never
             * had older partitions and one whose older partitions were dropped
             * look the same; only what the cube holds tells them apart.
             */
            if ( $raw_from && (int) $span['start'] < $raw_from && $this->anyHoldsDaysBefore( $ready, $span, $raw_from ) ) {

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

        return $outcome;
    }

    /**
     * A store's cube as a build needs it: created on the Property's first
     * data, with room back to the dates named, its registered columns
     * applied, and nothing about it refusing a load.
     *
     * @param string   $property_id
     * @param string   $table    as messages name it
     * @param \OWA\Module\Base\Classes\Cube\Store $store
     * @param string   $name     its name in Cubes::storeTypes()
     * @param DayRange $range
     * @param bool     $dry_run
     * @param bool     $routine
     * @param bool     $is_read  whether reports are read from it
     * @return array{created: bool, from: int}|false|null where its build has to start; false when it
     *         cannot be built; null when a dry run finds it not created yet
     */
    protected function prepareStore( $property_id, $table, $store, $name, array $range, $dry_run, $routine, $is_read ) {

        $created = false;
        $from    = (int) $range['from'];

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

                return null;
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

                return false;
            }

            // Created at this release's shape: no cube step is owed it.
            \OWA\Module\Base\Classes\Cube\Schema::record( $property_id, $name, \OWA\Module\Base\Classes\Cube\Schema::required() );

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

                $from = (int) $this->reachBackForFirstBuild( $store, $earliest, $range )['from'];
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

            return false;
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

            // Under the store's load lock too: an ALTER landing between an output's copy of the cube and its exchange makes MySQL refuse the pair.
            $load = CubeLoadCli::lockFor( $property_id, $name );

            if ( $load->acquire( CubeLoadCli::LOAD_LEASE ) ) {

                try {

                    $this->reconcileDimensions( $property_id, $table, $store, $is_read );

                } finally {

                    $load->release();
                }

            } else {

                $this->write( sprintf( '%s is being loaded, so its custom dimensions are applied by the next run.', $table ), 'info' );
            }
        }

        return [ 'created' => $created, 'from' => $from ];
    }

    /**
     * Whether any of the stores holds days of a batch before $day.
     *
     * @param array<string, \OWA\Module\Base\Classes\Cube\Store> $stores
     * @param Span $span
     * @param int  $day
     * @return bool
     */
    protected function anyHoldsDaysBefore( array $stores, array $span, $day ) {

        foreach ( $stores as $store ) {

            if ( $store->holdsDaysBefore( $span, $day ) ) {

                return true;
            }
        }

        return false;
    }

    /**
     * A cube as messages name it: a store outside MySQL with its label.
     *
     * @param string $table
     * @param \OWA\Module\Base\Classes\Cube\Store $store
     * @param string $name
     * @return string
     */
    protected function label( $table, $store, $name ) {

        if ( $name === '' || $name === \OWA\Module\Base\Classes\Cube\Cubes::MYSQL ) {

            return $table;
        }

        $types = \OWA\Module\Base\Classes\Cube\Cubes::storeTypes();

        return sprintf( '%s in %s', $store->table(), $types[ $name ]['label'] ?? $name );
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
              . 'Run cmd=storage-reporting-build from=%d once the partitions exist.',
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

            /*
             * An output waiting for this store was copied from the cube before
             * its columns changed, and EXCHANGE PARTITION refuses a table of
             * another shape. Dropped, the store is behind for those days, and
             * this run builds them again.
             */
            if ( $store && $store->takesTable() ) {

                foreach ( \OWA\Module\Base\Classes\Cube\Outputs::tables( (string) $property_id ) as $output ) {

                    \OWA\Module\Base\Classes\Cube\Outputs::dropTable( $output );
                }
            }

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
