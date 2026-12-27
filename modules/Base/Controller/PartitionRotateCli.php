<?php
namespace OWA\Module\Base\Controller;
/**
 * Keep a fixed window of data: add the periods ahead, drop the ones behind.
 *
 * This is the command to put in cron. Retention and the lead are two halves of
 * one policy -- "keep two years" only means anything if new periods keep being
 * created -- and running them separately invites the failure where the drop is
 * scheduled and the top-up is forgotten. That install keeps discarding history
 * while everything recent piles into the catch-all, which no cutoff can reach.
 * Here neither half can be scheduled without the other.
 *
 * The lead is added BEFORE anything is dropped. Extending is the safe half, so
 * a run that fails partway has still gained coverage rather than having
 * discarded history and then failed to create anywhere for new data to go.
 * Where the lead is refused for want of open files, it is retried after the
 * drop, since dropping is what frees them.
 *
 * THE EVENT DATA ONLY: raw and every other partitioned event table. The
 * reporting cubes are kept by cmd=storage-reporting-optimize and pruned by
 * cmd=storage-reporting-prune, in whichever store holds them.
 *
 * HOW MUCH IS KEPT IS A SETTING, NOT AN ARGUMENT (Classes\Retention):
 * raw_retention_months, 0 by default, which keeps everything: the lead is
 * maintained and old periods are merged, never dropped. No merge crosses the
 * cutoff (Db::planPartitionCompaction()).
 * The visitor store has its own fixed rule instead: a visitor not
 * seen for 14 months, with no event left in raw, is deleted
 * (expireVisitorStore()), so a cube rebuild never loses an acquisition.
 *
 * There is no keep=. A command-line window that differed from the settings
 * would delete what they say to keep, or name data already gone. A what-if is
 * a dry run, and a one-off prune is storage-events-prune:
 *
 *   cmd=storage-events-rotate                          apply the settings
 *   cmd=storage-events-rotate --dry-run                what the settings would do now
 *   cmd=storage-events-rotate --dry-run raw-months=12  what that window would do
 *   cmd=storage-events-rotate months-ahead=6           a shorter lead
 *
 * Scheduled daily as rotate-partitions; nothing has to be added to cron.
 *
 * storage-events-prune and storage-events-reorganize remain for the one-off jobs: a
 * single ad-hoc prune, changing granularity. Rotation is the routine.
 */
class PartitionRotateCli extends PartitionsCli {

    /** See \OWA\Core\Controller\Cli::usage(). */
    public static function usage() {

        return [
            'description' => 'Keeps the event data\'s tables: adds the partitions ahead, merges old periods, and drops what raw_retention_months says not to keep. Runs on the scheduler daily as rotate-partitions. The reporting cubes are kept by cmd=storage-reporting-optimize and cmd=storage-reporting-prune.',
            'arguments'   => [
                'months-ahead' => [
                    'type'        => 'integer',
                    'min'         => 1,
                    'default'     => \OWA\Core\Db::PARTITION_MONTHS_AHEAD,
                    'description' => 'How many months of future partitions to keep.',
                ],
                'granularity' => [
                    'type'        => 'select',
                    'options'     => [ 'monthly', 'half-month', 'quarter-month', 'daily' ],
                    'description' => 'Granularity for new lead partitions. Defaults to what each table is on.',
                ],
                'table' => [
                    'type'        => 'string',
                    'value'       => '<name>',
                    'description' => 'Rotate only this table.',
                ],
                '--force' => [
                    'type'        => 'flag',
                    'description' => 'Proceed when a table would go over the partition ceiling.',
                ],
                '--dry-run' => [
                    'type'        => 'flag',
                    'description' => 'Report what a run would do now, and change nothing.',
                ],
                'raw-months' => [
                    'type'        => 'integer',
                    'min'         => 0,
                    'description' => 'With --dry-run: what keeping n months of raw events would do. 0 keeps everything.',
                ],
                'cube-months' => [
                    'retired' => 'cube-months= moved: a cube\'s window is tried with cmd=storage-reporting-prune --dry-run cube-months=N.',
                ],
                'keep' => [
                    'retired' => 'keep= is gone: retention is the raw_retention_months setting, and '
                        . 'cube_retention_months per Property. To try a window, --dry-run raw-months=N; '
                        . 'to prune now, cmd=storage-events-prune.',
                ],
            ],
        ];
    }

    /**
     * How long this job's lock should be trusted without proof of life.
     *
     * A CRASH-RECOVERY TIMEOUT, not a runtime budget: on any normal path the
     * lock is released in a finally and this is never consulted. It decides only
     * how long after a process dies before another run may assume it is really
     * dead. Too short lets a second copy start alongside a run still working;
     * too long merely delays recovery, for which --force-release exists. Those
     * costs are asymmetric, so this errs long.
     *
     * WHAT MAKES A ROTATE SLOW IS DATA REWRITTEN, NOT PARTITIONS COUNTED.
     * Extending the lead is ONE `REORGANIZE PARTITION pmax INTO (...)` however
     * many periods it creates -- and its cost is proportional to what is sitting in the catch-all. Each
     * merge is a separate REORGANIZE over the partitions it combines. Drops are
     * not counted at all: DROP PARTITION discards a file and returns.
     *
     * Row counts come from information_schema and are estimates, which is
     * appropriate: this is an estimate, and an exact COUNT(*) over a large
     * catch-all before every rotate would cost more than it informs.
     *
     * Read-only, and taken before the lock, so two dispatchers estimating at
     * once is harmless. storage-events-rotate cannot call heartbeat() to extend as it
     * goes -- it sits inside one blocking ALTER TABLE and never returns to PHP
     * mid-statement -- so this estimate has to stand on its own.
     *
     * @return int seconds
     */
    public function getJobLease() {

        try {

            return $this->leaseForTables( $this->factTables( $this->param( 'table' ) ) );

        } catch ( \Throwable $t ) {

            // An estimate that cannot be made must not stop the job running.
            // The base default errs long by design.
            return parent::getJobLease();
        }
    }

    /**
     * The lease arithmetic, separated so it can be tested at any size.
     *
     * Two minutes per statement covers fixed overhead and lock acquisition.
     * Five minutes per million rows rewritten is around sixty times the
     * time a rewrite takes -- the margin a crash-recovery timeout should
     * carry. Scaled smoothly rather than rounded
     * up per million, so a few hundred rows do not cost the same as a million.
     * Half an hour floor, so a rotate with nothing to do still tolerates a slow
     * instance.
     *
     * @param int $statements  ALTER TABLE statements the run will issue
     * @param int $rows        rows those statements will rewrite
     * @return int seconds
     */
    public static function leaseFor( $statements, $rows ) {

        $seconds = ( (int) $statements * 120 )
                 + (int) round( max( 0, (int) $rows ) / 1000000 * 300 );

        return max( 1800, $seconds );
    }

    public function action() {

        if ( ! $this->assertPartitioningSupported() ) {

            return;
        }

        $db      = \OWA\Core\CoreAPI::dbSingleton();
        $dry_run = $this->param( 'dry-run' );
        $whatif  = $this->whatIf( $dry_run );

        if ( $whatif === false ) {

            return;
        }

        $months_ahead = (int) $this->param( 'months-ahead' );
        $granularity  = $this->param( 'granularity' );

        $tables = $this->factTables( $this->param( 'table' ) );

        if ( ! $tables ) {

            return $this->refuse( 'No fact tables found.' );
        }

        $through = \OWA\Core\Db::partitionLeadBoundary( $months_ahead );
        $budget  = $this->factTableBudget();

        $raw_months = array_key_exists( 'raw', $whatif ) ? $whatif['raw'] : \OWA\Module\Base\Classes\Retention::rawMonths();
        $raw_cutoff = \OWA\Module\Base\Classes\Retention::cutoff( $raw_months );

        $this->write( $raw_cutoff
            ? sprintf(
                'Rotating: keeping %d month%s of event data (nothing before %s)%s, '
              . 'and %d month%s of partitions ahead (through %s).',
                $raw_months, $raw_months === 1 ? '' : 's', $raw_cutoff, array_key_exists( 'raw', $whatif ) ? ' [what-if]' : '',
                $months_ahead, $months_ahead === 1 ? '' : 's', $through )
            : sprintf(
                'Rotating: RETAINING ALL EVENT DATA (raw_retention_months is not set)%s, '
              . 'and %d month%s of partitions ahead (through %s). Old periods are merged, not '
              . 'deleted, to stay within the partition ceiling.',
                array_key_exists( 'raw', $whatif ) ? ' [what-if]' : '', $months_ahead, $months_ahead === 1 ? '' : 's', $through ),
            'info'
        );

        $rotated = 0;

        foreach ( $tables as $table ) {

            // Rotation maintains a partitioned table; it does not partition one.
            if ( ! $db->isPartitioned( $table ) ) {

                $this->write( sprintf(
                    '%s is not partitioned. Skipping.', $table
                ), 'info' );

                continue;
            }

            $rotated++;

            $table_granularity = $granularity ?: ( $db->inferPartitionGranularity( $table ) ?: 'monthly' );

            // Ahead first: see the class comment.
            $extended = $this->upkeep()->extendTableLead( $table, $table_granularity, $through, $budget, $dry_run );

            $cutoff = $raw_cutoff;

            // Coarsen old periods so partition count stays under the budget
            // without deleting anything. This is what allows a table to hold
            // decades of history within a modest open-file allowance. No merge
            // crosses the cutoff, so the drop below can reach it.
            $this->upkeep()->compactTable( $table, $budget, $dry_run, $cutoff ? (string) $cutoff : null );

            $dropped = $cutoff ? $this->upkeep()->dropOlderThan( $table, (string) $cutoff, $dry_run ) : 0;

            // Dropping frees the open files the lead was refused for, so a
            // refusal is worth revisiting once the old periods have gone.
            // Otherwise this run would leave behind the very state the command
            // exists to prevent: history dropped, nothing created ahead. Not
            // skipping the drop instead, which would deadlock -- the count
            // could never come down, so the lead could never fit.
            if ( ! $extended && $dropped && ! $dry_run ) {

                \OWA\Core\CoreAPI::info( sprintf(
                    '%s: retrying the lead now that %d partition%s gone.', $table, $dropped,
                    $dropped === 1 ? ' has' : 's have'
                ) );

                $this->upkeep()->extendTableLead( $table, $table_granularity, $through, $budget, $dry_run );
            }
        }

        if ( $rotated ) {

            $this->expireVisitorStore( $tables, $dry_run );
        }

        // Skipping every table is not success. Left as 'ok', a scheduled rotate
        // over unpartitioned tables would report a clean history while doing
        // nothing. 'refused' rather than 'failed' so the occurrence is still
        // consumed and the job is not retried every minute.
        if ( ! $rotated ) {

            return $this->refuse( sprintf(
                'Nothing to rotate: %s.',
                count( $tables ) === 1
                    ? 'that table is not partitioned'
                    : 'no fact table is partitioned'
            ) );
        }
    }

    /**
     * The what-if values of a dry run, or false when the arguments were refused.
     *
     * raw-months describes a window to try, so it is accepted only with
     * --dry-run.
     *
     * @param bool $dry_run
     * @return array<string, int>|false raw => months
     */
    protected function whatIf( $dry_run ) {

        $out = [];

        foreach ( [ 'raw-months' => 'raw' ] as $param => $key ) {

            $value = $this->param( $param );

            if ( $value === null ) {

                continue;
            }

            if ( ! $dry_run ) {

                $this->usageError( sprintf(
                    '%s is a what-if and needs --dry-run. Retention is applied from the raw_retention_months setting.', $param ) );

                return false;
            }

            $out[ $key ] = (int) $value;
        }

        if ( $out ) {

            $this->write( 'What-if: nothing is changed, and the stored settings are not.' );
        }

        return $out;
    }

    /**
     * Delete the visitor-store rows raw no longer refers to.
     *
     * The store's own rule, not a retention setting: a row goes once its
     * visitor was last seen more than 14 months ago AND raw holds none of their
     * events, because a cube rebuild reads acquisition from the store for every
     * event raw still has. On every run where raw is rotated, so a store left
     * behind by an earlier run catches up; while raw keeps everything nothing
     * is eligible, and the check is one loose index scan and an empty indexed
     * read. See Classes\VisitorExpiry.
     *
     * @param string[] $tables
     * @param bool     $dry_run
     * @return void
     */
    protected function expireVisitorStore( array $tables, $dry_run ) {

        $raw = \OWA\Module\Base\Classes\VisitorExpiry::rawTable();

        if ( ! in_array( $raw, $tables, true )
          || ! \OWA\Core\CoreAPI::dbSingleton()->isPartitioned( $raw ) ) {

            return;
        }

        $month = \OWA\Module\Base\Classes\VisitorExpiry::cutoff(
            \OWA\Module\Base\Classes\VisitorExpiry::oldestRawMonth(),
            \OWA\Module\Base\Classes\VisitorExpiry::now() );

        if ( $month === null ) {

            $this->write( sprintf(
                '%s is empty, so the visitor store is left alone.', $raw ), 'info' );

            return;
        }

        $store = \OWA\Module\Base\Classes\VisitorExpiry::table();
        $since = sprintf( '%04d-%02d', intdiv( $month, 100 ), $month % 100 );
        $what  = function ( $n ) use ( $since, $raw ) {

            return sprintf( '%d visitor%s last seen before %s with no event left in %s',
                $n, \OWA\Core\Lib::plural( (int) $n, '', 's' ), $since, $raw );
        };

        if ( $dry_run ) {

            $this->write( sprintf(
                '%s: would delete %s.',
                $store, $what( \OWA\Module\Base\Classes\VisitorExpiry::countExpired( $month ) ) ) );

            return;
        }

        $deleted = \OWA\Module\Base\Classes\VisitorExpiry::deleteAll(
            $month, function () { $this->heartbeat(); } );

        if ( $deleted === false ) {

            $this->fail( sprintf(
                'Deleting from %s was refused. Its rows stay until the next run.', $store ) );

            return;
        }

        $this->write( sprintf(
            '%s: deleted %s.', $store, $what( $deleted ) ), $deleted ? 'notice' : 'info' );
    }
}
