<?php

namespace OWA\Module\Base\Controller;

/**
 * Rename a Property.
 *
 * The migration names Properties for you -- from the site's domain, or from
 * whichever site it happened to see first -- so without this the names it chose
 * are permanent. That is the whole reason this screen exists.
 *
 * It deliberately does NOT touch the Profiles beneath it. A Profile's name is a
 * published API field (/v1/sites emits it, and the WordPress plugin labels its
 * picker with it), so renaming a Property must not cascade into one.
 *
 * @phpstan-import-type FieldSet from \OWA\Module\Base\Classes\Settings
 */
class PropertyEdit extends \OWA\Core\AdminController {

    // edit_sites on the Property acted on, not on the request's siteId;
    // create_properties when there is none.
    use \OWA\Core\PropertyScopedAccess;

    /**
     * No propertyId: the form makes a new Property, whatever the siteId.
     *
     * @return bool
     */
    protected function createsProperty() {

        return (string) $this->getParam( 'propertyId' ) === '';
    }

    public function __construct( $params ) {

        parent::__construct( $params );

        $this->setRequiredCapability( 'edit_sites' );
        $this->setNonceRequired();
    }

    public function validate() {

        /*
         * The name is required rather than allowed to be blank. A Property with
         * no name has nothing to head its group in the site selector, which
         * falls back to the domain and reads as though the Property had been
         * deleted.
         */
        $this->addValidation( 'name', trim( (string) $this->getParam( 'name' ) ), 'required',
            [ 'errorMsg' => \OWA\Core\CoreAPI::t( 'Name is required.' ) ] );

        /*
         * A web Property needs a domain.
         *
         * It is the origin a tracking request is accepted or refused on, so a
         * web Property without one has nothing to check against. An APP Property is identified
         * by its Profiles' bundle ids instead, so it is not asked for one.
         *
         * The TYPE is read the way the save reads it: from the stored row when
         * editing, from the request only when creating. Trusting the request on
         * an edit would let a hand-made post declare an existing web Property
         * an app and skip this.
         */
        if ( $this->propertyTypeFor( $this->getParam( 'propertyId' ) )
             === \OWA\Module\Base\Entity\Property::TYPE_WEB ) {

            $this->addValidation( 'domain', \OWA\Module\Base\Classes\SiteManager::domainOnly( $this->getParam( 'domain' ) ), 'required',
                [ 'errorMsg' => \OWA\Core\CoreAPI::t( 'Domain is required.' ) ] );

            // One live Property per host. An archived Property being edited holds none.
            $taken = $this->isArchivedProperty( $this->getParam( 'propertyId' ) ) ? ''
                : \OWA\Module\Base\Classes\SiteManager::domainTakenMessage( $this->getParam( 'domain' ), (string) $this->getParam( 'propertyId' ) );

            if ( $taken !== '' ) {

                $this->addValidationError( 'domain', $taken );
            }
        }

        // Each setting the screen would store, checked against its declaration.
        foreach ( self::scopedFieldSets() as $set ) {

            foreach ( \OWA\Module\Base\Classes\SettingsForm::scopedProblems(
                          $set, 'property', (string) $this->getParam( 'propertyId' ),
                          $this->getParam( 'config' ), $this->getParam( 'override' ) ) as $name => $problem ) {

                $this->addValidationError( $name, $problem );
            }
        }

        // Where its reports are kept: a store to read from among those it is kept in.
        if ( $this->choosesStores() ) {

            $default = (string) $this->getParam( 'cubeDefaultStore' );
            $problem = \OWA\Module\Base\Classes\Cube\StoreChoice::problem(
                \OWA\Module\Base\Classes\Cube\StoreChoice::activeWith( (string) $this->getParam( 'propertyId' ),
                    \OWA\Module\Base\Classes\Cube\Cubes::MYSQL, (bool) $this->getParam( 'cubeMysqlActive' ) ),
                $default );

            if ( $problem !== '' ) {

                $this->addValidationError( 'cubeDefaultStore', $problem );
            }
        }

        /*
         * Only checked when editing. An absent id means create, so requiring
         * the row to exist would make adding a Property impossible.
         */
        if ( $this->getParam( 'propertyId' ) ) {

            $this->addValidation( 'propertyId', $this->getParam( 'propertyId' ), 'entityExists',
                [
                    'entity'   => 'base.property',
                    'column'   => 'id',
                    'errorMsg' => \OWA\Core\CoreAPI::t( 'That Property does not exist.' ),
                ] );
        }
    }

    public function action() {

        $property = \OWA\Core\CoreAPI::entityFactory( 'base.property' );

        $name        = trim( (string) $this->getParam( 'name' ) );
        $domain      = \OWA\Module\Base\Classes\SiteManager::domainOnly( $this->getParam( 'domain' ) );
        $description = (string) $this->getParam( 'description' );

        $propertyId = $this->getParam( 'propertyId' );

        if ( $propertyId ) {

            /*
             * property_type is NOT written on an edit.
             *
             * It is chosen once, at creation: the kind decides which identifier
             * the Property is known by, and every Profile beneath it is set up
             * against that. Letting an edit change it would invalidate all of
             * them at once, so the form states it and this ignores whatever
             * arrives.
             */
            $property->load( $propertyId );
            $property->set( 'name', $name );
            $property->set( 'domain', $domain );
            /*
             * Emptied means emptied -- see SitesEdit for the same guard and
             * Entity::clear() for why set() cannot express it.
             */
            if ( $description === '' ) {

                $property->clear( 'description' );

            } else {

                $property->set( 'description', $description );
            }

            $property->update();

        } else {

            /*
             * A new Property joins the Organization every other one belongs to.
             * ensureOrganization() creates it on first need, so this works on
             * an install that has somehow never had one.
             */
            $sm = new \OWA\Module\Base\Classes\SiteManager();

            $propertyId = \OWA\Core\Lib::randomId( \OWA\Core\Lib::useNarrowGuid() );

            $property->set( 'id', $propertyId );
            $property->set( 'organization_id', $sm->ensureOrganization() );
            $property->set( 'name', $name );
            $property->set( 'domain', $domain );
            $property->set( 'property_type', $this->requestedType() );
            $property->set( 'description', $description );
            $property->set( 'creation_date', \OWA\Core\CoreAPI::getRequestTimestamp() );
            $property->create();
        }

        // Each setting the screen shows, stored here or not by its Override switch.
        foreach ( self::scopedFieldSets() as $set ) {

            \OWA\Module\Base\Classes\SettingsForm::saveScoped(
                $set, 'property', (string) $propertyId,
                (array) $this->getParam( 'config' ), (array) $this->getParam( 'override' ) );
        }

        if ( $this->choosesStores() ) {

            \OWA\Module\Base\Classes\Cube\StoreChoice::save( (string) $propertyId, 'base', 'cube_mysql_active',
                (bool) $this->getParam( 'cubeMysqlActive' ),
                \OWA\Module\Base\Classes\Cube\StoreChoice::inherited( 'base', 'cube_mysql_active', (string) $propertyId ) );

            \OWA\Module\Base\Classes\Cube\StoreChoice::save( (string) $propertyId, 'base', 'cube_default_store',
                (string) $this->getParam( 'cubeDefaultStore' ),
                \OWA\Module\Base\Classes\Cube\StoreChoice::inherited( 'base', 'cube_default_store', (string) $propertyId ) );
        }

        // Its tag settings reach every Profile under it: one queued publish.
        \OWA\Module\Base\Classes\TrackerBundle::scheduleFullPublish();

        $this->set( 'propertyId', $propertyId );

        /*
         * A new Property goes on to the form that adds its first Profile, with
         * the Property already chosen. It collects nothing until it has one.
         */
        if ( $this->getParam( 'propertyId' ) ) {

            $this->setRedirectAction( 'base.propertyProfile' );
            $this->setStatusCode( 3201 );

        } else {

            $this->setRedirectAction( 'base.sitesProfile' );
            $this->setStatusCode( 3212 );
        }
    }

    /**
     * Whether this post sets where the Property's reports are kept: the
     * screen sent the choice, and its user may change it.
     *
     * @return bool
     */
    private function choosesStores() {

        return $this->getParam( 'cubeDefaultStore' ) !== null
            && \OWA\Module\Base\Classes\Cube\StoreChoice::mayChange();
    }

    /**
     * The fieldsets the Property screen shows below its own fields: Base's,
     * those an active module adds to the `property` group, and the tracking
     * tag's.
     *
     * @return array<FieldSet>
     */
    private static function scopedFieldSets() {

        return array_merge(
            [
                \OWA\Module\Base\Classes\SettingsForm::registeredFieldSet( 'base.propertyAttribution' ),
                \OWA\Module\Base\Classes\SettingsForm::registeredFieldSet( 'base.propertyReporting' ),
            ],
            \OWA\Module\Base\Classes\SettingsForm::groupFieldSets( 'property' ),
            \OWA\Module\Base\Classes\SettingsForm::groupFieldSets( 'tracking_tag' ) );
    }

    /**
     * The kind a request is asking for, checked against the known kinds.
     *
     * It decides whether a domain is required, so an unrecognised value must
     * not become a way to skip that: anything that is not a kind is web, which
     * is both the default and the stricter of the two.
     *
     * @return string
     */
    private function requestedType() {

        $asked = (string) $this->getParam( 'propertyType' );

        return isset( \OWA\Module\Base\Entity\Property::types()[ $asked ] )
            ? $asked : \OWA\Module\Base\Entity\Property::TYPE_WEB;
    }

    /**
     * The kind that governs this save: stored when editing, requested when new.
     *
     * @param  string $propertyId
     * @return string
     */
    private function propertyTypeFor( $propertyId ) {

        if ( ! $propertyId ) {

            return $this->requestedType();
        }

        $property = \OWA\Core\CoreAPI::entityFactory( 'base.property' );
        $property->load( $propertyId );

        /*
         * A row that does not load answers WEB rather than falling through to
         * the request. The id is validated separately and the save will refuse;
         * until it does, the stricter answer is the safe one.
         */
        return $property->wasPersisted()
            ? $property->getPropertyType()
            : \OWA\Module\Base\Entity\Property::TYPE_WEB;
    }

    /**
     * Whether the Property being edited is archived; false when creating.
     *
     * @param  string $propertyId
     * @return bool
     */
    private function isArchivedProperty( $propertyId ) {

        if ( ! $propertyId ) {

            return false;
        }

        $property = \OWA\Core\CoreAPI::entityFactory( 'base.property' );
        $property->load( $propertyId );

        return $property->wasPersisted() && $property->isArchived();
    }

    /**
     * The form again, as it was sent, with the reasons it was refused.
     *
     * Rendered here, as SitesEditSettings does, not redirected: a redirect
     * carries only scalar values, so the settings and their Override switches
     * would be lost.
     */
    public function errorAction() {

        $propertyId = $this->getParam( 'propertyId' );
        $property   = \OWA\Core\CoreAPI::entityFactory( 'base.property' );

        if ( $propertyId ) {

            $property->load( $propertyId );
        }

        $shown = $property->_getProperties();

        foreach ( [ 'name' => 'name', 'domain' => 'domain', 'description' => 'description',
                         'propertyType' => 'property_type' ] as $param => $column ) {

            if ( $this->getParam( $param ) !== null ) {

                $shown[ $column ] = (string) $this->getParam( $param );
            }
        }

        // A new Property's kind is chosen on the form, so the one asked for is shown.
        if ( ! $propertyId ) {

            $shown['property_type'] = $this->requestedType();
        }

        $this->set( 'property', $shown );
        $this->set( 'propertyId', $propertyId );
        $this->set( 'profileCount', \OWA\Module\Base\Controller\PropertyProfile::countLiveProfiles( $propertyId ) );
        $this->set( 'posted', [
            'config'   => (array) $this->getParam( 'config' ),
            'override' => (array) $this->getParam( 'override' ),
        ] );

        $siteId = $this->resolveCurrentSiteId( $this->getParam( 'siteId' ), $propertyId );

        $this->set( 'error_code', 3002 );
        $this->settingsChrome( [ 'siteId' => $siteId ], '', $propertyId );
        $this->setSubview( 'base.propertyProfile', PropertyProfile::screen( $propertyId ) );
    }
}
