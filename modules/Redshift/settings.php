<?php

/**
 * What this module stores, and what boot needs of it.
 *
 * Read from disk before any module object exists (Core\Module::settingsRegistry()).
 * is_active and schema_version are NOT here: Core\Module::settingsRegistry()
 * adds those to every module.
 *
 * No credentials. The Data API is reached with the AWS credentials
 * (Core\Aws). OWA has one login to the database, for builds and reports: a
 * Secrets Manager secret named by its ARN, a cluster's database user, or, on
 * a workgroup with neither, the IAM identity of those credentials. An ARN
 * names a secret without holding it.
 *
 * Autoloaded: a report reads cube_active to find its cube
 * (Classes\Redshift::cubeStores()), and the rest the moment that says Redshift.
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
            'description' => \OWA\Core\CoreAPI::t( 'The Redshift Serverless workgroup the reporting stores are created in.' ),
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
            'description' => \OWA\Core\CoreAPI::t( 'The provisioned cluster\'s identifier.' ),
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
            'description' => \OWA\Core\CoreAPI::t( 'The database the reporting stores are created in. Create it with COLLATE CASE_INSENSITIVE, so reports group and filter text as they do from MySQL.' ),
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
        'secret_arn' => [
            'config_constant' => 'OWA_REDSHIFT_SECRET_ARN',
            'default'  => '',
            'storable' => true,
            'autoload' => true,
            'type'     => 'text',
            'pattern'  => '/^$|^arn:aws[a-z-]*:secretsmanager:[a-z0-9-]+:\d{12}:secret:[A-Za-z0-9\/_+=.@-]+$/',
            'pattern_problem' => \OWA\Core\CoreAPI::t( 'Login secret is the ARN of a Secrets Manager secret.' ),
            'label'    => \OWA\Core\CoreAPI::t( 'Login secret' ),
            'description' => \OWA\Core\CoreAPI::t( 'The ARN of the Secrets Manager secret OWA logs in to the database with, for reporting updates and reports. Empty: on a workgroup, the IAM identity of the AWS credentials; on a cluster, the database user.' ),
        ],
        'db_user' => [
            'config_constant' => 'OWA_REDSHIFT_DB_USER',
            'default'  => '',
            'storable' => true,
            'autoload' => true,
            'type'     => 'text',
            'pattern'  => '/^$|^[A-Za-z0-9_.@$-]{1,128}$/',
            'pattern_problem' => \OWA\Core\CoreAPI::t( 'Database user is a database user name.' ),
            'label'    => \OWA\Core\CoreAPI::t( 'Database user' ),
            'description' => \OWA\Core\CoreAPI::t( 'On a cluster without a login secret: the database user OWA logs in as, with temporary credentials.' ),
        ],

        /*
         * The install's value is "every Property"; a Property's own value,
         * set in the list on the Redshift page, overrides it. A Property
         * switched on has its cube created there by the next build, from its
         * first day in raw. Its reports are read from Redshift once Redshift
         * is the default store on its Reporting Storage screen.
         */
        'cube_active' => [
            'default'  => false,
            'storable' => true,
            'autoload' => true,
            'scopes'   => [ 'install', 'property' ],
            'type'     => 'boolean',
            'label'    => \OWA\Core\CoreAPI::t( 'Redshift reporting store for every Property' ),
            'description' => \OWA\Core\CoreAPI::t( 'Creates a Redshift reporting store for every Property, and each reporting update writes its reporting data there. Off stops the writes; the store is not deleted. A Property in the list below can override it.' ),
        ],

        // The last access check, for the page (Classes\RedshiftCheck).
        'check' => [ 'default' => [], 'storable' => true, 'internal' => true ],
    ],
];
