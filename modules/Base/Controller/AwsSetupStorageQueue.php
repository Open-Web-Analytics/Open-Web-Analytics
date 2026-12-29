<?php
namespace OWA\Module\Base\Controller;

/**
 * The AWS page's Set up: queues cmd=aws-setup-storage, so the scheduler sets
 * the working area up with the install owner's credentials.
 */
class AwsSetupStorageQueue extends \OWA\Core\AdminController {

    public function __construct( $params ) {

        $this->setRequiredCapability( 'edit_settings' );
        $this->setNonceRequired();

        parent::__construct( $params );
    }

    public function action() {

        $queued = \OWA\Module\Base\Classes\JobQueue::enqueue( 'aws-setup-storage', [], 'aws-screen:setup' );

        $this->set( $queued ? 'status_code' : 'error_code', $queued ? 3314 : 3316 );
        $this->setRedirectAction( 'base.optionsAws' );
    }
}
