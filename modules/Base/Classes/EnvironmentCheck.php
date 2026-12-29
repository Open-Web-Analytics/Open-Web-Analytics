<?php
namespace OWA\Module\Base\Classes;

/**
 * What this server has to provide before OWA can run.
 *
 * Extracted from InstallCheckEnv so the installer and `cmd=instance-info` ask
 * the same questions. They were the same questions in two places for about ten
 * minutes, which is how long it takes for the two to start disagreeing about
 * what "supported" means -- and the disagreement is invisible, because nobody
 * runs the installer on a working instance or the diagnostic on a fresh one.
 *
 * Each check answers a name, what was found, whether that passes, and what to
 * do about it. The remedy travels with the check rather than being looked up by
 * the caller: a check that cannot say how to fix itself is a check that gets
 * reported as "failed" and no more.
 *
 * The requirements themselves -- the PHP floor, the extensions, the 64-bit
 * build -- are in Core\Requirements; this class checks this server against
 * them.
 *
 * @phpstan-type Check array{name: string, value: string, passed: bool, msg: string, requires: string}
 */
class EnvironmentCheck {

    /**
     * The check for one of Core\Requirements::PHP_EXTENSIONS.
     *
     * @param string $extension
     * @param bool   $loaded
     * @return Check
     */
    public static function extension( $extension, $loaded ) {

        return self::check(
            sprintf( \OWA\Core\CoreAPI::t( 'PHP extension: %s' ), $extension ),
            $loaded ? \OWA\Core\CoreAPI::t( 'loaded' ) : \OWA\Core\CoreAPI::t( 'missing' ),
            $loaded,
            sprintf( \OWA\Core\CoreAPI::t( '%1$s Install the %2$s extension and restart PHP.' ),
                \OWA\Core\Strings::translate( \OWA\Core\Requirements::PHP_EXTENSIONS[ $extension ] ?? '' ), $extension ),
            sprintf( '`%s` is loaded.', $extension ) );
    }

    /**
     * A path as a check shows it: in full for cmd=instance-info and System
     * Health, relative to OWA's directory for the web installer, which anyone
     * can open before OWA is installed.
     *
     * @param  string $path
     * @param  bool   $relative
     * @return string
     */
    private static function shown( $path, $relative ) {

        $path = (string) $path;

        if ( ! $relative ) {

            return $path;
        }

        $root = rtrim( (string) \OWA\Core\Env::root(), '/' ) . '/';

        return strpos( $path, $root ) === 0 ? substr( $path, strlen( $root ) ) : basename( rtrim( $path, '/' ) ) . ( substr( $path, -1 ) === '/' ? '/' : '' );
    }

    /**
     * Every environment check, in report order.
     *
     * @param string $config_file  path to owa-config.php
     * @param bool   $relative    paths relative to OWA's directory (the web installer)
     * @return list<Check>
     */
    public static function all( $config_file, $relative = false ) {

        $checks = [];

        $checks[] = self::check(
            \OWA\Core\CoreAPI::t( 'PHP version' ),
            phpversion(),
            version_compare( phpversion(), \OWA\Core\Requirements::PHP_MIN, '>=' ),
            sprintf( \OWA\Core\CoreAPI::t( 'OWA needs PHP %s or newer. Ask your host to upgrade, or point '
                   . 'this virtual host at a newer PHP.' ), \OWA\Core\Requirements::PHP_MIN ),
            sprintf( 'PHP is %s or later.', \OWA\Core\Requirements::PHP_MIN ) );

        $checks[] = self::integerSize( PHP_INT_SIZE );

        $checks[] = self::databaseDriver(
            extension_loaded( 'pdo_mysql' ),
            extension_loaded( 'mysqli' ),
            function_exists( 'mysqli_stmt_get_result' ),
            defined( 'OWA_DB_TYPE' ) ? (string) OWA_DB_TYPE : 'mysql' );

        foreach ( array_keys( \OWA\Core\Requirements::PHP_EXTENSIONS ) as $extension ) {

            $checks[] = self::extension( $extension, extension_loaded( $extension ) );
        }

        /*
         * Where OWA writes: the data directory (OWA_DATA_DIR, else owa-data/)
         * and its logs/. The data directory itself need only exist: what
         * writes directly under it (geoip-update-db) checks
         * for itself.
         */
        $data = \OWA\Core\Env::dataDir();

        $checks[] = self::check(
            \OWA\Core\CoreAPI::t( 'Data directory' ),
            sprintf( '%s (%s)', self::shown( $data, $relative ), is_dir( $data ) ? ( is_writable( $data ) ? \OWA\Core\CoreAPI::t( 'writable' ) : \OWA\Core\CoreAPI::t( 'not writable' ) ) : \OWA\Core\CoreAPI::t( 'missing' ) ),
            is_dir( $data ),
            sprintf( \OWA\Core\CoreAPI::t( 'Create %s, or set OWA_DATA_DIR in owa-config.php to a directory that exists.' ), self::shown( $data, $relative ) ),
            'The data directory exists: `owa-data/` in the OWA directory, or `OWA_DATA_DIR`.' );

        foreach ( [
            \OWA\Core\CoreAPI::t( 'Log directory' )   => [ $data . 'logs/', '`logs/` in the data directory is writable.' ],
        ] as $label => list( $path, $requires ) ) {

            $checks[] = self::check(
                $label,
                sprintf( '%s (%s)', self::shown( $path, $relative ), is_writable( $path ) ? \OWA\Core\CoreAPI::t( 'writable' ) : \OWA\Core\CoreAPI::t( 'not writable' ) ),
                is_writable( $path ),
                sprintf( \OWA\Core\CoreAPI::t( 'Make %s writable by the user your web server runs as.' ), self::shown( $path, $relative ) ),
                $requires );
        }

        /*
         * Whether the config file can be WRITTEN, checked before the database form is
         * filled in rather than failing on a file handle afterwards. An existing file
         * is fine: that path skips the form entirely.
         */
        $config_dir = dirname( $config_file );

        $config_ok = file_exists( $config_file )
            ? is_readable( $config_file )
            : is_writable( $config_dir );

        $checks[] = self::check(
            \OWA\Core\CoreAPI::t( 'Configuration file' ),
            file_exists( $config_file )
                ? ( is_readable( $config_file ) ? \OWA\Core\CoreAPI::t( 'present' ) : \OWA\Core\CoreAPI::t( 'present, not readable' ) )
                : ( is_writable( $config_dir ) ? \OWA\Core\CoreAPI::t( 'can be created' ) : \OWA\Core\CoreAPI::t( 'cannot be created' ) ),
            $config_ok,
            file_exists( $config_file )
                ? sprintf( \OWA\Core\CoreAPI::t( 'Make %s readable by the user your web server runs as.' ), self::shown( $config_file, $relative ) )
                : sprintf( \OWA\Core\CoreAPI::t( 'Make %s writable so the installer can create owa-config.php, or '
                         . 'copy owa-config-dist.php to owa-config.php yourself and fill it in.' ),
                           $relative ? \OWA\Core\CoreAPI::t( 'the directory owa-config.php goes in' ) : $config_dir ),
            '`owa-config.php` exists and is readable, or its directory is writable.' );

        // The two directories a source checkout does not come with.
        $checks[] = self::check(
            \OWA\Core\CoreAPI::t( 'Dependencies' ),
            is_dir( \OWA\Core\Env::vendorDir() ) ? \OWA\Core\CoreAPI::t( 'installed' ) : \OWA\Core\CoreAPI::t( 'missing' ),
            is_dir( \OWA\Core\Env::vendorDir() ),
            \OWA\Core\CoreAPI::t( "Run 'composer setup' in the top level OWA directory." ),
            '`vendor/` exists.' );

        if ( is_dir( \OWA\Core\Env::vendorDir() ) ) {

            $checks[] = self::awsSdk( self::missingAwsServices() );
        }

        $built = \OWA\Core\Template::assetsAreBuilt();

        $checks[] = self::check(
            \OWA\Core\CoreAPI::t( 'Built assets' ),
            $built ? \OWA\Core\CoreAPI::t( 'built' ) : \OWA\Core\CoreAPI::t( 'missing' ),
            $built,
            \OWA\Core\CoreAPI::t( "Run 'composer setup' in the top level OWA directory." ),
            'The JavaScript and CSS have been built.' );

        return $checks;
    }

    /**
     * The AWS SDK services OWA uses that vendor/ lacks (Requirements::AWS_SDK_SERVICES),
     * each by its client class.
     *
     * @return list<string>
     */
    public static function missingAwsServices() {

        return array_values( array_filter( \OWA\Core\Requirements::AWS_SDK_SERVICES,
            static fn ( $service ) => ! class_exists( sprintf( '\\Aws\\%1$s\\%1$sClient', $service ) ) ) );
    }

    /**
     * Whether the AWS SDK has every service OWA uses. A checkout updated by
     * git pull lacks one composer.json started keeping until the SDK is
     * reinstalled, which composer setup does.
     *
     * @param list<string> $missing missingAwsServices()
     * @return Check
     */
    public static function awsSdk( array $missing ) {

        return self::check(
            \OWA\Core\CoreAPI::t( 'AWS SDK' ),
            $missing ? sprintf( \OWA\Core\CoreAPI::t( 'missing %s' ), implode( ', ', $missing ) ) : \OWA\Core\CoreAPI::t( 'complete' ),
            ! $missing,
            \OWA\Core\CoreAPI::t( "Run 'composer setup' in the top level OWA directory, or 'composer reinstall aws/aws-sdk-php' and then 'composer dump-autoload'." ),
            'The AWS SDK has the services OWA uses.' );
    }

    /**
     * PHP built with 64-bit integers. Ids are 64-bit values built with shifts
     * (Core\Lib::wideStringGuid), which a 32-bit build truncates.
     *
     * @param int $int_size  PHP_INT_SIZE
     * @return Check
     */
    public static function integerSize( $int_size ) {

        return self::check(
            \OWA\Core\CoreAPI::t( '64-bit PHP' ),
            sprintf( \OWA\Core\CoreAPI::t( '%d-bit' ), (int) $int_size * 8 ),
            (int) $int_size === \OWA\Core\Requirements::PHP_INT_SIZE,
            \OWA\Core\CoreAPI::t( 'OWA needs a 64-bit build of PHP. Install a 64-bit PHP and point this virtual host at it.' ),
            'PHP is a 64-bit build.' );
    }

    /**
     * A database driver that can load for the configured OWA_DB_TYPE.
     *
     * The default type, mysql, uses pdo_mysql where it is loaded and mysqli
     * otherwise (CoreAPI::resolveDbDriver). The mysqli driver reads prepared
     * statements with mysqli_stmt_get_result(), which exists only when mysqli
     * is built on mysqlnd.
     *
     * @param bool   $pdo_mysql  pdo_mysql is loaded
     * @param bool   $mysqli     mysqli is loaded
     * @param bool   $mysqlnd    mysqli_stmt_get_result() exists
     * @param string $db_type    OWA_DB_TYPE, or 'mysql' before there is a config file
     * @return Check
     */
    public static function databaseDriver( $pdo_mysql, $mysqli, $mysqlnd, $db_type = 'mysql' ) {

        $found = [];

        if ( $pdo_mysql ) {
            $found[] = 'pdo_mysql';
        }

        if ( $mysqli ) {
            $found[] = $mysqlnd ? 'mysqli' : 'mysqli (without mysqlnd)';
        }

        $driver = \OWA\Core\CoreAPI::resolveDbDriver( $db_type === '' ? 'mysql' : $db_type, (bool) $pdo_mysql );

        if ( ! $pdo_mysql && ! $mysqli ) {

            $passed = false;
            $msg    = \OWA\Core\CoreAPI::t( 'OWA needs the pdo_mysql or mysqli PHP extension to reach a database. Install one and restart PHP.' );

        } elseif ( $driver === 'pdo_mysql' ) {

            $passed = (bool) $pdo_mysql;
            $msg    = \OWA\Core\CoreAPI::t( 'OWA_DB_TYPE asks for PDO, and the pdo_mysql extension is not loaded. Install it and restart PHP.' );

        } elseif ( $driver === 'mysql' && ! $mysqli ) {

            $passed = false;
            $msg    = \OWA\Core\CoreAPI::t( 'OWA_DB_TYPE asks for mysqli, and the mysqli extension is not loaded. Install it and restart PHP.' );

        } elseif ( $driver === 'mysql' ) {

            $passed = (bool) $mysqlnd;
            $msg    = \OWA\Core\CoreAPI::t( 'The mysqli extension is built without mysqlnd, which OWA needs. Install pdo_mysql, or a mysqli built with mysqlnd, and restart PHP.' );

        } else {

            // A third-party driver: its needs are its own.
            $passed = true;
            $msg    = '';
        }

        return self::check(
            \OWA\Core\CoreAPI::t( 'Database driver' ),
            $found ? implode( ', ', $found ) : \OWA\Core\CoreAPI::t( 'none found' ),
            $passed,
            $msg,
            '`pdo_mysql`, or `mysqli` built with mysqlnd, is loaded.' );
    }

    /**
     * One check, in the shape both callers render.
     *
     * @param string $name
     * @param string $value     what this server has
     * @param bool   $passed
     * @param string $msg       what to do about it, shown when it fails
     * @param string $requires  what passes, in a sentence, whatever this server
     *                          has: the wiki's requirements table reads it
     * @return Check
     */
    public static function check( $name, $value, $passed, $msg, $requires = '' ) {

        return [
            'name'     => $name,
            'value'    => $value,
            'passed'   => (bool) $passed,
            'msg'      => $passed ? '' : $msg,
            'requires' => (string) $requires,
        ];
    }
}
