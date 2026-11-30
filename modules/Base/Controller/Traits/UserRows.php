<?php
namespace OWA\Module\Base\Controller\Traits;

/**
 * A user as REST v2 answers with one.
 */
trait UserRows {

    /**
     * The user's fields by their 2.0 names. The password, the reset key and
     * the session epoch are never among them.
     *
     * @param  \OWA\Core\Entity $user a base.user
     * @return array{userId: string, realName: string, emailAddress: string, role: string, created: int}
     */
    protected static function userRow( $user ) {

        return [
            'userId'       => (string) $user->get( 'user_id' ),
            'realName'     => (string) $user->get( 'real_name' ),
            'emailAddress' => (string) $user->get( 'email_address' ),
            'role'         => (string) $user->get( 'role' ),
            'created'      => (int) $user->get( 'creation_date' ),
        ];
    }
}
