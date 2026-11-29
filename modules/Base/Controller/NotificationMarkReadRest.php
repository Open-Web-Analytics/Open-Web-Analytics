<?php

namespace OWA\Module\Base\Controller;

use OWA\Module\Base\Classes\NotificationManager;

/**
 * POST v1/notifications/{id} -- one user has read one notification.
 *
 * Separate from dismissing because they are separate facts: reading clears the
 * badge and unbolds the headline while the notification STAYS in the list;
 * dismissing removes it. One route could not express both without a mode
 * parameter deciding which write happened, which is how a caller ends up
 * dismissing something it meant to mark read.
 *
 * The user id comes from the SESSION, never a parameter.
 */
class NotificationMarkReadRest extends \OWA\Core\AdminController {

    public function __construct($params) {

        parent::__construct($params);

        // See NotificationsRest for why this capability and not another.
        $this->setRequiredCapability('view_site_list');
        $this->setNonceRequired();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function params() {

        return [
            'notificationId' => [
                'type'        => 'string',
                'value'       => '<id>',
                'pattern'     => '/^-?[0-9]{1,20}$/',
                'pattern_problem' => \OWA\Core\CoreAPI::t( 'A notification id is a whole number.' ),
                'required'    => true,
                'description' => 'The notification to mark read.',
            ],
        ];
    }

    /**
     * 404 unless the notification exists and is addressed to the caller:
     * to everyone, or to them alone.
     *
     * @return mixed non-empty when it is not
     */
    protected function notFound() {

        if ( NotificationManager::isAddressedTo( $this->param( 'notificationId' ),
                \OWA\Core\CoreAPI::getCurrentUser()->getUserData( 'user_id' ) ) ) {

            return null;
        }

        $this->set( 'error_msg', [
            'headline' => \OWA\Core\CoreAPI::t( 'Not found.' ),
            'msg'      => \OWA\Core\CoreAPI::t( 'There is no notification with that id for this user.' ),
        ] );
        $this->restResponse( 404 );

        return $this->data;
    }

    public function action() {

        $refused = $this->notFound();

        if ( $refused ) {

            return $refused;
        }

        NotificationManager::markRead(
            $this->param( 'notificationId' ),
            \OWA\Core\CoreAPI::getCurrentUser()->getUserData( 'user_id' ) );
    }

    public function success() {

        $this->restResponse( 202 );
    }

    public function errorAction() {

        $this->restResponse( 422 );
    }
}
