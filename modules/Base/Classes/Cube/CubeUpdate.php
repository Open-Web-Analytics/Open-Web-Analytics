<?php
namespace OWA\Module\Base\Classes\Cube;

/**
 * One numbered change to a Property's cube, carried out against one store at
 * a time (Schema). A step is modules/Base/CubeUpdate/CubeUpdateNNN.php, its
 * number taken from the file name, as an update's is.
 *
 * up() and down() are each other's inverse, and both are idempotent: they
 * read the store's columns first, so running one twice changes nothing the
 * second time. Each says what changes once, for every store, and the store
 * carries it out in its own dialect (Store::alterColumns()).
 */
abstract class CubeUpdate {

    /** @var int set by Schema from the file name */
    public $number = 0;

    /**
     * @param Store $store
     * @return bool
     */
    abstract public function up( Store $store );

    /**
     * @param Store $store
     * @return bool
     */
    abstract public function down( Store $store );

    /**
     * What up() does, for the log and --dry-run.
     *
     * @return string
     */
    abstract public function describe();

    /**
     * Add each of these entity columns the cube does not have, in one ALTER.
     *
     * @param Store    $store
     * @param string[] $names columns of the cube entity (Cubes::entityFor())
     * @return bool
     */
    protected function addColumns( Store $store, array $names ) {

        $entity  = Cubes::entityFor( $store->propertyId() );
        $present = array_flip( $store->columns() );
        $add     = [];

        if ( ! $entity ) {

            return false;
        }

        foreach ( $names as $name ) {

            if ( ! isset( $present[ $name ] ) ) {

                $add[ $name ] = (string) $entity->getColumnDefinition( $name );
            }
        }

        return ! $add || $store->alterColumns( $add, [] );
    }

    /**
     * Drop each of these columns the cube has, in one ALTER.
     *
     * @param Store    $store
     * @param string[] $names
     * @return bool
     */
    protected function dropColumns( Store $store, array $names ) {

        $drop = array_values( array_intersect( $names, $store->columns() ) );

        return ! $drop || $store->alterColumns( [], $drop );
    }
}
