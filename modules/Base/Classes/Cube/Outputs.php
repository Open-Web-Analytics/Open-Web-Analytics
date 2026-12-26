<?php
namespace OWA\Module\Base\Classes\Cube;

/**
 * A Property's build outputs (BuildOutput): which a store still has to load,
 * and which are no longer needed anywhere.
 *
 * Read off the outputs themselves -- the tables and directories their names
 * describe -- so nothing records them.
 */
final class Outputs {

    /** Seconds an output is kept for a store that has not loaded it. */
    const KEEP_SECONDS = 604800;

    /**
     * Every output of a Property held as a table, oldest build first.
     *
     * @param string $property_id
     * @return list<BuildOutput>
     */
    public static function tables( $property_id ) {

        $prefix = BuildOutput::TABLE_PREFIX . $property_id . '_';
        $out    = [];

        foreach ( \OWA\Core\CoreAPI::dbSingleton()->listTables( $prefix ) as $table ) {

            $output = BuildOutput::fromKey( $property_id, substr( (string) $table, strlen( $prefix ) ) );

            if ( $output ) {

                $out[] = $output;
            }
        }

        usort( $out, static fn ( $a, $b ) => $a->built_at <=> $b->built_at );

        return $out;
    }

    /**
     * What a store has still to load, oldest build first: the outputs in the
     * form it loads, less those it has, less any whose days it holds a build
     * of that is no older, and less any whose days a newer output holds --
     * which a load puts aside as loaded (forget()). An older build is never
     * loaded over a newer one.
     *
     * @param string $property_id
     * @param Store  $store
     * @param string $name   its name in Cubes::storeTypes()
     * @param bool   $forget put aside the outputs a newer one holds: a load does, a reading does not
     * @return list<BuildOutput>
     */
    public static function pendingFor( $property_id, Store $store, $name, $forget = false ) {

        $held = $store->takesTable() ? self::tables( $property_id ) : [];

        if ( $store->wantsFile() ) {

            foreach ( Export::outputs( $property_id ) as $output ) {

                if ( ! Export::isLoaded( $output, $name ) ) {

                    $held[] = $output;
                }
            }
        }

        $out = [];

        foreach ( $held as $i => $output ) {

            $has = $store->builtAt( $output->span );

            if ( $has !== null && $has >= $output->built_at ) {

                if ( $forget ) {

                    self::forget( $output, $store, $name );
                }

                continue;
            }

            foreach ( $held as $j => $other ) {

                if ( $j !== $i && $other->built_at > $output->built_at && $output->isWithin( $other ) ) {

                    if ( $forget ) {

                        self::forget( $output, $store, $name );
                    }

                    continue 2;
                }
            }

            $out[] = $output;
        }

        usort( $out, static fn ( $a, $b ) => $a->built_at <=> $b->built_at );

        return $out;
    }

    /**
     * When the newest build of a span a store has, loaded or waiting for it:
     * its own built_at for the span, or the newest output it has still to
     * load that holds all of the span, whichever is later.
     *
     * @param list<BuildOutput>                    $pending from pendingFor()
     * @param array{start: string, less_than: string} $span
     * @param int|null                             $loaded the store's builtAt()
     * @return int|null
     */
    public static function newest( array $pending, array $span, $loaded ) {

        $newest = $loaded;
        $probe  = new BuildOutput( '0', $span, 0 );

        foreach ( $pending as $output ) {

            if ( $probe->isWithin( $output ) && ( $newest === null || $output->built_at > $newest ) ) {

                $newest = $output->built_at;
            }
        }

        return $newest;
    }

    /**
     * Put an output aside for a store: its table dropped if the store takes
     * tables, its files marked loaded if it reads them.
     *
     * @param BuildOutput $output
     * @param Store       $store
     * @param string      $name
     * @return void
     */
    public static function forget( BuildOutput $output, Store $store, $name ) {

        if ( $store->takesTable() ) {

            self::dropTable( $output );
        }

        if ( $store->wantsFile() ) {

            Export::markLoaded( $output, $name );
        }
    }

    /**
     * @param BuildOutput $output
     * @return void
     */
    public static function dropTable( BuildOutput $output ) {

        \OWA\Core\CoreAPI::dbSingleton()->query( sprintf( OWA_SQL_DROP_TABLE, $output->table() ) );
    }

    /**
     * Delete what no store needs: files every store that reads them has
     * loaded, and any output older than KEEP_SECONDS -- a store that has
     * not loaded it by then catches up by a new build. Partly written
     * directories are deleted after a day.
     *
     * @param string $property_id
     * @return void
     */
    public static function collect( $property_id ) {

        $readers = [];

        foreach ( Cubes::writeStores( $property_id ) as $name => $store ) {

            if ( $store->wantsFile() ) {

                $readers[] = (string) $name;
            }
        }

        $cutoff = ( time() - self::KEEP_SECONDS ) * 1000000;

        foreach ( Export::outputs( $property_id ) as $output ) {

            $all = true;

            foreach ( $readers as $name ) {

                $all = $all && Export::isLoaded( $output, $name );
            }

            if ( $all || $output->built_at < $cutoff ) {

                Export::remove( $output->dir() );
            }
        }

        foreach ( (array) glob( Export::root() . $property_id . '/*.tmp-*', GLOB_ONLYDIR ) as $dir ) {

            if ( @filemtime( (string) $dir ) < time() - 86400 ) {

                Export::remove( (string) $dir );
            }
        }

        foreach ( self::tables( $property_id ) as $output ) {

            if ( $output->built_at < $cutoff ) {

                self::dropTable( $output );
            }
        }
    }

    /**
     * Delete every output of a Property: it is gone, or a test is done with it.
     *
     * @param string $property_id
     * @return void
     */
    public static function dropAll( $property_id ) {

        self::dropBefore( $property_id, 99991231 );
    }

    /**
     * Delete every output of a Property before $day: retention reached them.
     *
     * @param string $property_id
     * @param int    $day yyyymmdd, the first day kept
     * @return void
     */
    public static function dropBefore( $property_id, $day ) {

        foreach ( self::tables( $property_id ) as $output ) {

            if ( (int) $output->span['start'] < (int) $day ) {

                self::dropTable( $output );
            }
        }

        foreach ( Export::outputs( $property_id ) as $output ) {

            if ( (int) $output->span['start'] < (int) $day ) {

                Export::remove( $output->dir() );
            }
        }
    }
}
