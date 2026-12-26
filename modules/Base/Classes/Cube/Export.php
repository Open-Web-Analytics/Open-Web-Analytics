<?php
namespace OWA\Module\Base\Classes\Cube;

/**
 * A build output's files, for the stores outside the database the build runs
 * on (Store::wantsFile()).
 *
 * One gzipped JSON-lines file per dataset: the cube's rows (cube.json.gz),
 * then each table a cube's queries read beside it (Cubes::lookupTables()),
 * for the batch's days and its lookback (lookup-<entity>.json.gz). Each line
 * is one row, every value a string and a NULL left out. datasets.json says
 * what is there.
 *
 * Written into a temporary directory and renamed, so a directory with the
 * output's key is complete. Under the data directory, owner-only: the files
 * hold every event of the batch.
 */
final class Export {

    /** The datasets file, in the output's directory. */
    const MANIFEST = 'datasets.json';

    /** The cube's rows. */
    const CUBE = 'cube.json.gz';

    /** Before a store's name: the store has loaded the output (markLoaded()). */
    const LOADED_PREFIX = 'loaded.';

    /** @var string|null A directory in place of the data directory's, for tests. Null in use. */
    public static $root = null;

    /** @return string the directory every Property's outputs are under, ending in '/' */
    public static function root() {

        return self::$root ?? \OWA\Core\Env::dataDir() . 'cube-exports/';
    }

    /**
     * Write an output's files from its table.
     *
     * @param BuildOutput $output
     * @param string      $table  the output's rows, in the database the build runs on
     * @return bool
     */
    public static function write( BuildOutput $output, $table ) {

        $final = rtrim( $output->dir(), '/' );
        $tmp   = $final . '.tmp-' . bin2hex( random_bytes( 4 ) );

        if ( ! self::makeDir( dirname( $final ) ) || ! @mkdir( $tmp, 0700 ) ) {

            \OWA\Core\CoreAPI::error( sprintf( 'Cube build: could not create %s.', $tmp ) );

            return false;
        }

        $db       = \OWA\Core\CoreAPI::dbSingleton();
        $datasets = [ 'cube' => [ 'file' => self::CUBE, 'from' => (int) $output->span['start'], 'less_than' => (int) $output->span['less_than'] ] ];
        $ok       = self::dataset( $tmp . '/' . self::CUBE, sprintf( 'SELECT * FROM %s', $table ) );

        foreach ( Cubes::lookupTables() as $lookup ) {

            if ( ! $ok ) {

                break;
            }

            $from  = (int) ( new \DateTimeImmutable( (string) $output->span['start'] ) )
                ->modify( sprintf( '-%d days', $lookup['lookback_days'] ) )->format( 'Ymd' );
            $file  = 'lookup-' . $lookup['entity'] . '.json.gz';
            $name  = \OWA\Core\CoreAPI::entityFactory( $lookup['entity'] )->getTableName();

            $datasets['lookups'][] = [ 'entity' => $lookup['entity'], 'day_column' => $lookup['day_column'],
                'file' => $file, 'from' => $from, 'less_than' => (int) $output->span['less_than'] ];

            $ok = self::dataset( $tmp . '/' . $file, sprintf( 'SELECT * FROM %s WHERE %s >= %d AND %s < %d',
                $name, $lookup['day_column'], $from, $lookup['day_column'], (int) $output->span['less_than'] ) );
        }

        $ok = $ok && file_put_contents( $tmp . '/' . self::MANIFEST, (string) json_encode( $datasets ) ) !== false
            && @rename( $tmp, $final );

        if ( ! $ok ) {

            \OWA\Core\CoreAPI::error( sprintf( 'Cube build: writing the files of %s failed (%s).', $output->table(), $db->lastQueryError() ?: $tmp ) );

            self::remove( $tmp );

            return false;
        }

        return true;
    }

    /**
     * What an output's files hold: datasets.json, read.
     *
     * @param BuildOutput $output
     * @return array{cube: array{file: string, from: int, less_than: int}, lookups?: list<array{entity: string, day_column: string, file: string, from: int, less_than: int}>}|null
     */
    public static function datasets( BuildOutput $output ) {

        $read = @file_get_contents( $output->dir() . self::MANIFEST );
        $data = is_string( $read ) ? json_decode( $read, true ) : null;

        return is_array( $data ) && isset( $data['cube']['file'] ) ? $data : null;
    }

    /**
     * Every complete output of a Property that has files, oldest build first.
     *
     * @param string $property_id
     * @return list<BuildOutput>
     */
    public static function outputs( $property_id ) {

        $out = [];

        foreach ( (array) glob( self::root() . $property_id . '/*', GLOB_ONLYDIR ) as $dir ) {

            $output = BuildOutput::fromKey( $property_id, basename( (string) $dir ) );

            if ( $output && is_file( $dir . '/' . self::MANIFEST ) ) {

                $out[] = $output;
            }
        }

        usort( $out, static fn ( $a, $b ) => $a->built_at <=> $b->built_at );

        return $out;
    }

    /**
     * Whether a store has loaded an output's files.
     *
     * @param BuildOutput $output
     * @param string      $store
     * @return bool
     */
    public static function isLoaded( BuildOutput $output, $store ) {

        return is_file( $output->dir() . self::LOADED_PREFIX . $store );
    }

    /**
     * @param BuildOutput $output
     * @param string      $store
     * @return void
     */
    public static function markLoaded( BuildOutput $output, $store ) {

        if ( is_dir( $output->dir() ) ) {

            @touch( $output->dir() . self::LOADED_PREFIX . $store );
        }
    }

    /**
     * Delete a directory this class wrote, with its files.
     *
     * @param string $dir
     * @return void
     */
    public static function remove( $dir ) {

        $dir = rtrim( (string) $dir, '/' );

        if ( $dir === '' || strpos( $dir, rtrim( self::root(), '/' ) . '/' ) !== 0 || ! is_dir( $dir ) || is_link( $dir ) ) {

            return;
        }

        foreach ( (array) scandir( $dir ) as $name ) {

            if ( $name !== '.' && $name !== '..' && is_file( $dir . '/' . $name ) ) {

                @unlink( $dir . '/' . $name );
            }
        }

        @rmdir( $dir );
    }

    /**
     * One dataset: a query's rows, one JSON object a line, gzipped.
     *
     * @param string $path
     * @param string $sql
     * @return bool
     */
    private static function dataset( $path, $sql ) {

        $db   = \OWA\Core\CoreAPI::dbSingleton();
        $file = @gzopen( $path, 'wb6' );

        if ( $file === false ) {

            return false;
        }

        try {

            if ( $db->query( $sql ) === false ) {

                return false;
            }

            foreach ( $db->get_result_iterator( '' ) as $row ) {

                if ( gzwrite( $file, self::line( (array) $row ) . "\n" ) === false ) {

                    return false;
                }
            }

            return true;

        } finally {

            gzclose( $file );
            @chmod( $path, 0600 );
        }
    }

    /**
     * A row as one JSON object: each value a string, a NULL left out.
     *
     * @param array<string, mixed> $row
     * @return string
     */
    public static function line( array $row ) {

        $object = [];

        foreach ( $row as $column => $value ) {

            if ( $value !== null ) {

                $object[ $column ] = (string) $value;
            }
        }

        return (string) json_encode( (object) $object,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE );
    }

    /**
     * Each row of a dataset's file, decoded.
     *
     * @param string $path
     * @return \Generator<int, array<string, string>>
     */
    public static function rows( $path ) {

        $file = @gzopen( $path, 'rb' );

        if ( $file === false ) {

            return;
        }

        try {

            while ( ( $line = gzgets( $file ) ) !== false ) {

                $row = json_decode( rtrim( $line, "\n" ), true );

                if ( is_array( $row ) ) {

                    yield $row;
                }
            }

        } finally {

            gzclose( $file );
        }
    }

    /**
     * @param string $dir
     * @return bool
     */
    private static function makeDir( $dir ) {

        return is_dir( $dir ) || @mkdir( $dir, 0700, true );
    }
}
