<?php
namespace OWA\Module\Base\Classes\Cube;

/**
 * What a Property's Reporting Storage screen shows and saves about its
 * reporting stores (Cubes::storeTypes()).
 *
 * A Property has one or more reporting stores, and its reports are read from
 * one of them, its default. The screen lists MySQL and each other store the
 * Property has; a store it does not have is given to it on that store's page.
 * Each store's switch and the default use the Override pattern
 * (SettingsForm::scopedCell(), scopedField()).
 */
class StoreChoice {

    /** The prefix of the stores form's names, so they stay apart from the retention form's on the same screen. */
    const NS = 'stores_';

    /**
     * The settings the screen saves for MySQL and the default, as a fieldset.
     *
     * @return array{id: string, module: string, settings: list<string>}
     */
    public static function fieldSet() {

        return [ 'id' => 'base.propertyStores', 'module' => 'base', 'settings' => [ 'cube_mysql_active', 'cube_default_store' ] ];
    }

    /**
     * The stores the screen lists for a Property: MySQL, and each other store
     * it has. A store has a switch (`switchable`) when it declares one and is
     * not the Property's only reporting store, which cannot be switched off.
     *
     * @param string $property_id
     * @return list<array{name: string, label: string, module: string, key: string, page: string, active: bool, default: bool, switchable: bool}>
     */
    public static function rows( $property_id ) {

        $id      = (string) $property_id;
        $default = Cubes::defaultStore( $id );
        $out     = [];

        foreach ( Cubes::storeTypes() as $name => $type ) {

            $active = (bool) call_user_func( $type['active'], $id );

            if ( ! $active && (string) $name !== Cubes::MYSQL ) {

                continue;
            }

            $setting = explode( '.', $type['setting'], 2 );

            $out[] = [
                'name'    => (string) $name,
                'label'   => $type['label'],
                'module'  => count( $setting ) === 2 ? $setting[0] : '',
                'key'     => count( $setting ) === 2 ? $setting[1] : '',
                'page'    => $type['page'],
                'active'  => $active,
                'default' => (string) $name === $default,
            ];
        }

        $only = count( array_filter( array_column( $out, 'active' ) ) ) === 1;

        foreach ( $out as $i => $row ) {

            $out[ $i ]['switchable'] = $row['key'] !== '' && ! ( $only && $row['active'] );
        }

        return $out;
    }

    /**
     * The stores a Property's reports may be read from, for the screen's
     * select: those it has, by name.
     *
     * @param string $property_id
     * @return array<string, string> name => label
     */
    public static function defaultChoices( $property_id ) {

        $out = [];

        foreach ( self::rows( $property_id ) as $row ) {

            if ( $row['active'] ) {

                $out[ $row['name'] ] = $row['label'];
            }
        }

        return $out;
    }

    /**
     * The stores a Property does not have that a page gives it, for the
     * screen to point to.
     *
     * @param string $property_id
     * @return list<array{label: string, page: string}>
     */
    public static function otherStores( $property_id ) {

        $out = [];

        foreach ( Cubes::storeTypes() as $type ) {

            if ( $type['page'] !== '' && ! call_user_func( $type['active'], (string) $property_id ) ) {

                $out[] = [ 'label' => $type['label'], 'page' => $type['page'] ];
            }
        }

        return $out;
    }

    /**
     * Whether the current user may change a Property's reporting stores. The
     * choice decides what each build writes, which is an installation's
     * concern, so it asks what the store's own page asks.
     *
     * @return bool
     */
    public static function mayChange() {

        return (bool) \OWA\Core\CoreAPI::getCurrentUser()->isCapable( 'edit_settings' );
    }

    /**
     * What is wrong with a choice, or ''.
     *
     * @param list<string> $active  the Property's reporting stores, as they would be
     * @param string       $default the store its reports would be read from
     * @return string
     */
    public static function problem( array $active, $default ) {

        if ( ! $active ) {

            return \OWA\Core\CoreAPI::t( 'A Property needs at least one reporting store.' );
        }

        if ( ! in_array( (string) $default, $active, true ) ) {

            return \OWA\Core\CoreAPI::t( 'Reports can only be read from one of the Property\'s reporting stores.' );
        }

        return '';
    }

    /**
     * A Property's reporting stores with one store's switch set.
     *
     * @param string $property_id
     * @param string $name  the store being switched
     * @param bool   $on
     * @return list<string>
     */
    public static function activeWith( $property_id, $name, $on ) {

        $out = [];

        foreach ( Cubes::storeTypes() as $store => $type ) {

            if ( (string) $store === $name ? $on : call_user_func( $type['active'], (string) $property_id ) ) {

                $out[] = (string) $store;
            }
        }

        return $out;
    }
}
