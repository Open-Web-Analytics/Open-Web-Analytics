<?php
namespace OWA\Module\Base\Classes\Cube;

/**
 * Which cube version each store of a Property is at, and the steps between it
 * and the version the code requires.
 *
 * The code's number is Base\Module::$required_cube_schema_version; the steps
 * are modules/Base/CubeUpdate/CubeUpdateNNN.php (CubeUpdate). The recorded
 * numbers are one Property-scoped setting, `base.cube_schema_versions`, store
 * name => number. A store with no number is at BASELINE, the shape every cube
 * had when versions began.
 *
 * A store whose number differs from the code's, behind or ahead, is read by
 * no report and loaded by no build until cmd=storage-reporting-update-schema
 * brings it to the code's number. The scheduler's update-cube-schema job
 * queues that for each such store (differing()).
 */
final class Schema {

    /** The Property-scoped setting holding each store's number. */
    const SETTING = 'cube_schema_versions';

    /** The number of a store that has none recorded. */
    const BASELINE = 1;

    /** The queued job's dedupe key, per Property and store. */
    const JOB_KEY = 'cube-schema:';

    /** @var int|null test seam: the code's number */
    public static $required = null;

    /** @var array<int, CubeUpdate>|null test seam: the steps, by number */
    public static $steps = null;

    /** @var array<string, true> stores whose version was logged as differing, this process */
    private static $logged = [];

    /**
     * The cube version the code requires.
     *
     * Read from the class's declaration, as cmd=version-info reads
     * required_schema_version, so nothing is constructed for it.
     *
     * @return int
     */
    public static function required() {

        if ( self::$required !== null ) {

            return (int) self::$required;
        }

        $defaults = ( new \ReflectionClass( \OWA\Module\Base\Module::class ) )->getDefaultProperties();

        return (int) ( $defaults['required_cube_schema_version'] ?? self::BASELINE );
    }

    /**
     * Each store's recorded number for a Property, by store name.
     *
     * From the settings already read for the request: a report's check costs
     * no query.
     *
     * @param int|string $property_id
     * @return array<string, int>
     */
    public static function recordedAll( $property_id ) {

        $value = \OWA\Core\CoreAPI::getSetting( 'base', self::SETTING, 'property', (string) $property_id );
        $out   = [];

        foreach ( is_array( $value ) ? $value : [] as $store => $number ) {

            if ( is_string( $store ) && is_numeric( $number ) ) {

                $out[ $store ] = (int) $number;
            }
        }

        return $out;
    }

    /**
     * @param int|string $property_id
     * @param string     $store
     * @return int
     */
    public static function recorded( $property_id, $store ) {

        return self::recordedAll( $property_id )[ (string) $store ] ?? self::BASELINE;
    }

    /**
     * Whether a store's cube is at the code's version.
     *
     * @param int|string $property_id
     * @param string     $store
     * @return bool
     */
    public static function isCurrent( $property_id, $store ) {

        return self::recorded( $property_id, $store ) === self::required();
    }

    /**
     * Whether the store a Property's reports are read from is at the code's version.
     *
     * @param int|string $property_id
     * @return bool
     */
    public static function readable( $property_id ) {

        $name = Cubes::readStore( $property_id )['name'];

        return $name === '' || self::isCurrent( $property_id, $name );
    }

    /**
     * Record a store's number.
     *
     * @param int|string $property_id
     * @param string     $store
     * @param int        $number
     * @return void
     */
    public static function record( $property_id, $store, $number ) {

        $row = \OWA\Core\CoreAPI::getScopedSettingRow( 'property', (string) $property_id, 'base', self::SETTING );
        $all = is_array( $row ) ? $row : [];
        $was = isset( $all[ (string) $store ] ) ? (int) $all[ (string) $store ] : self::BASELINE;

        // Unchanged, nothing is written: no number reads as BASELINE.
        if ( $was === (int) $number && ( isset( $all[ (string) $store ] ) || (int) $number === self::BASELINE ) ) {

            return;
        }

        $all[ (string) $store ] = (int) $number;

        \OWA\Core\CoreAPI::setScopedSetting( 'property', (string) $property_id, 'base', self::SETTING, $all );
    }

    /**
     * Every step up to the code's number, by number.
     *
     * @return array<int, CubeUpdate>
     */
    public static function steps() {

        if ( self::$steps !== null ) {

            return self::$steps;
        }

        $out   = [];
        $files = \OWA\Core\Lib::listDir( \OWA\Core\Env::moduleDir( 'Base' ) . 'CubeUpdate', false ) ?: [];

        foreach ( $files as $file ) {

            if ( ! preg_match( '/^CubeUpdate(\d+)\.php$/', (string) $file['name'], $m ) || (int) $m[1] > self::required() ) {

                continue;
            }

            $class = '\\OWA\\Module\\Base\\CubeUpdate\\CubeUpdate' . $m[1];
            $step  = new $class();

            if ( $step instanceof CubeUpdate ) {

                $step->number          = (int) $m[1];
                $out[ (int) $m[1] ] = $step;
            }
        }

        ksort( $out, SORT_NUMERIC );

        return $out;
    }

    /**
     * The steps a store at $from runs to reach the code's number, in order.
     *
     * @param int $from
     * @return array<int, CubeUpdate>
     */
    public static function pending( $from ) {

        $required = self::required();

        return array_filter( self::steps(),
            static fn ( $number ) => $number > (int) $from && $number <= $required, ARRAY_FILTER_USE_KEY );
    }

    /**
     * Every store whose number differs from the code's, for each Property
     * with a cube (Cubes::kept()) and each store it is kept in. Settings only:
     * no store is contacted.
     *
     * @return list<array{property_id: string, store: string, recorded: int}>
     */
    public static function differing() {

        $required = self::required();
        $out      = [];

        foreach ( array_keys( Cubes::kept() ) as $property_id ) {

            foreach ( Cubes::activeStores( $property_id ) as $store ) {

                $recorded = self::recorded( $property_id, $store );

                if ( $recorded !== $required ) {

                    $out[] = [ 'property_id' => (string) $property_id, 'store' => (string) $store, 'recorded' => $recorded ];
                }
            }
        }

        return $out;
    }

    /**
     * Log once per process that a store is not loaded or read for its version.
     *
     * @param string $property_id
     * @param string $store
     * @return string the message
     */
    public static function differsMessage( $property_id, $store ) {

        $recorded = self::recorded( $property_id, $store );
        $required = self::required();
        $message  = $recorded < $required
            ? sprintf( 'Property %s\'s cube in %s is at cube version %d and this release requires %d. It is not loaded or read until cmd=storage-reporting-update-schema applies the steps between.',
                $property_id, $store, $recorded, $required )
            : sprintf( 'Property %s\'s cube in %s is at cube version %d and this release expects %d. It is not loaded or read: roll it back with the newer release\'s cmd=storage-reporting-update-schema rollback=base.%d.',
                $property_id, $store, $recorded, $required, $recorded );

        if ( ! isset( self::$logged[ $property_id . ' ' . $store ] ) ) {

            self::$logged[ $property_id . ' ' . $store ] = true;

            \OWA\Core\CoreAPI::notice( $message );
        }

        return $message;
    }

    /**
     * Test seam: forget the seams and what was logged.
     *
     * @return void
     */
    public static function reset() {

        self::$required = null;
        self::$steps    = null;
        self::$logged   = [];
    }
}
