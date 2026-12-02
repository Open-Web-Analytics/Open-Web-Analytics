<?php

namespace OWA\Module\Base\Controller;

use OWA\Module\Base\Classes\NotificationManager;

/**
 * base.notificationsAjax: the notifications the signed-in user has not
 * dismissed, for the header's bell (owa.header.js), which counts the unread
 * ones for its badge.
 *
 * The user is the session's; there is no user parameter.
 */
class NotificationsAjax extends \OWA\Core\Controller\Ajax {

    public function __construct( $params ) {

        /*
         * view_site_list: held by every signed-in role. An install may grant
         * it to `everyone` too, so signing in is required as well. A
         * notification is about no Property, so no access list is checked.
         */
        $this->setRequiredCapability( 'view_site_list' );
        $this->setSignInRequired();

        parent::__construct( $params );
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function params() {

        return [];
    }

    /**
     * { notifications: [ { id, read, type, severity, title, excerpt, url, published_at } ] }:
     * every undismissed one, up to NotificationManager::MAX_ROWS. The badge
     * is the number of unread ones in the list.
     *
     * @return array<string, mixed> answer()'s data
     */
    public function action() {

        $userId = \OWA\Core\CoreAPI::getCurrentUser()->getUserData( 'user_id' );
        $out    = [];

        foreach ( NotificationManager::undismissedFor( $userId, NotificationManager::MAX_ROWS ) as $row ) {

            $out[] = [
                'id'           => $row['id'],
                'read'         => ! empty( $row['read'] ),
                'type'         => ( $row['type'] ?? '' ) ?: NotificationManager::TYPE_GENERAL,
                // info, warning, security or critical; '' on a release announcement.
                'severity'     => (string) ( $row['severity'] ?? '' ),
                'title'        => $row['title'],
                // The stored excerpt, else one made from the body.
                'excerpt'      => ( $row['excerpt'] ?? '' ) !== ''
                                    ? $row['excerpt']
                                    : NotificationManager::excerpt( $row['body'] ?? '' ),
                'url'          => $row['url'],
                'published_at' => (int) $row['published_at'],
            ];
        }

        return $this->answer( 200, null, [ 'notifications' => $out ] );
    }
}
