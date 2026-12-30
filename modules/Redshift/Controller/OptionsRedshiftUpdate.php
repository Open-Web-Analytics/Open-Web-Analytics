<?php
namespace OWA\Module\Redshift\Controller;

use OWA\Module\Base\Classes\Cube\Cubes;
use OWA\Module\Base\Classes\Cube\StoreChoice;
use OWA\Module\Redshift\Classes\Redshift;

/**
 * Saves the Redshift page: its settings, and which Properties have a Redshift reporting store.
 *
 * Each Property row is the Override pattern (SettingsForm::scopedCell()): with
 * its switch off it inherits "Redshift reporting store for every Property" and stores
 * nothing; on, its own value is stored. "Read every Property's reports from
 * Redshift" sets the install's default store, and needs that switch on.
 */
class OptionsRedshiftUpdate extends \OWA\Module\Base\Controller\OptionsUpdate {

    /** What the page's Redshift type offers. */
    const TYPES = [ 'serverless', 'cluster' ];

    /** The settings only the other type uses, cleared by a save of each type. */
    const OTHER_TYPES_SETTINGS = [
        'serverless' => [ 'cluster', 'db_user' ],
        'cluster'    => [ 'workgroup' ],
    ];

    /** The setting each row saves, as a fieldset for SettingsForm::saveScoped(). */
    const ROW_SET = [ 'module' => Redshift::MODULE, 'settings' => [ 'cube_active' ] ];

    public function validate() {

        $this->clearOtherType();

        parent::validate();

        if ( (string) $this->getParam( 'redshiftDefault' ) === '1' && ! $this->everyProperty() ) {

            $this->addValidationError( 'redshiftDefault', \OWA\Core\CoreAPI::t(
                'Reading every Property\'s reports from Redshift needs Redshift reporting store for every Property on.' ) );
        }

        $switched = $this->switched();
        $nowhere  = [];
        $storeless   = [];

        foreach ( Cubes::propertyIds() as $id ) {

            $has = $switched[ $id ] ?? Redshift::activeFor( $id );

            if ( ! $has && $this->defaultAfter( $id ) === 'redshift' ) {

                $storeless[] = $this->propertyName( $id );

            } elseif ( isset( $switched[ $id ] ) && ! $has && ! StoreChoice::activeWith( $id, 'redshift', false ) ) {

                $nowhere[] = $this->propertyName( $id );
            }
        }

        if ( $storeless ) {

            $this->addValidationError( 'redshiftProperty', sprintf( \OWA\Core\CoreAPI::t(
                'These Properties would read their reports from Redshift with no Redshift reporting store: %s. Turn their Redshift reporting store on, or turn off Read every Property\'s reports from Redshift.' ),
                implode( ', ', $storeless ) ) );
        }

        if ( $nowhere ) {

            $this->addValidationError( 'redshiftNoStore', sprintf( \OWA\Core\CoreAPI::t(
                'These Properties would have no reporting store: %s. Turn their MySQL reporting store on first.' ),
                implode( ', ', $nowhere ) ) );
        }
    }

    public function action() {

        parent::action();

        foreach ( $this->rows() as $id ) {

            \OWA\Module\Base\Classes\SettingsForm::saveScoped( self::ROW_SET, 'property', $id,
                (array) $this->getParam( self::rowPrefix( $id ) . 'config' ), (array) $this->getParam( self::rowPrefix( $id ) . 'override' ) );
        }

        $default = $this->installDefaultAfter();

        if ( $default !== (string) \OWA\Core\CoreAPI::getSetting( 'base', 'cube_default_store' ) ) {

            $c = \OWA\Core\CoreAPI::configSingleton();
            $c->persistSetting( 'base', 'cube_default_store', $default );
            $c->save();
        }
    }

    /**
     * Saving as one Redshift type empties the settings only the other uses,
     * which its fields, hidden on the page, still post.
     *
     * @return void
     */
    protected function clearOtherType() {

        $type = (string) $this->getParam( 'redshiftType' );

        if ( ! isset( self::OTHER_TYPES_SETTINGS[ $type ] ) ) {

            return;
        }

        $config = (array) $this->getParam( 'config' );

        foreach ( self::OTHER_TYPES_SETTINGS[ $type ] as $key ) {

            $config[ Redshift::MODULE . '.' . $key ] = '';
        }

        $this->setParam( 'config', $config );
    }

    /**
     * The prefix of a Property row's names (SettingsForm::scopedCell()).
     *
     * @param string $id
     * @return string
     */
    public static function rowPrefix( $id ) {

        return 'p' . $id . '_';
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
     * The Properties whose rows the page sent, by id: only those that exist.
     *
     * @return list<string>
     */
    protected function rows() {

        $sent = array_map( 'strval', (array) $this->getParam( 'redshiftRows' ) );

        return array_values( array_filter( Cubes::propertyIds(), fn ( $id ) => in_array( (string) $id, $sent, true ) ) );
    }

    /**
     * Whether each Property would have a Redshift reporting store after this post, by id:
     * a row with its Override switch on, its posted value; otherwise what it
     * inherits from "Redshift reporting store for every Property" as posted.
     *
     * @return array<string, bool>
     */
    protected function switched() {

        $every = $this->everyProperty();
        $sent  = $this->rows();
        $out   = [];
        $name  = Redshift::MODULE . '.cube_active';

        foreach ( Cubes::propertyIds() as $id ) {

            if ( in_array( (string) $id, $sent, true ) ) {

                $override = (array) $this->getParam( self::rowPrefix( $id ) . 'override' );
                $config   = (array) $this->getParam( self::rowPrefix( $id ) . 'config' );

                $out[ $id ] = ! empty( $override[ $name ] )
                    ? ( array_key_exists( $name, $config ) ? (bool) $config[ $name ] : Redshift::activeFor( $id ) )
                    : $every;

            } elseif ( \OWA\Core\CoreAPI::getScopedSettingRow( 'property', $id, Redshift::MODULE, 'cube_active' ) === null ) {

                $out[ $id ] = $every;
            }
        }

        return $out;
    }

    /**
     * "Redshift reporting store for every Property" as this post leaves it.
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
