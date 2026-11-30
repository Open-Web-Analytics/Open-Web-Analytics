<?php
namespace OWA\Module\Base\Controller;

/**
 * POST base/v1/sites: adds a Profile (Traits\ProfilesCreate), with the v1
 * names.
 */
class AddSiteRest extends \OWA\Core\Controller\Rest\V1 {

    use \OWA\Module\Base\Controller\Traits\ProfilesCreate {
        \OWA\Module\Base\Controller\Traits\ProfilesCreate::params as profilesParams;
    }

    /**
     * The trait's, with v1's name for propertyName, and site_family, which
     * 2.0 does not take.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function params() {

        return self::v1Params( self::profilesParams(), [
            'site_family' => [
                'type'        => 'string',
                'value'       => '<text>',
                'description' => 'Stored on the Profile.',
            ],
        ] );
    }

    /**
     * @return array<string, string>
     */
    protected static function v1Names() {

        return [ 'name' => 'propertyName' ];
    }

    /**
     * v1's: the new Profile's public columns; [] when none was made.
     *
     * @param  \OWA\Module\Base\Entity\Site|null $site
     * @return array<string, mixed>
     */
    protected function createdProfile( $site ) {

        return $site ? (array) $site->getPublicProperties() : [];
    }
}
