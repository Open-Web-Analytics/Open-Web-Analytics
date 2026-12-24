<?php
namespace OWA\Module\Base\Classes;

/**
 * Settings Class
 * 
 *
 * @phpstan-import-type Bindings from \OWA\Core\Db
 * @phpstan-type Field array<string, mixed>
 * @phpstan-type FieldSet array<string, mixed>
 */
 
 class Settings {

     /**
      * Configuration entity holding the merged settings tree.
      *
      * @var \OWA\Module\Base\Entity\Configuration
      */
     public $config;

     /** @var array<string, array<string, mixed>> module => key => the declared default */
     public $default_config;

     /** @var array<mixed> module => key => the value stored install-wide */
     public $db_settings = [];

     /**
      * Install rows the next save() deletes, as "module|key" => true: keys set
      * back to their default or removed. Named rather than left to the prune,
      * which sees only the rows boot reads: a setting read on demand is never
      * in db_settings, and its row would outlive the change.
      *
      * @var array<string, true>
      */
     private $removed = [];

     /** @var bool|null whether a setting changed since the last save */
     public $is_dirty;

    /** @var bool  whether the shutdown save has been registered for this process */
    protected $shutdown_registered = false;

     /** @var int|string|null */
     public $config_id;

     /** @var bool|null whether load() read stored settings */
     public $config_from_db;
     
     /** @var bool|null */
     public $config_file_loaded;

     /**
      * Capabilities OWA_ROLE_CAPABILITIES may name that grant nothing: names
      * OWA no longer has. Dropped with one notice rather than refused, so a
      * config written for an older release still boots.
      */
     const RETIRED_CAPABILITIES = [ 'view_reports_ecommerce' ];

     /**
      * The constants applyConfigConstants() applies by hand, by the setting
      * each governs. Every other setting with a constant declares it in its
      * settings.php as `config_constant` (applyDeclaredConstants()).
      */
     const HAND_APPLIED_CONSTANTS = [
         'base|data_dir'              => 'OWA_DATA_DIR',
         'base|scheduled_jobs'        => 'OWA_SCHEDULED_JOBS',
         'base|timezone'              => 'OWA_TIMEZONE',
         'base|configuration_id'      => 'OWA_CONFIGURATION_ID',
         'base|server_role'           => 'OWA_SERVER_ROLE',
         'base|db_type'               => 'OWA_DB_TYPE',
         'base|db_name'               => 'OWA_DB_NAME',
         'base|db_host'               => 'OWA_DB_HOST',
         'base|db_port'               => 'OWA_DB_PORT',
         'base|db_user'               => 'OWA_DB_USER',
         'base|db_password'           => 'OWA_DB_PASSWORD',
         'base|public_url'            => 'OWA_PUBLIC_URL',
         'base|public_path'           => 'OWA_PUBLIC_PATH',
         'base|tracking_url'          => 'OWA_TRACKING_URL',
         'base|assets_url'            => 'OWA_ASSETS_URL',
         'base|queue_tracking_events' => 'OWA_QUEUE_TRACKING_EVENTS',
         'base|capabilities'          => 'OWA_ROLE_CAPABILITIES',
     ];

     /**
      * What owa-config.php does that stops OWA: its uses of `$this`
      * (Core\ConfigFile::problems()). The file is not included while there
      * are any.
      *
      * @var list<array{line: int, call: string, replacement: string, screen?: bool}>
      */
     private $config_file_problems = [];

     /** @var string the file config_file_problems are about */
     private $config_file_checked = '';

     /** @var list<string> what is wrong with OWA_ROLE_CAPABILITIES, such as a role it names that does not exist */
     private $role_capability_problems = [];

     /** @var bool|null  whether owa_configuration still exists; see legacyBlobIsAuthoritative(). */
     private $legacy_blob_present = null;

     /** @var array<string, Field>  "module|key" => registration args. The catalogue. */
     private $registry = [];

     /** @var array<string, FieldSet>  id => fieldset declaration. Chrome only; see registerFieldSet(). */
     private $fieldsets = [];

     /**
      * @var array<string, bool>  module => true for modules that ship a settings.php.
      *
      * Adoption is per module. A module that has declared nothing keeps having
      * ALL of its stored settings loaded at boot, exactly as before registration
      * existed, so nothing has to be converted in one go.
      */
     private $declared_modules = [];

     /** @var bool  whether a read may consult the store on its own. See load(). */
     private $store_ready = false;

     /** @var bool  the undeclared-module warning is once per process, not per boot. */
     private $warned_about_undeclared = false;

     /** @var array<string, bool>  "module|key" => true for rows the BOOT query already applied. */
     private $loaded_at_boot = [];

     /**
      * @var bool  guards re-entry.
      *
      * resolveAllPending() calls dbSingleton(), which reads db_type back out of
      * here. Without this, that read would be an unresolved key, which would
      * resolve, which would call dbSingleton() again.
      */
     private $resolving = false;

     /** @var array<string, bool>  "module|key" => true for registered keys not yet resolved. */
     private $pending = [];

     /**
      * "module|key" => true once the store has been consulted for this key.
      *
      * Set whether or not a row came back. "Nothing is stored" is an answer,
      * and remembering it is what keeps a key with no row from being queried
      * on every read.
      *
      * @var array<string, bool>
      */
     private $loaded = [];


     /**
      * Constructor
      *
      * Loads the config file and initializes the default settings.
      * This must be called as early as possible in the overall call stack 
      * and certainly before any database access can occur.
      */
      public function __construct() {
     
        /*
         * Base's declared defaults, before the config file runs. Every other
         * module's defaults arrive with the registry, below.
         */
        $this->default_config = self::baseDefaults();
        
        // include/load config file
        // This needs to happen as early as possible in order to make constants available
        // to coreAPI methods and entities. 
        $this->loadConfigFile();
        
        // create configuration object
        $this->config = \OWA\Core\CoreAPI::entityFactory('base.configuration');
        // load entity with the default settings
        $this->config->set('settings', $this->default_config);

        /*
         * The settings catalogue, before anything is read from the database.
         *
         * Here rather than later because load() builds its query from it, and
         * BEFORE applyConfigConstants() because a registered default is a
         * default -- the lowest precedence there is. A constant in
         * owa-config.php still beats it, as it beats a stored value.
         */
        $this->applyRegistry();
        
        // set mailer domain (must be after config file is loaded)
        $this->setMailerDomain();
        
        // apply config constants as settings
        $this->applyConfigConstants();
        
        // setup directory paths
        $this->setupPaths();        
    }
     
     /**
      * @return void
      */
     public function setTimezone() {

         // set default timezone while surpressing any warning
         $level = error_reporting( 0 );
         date_default_timezone_set( $this->get( 'base', 'timezone' ) );
         error_reporting( $level );
     }

     /**
      * @return boolean
      */
     public function isConfigFilePresent() {

        $file = $this->get('base', 'config_file');
        
        if ( file_exists( $file ) ) {

            return true;
        }

        return false;
     }
     
     /**
      * @return bool|null
      */
     public function isConfigFileLoaded() {
         
         return $this->config_file_loaded;
     }

     /**
      * @return void
      */
     private function loadConfigFile() {
 
        /*
         * The same setting isConfigFilePresent() checks.
         */
        $file = $this->get('base', 'config_file');
        
        if ( $this->isConfigFilePresent() ) {

            /*
             * Read before it runs: a file that uses $this is not run at all,
             * and configProblems() says which lines to change.
             */
            $this->config_file_checked  = (string) $file;
            $this->config_file_problems = \OWA\Core\ConfigFile::problems( $file );

            if ( $this->config_file_problems ) {

                return;
            }

            \OWA\Core\ConfigFile::includeFile( $file );
            $this->config_file_loaded = true;
        }
     }

     /**
      * Why OWA cannot run on this configuration, one sentence each; empty
      * when it can. Every request is refused while there is one
      * (\OWA\Core\ServerRole::bootProblem()).
      *
      * @return list<string>
      */
     public function configProblems() {

         return array_merge(
             \OWA\Core\ConfigFile::messages( $this->config_file_problems, $this->config_file_checked ),
             $this->role_capability_problems,
             defined( \OWA\Core\ClientAddress::CONSTANT )
                 ? \OWA\Core\ClientAddress::configProblems( constant( \OWA\Core\ClientAddress::CONSTANT ) ) : [],
             defined( \OWA\Module\Base\Classes\AutoUpdate\ReleaseCheck::LEVEL_CONSTANT )
                 ? \OWA\Module\Base\Classes\AutoUpdate\ReleaseCheck::levelProblems( constant( \OWA\Module\Base\Classes\AutoUpdate\ReleaseCheck::LEVEL_CONSTANT ) ) : [] );
     }

     /**
      * The constant that sets a setting from owa-config.php, or ''. Read from
      * the declarations on disk, so it answers before the registry is built.
      *
      * @param  string $module
      * @param  string $key
      * @return string
      */
     public static function constantForSetting( $module, $key ) {

         $id = $module . '|' . $key;

         if ( isset( self::HAND_APPLIED_CONSTANTS[ $id ] ) ) {

             return self::HAND_APPLIED_CONSTANTS[ $id ];
         }

         return (string) ( \OWA\Core\Module::settingsRegistry()['fields'][ $id ]['config_constant'] ?? '' );
     }

     /**
      * Whether a settings screen sets this setting: it is declared storable
      * and is not OWA's own record.
      *
      * @param  string $module
      * @param  string $key
      * @return bool
      */
     public static function isScreenSetting( $module, $key ) {

         $args = (array) ( \OWA\Core\Module::settingsRegistry()['fields'][ $module . '|' . $key ] ?? [] );

         return ! empty( $args['storable'] ) && empty( $args['internal'] );
     }

     /**
      * Set a value that came from a config-file constant, and remember that it
      * did. Same as set(), plus the ledger entry.
      *
      * @param  string $module
      * @param  string $key
      * @param  mixed  $value
      * @param  string $constant the constant's name
      * @return bool
      */
     private function setFromConfigConstant( $module, $key, $value, $constant ) {

         // The NAME, not just a flag: the options form shows the operator which
         // constant is governing a field, and "set somewhere in owa-config.php"
         // is not an actionable thing to tell someone.
         $this->noteConfigConstant( $module, $key, $constant );

         /*
          * A constant governs this key, so the key becomes STATIC for this
          * install: nothing may store a value for it, and nothing goes looking
          * for one.
          *
          * That makes the constant's precedence structural rather than something
          * every read has to remember: a stored row for a static key is never
          * queried, and persistSetting() refuses to create one.
          *
          * Declared storability is what a setting CAN be; a constant narrows it
          * for one installation. Only ever narrower -- a constant cannot make
          * something storable that was not.
          */
         if ( isset( $this->registry[ $module . '|' . $key ] ) ) {

             $this->registry[ $module . '|' . $key ]['storable'] = false;
             $this->registry[ $module . '|' . $key ]['autoload'] = false;
         }

         unset( $this->pending[ $module . '|' . $key ] );

         return $this->set( $module, $key, $value );
     }

     /**
      * The config-file constant governing a setting, or '' if none is.
      *
      * Templates use this to render a field as read-only and name the constant
      * responsible. Returns the name rather than a boolean for that reason.
      *
      * @param string $module
      * @param string $key
      * @return string
      */
     public function configFileConstantFor( $module, $key ) {

         return (string) ( $this->registry[ $module . '|' . $key ]['constant'] ?? '' );
     }

     /**
      * Record that a config-file constant governs this setting.
      *
      * ON THE REGISTRY, not in a ledger beside it, because everything that
      * follows is a property of the setting: it becomes static, it is left OUT
      * OF THE BOOT QUERY, and it cannot be persisted.
      *
      * The NAME, not a flag: the options form tells the operator which constant
      * governs a field, and "set somewhere in owa-config.php" is not an
      * actionable thing to tell someone.
      *
      * Creates an entry for a key nothing declared -- a constant governs it
      * whether or not a module got round to describing it.
      *
      * @param  string $module
      * @param  string $key
      * @param  string $constant the constant's name
      * @return void
      */
     public function noteConfigConstant( $module, $key, $constant ) {

         $id = $module . '|' . $key;

         $args = $this->registry[ $id ] ?? [];

         /*
          * Records the constant and NOTHING ELSE. Being static follows from
          * it -- see isStorable() -- rather than being written into the entry,
          * because a written demotion has to be undone and forgetConfigConstant()
          * could not know what to put back. Derived state needs no inverse.
          */
         $args['constant'] = (string) $constant;

         $this->registry[ $id ] = $args;

         unset( $this->pending[ $id ] );
     }

     /**
      * Forget that a constant governs this setting.
      *
      * The inverse of noteConfigConstant(). Nothing in production calls it --
      * a constant does not stop existing mid-request -- but a test that
      * records one has to be able to put things back, and without this it
      * would leave the singleton claiming a constant that is not defined.
      *
      * @param  string $module
      * @param  string $key
      * @return void
      */
     public function forgetConfigConstant( $module, $key ) {

         $id = $module . '|' . $key;

         if ( ! isset( $this->registry[ $id ] ) ) {

             return;
         }

         unset( $this->registry[ $id ]['constant'] );

         if ( $this->registry[ $id ] === [] ) {

             // It existed only to carry the constant.
             unset( $this->registry[ $id ] );
         }
     }

     /**
      * Every setting a config-file constant governs, as module => key => name.
      *
      * @return array<string, array<string, mixed>>
      */
     public function configConstants() {

         $out = [];

         foreach ( $this->registry as $id => $args ) {

             if ( ! empty( $args['constant'] ) ) {

                 list( $module, $key ) = explode( '|', $id, 2 );

                 $out[ $module ][ $key ] = $args['constant'];
             }
         }

         return $out;
     }

     /**
      * @return void
      */
     public function applyConfigConstants() {

        /*
         * WHERE OWA WRITES (Env::dataDir()). Optional: the data directory
         * defaults to owa-data/ in the OWA directory.
         */
        if ( defined( 'OWA_DATA_DIR' ) && (string) OWA_DATA_DIR !== '' ) {
            $this->setFromConfigConstant( 'base', 'data_dir', \OWA\Core\Env::withSlash( OWA_DATA_DIR ), 'OWA_DATA_DIR');
        } else {
            $this->set( 'base', 'data_dir', \OWA\Core\Env::defaultDataDir() );
        }

        /*
         * Every setting whose declaration names a `config_constant`, such as
         * OWA_PARTITION_DETAIL_MONTHS and the OWA_MAILER_ ones.
         */
        $this->applyDeclaredConstants( \OWA\Core\ServerRole::definedConstants() );

        /* ROLES: capabilities added to the shipped roles. */
        if ( defined( 'OWA_ROLE_CAPABILITIES' ) ) {

            $this->applyRoleCapabilities( OWA_ROLE_CAPABILITIES );
        }

        /* SCHEDULED JOBS */

        // A single array rather than a constant per job, so an installation can
        // retune a shipped job, add one the release never registered, or run the
        // same command twice under different names -- without a code change and
        // without a new constant each time:
        //
        //   define('OWA_SCHEDULED_JOBS', [
        //       'rotate-partitions' => [ 'params' => [ 'months-ahead' => 6 ] ],
        //       'drain-tracker-ingest' => [ 'schedule' => '*/5 * * * *' ],
        //   ]);
        //
        // Keyed by job name; see Service::applyConfiguredJobs() for how an
        // entry is merged and why a bad one disables only itself.
        if (defined('OWA_SCHEDULED_JOBS') && is_array(OWA_SCHEDULED_JOBS)) {
            $this->setFromConfigConstant( 'base', 'scheduled_jobs', OWA_SCHEDULED_JOBS, 'OWA_SCHEDULED_JOBS');
        }

        /* REPORTING TIMEZONE */

        /*
         * Declared here WINS over a value stored in the database -- see
         * stripSettingsSuppliedByConstants(), which removes the stored value
         * before load() merges it. So an operator who writes this constant gets
         * it, and gets it permanently, rather than until the next time somebody
         * saves the options form.
         *
         * That matters more for this setting than for most, because the options
         * form writes EVERY field on the page rather than only the edited one --
         * so timezone would enter the database the first time anyone saved
         * General Settings for an unrelated reason.
         *
         * The constant exists so a scripted or CLI install can declare the zone
         * up front, which matters because the choice is NOT retroactive: yyyymmdd
         * and the nine date-part columns are derived in this zone and written
         * into every fact row, so changing it later re-buckets new data while
         * history keeps the boundaries it was recorded with.
         *
         * Validated rather than trusted -- date_default_timezone_set() on an
         * unknown identifier leaves every later derivation on the previous
         * default, which is exactly the silent wrong-bucket failure this is
         * meant to prevent.
         */
        if (defined('OWA_TIMEZONE')
            && in_array( OWA_TIMEZONE, \DateTimeZone::listIdentifiers(), true )) {

            $this->setFromConfigConstant( 'base', 'timezone', OWA_TIMEZONE, 'OWA_TIMEZONE');
        }

        /* CONFIGURATION ID */

        if (defined('OWA_CONFIGURATION_ID')) {
            $this->setFromConfigConstant( 'base', 'configuration_id', OWA_CONFIGURATION_ID, 'OWA_CONFIGURATION_ID');
        }

        /* SERVER ROLE */

        /*
         * What this server serves (Core\ServerRole). Here, before anything is
         * read from the database, because the role decides whether anything is:
         * Caller checks the request against it and skips the stored settings on
         * a collector.
         */
        if (defined('OWA_SERVER_ROLE')) {
            $this->setFromConfigConstant( 'base', 'server_role', (string) OWA_SERVER_ROLE, 'OWA_SERVER_ROLE');
        }

        /* DATABASE CONFIGURATION */

        // This needs to come before the fetch of user overrides from the DB
        // Constants defined in the config file have the final word
        // values passed from calling application must be applied prior
        // to the rest of the caller's overrides

        if (defined('OWA_DB_TYPE')) {
            $this->setFromConfigConstant( 'base', 'db_type', OWA_DB_TYPE, 'OWA_DB_TYPE');
        }

        if (defined('OWA_DB_NAME')) {
            $this->setFromConfigConstant( 'base', 'db_name', OWA_DB_NAME, 'OWA_DB_NAME');
        }

        if (defined('OWA_DB_HOST')) {
            $this->setFromConfigConstant( 'base', 'db_host', OWA_DB_HOST, 'OWA_DB_HOST');
        }

        if (defined('OWA_DB_PORT')) {
            $this->setFromConfigConstant( 'base', 'db_port', OWA_DB_PORT, 'OWA_DB_PORT');
        }

        if (defined('OWA_DB_USER')) {
            $this->setFromConfigConstant( 'base', 'db_user', OWA_DB_USER, 'OWA_DB_USER');
        }

        if (defined('OWA_DB_PASSWORD')) {
            $this->setFromConfigConstant( 'base', 'db_password', OWA_DB_PASSWORD, 'OWA_DB_PASSWORD');
        }

        if (defined('OWA_PUBLIC_URL')) {
            $this->setFromConfigConstant( 'base', 'public_url', OWA_PUBLIC_URL, 'OWA_PUBLIC_URL');
        }

        if (defined('OWA_PUBLIC_PATH')) {
            $this->setFromConfigConstant( 'base', 'public_path', OWA_PUBLIC_PATH, 'OWA_PUBLIC_PATH');
        }

        /*
         * Where log.php is reached, and where the built static files are
         * served from (a CDN). Each defaults to one under the public URL
         * (setupPaths()), and is normalised to end in a slash there.
         */
        if (defined('OWA_TRACKING_URL') && OWA_TRACKING_URL) {
            $this->setFromConfigConstant( 'base', 'tracking_url', (string) OWA_TRACKING_URL, 'OWA_TRACKING_URL');
        }

        if (defined('OWA_ASSETS_URL') && OWA_ASSETS_URL) {
            $this->setFromConfigConstant( 'base', 'assets_url', (string) OWA_ASSETS_URL, 'OWA_ASSETS_URL');
        }

        /*
         * THE TRACKING INTAKE: queue each beacon for the drain-tracker-ingest
         * job rather than writing it in the request. OWA_QUEUE_EVENTS is the
         * 1.x name, read only while the new one is not set.
         */
        if (defined('OWA_QUEUE_TRACKING_EVENTS')) {
            $this->setFromConfigConstant( 'base', 'queue_tracking_events', (bool) OWA_QUEUE_TRACKING_EVENTS, 'OWA_QUEUE_TRACKING_EVENTS');
        } elseif (defined('OWA_QUEUE_EVENTS')) {
            $this->setFromConfigConstant( 'base', 'queue_tracking_events', (bool) OWA_QUEUE_EVENTS, 'OWA_QUEUE_EVENTS');
        }

        /*
         * MODULES SWITCHED ON BY THEIR OWN CONSTANT (Core\ModuleActivation),
         * such as the sqs module by OWA_SQS_QUEUE_URL, with or without a
         * database. The module's is_active is governed by the constant, as any
         * constant governs its key: stored values are ignored and the Modules
         * screen cannot turn it off. It only adds; a module whose constant is
         * not set keeps whatever is stored.
         */
        foreach (\OWA\Core\ModuleActivation::activeByConstant() as $module => $constant) {
            $this->setFromConfigConstant( $module, 'is_active', true, $constant );
        }


     }
      
     /**
      * Apply each declared `config_constant` that is defined: the setting
      * takes the constant's value, and the constant governs it as any
      * constant does (static, shown fixed on its screen).
      *
      * @param  array<string, mixed> $defined the OWA_ constants, name => value
      * @return void
      */
     public function applyDeclaredConstants( array $defined ) {

         foreach ( (array) \OWA\Core\Module::settingsRegistry()['fields'] as $id => $args ) {

             $constant = (string) ( $args['config_constant'] ?? '' );

             if ( $constant === '' || ! array_key_exists( $constant, $defined ) ) {

                 continue;
             }

             list( $module, $key ) = explode( '|', $id, 2 );

             $this->setFromConfigConstant( $module, $key, $defined[ $constant ], $constant );
         }
     }

     /**
      * OWA_ROLE_CAPABILITIES: role => capabilities, ADDED to the roles that
      * exist. Nothing is taken away. A role that does not exist is refused --
      * nothing from the constant is applied, and configProblems() says why --
      * so a misspelt role cannot leave a grant silently missing. A retired
      * capability is dropped with one notice.
      *
      * @param  mixed $grants
      * @return void
      */
     public function applyRoleCapabilities( $grants ) {

         $caps = (array) $this->get( 'base', 'capabilities' );

         $this->role_capability_problems = [];

         if ( ! is_array( $grants ) ) {

             $this->role_capability_problems[] = \OWA\Core\CoreAPI::t( 'OWA_ROLE_CAPABILITIES must be an array of role => list of capabilities.' );

             return;
         }

         $retired = [];

         foreach ( $grants as $role => $list ) {

             if ( ! isset( $caps[ $role ] ) ) {

                 $this->role_capability_problems[] = sprintf(
                     \OWA\Core\CoreAPI::t( 'OWA_ROLE_CAPABILITIES names the role %1$s, which does not exist. The roles are %2$s.' ),
                     (string) $role, implode( ', ', array_keys( $caps ) ) );

                 continue;
             }

             if ( ! is_array( $list ) || array_filter( $list, static fn ( $c ) => ! is_string( $c ) ) ) {

                 $this->role_capability_problems[] = sprintf(
                     \OWA\Core\CoreAPI::t( 'OWA_ROLE_CAPABILITIES gives the role %s something other than a list of capability names.' ),
                     (string) $role );

                 continue;
             }

             $retired = array_merge( $retired, array_intersect( $list, self::RETIRED_CAPABILITIES ) );

             $caps[ $role ] = array_values( array_unique( array_merge(
                 (array) $caps[ $role ], array_diff( $list, self::RETIRED_CAPABILITIES ) ) ) );
         }

         if ( $retired ) {

             \OWA\Core\CoreAPI::notice( sprintf(
                 'OWA_ROLE_CAPABILITIES names %s, which OWA no longer has; ignored. Remove it from owa-config.php.',
                 implode( ', ', array_unique( $retired ) ) ) );
         }

         if ( $this->role_capability_problems ) {

             return;
         }

         $this->setFromConfigConstant( 'base', 'capabilities', $caps, 'OWA_ROLE_CAPABILITIES' );
     }

     /**
      * Sets a module's values in memory over whatever is in place, a
      * config-file constant's value included. Caller applies the calling
      * application's configuration with it.
      *
      * @param string $module
      * @param array<string, mixed> $config
      * @return void
      */
     public function applyModuleOverrides($module, $config) {

         // merge default config with overrides

         if (!empty($config)) {

             $in_place_config = $this->config->get('settings');

             // A module with nothing in place yet: an override can be all it has.
             $old_array = (array) ( $in_place_config[$module] ?? [] );

             $new_array = array_merge($old_array, $config);

            $in_place_config[$module] = $new_array;

             $this->config->set('settings', $in_place_config);

         }
     }

     /**
      * The scope every install-wide setting is stored at.
      *
      * There is one install, so the id is a constant. Carrying one at all
      * keeps a stored setting the same shape at every level, which is what
      * lets one query answer the whole chain.
      *
      * '1' AND NOT '0', which is not cosmetic. scope_id is a string column, and
      * Entity::set() skips a falsy value on one of those -- deliberately, since
      * '' is how a caller says "I have nothing" and several handlers rely on it
      * preserving the existing value. A '0' therefore writes as '', the row
      * stops matching `scope_id = '0'`, and the setting silently resolves to
      * its default. Caught by SettingsStoreConsolidationTest rather than by
      * reading the code.
      */
     const INSTALL_SCOPE_ID = '1';

     /**
      * Loads configuration from data store
      *
      * Reads the install-scope rows of owa_setting in ONE query and merges them
      * over the code defaults. Until Update043 this read a single serialized
      * blob out of owa_configuration; the merge below is unchanged, only where
      * the overrides come from.
      *
      * Which store is read is decided by readStoreOfRecord().
      *
      * @param int|string $id  retained for callers; the install scope has one id
      * @return void
      */
     public function load($id = 1) {

        $this->config_id = $id;

        $db_settings = $this->readStoreOfRecord();

        if (!empty($db_settings)) {

            // A legacy setting some installs still store.
            if ( isset( $db_settings['base'] )
                 && array_key_exists('error_handler', $db_settings['base'] ) ) {

                unset($db_settings['base']['error_handler']);
            }

            /*
             * No config-file-only strip. Base declares these static, so the boot query
             * never asks for them and persistSetting() refuses to create one.
             * BaseDeclarationPresentTest fails if modules/Base/settings.php is missing,
             * and OptionsUpdate refuses to save a setting the registry does not describe.
             */

            /*
             * A constant declared in owa-config.php wins over the database.
             *
             * Implemented by removing the key from the LOSING side before the
             * merge, because load() array_merges the database over everything
             * applyConfigConstants() put in place -- so precedence here can
             * only be expressed as absence.
             *
             * A precedence rule about what the operator declared, and nothing
             * more. Keys an authenticated request must never write -- an RCE
             * primitive in the case of error_log_file and report_wrapper -- are
             * the declaration's job: those settings are declared static, so no
             * query asks for them and persistSetting() refuses them.
             */
            $db_settings = $this->stripSettingsSuppliedByConstants( $db_settings );

            $this->db_settings = $db_settings;
            $this->config_from_db = true;

            $default = $this->config->get('settings');

            // merge default config with overrides fetched from data store

            $new_config = [];

            foreach ($db_settings as $k => $v) {

                if (isset($default[$k]) && is_array($default[$k])) {

                    $new_config[$k] = array_merge($default[$k], $db_settings[$k]);

                } else {

                    $new_config[$k] = $db_settings[$k];
                }
            }

            /*
             * Modules absent from the stored settings are dropped here rather than
             * merged. A module holding only in-memory values from applyConfigConstants()
             * loses them; default_config carries 'base' alone and every install stores
             * base rows, so nothing falls through in practice. Merging instead would
             * resurrect values for modules this discards.
             */
            /*
             * Except what a constant set. A constant wins over the database, so it
             * cannot be what loses here: a module its own constant activates
             * (ModuleActivation) with nothing stored would otherwise have its is_active
             * dropped, and never load. Only the constant-governed keys are carried over.
             */
            foreach ( $this->configConstants() as $module => $keys ) {

                foreach ( array_keys( $keys ) as $key ) {

                    if ( isset( $default[ $module ] ) && array_key_exists( $key, $default[ $module ] )
                         && ! isset( $new_config[ $module ][ $key ] ) ) {

                        $new_config[ $module ][ $key ] = $default[ $module ][ $key ];
                    }
                }
            }

            $this->config->set('settings', $new_config);
        }

        $this->config->set('id', $id);

        /*
         * Only now may a read go to the database on its own. Before this,
         * settings are being assembled -- the config file is loading, entities
         * are being built, dbSingleton() itself is reading db_type out of here
         * -- and a lookup that queried would be asking the database how to
         * reach the database.
         */
        $this->store_ready = true;
     }

     /** The schema from which install settings are rows: Update043's. */
     const SETTING_ROWS_SCHEMA = 43;

     /**
      * The install settings, from whichever store holds them.
      *
      * The rows are read first. Update043 unpacks the blob into rows, drops
      * owa_configuration, and only then is schema 43 saved, into the rows. So
      * rows holding a base schema_version of 43 or later settle it without
      * legacyBlobIsAuthoritative(), whose table lookup would otherwise run on
      * every request. Otherwise -- no rows, or rows of an Update043 that
      * stopped part way -- the table decides, as save() does.
      *
      * @return array<mixed> module => key => value
      */
     protected function readStoreOfRecord() {

        $rows = null;

        if ( $this->legacy_blob_present === null ) {

            $rows = $this->readInstallSettings();

            if ( self::rowsAreTheStore( $rows ) ) {

                $this->legacy_blob_present = false;

                return $rows;
            }
        }

        if ( $this->legacyBlobIsAuthoritative() ) {

            return $this->readLegacyConfigurationBlob();
        }

        return $rows ?? $this->readInstallSettings();
     }

     /**
      * Whether install rows read at boot show Update043 complete: a base
      * schema_version of SETTING_ROWS_SCHEMA or later. See readStoreOfRecord().
      *
      * @param  array<mixed> $rows module => key => value
      * @return bool
      */
     protected static function rowsAreTheStore( array $rows ) {

        $version = $rows['base']['schema_version'] ?? null;

        return is_numeric( $version ) && (int) $version >= self::SETTING_ROWS_SCHEMA;
     }

     /**
      * Every install-scope setting, as [module][key] => value.
      *
      * ONE query: rows would otherwise cost a query each.
      *
      * Every key boot asked for is resolved by it, a key with no row as much
      * as one with a row, so no later read of an eager key without a row
      * sends resolveAllPending() to the database.
      *
      * @return array<mixed> module => key => value
      */
     private function readInstallSettings() {

        $db = \OWA\Core\CoreAPI::dbSingleton();

        $entity = \OWA\Core\CoreAPI::entityFactory( 'base.setting' );

        $params = [];

        $sql = sprintf(
            "SELECT module, name, value FROM %s WHERE scope_type = 'install' AND ( %s )%s",
            $entity->getTableName(),
            $this->eagerPredicate( $params ),
            $this->constantExclusion( $params ) );

        $errors = $db->queryErrorCount();

        $rows = (array) $db->get_results( $sql, $params );

        if ( $db->queryErrorCount() === $errors ) {

            foreach ( $this->eagerSettings() as $module => $keys ) {

                foreach ( $keys as $key ) {

                    $this->loaded[ $module . '|' . $key ] = true;
                    unset( $this->pending[ $module . '|' . $key ] );
                }
            }
        }

        $settings = [];

        foreach ( $rows as $row ) {

            /*
             * Recorded BEFORE the value is used, and for every row -- including
             * ones the filters below will drop. The question this answers is
             * "has the store been consulted for this key", not "did it yield a
             * value", and a key dropped by the config-file-only filter has
             * still been consulted.
             */
            $this->loaded[ $row['module'] . '|' . $row['name'] ] = true;
            $this->loaded_at_boot[ $row['module'] . '|' . $row['name'] ] = true;

            /*
             * And it is no longer pending. Registration runs in the
             * constructor, before load(), so a key the registry marked pending
             * may well be one boot then fetched -- leaving it pending would
             * send get() to the database for a value already in hand.
             */
            unset( $this->pending[ $row['module'] . '|' . $row['name'] ] );

            /*
             * Array data only. A row is written by
             * save() and holds a scalar or an array of them; refusing objects
             * costs nothing and means a tampered-with row cannot instantiate a
             * class during unserialize.
             */
            $settings[ $row['module'] ][ $row['name'] ] =
                unserialize( (string) $row['value'], [ 'allowed_classes' => false ] );
        }

        return $settings;
     }

     /**
      * Whether the pre-Update043 blob is still the store of record.
      *
      * TRUE exactly while owa_configuration exists. That table is what
      * Update043 drops, so its presence is the migration's own switch rather
      * than a second flag that could disagree with the schema -- and it points
      * the same way on the way back down, when a rollback recreates it.
      *
      * Memoised: a request that saves twice should not ask twice, and the
      * table cannot appear or vanish under a running request that is not
      * itself the migration. The migration calls settingStoreRecheck() when it
      * is. readStoreOfRecord() answers false without asking when the rows
      * hold schema 43 or later.
      *
      * @return bool
      */
     private function legacyBlobIsAuthoritative() {

        if ( $this->legacy_blob_present === null ) {

            $db = \OWA\Core\CoreAPI::dbSingleton();

            $legacy = \OWA\Core\CoreAPI::entityFactory( 'base.configuration' );

            $this->legacy_blob_present = (bool) $db->tableExists( $legacy->getTableName() );
        }

        return $this->legacy_blob_present;
     }

     /**
      * Forget which store is authoritative.
      *
      * For Update043 and its rollback, which change the answer mid-request.
      *
      * @return void
      */
     public function settingStoreRecheck() {

        $this->legacy_blob_present = null;
     }

     /**
      * Forget every setting read from the database, and hold the defaults and
      * the config file's constants again, as a new installation's process
      * does. For cmd=core-install --force once Base's tables, owa_setting
      * among them, are moved aside: what the old rows held is not written to
      * the new table. Reads after this consult the store again.
      *
      * @return void
      */
     public function forgetStored() {

        $this->db_settings    = [];
        $this->removed        = [];
        $this->config_from_db = false;
        $this->is_dirty       = false;
        $this->loaded         = [];
        $this->loaded_at_boot = [];
        $this->pending        = [];

        $this->config->set( 'settings', $this->default_config );
        $this->applyRegistry();
        $this->setMailerDomain();
        $this->applyConfigConstants();
        $this->setupPaths();
        $this->settingStoreRecheck();
     }

     /**
      * The pre-Update043 write path: one serialized blob in one row.
      *
      * Reachable only while owa_configuration exists.
      *
      * @return boolean
      */
     private function saveToLegacyConfigurationBlob() {


         // serialize array of values prior to update

        $config = \OWA\Core\CoreAPI::entityFactory('base.configuration');

        // if fetch from db flag is not true, try to fetch the config just in
        // case if was cached or something wen wrong.
        // Then merge the new values into it.
        if ($this->config_from_db != true) {

            $config->getByPk('id', $this->get('base', 'configuration_id'));

            $settings = $config->get('settings');

            if (!empty($settings)) {

                // Array data only, same as load() -- see the note there.
                $settings = unserialize($settings, ['allowed_classes' => false]);

                $new_config = [];

                foreach ($this->db_settings as $k => $v) {

                    if (!is_array($settings[$k])) {
                        $settings[$k] = [];
                    }

                    $new_config[$k] = array_merge($settings[$k], $this->db_settings[$k]);
                }

                $config->set('settings', serialize($new_config));

            } else {
                $config->set('settings', serialize($this->db_settings));
            }

            // test to see if object exists
            $id = $config->get('id');

            if (!empty($id)) {
                // if it does just update
                $status = $config->update();

            // else create the object
            } else {
             
                $config->set('id', $this->get('base', 'configuration_id'));
                $status = $config->create();
            }
            
        } else {
            // update the config
            $config->set('settings', serialize($this->db_settings));
            $config->set('id', $this->get('base', 'configuration_id'));
            $status = $config->update();
        }

        $this->is_dirty = false;

        return $status;
          }

     /**
      * The pre-Update043 blob, or an empty array once the table is gone.
      *
      * Only reachable during the migration window -- see load().
      *
      * @return array<mixed> module => key => value
      */
     private function readLegacyConfigurationBlob() {

        $db = \OWA\Core\CoreAPI::dbSingleton();

        $legacy = \OWA\Core\CoreAPI::entityFactory( 'base.configuration' );

        if ( ! $db->tableExists( $legacy->getTableName() ) ) {

            return [];
        }

        /*
         * Raw, like readInstallSettings(), and not through the entity. The
         * Configuration entity is setCachable() and Update043 drops and
         * recreates its table, so an entity read in a process that has run the
         * migration can answer from a cache of the table as it was before --
         * see Update043's note on the same hazard on the write side.
         */
        $row = $db->get_row( sprintf( 'SELECT settings FROM %s WHERE id = ?',
            $legacy->getTableName() ), [ (string) $this->config_id ] );

        if ( ! $row ) {

            return [];
        }

        $settings = unserialize(
            (string) $row['settings'], [ 'allowed_classes' => false ] );

        return is_array( $settings ) ? $settings : [];
     }

     /**
      * One module's whole settings map, or an empty array when it has none.
      *
      * fetch() indexes $v[$module] unguarded, so asking it about a module that
      * has never stored a setting is an undefined-key warning rather than an
      * empty answer. Callers that iterate a map -- the scoped settings screens
      * -- need the empty answer.
      *
      * @param  string $module
      * @return array<mixed> key => value
      */
     public function getModuleSettings( $module = 'base' ) {

         $v = $this->config->get('settings');

         if ( is_array( $v ) && isset( $v[ $module ] ) && is_array( $v[ $module ] ) ) {

             return $v[ $module ];
         }

         return [];
     }

     /**
      * Fetches a modules entire configuration array
      *
      * @param string $module The name of module whose configuration values you want to fetch; '' for base
      * @return mixed Config values
      */
     public function fetch($module = '') {
        
        $v = $this->config->get('settings');

        if (!empty($module)) {

            return $v[$module];
        
        } else {
         
            return $v['base'];
        }
     }

     /**
      * Write the install-wide settings back, one row per key.
      *
      * The stored set is made to MATCH db_settings, for the rows boot reads.
      * A key set back to its default or removed is deleted by name
      * ($removed), whichever rows boot reads.
      *
      * When load() never ran, the stored rows are merged UNDER db_settings and
      * nothing is pruned: a process that never read the settings does not know
      * what it would be throwing away. Keys removed by name are still deleted.
      *
      * While owa_configuration still exists this writes the blob instead, by
      * the rule in legacyBlobIsAuthoritative(). It matters in both directions:
      * a rollback of Update043 restores that table, and Update::rollback() then
      * persists the reverted schema_version and calls save() -- which must land
      * in the store the rollback just restored.
      *
      * @return boolean
      */
     public function save() {

        if ( $this->legacyBlobIsAuthoritative() ) {

            return $this->saveToLegacyConfigurationBlob();
        }

        $target = $this->db_settings;

        /*
         * A key held again since it was removed is written, not deleted:
         * db_settings decides, and not every writer goes through
         * persistSetting() (an update's SettingRows::hold() sets it directly).
         */
        foreach ( array_keys( $this->removed ) as $id ) {

            list( $module, $key ) = explode( '|', $id, 2 );

            if ( isset( $target[ $module ] ) && is_array( $target[ $module ] ) && array_key_exists( $key, $target[ $module ] ) ) {

                unset( $this->removed[ $id ] );
            }
        }

        if ( $this->config_from_db != true ) {

            $stored = $this->readInstallSettings();

            foreach ( $target as $module => $values ) {

                $stored[ $module ] = array_merge(
                    isset( $stored[ $module ] ) && is_array( $stored[ $module ] )
                        ? $stored[ $module ] : [],
                    (array) $values );
            }

            foreach ( array_keys( $this->removed ) as $id ) {

                list( $module, $key ) = explode( '|', $id, 2 );

                unset( $stored[ $module ][ $key ] );
            }

            $target = $stored;

            $status = $this->writeInstallSettings( $target, false );

        } else {

            $status = $this->writeInstallSettings( $target, true );
        }

        foreach ( array_keys( $this->removed ) as $id ) {

            list( $module, $key ) = explode( '|', $id, 2 );

            if ( $this->deleteInstallSetting( $module, $key ) === false ) {

                $status = false;

                continue;
            }

            unset( $this->removed[ $id ] );
        }

        $this->is_dirty = false;

        return $status;
     }

     /**
      * Store one row per setting, and optionally remove the rows for keys that
      * are no longer held.
      *
      * @param  array<mixed> $settings [module][key] => value
      * @param  bool  $prune    delete stored keys absent from $settings
      * @return boolean
      */
     private function writeInstallSettings( $settings, $prune ) {

        $status = true;

        $wanted = [];

        foreach ( $settings as $module => $values ) {

            if ( ! is_array( $values ) ) {

                /*
                 * db_settings has been seen holding a scalar under a module
                 * key -- Update012 asserts the scan tolerates it. A scalar is
                 * not a settings map and there is no key to name a row after,
                 * so it is skipped rather than guessed at.
                 */
                continue;
            }

            foreach ( $values as $key => $value ) {

                $wanted[ $module . '|' . $key ] = true;

                if ( ! $this->writeInstallSetting( $module, $key, $value ) ) {

                    $status = false;
                }
            }
        }

        if ( ! $prune ) {

            return $status;
        }

        foreach ( $this->readInstallSettings() as $module => $values ) {

            foreach ( $values as $key => $value ) {

                if ( ! isset( $wanted[ $module . '|' . $key ] ) ) {

                    $this->deleteInstallSetting( $module, $key );
                }
            }
        }

        return $status;
     }

     /**
      * Upsert one install-scope row.
      *
      * The id is derived from the scope/module/name, so the same setting is
      * always the same row and two writers cannot produce two rows that
      * disagree. See Entity\Setting::makeId().
      *
      * @param  string $module
      * @param  string $key
      * @param  mixed  $value
      * @return boolean
      */
     private function writeInstallSetting( $module, $key, $value ) {

        $setting = \OWA\Core\CoreAPI::entityFactory( 'base.setting' );

        $id = $setting->makeId( 'install', self::INSTALL_SCOPE_ID, $module, $key );

        $setting->load( $id );

        $setting->set( 'scope_type', 'install' );
        $setting->set( 'scope_id', self::INSTALL_SCOPE_ID );
        $setting->set( 'module', $module );
        $setting->set( 'name', $key );
        $setting->set( 'value', serialize( $value ) );

        if ( $setting->wasPersisted() ) {

            return $setting->update() !== false;
        }

        $setting->set( 'id', $id );
        /*
         * Set explicitly although the column defaults to 1: the column is NOT
         * NULL, and an entity that omits it is one behaviour change away from
         * sending NULL into it, which under STRICT_ALL_TABLES aborts the whole
         * statement rather than falling back to the default.
         */
        $setting->set( 'autoload', 1 );
        $setting->set( 'creation_date', \OWA\Core\CoreAPI::getRequestTimestamp() );

        return $setting->create() !== false;
     }

     /**
      * Remove one install-scope row, so the key reverts to its code default.
      *
      * @param  string $module
      * @param  string $key
      * @return bool
      */
     private function deleteInstallSetting( $module, $key ) {

        $setting = \OWA\Core\CoreAPI::entityFactory( 'base.setting' );

        return $setting->delete(
            $setting->makeId( 'install', self::INSTALL_SCOPE_ID, $module, $key ) );
     }

     /**
      * Accessor Method
      *
      * @param string $module the name of the module
      * @param string $key the configuration key
      * @return mixed
      */
     public function get(string $module, string $key) {

         $id = $module . '|' . $key;

         /*
          * Registered, and the store has not been consulted for it yet. One
          * query settles it: a row is applied over the default, no row leaves
          * the default standing, and either way the key is marked resolved so
          * this never runs twice.
          */
         if ( isset( $this->pending[ $id ] ) ) {

             $this->resolveAllPending();
         }

        if ( $this->config ) {
            
            $values = $this->config->get('settings');          
        
        } else {
            // Before the configuration entity exists: the constructor's own
            // reads, such as config_file.
            $values = $this->default_config;
        }

         if ( isset( $values[$module] ) && array_key_exists($key, $values[$module])) {
             return $values[$module][$key];
         }

         /*
          * No last-ditch lookup, deliberately.
          *
          * A module with no settings.php is swept up wholesale by the boot query's
          * `module NOT IN (declared)` clause, and so is one whose files were deleted
          * but whose rows remain. So the only key that reaches here belongs to a
          * DECLARED module with a row its declaration does not mention -- a bug in the
          * declaration, which a query per key per request would hide.
          *
          * A declaration is the complete list of what a module stores. Anything else is
          * reported by declarationProblems() and ignored, the same way a key declared
          * static ignores its row.
          */
         return false;
     }

     /**
      * Sets configuration value. will not be persisted.
      *
      * @param string $module the name of the module
      * @param string $key the configuration key
      * @param mixed $value the configuration value
      * @return boolean
      */
     public function set($module, $key, $value) {

         /*
          * A value set in memory is RESOLVED. Nothing may go to the store for
          * it afterwards.
          *
          * get() consults the pending map before it reads the array, so
          * without this a key that had not been resolved yet would be fetched
          * on the next read and the stored row would overwrite what was just
          * set. persistSetting() sets before it queues the write, so a screen
          * re-reading a value just saved would get the old one back.
          *
          * It applies just as much to an in-memory override with no intention
          * to persist, which overloadConfig() makes: an explicit set must not
          * be silently replaced by a lazy read that happens later.
          */
         $this->loaded[ $module . '|' . $key ] = true;

         unset( $this->pending[ $module . '|' . $key ] );

         $this->writeValue( $module, $key, $value );

         return true;
     }

     /**
      * Seed a declared default.
      *
      * ITS OWN PATH, deliberately, because seeding a default is not the same
      * act as setting a value and the two must not share a method.
      *
      * set() means "this is the value now", and therefore resolves the key:
      * nothing may go to the store for it afterwards. Seeding means "this is
      * what it falls back to", and must leave the key pending so the stored
      * value can still be read and applied over it.
      *
      * @param  string $module
      * @param  string $key
      * @param  mixed  $value
      * @return void
      */
     private function seedDefault( $module, $key, $value ) {

         $this->writeValue( $module, $key, $value );
     }

     /**
      * Write a value into the settings array, and claim nothing about it.
      *
      * The shared mechanism under set() and seedDefault(). It exists so those
      * two can differ in what they RECORD while agreeing on what they store.
      *
      * @param  string $module
      * @param  string $key
      * @param  mixed  $value
      * @return void
      */
     private function writeValue( $module, $key, $value ) {

        if ( $this->config ) {
            
            $values = $this->config->get('settings');
        
        } else {
            // Before the configuration entity exists: the constructor's own
            // writes.
            $values = $this->default_config;
        }
         $values[$module][$key] = $value;
        
        if ( $this->config ) {
            
            $this->config->set('settings', $values);
        
        } else {
        
            $this->default_config = $values;
        }
     }


     /**
      * Adds Setting value to be configuration and persistant data store
      * same as $this->set
      *
      * @param string $module the name of the module
      * @param string $key the configuration key
      * @param mixed  $value the configuration value
      * @return bool
      * @depricated
      */
     public function setSetting($module, $key, $value) {
         return $this->set($module, $key, $value);
     }

     /**
      * Why a value cannot be stored for a setting, or null when it can.
      *
      * The declaration states the rule. `integer` takes a whole number, inside
      * `min` and `max` where it declares them; `text` matches its `pattern`,
      * when it declares one, and says `pattern_problem` when it does not; `map`
      * typed as text is name=value pairs naming only its `keys` (mapPairs()).
      * Other types and undeclared settings check nothing.
      *
      * Read at both write chokepoints, persistSetting() and
      * CoreAPI::setScopedSetting(), so no screen, CLI or post can store a value
      * the declaration refuses. Controllers ask it too, to report the problem
      * on the form.
      *
      * @param  string $module
      * @param  string $key
      * @param  mixed  $value
      * @return string|null
      */
     public function valueProblem( $module, $key, $value ) {

         $args = $this->registeredField( $module, $key );

         if ( ! $args ) {

             return null;
         }

         // A text setting may declare the shape it takes, and the words for it.
         if ( ( $args['type'] ?? 'text' ) === 'text' && isset( $args['pattern'] ) ) {

             return preg_match( $args['pattern'], trim( (string) $value ) )
                 ? null
                 : (string) ( $args['pattern_problem'] ?? sprintf( \OWA\Core\CoreAPI::t( '%s is not in the expected form.' ),
                       $args['label'] ?? $key ) );
         }

         /*
          * A map arriving as a list is not checked: normalizedValue() keeps its
          * declared keys. One arriving as text is what a person typed, and a
          * key that is not declared is more likely a typo than a wish.
          */
         if ( ( $args['type'] ?? '' ) === 'map' ) {

             if ( is_array( $value ) || self::mapPairs( $args, $value ) !== null ) {

                 return null;
             }

             $label = isset( $args['label'] ) && $args['label'] !== '' ? $args['label'] : $key;

             return empty( $args['keys'] )
                 ? sprintf( \OWA\Core\CoreAPI::t( '%s is a comma-separated list of name=value pairs.' ), $label )
                 : sprintf( \OWA\Core\CoreAPI::t( '%1$s is a comma-separated list of name=value pairs, each name one of %2$s.' ),
                       $label, implode( ', ', (array) $args['keys'] ) );
         }

         // One of its options, by value: what the screen's control offers.
         if ( ( $args['type'] ?? '' ) === 'select' && ! empty( $args['options'] ) ) {

             $options = (array) $args['options'];
             $values  = array_keys( $options ) === range( 0, count( $options ) - 1 ) ? $options : array_keys( $options );

             return is_scalar( $value ) && in_array( (string) $value, array_map( 'strval', $values ), true )
                 ? null
                 : sprintf( \OWA\Core\CoreAPI::t( '%1$s is one of %2$s.' ),
                       isset( $args['label'] ) && $args['label'] !== '' ? $args['label'] : $key,
                       implode( ', ', array_map( 'strval', $values ) ) );
         }

         if ( ( $args['type'] ?? '' ) === 'timezone' ) {

             return is_scalar( $value )
                    && in_array( trim( (string) $value ), \DateTimeZone::listIdentifiers( \DateTimeZone::ALL_WITH_BC ), true )
                 ? null
                 : sprintf( \OWA\Core\CoreAPI::t( '%s is a timezone, such as America/New_York.' ),
                       isset( $args['label'] ) && $args['label'] !== '' ? $args['label'] : $key );
         }

         if ( ( $args['type'] ?? '' ) !== 'integer' ) {

             return null;
         }

         $text  = is_int( $value ) ? (string) $value : trim( (string) $value );

         // A setting that declares `blank` may be left empty: that is its "none".
         if ( $text === '' && isset( $args['blank'] ) ) {

             return null;
         }

         $label = isset( $args['label'] ) && $args['label'] !== '' ? $args['label'] : $key;
         $min   = $args['min'] ?? null;
         $max   = $args['max'] ?? null;

         if ( ! preg_match( '/^-?\d+$/', $text )
              || ( $min !== null && (int) $text < $min )
              || ( $max !== null && (int) $text > $max ) ) {

             // Whole sentences, not a sentence and a range fragment: a fragment
             // cannot be translated on its own.
             if ( $min !== null && $max !== null ) {

                 return sprintf( \OWA\Core\CoreAPI::t( '%s is a whole number from %d to %d.' ), $label, $min, $max );
             }

             if ( $min !== null ) {

                 return sprintf( \OWA\Core\CoreAPI::t( '%s is a whole number of at least %d.' ), $label, $min );
             }

             if ( $max !== null ) {

                 return sprintf( \OWA\Core\CoreAPI::t( '%s is a whole number of at most %d.' ), $label, $max );
             }

             return sprintf( \OWA\Core\CoreAPI::t( '%s is a whole number.' ), $label );
         }

         return null;
     }

     /**
      * A value as it is stored: an `integer` setting as an int, a `map` as
      * name => value with only its declared keys, whatever the form posted.
      *
      * @param  string $module
      * @param  string $key
      * @param  mixed  $value
      * @return mixed
      */
     public function normalizedValue( $module, $key, $value ) {

         $args = $this->registeredField( $module, $key );

         if ( $args && ( $args['type'] ?? '' ) === 'map' ) {

             return self::mapValue( $args, is_array( $value ) ? $value : (array) self::mapPairs( $args, $value ) );
         }

         if ( ! $args || ( $args['type'] ?? '' ) !== 'integer' ) {

             return $value;
         }

         // Left blank where blank is allowed: no value, not 0.
         if ( isset( $args['blank'] ) && trim( (string) $value ) === '' ) {

             return null;
         }

         return (int) trim( (string) $value );
     }

     /**
      * A `map` setting typed as text: name=value pairs separated by commas,
      * such as `source=src, medium=channel`. Each name is one of the
      * declaration's `keys` when it declares them; a later pair for a name
      * replaces an earlier one.
      *
      * @param  Field $args  the declaration
      * @param  mixed $text
      * @return array<string, string>|null   name => value, or null when the text is not in that form
      */
     public static function mapPairs( array $args, $text ) {

         if ( ! is_string( $text ) ) {

             return null;
         }

         $keys  = isset( $args['keys'] ) ? array_map( 'strval', (array) $args['keys'] ) : null;
         $pairs = [];

         foreach ( explode( ',', $text ) as $entry ) {

             $entry = trim( $entry );

             if ( $entry === '' ) {

                 continue;
             }

             $parts = explode( '=', $entry, 2 );

             if ( count( $parts ) !== 2 ) {

                 return null;
             }

             $name  = trim( $parts[0] );
             $value = trim( $parts[1] );

             if ( $name === '' || $value === '' || preg_match( '/[\s=]/', $name . $value )
                  || ( $keys !== null && ! in_array( $name, $keys, true ) ) ) {

                 return null;
             }

             $pairs[ $name ] = $value;
         }

         return $pairs;
     }

     /**
      * A `map` value with only its declared keys, in their order, each a
      * non-empty string. A stored value naming a key the declaration has
      * since dropped loses that key here rather than failing.
      *
      * @param  Field        $args
      * @param  array<mixed> $map
      * @return array<string, string>
      */
     public static function mapValue( array $args, array $map ) {

         $keys = isset( $args['keys'] ) ? array_map( 'strval', (array) $args['keys'] ) : array_map( 'strval', array_keys( $map ) );
         $out  = [];

         foreach ( $keys as $name ) {

             if ( isset( $map[ $name ] ) && is_string( $map[ $name ] ) && trim( $map[ $name ] ) !== '' ) {

                 $out[ $name ] = trim( $map[ $name ] );
             }
         }

         return $out;
     }

     /**
      * A `map` value as a person types it, for a text control: see mapPairs().
      *
      * @param  Field $args
      * @param  mixed $value
      * @return string
      */
     public static function mapText( array $args, $value ) {

         if ( ! is_array( $value ) ) {

             return (string) $value;
         }

         $out = [];

         foreach ( self::mapValue( $args, $value ) as $name => $v ) {

             $out[] = $name . '=' . $v;
         }

         return implode( ', ', $out );
     }

     /**
      * Adds Setting value to be configuration and persistant data store
      *
      * @param string $module the name of the module
      * @param string $key the configuration key
      * @param mixed  $value the configuration value
      * @return bool true when the value is now the setting's: stored, or equal
      *              to the default and so not stored. False when it is refused;
      *              a notice says why.
      */
     public function persistSetting($module, $key, $value) {

         /*
          * A setting that cannot be read back must not be written.
          *
          * A static setting is never queried -- that is what not declaring
          * `storable` means -- so persisting one writes a durable row that
          * nothing will ever look at. The write succeeds, save() reports
          * success, and the value has no effect for the life of the install.
          * Demonstrated across two processes: the row is there, and getSetting
          * answers with the default.
          *
          * The same applies to a setting whose declared scopes do not include
          * install: storing it here puts it at a level nothing resolves from.
          *
          * An undeclared setting is refused too: nothing declared a reader for
          * it, so a stored value could only be a name somebody made up.
          */
         if ( ! $this->mayPersistInstallWide( $module, $key ) ) {

             $governing = $this->configFileConstantFor( $module, $key );

             if ( $governing ) {

                 $why = sprintf( 'it is set by %s in owa-config.php',
                     $governing );

             } elseif ( ! $this->isRegistered( $module, $key ) ) {

                 $why = 'no module declares it';

             } elseif ( ! self::isStorable( $this->registeredField( $module, $key ) ) ) {

                 $why = 'it is not declared storable';

             } else {

                 $why = sprintf( 'it is declared for %s scope',
                     implode( ', ', (array) $this->scopesFor( $module, $key ) ) );
             }

             \OWA\Core\CoreAPI::warning( sprintf(
                 'Refusing to persist %s.%s: %s.', $module, $key, $why ) );

             return false;
         }

         $problem = $this->valueProblem( $module, $key, $value );

         if ( $problem !== null ) {

             \OWA\Core\CoreAPI::warning( sprintf( 'Refusing to persist %s.%s: %s', $module, $key, $problem ) );

             return false;
         }

         $value = $this->normalizedValue( $module, $key, $value );

         $this->set($module, $key, $value);

         // Do not store a value that merely restates the code default.
         //
         // A stored value overrides the default FOREVER. Writing one that is
         // currently identical to the default looks harmless, but it silently
         // pins that value: when the default later changes, the install keeps
         // the old one and no longer tracks the code.
         //
         // Keys with no code default (schema_version, install_complete) can
         // never match here, so they are always stored -- which is required,
         // since get() would otherwise return null and the install would look
         // uninstalled.
         if ( array_key_exists( $module, $this->default_config )
              && array_key_exists( $key, $this->default_config[ $module ] )
              && self::isEquivalentToDefault( $value, $this->default_config[ $module ][ $key ] ) ) {

             // Also drop any previously stored copy, so an install heals itself
             // the next time the setting is written.
             $this->dropStoredRow( $module, $key );

             return true;
         }

         unset( $this->removed[ $module . '|' . $key ] );

         $this->db_settings[$module][$key] = $value;
         $this->markDirty();

         return true;
     }

     /**
      * Take the catalogue Module::settingsRegistry() assembled and record it.
      *
      * Separated from building it so that the scan lives with modules and the
      * consequences live here: defaults, the pending map, and which modules
      * have narrowed their own boot cost.
      *
      * @return void
      */
     private function applyRegistry() {

         $registry = \OWA\Core\Module::settingsRegistry();

         $this->declared_modules = (array) $registry['declared'];

         foreach ( (array) $registry['fields'] as $id => $args ) {

             list( $module, $key ) = explode( '|', $id, 2 );

             $this->registerField( $module, $key, (array) $args );
         }
     }

     /**
      * Tell whoever is looking that a module is still being resolved
      * wholesale.
      *
      * The sweep is a compatibility clause with an end (see eagerPredicate()),
      * and a module author who never hears about it will find out when it goes
      * -- by their settings quietly reverting to code defaults. A warning
      * during the grace period is the whole point of having one.
      *
      * NOT ON EVERY REQUEST. load() runs on every tracking beacon, and OWA's
      * error log is not rotated, so a line per request per module is a
      * log-growth problem rather than a message. Limited to the contexts where
      * somebody is reading: the CLI -- so `cmd=core-update-schema` and the cron jobs show
      * it -- and development mode, which is this project's existing signal for
      * verbose output.
      *
      * Once per process either way: the second boot of the same request would
      * have nothing new to say.
      *
      * @return void
      */
     private function warnAboutUndeclaredModules() {

         if ( $this->warned_about_undeclared ) {

             return;
         }

         $this->warned_about_undeclared = true;

         if ( ! defined( 'OWA_CLI' )
              && ! \OWA\Core\Lib::inDebug() ) {

             return;
         }

         $undeclared = $this->undeclaredModules();

         if ( ! $undeclared ) {

             return;
         }

         \OWA\Core\CoreAPI::notice( sprintf(
             'These modules store settings but ship no settings.php, so every row they '
           . 'own is still loaded at boot: %s. That fallback is temporary -- declare '
           . 'their settings before it is removed, or their stored values will revert '
           . 'to code defaults.',
             implode( ', ', $undeclared ) ) );
     }

     /**
      * Modules with stored settings and no declaration.
      *
      * These are the ones the compatibility clause carries: boot loads every
      * row they own, because there is nothing saying which ones it needs. The
      * log notice above and cmd=instance-info both report it, from here, so
      * the two cannot come to different conclusions about which modules are
      * still relying on the fallback.
      *
      * @return list<mixed> module names
      */
     public function undeclaredModules() {

         $db = \OWA\Core\CoreAPI::dbSingleton();

         $entity = \OWA\Core\CoreAPI::entityFactory( 'base.setting' );

         // A module whose only rows are its mechanical keys has nothing to
         // declare: those load at boot for every module (eagerPredicate()).
         $mechanical = self::mechanicalSettingNames();

         $rows = (array) $db->get_results( sprintf(
             "SELECT DISTINCT module FROM %s WHERE scope_type = 'install' AND name NOT IN ( %s )",
             $entity->getTableName(),
             \OWA\Core\Db::placeholders( count( $mechanical ) ) ), $mechanical );

         $undeclared = [];

         foreach ( $rows as $row ) {

             if ( ! isset( $this->declared_modules[ $row['module'] ] ) ) {

                 $undeclared[] = $row['module'];
             }
         }

         return $undeclared;
     }

     /**
      * Modules that ship a settings.php.
      *
      * @return list<string> module names
      */
     public function declaredModules() {

         return array_keys( $this->declared_modules );
     }

     /**
      * Keys a config-file constant governs, as a NOT clause.
      *
      * The constant is the last word, so fetching its key is fetching a value
      * that is about to be discarded. Leaving it out is the whole mechanism --
      * there is no stored value in play at any point, rather than one read,
      * overwritten and then set back. It is also what leaves
      * stripSettingsSuppliedByConstants() nothing to strip on the boot path.
      *
      * ONLY for modules that have not declared, because that is the only
      * clause this compensates for. A declared module's constant-governed key
      * is already absent from the query: noteConfigConstant() clears its
      * autoload, so it never reaches the eager list. What needs carving out is
      * the wholesale `module NOT IN (declared)` sweep, which takes every row a
      * module has whether anyone asked for it or not.
      *
      * That sweep is PERMANENT, not transitional. Third-party modules will not
      * ship declarations, so there will always be modules resolved wholesale --
      * and this will always have to hold their constants out of it.
      *
      * @param  Bindings $params the statement's bindings, appended to
      * @return string a leading " AND NOT ( ... )", or ''
      */
     private function constantExclusion( array &$params ) {

         $parts = [];

         foreach ( $this->configConstants() as $module => $keys ) {

             if ( isset( $this->declared_modules[ $module ] ) ) {

                 continue;
             }

             $parts[]  = sprintf( '( module = ? AND name IN ( %s ) )', \OWA\Core\Db::placeholders( count( $keys ) ) );
             $params[] = (string) $module;

             foreach ( array_keys( $keys ) as $key ) {

                 $params[] = (string) $key;
             }
         }

         if ( ! $parts ) {

             return '';
         }

         return sprintf( ' AND NOT ( %s )', implode( ' OR ', $parts ) );
     }

     /**
      * The keys boot must fetch, as module => list of names.
      *
      * Only what the registry declares eager. Everything else is resolved when
      * something asks for it.
      *
      * @return array<string, list<string>>
      */
     public function eagerSettings() {

         $eager = [];

         foreach ( $this->registry as $id => $args ) {

             // A governed key is static, so boot has nothing to fetch for it.
             if ( empty( $args['autoload'] ) || ! empty( $args['constant'] ) ) {

                 continue;
             }


             list( $module, $key ) = explode( '|', $id, 2 );

             $eager[ $module ][] = $key;
         }

         return $eager;
     }

     /**
      * What boot fetches, as a WHERE fragment.
      *
      * Three parts, and the third is the one that makes this safe to land:
      *
      *   1. the mechanical names, for every module including ones core has
      *      never heard of;
      *   2. what each module that HAS declared says boot needs;
      *   3. EVERYTHING belonging to a module that has declared nothing.
      *
      * Part 3 is the adoption path: a module that has not declared has every
      * stored setting loaded at boot, and each module narrows its own boot cost
      * when it declares.
      *
      * PART 3 IS MEANT TO BE REMOVED. It is a compatibility clause, not a
      * permanent feature: every module in this repository can declare, and a
      * third-party module needs a few releases' notice to do the same. Once
      * that notice has been given and taken, delete it and the boot query
      * becomes a plain statement of what boot wants -- the mechanical names
      * plus each module's declared eager keys, and nothing else.
      *
      * Know what removal does before doing it: an undeclared module's stored
      * settings stop being read. Not an error, not a warning -- its values
      * quietly revert to whatever its code defaults say, which for `is_active`
      * and `schema_version` is covered by part 1, and for everything else is
      * not. So it wants a release note and a version to land in, not a quiet
      * commit. declarationProblems() already reports the same condition for
      * modules that HAVE declared, and is the right place to surface the
      * warning for those that have not.
      *
      * @param  Bindings $params the statement's bindings, appended to
      * @return string
      */
     private function eagerPredicate( array &$params ) {

         $parts = [];

         $names = self::mechanicalSettingNames();

         $parts[] = sprintf( 'name IN ( %s )', \OWA\Core\Db::placeholders( count( $names ) ) );

         foreach ( $names as $name ) {

             $params[] = (string) $name;
         }

         foreach ( $this->eagerSettings() as $module => $keys ) {

             $parts[]  = sprintf( '( module = ? AND name IN ( %s ) )', \OWA\Core\Db::placeholders( count( $keys ) ) );
             $params[] = (string) $module;

             foreach ( $keys as $key ) {

                 $params[] = (string) $key;
             }
         }

         if ( $this->declared_modules ) {

             $parts[] = sprintf( 'module NOT IN ( %s )', \OWA\Core\Db::placeholders( count( $this->declared_modules ) ) );

             foreach ( array_keys( $this->declared_modules ) as $module ) {

                 $params[] = (string) $module;
             }

         } else {

             // Nothing has declared, so nothing is narrowed: load it all.
             $parts[] = '1 = 1';
         }

         $this->warnAboutUndeclaredModules();

         return implode( ' OR ', $parts );
     }

     /**
      * Keys that are eager for EVERY module, matched by name alone.
      *
      * is_active and schema_version mean the same thing wherever they appear,
      * and boot needs all of them -- getActiveModules() decides what loads by
      * scanning the settings array for is_active, so a module missing from that
      * scan simply does not load.
      *
      * Matched by name rather than per module because core cannot name the
      * modules: the directory-to-runtime-name mapping is lossy (see
      * Module::settingsRegistry()). `name IN (...)` needs no module names at all, and is
      * exactly right -- these are eager wherever they occur, including for a
      * third-party module core has never heard of.
      *
      * @return list<string>
      */
     public static function mechanicalSettingNames() {

         return array_keys( \OWA\Core\Module::mechanicalSettings() );
     }


     /**
      * Declare a setting: what it defaults to, whether boot needs it, and --
      * only if the UI should render it -- how to draw it.
      *
      * Registration is the catalogue. Every setting is declared, including the
      * ones only code ever writes; those simply carry no chrome, which is what
      * keeps them off the settings screens without a second list to maintain.
      * schema_version is the shape: boot cannot start without it, the UI must
      * never offer it, and both of those are said here rather than in a
      * denylist that fails open.
      *
      * Registering does NOT read the database. It records that the key MIGHT
      * have a stored value, and the read happens when someone asks for it --
      * unless boot already resolved it, in which case there is nothing left to
      * do and the key is never marked pending at all.
      *
      * @param string $module
      * @param string $key
      * @param Field  $args  default, autoload, and optional chrome
      * @return void
      */
     public function registerField( $module, $key, array $args = [] ) {

         $id = $module . '|' . $key;

         /*
          * A constant already governs this key, so it is static here whatever
          * the declaration says.
          *
          * Checked on the way IN as well as when the constant is applied,
          * because the two can happen in either order: constants are applied
          * during boot, but a module registering through
          * Module::registerSettingsField() does so when it loads, which is
          * after. Without this, that later registration would hand storability
          * back and the constant would stop being the last word.
          */
         /*
          * Carried across a later declaration. Constants are applied during
          * boot and a module registers when it loads, which is after -- so
          * without this, that registration would drop the constant and the
          * setting would stop being static.
          */
         $governing = $this->configFileConstantFor( $module, $key );

         if ( $governing ) {

             $args['constant'] = $governing;
         }

         $this->registry[ $id ] = $args;

         if ( array_key_exists( 'default', $args ) && ! isset( $this->default_config[ $module ][ $key ] ) ) {

             $this->default_config[ $module ][ $key ] = $args['default'];

             if ( ! $this->isLoaded( $module, $key ) ) {

                 $this->seedDefault( $module, $key, $args['default'] );
             }
         }

         /*
          * Only a STORABLE setting is ever looked up.
          *
          * The vast majority of registered settings are static: a code
          * constant with a default and no way to persist one, which will never
          * have a row no matter how long the install runs. Marking those
          * pending would mean going to the database to discover an absence
          * that is guaranteed by the declaration itself.
          *
          * Boot already resolved the eager set, so those are not pending
          * either. What is left -- storable, not eager -- is the only thing
          * the batch has to ask about.
          */
         if ( self::isStorable( $args ) && ! $this->isLoaded( $module, $key ) ) {

             $this->pending[ $id ] = true;
         }
     }

     /**
      * Record a fieldset: a group of settings that render together.
      *
      * Chrome only. Nothing here affects what is read from the database --
      * a fieldset listing a setting does not make it storable, and a fieldset
      * that lists a setting which is NOT storable is a page promising to save
      * something that cannot be saved. See fieldSetProblems().
      *
      * @param FieldSet $set
      * @return void
      */
     public function registerFieldSet( array $set ) {

         $this->fieldsets[ (string) $set['id'] ] = $set;
     }

     /**
      * Every registered fieldset, as id => declaration.
      *
      * @return array<string, FieldSet>
      */
     public function registeredFieldSets() {

         return $this->fieldsets;
     }

     /**
      * Stored values a declaration has orphaned.
      *
      * A declaration is the complete list of what a module stores. Two ways a
      * stored row can fall outside it, and BOTH mean the value is ignored:
      *
      *   - the key is not in the declaration at all;
      *   - the key is declared without `storable`, so it is never queried.
      *
      * Neither is visible otherwise. The row sits in the table, the setting
      * answers with its default, and nothing reports the disagreement.
      *
      * Only DECLARED modules are examined. A module with no settings.php has
      * all its rows loaded at boot and has made no claim to contradict.
      *
      * This QUERIES. It is for an operator asking what is wrong, not for a
      * request path.
      *
      * @return list<string> human-readable strings
      */
     public function declarationProblems() {

         return array_column( $this->ignoredRows(), 'problem' );
     }

     /**
      * declarationProblems() with the setting each names, for a caller that
      * says how to remove the row (cmd=instance-info, cmd=settings-unset).
      *
      * @return list<array{module: string, name: string, problem: string}>
      */
     public function ignoredRows() {

         if ( ! $this->declared_modules ) {

             return [];
         }

         $db = \OWA\Core\CoreAPI::dbSingleton();

         $entity = \OWA\Core\CoreAPI::entityFactory( 'base.setting' );

         $modules = array_map( 'strval', array_keys( $this->declared_modules ) );

         $rows = (array) $db->get_results( sprintf(
             "SELECT module, name FROM %s WHERE scope_type = 'install' AND module IN ( %s )",
             $entity->getTableName(), \OWA\Core\Db::placeholders( count( $modules ) ) ), $modules );

         $problems = [];

         foreach ( $rows as $row ) {

             $args = $this->registeredField( $row['module'], $row['name'] );

             if ( ! $args ) {

                 $problems[] = [ 'module' => (string) $row['module'], 'name' => (string) $row['name'], 'problem' => sprintf(
                     '%s stores %s but does not declare it, so the stored value is ignored',
                     $row['module'], $row['name'] ) ];

                 continue;
             }

             if ( ! self::isStorable( $args ) ) {

                 $problems[] = [ 'module' => (string) $row['module'], 'name' => (string) $row['name'], 'problem' => sprintf(
                     '%s stores %s but declares it static, so the stored value is ignored',
                     $row['module'], $row['name'] ) ];
             }
         }

         return $problems;
     }

     /**
      * Declarations that cannot work, as human-readable strings.
      *
      * Reported rather than thrown. A settings screen with one bad field
      * should render its other fields, and an install should not fail to boot
      * over a third-party module's typo -- but the mistake has to be visible,
      * because both of these fail silently otherwise: a fieldset naming a
      * setting nobody registered renders an empty row, and one naming a
      * setting that is not storable renders a form whose save does nothing.
      *
      * @return list<string>
      */
     public function fieldSetProblems() {

         $problems = [];

         foreach ( $this->fieldsets as $id => $set ) {

             $module = (string) ( $set['module'] ?? '' );

             foreach ( (array) ( $set['settings'] ?? [] ) as $key ) {

                 $args = $this->registeredField( $module, $key );

                 if ( ! $args ) {

                     $problems[] = sprintf(
                         'fieldset %s lists %s.%s, which no module registered', $id, $module, $key );

                     continue;
                 }

                 /*
                  * A setting a config-file constant supplies is not storable
                  * either, and listing one is not a mistake: it renders
                  * read-only, showing the value in force and naming the
                  * constant. Reporting it would be telling an operator to fix
                  * something that is working as intended.
                  */
                 if ( $this->configFileConstantFor( $module, $key ) ) {

                     continue;
                 }

                 if ( ! self::isStorable( $args ) ) {

                     $problems[] = sprintf(
                         'fieldset %s renders %s.%s, which is not storable: the form would save nothing',
                         $id, $module, $key );
                 }
             }
         }

         return $problems;
     }

     /**
      * Whether this setting may be stored install-wide.
      *
      * Only a declared one: storable, and with install among its scopes. A key
      * no module declared is refused, so the options form cannot store a name
      * a browser made up. Every module declares its settings, its mechanical
      * is_active and schema_version included (Module::mechanicalSettings()).
      *
      * @param  string $module
      * @param  string $key
      * @return bool
      */
     public function mayPersistInstallWide( $module, $key ) {

         /*
          * Checked BEFORE registration, because a constant makes a key static
          * whether or not anything declared it. The constant is the last pass
          * of boot and beats the stored value, so persisting one writes a row
          * that will never be read -- the same durable no-op that persisting a
          * static setting is, arrived at from the other direction.
          *
          * This is also the rule OptionsUpdate states for itself. Having it
          * here means a page that forgets to state it still cannot write one.
          */
         if ( $this->configFileConstantFor( $module, $key ) ) {

             return false;
         }

         if ( ! $this->isRegistered( $module, $key ) ) {

             return false;
         }

         $args = $this->registeredField( $module, $key );

         if ( ! self::isStorable( $args ) ) {

             return false;
         }

         return in_array( 'install', (array) $this->scopesFor( $module, $key ), true );
     }

     /**
      * The scopes a setting may be stored at, or null when nothing declared it.
      *
      * null is not "no scopes": nothing declared the setting, so nothing knows
      * its scopes. mayWriteAtScope() refuses it at every scope, as
      * persistSetting() refuses it install-wide.
      *
      * @param  string $module
      * @param  string $key
      * @return list<mixed>|null
      */
     public function scopesFor( $module, $key ) {

         if ( ! $this->isRegistered( $module, $key ) ) {

             return null;
         }

         $args = $this->registeredField( $module, $key );

         /*
          * Install-only unless the declaration says otherwise. A setting that
          * has not thought about the hierarchy should not silently acquire
          * per-Property overrides -- schema_version is the case that matters,
          * and it is why the default is the narrow one.
          */
         return array_values( (array) ( $args['scopes'] ?? [ 'install' ] ) );
     }

     /**
      * Whether this setting may be written at this scope: a declared one, at a
      * scope it declared. An undeclared setting is refused at every scope, as
      * persistSetting() refuses it install-wide: nothing declared a reader for
      * it, so a stored value could only be a name somebody made up.
      *
      * @param  string $module
      * @param  string $key
      * @param  string $scopeType
      * @return bool
      */
     public function mayWriteAtScope( $module, $key, $scopeType ) {

         $scopes = $this->scopesFor( $module, $key );

         if ( $scopes === null ) {

             return false;
         }

         return in_array( (string) $scopeType, $scopes, true );
     }

     /**
      * Whether a value for this setting can be persisted.
      *
      * ONE flag, said explicitly. It decides whether the code ever goes
      * looking for a stored value, which is too load-bearing to infer from
      * something else, such as the presence of a `type` key.
      *
      * Without it a setting is static: a code constant with a default, in the
      * catalogue so the UI layer knows it exists and refuses to write it, and
      * never queried however long the install runs. That is the vast majority
      * of them.
      *
      * `autoload` implies it. Declaring that boot must fetch a value only
      * means anything if a value can exist.
      *
      * @param  Field $args
      * @return bool
      */
     public static function isStorable( array $args ) {

         /*
          * A config-file constant makes the setting static, whatever it
          * declared. The constant is the last word on boot, so a stored value
          * could never be read -- and this is where that is said, once, rather
          * than by rewriting the declaration when the constant is applied.
          */
         if ( ! empty( $args['constant'] ) ) {

             return false;
         }

         return ! empty( $args['storable'] ) || ! empty( $args['autoload'] );
     }

     /**
      * Whatever was registered for a key, or an empty array.
      *
      * @param  string $module
      * @param  string $key
      * @return Field
      */
     public function registeredField( $module, $key ) {

         return $this->registry[ $module . '|' . $key ]
             ?? $this->mechanicalField( $module, $key )
             ?? [];
     }

     /**
      * Whether anything declared this key at all.
      *
      * Distinct from registeredField() being non-empty, and the distinction is
      * load-bearing: a setting can be declared with NOTHING -- static, no
      * default, no chrome -- which is exactly what a config-file-only setting
      * whose default is derived from the install's location looks like. Reading the empty
      * array as "not registered" would leave those unconstrained, and
      * persistSetting() would accept a stored db_class_dir.
      *
      * A module's mechanical keys count as declared whether or not it ships a
      * settings.php: see mechanicalField().
      *
      * @param  string $module
      * @param  string $key
      * @return bool
      */
     public function isRegistered( $module, $key ) {

         return isset( $this->registry[ $module . '|' . $key ] )
             || $this->mechanicalField( $module, $key ) !== null;
     }

     /**
      * A mechanical key (Module::mechanicalSettings(): is_active,
      * schema_version) of a module whose code is on disk, declared for it.
      *
      * These are OWA's own bookkeeping, written only by install, activate and
      * update, so a module author never declares them. A module that ships a
      * settings.php has them registered by Module::settingsRegistry(); this
      * covers one that does not, which has no settings of its own and no other
      * reason to ship the file. The module is identified by name: a name maps
      * to exactly one directory (Lib::moduleDirName()), so the directory is
      * checked rather than guessed back from. Nothing here sets a value: a
      * module is active only once something activates it.
      *
      * @param  string $module
      * @param  string $key
      * @return Field|null null for any other key, or a module not on disk
      */
     private function mechanicalField( $module, $key ) {

         $mechanical = \OWA\Core\Module::mechanicalSettings();

         if ( ! isset( $mechanical[ $key ] ) || (string) $module === '' ) {

             return null;
         }

         if ( ! is_dir( \OWA\Core\Env::moduleDir( (string) $module ) ) ) {

             return null;
         }

         return $mechanical[ $key ];
     }

     /**
      * Every registered key, as "module|key" => args.
      *
      * @return array<string, Field>
      */
     public function registeredFields() {

         return $this->registry;
     }

     /**
      * Whether this key has already been resolved against the database.
      *
      * @param  string $module
      * @param  string $key
      * @return bool
      */
     private function isLoaded( $module, $key ) {

         return isset( $this->loaded[ $module . '|' . $key ] );
     }

     /**
      * Resolve EVERY pending key at once, in one query.
      *
      * Registering a setting says "there might be a row for this". Asking the
      * database once per key would make registration expensive in proportion
      * to how many settings exist, nearly all of them never stored.
      *
      * Collectively it is one query, and it does not enumerate the keys: the
      * rows not already in hand ARE the answer, and there are only ever as many
      * as someone has actually stored. Every pending key is then marked
      * resolved, including the overwhelming majority that had no row, because
      * "nothing is stored" is an answer and recording it is what stops this
      * running again.
      *
      * The result: a request that only reads eager settings never runs this at
      * all, and one that reads any non-eager setting runs it exactly once.
      *
      * @return void
      */
     private function resolveAllPending() {

         if ( ! $this->pending || ! $this->store_ready || $this->resolving ) {

             return;
         }

         $this->resolving = true;

         /*
          * Kept, because only these keys may be APPLIED.
          *
          * The query below asks for the rows it does not already have, which
          * is cheaper than enumerating a hundred names -- but that means it
          * also brings back rows for keys nobody asked about: static ones, and
          * the config-file-only ones whose whole point is never to come from
          * the database. Applying what arrived rather than what was wanted would
          * make a static setting's stored value take effect whenever something
          * else happened to trigger the batch.
          */
         $wanted = $this->pending;

         foreach ( array_keys( $this->pending ) as $id ) {

             $this->loaded[ $id ] = true;
         }

         $this->pending = [];

         $db = \OWA\Core\CoreAPI::dbSingleton();

         $entity = \OWA\Core\CoreAPI::entityFactory( 'base.setting' );

         $rows = (array) $db->get_results( sprintf(
             "SELECT module, name, value FROM %s WHERE scope_type = 'install'",
             $entity->getTableName() ) );

         $stored = [];

         foreach ( $rows as $row ) {

             $id = $row['module'] . '|' . $row['name'];

             /*
              * Rows boot already applied are skipped rather than re-applied:
              * load() ran its two filters over them, and re-applying the raw
              * value here would put back a config-file-only setting that was
              * deliberately dropped.
              */
             if ( isset( $this->loaded_at_boot[ $id ] ) || ! isset( $wanted[ $id ] ) ) {

                 continue;
             }

             $stored[ $row['module'] ][ $row['name'] ] =
                 unserialize( (string) $row['value'], [ 'allowed_classes' => false ] );
         }

         /*
          * No config-file-only strip here, and no constant strip either. Both
          * are redundant on this path: only keys that were PENDING are
          * applied, a config-file-only setting is declared static so is never
          * pending, and a constant-governed key is made static the moment the
          * constant is applied.
          *
          * The strip stays in load(), which is not redundant -- see there.
          */

         foreach ( $stored as $module => $values ) {

             foreach ( $values as $key => $value ) {

                 $this->set( $module, $key, $value );
             }
         }

         $this->resolving = false;
     }

     /**
      * Remove a stored install setting, so the key falls back to its code
      * default.
      *
      * persistSetting() cannot express this. Writing '' or false STORES that
      * value -- a row holding an empty string is not the same as no row, and
      * the caller who meant "unset this" gets a setting that overrides the
      * default with emptiness forever.
      *
      * The row goes on the next save().
      *
      * @param  string $module
      * @param  string $key
      * @return void
      */
     public function removeSetting( $module, $key ) {

         $this->dropStoredRow( $module, $key );

         /*
          * And out of the live array, or this request keeps answering with the
          * value it just removed.
          */
         if ( array_key_exists( $module, $this->default_config )
              && array_key_exists( $key, $this->default_config[ $module ] ) ) {

             $this->set( $module, $key, $this->default_config[ $module ][ $key ] );

         } else {

             $values = $this->config ? $this->config->get('settings') : $this->default_config;

             unset( $values[ $module ][ $key ] );

             if ( $this->config ) {
                 $this->config->set( 'settings', $values );
             } else {
                 $this->default_config = $values;
             }
         }

         $this->markDirty();
     }

     /**
      * Drop the stored copy of a key, so the next save() deletes its row.
      *
      * Whether there is a row is not known here: a setting read on demand
      * came from a row without passing through db_settings, and one not yet
      * read may have a row nobody asked for. The delete costs one statement
      * when there is none.
      *
      * @param  string $module
      * @param  string $key
      * @return void
      */
     private function dropStoredRow( $module, $key ) {

         unset( $this->db_settings[ $module ][ $key ] );

         $this->removed[ $module . '|' . $key ] = true;

         $this->markDirty();
     }

     /**
      * Settings that cannot hold a stored value, DERIVED from the registry.
      *
      * A setting is here because its module declared it without `storable`, or
      * because a config-file constant governs it. Nothing to update when a
      * setting is added -- the declaration is the source.
      *
      * @return array<string, array<string, bool>> module => key => true
      */
     public static function staticSettings() {

         $c = \OWA\Core\CoreAPI::configSingleton();

         $out = [];

         foreach ( $c->registeredFields() as $id => $args ) {

             if ( self::isStorable( (array) $args ) ) {

                 continue;
             }

             list( $module, $key ) = explode( '|', $id, 2 );

             $out[ $module ][ $key ] = true;
         }

         return $out;
     }


     /**
      * Form-denylisted settings that ARE legitimate database state. Listed
      * separately so the two reasons for denylisting stay distinguishable.
      *
      * @return array<string, array<string, bool>>
      */
     public static function databaseStateSettings() {

         return [
             'base' => [
                 'configuration_id' => true,
                 'schema_version'   => true,
                 'install_complete' => true,
                 'is_active'        => true,
             ],
         ];
     }

     /**
      * Drop database values for settings a config-file constant supplied.
      *
      * Instance method, not static, because the ledger is per-boot: it records
      * what THIS process's owa-config.php actually defined. An installation that
      * defines nothing strips nothing and is completely unaffected.
      *
      * @param mixed $db_settings
      * @return mixed
      */
     public function stripSettingsSuppliedByConstants( $db_settings ) {

         if ( ! is_array( $db_settings ) ) {
             return $db_settings;
         }

         foreach ( $this->configConstants() as $module => $keys ) {

             if ( ! isset( $db_settings[ $module ] ) || ! is_array( $db_settings[ $module ] ) ) {
                 continue;
             }

             foreach ( array_keys( $keys ) as $key ) {

                 if ( array_key_exists( $key, $db_settings[ $module ] ) ) {

                     \OWA\Core\CoreAPI::debug( sprintf(
                         'Ignoring stored %s.%s: supplied by a config file constant.',
                         $module, $key ) );

                     unset( $db_settings[ $module ][ $key ] );
                 }
             }
         }

         return $db_settings;
     }


     /**
      * Is a stored value equivalent to the code default, such that dropping it
      * changes nothing?
      *
      * Dropping a key is safe by construction: get() then returns the default.
      * The only question is whether the stored value MEANS the same thing.
      *
      * Cross-type comparison has to be loose, because the settings form submits
      * everything as strings while the defaults are typed. Real data looks like
      * '1' vs true, or NULL vs '' -- semantically identical, never === equal.
      * A strict test therefore matches nothing at all on a real install.
      *
      * PHP 8 already removed the historic hazards here: 'abc' == 0, '0' == ''
      * and 0 == '' are all false now. The one remaining trap is two NUMERIC
      * STRINGS in different notation ('1e2' == '100'), so string-to-string
      * comparison is required to be exact; loose equality applies only across
      * differing types.
      *
      * @param  mixed $stored
      * @param  mixed $default
      * @return bool
      */
     private static function isEquivalentToDefault( $stored, $default ) {

         if ( is_string( $stored ) && is_string( $default ) ) {
             return $stored === $default;
         }

         return $stored == $default;
     }

     /**
      * Replaces all values of a particular module's configuration
      * @todo: search to see where else this is used. If unused then make it for use in persist only.
      *
      * @param  string       $module
      * @param  array<mixed> $values key => value
      * @param  bool         $persist
      * @return void
      */
     private function replace($module, $values, $persist = false) {

         if ($persist) {
             $this->db_settings[$module] = $values;
             return;
         }

         $settings = $this->config->get('settings');

         $settings[$module] = $values;

         $this->config->set('settings', $settings);
     }

     /**
      * @param string|null $public_url  the URL OWA is served from; null reads OWA_PUBLIC_URL
      * @return void
      */
     public function setMailerDomain( $public_url = null ) {

         // Only a fallback. This runs from the constructor, BEFORE load() merges
         // the stored settings in, so overwriting unconditionally would clobber
         // an address set by the config file or by an operator editing the
         // defaults -- and the auto-computed value is 'owa@' . SERVER_NAME,
         // which an authenticating relay rejects as an envelope sender the
         // account does not own ("553 Sender address rejected"). A stored value
         // still wins either way; this is about the two earlier layers.
         if ( $this->get( 'base', 'mailer-from' ) ) {

             return;
         }

         // The host OWA is served from, by its configured public URL: the same
         // in every request and in CLI and cron, where SERVER_NAME is unset.
         // SERVER_NAME, which the web server sets per virtual host, only when
         // there is no public URL; 'localhost' when there is neither.
         if ( $public_url === null ) {

             $public_url = defined( 'OWA_PUBLIC_URL' ) ? (string) OWA_PUBLIC_URL : '';
         }

         $mailer_domain = (string) ( parse_url( (string) $public_url, PHP_URL_HOST ) ?: '' );

         if ( $mailer_domain === '' ) {

             $mailer_domain = ! empty( $_SERVER['SERVER_NAME'] ) ? (string) $_SERVER['SERVER_NAME'] : 'localhost';
         }

         // A dotless domain (e.g. bare 'localhost', or an internal hostname)
         // yields 'owa@localhost', which PHPMailer rejects as an invalid From.
         // Append '.localdomain' so the default is a valid, deliverable address
         // out of the box rather than relying on owa_mailer to repair it at send
         // time. owa_mailer::repairFromAddress applies the same rule as a
         // backstop for any persisted override.
         if ( strpos( $mailer_domain, '.' ) === false ) {

             $mailer_domain .= '.localdomain';
         }

         $this->set( 'base', 'mailer-from', 'owa@' . $mailer_domain );
     }


     /**
      * Base's defaults: what modules/Base/settings.php declares, plus two that
      * are facts rather than declarations.
      *
      *   is_active    Base is always active. getActiveModules() finds it by
      *                this when no stored row is read (a static-config boot),
      *                and no module's is_active is declared with a default.
      *   config_file  where this installation lives: owa-config.php in the
      *                OWA directory.
      *
      * @return array{base: array<string, mixed>}
      */
     public static function baseDefaults() {

         $decl = include \OWA\Core\Env::modulesDir() . 'Base' . DIRECTORY_SEPARATOR . 'settings.php';

         $defaults = [];

         foreach ( (array) ( $decl['settings'] ?? [] ) as $key => $args ) {

             if ( array_key_exists( 'default', (array) $args ) ) {

                 $defaults[ $key ] = $args['default'];
             }
         }

         $defaults['is_active']   = true;
         $defaults['config_file'] = \OWA\Core\Env::root() . '/owa-config.php';

         return [ 'base' => $defaults ];
     }

     /**
      * sets the basic path settings in the config object like "public_path" / "images_url" ...
      * @return void
      */
     private function setupPaths() {

        // there is some plugin use case where this is needed i think. if not get rid of it.
        if (!defined('OWA_PUBLIC_URL')) {
            define('OWA_PUBLIC_URL', '');
        }

        //set public path if not defined in config file
        $public_path = $this->get('base', 'public_path');

        if (empty($public_path)) {
            $public_path = \OWA\Core\Env::root() . '/public/';
            $this->set('base','public_path', $public_path);
        }

        // The public URL (OWA_PUBLIC_URL), ending in one slash; '' stays ''.
        $public_url = self::withSlash( (string) $this->get( 'base', 'public_url' ) );
        $this->set( 'base', 'public_url', $public_url );

        // set various paths
        $main_url = $public_url.'index.php';
        $this->set('base','main_url', $main_url);
        $this->set('base','main_absolute_url', $main_url);
        $modules_url = $public_url.'modules/';
        $this->set('base','modules_url', $modules_url);
        // Built, web-facing static assets (the webpack products AND every server-side
        // image emitted via makeImageLink) live in a dedicated public/ tree, physically
        // separated from the source they are built from so the deny-all .htaccess can
        // allow public/** wholesale without exposing PHP source, templates, or config.
        // setJs()/setCss() and makeImageLink() (assetsUrl()) all resolve
        // here, NOT modules_url, which serves nothing to the browser. The tracker
        // family lives here too, under public/base/dist/; embeds hardcoding
        // modules/base/dist/owa.tracker.js are 301'd here, and the tracker pins its
        // own chunk publicPath to owa_baseUrl + 'public/base/dist/' so the async
        // chunks resolve through the redirect (see .htaccess and
        // src/tracker/tracker-dom.js).
        //
        // OWA_ASSETS_URL serves the same tree from elsewhere (a CDN), and
        // OWA_TRACKING_URL is where log.php is reached: assetsUrl() and
        // trackingUrl(), derived from the public URL when they are not set.
        $this->set('base','rest_api_url',$public_url.'api/index.php');

        // Fill these only when nothing has already named a path.
        //
        // Both are config-file-only, so the config file is the ONE place they may be
        // set, and loadConfigFile() runs before this method: setting them
        // unconditionally here would discard whatever the file said.
        //
        // Their declared default is '' (modules/Base/settings.php), so empty means
        // nobody set it.
        if ( ! $this->get( 'base', 'error_log_file' ) ) {

            $this->set(
                'base',
                'error_log_file',
                $this->get( 'base', 'data_dir' ) . 'logs/' . \OWA\Core\PrivateFiles::name( 'errors', '.txt' )
            );
        }

        // The file queue's own directory, which only the drain writes: the
        // web server writes its inbox, in logs/ (TrackerIngest::inboxDir()).
        if ( ! $this->get( 'base', 'async_log_dir' ) ) {

            $this->set( 'base', 'async_log_dir', $this->get( 'base', 'data_dir' ) . 'queue/' );
        }

        \OWA\Core\CoreAPI::debug('check for http host');
        // Set cookie domain
        if (!empty($_SERVER['HTTP_HOST'])) {

            $this->setCookieDomain();
        }
     }

     /**
      * Where log.php is reached: OWA_TRACKING_URL, else the public URL.
      *
      * Derived when read, never stored, so it follows a public_url set after
      * boot (the installer sets one).
      *
      * @return string ending in a slash
      */
     public function trackingUrl() {

         return self::withSlash( (string) $this->get( 'base', 'tracking_url' ) )
             ?: self::withSlash( (string) $this->get( 'base', 'public_url' ) );
     }

     /**
      * Where public/ is served from: OWA_ASSETS_URL, else the public URL's
      * public/. Derived when read, like trackingUrl().
      *
      * @return string ending in a slash
      */
     public function assetsUrl() {

         return self::withSlash( (string) $this->get( 'base', 'assets_url' ) )
             ?: self::withSlash( (string) $this->get( 'base', 'public_url' ) ) . 'public/';
     }

     /**
      * A URL ending in exactly one slash; '' stays ''.
      *
      * @param string $url
      * @return string
      */
     private static function withSlash( $url ) {

         return $url === '' ? '' : rtrim( $url, '/' ) . '/';
     }

     /**
      * Writes the config file based on the default config file - but with the given database credentials
      *
      * @param array<string, string> $config_values with the database setting keys
      * @return bool true when it wrote the file; false when one was already
      *              there, which it leaves as it is
      */
     public function createConfigFile($config_values) {

         /*
          * The same setting the loader reads, so the installer cannot write one file
          * while isConfigFilePresent() and loadConfigFile() read another.
          */
         $file = $this->get('base', 'config_file');

         if (file_exists($file)) {
             \OWA\Core\CoreAPI::error("Your config file already exists. If you need to change your configuration, edit that file at: ".$file);
             require_once($file);
            return false;
         }

         if (!file_exists(\OWA\Core\Env::root() . '/owa-config-dist.php')) {
             $errorMsg = "We can't find the configuration file template. Are you sure you installed OWA's files correctly? Exiting.";
             \OWA\Core\CoreAPI::error($errorMsg);
             throw new \Exception($errorMsg);
         }

         $configFileTemplate = file(\OWA\Core\Env::root() . '/owa-config-dist.php');
         \OWA\Core\CoreAPI::debug('found sample config file.');

         $handle = fopen($file, 'w');

        foreach ($configFileTemplate as $line_num => $line) {
            switch (substr($line,0,20)) {
                case "define('OWA_DB_TYPE'":
                    fwrite($handle, str_replace("yourdbtypegoeshere", addcslashes( $config_values['db_type'], "\\'" ), $line));
                    break;
                case "define('OWA_DB_NAME'":
                    fwrite($handle, str_replace("yourdbnamegoeshere", addcslashes( $config_values['db_name'], "\\'" ), $line));
                    break;
                case "define('OWA_DB_USER'":
                    fwrite($handle, str_replace("yourdbusergoeshere", addcslashes( $config_values['db_user'], "\\'" ), $line));
                    break;
                case "define('OWA_DB_PASSW":
                    fwrite($handle, str_replace("yourdbpasswordgoeshere", addcslashes( $config_values['db_password'], "\\'" ), $line));
                    break;
                case "define('OWA_DB_HOST'":
                    fwrite($handle, str_replace("yourdbhostgoeshere", addcslashes( $config_values['db_host'], "\\'" ), $line));
                    break;
                case "define('OWA_DB_PORT'":
                    fwrite($handle, str_replace("3306", addcslashes( $config_values['db_port'], "\\'" ), $line));
                    break;
                case "define('OWA_PUBLIC_U":
                    fwrite($handle, str_replace("http://domain/path/to/owa/", addcslashes( $config_values['public_url'], "\\'" ), $line));
                    break;
                case "define('OWA_NONCE_KE":
                    fwrite($handle, str_replace("yournoncekeygoeshere", \OWA\Core\CoreAPI::secureRandomString(64), $line));
                    break;
                case "define('OWA_NONCE_SA":
                    fwrite($handle, str_replace("yournoncesaltgoeshere", \OWA\Core\CoreAPI::secureRandomString(64), $line));
                    break;
                case "define('OWA_AUTH_KEY":
                    fwrite($handle, str_replace("yourauthkeygoeshere", \OWA\Core\CoreAPI::secureRandomString(64), $line));
                    break;
                case "define('OWA_AUTH_SAL":
                    fwrite($handle, str_replace("yourauthsaltgoeshere", \OWA\Core\CoreAPI::secureRandomString(64), $line));
                    break;
                case "define('OWA_SECRET',":
                    fwrite($handle, str_replace("yoursecretgoeshere", \OWA\Core\CoreAPI::secureRandomString(64), $line));
                    break;
                default:
                    fwrite($handle, $line);
            }
        }

        fclose($handle);
        chmod($file, 0750);
        \OWA\Core\CoreAPI::debug('Config file created');

        /*
         * Evict any compiled copy. A worker that included an earlier file at
         * this path (a re-install after the config was removed) keeps running
         * that copy until OPcache next checks the timestamp -- two seconds by
         * default -- so the redirect after this could connect to the old
         * database. The cache is shared by the pool, so one call covers every
         * worker.
         */
        if ( function_exists( 'opcache_invalidate' ) ) {

            opcache_invalidate( $file, true );
        }

        /*
         * The file is NOT loaded here.
         *
         * Its constants are already defined in this request -- InstallConfig defines
         * the database ones from the submitted form so it can test the connection
         * before writing anything, and install.php defines the error handler and cache
         * ones. define() on an existing constant keeps the first value and emits a
         * warning, which would be printed ahead of the redirect below on any host with
         * display_errors on.
         *
         * Nothing needs it loaded. The only caller redirects immediately
         * (InstallConfig::action), and a redirect is a new request that reads the file
         * from scratch with nothing predefined -- once the compiled copy above is gone.
         */
        return true;

    }

    /**
     * Put a module's stored settings back to their defaults.
     *
     * Every install-scope row the module holds is deleted, autoloaded or
     * not, but for its database state: the mechanical settings
     * (Module::mechanicalSettings()) -- dropping is_active would deactivate
     * the module, and dropping schema_version would re-run its updates --
     * Base's install flag, and every setting the module declares `internal`,
     * such as base.tracker_build. Property and Profile rows are not touched.
     *
     * A module with no stored schema version is not installed, and is refused
     * rather than given a settings row of its own.
     *
     * @param  string $module
     * @return bool
     */
    public function reset($module) {

        if ( ! $module ) {

            return false;
        }

        $schema_version = $this->get( $module, 'schema_version' );

        if ( $schema_version === null || $schema_version === '' || $schema_version === false ) {

            return false;
        }

        $defaults = [ 'schema_version' => $schema_version ];

        if ( $module === 'base' ) {

            $defaults['install_complete'] = true;

        } else {

            $is_active = $this->get( $module, 'is_active' );

            if ( $is_active !== null ) {

                $defaults['is_active'] = $is_active;
            }
        }

        $fields = \OWA\Core\Module::settingsRegistry()['fields'];

        $current = isset( $this->db_settings[ $module ] ) && is_array( $this->db_settings[ $module ] )
            ? $this->db_settings[ $module ] : [];

        $keep = $defaults;

        foreach ( $fields as $id => $args ) {

            list( $field_module, $key ) = explode( '|', $id, 2 );

            if ( $field_module !== $module || empty( $args['internal'] ) ) {

                continue;
            }

            $keep[ $key ] = true;

            if ( array_key_exists( $key, $current ) ) {

                $defaults[ $key ] = $current[ $key ];
            }
        }

        $this->replace( $module, $defaults, true );

        if ( ! $this->legacyBlobIsAuthoritative() && ! $this->deleteInstallSettingsExcept( $module, array_keys( $keep ) ) ) {

            return false;
        }

        return $this->save();
    }

    /**
     * Delete a module's install-scope rows, but for the named keys.
     *
     * save() prunes only the rows boot reads, so a setting fetched on demand
     * would otherwise outlive a reset.
     *
     * @param  string        $module
     * @param  array<string> $keep
     * @return bool
     */
    protected function deleteInstallSettingsExcept( $module, array $keep ) {

        $db = \OWA\Core\CoreAPI::dbSingleton();

        $entity = \OWA\Core\CoreAPI::entityFactory( 'base.setting' );

        $errors = $db->queryErrorCount();

        $rows = (array) $db->get_results(
            sprintf( "SELECT name FROM %s WHERE scope_type = 'install' AND module = ?", $entity->getTableName() ),
            [ (string) $module ] );

        if ( $db->queryErrorCount() !== $errors ) {

            return false;
        }

        $status = true;

        foreach ( $rows as $row ) {

            $key = (string) ( $row['name'] ?? '' );

            if ( $key === '' || in_array( $key, $keep, true ) ) {

                continue;
            }

            if ( ! $this->deleteInstallSetting( $module, $key ) ) {

                $status = false;
            }
        }

        return $status;
    }

    /**
     * Sets base.cookie_domain, the domain of the cookies OWA's server sets
     * (sign-in, report state): $domain, or the request's host, as given --
     * a www. host keeps its www. Not set for a name with no dot, such as
     * localhost, which a browser refuses as a cookie domain.
     *
     * @param mixed $domain
     * @return void
     */
    public function setCookieDomain ($domain = '') {

        if ( ! $domain ) {
            $domain = $_SERVER['HTTP_HOST'];
        }

        // strip port, add leading period etc.
        $domain = \OWA\Core\Lib::sanitizeCookieDomain($domain);

        // Two dots: the leading one sanitizeCookieDomain() adds, and one in the name.
        if ( substr_count( $domain, '.' ) >= 2 ) {

            $this->set('base','cookie_domain', $domain);
            \OWA\Core\CoreAPI::debug("Setting cookie domain to $domain");
         } else {
             \OWA\Core\CoreAPI::debug("Not setting cookie domain as $domain is not a FQDN.");
         }
     }

    /**
     * Flag unsaved settings, and arrange for them to be written while the
     * database is still reachable.
     *
     * PHP runs shutdown functions BEFORE object destructors, so saving from
     * __destruct races the database handle's own teardown. When the handle is
     * destroyed first the save throws "mysqli object is already closed": the
     * setting is silently lost, and because the Error is uncaught in a
     * destructor it also turns a CLI command that did its job into exit
     * status 255. Registering here avoids both, and costs one callback per
     * process that actually changes a setting.
     *
     * @return void
     */
    protected function markDirty() {

        $this->is_dirty = true;

        if (!$this->shutdown_registered) {

            $this->shutdown_registered = true;
            register_shutdown_function([$this, 'saveIfDirty']);
        }
    }

    /**
     * Write unsaved settings, if there are any.
     *
     * Runs during shutdown, from a registered function and again from the
     * destructor, so it must not be able to take the process down. There is no
     * caller left to hand a failure to, and an uncaught Throwable here would
     * change the exit status of a process that had already done its work. A save
     * can legitimately fail at this point: an installation with no config file
     * has no auth key to hash a cache entry with, and a process that is shutting
     * down because the database went away has nothing to write to.
     *
     * The failure is logged rather than swallowed, because a lost setting is
     * worth a line in the log even when nothing can be done about it.
     *
     * @return void
     */
    public function saveIfDirty() {

        if (!$this->is_dirty) {
            return;
        }

        try {
            $this->save();
        } catch (\Throwable $e) {
            error_log('OWA: could not save settings during shutdown: ' . $e->getMessage());
        }
    }

    public function __destruct() {

        // Fallback only: saveIfDirty() has normally already run as a shutdown
        // function, while the database was still reachable.
        $this->saveIfDirty();
    }

    /**
     * Adds a capability to a role, creating the role if it does
     * not already exist.
     *
     * For a module's code. owa-config.php uses OWA_ROLE_CAPABILITIES
     * (applyRoleCapabilities()).
     *
     * @param string               $role       role name.
     * @param string|array<string> $capability capability name, or several.
     * @return void
     */
    public function addCapabilityToRole( $role, $capability ) {

        $caps = $this->get('base', 'capabilities');

        // check to make sure role exists
        if ( ! isset( $caps[ $role ] ) || ! is_array( $caps[ $role ] ) ) {
            $caps[ $role ] = [];
        }

        //add capability to role
        if ( is_array( $capability ) ) {
            //merge new values
            $caps[ $role ] = array_merge($caps[ $role ], $capability);
        } else {
            $caps[ $role ][] = $capability;
        }

        // unique the array
        $caps[ $role ] = array_unique( $caps[ $role ] );
        // set new values

        $this->set('base', 'capabilities', $caps);
    }

}
