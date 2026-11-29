<?php
namespace OWA\Module\Base\Controller;

/**
 * DELETE v1/users/<user_id>: 202 when the user was deleted; 404 when there is
 * no such user, 422 when the delete is refused, 500 when it failed.
 */
class DeleteUserRest extends \OWA\Module\Base\Controller\UsersDelete {

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function params() {

        return [
            'user_id' => [
                'type'        => 'string',
                'value'       => '<user id>',
                'required'    => true,
                'description' => 'The user to delete.',
            ],
        ];
    }

    public function success() {

        $this->restResponse( 202 );
    }

    public function errorAction() {

        $status = [
            \OWA\Module\Base\Classes\UserManager::NO_SUCH_USER  => 404,
            \OWA\Module\Base\Classes\UserManager::DELETE_FAILED => 500,
        ];

        $this->restResponse( $status[ $this->refusal ] ?? 422 );
    }
}
