<?php
namespace OWA\Module\Redshift\Controller;

/**
 * The Redshift page's Check readiness: queues cmd=redshift-check, so the
 * scheduler checks with the credentials a build uses.
 */
class RedshiftCheckQueue extends \OWA\Core\AdminController {

    public function __construct( $params ) {

        $this->setRequiredCapability( 'edit_settings' );
        $this->setNonceRequired();

        parent::__construct( $params );
    }

    public function action() {

        $queued = \OWA\Module\Base\Classes\JobQueue::enqueue( 'redshift-check', [], 'redshift-screen:check' );

        $this->set( $queued ? 'status_code' : 'error_code', $queued ? 3314 : 3316 );
        $this->setRedirectAction( 'redshift.optionsRedshift' );
    }
}
