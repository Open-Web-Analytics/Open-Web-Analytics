<?php
namespace OWA\Module\Base\Controller;

/**
 * A Property's Reporting Storage page: its reporting stores, the store its
 * reports are read from, and how many months its reports keep.
 *
 * Two forms: the stores (PropertyReportingStoresUpdate) and data retention
 * (PropertyRetentionUpdate). A refused post redraws the page with what was
 * posted in the form that sent it; the other form shows what is stored.
 *
 * edit_settings, not edit_sites: what each build writes and how long it keeps
 * it are an install administrator's decisions even where they are set per
 * Property (Classes\Cube\StoreChoice, Classes\Retention).
 */
class PropertyReportingStorage extends \OWA\Core\AdminController {

    // edit_settings, and access to the Property the request names.
    use \OWA\Core\PropertyScopedAccess;

    public function __construct( $params ) {

        $this->setRequiredCapability( 'edit_settings' );

        parent::__construct( $params );
    }

    public function action() {

        $property = \OWA\Core\CoreAPI::entityFactory( 'base.property' );

        if ( $this->getParam( 'propertyId' ) ) {

            $property->load( $this->getParam( 'propertyId' ) );
        }

        $id     = (string) $this->getParam( 'propertyId' );
        $posted = $this->data['posted'] ?? null;
        $stores = (string) $this->getParam( 'do' ) === 'base.propertyReportingStoresUpdate';

        $this->set( 'property', $property->_getProperties() );
        $this->set( 'propertyId', $id );
        $this->set( 'stores', \OWA\Module\Base\Classes\Cube\StoreChoice::rows( $id ) );
        $this->set( 'store_status', $id !== ''
            ? array_column( \OWA\Module\Base\Classes\Cube\Status::stores( $id ), null, 'name' ) : [] );
        $choices = \OWA\Module\Base\Classes\Cube\StoreChoice::defaultChoices( $id );
        $this->set( 'default_choices', $choices );
        $this->set( 'other_stores', \OWA\Module\Base\Classes\Cube\StoreChoice::otherStores( $id ) );
        // A choice only with more than one store, or a default it no longer has.
        $this->set( 'choose_default', count( $choices ) > 1
            || ! isset( $choices[ \OWA\Module\Base\Classes\Cube\Cubes::defaultStore( $id ) ] ) );
        $this->set( 'posted_stores', $stores && is_array( $posted ) ? $this->postedStores( $posted ) : null );
        $this->set( 'posted_retention', ! $stores && is_array( $posted ) ? $posted : null );

        $siteId = $this->resolveCurrentSiteId( $this->getParam( 'siteId' ), $this->getParam( 'propertyId' ) );

        $this->settingsChrome( [ 'siteId' => $siteId ], '', $this->getParam( 'propertyId' ) );
        $this->setSubview( 'base.propertyReportingStorage', [
            'template' => 'property_reporting_storage.php',
            'vars'     => [ 'headline' => \OWA\Core\CoreAPI::t( 'Reporting Storage' ), 'property', 'propertyId',
                'stores', 'store_status', 'default_choices', 'other_stores', 'choose_default', 'posted_stores', 'posted_retention' ] ] );
    }

    /**
     * A refused stores post as SettingsForm reads one: its names carry the
     * stores form's prefix (StoreChoice::NS).
     *
     * @param array<string, mixed> $posted
     * @return array{config: array<string, mixed>, override: array<string, mixed>, problems: array<string, string>}
     */
    private function postedStores( array $posted ) {

        $ns = \OWA\Module\Base\Classes\Cube\StoreChoice::NS;

        return [
            'config'   => (array) $this->getParam( $ns . 'config' ),
            'override' => (array) $this->getParam( $ns . 'override' ),
            'problems' => (array) ( $posted['problems'] ?? [] ),
        ];
    }
}
