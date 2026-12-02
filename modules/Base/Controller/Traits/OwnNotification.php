<?php
namespace OWA\Module\Base\Controller\Traits;

use OWA\Module\Base\Classes\NotificationManager;

/**
 * One notification of the signed-in user's, by notificationId: what
 * base.notificationMarkReadAjax and base.notificationDismissAjax write.
 * The user is the session's; there is no user parameter.
 */
trait OwnNotification {

    /**
     * @param array<string, mixed> $params
     */
    public function __construct( $params ) {

        // Any signed-in user (NotificationsAjax).
        $this->setRequiredCapability( 'view_site_list' );
        $this->setSignInRequired();

        parent::__construct( $params );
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
                'description' => 'The notification.',
            ],
        ];
    }

    /**
     * Writes ownNotificationWrite() for the user; 404 unless the notification
     * is addressed to them, to everyone or to them alone.
     *
     * @return array<string, mixed> answer()'s data
     */
    public function action() {

        $id     = (string) $this->param( 'notificationId' );
        $userId = \OWA\Core\CoreAPI::getCurrentUser()->getUserData( 'user_id' );

        if ( ! NotificationManager::isAddressedTo( $id, $userId ) ) {

            return $this->answer( 404, \OWA\Core\CoreAPI::t( 'There is no notification with that id for this user.' ) );
        }

        $this->ownNotificationWrite( $id, (string) $userId );

        return $this->answer( 200, null, [ 'notificationId' => $id ] );
    }

    /**
     * @param  string $id
     * @param  string $userId
     * @return void
     */
    abstract protected function ownNotificationWrite( $id, $userId );
}
