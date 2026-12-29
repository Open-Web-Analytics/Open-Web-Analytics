<?php
namespace OWA\Core;

/**
 * What this version of OWA needs of the server it runs on: the PHP floor, the
 * PHP extensions, the database servers, and the rules owa-config.php is held
 * to. The one place each is written.
 *
 * Read by the installer's and System Health's environment checks
 * (Classes\EnvironmentCheck), the database version check
 * (Classes\DatabaseRequirement), the configuration checks (ServerRole), the
 * wiki's generated tables, and release.php, which a release check reads to
 * judge a newer release against this server before installing it (toArray()).
 *
 * DATA ONLY. Constants and a pure toArray(): no settings, no database, no
 * CoreAPI, so it answers before OWA boots and in a checkout with no
 * owa-config.php. Messages stay plain English literals (translated where
 * they are shown, Strings::VALUE_TABLES).
 *
 * The PHP floor is composer.json's require.php too, which a test holds equal
 * to PHP_MIN. composer.json does not ship in a release tarball, so this is
 * the copy an install reads.
 *
 * @phpstan-type RequirementsArray array{php: array{min: string, int_size: int, extensions: list<string>, database_drivers: list<string>}, database: array{mysql: string, mariadb: string}, config: array{database_constants: list<string>, url_constants: list<string>, secret_constants: list<string>, secret_min_length: int, retired_constants: list<string>}}
 */
class Requirements {

    /** The oldest PHP OWA runs on. composer.json's require.php says the same. */
    const PHP_MIN = '8.2';

    /** PHP_INT_SIZE OWA needs: a 64-bit build. Ids are 64-bit integers. */
    const PHP_INT_SIZE = 8;

    /**
     * The PHP extensions OWA needs beyond a database driver, and what each is
     * for. The installer and System Health check each.
     */
    const PHP_EXTENSIONS = [
        'json'     => 'Encoding stored report definitions and API responses.',
        'mbstring' => 'Handling non-ASCII page titles, URLs and search terms.',
        'pcre'     => 'Matching URLs, goal conditions and filter values.',
        'zlib'     => 'Compressing and reading session recordings.',
    ];

    /**
     * Either of these reaches the database: pdo_mysql, or mysqli built with
     * mysqlnd (EnvironmentCheck::databaseDriver()).
     */
    const DATABASE_DRIVERS = [ 'pdo_mysql', 'mysqli+mysqlnd' ];

    /** The oldest MySQL: the reporting build uses JSON_VALUE and window functions. */
    const MYSQL_MIN = '8.0.21';

    /** The oldest MariaDB release still supported by MariaDB. */
    const MARIADB_MIN = '10.11.0';

    /**
     * The AWS SDK services OWA's modules use: the SQS intake, Redshift's
     * Data API and Serverless, and the EC2 lookups provisioning makes. S3 and
     * STS the SDK always keeps. composer.json's extra."aws/aws-sdk-php"
     * keeps the same list, which a test holds equal; composer.json does not
     * ship in a release tarball, so this is the copy an install reads.
     */
    const AWS_SDK_SERVICES = [ 'Ec2', 'RedshiftDataAPIService', 'RedshiftServerless', 'Sqs' ];

    /** What a server role with a database needs in owa-config.php. */
    const DATABASE_CONSTANTS = [
        'OWA_DB_NAME', 'OWA_DB_HOST', 'OWA_DB_USER', 'OWA_DB_PASSWORD',
        'OWA_NONCE_KEY', 'OWA_NONCE_SALT', 'OWA_AUTH_KEY', 'OWA_AUTH_SALT',
    ];

    /**
     * What a role with a database also needs, not empty: absolute links,
     * mail, the published tracking bundles and signed REST requests are built
     * from it. A collector builds none of them.
     */
    const URL_CONSTANTS = [ 'OWA_PUBLIC_URL' ];

    /**
     * The keys nonces, overlay tokens, session cookies and application
     * passwords are signed with. Each must be a random string of at least
     * SECRET_MIN_LENGTH characters: not empty, and not owa-config-dist.php's
     * example value.
     */
    const SECRET_CONSTANTS = [ 'OWA_NONCE_KEY', 'OWA_NONCE_SALT', 'OWA_AUTH_KEY', 'OWA_AUTH_SALT' ];

    /** The shortest secret accepted. The installer writes 64 characters. */
    const SECRET_MIN_LENGTH = 32;

    /**
     * The key this server's private file names are made with
     * (CoreAPI::privateFilesHash()), needed on every role. Random, at least
     * SECRET_MIN_LENGTH characters and not the example value, as
     * SECRET_CONSTANTS are; cmd=reset-secrets never changes it. Generated at
     * install, and on an upgrade by Base's Update106.
     */
    const INSTANCE_SECRET = 'OWA_SECRET';

    /** A command that prints a value for INSTANCE_SECRET: 64 random hex characters. */
    const INSTANCE_SECRET_COMMAND = 'php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"';

    /** owa-config-dist.php's example values of SECRET_CONSTANTS, then INSTANCE_SECRET's. */
    const SECRET_PLACEHOLDERS = [ 'yournoncekeygoeshere', 'yournoncesaltgoeshere', 'yourauthkeygoeshere', 'yourauthsaltgoeshere', 'yoursecretgoeshere' ];

    /**
     * Retired constants, and what replaces them. Each notice says whether
     * the 1.x name is still read (Settings::applyConfigConstants()).
     */
    const RETIRED_CONSTANTS = [
        'OWA_QUEUE_EVENTS'              => 'The 1.x name of OWA_QUEUE_TRACKING_EVENTS, still read while that is not set. Rename it.',
        'OWA_USE_STATIC_CONFIG_ONLY'    => 'The 1.x switch. It applies only to collectors, which read no stored settings; on a role with a database it is ignored. Set OWA_SERVER_ROLE to collector for a server that only receives beacons.',
        'OWA_QUEUE_TRACKER_INGEST'      => 'No longer read. Use OWA_QUEUE_TRACKING_EVENTS.',
        'OWA_TRACKER_INGEST_QUEUE_TYPE' => 'No longer read. The queue backend follows from the queue module\'s constant, such as OWA_SQS_QUEUE_URL.',
        'OWA_TRACKER_INGEST_DRAIN'      => 'No longer read. The servers whose role runs the scheduler drain the queue.',
        'OWA_SCHEDULER_ENABLED'         => 'No longer read. The full server runs the scheduler.',
        'OWA_ACTIVE_MODULES'            => 'No longer read. A module with a constant of its own is active while it is set, such as OWA_SQS_QUEUE_URL.',
        'OWA_ERROR_HANDLER'             => 'No longer read. Set OWA_DEBUG to true for debug logging.',
        'OWA_LOG_PHP_ERRORS'            => 'No longer read. OWA_DEBUG also sends PHP\'s own errors to OWA\'s error log.',
        'OWA_FEED_SUBSCRIPTION_PARAM'   => 'No longer read. Feed tracking is gone; list a parameter to remove from page URLs in query_string_filters.',
        'OWA_UA_REGEXES_DIR'            => 'No longer read. The user-agent patterns ship with each release; OWA_UA_REGEXES names a file of your own.',
        'OWA_NEWS_URL'                  => 'No longer read. Release notifications come from the release check\'s listing, OWA_AUTO_UPDATE_RELEASES_URL.',
        'OWA_NS'                        => 'No longer read. OWA\'s cookie names and the URL parameters it reads from tracked pages start with owa_.',
        'OWA_LOG_VISITOR_PII'           => 'No longer read. A beacon\'s user_id, user_name and user_email are stored as it sends them.',
        'OWA_USER_AGENT'                => 'No longer read. Requests to the update host send a fixed User-Agent naming OWA\'s version.',
        'OWA_WIKI_URL'                  => 'No longer read. OWA\'s screens link to the documentation on GitHub.',
    ];

    /**
     * Everything above as data: release.php's requirements. Names and
     * floors only; what each extension is for and what replaces a retired
     * constant are words for the screens, not facts to check.
     *
     * @return RequirementsArray
     */
    public static function toArray() {

        return [
            'php' => [
                'min'              => self::PHP_MIN,
                'int_size'         => self::PHP_INT_SIZE,
                'extensions'       => array_keys( self::PHP_EXTENSIONS ),
                'database_drivers' => self::DATABASE_DRIVERS,
            ],
            'database' => [
                'mysql'   => self::MYSQL_MIN,
                'mariadb' => self::MARIADB_MIN,
            ],
            'config' => [
                'database_constants' => self::DATABASE_CONSTANTS,
                'url_constants'      => self::URL_CONSTANTS,
                'secret_constants'   => self::SECRET_CONSTANTS,
                'secret_min_length'  => self::SECRET_MIN_LENGTH,
                'retired_constants'  => array_keys( self::RETIRED_CONSTANTS ),
            ],
        ];
    }
}
