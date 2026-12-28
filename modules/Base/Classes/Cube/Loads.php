<?php
namespace OWA\Module\Base\Classes\Cube;

/**
 * Load a store with what it has still to load of a Property's build outputs
 * (Outputs::pendingFor()), oldest build first, then publish what it kept
 * (Store::finish()) and delete what no store needs (Outputs::collect()).
 *
 * Stops at the first output that fails: the outputs after it wait for the
 * next load, which starts there again.
 *
 * Loads nothing into a store whose cube version differs from the code's
 * (Schema), or whose cube lacks a column the cube entity has.
 *
 * cmd=storage-reporting-load runs it for one store under that store's lock; a lone
 * Builder::rebuild() runs it for every store straight after its build.
 */
final class Loads {

    /**
     * @param string $property_id
     * @param Store  $store
     * @param string $name its name in Cubes::storeTypes()
     * @return array{loaded: int, error: string} error is '' when every output loaded
     */
    public static function run( $property_id, Store $store, $name ) {

        $loaded = 0;
        $error  = '';

        /*
         * NOT AT THE CODE'S CUBE VERSION, NOT LOADED. Its outputs wait, as for
         * a store that cannot be reached, until storage-reporting-update-schema
         * has brought it there. Not an error: nothing is wrong with the build.
         */
        if ( ! Schema::isCurrent( $property_id, $name ) ) {

            Schema::differsMessage( (string) $property_id, (string) $name );

            return [ 'loaded' => 0, 'error' => '' ];
        }

        $pending = Outputs::pendingFor( $property_id, $store, $name, true );
        $refusal = $pending ? self::shapeRefusal( $property_id, $store, $name ) : '';

        if ( $refusal !== '' ) {

            return [ 'loaded' => 0, 'error' => $refusal ];
        }

        foreach ( $pending as $output ) {

            $answer = $store->load( $output );

            if ( $answer !== Store::REPLACED && $answer !== Store::HELD ) {

                $error = sprintf( '%s at %s: %s', $store->table(), $output->span['name'],
                    $answer === Store::BUSY ? 'the cube was in use; the next load swaps it' : $answer );

                break;
            }

            if ( $store->wantsFile() ) {

                Export::markLoaded( $output, $name );
            }

            $loaded++;
        }

        $finished = $store->finish();

        if ( $finished !== Store::REPLACED && $error === '' ) {

            $error = sprintf( '%s: publishing what was loaded failed: %s', $store->table(),
                $finished === Store::BUSY ? 'the cube was in use' : $finished );
        }

        Outputs::collect( $property_id );

        return [ 'loaded' => $loaded, 'error' => $error ];
    }

    /**
     * Why a store's cube cannot be loaded although its version is current, or ''.
     *
     * The record says current and the cube lacks a column the cube entity
     * has: a store put back from an older copy. Its number goes below the
     * first step's, so every step runs against it again; each is idempotent.
     *
     * @param string $property_id
     * @param Store  $store
     * @param string $name
     * @return string
     */
    public static function shapeRefusal( $property_id, Store $store, $name ) {

        $missing = $store->exists() ? self::missingColumns( $property_id, $store ) : [];

        if ( ! $missing ) {

            return '';
        }

        Schema::record( $property_id, $name, Schema::BASELINE - 1 );

        return sprintf(
            '%s in %s lacks the columns %s this release\'s cube has. Nothing was loaded; storage-reporting-update-schema applies every cube step to it again.',
            $store->table(), $name, implode( ', ', $missing ) );
    }

    /**
     * The cube entity's columns a store's cube does not have.
     *
     * @param string $property_id
     * @param Store  $store
     * @return list<string>
     */
    public static function missingColumns( $property_id, Store $store ) {

        $entity = Cubes::entityFor( $property_id );

        return $entity ? array_values( array_diff( $entity->getColumns(), $store->columns() ) ) : [];
    }
}
