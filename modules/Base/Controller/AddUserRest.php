<?php
namespace OWA\Module\Base\Controller;

/**
 * POST v1/users: 201 with the new user; 422 when UsersAdd refuses or cannot
 * add them.
 */
class AddUserRest extends \OWA\Module\Base\Controller\UsersAdd {

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function params() {

        return [
            'user_id' => [
                'type'        => 'string',
                'value'       => '<user id>',
                'required'    => true,
                'description' => 'The new user\'s user name. Not in use by another user, and only of the characters a user name allows.',
            ],
            'email_address' => [
                'type'        => 'email',
                'required'    => true,
                'description' => 'Where the invitation is sent. Not in use by another user.',
            ],
            'role' => [
                'type'        => 'select',
                'options'     => \OWA\Core\CoreAPI::getAssignableRoles(),
                'required'    => true,
                'description' => 'A role named in the capabilities setting, other than everyone.',
            ],
            'real_name' => [
                'type'        => 'string',
                'value'       => '<text>',
                'description' => 'The user\'s name.',
            ],
        ];
    }

    public function success() {

        $this->restResponse( 201, 'user' );
    }

    public function errorAction() {

        $this->restResponse( 422, 'user' );
    }
}
