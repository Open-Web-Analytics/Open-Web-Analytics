<?php
namespace OWA\Module\Base\Controller\Traits;

/**
 * An Observation Profile as REST v2 answers with it, for ProfilesList and
 * ProfilesCreate.
 */
trait ProfileRows {

    /**
     * The Profile's fields by their 2.0 names.
     *
     * @param  \OWA\Module\Base\Entity\Site $site
     * @param  array<string, string>        $propertyNames Property id => name (propertyNames())
     * @return array{profileId: string, name: string, propertyId: string, propertyName: string, streamType: string, domain: string, appId: string, description: string}
     */
    protected static function profileRow( $site, array $propertyNames ) {

        $propertyId = (string) $site->get( 'property_id' );

        return [
            'profileId'    => (string) $site->get( 'site_id' ),
            'name'         => (string) $site->get( 'name' ),
            'propertyId'   => $propertyId,
            'propertyName' => $propertyNames[ $propertyId ] ?? '',
            'streamType'   => $site->getStreamType(),
            'domain'       => (string) $site->get( 'domain' ),
            'appId'        => (string) $site->get( 'app_id' ),
            'description'  => (string) $site->get( 'description' ),
        ];
    }

    /**
     * Every Property's name, by its id.
     *
     * @return array<string, string>
     */
    protected static function propertyNames() {

        $db = \OWA\Core\CoreAPI::dbSingleton();
        $db->selectFrom( \OWA\Core\CoreAPI::entityFactory( 'base.property' )->getTableName() );
        $db->selectColumn( 'id, name' );

        $names = [];

        foreach ( (array) $db->getAllRows() as $row ) {

            $names[ (string) $row['id'] ] = (string) $row['name'];
        }

        return $names;
    }
}
