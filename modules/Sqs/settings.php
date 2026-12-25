<?php

/**
 * What this module stores, and what boot needs of it.
 *
 * Read from disk before any module object exists -- see
 * Core\Module::settingsRegistry() for why that is forced rather than chosen.
 *
 * is_active and schema_version are NOT here. Core\Module::settingsRegistry()
 * adds those to every module, from mechanicalSettings().
 *
 * No credentials and no queue name. Credentials come from OWA_SQS_KEY /
 * OWA_SQS_SECRET / OWA_SQS_TOKEN or the shared OWA_AWS_* constants in
 * owa-config.php, or the AWS SDK's default chain (Core\Aws), never the database; the queue names are derived, or
 * OWA_SQS_QUEUE_URL names the queue (Classes\Sqs::queueName()).
 *
 * OWA_SQS_QUEUE_URL activates the module and makes sqs the tracking intake's
 * queue backend (Core\ModuleActivation).
 */
return [

    'module' => 'sqs',

    'activated_by'      => [ 'OWA_SQS_QUEUE_URL' ],
    'intake_queue_type' => 'sqs',

    'settings' => [

        /*
         * Read on log.php's path when the intake is sqs, so eager. No
         * default. OWA_SQS_REGION sets it. The region in OWA_SQS_QUEUE_URL
         * wins over a stored one; with neither, Base's aws_region (OWA_AWS_REGION
         * or the AWS page), then AWS_REGION
         * or AWS_DEFAULT_REGION in the environment
         * (Classes\Sqs::region()). The region in an AWS profile is not read.
         */
        'region' => [
            'config_constant' => 'OWA_SQS_REGION',
            'storable'    => true,
            'autoload'    => true,
            'type'        => 'text',
            'pattern'     => '/^[a-z]{2}(-gov)?-[a-z]+-\d$/',
            'pattern_problem' => \OWA\Core\CoreAPI::t( 'An AWS region looks like us-east-1.' ),
            'label'       => \OWA\Core\CoreAPI::t( 'AWS Region' ),
            'description' => \OWA\Core\CoreAPI::t( 'The region the tracker-ingest queues live in, such as us-east-1. Empty: the default region on the AWS page.' ),
        ],

        /*
         * The last provisioning outcome -- ok, at, error, queue URLs -- for
         * the settings screen. Written by Classes\Sqs::provision(), never by
         * a form.
         */
        'provisioned' => [
            'storable' => true,
            'internal' => true,
        ],
    ],
];
