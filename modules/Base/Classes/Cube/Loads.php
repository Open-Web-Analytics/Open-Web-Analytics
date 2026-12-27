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

        foreach ( Outputs::pendingFor( $property_id, $store, $name, true ) as $output ) {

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
}
