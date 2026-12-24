<?php

/**
 * Defines the AWS constants a mode names (tests/CoreAwsTest.php), and prints
 * what Core\Aws makes of them as one JSON line. No boot: Core\Aws reads
 * constants and the environment only.
 *
 *   php aws_config_probe.php <mode>
 *
 *   none     no constant, and no region in the environment
 *   env      AWS_REGION in the environment
 *   shared   OWA_AWS_KEY, OWA_AWS_SECRET and OWA_AWS_REGION
 *   module   the shared ones, and OWA_PROBE_KEY, OWA_PROBE_SECRET and
 *            OWA_PROBE_TOKEN for a module
 */

$mode = $argv[1] ?? '';

putenv( 'AWS_REGION' );
putenv( 'AWS_DEFAULT_REGION' );

if ( $mode === 'env' ) {
    putenv( 'AWS_REGION=ap-south-1' );
}

if ( in_array( $mode, [ 'shared', 'module' ], true ) ) {
    define( 'OWA_AWS_KEY', 'AKIASHAREDEXAMPLE' );
    define( 'OWA_AWS_SECRET', 'shared-secret' );
    define( 'OWA_AWS_REGION', 'eu-west-3' );
}

if ( $mode === 'module' ) {
    define( 'OWA_PROBE_KEY', 'ASIAMODULEEXAMPLE' );
    define( 'OWA_PROBE_SECRET', 'module-secret' );
    define( 'OWA_PROBE_TOKEN', 'module-session-token' );
}

require dirname( __DIR__, 2 ) . '/vendor/autoload.php';

// What a module passes: its own constants, read by name.
$own = [
    'OWA_PROBE_KEY'    => defined( 'OWA_PROBE_KEY' ) ? OWA_PROBE_KEY : '',
    'OWA_PROBE_SECRET' => defined( 'OWA_PROBE_SECRET' ) ? OWA_PROBE_SECRET : '',
    'OWA_PROBE_TOKEN'  => defined( 'OWA_PROBE_TOKEN' ) ? OWA_PROBE_TOKEN : '',
];

echo 'PROBE ' . json_encode( [
    'shared'        => \OWA\Core\Aws::credentials(),
    'module'        => \OWA\Core\Aws::credentials( $own ),
    'shared_source' => \OWA\Core\Aws::credentialSource(),
    'module_source' => \OWA\Core\Aws::credentialSource( $own ),
    'region'        => \OWA\Core\Aws::defaultRegion(),
    'args'          => \OWA\Core\Aws::clientArgs( [ 'region' => 'us-east-1' ], $own ),
] ) . "\n";
