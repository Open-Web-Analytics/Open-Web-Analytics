<?php
namespace OWA\Module\Base\Controller;
/**
 * Shared behaviour for the partition commands.
 *
 * The partitioned tables come from the module's entity registry rather than a
 * list here, so the set stays correct as entities are added.
 *
 * @phpstan-import-type Span from \OWA\Core\Db
 * @phpstan-type Budget array{limit: int, reason: string}
 */
abstract class PartitionsCli extends \OWA\Core\Controller\Cli {

    public function __construct( $params ) {

        $this->setRequiredCapability( 'edit_modules' );

        parent::__construct( $params );
    }

    /**
     * The partitioned tables, by name.
     *
     * Selected by whether the entity DECLARES a partition column: owa_event_raw
     * and any module's table partitioned by day.
     *
     * THE CUBES ARE NOT IN THE REGISTRY. There is one per Property, so they are
     * enumerated from the database and appended -- see Classes\Cube\Cubes.
     *
     * @param string|null $only  restrict to one table
     * @return string[]
     */
    protected function factTables( $only = null ) {

        $s      = \OWA\Core\CoreAPI::serviceSingleton();
        $tables = [];

        /*
         * EVERY ACTIVE MODULE'S partitioned entities, not only Base's: a module
         * that stores rows by day rotates and expires with everything else,
         * without Base naming it.
         */
        foreach ( $s->modules as $module ) {

            foreach ( (array) $module->getEntities() as $name ) {

                $entity = \OWA\Core\CoreAPI::entityFactory( $module->name . '.' . $name );

                if ( ! method_exists( $entity, 'getPartitionColumn' )
                     || ! $entity->getPartitionColumn() ) {

                    continue;
                }

                $table = $entity->getTableName();

                if ( $only && $table !== $only ) {

                    continue;
                }

                $tables[] = $table;
            }
        }

        /*
         * And the reporting cubes, which are not in the registry: there is one
         * per Property, so Entity\Event is a shape and the tables are named
         * after Properties. Read from the database rather than from the
         * Property list -- what these commands maintain is the tables that
         * exist, which after a Property is deleted is not the same set.
         */
        foreach ( \OWA\Module\Base\Classes\Cube\Cubes::existing() as $cube ) {

            if ( $only && $cube !== $only ) {

                continue;
            }

            $tables[] = $cube;
        }

        if ( $only && ! $tables ) {

            $this->usageError( sprintf(
                '"%s" is not a partitioned table. Partitioning applies to: %s.',
                $only, implode( ', ', $this->factTables() )
            ) );
        }

        return $tables;
    }

    /**
     * Resolve a retention cutoff.
     *
     * Accepts a date as yyyymmdd, or a period back from today -- '12months',
     * '18m', '2years', '90days'. Operators think in retention periods, and a
     * fixed date in a scheduled job silently stops pruning the moment it is
     * passed.
     *
     * @param string $value
     * @return string|null  yyyymmdd, or null if it cannot be read
     */
    public static function resolveCutoff( $value ) {

        return \OWA\Core\Validation\Date::resolve( $value, true );
    }

    /**
     * The most partitions one table may hold.
     *
     * A SANITY CEILING, not a budget. It exists to refuse a configuration that
     * is absurd on its face -- daily granularity kept for ten years is 3,650
     * partitions on one table -- and not to allocate a scarce resource between
     * tables, because there is no such resource to allocate:
     * innodb_open_files is an LRU CACHE of file descriptors, not a ceiling on
     * tablespaces. InnoDB closes the least recently used to open another, so
     * exceeding it costs close and reopen, not failure.
     *
     * What actually costs is CHURN, and churn follows the working set -- the
     * partitions queries touch -- which partition pruning keeps small by
     * design. That is what the partitioning is for.
     *
     * @param int $table_count  unused; kept so callers read unchanged
     * @return Budget limit, and how it was arrived at
     */
    protected function partitionLimit( $table_count = 0 ) {

        // Partitioning is shaped by settings, not by command arguments: how
        // much a table may hold is a property of an installation, set once with
        // a constant in owa-config.php -- see
        // owa_settings::applyConfigConstants().
        $stated = (int) \OWA\Core\CoreAPI::getSetting( 'base', 'partition_max_partitions' );

        if ( $stated > 0 ) {

            return [
                'limit'  => $stated,
                'reason' => 'set by OWA_PARTITION_MAX_PARTITIONS',
            ];
        }

        return [
            'limit'  => \OWA\Core\Db::PARTITION_COUNT_LIMIT,
            'reason' => 'the default ceiling; raise it with OWA_PARTITION_MAX_PARTITIONS',
        ];
    }

    /**
     * The ceiling every fact table is held to.
     *
     * Kept as its own name because five commands ask for it, and because it
     * once varied with how many tables a run touched -- `table=owa_event_raw`
     * would then have permitted several times what the unfiltered command did.
     * A ceiling cannot vary that way, which is one of the things that makes it
     * a better answer than a budget.
     *
     * @return Budget from partitionLimit()
     */
    protected function factTableBudget() {

        return $this->partitionLimit();
    }

    /**
     * How recent a period must be to keep its fine granularity. Older ones may be
     * merged to stay within the budget.
     *
     * @return int months
     */
    protected function detailMonths() {

        $months = (int) \OWA\Core\CoreAPI::getSetting( 'base', 'partition_detail_months' );

        return $months > 0 ? $months : \OWA\Core\Db::PARTITION_DETAIL_MONTHS;
    }

    /**
     * Refuse a plan that would leave a table with more partitions than the
     * server has the open files to carry.
     *
     * @param string $table
     * @param int    $planned
     * @param Budget $budget   from partitionLimit()
     * @return bool  true when it is safe to proceed
     */
    protected function withinPartitionBudget( $table, $planned, $budget ) {

        if ( $planned <= $budget['limit'] || $this->param( 'force' ) ) {

            return true;
        }

        $this->refuse( sprintf(
            '%s: refusing to create %d partitions (limit %d -- %s). Each partition is a file, and '
          . 'past a few thousand, MySQL closes and reopens tablespaces under load, which slows '
          . 'everything on the instance. Lower OWA_PARTITION_DETAIL_MONTHS so less history is '
          . 'kept at full granularity, choose a coarser granularity, or set '
          . 'OWA_PARTITION_MAX_PARTITIONS if you have checked innodb_open_files yourself.',
            $table, $planned, $budget['limit'], $budget['reason']
        ) );

        return false;
    }

    /**
     * Bring one table's lead up to a date, reporting what it did.
     *
     * @param string $table
     * @param string $granularity
     * @param string $through
     * @param Budget $budget  from partitionLimit()
     * @param bool   $dry_run
     * @return bool  false only where it wanted to act and could not
     */
    protected function extendTableLead( $table, $granularity, $through, $budget, $dry_run ) {

        $db = $this->db();

        $plan = $db->extendPartitions( $table, $granularity, $through, true );

        if ( $plan['covered'] ) {

            $this->write( sprintf(
                '%s: already covered through %s; nothing to add.', $table, $plan['top']
            ), 'info' );

            return true;
        }

        if ( ! $plan['planned'] ) {

            \OWA\Core\CoreAPI::warning( sprintf(
                '%s: partitioned, but its layout could not be read; skipping.', $table
            ) );

            return false;
        }

        if ( ! $this->withinPartitionBudget(
            $table, count( $db->getPartitionSpans( $table ) ) + $plan['planned'], $budget
        ) ) {

            return false;
        }

        if ( $dry_run ) {

            $this->write( sprintf(
                '%s: would add %d %s partition%s, extending %s to %s.',
                $table, $plan['planned'], $granularity, $plan['planned'] === 1 ? '' : 's', $plan['top'], $through
            ) );

            return true;
        }

        $done = $db->extendPartitions( $table, $granularity, $through );

        if ( ! $done['added'] ) {

            // fail(), not notice(): Db::query() swallows SQL errors and returns
            // falsy, so a rotate whose ALTER TABLE the server rejected would
            // otherwise be recorded as a success while the lead quietly expired.
            $this->fail( sprintf( '%s: FAILED to extend; see the database error above.', $table ) );

            return false;
        }

        $this->write( sprintf(
            '%s: added %d %s partition%s, now covered through %s.',
            $table, count( $done['added'] ), $granularity, \OWA\Core\Lib::plural( count( $done['added'] ), '', 's' ), $through
        ), 'notice' );

        return true;
    }

    /**
     * Whether dropOlderThan() refuses, without --force, a drop of every
     * historical partition. Only storage-events-prune's: storage-events-rotate drops
     * to the retention windows, which are set as settings.
     *
     * @return bool
     */
    protected function guardsAllHistory() {

        return false;
    }

    /**
     * Drop one table's partitions that hold only data older than a cutoff.
     *
     * Shared by storage-events-prune and storage-events-rotate.
     *
     * @param string $table
     * @param string $cutoff
     * @param bool   $dry_run
     * @return int  partitions dropped, or that would be
     */
    protected function dropOlderThan( $table, $cutoff, $dry_run ) {

        $db = \OWA\Core\CoreAPI::dbSingleton();

        $plan  = $db->getDroppablePartitions( $table, $cutoff );
        $spans = $db->getPartitionSpans( $table );

        if ( ! $plan['drop'] ) {

            $this->write( sprintf( '%s: nothing older than %s.', $table, $cutoff ), 'info' );

            return 0;
        }

        // A cutoff in the future is a mistyped year. It is honoured as today
        // rather than refused, which keeps the current period and discards the
        // rest -- but say so, since the date was not taken literally.
        if ( $plan['requested'] ) {

            $this->write( sprintf(
                '%s: %s is in the future; treating it as today (%s). Data being collected now '
              . 'is never dropped, so the current period is kept.',
                $table, $plan['requested'], date( 'Ymd' )
            ) );
        }

        // The historical partitions: those entirely before today, not the
        // current period, the lead or the catch-all. Where guardsAllHistory(),
        // a plan that drops all of them needs --force.
        $today      = date( 'Ymd' );
        $historical = count( array_filter( $spans, static fn ( $span ) => (string) $span['less_than'] <= $today ) );

        if ( $this->guardsAllHistory() && count( $plan['drop'] ) >= $historical && ! $this->param( 'force' ) ) {

            $this->write( sprintf(
                '%s: %s would drop all %d historical partition%s, leaving only what is being '
              . 'collected now. Everything before %s would be gone. If that is intended, '
              . 're-run with --force.',
                $table, $cutoff, count( $plan['drop'] ), \OWA\Core\Lib::plural( count( $plan['drop'] ), '', 's' ), $plan['effective']
            ) );

            return 0;
        }

        $dropped = count( $plan['drop'] );

        if ( $dry_run ) {

            $this->write( sprintf(
                '%s: would drop %d partition%s [%s]; data before %s would be gone.',
                $table, $dropped, $dropped === 1 ? '' : 's', implode( ', ', $plan['drop'] ), $plan['effective']
            ) );

        } else {

            $dropped = 0;

            foreach ( $plan['drop'] as $partition ) {

                if ( $db->dropPartition( $table, $partition ) ) {

                    $dropped++;

                } else {

                    $this->fail( sprintf( '%s: failed to drop %s.', $table, $partition ) );
                }
            }

            $this->write( sprintf(
                '%s: dropped %d partition%s. Data before %s no longer exists.',
                $table, $dropped, $dropped === 1 ? '' : 's', $plan['effective']
            ), 'notice' );
        }

        if ( $plan['straddling'] ) {

            $this->write( sprintf(
                '%s: kept %s (%s to %s) -- it also holds data on or after %s, so the boundary reached is %s.',
                $table, $plan['straddling']['name'], $plan['straddling']['start'],
                $plan['straddling']['less_than'], $cutoff, $plan['effective']
            ) );
        }

        return $dropped;
    }

    /**
     * Delete the days before a cutoff from each of a Property's cubes kept
     * outside this database (pruneStoreBefore()). Its MySQL cube is pruned the
     * same way, by pruneMysqlCube(), at its place in the table's partition
     * upkeep.
     *
     * Every store that can be reached, whether or not the Property is still
     * kept there.
     *
     * @param string $property_id
     * @param int    $cutoff yyyymmdd
     * @param bool   $dry_run
     * @return int stores pruned, or that would be
     */
    protected function pruneOtherStoresBefore( $property_id, $cutoff, $dry_run ) {

        $pruned = 0;

        foreach ( \OWA\Module\Base\Classes\Cube\Cubes::reachableStores( $property_id ) as $name => $store ) {

            if ( $name !== \OWA\Module\Base\Classes\Cube\Cubes::MYSQL && $this->pruneStoreBefore( $property_id, (string) $name, $store, $cutoff, $dry_run ) !== null ) {

                $pruned++;
            }
        }

        return $pruned;
    }

    /**
     * Delete the days before a cutoff from a Property's MySQL cube: the
     * partitions that hold only days before it (MysqlStore::pruneBefore()).
     *
     * @param string $table the cube
     * @param string $cutoff yyyymmdd
     * @param bool   $dry_run
     * @return int rows deleted, or 0
     */
    protected function pruneMysqlCube( $table, $cutoff, $dry_run ) {

        $property_id = \OWA\Module\Base\Classes\Cube\Cubes::propertyIdFor( $table );

        return (int) $this->pruneStoreBefore( $property_id, \OWA\Module\Base\Classes\Cube\Cubes::MYSQL,
            new \OWA\Module\Base\Classes\Cube\MysqlStore( $property_id ), (int) $cutoff, $dry_run );
    }

    /**
     * Delete the days before a cutoff from one store's cube
     * (Cube\Store::pruneBefore()), and the build outputs before it that it
     * has not loaded. Today is never deleted, so a cutoff in the future is
     * taken as today.
     *
     * Where guardsAllHistory(), a cutoff that would leave the cube nothing
     * from it on needs --force.
     *
     * @param string $property_id
     * @param string $name  the store's name in Cubes::storeTypes()
     * @param \OWA\Module\Base\Classes\Cube\Store $store
     * @param int    $cutoff yyyymmdd
     * @param bool   $dry_run
     * @return int|null rows deleted (0 for a dry run, or on a failure); null when the store was left alone
     */
    protected function pruneStoreBefore( $property_id, $name, $store, $cutoff, $dry_run ) {

        $types  = \OWA\Module\Base\Classes\Cube\Cubes::storeTypes();
        $today  = (int) $this->today();
        $cutoff = min( (int) $cutoff, $today );

        if ( ! $store->exists() ) {

            return null;
        }

        $label = $name === \OWA\Module\Base\Classes\Cube\Cubes::MYSQL
            ? $store->table() : sprintf( '%s in %s', $store->table(), $types[ $name ]['label'] ?? $name );

        if ( $this->guardsAllHistory() && ! $this->param( 'force' )
             && ! $store->countsByDay( $cutoff, $today )
             && $store->firstDay( \OWA\Module\Base\Classes\Cube\Cubes::siteIds( $property_id ) ) !== null ) {

            $this->write( sprintf(
                '%s: %d would delete every day it holds. If that is intended, re-run with --force.', $label, $cutoff ) );

            return null;
        }

        if ( $dry_run ) {

            $this->write( sprintf( '%s: would delete every day before %d.', $label, $cutoff ) );

            return 0;
        }

        // Batches built but not loaded yet would put the days back.
        \OWA\Module\Base\Classes\Cube\Outputs::dropBefore( (string) $property_id, $cutoff );

        $deleted = $store->pruneBefore( $cutoff );

        if ( $deleted === false ) {

            $this->fail( sprintf( '%s: deleting the days before %d failed.', $label, $cutoff ) );

            return 0;
        }

        if ( $deleted ) {

            $this->write( sprintf( '%s: deleted %d row%s before %d.', $label, $deleted,
                \OWA\Core\Lib::plural( (int) $deleted, '', 's' ), $cutoff ), 'notice' );

        } else {

            $this->write( sprintf( '%s: nothing before %d.', $label, $cutoff ), 'info' );
        }

        return (int) $deleted;
    }

    /**
     * Merge old periods so the table fits its partition budget, deleting nothing.
     *
     * This is what decouples partition count from retention. Without it the only
     * way back under an open-file budget is to drop history, which turns a
     * resource limit into a data-loss decision.
     *
     * @param string      $table
     * @param Budget      $budget  from partitionLimit()
     * @param bool        $dry_run
     * @param string|null $cutoff  yyyymmdd the table's retention keeps from: no merge crosses it
     * @return int merges performed, or that would be
     */
    protected function compactTable( $table, $budget, $dry_run, $cutoff = null ) {

        $db = \OWA\Core\CoreAPI::dbSingleton();

        $plan = $db->planPartitionCompaction( $table, $budget['limit'], $this->detailMonths(), $cutoff );

        if ( ! $plan['operations'] ) {

            // Worth saying when the table cannot fit even fully merged: the
            // remedy is a shorter detail window, and nothing else the operator
            // does to this command will help.
            if ( ! $plan['fits'] ) {

                \OWA\Core\CoreAPI::warning( sprintf(
                    '%s: %d partitions exceeds the ceiling of %d and cannot be merged below %d, '
                  . 'because everything within the last %d months is kept at full granularity. '
                  . 'Lower OWA_PARTITION_DETAIL_MONTHS to reduce it further.',
                    $table, $plan['projected'], $budget['limit'], $plan['floor'], $this->detailMonths()
                ) );
            }

            return 0;
        }

        $first = $plan['operations'][0];
        $last  = $plan['operations'][ count( $plan['operations'] ) - 1 ];

        $this->write( sprintf(
            '%s: %s %d group%s of old periods covering %s to %s into blocks of %d year%s, '
          . 'leaving %d partitions. No data is deleted.',
            $table, $dry_run ? 'would reshape' : 'reshaping', count( $plan['operations'] ),
            \OWA\Core\Lib::plural( count( $plan['operations'] ), '', 's' ), $first['start'], $last['less_than'],
            $plan['block_years'], $plan['block_years'] === 1 ? '' : 's', $plan['projected']
        ), $dry_run ? null : 'notice' );

        if ( $dry_run ) {

            return count( $plan['operations'] );
        }

        $done = 0;

        foreach ( $plan['operations'] as $op ) {

            if ( $db->reshapePartitions( $table, $op['names'], $op['ranges'] ) ) {

                $done++;

            } else {

                $this->fail( sprintf(
                    '%s: FAILED to reshape %s..%s; see the database error above.',
                    $table, $op['start'], $op['less_than']
                ) );
            }
        }

        if ( ! $plan['fits'] ) {

            \OWA\Core\CoreAPI::warning( sprintf(
                '%s: still %d partitions against a ceiling of %d. Lower OWA_PARTITION_DETAIL_MONTHS '
              . 'to reduce it further; no more can be merged while the last %d months are kept '
              . 'at full granularity.',
                $table, $plan['projected'], $budget['limit'], $this->detailMonths()
            ) );
        }

        return $done;
    }

    /**
     * Today, as yyyymmdd.
     *
     * A seam, so the carve-and-merge arithmetic can be exercised at a month
     * boundary, in a leap February, and after a run has been missed -- none of
     * which can be reached by waiting.
     *
     * @return string
     */
    protected function today() {

        return date( 'Ymd' );
    }

    /**
     * The database.
     *
     * The second seam the cube's lead maintenance needs. Its merge and carve read the live
     * partition list and then issue DDL against it, so without this a test can
     * only reach the arithmetic -- and the loop that turns a decision into an
     * ALTER goes uncovered.
     *
     * @return \OWA\Core\Db
     */
    protected function db() {

        return \OWA\Core\CoreAPI::dbSingleton();
    }

    /**
     * How much of this table's lead has to be daily, as the ENTITY declares it.
     *
     * Asked here rather than decided here. The three things that shape a
     * table's partitions -- Db::createTable(), storage-events-rotate's lead
     * maintenance, and storage-events-reorganize -- all read the same declaration,
     * so a table cannot be created in one shape and maintained in another.
     *
     * Table NAME in, because that is what the partition commands work in; the
     * entity is looked up rather than assumed.
     *
     * @param string $table
     * @return int  months, or 0 for a table of one granularity throughout
     */
    protected function dailyLeadMonths( $table ) {

        $entity = $this->entityFor( $table );

        return $entity ? (int) $entity->getDailyLeadMonths() : 0;
    }

    /**
     * The entity behind a partitioned table's name.
     *
     * Same registry walk factTables() makes, so the two cannot disagree about
     * which entity owns a name.
     *
     * @param string $table
     * @return object|null
     */
    protected function entityFor( $table ) {

        $s = \OWA\Core\CoreAPI::serviceSingleton();

        foreach ( $s->modules as $module ) {

            foreach ( (array) $module->getEntities() as $name ) {

                $entity = \OWA\Core\CoreAPI::entityFactory( $module->name . '.' . $name );

                if ( $entity->getTableName() === $table ) {

                    return $entity;
                }
            }
        }

        // A cube's name carries its Property, so this needs no query.
        $property_id = \OWA\Module\Base\Classes\Cube\Cubes::propertyIdFor( $table );

        return $property_id === ''
            ? null : \OWA\Module\Base\Classes\Cube\Cubes::entityFor( $property_id );
    }

    /**
     * How long a day stays daily before its month may merge back.
     *
     * This IS the late-arrival window: the point at which a day's partition
     * stops being cheap to rebuild is the point at which an event arriving for
     * it stops being folded in by an ordinary run. 3.1 has it open pending a
     * measurement of client-side lateness, so the default is a guess with the
     * right shape rather than a number anyone has earned.
     *
     * @return int
     */
    protected function windowDays() {

        $window = (int) \OWA\Core\CoreAPI::getSetting( 'base', 'cube_rebuild_window_days' );

        return $window > 0 ? $window : 7;
    }


    /**
     * How many of these spans are already daily.
     *
     * @param list<Span> $spans
     * @return int
     */
    protected function dailyCount( array $spans ) {

        $daily = 0;

        foreach ( $spans as $span ) {

            if ( $this->spanDays( $span ) === 1 ) {

                $daily++;
            }
        }

        return $daily;
    }

    /**
     * Merge each month's daily partitions back once the window has passed it.
     *
     * A month cannot merge the moment it ends: its last days are still inside
     * the window, and merging would make settling them cost a month. So the
     * trigger is the window no longer reaching the month's final day.
     *
     * This is the half that RELEASES partitions; carvePlan() is the half that
     * claims them, out to Db::CUBE_DAILY_MONTHS months from where the daily
     * part starts. A merge here is what stops the daily part trailing
     * backwards without limit while the carve extends it forwards.
     *
     * @param string $table
     * @param bool   $dry_run
     * @return bool whether anything was merged
     */
    protected function mergeExpiredCubeDays( $table, $dry_run ) {

        if ( ! $this->dailyLeadMonths( $table ) ) {

            return false;
        }

        $db      = $this->db();
        $spans   = $db->getPartitionSpans( $table );
        $touched = false;

        $granularity = $db->inferPartitionGranularity( $table ) ?: 'monthly';

        foreach ( $this->mergeablePeriods( $spans, $granularity ) as $month => $group ) {

            $touched = true;

            $this->write( sprintf(
                '  merge %d daily partitions from %s back into one (window passed %s).',
                count( $group['names'] ), $month, $group['period_end'] ), $dry_run ? null : 'notice' );

            if ( $dry_run ) {

                continue;
            }

            if ( ! $db->mergePartitions( $table, $group['names'], $group['start'], $group['less_than'] ) ) {

                $this->fail( sprintf( '%s: merging %s failed.', $table, $month ) );

                return $touched;
            }
        }

        return $touched;
    }

    /**
     * The periods whose daily partitions the window no longer reaches.
     *
     * A PERIOD OF THE TABLE'S OWN GRANULARITY, not a calendar month. If the
     * table's granularity is quarter-month then the cycle is quarter-monthly:
     * the window clears a quarter, that quarter merges back to one partition,
     * and the carve extends the daily part in the same run. Monthly is only the
     * default.
     *
     * The exact complement of carveCandidates(): merge once a period's last day
     * is older than the window, carve while it is not. Disjoint by
     * construction, so nothing is merged and re-carved on alternating runs --
     * which would rewrite the table forever for no change in shape.
     *
     * A period is merged only when its daily partitions tile it completely. A
     * partial period would merge into a span overlapping the days still
     * separate, which the server refuses.
     *
     * @param list<Span> $spans
     * @param string $granularity
     * @return array<string, array<string, mixed>> period start => ['names','start','less_than','period_end']
     */
    protected function mergeablePeriods( array $spans, $granularity = 'monthly' ) {

        $cutoff = date( 'Ymd', strtotime( $this->today() . ' -' . $this->windowDays() . ' days' ) );

        $mergeable = [];

        foreach ( $this->dailyByPeriod( $spans, $granularity ) as $start => $group ) {

            $period_end = date( 'Ymd', strtotime( $group['less_than'] . ' -1 day' ) );
            $whole      = $this->spanDays( $group );

            // Still reached by the window, nothing to merge, or only part of
            // the period is daily.
            if ( $period_end >= $cutoff
              || count( $group['names'] ) < 2
              || count( $group['names'] ) !== $whole ) {

                continue;
            }

            $group['period_end']  = $period_end;
            $mergeable[ $start ]  = $group;
        }

        return $mergeable;
    }

    /**
     * Extend the daily part of the lead, carving only empty partitions.
     *
     * Reorganizing a partition that holds rows rewrites all of them, which is
     * the cost this scheme exists to avoid paying repeatedly, so a candidate
     * holding rows is reported and left alone. force=1 overrides that.
     *
     * @param string $table
     * @param Budget $budget   from partitionLimit()
     * @param bool   $dry_run
     * @return bool whether anything was carved
     */
    protected function carveCubeMonths( $table, $budget, $dry_run ) {

        if ( ! $this->dailyLeadMonths( $table ) ) {

            return false;
        }

        $db      = $this->db();
        $spans   = $db->getPartitionSpans( $table );
        $touched = false;

        /*
         * Projected cumulatively: each carve adds to what the last one left, so
         * checking a single carve against the budget in isolation would wave
         * through a run that breaches it three carves later.
         */
        $projected = count( $spans );

        foreach ( $this->carvePlan( $spans ) as $span ) {

            $contents = $db->getPartitionContents( $table, $span['name'] );
            $rows     = $contents ? (int) $contents['rows'] : 0;

            /*
             * A partition holding rows is normally left alone, because
             * reorganizing it rewrites every one of them.
             *
             * THE ONE THAT IS TAKING WRITES IS THE EXCEPTION. If today falls
             * inside a monthly partition then the daily part has fallen
             * behind -- an install upgrading into it, or a run missed long
             * enough for it to run out -- and every cube
             * rebuild until that month ends rewrites a month. Carving it costs
             * that rewrite ONCE and every rebuild afterwards is a day. Leaving
             * it costs the same rewrite on every run.
             *
             * Only that one. A past month holding rows is not being written to
             * and merges shortly anyway, so rewriting it buys nothing.
             */
            $current = $span['start'] <= $this->today() && $this->today() < $span['less_than'];

            if ( $rows > 0 && ! $current && ! $this->param( 'force' ) ) {

                $this->write( sprintf(
                    '  %s holds %s rows and is not the one taking writes, so carving it would '
                  . 'rewrite them for nothing. Left alone. Use force=1 to carve it anyway.',
                    $span['name'], number_format( $rows ) ), 'info' );

                continue;
            }

            if ( $rows > 0 && $current ) {

                $this->write( sprintf(
                    '  %s is monthly and taking writes, so every rebuild is rewriting %s rows. '
                  . 'Carving it once to get the daily part of the lead back on track.',
                    $span['name'], number_format( $rows ) ), $dry_run ? null : 'notice' );
            }

            $projected = $projected - 1 + count( $span['ranges'] );

            if ( ! $this->withinPartitionBudget( $table, $projected, $budget ) ) {

                /*
                 * ONE LEAD, ONE BUDGET -- and the daily part is the half that
                 * loses. extendTableLead() runs first and fills twelve months
                 * at the coarse granularity, which is a dozen partitions and
                 * always fits; the daily part is sixty and is what the budget
                 * refuses. So the table keeps a lead, at the wrong granularity
                 * for rebuilding, and the operator has to be told which half
                 * was dropped rather than left to infer it from a partition
                 * count.
                 */
                \OWA\Core\CoreAPI::warning( sprintf(
                    '%s: the lead is in place but its front is not daily, so every cube '
                  . 'rebuild rewrites a whole %s. Raise OWA_PARTITION_MAX_PARTITIONS, or accept '
                  . 'month-sized rebuilds.',
                    $table, $this->db()->inferPartitionGranularity( $table ) ?: 'period' ) );

                return $touched;
            }

            $touched = true;

            $this->write( sprintf(
                '  carve %s (%s to %s, %s rows) into %d daily partitions%s.',
                $span['name'], $span['start'], $span['less_than'],
                number_format( $rows ), $span['days'],
                $span['days'] < $this->spanDays( $span )
                    ? sprintf( ', leaving %s to %s as one',
                        date( 'Ymd', strtotime( $span['start'] . ' +' . $span['days'] . ' days' ) ),
                        $span['less_than'] )
                    : '' ), $dry_run ? null : 'notice' );

            if ( $dry_run ) {

                continue;
            }

            if ( ! $db->reorganizePartitions( $table, [ $span['name'] ], $span['ranges'] ) ) {

                $this->fail( sprintf( '%s: carving %s failed.', $table, $span['name'] ) );

                return $touched;
            }
        }

        return $touched;
    }

    /**
     * The spans a run may carve, in time order, by shape alone.
     *
     * Shape only -- how MUCH of them to carve is carvePlan()'s decision, and
     * whether they hold rows is the caller's.
     *
     * NEVER THE LAST SPAN, which is less obvious than the rest and more
     * dangerous. Granularity is never stored: inferPartitionGranularity()
     * reads the LAST span's month and matches its day boundaries against
     * PARTITION_CUTS. The furthest-future partitions have to stay monthly lead
     * so the cube infers `monthly` and storage-events-rotate extends its lead a
     * month at a time. Let the carve reach the end of the lead and the
     * inference flips to `daily` -- at which point storage-events-rotate would
     * extend twelve months of lead AT DAILY, ~365 partitions, with no warning.
     *
     * @param list<Span> $spans
     * @return list<Span>
     */
    protected function carveCandidates( array $spans ) {

        /*
         * The window's reach is the lower bound, not the start of this month.
         *
         * A month that has ENDED can still be inside the rebuild window -- on
         * 5 December with a seven-day window, November is rebuilt until the
         * 7th -- and those rebuilds are month-sized until it is carved. Cutting
         * at the start of the current month would exclude it before anything
         * looked at what carving would actually cost, so an operator asking why
         * would be told "it is in the past" when the real answer is "it holds
         * rows, and this would rewrite them". force=1 has something to override
         * this way, and nothing the other.
         */
        $reach = date( 'Ymd', strtotime( $this->today() . ' -' . $this->windowDays() . ' days' ) );

        usort( $spans, function ( $a, $b ) { return strcmp( $a['start'], $b['start'] ); } );

        $last       = count( $spans ) - 1;
        $candidates = [];

        foreach ( $spans as $i => $span ) {

            // Already fine-grained, ended before the window reaches it, or the
            // one the granularity inference reads.
            if ( $this->spanDays( $span ) <= 1
              || $span['less_than'] <= $reach
              || $i === $last ) {

                continue;
            }

            $candidates[] = $span;
        }

        return $candidates;
    }

    /**
     * What to carve this run.
     *
     * Whole spans, and only while the daily part of the lead is shallower than
     * Db::CUBE_DAILY_MONTHS. That gate is what keeps the count flat: a month is
     * carved only once the month behind it has merged and given the partitions
     * back, so merge and carve happen in the same run and the daily part never
     * holds three months at once.
     *
     * Without it the carve runs ahead of the merge -- carving on the 1st while
     * the merge waits for the window to clear the previous month's last day,
     * about the 8th -- and it is three months wide for that week. The
     * open-file budget then has to be sized for a peak near 103 partitions to
     * hold what only ever needs about 60, and the difference is spent on empty
     * future days.
     *
     * Spans are carved WHOLE, so the daily part ends where the table's own
     * granularity begins. Nothing is part-carved and no remainder is left
     * behind for a later run to find.
     *
     * @param list<Span> $spans
     * @return list<array<string, mixed>> each span plus 'ranges' (name => less_than) and 'days'
     */
    protected function carvePlan( array $spans ) {

        $candidates = $this->carveCandidates( $spans );

        if ( ! $candidates ) {

            return [];
        }

        $coverage = $this->dailyCoverage( $spans );

        // Nothing daily yet, so it starts where the first carve will.
        if ( ! $coverage ) {

            $coverage = [ 'start' => $candidates[0]['start'], 'end' => $candidates[0]['start'] ];
        }

        $enough = date( 'Ymd', strtotime(
            $coverage['start'] . ' +' . \OWA\Core\Db::CUBE_DAILY_MONTHS . ' months' ) );

        $plan = [];

        foreach ( $candidates as $span ) {

            // yyyymmdd compares as a string in date order.
            if ( $coverage['end'] >= $enough ) {

                break;
            }

            $ranges = \OWA\Core\Db::makePartitionRangesForSpan(
                $span['start'], $span['less_than'], 'daily' );

            if ( ! $ranges ) {

                continue;
            }

            $span['ranges'] = $ranges;
            $span['days']   = count( $ranges );

            $plan[] = $span;

            $coverage['end'] = $span['less_than'];
        }

        return $plan;
    }

    /**
     * How far the daily part of the lead currently runs.
     *
     * @param list<Span> $spans
     * @return array{start: string, end: string}|null  null when nothing is daily
     */
    protected function dailyCoverage( array $spans ) {

        $start = null;
        $end   = null;

        foreach ( $spans as $span ) {

            if ( $this->spanDays( $span ) !== 1 ) {

                continue;
            }

            if ( $start === null || $span['start'] < $start ) {

                $start = $span['start'];
            }

            if ( $end === null || $span['less_than'] > $end ) {

                $end = $span['less_than'];
            }
        }

        return $start === null ? null : [ 'start' => $start, 'end' => $end ];
    }

    /**
     * The daily partitions, grouped by the calendar month they belong to.
     *
     * @param list<Span> $spans
     * @param string $granularity  the one the table is otherwise on
     * @return array<string, array<string, mixed>> period start (yyyymmdd) => ['names','start','less_than']
     */
    protected function dailyByPeriod( array $spans, $granularity = 'monthly' ) {

        $periods = [];

        foreach ( $spans as $span ) {

            if ( $this->spanDays( $span ) !== 1 ) {

                continue;
            }

            $period = $this->periodFor( $span['start'], $granularity );

            if ( ! $period ) {

                continue;
            }

            if ( ! isset( $periods[ $period['start'] ] ) ) {

                $period['names'] = [];

                $periods[ $period['start'] ] = $period;
            }

            $periods[ $period['start'] ]['names'][] = $span['name'];
        }

        ksort( $periods );

        return $periods;
    }

    /**
     * The period of a given granularity that a date falls in.
     *
     * Every granularity cuts on days of the month, so the periods of the month
     * holding the date are the candidates and the one containing it is the
     * answer. Month-aligned by construction, which is what makes a merged
     * partition tile exactly the span its daily partitions covered.
     *
     * @param string $date  yyyymmdd
     * @param string $granularity
     * @return array{start: string, less_than: string}|null  null for an unknown granularity
     */
    protected function periodFor( $date, $granularity ) {

        $month = substr( $date, 0, 6 ) . '01';

        $ranges = \OWA\Core\Db::makePartitionRangesForSpan(
            $month, date( 'Ymd', strtotime( $month . ' +1 month' ) ), $granularity );

        foreach ( $ranges as $name => $less_than ) {

            $start = substr( $name, 1 );

            if ( $date >= $start && $date < $less_than ) {

                return [ 'start' => $start, 'less_than' => $less_than ];
            }
        }

        return null;
    }

    /**
     * How many days a span covers.
     *
     * Read from the bounds rather than from the name: a monthly partition and
     * the first daily one of the same month are both called p2026MM01, so the
     * name cannot tell them apart.
     *
     * @param Span $span
     * @return int
     */
    protected function spanDays( array $span ) {

        $start = strtotime( $span['start'] );
        $end   = strtotime( $span['less_than'] );

        if ( ! $start || ! $end || $end <= $start ) {

            return 0;
        }

        return (int) round( ( $end - $start ) / 86400 );
    }

    /**
     * Is the driver able to partition at all? Report once, clearly.
     *
     * @return bool
     */
    protected function assertPartitioningSupported() {

        $db = \OWA\Core\CoreAPI::dbSingleton();

        if ( ! $db->supportsPartitioning() ) {

            $this->refuse( 'This database driver does not support partitioning; nothing to do.' );

            return false;
        }

        return true;
    }
}
