<?php
namespace OWA\Module\Base\Controller;

use OWA\Module\Base\Classes\Cube\Cubes;
use OWA\Module\Base\Classes\Cube\StoreChoice;
use OWA\Module\Base\Classes\SettingsForm;

/**
 * Saves the reporting stores form of a Property's Reporting Storage page:
 * each listed store's switch and the store its reports are read from, each
 * stored for the Property only while its Override switch is on.
 *
 * A store's switch is saved only when its row was sent (stores[]): a store the
 * page did not list is left as it is. Refused when the Property would have no
 * reporting store, or would read its reports from a store it does not have.
 *
 * @phpstan-import-type FieldSet from \OWA\Module\Base\Classes\Settings
 */
class PropertyReportingStoresUpdate extends \OWA\Core\AdminController {

    // edit_settings, and access to the Property the request names.
    use \OWA\Core\PropertyScopedAccess;

    public function __construct( $params ) {

        $this->setRequiredCapability( 'edit_settings' );
        $this->setNonceRequired();

        parent::__construct( $params );
    }

    public function validate() {

        // Runs from Core\Controller::doAction() after the capability and nonce
        // checks. Nothing here may assume a Property was named.
        $id       = (string) $this->getParam( 'propertyId' );
        $property = \OWA\Core\CoreAPI::entityFactory( 'base.property' );

        if ( ctype_digit( $id ) ) {

            $property->load( $id );
        }

        if ( ! ctype_digit( $id ) || ! $property->wasPersisted() ) {

            $this->addValidationError( 'propertyId', \OWA\Core\CoreAPI::t( 'That Property does not exist.' ) );

            return;
        }

        foreach ( $this->sets() as $set ) {

            foreach ( SettingsForm::scopedProblems( $set, 'property', $id, $this->config(), $this->override() ) as $key => $problem ) {

                $this->addValidationError( $key, $problem );
            }
        }

        $problem = StoreChoice::problem( $this->activeAfter( $id ), $this->defaultAfter( $id ) );

        if ( $problem !== '' ) {

            $this->addValidationError( 'stores', $problem );
        }
    }

    public function action() {

        $id = (string) $this->getParam( 'propertyId' );

        foreach ( $this->sets() as $set ) {

            SettingsForm::saveScoped( $set, 'property', $id, $this->config(), $this->override() );
        }

        $this->setRedirectAction( 'base.propertyReportingStorage' );
        $this->setStatusCode( 2500 );
    }

    /**
     * The Reporting Storage page drawn again with what was posted and each
     * refusal beside its field.
     *
     * @return mixed the screen's answer
     */
    public function errorAction() {

        return SettingsForm::redrawRefused( $this->params, (array) $this->getValidationErrorMsgs(),
            PropertyReportingStorage::class );
    }

    /**
     * What this post saves: the default store, and the switch of each store
     * whose row was sent.
     *
     * @return list<FieldSet>
     */
    private function sets() {

        $sent = array_map( 'strval', (array) $this->getParam( 'stores' ) );
        $sets = [ [ 'id' => 'base.propertyDefaultStore', 'module' => 'base', 'settings' => [ 'cube_default_store' ] ] ];

        foreach ( Cubes::storeTypes() as $name => $type ) {

            $setting = explode( '.', $type['setting'], 2 );

            if ( count( $setting ) === 2 && in_array( (string) $name, $sent, true ) ) {

                $sets[] = [ 'id' => 'base.propertyStore.' . $name, 'module' => $setting[0], 'settings' => [ $setting[1] ] ];
            }
        }

        return $sets;
    }

    /**
     * The Property's reporting stores as this post leaves them.
     *
     * @param string $id
     * @return list<string>
     */
    private function activeAfter( $id ) {

        $out = [];

        foreach ( Cubes::storeTypes() as $name => $type ) {

            $on = (bool) call_user_func( $type['active'], $id );

            foreach ( $this->sets() as $set ) {

                if ( $set['module'] . '.' . $set['settings'][0] === $type['setting'] ) {

                    $on = (bool) $this->valueAfter( $id, $set['module'], $set['settings'][0] );
                }
            }

            if ( $on ) {

                $out[] = (string) $name;
            }
        }

        return $out;
    }

    /**
     * The store the Property's reports are read from as this post leaves it.
     *
     * @param string $id
     * @return string
     */
    private function defaultAfter( $id ) {

        $name = (string) $this->valueAfter( $id, 'base', 'cube_default_store' );

        return $name !== '' ? $name : Cubes::MYSQL;
    }

    /**
     * A setting's value for the Property as this post leaves it: the posted
     * value with its Override switch on, otherwise what it inherits.
     *
     * @param string $id
     * @param string $module
     * @param string $key
     * @return mixed
     */
    private function valueAfter( $id, $module, $key ) {

        $name  = $module . '.' . $key;
        $state = SettingsForm::inheritance( $module, $key, 'property', $id );

        if ( empty( $this->override()[ $name ] ) ) {

            return $state['inherited'];
        }

        return array_key_exists( $name, $this->config() ) ? $this->config()[ $name ] : $state['value'];
    }

    /** @return array<string, mixed> */
    private function config() {

        return (array) $this->getParam( StoreChoice::NS . 'config' );
    }

    /** @return array<string, mixed> */
    private function override() {

        return (array) $this->getParam( StoreChoice::NS . 'override' );
    }
}
