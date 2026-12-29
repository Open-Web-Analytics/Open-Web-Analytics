<?php
namespace OWA\Module\Base\Classes\Cube;

/**
 * What the Property's Details screen and a store module's page show and save
 * about where a Property's cube is kept (Cubes::storeTypes()).
 *
 * A Property has one or more reporting stores, and its reports are read from one
 * of them, its default. MySQL's switch and the default are on the Property's
 * Details screen; another store's switch is on that store's page.
 *
 * A value equal to what the Property would inherit is not stored for it, so a
 * later change of the install's value still reaches it.
 */
class StoreChoice {

    /**
     * The settings the Property's Details screen writes for this, as a
     * fieldset: its table is drawn by the screen's template, not by
     * SettingsForm.
     *
     * @return array{id: string, module: string, settings: list<string>}
     */
    public static function fieldSet() {

        return [ 'id' => 'base.propertyStores', 'module' => 'base', 'settings' => [ 'cube_mysql_active', 'cube_default_store' ] ];
    }

    /**
     * Each store, for a Property's screen.
     *
     * @param string $property_id '' for one not created yet
     * @return list<array{name: string, label: string, active: bool, page: string, default: bool}>
     */
    public static function rows( $property_id ) {

        $id      = (string) $property_id;
        $default = Cubes::defaultStore( $id );
        $out     = [];

        foreach ( Cubes::storeTypes() as $name => $type ) {

            $out[] = [
                'name'    => (string) $name,
                'label'   => $type['label'],
                'active'  => (bool) call_user_func( $type['active'], $id ),
                'page'    => $type['page'],
                'default' => (string) $name === $default,
            ];
        }

        return $out;
    }

    /**
     * Whether the current user may change where a Property is kept. The
     * choice decides what each build writes, which is an installation's
     * concern, so it asks what the store's own page asks.
     *
     * @return bool
     */
    public static function mayChange() {

        return (bool) \OWA\Core\CoreAPI::getCurrentUser()->isCapable( 'edit_settings' );
    }

    /**
     * Whether the Property's Details screen shows the choice: when a module
     * adds a store, or the Property has no MySQL reporting store.
     *
     * @param string $property_id
     * @return bool
     */
    public static function shown( $property_id ) {

        return count( Cubes::storeTypes() ) > 1 || ! Cubes::mysqlActive( $property_id );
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

        foreach ( self::rows( $property_id ) as $row ) {

            if ( $row['name'] === $name ? $on : $row['active'] ) {

                $out[] = $row['name'];
            }
        }

        return $out;
    }

    /**
     * Store a Property's value, or clear it when it is what the Property
     * would inherit.
     *
     * @param string $property_id
     * @param string $module
     * @param string $key
     * @param mixed  $value
     * @param mixed  $inherited what the level above holds
     * @return bool
     */
    public static function save( $property_id, $module, $key, $value, $inherited ) {

        $inherited = is_bool( $value ) ? (bool) $inherited : (string) $inherited;

        if ( $value === $inherited ) {

            if ( \OWA\Core\CoreAPI::getScopedSettingRow( 'property', (string) $property_id, $module, $key ) === null ) {

                return true;
            }

            return (bool) \OWA\Core\CoreAPI::clearScopedSetting( 'property', (string) $property_id, $module, $key );
        }

        return (bool) \OWA\Core\CoreAPI::setScopedSetting( 'property', (string) $property_id, $module, $key, $value );
    }

    /**
     * What a Property inherits for a setting: the install's value.
     *
     * @param string $module
     * @param string $key
     * @param string $property_id
     * @return mixed
     */
    public static function inherited( $module, $key, $property_id ) {

        $state = \OWA\Module\Base\Classes\SettingsForm::inheritance( $module, $key, 'property', (string) $property_id );

        return $state['inherited'];
    }
}
