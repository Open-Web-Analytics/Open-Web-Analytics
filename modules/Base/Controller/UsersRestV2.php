<?php
namespace OWA\Module\Base\Controller;

/**
 * GET base/v2/users: every user, by user name. edit_users.
 */
class UsersRestV2 extends \OWA\Core\Controller\Rest\V2 {

    use \OWA\Module\Base\Controller\Traits\UserRows;

    public function __construct( $params ) {

        $this->setRequiredCapability( 'edit_users' );

        parent::__construct( $params );
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function params() {

        return [];
    }

    /**
     * @return array<string, mixed> answer()'s data
     */
    public function action() {

        $db = \OWA\Core\CoreAPI::dbSingleton();
        $db->selectFrom( \OWA\Core\CoreAPI::entityFactory( 'base.user' )->getTableName() );
        $db->selectColumn( '*' );
        $db->orderBy( 'user_id', 'ASC' );

        $rows = [];

        foreach ( (array) \OWA\Core\CoreAPI::loadEntitiesFromArray( (array) $db->getAllRows(), 'base.user' ) as $user ) {

            $rows[] = self::userRow( $user );
        }

        return $this->answer( 200, null, $rows );
    }
}
