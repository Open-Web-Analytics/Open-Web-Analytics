<?php
namespace OWA\Module\Base\Controller;

/**
 * POST base/v2/users: adds a user and sends them an invitation to set
 * their password. 201 with the user; 422 when one is refused. edit_users.
 */
class AddUserRestV2 extends \OWA\Core\Controller\Rest\V2 {

    use \OWA\Module\Base\Controller\Traits\UserRows;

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
                'description' => 'The user name the new user signs in with. Not in use by another user.',
            ],
            'emailAddress' => [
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
            'realName' => [
                'type'        => 'string',
                'value'       => '<text>',
                'description' => 'The user\'s name.',
            ],
        ];
    }

    /**
     * @return void
     */
    public function validate() {

        $userId = trim( (string) $this->param( 'userId' ) );
        $email  = trim( (string) $this->param( 'emailAddress' ) );

        $this->addValidation( 'userId', $userId, 'userName', [ 'stopOnError' => true ] );
        $this->addValidation( 'userId', $userId, 'entityDoesNotExist',
            [ 'entity' => 'base.user', 'column' => 'user_id', 'errorMsg' => $this->getMsg( 3001 ) ] );
        $this->addValidation( 'emailAddress', $email, 'entityDoesNotExist',
            [ 'entity' => 'base.user', 'column' => 'email_address', 'errorMsg' => $this->getMsg( 3009 ) ] );
    }

    /**
     * 201 with the user and invitationSent, whether the invitation was mailed.
     *
     * @return array<string, mixed> answer()'s data
     */
    public function action() {

        $user = $this->createUser( [
            'user_id'       => trim( (string) $this->param( 'userId' ) ),
            'real_name'     => (string) $this->param( 'realName' ),
            'role'          => (string) $this->param( 'role' ),
            'email_address' => trim( (string) $this->param( 'emailAddress' ) ),
        ] );

        if ( ! $user ) {

            return $this->answer( 422, \OWA\Core\CoreAPI::t( 'The user was not added. The error log says why.' ) );
        }

        $ed    = \OWA\Core\CoreAPI::getEventDispatch();
        $event = $ed->makeEvent( 'base.new_user_account' );
        $event->setProperties( [
            'user_id'       => $user->get( 'user_id' ),
            'email_address' => $user->get( 'email_address' ),
            'real_name'     => $user->get( 'real_name' ),
            'role'          => $user->get( 'role' ),
            'temp_passkey'  => $user->get( 'temp_passkey' ),
        ] );
        $ed->notify( $event );

        return $this->answer( 201, null, self::userRow( $user ) + [ 'invitationSent' => $event->get( 'mail_sent' ) === true ] );
    }

    /**
     * @param  array<string, string> $user_params user_id, real_name, role, email_address
     * @return \OWA\Module\Base\Entity\User|false the user, or false when none was made
     */
    protected function createUser( array $user_params ) {

        return ( new \OWA\Module\Base\Classes\UserManager() )->createNewUser( $user_params );
    }
}
