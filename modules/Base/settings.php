<?php

/**
 * What Base stores, what boot needs of it, and every Base default.
 *
 * The only place a Base default is written, but for the two facts
 * Settings::baseDefaults() adds (is_active and config_file); it reads the rest
 * from here before the config file runs. A key Base owns but does not declare
 * leaves the boot query's wholesale clause and is then never read, so the
 * completeness is the point.
 *
 * Three kinds, and only two of them ever reach the database:
 *
 *   STATIC     a default and nothing else. Nothing can persist one, so nothing
 *              ever queries for it. This is most of them, and it is why a
 *              catalogue this size costs nothing.
 *
 *   STORABLE   something persists it. `autoload` on the ones the request path
 *              reads -- boot fetches those; the rest arrive in one batch the
 *              first time anything asks.
 *
 *   SCOPED     storable, and overridable per Property or Profile.
 *
 * Every setting has a `description`, which the wiki's settings reference is
 * generated from (tests/tools/wiki/sections/settings.php), unless it is
 * `internal`: state OWA records for itself, a per-request flag, or a URL
 * derived from public_url at boot. Nobody configures those, and the reference
 * leaves them out. WikiDocsSettingsTest fails a setting that has neither.
 *
 * `schema_version` and `is_active` are NOT here. Core\Module::settingsRegistry()
 * adds those to every module, eager and without a default -- a default would let
 * persistSetting() drop them and the module would look uninstalled. Base's
 * is_active is true in Settings::baseDefaults(): Base is always active,
 * including on a boot that reads no stored settings.
 *
 * install_complete is declared with no default for the same reason: it is
 * stored and has never had a code default, and inventing one would let
 * persistSetting() drop it.
 *
 * The config-file-only settings -- paths, stream targets, database
 * credentials, report_wrapper -- are declared STATIC: never read from the
 * database. A stored error_log_file or report_wrapper is an RCE primitive.
 *
 * TWO SETTINGS ARE DECLARED WITH NO DEFAULT although the code has one:
 * config_file (Settings::baseDefaults()) and data_dir (applyConfigConstants()).
 * The code builds those from the installation's directory (Core\Env), so a
 * value baked into this file would disagree with the code the moment the
 * checkout moved. The code default applies; the declaration does not restate
 * it.
 */

return [

    'module' => 'base',

    'settings' => [

        'additionalCss' => [ 'config_constant' => 'OWA_ADDITIONAL_CSS', 'description' => 'Stylesheets added to every report page after OWA\'s own, as paths under public/ such as base/css/my-theme.css. None by default.' ],
        'anonymize_ips' => [
            'default'  => false,
            'storable' => true,
            'autoload' => true,
            // Per Profile, on its Observation Settings screen.
            'scopes'   => [ 'install', 'profile' ],
            'type'     => 'boolean',
            'label'    => \OWA\Core\CoreAPI::t( 'Anonymize IP Addresses' ),
            'description' =>
                \OWA\Core\CoreAPI::t( 'Stores visitors&rsquo; IP addresses with the last octet of an IPv4 address, or the last '
                . '64 bits of an IPv6 address, set to zero.' ),
        ],
        'admin_notice_email' => [
            'config_constant' => 'OWA_ADMIN_NOTICE_EMAIL',
            'default'  => '',
            'storable' => true,
            'scopes'   => [ 'install' ],
            'type'     => 'text',
            'label'    => \OWA\Core\CoreAPI::t( 'Admin Notice E-mail Address' ),
            'description' =>
                \OWA\Core\CoreAPI::t( 'Where notices for OWA\'s administrators are e-mailed, such as an update that installed '
                . 'or failed. Separate several with commas. Empty sends them to every admin user\'s address.' ),
            // Read where nobody sees an error, so checked on save.
            'pattern'  => '/^$|^[^@\s,]+@[^@\s,]+\.[^@\s,]+(\s*,\s*[^@\s,]+@[^@\s,]+\.[^@\s,]+)*$/',
            'pattern_problem' => \OWA\Core\CoreAPI::t( 'Admin Notice E-mail Address is an e-mail address, or several separated by commas.' ),
        ],
        /*
         * Automatic updates: edited on the Updates screen (a constant wins, as
         * everywhere), and read by the release check, which installs what they
         * choose. auto_update_releases_url is config-only: a web admin must not
         * be able to point the download somewhere else.
         */
        'auto_update' => [
            'config_constant' => 'OWA_AUTO_UPDATE',
            'default'  => true,
            'storable' => true,
            'scopes'   => [ 'install' ],
            'type'     => 'boolean',
            'label'    => \OWA\Core\CoreAPI::t( 'Install Updates Automatically' ),
            'description' =>
                \OWA\Core\CoreAPI::t( 'Whether OWA downloads and installs its own releases, those Releases To Install names. Never on a version control checkout.' ),
        ],
        'auto_update_level' => [
            'config_constant' => 'OWA_AUTO_UPDATE_LEVEL',
            'default'  => 'minor',
            'storable' => true,
            'scopes'   => [ 'install' ],
            'type'     => 'select',
            'label'    => \OWA\Core\CoreAPI::t( 'Releases To Install' ),
            'description' =>
                \OWA\Core\CoreAPI::t( 'Patch releases fix bugs and security problems; minor releases also add features; major releases can change what OWA needs and how it works. A release that does not install over the installed one is skipped for the highest that does, and installs on a later update.' ),
            'options'  => [ 'minor' => \OWA\Core\CoreAPI::t( 'Patch and minor releases' ), 'major' => \OWA\Core\CoreAPI::t( 'Patch, minor and major releases' ) ],
        ],
        'auto_update_days' => [
            'config_constant' => 'OWA_AUTO_UPDATE_DAYS',
            'default'  => '',
            'storable' => true,
            'scopes'   => [ 'install' ],
            'type'     => 'text',
            'label'    => \OWA\Core\CoreAPI::t( 'Update Days' ),
            'description' =>
                \OWA\Core\CoreAPI::t( 'The days an update may start on, such as sat,sun: within the Update Window on those days, or at any hour of them when there is no window. Empty: any day.' ),
            'pattern'  => '/^$|^' . \OWA\Module\Base\Classes\AutoUpdate\ReleaseCheck::DAY . '(\s*,\s*' . \OWA\Module\Base\Classes\AutoUpdate\ReleaseCheck::DAY . ')*$/i',
            'pattern_problem' => \OWA\Core\CoreAPI::t( 'Update Days is a list of days such as sat,sun: mon, tue, wed, thu, fri, sat or sun, separated by commas.' ),
        ],
        'auto_update_window' => [
            'config_constant' => 'OWA_AUTO_UPDATE_WINDOW',
            'default'  => '02:00-06:00',
            'storable' => true,
            'scopes'   => [ 'install' ],
            'type'     => 'text',
            'label'    => \OWA\Core\CoreAPI::t( 'Update Window' ),
            'description' =>
                \OWA\Core\CoreAPI::t( 'The time an update may start in, such as 02:00-06:00, in this installation\'s timezone; patches wait for it too. Empty: any time, as soon as a release is downloaded.' ),
            'pattern'  => '/^$|^' . \OWA\Module\Base\Classes\AutoUpdate\ReleaseCheck::WINDOW . '$/',
            'pattern_problem' => \OWA\Core\CoreAPI::t( 'Update Window is two times, HH:MM-HH:MM, such as 02:00-06:00.' ),
        ],
        'auto_update_email_success' => [
            'config_constant' => 'OWA_AUTO_UPDATE_EMAIL_SUCCESS',
            'default'  => true,
            'storable' => true,
            'scopes'   => [ 'install' ],
            'type'     => 'boolean',
            'label'    => \OWA\Core\CoreAPI::t( 'E-mail When An Update Installs' ),
            'description' =>
                \OWA\Core\CoreAPI::t( 'Whether the admins are e-mailed when an update installs. A failed update is always e-mailed.' ),
        ],
        'auto_update_download_url' => [ 'config_constant' => 'OWA_AUTO_UPDATE_DOWNLOAD_URL', 'default' => 'https://updates.openwebanalytics.com/download/', 'description' => 'Where every release download comes from: <this>/<version>/owa_<version>_packaged.tar, its .sig and SHA256SUMS. The default is OWA\'s update host, which redirects to GitHub. A release chosen from the listing is checked against the listing\'s SHA-256; one installed by its version with cmd=core-install is checked against its signature.' ],
        'auto_update_releases_url' => [ 'config_constant' => 'OWA_AUTO_UPDATE_RELEASES_URL', 'default' => 'https://updates.openwebanalytics.com/releases', 'description' => 'The releases listing automatic updates choose from, in GitHub\'s format. The default is OWA\'s update host, which redirects to GitHub; each request adds from=<installed version>. Downloads come from auto_update_download_url.' ],
        'auto_update_ignore_parent_vcs' => [ 'config_constant' => 'OWA_AUTO_UPDATE_IGNORE_PARENT_VCS', 'default' => false, 'description' => 'Whether automatic updates and cmd=core-install pass over a version control checkout (git, svn, hg or bzr) in a directory above OWA, for an OWA directory the parent repository ignores. One in the OWA directory itself always stops them. Off by default.' ],
        'updates_dir' => [ 'default' => '', 'internal' => true, 'description' => 'The automatic updates directory, owa-data/updates-<id>/, found by looking for it when first needed. Never stored.' ],
        'app_passwords_enabled' => [
            'default'  => true,
            'storable' => true,
            'autoload' => true,
            'scopes'   => [ 'install' ],
            'type'     => 'boolean',
            'label'    => \OWA\Core\CoreAPI::t( 'Allow Application Passwords' ),
            'description' =>
                \OWA\Core\CoreAPI::t( 'Whether REST API requests can authenticate with an application password, which each user '
                . 'makes under My Preferences. Off refuses every one; the passwords are kept and work again '
                . 'when it is turned back on.' ),
        ],
        'app_passwords_require_https' => [
            'default'  => true,
            'storable' => true,
            'autoload' => true,
            'scopes'   => [ 'install' ],
            'type'     => 'boolean',
            'label'    => \OWA\Core\CoreAPI::t( 'Application Passwords Need HTTPS' ),
            'description' =>
                \OWA\Core\CoreAPI::t( 'Whether an application password is refused on a request that did not arrive over HTTPS. '
                . 'Turn off only on a development install without TLS.' ),
        ],
        'archive_old_events' => [ 'config_constant' => 'OWA_ARCHIVE_OLD_EVENTS', 'default' => true, 'description' => 'Whether the file event queue moves a processed batch file to its archive directory instead of deleting it. On by default.' ],
        'assets_url' => [ 'default' => '', 'description' => 'Where the built static files under public/ are served from, set by OWA_ASSETS_URL: the report screens\' scripts, styles, fonts and images, the tracker and its chunks, and the Profiles\' tracking bundles. Empty is the public URL followed by public/.' ],
        'async_log_dir' => [ 'config_constant' => 'OWA_ASYNC_LOG_DIR', 'default' => '', 'description' => 'The file event queue\'s directory: its batches, archive and dead letters, which only the cron user writes. Empty uses owa-data/queue/. The web server writes beacons to an inbox beside it, owa-data/logs/incoming-tracking-events/ (or incoming-tracking-events/ in this directory when it is set), which the drain copies them out of.' ],
        /*
         * Shared by every module that uses AWS (Core\Aws); edited on the AWS
         * page (base.optionsAws). Credentials are never stored: they come from
         * owa-config.php or the SDK's default chain.
         *
         * The region is read on log.php's path when the SQS intake has none
         * of its own, so eager.
         */
        'aws_region' => [
            'config_constant' => 'OWA_AWS_REGION',
            'default'  => '',
            'storable' => true,
            'autoload' => true,
            'scopes'   => [ 'install' ],
            'type'     => 'text',
            'pattern'  => '/^$|^[a-z]{2}(-gov)?-[a-z]+-\d$/',
            'pattern_problem' => \OWA\Core\CoreAPI::t( 'Default Region is an AWS region, such as us-east-1.' ),
            'label'    => \OWA\Core\CoreAPI::t( 'Default Region' ),
            'description' =>
                \OWA\Core\CoreAPI::t( 'The AWS region a module uses when it has none of its own, such as us-east-1. Empty: AWS_REGION or AWS_DEFAULT_REGION in the environment.' ),
        ],
        'aws_s3_bucket' => [
            'config_constant' => 'OWA_AWS_S3_BUCKET',
            'default'  => '',
            'storable' => true,
            'scopes'   => [ 'install' ],
            'type'     => 'text',
            'pattern'  => '/^$|^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/',
            'pattern_problem' => \OWA\Core\CoreAPI::t( 'S3 Bucket is a bucket name: 3 to 63 lower-case letters, digits, dots and hyphens.' ),
            'label'    => \OWA\Core\CoreAPI::t( 'S3 Bucket' ),
            'description' =>
                \OWA\Core\CoreAPI::t( 'The S3 bucket modules keep their working files in, such as the files a Redshift cube store loads. Each file is deleted once it has been used. Empty: none, and a module that would use one does without.' ),
        ],
        'aws_s3_prefix' => [
            'config_constant' => 'OWA_AWS_S3_PREFIX',
            'default'  => 'owa/',
            'storable' => true,
            'scopes'   => [ 'install' ],
            'type'     => 'text',
            'pattern'  => '/^$|^[A-Za-z0-9!_.*\'()\/-]{1,200}$/',
            'pattern_problem' => \OWA\Core\CoreAPI::t( 'S3 Prefix is letters, digits and !_.*\'()/- only, such as owa/.' ),
            'label'    => \OWA\Core\CoreAPI::t( 'S3 Prefix' ),
            'description' =>
                \OWA\Core\CoreAPI::t( 'The folder in the bucket OWA writes under, such as owa/. Each module writes in a folder of its own inside it.' ),
        ],
        // The last Check access outcome (Classes\AwsStorage::check()), for the AWS page.
        'aws_s3_check' => [ 'default' => [], 'storable' => true, 'internal' => true ],
        // The last setup of the S3 working area (Core\AwsWorkingArea::setUp()). No screen edits it.
        'aws_s3_setup' => [ 'default' => [], 'storable' => true, 'internal' => true ],
        /*
         * edit_reports is authoring a custom report, and edit_own_email is
         * changing the address on your own account, which moves where its
         * password resets go -- unlike your own name, and unlike edit_users,
         * which is about other people's accounts. Both are admin-only by
         * default, and granted to another role by OWA_ROLE_CAPABILITIES. A
         * custom report is of one Property, and drawing it asks view_reports
         * there.
         *
         * create_properties is making and deleting a Property, and edit_sites
         * manages what is in one. A capability is held by the role; a request
         * about a Property also needs the Property on the user's access list
         * (PropertyScopedAccess).
         */
        'backup_dir' => [ 'config_constant' => 'OWA_BACKUP_DIR', 'default' => '', 'description' => 'The directory cmd=backup writes to when it is given no dir=. It must be outside OWA\'s directory. Empty: cmd=backup needs dir=.' ],
        'capabilities' => [ 'default' => [ 'admin' => [ 'install_schema', 'view_site_list', 'view_reports', 'edit_settings', 'edit_sites', 'create_properties', 'edit_users', 'edit_modules', 'edit_reports', 'edit_own_email' ], 'analyst' => [ 'install_schema', 'view_site_list', 'view_reports' ], 'viewer' => [ 'install_schema', 'view_site_list', 'view_reports' ], 'everyone' => [ 'install_schema' ] ], 'description' => 'Which capabilities each user role has, as role => list of capabilities. OWA_ROLE_CAPABILITIES adds capabilities to these roles.' ],
        'config_file' => [ 'description' => 'The path of the configuration file OWA reads at boot: always owa-config.php in the OWA directory.' ],
        'configuration_id' => [ 'default' => '1', 'internal' => true ],
        'cookie_domain' => [ 'default' => false, 'internal' => true ],
        'cookie_persistence' => [ 'config_constant' => 'OWA_COOKIE_PERSISTENCE', 'default' => true, 'description' => 'Whether the cookies OWA\'s server sets, such as the login cookie, outlast the browser session. Off makes them session cookies.' ],
        // A Property's last cube build: partition, built_at and milliseconds (Cube\Builder::recordBuild()). No screen edits it.
        'cube_last_build' => [ 'default' => [], 'storable' => true, 'internal' => true, 'scopes' => [ 'property' ] ],
        // Each store's cube version for a Property, store name => number (Cube\Schema). No screen edits it.
        'cube_schema_versions' => [ 'default' => [], 'storable' => true, 'internal' => true, 'scopes' => [ 'property' ] ],
        'cube_rebuild_window_days' => [ 'config_constant' => 'OWA_CUBE_REBUILD_WINDOW_DAYS', 'default' => 7, 'description' => 'How many recent days of the reporting cube storage-reporting-optimize keeps in daily partitions. Default 7.' ],
        'data_dir' => [ 'description' => 'The directory OWA keeps its own files in: logs and the file event queue (logs/, the one folder the web server writes), downloads for automatic updates, GeoIP data, and overrides of conf/ files with the user-agent patterns (conf/). Set by OWA_DATA_DIR; defaults to owa-data/ in the OWA directory.' ],
        'attribution_lookback_days' => [
            'default'  => 90,
            'storable' => true,
            'autoload' => true,
            // Per Property, not per Profile: one cube per Property applies it.
            'scopes'   => [ 'install', 'property' ],
            'type'     => 'integer',
            'min'      => 0,
            'max'      => 365,
            'label'    => \OWA\Core\CoreAPI::t( 'Attribution lookback (days)' ),
            'description' =>
                \OWA\Core\CoreAPI::t( 'How far back a session that arrives directly takes the visitor&rsquo;s last '
                . 'campaign, search or referral visit as its attributed source. A change reaches '
                . 'past reports when their days are rebuilt (storage-reporting-build).' ),
        ],
        'currencyISO3' => [
            'default'  => 'USD',
            'storable' => true,
            'autoload' => true,
            // Not per Profile: a Property's revenue is summed in one cube, and
            // two currencies in it would add unlike amounts.
            'scopes'   => [ 'install', 'property' ],
            'type'     => 'text',
            'pattern'  => '/^[A-Za-z]{3}$/',
            'pattern_problem' => \OWA\Core\CoreAPI::t( 'Currency is a three-letter ISO 4217 code, such as USD.' ),
            'label'    => \OWA\Core\CoreAPI::t( 'Currency' ),
            'description' =>
                \OWA\Core\CoreAPI::t( 'The ISO 4217 code revenue is recorded and reported in, such as USD or EUR. '
                . 'A purchase that names no currency is recorded in this one.' ),
            // What happens to revenue in other currencies (the currency_conversion_status filter).
            'note'     => [ \OWA\Module\Base\Classes\Currency::class, 'conversionStatus' ],
        ],
        // RETENTION (Classes\Retention). Months; not set keeps everything. Read by
        // storage-events-rotate, which drops whole partitions outside the window.
        'raw_retention_months' => [
            // No value keeps everything; blank on the screen says so.
            'default'  => null,
            'storable' => true,
            'autoload' => true,
            // Install only: raw is one table shared by every Property, and a
            // partition can only be dropped for all of them at once.
            'type'     => 'integer',
            'min'      => 1,
            'max'      => 1200,
            'blank'    => 'Keep everything',
            'label'    => \OWA\Core\CoreAPI::t( 'Keep event data (months)' ),
            'description' =>
                \OWA\Core\CoreAPI::t( 'How many months of tracked events to keep. Older months are deleted at the next '
                . 'daily maintenance run and <strong>cannot be recovered</strong>. Reporting data '
                . 'can never reach further back than this. Leave blank to keep everything.' ),
        ],
        /*
         * Where a Property's cube is kept (Cube\Cubes::storeTypes()). Set on
         * the Property's Details screen; the install's value applies to every
         * Property that sets none.
         */
        'cube_mysql_active' => [
            'default'  => true,
            'storable' => true,
            'autoload' => true,
            'scopes'   => [ 'install', 'property' ],
            'type'     => 'boolean',
            'label'    => \OWA\Core\CoreAPI::t( 'Keep reports in MySQL' ),
            'description' => \OWA\Core\CoreAPI::t( 'Whether each build writes the Property\'s reporting data to OWA\'s own database.' ),
        ],
        'cube_default_store' => [
            'default'  => 'mysql',
            'storable' => true,
            'autoload' => true,
            'scopes'   => [ 'install', 'property' ],
            'type'     => 'string',
            'pattern'  => '/^[a-z][a-z0-9_]*$/',
            'label'    => \OWA\Core\CoreAPI::t( 'Read reports from' ),
            'description' => \OWA\Core\CoreAPI::t( 'The store a Property\'s reports are read from: mysql, or the name of a store a module adds, such as redshift.' ),
        ],
        'cube_retention_months' => [
            // No value is the same window as event data.
            'default'  => null,
            'storable' => true,
            'autoload' => true,
            // Per Property: one cube per Property, dropped and rebuilt on its own.
            'scopes'   => [ 'install', 'property' ],
            'type'     => 'integer',
            'min'      => 1,
            'max'      => 1200,
            'blank'    => 'Same as event data',
            'label'    => \OWA\Core\CoreAPI::t( 'Keep reporting data (months)' ),
            'description' =>
                \OWA\Core\CoreAPI::t( 'How many months reports can show. Shortening it removes older months from reports '
                . 'only: they are rebuilt from the event data if it is lengthened again, as far back '
                . 'as event data is kept. Leave blank to keep as much as event data.' ),
        ],
        'currencyLocal' => [ 'config_constant' => 'OWA_CURRENCY_LOCAL', 'default' => 'en_US', 'description' => 'The locale revenue is formatted with in reports, such as en_US.' ],
        'db_host' => [ 'default' => '', 'description' => 'The host name of the database server.' ],
        'db_make_persistant_connections' => [ 'config_constant' => 'OWA_DB_PERSISTENT_CONNECTIONS', 'default' => false, 'description' => 'Whether OWA opens persistent database connections that PHP reuses across requests. Off by default.' ],
        'db_name' => [ 'default' => '', 'description' => 'The name of the database OWA uses.' ],
        /*
         * 'secret' so that no screen can print it. It is static and governed by
         * OWA_DB_PASSWORD, so it should never appear on a settings page at all
         * -- but a governed field renders read-only by design, and this is the
         * one governed value where showing what is in force would be a leak
         * rather than a courtesy.
         */
        'db_password' => [ 'default' => '', 'secret' => true, 'description' => 'The database user\'s password.' ],
        'db_port' => [ 'default' => 3306, 'description' => 'The port the database server listens on. Default 3306.' ],
        'db_supported_types' => [ 'default' => [ 'mysql' => 'MySQL / MariaDB' ], 'internal' => true ],
        'db_type' => [ 'default' => 'mysql', 'description' => 'The database driver: mysql (PDO where available, otherwise mysqli), mysqli or pdo_mysql. Default mysql.' ],
        'db_user' => [ 'default' => '', 'description' => 'The user name OWA connects to the database as.' ],
        // The default_page rows Update080 removed, and the install row it wrote, for its down().
        'default_page_before_080' => [ 'default' => [], 'storable' => true, 'internal' => true ],
        'default_reporting_period' => [ 'config_constant' => 'OWA_DEFAULT_REPORTING_PERIOD', 'default' => 'last_seven_days', 'description' => 'The date range a report shows when none is chosen. Default last_seven_days.' ],
        /*
         * Install only, and on no screen: which file a web server serves for a
         * directory is not something each Profile decides, and the default
         * covers the servers OWA sees. Not `internal`, so the wiki's settings
         * reference lists it. Update080 added any stored per-Profile
         * default_page value the default lacked.
         */
        'directory_index_pages' => [
            'default'  => \OWA\Module\Base\Classes\V2Event::DIRECTORY_INDEX_PAGES,
            'storable' => true,
            'autoload' => true,
            'scopes'   => [ 'install' ],
            'description' =>
                'The file names a web server serves for a directory, as a list or separated by commas. A page '
                . 'path whose last segment is one of them, in any case, is recorded without it: '
                . '/store/index.html and /store are counted as one page. Applies to events recorded after the change; '
                . 'paths already stored keep theirs.',
        ],
        'disableAllEndpoints' => [ 'config_constant' => 'OWA_DISABLE_ALL_ENDPOINTS', 'default' => false, 'description' => 'When true, turns off every entry point: index.php, log.php, api/index.php, cli.php and install.php.' ],
        'disabledEndpoints' => [ 'config_constant' => 'OWA_DISABLED_ENDPOINTS', 'default' => [], 'description' => 'Entry points to turn off, by their paths from the install\'s directory: index.php (the admin and reports), api/index.php (the REST API), log.php, install.php, cli.php. A list, or a string of one or several separated by commas. Empty by default.' ],
        'enableEcommerceReporting' => [
            'default'  => false,
            'storable' => true,
            // Not per Profile: a report is of a Property, and covers them all.
            'scopes'   => [ 'install', 'property' ],
            'type'     => 'boolean',
            'label'    => \OWA\Core\CoreAPI::t( 'e-commerce Reporting' ),
            'description' => \OWA\Core\CoreAPI::t( 'Adds e-commerce metrics to reports.' ),
        ],
        'error_log_file' => [ 'config_constant' => 'OWA_ERROR_LOG_FILE', 'default' => '', 'description' => 'The path of OWA\'s error log. Empty uses a file in owa-data/logs/ named errors_ followed by a hash of the instance.' ],
        'excluded_ips' => [
            'default'  => '',
            'storable' => true,
            'autoload' => true,
            // Per Profile, on its Observation Settings screen.
            'scopes'   => [ 'install', 'profile' ],
            'type'     => 'text',
            'label'    => \OWA\Core\CoreAPI::t( 'Excluded IP Addresses' ),
            'description' =>
                \OWA\Core\CoreAPI::t( 'A comma-separated list of IP addresses whose requests are not recorded.' ),
        ],
        'geolocation_lookup' => [ 'default' => false, 'description' => 'Whether OWA resolves a location from each visitor\'s IP address. Turned on by the Maxmind GeoIP module when it is active.' ],
        // Set by Update075 when it renamed goal event definitions to event names, so its
        // down() can give them back the names they had.
        // Set by Update049 when it switched off goal events it could not migrate, so its
        // down() can switch them back on.
        'goals_switched_off_by_049' => [ 'default' => [], 'storable' => true, 'internal' => true ],
        // Set by Update056 when it removed goal groups and start conditions, so its
        // down() can put them back.
        'goal_groups_before_056' => [ 'default' => [], 'storable' => true, 'internal' => true ],
        // Set by Update070 when it moved enableEcommerceReporting from the Profiles
        // to their Properties, so its down() can put the rows back.
        'ecommerce_reporting_before_070' => [ 'default' => [], 'storable' => true, 'internal' => true ],
        'goal_event_names_before_075' => [ 'default' => [], 'storable' => true, 'internal' => true ],
        // Set by Update079 when it made saved funnel steps event steps, so its down()
        // can give each funnel back the definition it had.
        'funnel_steps_before_079' => [ 'default' => [], 'storable' => true, 'internal' => true ],
        'install_complete' => [ 'storable' => true, 'autoload' => true, 'internal' => true ],
        'link_template' => [ 'config_constant' => 'OWA_LINK_TEMPLATE', 'default' => '%s?%s', 'description' => 'The sprintf format OWA builds its own links with: the URL, then the query string. Default %s?%s.' ],
        // Set by Update084 when it turned log_robots into a blank spam_threshold, so its
        // down() can put the log_robots rows and the spam_threshold row back as they were.
        'log_robots_before_084' => [ 'default' => [], 'storable' => true, 'internal' => true ],
        'log_level' => [ 'config_constant' => 'OWA_LOG_LEVEL', 'default' => 'notice', 'description' => 'The lowest level written to OWA\'s error log: info, notice, warning or error. Default notice. info adds routine progress, such as each scheduled job run. Debug lines are written only when OWA_DEBUG is true.' ],
        'logo_image_path' => [ 'config_constant' => 'OWA_LOGO_IMAGE_PATH', 'default' => 'base/i/owa-logo.svg', 'description' => 'The logo shown in the header of OWA\'s screens, as a path under public/.' ],
        'mailer-from' => [ 'config_constant' => 'OWA_MAILER_FROM', 'default' => '', 'description' => 'The address OWA\'s e-mail is sent from. Empty uses owa@ and the host of public_url, or the web server\'s host name when public_url is not set.' ],
        'mailer-fromName' => [ 'config_constant' => 'OWA_MAILER_FROM_NAME', 'default' => 'OWA Server', 'description' => 'The sender name on OWA\'s e-mail. Default OWA Server.' ],
        'mailer-host' => [ 'config_constant' => 'OWA_MAILER_HOST', 'default' => '', 'description' => 'The SMTP server host, used when mailer-use-smtp is on.' ],
        'mailer-options' => [ 'config_constant' => 'OWA_MAILER_OPTIONS', 'default' => [], 'description' => 'Options for the SMTP connection\'s stream context, as an array (PHPMailer\'s SMTPOptions), such as [ \'ssl\' => [ \'cafile\' => \'/path/to/ca.pem\' ] ]. Used when mailer-use-smtp is on. None by default.' ],
        'mailer-password' => [ 'config_constant' => 'OWA_MAILER_PASSWORD', 'default' => '', 'description' => 'The password for the SMTP server, used with mailer-username.' ],
        'mailer-port' => [ 'config_constant' => 'OWA_MAILER_PORT', 'default' => '', 'description' => 'The SMTP server port. Empty uses the mail library\'s default.' ],
        'mailer-smtpAuth' => [ 'config_constant' => 'OWA_MAILER_SMTP_AUTH', 'default' => false, 'description' => 'Whether OWA authenticates to the SMTP server. Off by default.' ],
        'mailer-use-smtp' => [ 'config_constant' => 'OWA_MAILER_USE_SMTP', 'default' => false, 'description' => 'Whether OWA sends e-mail through an SMTP server instead of PHP\'s mail(). Off by default.' ],
        'mailer-username' => [ 'config_constant' => 'OWA_MAILER_USERNAME', 'default' => '', 'description' => 'The user name for the SMTP server, used with mailer-password.' ],
        'maxCustomVars' => [ 'config_constant' => 'OWA_MAX_CUSTOM_VARS', 'default' => 5, 'description' => 'How many numbered custom variables (cv1, cv2 and so on) a 1.x-format beacon may carry. The 2.0 tracker sends none, and rows migrated from 1.x keep all five. Default 5.' ],
        'nonce_expiration_period' => [ 'config_constant' => 'OWA_NONCE_EXPIRATION_PERIOD', 'default' => 7200, 'type' => 'integer', 'min' => 1, 'description' => 'The length, in seconds, of the time window a form nonce is issued for. Default 7200 (2 hours); 0 or less is read as 7200.' ],
        'login_throttle_max_failures' => [ 'config_constant' => 'OWA_LOGIN_THROTTLE_MAX_FAILURES', 'default' => \OWA\Module\Base\Classes\LoginThrottle::MAX_FAILURES, 'description' => 'How many failed sign-ins by one user name, or from one client address, within login_throttle_window refuse its further sign-ins. 0 counts and refuses nothing. Default 5.' ],
        'login_throttle_window' => [ 'config_constant' => 'OWA_LOGIN_THROTTLE_WINDOW', 'default' => \OWA\Module\Base\Classes\LoginThrottle::WINDOW, 'description' => 'The time, in seconds, after a first failed sign-in within which the next ones are counted with it, and after the last one that sign-ins are refused. Default 900 (15 minutes).' ],

        /*
         * Whether the utm_ parameters are read as well as OWA's own, which win
         * where a URL carries both (TrackingEventHelpers::campaignKeysFor()).
         * Install and Property scoped: a Property is a website and its links
         * are its own.
         */
        'campaignUtmParams' => [
            'default'  => true,
            'storable' => true,
            'autoload' => true,
            'scopes'   => [ 'install', 'property' ],
            'type'     => 'boolean',
            'label'    => \OWA\Core\CoreAPI::t( 'Read utm_ Campaign Parameters' ),
            'description' =>
                \OWA\Core\CoreAPI::t( 'Reads utm_source, utm_medium, utm_campaign, utm_term and utm_content from a '
                . 'landing URL as well as OWA&rsquo;s own owa_ parameters. When a URL carries '
                . 'both, the owa_ value is used. Applies to visits recorded after the change.' ),
        ],
        /*
         * The URL parameter each campaign role arrives under, in place of
         * OWA's own name for it. A role left out is prefixed with CoreAPI::NS:
         * owa_source, owa_medium and so on.
         *
         * Install, Property and Profile scoped. Read by the server, which
         * parses the tags (TrackingEventHelpers::campaignKeysFor()).
         *
         * On the Property screen beside campaignUtmParams, and on the Profile's
         * Observation Settings. A `map`: typed as role=parameter pairs, and
         * only the roles TrackingEventHelpers reads are accepted.
         */
        'campaignKeys' => [
            'default'  => [],
            'storable' => true,
            'autoload' => true,
            'scopes'   => [ 'install', 'property', 'profile' ],
            'type'     => 'map',
            'keys'     => array_keys( \OWA\Module\Base\Classes\TrackingEventHelpers::CAMPAIGN_KEYS ),
            'label'    => \OWA\Core\CoreAPI::t( 'Campaign Parameter Names' ),
            'description' =>
                \OWA\Core\CoreAPI::t( 'Renames the URL parameters campaign tags are read from, as role=parameter pairs separated '
                . 'by commas, such as source=src, medium=channel. The roles are source, medium, campaign, '
                . 'search_terms and ad; a role not named keeps its ns-prefixed name, such as owa_source.' ),
        ],
        'partition_detail_months' => [ 'config_constant' => 'OWA_PARTITION_DETAIL_MONTHS', 'default' => 36, 'description' => 'How many recent months of a partitioned table keep their fine-grained partitions before storage-events-rotate may merge older ones. Default 36.' ],
        'partition_max_partitions' => [ 'config_constant' => 'OWA_PARTITION_MAX_PARTITIONS', 'default' => 0, 'description' => 'The most partitions the storage commands let one table hold. 0 uses the built-in ceiling of 400.' ],
        'public_path' => [ 'default' => '', 'description' => 'The filesystem path of OWA\'s public/ directory. Empty uses public/ inside the OWA directory.' ],
        'public_url' => [ 'default' => '', 'description' => 'The URL of the OWA directory, ending in a slash. Links, assets and tracker URLs are built from it.' ],
        'query_string_filters' => [
            'default'  => '',
            'storable' => true,
            'autoload' => true,
            // Per Profile, on its Observation Settings screen.
            'scopes'   => [ 'install', 'profile' ],
            'type'     => 'text',
            'label'    => \OWA\Core\CoreAPI::t( 'URL Parameters' ),
            'description' =>
                \OWA\Core\CoreAPI::t( 'A comma-separated list of URL parameters, such as session, state or personal ones, '
                . 'that OWA removes before storing a page\'s URL, its referring URL and a clicked link\'s URL, '
                . 'and leaves out of the page query string reports group by. '
                . 'Campaign tags are still read from a URL before its parameters are removed. '
                . 'Applies to events recorded after a change.' ),
        ],
        /*
         * COMPUTED AT BOOT, never stored, and declared anyway.
         *
         * setupPaths() derives these from the configured public URL,
         * and RequestContainer/Browscap read them back. They have no
         * default -- and a key read on a module that HAS declared is a
         * key whose stored value would never be fetched. Declaring them static
         * says that deliberately rather than by omission, and keeps the
         * catalogue complete enough for the read sweep to need no exceptions.
         */
        'main_url'            => [ 'internal' => true ],
        'main_absolute_url'   => [ 'internal' => true ],
        'modules_url'         => [ 'internal' => true ],
        'rest_api_url'        => [ 'internal' => true ],
        'tracking_mode'       => [ 'internal' => true ],
        'trusted_proxies'     => [ 'config_constant' => 'OWA_TRUSTED_PROXIES', 'default' => [], 'description' => 'Proxies in front of OWA with public addresses, as a list of IP addresses and CIDR ranges. The client address is the first one, from the right of X-Forwarded-For and the connecting address, that is neither private nor listed here. A server that sends events with the PHP SDK forwards the visitor\'s address, so it must be listed. Empty by default.' ],
        'tracking_url'        => [ 'default' => '', 'description' => 'Where log.php is reached, ending in a slash, set by OWA_TRACKING_URL: the tracking tags and bundles send beacons there. Empty is the public URL.' ],
        // Set by each entry point (Core\RequestType: log.php tracking, cli.php cli), never stored.
        'request_type'        => [ 'default' => 'ui', 'internal' => true ],

        /*
         * The tracking intake, OWA_QUEUE_TRACKING_EVENTS.
         * Storable because the e2e queue suite persists it; no screen offers it.
         */
        'queue_tracking_events' => [ 'default' => false, 'storable' => true, 'autoload' => true, 'description' => 'Whether log.php queues each beacon for the drain-tracker-ingest job instead of writing it as it arrives. A collector always queues. The queue is the file queue unless a queue module is configured, such as AWS SQS by OWA_SQS_QUEUE_URL.' ],

        /*
         * The built tracker that last applied an update (Module::isUpToDate()):
         * a hash other than the build's (TrackerBundle::buildHash()) is an update
         * pending, which republishes the Profiles' bundles. The scheduler keeps
         * running meanwhile; only a schema behind stops it. No default, like
         * schema_version: an install with none from 1.x has an update pending.
         */
        'tracker_build' => [ 'storable' => true, 'autoload' => true, 'internal' => true ],
        'report_wrapper' => [ 'config_constant' => 'OWA_REPORT_WRAPPER', 'default' => 'wrapper_default.php', 'description' => 'The template that wraps OWA\'s admin and report pages. Default wrapper_default.php.' ],
        // Set by Update085 when it deleted the rows of 1.x settings nothing reads, so its down() can put them back.
        'retired_settings_before_085' => [ 'default' => [], 'storable' => true, 'internal' => true ],
        // Set by Update092: the 1.x goal rows it deleted, for its down().
        'retired_goals_before_092' => [ 'default' => [], 'storable' => true, 'internal' => true ],
        'cache_settings_before_086' => [ 'default' => [], 'storable' => true, 'internal' => true ],
        'hello_settings_before_091' => [ 'default' => [], 'storable' => true, 'internal' => true ],
        // Set by Update093: the names of the autoload indexes it dropped, for its down().
        'autoload_indexes_before_093' => [ 'default' => [], 'storable' => true, 'internal' => true ],
        // Set by Update100: the rows of the removed ns setting it deleted, for its down().
        'retired_settings_before_100' => [ 'default' => [], 'storable' => true, 'internal' => true ],
        // Set by Update098: the rows of the removed privacy and announcement settings it deleted, for its down().
        'retired_settings_before_098' => [ 'default' => [], 'storable' => true, 'internal' => true ],
        // Set by Update101: the rows of the removed settings it deleted, for its down().
        'retired_settings_before_101' => [ 'default' => [], 'storable' => true, 'internal' => true ],
        // Set by Update102: the auto_update_level rows of patch it changed to minor, for its down().
        'retired_settings_before_102' => [ 'default' => [], 'storable' => true, 'internal' => true ],
        // Set by Update104: the rows of the removed tracker_url_fragments setting it deleted, for its down().
        'retired_settings_before_104' => [ 'default' => [], 'storable' => true, 'internal' => true ],
        // Set by Update106: the SHA-256 of the OWA_SECRET lines it added to owa-config.php, for its down().
        'owa_secret_before_106' => [ 'default' => [], 'storable' => true, 'internal' => true ],
        // Set by Update108: the geolocation_service rows it deleted, for its down().
        'retired_settings_before_108' => [ 'default' => [], 'storable' => true, 'internal' => true ],
        // Set by Update109: where it wrote a filter as parts in users' versions of shipped reports, for its down().
        'filters_as_text_before_109' => [ 'default' => [], 'storable' => true, 'internal' => true ],
        // Set by Update110: each application password's scope, by lookup id, for its down().
        'app_password_scope_before_110' => [ 'default' => [], 'storable' => true, 'internal' => true ],
        // Set by Update111: saved definitions whose text its down() could not work out, for its down().
        'query_text_before_111' => [ 'default' => [], 'storable' => true, 'internal' => true ],
        'reserved_words' => [ 'config_constant' => 'OWA_RESERVED_WORDS', 'default' => [ 'do' => 'action' ], 'description' => 'Request parameters read under another name, as name => alias. By default a parameter named action is read as do.' ],
        'scheduled_jobs' => [ 'default' => [], 'description' => 'Changes to the scheduled jobs, keyed by job name: a different schedule or params, a job turned off, or a job of your own.' ],
        'server_role' => [ 'default' => 'full', 'description' => 'What this server does, set by OWA_SERVER_ROLE: full (everything, and the only role that runs the scheduler; the default), collector (receives beacons and queues them, with no database) or api (the REST API). A comma list combines roles, such as collector,api.' ],
        'session_length' => [ 'config_constant' => 'OWA_SESSION_LENGTH', 'default' => 1800, 'description' => 'How long a visitor can be inactive before their next event starts a new session, in seconds. Default 1800 (30 minutes).' ],
        /*
         * SPAM DETECTION (Classes\Spam). Every beacon is scored; one whose score
         * reaches spam_threshold is not stored. Install only: Spam\Score reads
         * the install's values, for every Profile alike. The level is mapped to
         * rule sets by Spam\RuleSets, and a module adjusts that mapping with the
         * spam_rule_sets filter; the screen offers levels only.
         */
        'spam_detection' => [
            'default'  => 'normal',
            'storable' => true,
            'autoload' => true,
            'type'     => 'select',
            'label'    => \OWA\Core\CoreAPI::t( 'Spam Detection' ),
            'description' =>
                \OWA\Core\CoreAPI::t( '<strong>Normal</strong> blocks requests whose user agent names a robot or crawler.<br>'
                . '<strong>Strict</strong> also checks that a request looks like it came from the browser it claims '
                . 'to be, from a page of your site, with an ordinary URL.' ),
            'options'  => [ 'normal' => \OWA\Core\CoreAPI::t( 'Normal' ), 'strict' => \OWA\Core\CoreAPI::t( 'Strict' ) ],
        ],
        'spam_threshold' => [
            'default'  => 5.0,
            'storable' => true,
            'autoload' => true,
            'type'     => 'text',
            'label'    => \OWA\Core\CoreAPI::t( 'Spam Threshold' ),
            'description' =>
                \OWA\Core\CoreAPI::t( 'A request whose spam score reaches this number is not recorded. Leave blank to record every '
                . 'request; each one still gets a score.' ),
            // 0.1 to 9999.9, at most one decimal place; blank for none.
            'pattern'  => '/^$|^(?:0\\.[1-9]|[1-9][0-9]{0,3}(?:\\.[0-9])?)$/',
            'pattern_problem' => \OWA\Core\CoreAPI::t( 'Spam Threshold is a number of at least 0.1 with at most one decimal place, or blank.' ),
        ],
        'start_page' => [ 'config_constant' => 'OWA_START_PAGE', 'default' => 'base.reportingHome', 'description' => 'The screen OWA opens after login, and when index.php is requested with no action. Default base.reportingHome.' ],
        /*
         * 'timezone' is a type of its own, not a select with 400 options in the
         * declaration. The list is the IANA zones grouped by country, built from
         * conf/country2Timezones.php at render time -- a declaration is a data
         * file and has no business carrying that.
         *
         * Install only. Each event's date parts are filed in this zone when it
         * is recorded, so Profiles in different zones would put rows of
         * different meanings in one cube (see the settings nav in
         * Module::registerAdminPanels()).
         */
        'timezone' => [
            'default'  => 'America/Los_Angeles',
            'storable' => true,
            'autoload' => true,
            'type'     => 'timezone',
            'label'    => \OWA\Core\CoreAPI::t( 'Reporting Timezone' ),
            'description' =>
                \OWA\Core\CoreAPI::t( 'The timezone reports count days in.<br><br><strong>Changing this is not '
                . 'retroactive.</strong> Each request is filed under a calendar day in the '
                . 'timezone in effect when it is recorded, so a change applies only to traffic '
                . 'recorded after it, and reports spanning the change mix the two. A day '
                . 'boundary can move by up to 21 hours.' ),
        ],
        'ua-regexes' => [ 'config_constant' => 'OWA_UA_REGEXES', 'default' => '', 'description' => 'The path of a user-agent regexes.php file to parse user agents with. Empty uses owa-data/conf/ua-parser/regexes.php if present, otherwise the patterns that ship with this release.' ],
        /*
         * THE TRACKING TAG. What a Profile's tracking bundle does,
         * baked in at publish as the tracker's own options and commands -- the
         * ones a snippet could push. These govern the tracker only: the server's
         * cookie_persistence and cookie_domain, above, are for OWA's own admin
         * cookies and are not read here.
         */
        // Publishing's last read-back of the cache header a bundle is served with. No screen edits it.
        'tracker_cache_headers' => [ 'default' => [], 'storable' => true, 'internal' => true ],
        // What stops a release before anything changes, while it lasts (Classes\AutoUpdate\Problem).
        'auto_update_problem' => [ 'default' => [], 'storable' => true, 'internal' => true ],
        'tracker_page_views' => [
            'default'  => true,
            'storable' => true,
            'scopes'   => [ 'install', 'property', 'profile' ],
            'type'     => 'boolean',
            'label'    => \OWA\Core\CoreAPI::t( 'Track Page Views' ),
            'description' => \OWA\Core\CoreAPI::t( 'Sends a page view when the page loads.' ),
        ],
        'tracker_clicks' => [
            'default'  => \OWA\Module\Base\Classes\TrackerDefaults::starts( 'trackClicks' ),
            'storable' => true,
            'scopes'   => [ 'install', 'property', 'profile' ],
            'type'     => 'boolean',
            'label'    => \OWA\Core\CoreAPI::t( 'Track Clicks' ),
            'description' => \OWA\Core\CoreAPI::t( 'Sends a click event for each click, with the element clicked and where the link led.' ),
        ],
        'tracker_forms' => [
            'default'  => \OWA\Module\Base\Classes\TrackerDefaults::starts( 'trackForms' ),
            'storable' => true,
            'scopes'   => [ 'install', 'property', 'profile' ],
            'type'     => 'boolean',
            'label'    => \OWA\Core\CoreAPI::t( 'Track Forms' ),
            'description' => \OWA\Core\CoreAPI::t( 'Sends an event when a visitor starts and when they submit a form.' ),
        ],
        'tracker_scroll' => [
            'default'  => \OWA\Module\Base\Classes\TrackerDefaults::starts( 'trackScroll' ),
            'storable' => true,
            'scopes'   => [ 'install', 'property', 'profile' ],
            'type'     => 'boolean',
            'label'    => \OWA\Core\CoreAPI::t( 'Track Scroll Depth' ),
            'description' => \OWA\Core\CoreAPI::t( 'Sends an event when the visitor scrolls a page, at the deepest scroll threshold reached, and another if they return to the page and scroll further.' ),
        ],
        'tracker_site_search' => [
            'default'  => \OWA\Module\Base\Classes\TrackerDefaults::starts( 'trackSiteSearch' ),
            'storable' => true,
            'scopes'   => [ 'install', 'property', 'profile' ],
            'type'     => 'boolean',
            'label'    => \OWA\Core\CoreAPI::t( 'Track Site Search' ),
            'description' => \OWA\Core\CoreAPI::t( 'Sends a search event when a page&rsquo;s URL carries one of the site search parameters.' ),
        ],
        'tracker_exceptions' => [
            'default'  => \OWA\Module\Base\Classes\TrackerDefaults::starts( 'trackExceptions' ),
            'storable' => true,
            'scopes'   => [ 'install', 'property', 'profile' ],
            'type'     => 'boolean',
            'label'    => \OWA\Core\CoreAPI::t( 'Track JavaScript Errors' ),
            'description' => \OWA\Core\CoreAPI::t( 'Sends an exception event for each uncaught JavaScript error on the page, once per page view for each message, source file and line. The browser\'s ResizeObserver loop notice is not sent.' ),
        ],
        'tracker_route_changes' => [
            'default'  => \OWA\Module\Base\Classes\TrackerDefaults::starts( 'trackRouteChanges' ),
            'storable' => true,
            'scopes'   => [ 'install', 'property', 'profile' ],
            'type'     => 'boolean',
            'label'    => \OWA\Core\CoreAPI::t( 'Track Route Changes' ),
            'description' => \OWA\Core\CoreAPI::t( 'For single-page applications: sends a page view when the URL changes without a page load.' ),
        ],
        'tracker_scroll_thresholds' => [
            'default'  => \OWA\Module\Base\Classes\TrackerDefaults::text( 'scrollThresholds' ),
            'storable' => true,
            'scopes'   => [ 'install', 'property', 'profile' ],
            'type'     => 'text',
            'label'    => \OWA\Core\CoreAPI::t( 'Scroll Thresholds' ),
            'description' => \OWA\Core\CoreAPI::t( 'The scroll depths, in percent of the page, that a page view\'s deepest point is reported at. Separate them with commas.' ),
            'pattern'  => '/^(100|[1-9][0-9]?)(\\s*,\\s*(100|[1-9][0-9]?))*$/',
            'pattern_problem' => \OWA\Core\CoreAPI::t( 'Scroll Thresholds is a comma-separated list of percentages from 1 to 100.' ),
        ],
        'tracker_site_search_params' => [
            'default'  => \OWA\Module\Base\Classes\TrackerDefaults::text( 'siteSearchParams' ),
            'storable' => true,
            'scopes'   => [ 'install', 'property', 'profile' ],
            'type'     => 'text',
            'label'    => \OWA\Core\CoreAPI::t( 'Site Search Parameters' ),
            'description' => \OWA\Core\CoreAPI::t( 'The URL parameters that carry a search term on your site. Separate them with commas.' ),
            'pattern'  => '/^[A-Za-z0-9_.\\-\\[\\]]+(\\s*,\\s*[A-Za-z0-9_.\\-\\[\\]]+)*$/',
            'pattern_problem' => \OWA\Core\CoreAPI::t( 'Site Search Parameters is a comma-separated list of URL parameter names.' ),
        ],
        'tracker_download_extensions' => [
            'default'  => \OWA\Module\Base\Classes\TrackerDefaults::text( 'downloadExtensions' ),
            'storable' => true,
            'scopes'   => [ 'install', 'property', 'profile' ],
            'type'     => 'text',
            'label'    => \OWA\Core\CoreAPI::t( 'Download File Extensions' ),
            'description' => \OWA\Core\CoreAPI::t( 'A click on a link to a file with one of these extensions is a download. Separate them with commas.' ),
            'pattern'  => '/^[A-Za-z0-9]+(\\s*,\\s*[A-Za-z0-9]+)*$/',
            'pattern_problem' => \OWA\Core\CoreAPI::t( 'Download File Extensions is a comma-separated list of file extensions, without the dot.' ),
        ],
        'tracker_visitor_cookie_days' => [
            'default'  => 364,
            'storable' => true,
            // Per Property: the visitor cookie is one per page, shared by every Profile on it.
            'scopes'   => [ 'install', 'property' ],
            'type'     => 'integer',
            'min'      => 0,
            'max'      => 400,
            'label'    => \OWA\Core\CoreAPI::t( 'Visitor Cookie Lifetime (days)' ),
            'description' => \OWA\Core\CoreAPI::t( 'How long the visitor cookie lasts after a visitor&rsquo;s last visit. '
                . '<strong>0 ends it when the browser closes</strong>, and each browser session then counts as a '
                . 'new visitor. At most 400.' ),
        ],
        'tracker_session_cookie_days' => [
            'default'  => 364,
            'storable' => true,
            'scopes'   => [ 'install', 'property', 'profile' ],
            'type'     => 'integer',
            'min'      => 0,
            'max'      => 400,
            'label'    => \OWA\Core\CoreAPI::t( 'Session Cookie Lifetime (days)' ),
            'description' => \OWA\Core\CoreAPI::t( 'How long the session cookie, which carries a visitor&rsquo;s session history, '
                . 'lasts after their last visit. 0 ends it when the browser closes. At most 400.' ),
        ],
        'tracker_cookie_domain' => [
            'default'  => '',
            'storable' => true,
            'autoload' => true,
            'scopes'   => [ 'install', 'property' ],
            'type'     => 'text',
            'label'    => \OWA\Core\CoreAPI::t( 'Tracker Cookie Domain' ),
            'description' => \OWA\Core\CoreAPI::t( 'The domain the tracker&rsquo;s cookies are set on, such as example.com to share '
                . 'them across its subdomains. Empty uses the page&rsquo;s own domain.' ),
            'pattern'  => '/^$|^\\.?[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?(\\.[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?)*$/',
            'pattern_problem' => \OWA\Core\CoreAPI::t( 'Tracker Cookie Domain is a domain name, such as example.com.' ),
        ],
        'tracker_honor_privacy_signals' => [
            'default'  => true,
            'storable' => true,
            'scopes'   => [ 'install', 'property', 'profile' ],
            'type'     => 'boolean',
            'label'    => \OWA\Core\CoreAPI::t( 'Honor Privacy Signals' ),
            'description' => \OWA\Core\CoreAPI::t( 'Leaves a browser that sends Do Not Track or Global Privacy Control untracked, '
                . 'and erases OWA&rsquo;s cookies in it. Off, those browsers are tracked like any other.' ),
        ],
        // A fact about the data, not a preference: the installation's
        // content-derived dimension ids are still 32-bit crc32 values. Set by
        // Update016 on an existing installation, removed by the migration
        // command once every id has been re-derived.
        'use_32bit_hash' => [ 'default' => false, 'storable' => true, 'internal' => true ],
        // Set by Update034 when it re-keyed an installation that arrived still
        // deriving 32-bit ids, so its down() can put them back.
        'use_32bit_hash_before_v2' => [ 'default' => false, 'storable' => true, 'internal' => true ],
        // Set by cmd=v1-drop. Update062's down() refuses once it is: with v1's
        // tables gone there is nothing to revert to.
        'v1_tables_dropped' => [ 'default' => false, 'storable' => true, 'internal' => true ],
        'user_id_illegal_chars' => [ 'config_constant' => 'OWA_USER_ID_ILLEGAL_CHARS', 'default' => [ ' ', ';', '\'', '"', '|', ')', '(' ], 'description' => 'Characters a user name may not contain.' ],
    ],
];
