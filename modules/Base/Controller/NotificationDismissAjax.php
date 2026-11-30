<?php

namespace OWA\Module\Base\Controller;

/**
 * base.notificationDismissAjax: the signed-in user is done with a
 * notification. It leaves their list.
 */
class NotificationDismissAjax extends \OWA\Core\Controller\Ajax {

    use \OWA\Module\Base\Controller\Traits\OwnNotification;

    /**
     * @param  string $id
     * @param  string $userId
     * @return void
     */
    protected function ownNotificationWrite( $id, $userId ) {

        \OWA\Module\Base\Classes\NotificationManager::dismiss( $id, $userId );
    }
}
