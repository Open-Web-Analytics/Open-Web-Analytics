<?php
namespace OWA\Module\Base\Controller;

/**
 * The AWS page's Check access: queues cmd=aws-check, so the scheduler checks
 * with the install owner's credentials, the ones that write the files.
 */
class AwsCheckQueue extends \OWA\Core\AdminController {

    public function __construct( $params ) {

        $this->setRequiredCapability( 'edit_settings' );
        $this->setNonceRequired();

        parent::__construct( $params );
    }

    public function action() {

        $queued = \OWA\Module\Base\Classes\JobQueue::enqueue( 'aws-check', [], 'aws-screen:check' );

        $this->set( $queued ? 'status_code' : 'error_code', $queued ? 3314 : 3316 );
        $this->setRedirectAction( 'base.optionsAws' );
    }
}
