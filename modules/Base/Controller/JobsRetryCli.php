<?php
namespace OWA\Module\Base\Controller;

/** cli.php cmd=jobs-retry: see JobsCli. */
class JobsRetryCli extends JobsCli {

    /** See \OWA\Core\Controller\Cli::usage(). */
    public static function usage() {

        return [
            'description' => 'Makes a failed one-off job due now, with its attempts cleared.',
            'arguments'   => [
                'id' => [
                    'type'            => 'string',
                    'value'           => '<id|all>',
                    'pattern'         => '/^(?:[1-9][0-9]*|all)$/',
                    'pattern_problem' => 'Needs a job id, a whole number, or all.',
                    'required'        => true,
                    'description' => 'The job to retry, or all for every failed job.',
                ],
            ],
        ];
    }

    const MODE = 'retry';
}
