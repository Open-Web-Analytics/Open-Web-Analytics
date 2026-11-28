<?php
namespace OWA\Module\Base\Controller;

/**
 * POST v1/siteUsers: gives a user access to a Profile. A grant the user has
 * already is not made again.
 */
class SiteAddAllowedUserRest extends \OWA\Core\AdminController {

    // edit_sites, and access to the Property of the Profile the request names.
    use \OWA\Core\PropertyScopedAccess;

    /** @var bool whether action() made the grant, rather than finding it */
    protected $granted = false;

    public function __construct($params) {

        $this->setRequiredCapability('edit_sites');

        /*
         * Reached through index.php as well as the REST route, where a signed-in
         * admin's cookie alone must not be enough: a link they followed could grant
         * anyone access to any site. The REST route checks its own nonce for a
         * cookie sign-in, and none for an application password.
         */
        $this->setNonceRequired();

        parent::__construct($params);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function params() {

        return [
            'siteId' => [
                'type'        => 'profile',
                'required'    => true,
                'description' => 'The Profile to give the user access to. A grant on one Profile of a Property is a grant on the Property.',
            ],
            'user_id' => [
                'type'        => 'user',
                'required'    => true,
                'description' => 'The user given access.',
            ],
        ];
    }

    /**
     * An archived Profile takes no grant: archived Profiles give no access.
     * params() has checked that both exist.
     *
     * @return void
     */
    public function validate() {

        $this->addValidation( 'siteId', $this->param( 'siteId' ), 'profileState', [ 'live' => true ] );
    }

    /**
     * The grant, unless the user has it already: 201 when it is made, 200
     * when it was there.
     *
     * @return mixed non-empty when the Profile or the user is not there
     */
    public function action() {

        $s = \OWA\Module\Base\Entity\Site::forSiteId( $this->param( 'siteId' ) );

        $u = \OWA\Core\CoreAPI::entityFactory( 'base.user' );
        $u->load( $this->param( 'user_id' ), 'user_id' );

        // Never a relation with an unresolved foreign key; params() has
        // already refused names of neither.
        if ( ! $s->wasPersisted() || ! $u->wasPersisted() ) {

            $this->set( 'response', [ 'error' => \OWA\Core\CoreAPI::t( 'The site or user does not exist.' ) ] );
            $this->errorAction();

            // Non-empty, so finishActionCall() does not go on to success().
            return $this->data;
        }

        $this->granted = ! self::hasGrant( $s->get( 'id' ), $u->get( 'id' ) );

        if ( $this->granted ) {

            $relation = \OWA\Core\CoreAPI::entityFactory( 'base.site_user' );
            $relation->set( 'user_id', $u->get( 'id' ) );
            $relation->set( 'site_id', $s->get( 'id' ) );
            $relation->save();
        }

        $this->set( 'response', [

            'site'          => $s->getPublicProperties(),
            'allowed_user'  => $u->getPublicProperties()
        ] );
    }

    /**
     * Whether owa_site_user has this Profile and user's row.
     *
     * @param  int|string $site_numeric_id the Profile's id, not its site_id
     * @param  int|string $user_numeric_id the user's id
     * @return bool
     */
    public static function hasGrant( $site_numeric_id, $user_numeric_id ) {

        return (bool) \OWA\Core\CoreAPI::dbSingleton()->get_row( sprintf(
            'SELECT 1 AS found FROM %s WHERE site_id = ? AND user_id = ?',
            \OWA\Core\CoreAPI::entityFactory( 'base.site_user' )->getTableName() ),
            [ $site_numeric_id, $user_numeric_id ] );
    }

    public function success() {

        $this->restResponse( $this->granted ? 201 : 200, 'response' );
    }

    public function errorAction() {

        $this->restResponse( 422, 'response' );
    }

}
