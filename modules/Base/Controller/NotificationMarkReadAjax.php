<?php

namespace OWA\Module\Base\Controller;

/**
 * base.notificationMarkReadAjax: the signed-in user has read a notification.
 * It stays in their list and stops counting towards the bell's badge.
 */
class NotificationMarkReadAjax extends \OWA\Core\Controller\Ajax {

    use \OWA\Module\Base\Controller\Traits\OwnNotification;

    /**
     * @param  string $id
     * @param  string $userId
     * @return void
     */
    protected function ownNotificationWrite( $id, $userId ) {

        \OWA\Module\Base\Classes\NotificationManager::markRead( $id, $userId );
    }
}
