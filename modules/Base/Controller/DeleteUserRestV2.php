<?php
namespace OWA\Module\Base\Controller;

/**
 * DELETE base/v2/users/{userId}: deletes a user. 200 when deleted; 404 when
 * there is no such user, 422 when the delete is refused (the last
 * administrator, or the caller themselves), 500 when it failed. edit_users.
 */
class DeleteUserRestV2 extends \OWA\Core\Controller\Rest\V2 {

    public function __construct( $params ) {

        $this->setRequiredCapability( 'edit_users' );

        parent::__construct( $params );
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function params() {

        return [
            'userId' => [
                'type'        => 'string',
                'value'       => '<user name>',
                'required'    => true,
                'description' => 'The user to delete: the path segment after users/.',
            ],
        ];
    }

    /**
     * @return array<string, mixed> answer()'s data
     */
    public function action() {

        $userId  = (string) $this->param( 'userId' );
        $acting  = (string) \OWA\Core\CoreAPI::getCurrentUser()->getUserData( 'user_id' );
        $manager = $this->userManager();

        $refusal = $manager->userExists( $userId )
            ? $manager->deleteRefusal( $userId, $acting )
            : \OWA\Module\Base\Classes\UserManager::NO_SUCH_USER;

        if ( ! $refusal && ! $manager->deleteUser( $userId, $acting ) ) {

            $refusal = \OWA\Module\Base\Classes\UserManager::DELETE_FAILED;
        }

        if ( $refusal ) {

            $status = [
                \OWA\Module\Base\Classes\UserManager::NO_SUCH_USER  => 404,
                \OWA\Module\Base\Classes\UserManager::DELETE_FAILED => 500,
            ];

            return $this->answer( $status[ $refusal ] ?? 422, $this->getMsg( $refusal ) );
        }

        return $this->answer( 200, null, [ 'userId' => $userId ] );
    }

    /**
     * @return \OWA\Module\Base\Classes\UserManager
     */
    protected function userManager() {

        return new \OWA\Module\Base\Classes\UserManager();
    }
}
