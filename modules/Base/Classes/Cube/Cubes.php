<?php
namespace OWA\Module\Base\Classes\Cube;

/**
 * The cubes: one reporting table per Property, and the map between them.
 *
 * There is no owa_event. A Property's cube is owa_event_<property id>, and
 * everything that needs to go from one to the other -- a name to a Property, a
 * Property to the site ids whose rows belong in it, a Property to a cube that
 * may not exist yet -- comes through here so the answer is the same everywhere.
 *
 * WHY PER PROPERTY. The cube is what reports read and what a registered custom
 * dimension adds a column to, and both of those are the Property's business.
 * Sharing
 * one cube would force one namespace on every Property in the installation --
 * cv3 meaning a different thing per site, which is the v1 failure custom
 * dimensions exist to end -- and would share InnoDB's row budget out between
 * them, so one Property could exhaust the rest. Split, each has its own.
 *
 * RAW IS NOT SPLIT. owa_event_raw is written by ingest on the hot path and read
 * by nothing but a build, so splitting it would multiply the write path's table
 * count for no reader. Nor is owa_visitor_acquisition: a visitor is shared
 * across Properties by one cookie, and splitting it would give one person a
 * first touch per Property, which is a different claim from the one it makes.
 *
 * A CUBE IS CREATED ON FIRST DATA, BY THE BUILD. Not when the Property is
 * created: a cube is seventy-odd partitions and about 2.7 seconds, and this
 * installation has 217 Properties of which one has ever collected anything.
 * The build is where the creation belongs -- it runs on a schedule, it holds a
 * per-cube lock, and it is already asking which partitions hold rows -- and
 * keeping it out of ingest is the point: "create it on the first event" puts a
 * 2.7-second CREATE TABLE inside a beacon request, with every concurrent first
 * event of that Property racing to do it.
 */
class Cubes {

    /**
     * What a cube's name is made of.
     *
     * owa_event_raw is not a cube and cannot be mistaken for one: the suffix
     * has to be digits.
     */
    const PREFIX = 'event_';

    /** @var array<string,string> site id => Property id, for this request */
    private static $property_of_site = [];

    /**
     * The cube table for a Property.
     *
     * @param int|string $property_id
     * @return string  table name, or '' if that is not a Property id
     */
    public static function tableFor( $property_id ) {

        if ( ! ctype_digit( (string) $property_id ) || (string) $property_id === '0' ) {

            return '';
        }

        return \OWA\Core\Entity::TABLE_PREFIX . self::PREFIX . $property_id;
    }

    /**
     * The Property a cube table belongs to.
     *
     * @param string $table
     * @return string  the id as written, or '' if that is not a cube
     */
    public static function propertyIdFor( $table ) {

        $prefix = \OWA\Core\Entity::TABLE_PREFIX . self::PREFIX;

        if ( strpos( (string) $table, $prefix ) !== 0 ) {

            return '';
        }

        $id = substr( (string) $table, strlen( $prefix ) );

        return ctype_digit( $id ) ? $id : '';
    }

    /**
     * The entity for a Property's cube: the shape, bound to that table.
     *
     * @param int|string $property_id
     * @return \OWA\Module\Base\Entity\Event|null
     */
    public static function entityFor( $property_id ) {

        if ( ! self::tableFor( $property_id ) ) {

            return null;
        }

        $entity = \OWA\Core\CoreAPI::entityFactory( 'base.event' );

        $entity->bindToProperty( $property_id );

        return $entity;
    }

    /**
     * Every cube that exists in MySQL, oldest Property id first.
     *
     * Read from the server rather than from the Property list, because what
     * the partition commands and the build have to act on is the tables that
     * are there -- including one whose Property has since been deleted, which
     * nothing else would name.
     *
     * MySQL's cubes only. What acts on a Property's cube wherever it is kept
     * walks kept().
     *
     * @return array<int|string, string>  property id => table name; a numeric id is an int key
     */
    public static function existing() {

        $db     = \OWA\Core\CoreAPI::dbSingleton();
        $prefix = \OWA\Core\Entity::TABLE_PREFIX . self::PREFIX;
        $cubes  = [];

        // Escaped, not bound: a server-side prepared SHOW TABLES takes no placeholder.
        foreach ( (array) $db->get_results( sprintf(
                OWA_SQL_SHOW_TABLE, $db->prepare( $prefix ) . '%' ) ) as $row ) {

            $table = reset( $row );
            $id    = self::propertyIdFor( $table );

            if ( $id !== '' ) {

                $cubes[ $id ] = $table;
            }
        }

        ksort( $cubes, SORT_STRING );

        return $cubes;
    }

    /**
     * Every Property with a cube in MySQL or kept in another store, oldest
     * Property id first.
     *
     * MySQL's are its tables (existing()). Another store's are the Properties
     * its settings keep there, read from the settings rather than from the
     * store: no store is contacted, so an unreachable one costs nothing and
     * hides nothing. Such a Property may have no cube there yet; what walks
     * this list asks the store, as it asks MySQL.
     *
     * @return array<int|string, string>  property id => cube table name; a numeric id is an int key
     */
    public static function kept() {

        $cubes = self::existing();
        $types = self::storeTypes();

        unset( $types[ self::MYSQL ] );

        if ( ! $types ) {

            return $cubes;
        }

        foreach ( self::propertyIds() as $id ) {

            if ( isset( $cubes[ $id ] ) ) {

                continue;
            }

            foreach ( $types as $type ) {

                if ( call_user_func( $type['active'], $id ) ) {

                    $cubes[ $id ] = self::tableFor( $id );

                    break;
                }
            }
        }

        ksort( $cubes, SORT_STRING );

        return $cubes;
    }

    /**
     * The name the one installation-wide cube had, before the split.
     *
     * owa_event existed between schema 35 and 41. Nothing creates it now, and
     * Update041 drops it -- but the updates that gave it its columns still have
     * to be able to name it, because a fresh installation replays all of them
     * in order before reaching the one that removes it.
     */
    const PRE_SPLIT = 'event';

    /** @return string  the pre-split cube's table name */
    public static function preSplitTable() {

        return \OWA\Core\Entity::TABLE_PREFIX . self::PRE_SPLIT;
    }

    /** @return \OWA\Module\Base\Entity\Event  the shape bound to it */
    public static function preSplitEntity() {

        $entity = \OWA\Core\CoreAPI::entityFactory( 'base.event' );

        $entity->bindToTable( self::PRE_SPLIT );

        return $entity;
    }

    /**
     * EVERY table of the cube shape that exists, per Property or not.
     *
     * What a schema update has to act on: adding a column to "the cube" means
     * adding it to all of them, and during the upgrade that introduces the
     * split it means the pre-split one too. The partition commands use
     * existing() instead -- owa_event is on its way out and there is no point
     * maintaining a lead on it.
     *
     * @return string[]
     */
    public static function allTables() {

        $tables = array_values( self::existing() );
        $legacy = self::preSplitTable();

        if ( \OWA\Core\CoreAPI::dbSingleton()->tableExists( $legacy ) ) {

            $tables[] = $legacy;
        }

        return $tables;
    }

    /**
     * The site ids whose raw rows belong in a Property's cube.
     *
     * Read at build time rather than stamped on the raw row, so a profile moved
     * between Properties moves its history with it on the next rebuild instead
     * of leaving it in a cube nobody looks at. A build is convergent, so that
     * costs one rebuild rather than a migration.
     *
     * @param int|string $property_id
     * @return string[]
     */
    public static function siteIds( $property_id ) {

        if ( ! ctype_digit( (string) $property_id ) ) {

            return [];
        }

        $db   = \OWA\Core\CoreAPI::dbSingleton();
        $site = \OWA\Core\CoreAPI::entityFactory( 'base.site' )->getTableName();
        $ids  = [];

        foreach ( (array) $db->get_results( sprintf(
                'SELECT site_id FROM %s WHERE property_id = %s',
                $site, (string) (int) $property_id ) ) as $row ) {

            $ids[] = $row['site_id'];
        }

        return $ids;
    }

    /**
     * The Property a Profile reports into, or '' when it has none.
     *
     * The reverse of siteIds(), and the direction reporting needs: a query
     * names a site, and the cube it must read belongs to that site's Property.
     * Memoised for the request because every metric and dimension of one report
     * asks the same question, and the answer cannot change under a request.
     *
     * A Profile with no Property has no cube to read, and says so with '' --
     * the caller then leaves the entity unbound, and getTableName() throws
     * rather than inventing a table.
     *
     * @param string $site_id
     * @return string the Property id, or ''
     */
    public static function propertyIdForSite( $site_id ) {

        $site_id = (string) $site_id;

        if ( $site_id === '' ) {

            return '';
        }

        if ( isset( self::$property_of_site[ $site_id ] ) ) {

            return self::$property_of_site[ $site_id ];
        }

        $db   = \OWA\Core\CoreAPI::dbSingleton();
        $site = \OWA\Core\CoreAPI::entityFactory( 'base.site' )->getTableName();

        $row = $db->get_row( sprintf( 'SELECT property_id FROM %s WHERE site_id = ?', $site ),
            [ (string) $site_id ] );

        return self::$property_of_site[ $site_id ] =
            ( $row && ! empty( $row['property_id'] ) ) ? (string) $row['property_id'] : '';
    }

    /**
     * The Properties with raw rows in a date range.
     *
     * The range is bounded so the scan is partition-pruned: asking which
     * Properties have EVER collected would read the whole of raw, and what a
     * build needs is which of them have collected in the window it is about to
     * rebuild.
     *
     * A site id present in raw but not in owa_site belongs to no Property and
     * so to no cube. Counted rather than dropped silently -- it is either a
     * deleted profile or a beacon quoting an id nothing issued, and both are
     * worth saying out loud once.
     *
     * Counting them reads every raw row in the range. Without $count_orphans
     * nothing is counted, and each Profile is asked instead whether it has
     * any row in the range: one probe of site_date per Profile per partition,
     * which is what the scheduled run, every five minutes, asks.
     *
     * @param int  $from yyyymmdd
     * @param int  $to   yyyymmdd, inclusive
     * @param bool $count_orphans
     * @return array{properties: list<string>, orphan_rows: int} orphan_rows 0 without $count_orphans
     */
    public static function collecting( $from, $to, $count_orphans = true ) {

        $db   = \OWA\Core\CoreAPI::dbSingleton();
        $raw  = \OWA\Core\CoreAPI::entityFactory( 'base.event_raw' )->getTableName();
        $site = \OWA\Core\CoreAPI::entityFactory( 'base.site' )->getTableName();

        if ( ! $count_orphans ) {

            $properties = [];

            foreach ( (array) $db->get_results( sprintf(
                    "SELECT DISTINCT s.property_id AS property_id FROM %s s "
                  . "WHERE s.property_id IS NOT NULL AND s.property_id <> '' AND s.property_id <> '0' "
                  . 'AND EXISTS ( SELECT 1 FROM %s e WHERE e.site_id = s.site_id AND e.yyyymmdd >= %d AND e.yyyymmdd <= %d )',
                    $site, $raw, (int) $from, (int) $to ) ) as $row ) {

                $properties[] = (string) $row['property_id'];
            }

            sort( $properties, SORT_STRING );

            return [ 'properties' => $properties, 'orphan_rows' => 0 ];
        }

        $rows = (array) $db->get_results( sprintf(
            'SELECT s.property_id AS property_id, COUNT(*) AS n FROM %s e '
          . '%s %s s ON s.site_id = e.site_id '
          . 'WHERE e.yyyymmdd >= %d AND e.yyyymmdd <= %d GROUP BY s.property_id',
            $raw, OWA_SQL_JOIN_LEFT_OUTER, $site, (int) $from, (int) $to ) );

        $properties = [];
        $orphans    = 0;

        foreach ( $rows as $row ) {

            $id = (string) $row['property_id'];

            if ( $id === '' || $id === '0' ) {

                $orphans += (int) $row['n'];

                continue;
            }

            $properties[] = $id;
        }

        sort( $properties, SORT_STRING );

        return [ 'properties' => $properties, 'orphan_rows' => $orphans ];
    }

    /** @var array<int|string, bool> property id => bool, for this request; a numeric id is an int key */
    protected static $exists = [];

    /**
     * Whether a Property's cube exists, asked once per request.
     *
     * NOTHING QUERIES A CUBE THAT DOES NOT EXIST. The report controllers ask
     * this before rendering, the REST route before answering, and
     * ResultSetManager before querying, so a Property with no cube yet gets
     * "reporting is not ready" rather than a failed statement per widget. Held
     * for the request because all three ask about the same Property, and a
     * cube created mid-request is picked up by the next one.
     *
     * @param int|string $property_id
     * @return bool
     */
    public static function exists( $property_id ) {

        $id = (string) $property_id;

        if ( ! array_key_exists( $id, self::$exists ) ) {

            $table = self::tableFor( $id );

            self::$exists[ $id ] = $table !== '' && self::store( $id )->exists();
        }

        return self::$exists[ $id ];
    }

    /**
     * Test seam: forget what exists() and propertyIdForSite() have answered.
     *
     * @return void
     */
    public static function forgetExistence() {

        self::$exists           = [];
        self::$property_of_site = [];
    }

    /**
     * The Properties with raw rows on ANY day and no cube yet: none in MySQL,
     * and kept in no other store (kept()).
     *
     * collecting() answers for the window a build is about to rebuild, which is
     * what an existing cube needs. It misses a Property whose only rows are
     * older than that window -- a fresh install that collected before cron was
     * set up, then went quiet -- and such a Property would never get a cube
     * until new traffic happened to land inside a build's range.
     *
     * NOT A SCAN OF RAW. It asks only about Properties without a cube, and for
     * each of their Profiles whether any row exists, which the site_date index
     * answers with one probe per partition.
     *
     * @return string[] property ids
     */
    public static function awaitingFirstBuild() {

        $db   = \OWA\Core\CoreAPI::dbSingleton();
        $raw  = \OWA\Core\CoreAPI::entityFactory( 'base.event_raw' )->getTableName();
        $site = \OWA\Core\CoreAPI::entityFactory( 'base.site' )->getTableName();

        $cubes = self::kept();
        $out   = [];

        foreach ( (array) $db->get_results( sprintf(
                "SELECT DISTINCT s.property_id AS property_id FROM %s s "
              . "WHERE s.property_id IS NOT NULL AND s.property_id <> '' AND s.property_id <> '0' "
              . 'AND EXISTS ( SELECT 1 FROM %s e WHERE e.site_id = s.site_id )',
                $site, $raw ) ) as $row ) {

            $id = (string) $row['property_id'];

            if ( ! isset( $cubes[ $id ] ) ) {

                $out[] = $id;
            }
        }

        sort( $out, SORT_STRING );

        return $out;
    }

    /**
     * Every Property's id, in order.
     *
     * @return string[]
     */
    public static function propertyIds() {

        $out = [];

        $rows = \OWA\Core\CoreAPI::dbSingleton()->get_results( sprintf( 'SELECT id FROM %s ORDER BY id',
            \OWA\Core\CoreAPI::entityFactory( 'base.property' )->getTableName() ) );

        foreach ( is_array( $rows ) ? $rows : [] as $row ) {

            $out[] = (string) $row['id'];
        }

        return $out;
    }

    /**
     * The oldest day raw holds for any of a Property's Profiles, or null.
     *
     * What a build creating a Property's cube reads from: everything collected
     * before the cube existed belongs in it, not only the window a routine
     * rebuild covers.
     *
     * @param int|string $property_id
     * @return int|null yyyymmdd
     */
    public static function earliestDay( $property_id ) {

        $sites = self::siteIds( $property_id );

        if ( ! $sites ) {

            return null;
        }

        $db    = \OWA\Core\CoreAPI::dbSingleton();
        $raw   = \OWA\Core\CoreAPI::entityFactory( 'base.event_raw' )->getTableName();
        $sites = array_map( 'strval', array_values( $sites ) );

        $row = $db->get_row( sprintf( 'SELECT MIN(yyyymmdd) AS day FROM %s WHERE site_id IN (%s)',
            $raw, \OWA\Core\Db::placeholders( count( $sites ) ) ), $sites );

        $day = is_array( $row ) ? (int) ( $row['day'] ?? 0 ) : 0;

        return $day > 0 ? $day : null;
    }

    /**
     * Create a Property's cube, in its store.
     *
     * @param int|string $property_id
     * @return bool
     */
    public static function create( $property_id ) {

        if ( ! self::tableFor( $property_id ) ) {

            return false;
        }

        $read = self::readStore( $property_id );

        if ( $read['name'] === '' || ! $read['store']->create() ) {

            return false;
        }

        // Created at this release's shape: no cube step is owed it.
        Schema::record( $property_id, $read['name'], Schema::required() );

        return true;
    }

    /** The store every installation has: a cube table beside raw (MysqlStore). */
    const MYSQL = 'mysql';

    /** @var array<string, true> "property id store" pairs a refused or unready store has been logged for, this process */
    protected static $refused_store = [];

    /**
     * The reporting stores a Property can have, by name, MySQL first.
     *
     * Base gives MySQL. A module adds its own through the `cube_stores`
     * filter, which is given this list and returns it with its entry added:
     *
     *   label   what screens call it
     *   active  callable( string $property_id ): bool, whether the Property
     *           has this reporting store
     *   store   callable( string $property_id ): ?Store, the store, or null
     *           while it cannot be reached (its settings are incomplete)
     *   page    the action of the screen where a Property is given this
     *           store, or '' for MySQL
     *   setting "module.key" of the boolean, scoped install and property, that
     *           is its switch, which the Property's Reporting Storage screen
     *           shows; '' for none, and the screen shows On instead
     *
     * @return array<string, array{label: string, active: callable, store: callable, page: string, setting: string}>
     */
    public static function storeTypes() {

        $types = [
            self::MYSQL => [
                'label'   => \OWA\Core\CoreAPI::t( 'MySQL' ),
                'active'  => [ self::class, 'mysqlActive' ],
                'store'   => function ( $property_id ) {
                    return new MysqlStore( $property_id );
                },
                'page'    => '',
                'setting' => 'base.cube_mysql_active',
            ],
        ];

        $filtered = \OWA\Core\CoreAPI::filter( 'cube_stores', $types );

        foreach ( is_array( $filtered ) ? $filtered : [] as $name => $type ) {

            if ( $name === self::MYSQL || ! is_string( $name ) || ! preg_match( '/^[a-z][a-z0-9_]*$/', $name )
                 || ! is_array( $type ) || ! isset( $type['active'], $type['store'] )
                 || ! is_callable( $type['active'] ) || ! is_callable( $type['store'] ) ) {

                continue;
            }

            $types[ $name ] = [
                'label'   => (string) ( $type['label'] ?? $name ),
                'active'  => $type['active'],
                'store'   => $type['store'],
                'page'    => (string) ( $type['page'] ?? '' ),
                'setting' => (string) ( $type['setting'] ?? '' ),
            ];
        }

        return $types;
    }

    /**
     * The tables a cube's queries read besides the cube, which a store
     * outside this database needs a copy of: a module adds each through the
     * `cube_lookup_tables` filter, which is given this list and returns it
     * with its own added:
     *
     *   entity         the entity, as entityFactory() takes it
     *   day_column     its yyyymmdd column: a store copies the rows of the
     *                  days it loads
     *   lookback_days  how many days before a loaded day a query may read
     *
     * @return list<array{entity: string, day_column: string, lookback_days: int}>
     */
    public static function lookupTables() {

        $out = [];

        foreach ( (array) \OWA\Core\CoreAPI::filter( 'cube_lookup_tables', [] ) as $lookup ) {

            if ( is_array( $lookup ) && isset( $lookup['entity'], $lookup['day_column'] )
                 && preg_match( '/^[a-z_]+\.[a-z_]+$/', (string) $lookup['entity'] )
                 && preg_match( '/^[a-z_][a-z0-9_]*$/', (string) $lookup['day_column'] ) ) {

                $out[] = [
                    'entity'        => (string) $lookup['entity'],
                    'day_column'    => (string) $lookup['day_column'],
                    'lookback_days' => max( 0, (int) ( $lookup['lookback_days'] ?? 0 ) ),
                ];
            }
        }

        return $out;
    }

    /**
     * Whether a Property's cube is kept in MySQL: its own choice, else the install's.
     *
     * @param int|string $property_id
     * @return bool
     */
    public static function mysqlActive( $property_id ) {

        return (bool) \OWA\Core\CoreAPI::getSetting( 'base', 'cube_mysql_active', 'property', (string) $property_id );
    }

    /**
     * The stores a Property's cube is kept in, by name, in storeTypes() order.
     *
     * @param int|string $property_id
     * @return list<string>
     */
    public static function activeStores( $property_id ) {

        $id  = (string) $property_id;
        $out = [];

        if ( ! self::isPropertyId( $id ) ) {

            return [ self::MYSQL ];
        }

        foreach ( self::storeTypes() as $name => $type ) {

            if ( call_user_func( $type['active'], $id ) ) {

                $out[] = (string) $name;
            }
        }

        return $out;
    }

    /**
     * The store a Property's reports are read from, by name: its own choice,
     * else the install's. It is one of activeStores() when the screens saved
     * it; store() reads from another when it is not.
     *
     * @param int|string $property_id
     * @return string
     */
    public static function defaultStore( $property_id ) {

        $name = (string) \OWA\Core\CoreAPI::getSetting( 'base', 'cube_default_store', 'property', (string) $property_id );

        return $name !== '' ? $name : self::MYSQL;
    }

    /**
     * A Property's cube in one store, or null when that store is unknown,
     * cannot be reached, or answers for another Property.
     *
     * ONLY A PROPERTY ID REACHES A MODULE'S STORE: digits, no leading zero.
     * The id often comes from a request, and a store may write it into the
     * SQL it reads with. Anything else gets a MysqlStore, which holds no cube
     * for it.
     *
     * ONLY THAT PROPERTY'S STORE IS USED. A read trusts the store's table
     * entirely, so a store for another Property would show that Property's
     * data here. One is refused and logged once.
     *
     * @param string     $name from storeTypes()
     * @param int|string $property_id
     * @return Store|null
     */
    public static function storeNamed( $name, $property_id ) {

        $id = (string) $property_id;

        if ( $name === self::MYSQL ) {

            return new MysqlStore( $id );
        }

        if ( ! self::isPropertyId( $id ) ) {

            return null;
        }

        $types = self::storeTypes();

        if ( ! isset( $types[ $name ] ) ) {

            return null;
        }

        $store = call_user_func( $types[ $name ]['store'], $id );

        if ( ! $store instanceof Store ) {

            return null;
        }

        if ( (string) $store->propertyId() !== $id ) {

            self::logOnce( $id, $name, sprintf(
                'The %s store gave Property %s the cube of Property %s. It is not used.',
                $types[ $name ]['label'], $id, (string) $store->propertyId() ) );

            return null;
        }

        return $store;
    }

    /**
     * Where a Property's reports are read from.
     *
     * Its default store, when that is active and can be reached. Otherwise
     * MySQL, then any other active store that can be reached, logged once.
     * With none, an UnavailableStore: the Property has no cube, and its
     * reports say they are not ready.
     *
     * @param int|string $property_id
     * @return Store
     */
    public static function store( $property_id ) {

        return self::readStore( $property_id )['store'];
    }

    /**
     * store(), with the name of the store it is.
     *
     * @param int|string $property_id
     * @return array{name: string, store: Store}
     */
    public static function readStore( $property_id ) {

        $id = (string) $property_id;

        if ( ! self::isPropertyId( $id ) ) {

            return [ 'name' => self::MYSQL, 'store' => new MysqlStore( $id ) ];
        }

        $active  = self::activeStores( $id );
        $default = self::defaultStore( $id );
        $order   = array_values( array_unique( array_merge( [ $default, self::MYSQL ], $active ) ) );

        foreach ( $order as $name ) {

            if ( ! in_array( $name, $active, true ) ) {

                continue;
            }

            $store = self::storeNamed( $name, $id );

            if ( $store ) {

                if ( $name !== $default ) {

                    self::logOnce( $id, 'read', sprintf(
                        'Property %s reads its reports from %s, which is not active or cannot be reached. They are read from %s instead.',
                        $id, $default, $name ) );
                }

                return [ 'name' => $name, 'store' => $store ];
            }
        }

        self::logOnce( $id, 'read', sprintf(
            'Property %s has no cube store that is active and can be reached, so its reports are not ready.', $id ) );

        return [ 'name' => '', 'store' => new UnavailableStore( $id ) ];
    }

    /**
     * The stores a build of a Property writes: every active one that can be
     * reached, the one reports are read from first.
     *
     * @param int|string $property_id
     * @return array<string, Store> by name
     */
    public static function writeStores( $property_id ) {

        $id   = (string) $property_id;
        $read = self::readStore( $id );
        $out  = $read['name'] !== '' ? [ $read['name'] => $read['store'] ] : [];

        foreach ( self::activeStores( $id ) as $name ) {

            if ( ! isset( $out[ $name ] ) ) {

                $store = self::storeNamed( $name, $id );

                if ( $store ) {

                    $out[ $name ] = $store;
                }
            }
        }

        return $out;
    }

    /**
     * Every store a Property's cube may be in, active or not, that can be
     * reached: what retention reaches, so a store switched off keeps no day
     * longer than the window.
     *
     * @param int|string $property_id
     * @return array<string, Store> by name
     */
    public static function reachableStores( $property_id ) {

        $out = [];

        foreach ( array_keys( self::storeTypes() ) as $name ) {

            $store = self::storeNamed( (string) $name, $property_id );

            if ( $store ) {

                $out[ (string) $name ] = $store;
            }
        }

        return $out;
    }

    /**
     * Test seam: forget which refusals have been logged.
     *
     * @return void
     */
    public static function forgetRefusals() {

        self::$refused_store = [];
    }

    /**
     * @param string $id
     * @return bool
     */
    protected static function isPropertyId( $id ) {

        return (bool) preg_match( '/^[1-9][0-9]*$/', (string) $id );
    }

    /**
     * @param string $id
     * @param string $what
     * @param string $message
     * @return void
     */
    protected static function logOnce( $id, $what, $message ) {

        if ( ! isset( self::$refused_store[ $id . ' ' . $what ] ) ) {

            self::$refused_store[ $id . ' ' . $what ] = true;

            \OWA\Core\CoreAPI::error( $message );
        }
    }
}
