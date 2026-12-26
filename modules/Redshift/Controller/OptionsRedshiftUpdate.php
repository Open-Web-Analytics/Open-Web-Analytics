<?php
namespace OWA\Module\Redshift\Controller;

use OWA\Module\Base\Classes\Cube\Cubes;
use OWA\Module\Base\Classes\Cube\StoreChoice;
use OWA\Module\Redshift\Classes\Redshift;

/**
 * Saves the Redshift page: its settings, and the Properties kept in Redshift.
 *
 * A Property set to "As every Property" stores nothing of its own, so it
 * follows that switch; On or Off is stored for it.
 */
class OptionsRedshiftUpdate extends \OWA\Module\Base\Controller\OptionsUpdate {

    public function validate() {

        parent::validate();

        foreach ( $this->switched() as $id => $on ) {

            if ( $on ) {

                continue;
            }

            if ( Cubes::defaultStore( $id ) === 'redshift' ) {

                $this->addValidationError( 'redshiftProperty', sprintf( \OWA\Core\CoreAPI::t(
                    '%s reads its reports from Redshift. Choose another default store on its Details screen first.' ),
                    $this->propertyName( $id ) ) );

            } elseif ( ! StoreChoice::activeWith( $id, 'redshift', false ) ) {

                $this->addValidationError( 'redshiftProperty', sprintf( \OWA\Core\CoreAPI::t(
                    '%s is kept in no other store. Turn MySQL on for it on its Details screen first.' ),
                    $this->propertyName( $id ) ) );
            }
        }
    }

    public function action() {

        parent::action();

        foreach ( $this->chosen() as $id => $choice ) {

            if ( $choice === '' ) {

                if ( \OWA\Core\CoreAPI::getScopedSettingRow( 'property', $id, Redshift::MODULE, 'cube_active' ) !== null ) {

                    \OWA\Core\CoreAPI::clearScopedSetting( 'property', $id, Redshift::MODULE, 'cube_active' );
                }

            } else {

                \OWA\Core\CoreAPI::setScopedSetting( 'property', $id, Redshift::MODULE, 'cube_active', $choice === '1' );
            }
        }
    }

    /**
     * Each Property's posted choice, by id: '' for "As every Property", '1'
     * or '0'. Only Properties that exist, and only when the page sent the list.
     *
     * @return array<string, string>
     */
    protected function chosen() {

        $posted = $this->getParam( 'redshiftProperty' );
        $out    = [];

        if ( ! is_array( $posted ) ) {

            return [];
        }

        foreach ( Cubes::propertyIds() as $id ) {

            if ( array_key_exists( $id, $posted ) ) {

                $value      = (string) $posted[ $id ];
                $out[ $id ] = in_array( $value, [ '1', '0' ], true ) ? $value : '';
            }
        }

        return $out;
    }

    /**
     * Whether each Property would be kept in Redshift after this post, by id.
     *
     * @return array<string, bool>
     */
    protected function switched() {

        $chosen = $this->chosen();
        $every  = $this->everyProperty();
        $out    = [];

        foreach ( Cubes::propertyIds() as $id ) {

            if ( isset( $chosen[ $id ] ) ) {

                $out[ $id ] = $chosen[ $id ] === '' ? $every : $chosen[ $id ] === '1';

            } elseif ( \OWA\Core\CoreAPI::getScopedSettingRow( 'property', $id, Redshift::MODULE, 'cube_active' ) === null ) {

                $out[ $id ] = $every;
            }
        }

        return $out;
    }

    /**
     * "Every Property" as this post leaves it.
     *
     * @return bool
     */
    protected function everyProperty() {

        $config = (array) $this->getParam( 'config' );

        return array_key_exists( 'redshift.cube_active', $config )
            ? (bool) $config['redshift.cube_active']
            : (bool) \OWA\Core\CoreAPI::getSetting( Redshift::MODULE, 'cube_active' );
    }

    /**
     * @param string $id
     * @return string
     */
    protected function propertyName( $id ) {

        $property = \OWA\Core\CoreAPI::entityFactory( 'base.property' );
        $property->load( $id );

        $name = (string) $property->get( 'name' );

        return $name !== '' ? $name : $id;
    }

    protected function returnAction() {

        return 'redshift.optionsRedshift';
    }

    protected function allowedModule() {

        return 'redshift';
    }
}
