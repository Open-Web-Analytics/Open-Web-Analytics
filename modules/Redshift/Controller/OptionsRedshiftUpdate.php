<?php
namespace OWA\Module\Redshift\Controller;

use OWA\Module\Base\Classes\Cube\Cubes;
use OWA\Module\Base\Classes\Cube\StoreChoice;
use OWA\Module\Redshift\Classes\Redshift;

/**
 * Saves the Redshift page: its settings, and the Properties kept in Redshift.
 *
 * A Property set to "As every Property" stores nothing of its own, so it
 * follows that switch; On or Off is stored for it. "Read every Property's
 * reports from Redshift" sets the install's default store, which a Property
 * that chose its own on its Details screen does not follow.
 */
class OptionsRedshiftUpdate extends \OWA\Module\Base\Controller\OptionsUpdate {

    public function validate() {

        parent::validate();

        $switched = $this->switched();
        $nowhere  = [];
        $unkept   = [];

        foreach ( Cubes::propertyIds() as $id ) {

            $kept = $switched[ $id ] ?? Redshift::activeFor( $id );

            if ( ! $kept && $this->defaultAfter( $id ) === 'redshift' ) {

                $unkept[] = $this->propertyName( $id );

            } elseif ( isset( $switched[ $id ] ) && ! $kept && ! StoreChoice::activeWith( $id, 'redshift', false ) ) {

                $nowhere[] = $this->propertyName( $id );
            }
        }

        if ( $unkept ) {

            $this->addValidationError( 'redshiftProperty', sprintf( \OWA\Core\CoreAPI::t(
                'These Properties would read their reports from Redshift without being kept there: %s. Set them to On, or choose another default store on their Details screens.' ),
                implode( ', ', $unkept ) ) );
        }

        if ( $nowhere ) {

            $this->addValidationError( 'redshiftKeptNowhere', sprintf( \OWA\Core\CoreAPI::t(
                'These Properties would be kept in no store: %s. Turn MySQL on for them on their Details screens first.' ),
                implode( ', ', $nowhere ) ) );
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

        $default = $this->installDefaultAfter();

        if ( $default !== (string) \OWA\Core\CoreAPI::getSetting( 'base', 'cube_default_store' ) ) {

            $c = \OWA\Core\CoreAPI::configSingleton();
            $c->persistSetting( 'base', 'cube_default_store', $default );
            $c->save();
        }
    }

    /**
     * The install's default store as this post leaves it: Redshift, when
     * "Read every Property's reports from Redshift" is On; MySQL, when it is
     * Off and was On; otherwise as it was.
     *
     * @return string
     */
    protected function installDefaultAfter() {

        $current = (string) \OWA\Core\CoreAPI::getSetting( 'base', 'cube_default_store' );
        $posted  = $this->getParam( 'redshiftDefault' );

        if ( $posted === null ) {

            return $current;
        }

        if ( (string) $posted === '1' ) {

            return 'redshift';
        }

        return $current === 'redshift' ? Cubes::MYSQL : $current;
    }

    /**
     * A Property's default store as this post leaves it: its own, else the install's.
     *
     * @param string $id
     * @return string
     */
    protected function defaultAfter( $id ) {

        $own = \OWA\Core\CoreAPI::getScopedSettingRow( 'property', $id, 'base', 'cube_default_store' );

        return $own !== null && (string) $own !== '' ? (string) $own : $this->installDefaultAfter();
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
