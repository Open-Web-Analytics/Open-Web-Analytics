<?php
namespace OWA\Module\Base\Controller;

/**
 * POST base/v2/profiles/{profileId}/users: gives a user access to a
 * Profile's Property. 201 when the grant is made, 200 when the user had it.
 * edit_sites on the Property.
 */
class ProfileUserAddRestV2 extends \OWA\Core\Controller\Rest\V2 {

    use \OWA\Core\PropertyScopedAccess;
    use \OWA\Module\Base\Controller\Traits\UserRows;

    public function __construct( $params ) {

        $this->setRequiredCapability( 'edit_sites' );

        parent::__construct( $params );
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function params() {

        return [
            'profileId' => [
                'type'        => 'profile',
                'live'        => true,
                'required'    => true,
                'description' => 'The Profile: the path segment after profiles/. A grant on one Profile of a Property is a grant on the Property.',
            ],
            'userId' => [
                'type'        => 'user',
                'required'    => true,
                'description' => 'The user given access.',
            ],
        ];
    }

    /**
     * The Profile the path names, as PropertyScopedAccess reads a siteId: its
     * Property's access is checked, or the Profile's when it has none.
     * Without one, the siteId as every controller reads it.
     *
     * @return int|string|false
     */
    protected function getCurrentSiteId() {

        $profileId = (string) $this->param( 'profileId' );

        return $profileId !== '' ? $profileId : parent::getCurrentSiteId();
    }

    /**
     * { profileId, propertyId, user, granted }: granted is false when the
     * user had access already.
     *
     * @return array<string, mixed> answer()'s data
     */
    public function action() {

        $site = \OWA\Module\Base\Entity\Site::forSiteId( (string) $this->param( 'profileId' ) );
        $user = \OWA\Core\CoreAPI::entityFactory( 'base.user' );
        $user->load( (string) $this->param( 'userId' ), 'user_id' );

        $granted = ! self::hasGrant( $site->get( 'id' ), $user->get( 'id' ) );

        if ( $granted ) {

            $relation = \OWA\Core\CoreAPI::entityFactory( 'base.site_user' );
            $relation->set( 'user_id', $user->get( 'id' ) );
            $relation->set( 'site_id', $site->get( 'id' ) );
            $relation->save();
        }

        return $this->answer( $granted ? 201 : 200, null, [
            'profileId'  => (string) $site->get( 'site_id' ),
            'propertyId' => (string) $site->get( 'property_id' ),
            'user'       => self::userRow( $user ),
            'granted'    => $granted,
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
}
