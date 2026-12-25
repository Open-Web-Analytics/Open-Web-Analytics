<?php

/**
 * What this module stores, and what boot needs of it.
 *
 * Read from disk before any module object exists (Core\Module::settingsRegistry()).
 * is_active and schema_version are NOT here: Core\Module::settingsRegistry()
 * adds those to every module.
 *
 * No credentials. The Data API is reached with the AWS credentials
 * (Core\Aws); a login to the database is a Secrets Manager secret named by
 * its ARN, a cluster's database user, or, on a workgroup with neither, the
 * IAM identity of those credentials. An ARN names a secret without holding it.
 *
 * Autoloaded: a report reads cube_store to find its cube (Module::cubeStore()),
 * and the rest the moment that says Redshift.
 */
return [

    'module' => 'redshift',

    'settings' => [

        'workgroup' => [
            'config_constant' => 'OWA_REDSHIFT_WORKGROUP',
            'default'  => '',
            'storable' => true,
            'autoload' => true,
            'type'     => 'text',
            'pattern'  => '/^$|^[a-z0-9-]{3,64}$/',
            'pattern_problem' => \OWA\Core\CoreAPI::t( 'Workgroup is a Redshift Serverless workgroup name: 3 to 64 lower-case letters, digits and hyphens.' ),
            'label'    => \OWA\Core\CoreAPI::t( 'Workgroup' ),
            'description' => \OWA\Core\CoreAPI::t( 'The Redshift Serverless workgroup the reporting cubes are kept in. Set this or a cluster.' ),
        ],
        'cluster' => [
            'config_constant' => 'OWA_REDSHIFT_CLUSTER',
            'default'  => '',
            'storable' => true,
            'autoload' => true,
            'type'     => 'text',
            'pattern'  => '/^$|^[a-z][a-z0-9-]{0,62}$/',
            'pattern_problem' => \OWA\Core\CoreAPI::t( 'Cluster is a cluster identifier: a lower-case letter, then up to 62 lower-case letters, digits and hyphens.' ),
            'label'    => \OWA\Core\CoreAPI::t( 'Cluster' ),
            'description' => \OWA\Core\CoreAPI::t( 'A provisioned cluster\'s identifier, in place of a workgroup.' ),
        ],
        'database' => [
            'config_constant' => 'OWA_REDSHIFT_DATABASE',
            'default'  => '',
            'storable' => true,
            'autoload' => true,
            'type'     => 'text',
            'pattern'  => '/^$|^[a-z_][a-z0-9_$]{0,126}$/',
            'pattern_problem' => \OWA\Core\CoreAPI::t( 'Database is a database name: lower-case letters, digits, _ and $, not starting with a digit.' ),
            'label'    => \OWA\Core\CoreAPI::t( 'Database' ),
            'description' => \OWA\Core\CoreAPI::t( 'The database the cubes are kept in. Create it with COLLATE CASE_INSENSITIVE, so reports group and filter text as they do from MySQL.' ),
        ],
        'region' => [
            'config_constant' => 'OWA_REDSHIFT_REGION',
            'default'  => '',
            'storable' => true,
            'autoload' => true,
            'type'     => 'text',
            'pattern'  => '/^$|^[a-z]{2}(-gov)?-[a-z]+-\d$/',
            'pattern_problem' => \OWA\Core\CoreAPI::t( 'Region is an AWS region, such as us-east-1.' ),
            'label'    => \OWA\Core\CoreAPI::t( 'Region' ),
            'description' => \OWA\Core\CoreAPI::t( 'The region of the workgroup or cluster, such as us-east-1. Empty: the default region on the AWS page.' ),
        ],
        'read_secret_arn' => [
            'config_constant' => 'OWA_REDSHIFT_READ_SECRET_ARN',
            'default'  => '',
            'storable' => true,
            'autoload' => true,
            'type'     => 'text',
            'pattern'  => '/^$|^arn:aws[a-z-]*:secretsmanager:[a-z0-9-]+:\d{12}:secret:[A-Za-z0-9\/_+=.@-]+$/',
            'pattern_problem' => \OWA\Core\CoreAPI::t( 'Reports login secret is the ARN of a Secrets Manager secret.' ),
            'label'    => \OWA\Core\CoreAPI::t( 'Reports login secret' ),
            'description' => \OWA\Core\CoreAPI::t( 'The ARN of the Secrets Manager secret reports log in with: a database user that may only read. Empty: on a workgroup, the IAM identity of the AWS credentials; on a cluster, the reports database user.' ),
        ],
        'read_db_user' => [
            'config_constant' => 'OWA_REDSHIFT_READ_DB_USER',
            'default'  => '',
            'storable' => true,
            'autoload' => true,
            'type'     => 'text',
            'pattern'  => '/^$|^[A-Za-z0-9_.@$-]{1,128}$/',
            'pattern_problem' => \OWA\Core\CoreAPI::t( 'Reports database user is a database user name.' ),
            'label'    => \OWA\Core\CoreAPI::t( 'Reports database user' ),
            'description' => \OWA\Core\CoreAPI::t( 'On a cluster without a reports login secret: the database user reports log in as, with temporary credentials.' ),
        ],
        'load_secret_arn' => [
            'config_constant' => 'OWA_REDSHIFT_LOAD_SECRET_ARN',
            'default'  => '',
            'storable' => true,
            'autoload' => true,
            'type'     => 'text',
            'pattern'  => '/^$|^arn:aws[a-z-]*:secretsmanager:[a-z0-9-]+:\d{12}:secret:[A-Za-z0-9\/_+=.@-]+$/',
            'pattern_problem' => \OWA\Core\CoreAPI::t( 'Build login secret is the ARN of a Secrets Manager secret.' ),
            'label'    => \OWA\Core\CoreAPI::t( 'Build login secret' ),
            'description' => \OWA\Core\CoreAPI::t( 'The ARN of the secret the cube build logs in with: a database user that may create, load and alter the cubes. Empty, with no build database user either: the reports login.' ),
        ],
        'load_db_user' => [
            'config_constant' => 'OWA_REDSHIFT_LOAD_DB_USER',
            'default'  => '',
            'storable' => true,
            'autoload' => true,
            'type'     => 'text',
            'pattern'  => '/^$|^[A-Za-z0-9_.@$-]{1,128}$/',
            'pattern_problem' => \OWA\Core\CoreAPI::t( 'Build database user is a database user name.' ),
            'label'    => \OWA\Core\CoreAPI::t( 'Build database user' ),
            'description' => \OWA\Core\CoreAPI::t( 'On a cluster without a build login secret: the database user the build logs in as.' ),
        ],
        'copy_role_arn' => [
            'config_constant' => 'OWA_REDSHIFT_COPY_ROLE_ARN',
            'default'  => '',
            'storable' => true,
            'autoload' => true,
            'type'     => 'text',
            'pattern'  => '/^$|^arn:aws[a-z-]*:iam::\d{12}:role\/[\w+=,.@\/-]{1,512}$/',
            'pattern_problem' => \OWA\Core\CoreAPI::t( 'COPY role is the ARN of an IAM role.' ),
            'label'    => \OWA\Core\CoreAPI::t( 'COPY role' ),
            'description' => \OWA\Core\CoreAPI::t( 'The ARN of the IAM role Redshift reads the build\'s files from S3 with, associated with the workgroup\'s namespace or the cluster. With it and a bucket on the AWS page, each day is loaded by COPY; without either, by INSERT, which suits small sites.' ),
        ],

        /*
         * Install default, and each Property's own choice on its screen. A
         * Property switched to Redshift has its cube created there by the next
         * build, from its first day in raw; its MySQL cube is left as it is.
         */
        'cube_store' => [
            'default'  => false,
            'storable' => true,
            'autoload' => true,
            'scopes'   => [ 'install', 'property' ],
            'type'     => 'boolean',
            'label'    => \OWA\Core\CoreAPI::t( 'Keep reports in Redshift' ),
            'description' => \OWA\Core\CoreAPI::t( 'Reports are read from a cube in Redshift, which the scheduler builds and keeps up to date. Switched on, the next build creates the cube there from the first day of data; until it has caught up, reports cover less.' ),
        ],

        // The last Check access, for the page (Classes\RedshiftCheck).
        'check' => [ 'default' => [], 'storable' => true, 'internal' => true ],
    ],
];
