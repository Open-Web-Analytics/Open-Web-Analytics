<?php
namespace OWA\Module\Base\Controller;

/**
 * GET base/v1/sites: the Profiles the user may see (Traits\ProfilesList), as
 * v1 answers with them.
 */
class SitesRest extends \OWA\Core\Controller\Rest\V1 {

    use \OWA\Module\Base\Controller\Traits\ProfilesList;

    /**
     * v1's rows: an object keyed by site_id, each entry the Profile's public
     * columns (Entity\Site::getPublicProperties()) and property_name, its
     * Property's name. property_name is always present, '' for a Profile
     * with no Property.
     *
     * The plugin and PHP SDK 1.2.0 read site_id, domain and property_name;
     * SiteListContractTest pins the columns.
     *
     * @param  array<\OWA\Module\Base\Entity\Site> $sites         site_id => the Profile
     * @param  array<string, string>               $propertyNames Property id => name
     * @return array<array<string, mixed>> site_id => the row
     */
    protected function profileRows( array $sites, array $propertyNames ) {

        $out = [];

        foreach ( $sites as $key => $site ) {

            $row = (array) $site->getPublicProperties();

            $row['property_name'] = $propertyNames[ (string) $site->get( 'property_id' ) ] ?? '';

            $out[ $key ] = $row;
        }

        return $out;
    }
}
