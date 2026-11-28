<?php

/**
 * The module's scheduled jobs, job name => registration (see
 * Core\Module::registerJobsFromConfig() for the keys). Module::registerJobs()
 * registers each entry; a module's jobs are collected from active modules
 * only, so deactivating the module stops the fetch.
 *
 * Daily at a time each install derives. The ECB publishes a day's rates at
 * about 16:00 CET, and a row is converted at the rates of the day before its
 * own, so any time of day fetches them before they are needed. The retry
 * policy is the recurring default (Classes\RetryPolicy::RECURRING).
 */
return [

    'fetch-exchange-rates' => [
        'command'     => 'fetch-exchange-rates',
        'schedule'    => [ 'spread' => 'daily' ],
        'params'      => [],
        'description' => 'Fetches the European Central Bank\'s reference rates for the last 90 days, which revenue in '
          . 'other currencies is converted at. The first run fetches every day since 1999.',
    ],
];
