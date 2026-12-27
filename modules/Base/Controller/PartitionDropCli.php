<?php
namespace OWA\Module\Base\Controller;
/**
 * Drop the event data's partitions holding only data older than a cutoff.
 *
 * Dropping a partition is a metadata operation, so this removes old data in
 * milliseconds where a DELETE would rewrite millions of rows and return no
 * space to the tablespace.
 *
 * ONLY WHOLE PARTITIONS ARE DROPPED. A partition straddling the cutoff is kept,
 * because dropping it would remove data on or after that date -- more than was
 * asked for. Since a partition is a period rather than a day, the boundary reached
 * is therefore usually earlier than the one requested, and the command reports
 * it: the date before which data no longer exists.
 *
 *   cmd=storage-events-prune older-than=20260101    a date
 *   cmd=storage-events-prune older-than=12months    a period back from today
 *   cmd=storage-events-prune older-than=18m --dry-run
 *   cmd=storage-events-prune older-than=2years table=owa_event_raw
 *
 * THE MANUAL PRUNE, not bound by raw_retention_months (Classes\Retention),
 * which governs the scheduled storage-events-rotate. The reporting cubes are
 * pruned by cmd=storage-reporting-prune. The two tiers are independent: a cube
 * keeps months dropped from raw, and a rebuild leaves those months as built
 * rather than emptying them (CubeRebuildCli).
 */
class PartitionDropCli extends PartitionsCli {

    /** See \OWA\Core\Controller\Cli::usage(). */
    public static function usage() {

        return [
            'description' => 'Drops the event data\'s partitions holding only data older than a cutoff. A partition that straddles the cutoff is kept, and the command reports the date before which data no longer exists. Not bound by the retention settings. The reporting cubes are pruned by cmd=storage-reporting-prune.',
            'arguments'   => [
                'older-than' => [
                    'type'        => 'date',
                    'ago'         => true,
                    'required'    => true,
                    'description' => 'A date (yyyymmdd) or a period back from today, such as 12months, 18m or 2years.',
                ],
                'only' => [
                    'retired' => 'only= is gone: this command prunes the event data only. A cube is pruned with cmd=storage-reporting-prune cutoff=<date>.',
                ],
                'property' => [
                    'retired' => 'property= moved: a Property\'s cube is pruned with cmd=storage-reporting-prune property=<id> cutoff=<date>.',
                ],
                'table' => [
                    'type'        => 'string',
                    'value'       => '<name>',
                    'description' => 'Drop only from this event table.',
                ],
                '--force' => [
                    'type'        => 'flag',
                    'description' => 'Proceed when every historical partition of a table would be dropped.',
                ],
                '--dry-run' => [
                    'type'        => 'flag',
                    'description' => 'Report what would be dropped, and change nothing.',
                ],
            ],
        ];
    }

    /** See PartitionsCli::guardsAllHistory(). */
    protected function guardsAllHistory() {

        return true;
    }

    public function action() {

        if ( ! $this->assertPartitioningSupported() ) {

            return;
        }

        $db      = \OWA\Core\CoreAPI::dbSingleton();
        $dry_run = $this->param( 'dry-run' );
        $cutoff  = (string) $this->param( 'older-than' );

        $this->write( sprintf( 'Retention cutoff: %s.', $cutoff ) );

        $touched = 0;

        $tables = $this->selectTables();

        if ( $tables === false ) {

            return;
        }

        $unread = 0;

        foreach ( $tables as $table ) {

            $refused     = $db->queryErrorCount();
            $partitioned = $db->isPartitioned( $table );

            // Unread, not unpartitioned: a skip here kept data past the retention policy unsaid.
            if ( $db->queryErrorCount() !== $refused ) {

                $this->fail( sprintf( 'Could not read the partitions of %s; nothing was dropped from it.', $table ) );
                $unread++;

                continue;
            }

            if ( ! $partitioned ) {

                $this->write( sprintf( '%s is not partitioned; skipping.', $table ) );

                continue;
            }

            $touched++;

            $this->upkeep()->dropOlderThan( $table, $cutoff, $dry_run );
        }

        // Skipping everything is not success -- see storage-events-rotate.
        if ( ! $touched && ! $unread ) {

            $this->refuse( 'Nothing to drop: no fact table is partitioned.' );
        }
    }

    /**
     * The tables this prune covers: table=, or every partitioned event table.
     *
     * @return string[]|false false when the arguments were refused
     */
    protected function selectTables() {

        return $this->factTables( $this->param( 'table' ) );
    }
}
