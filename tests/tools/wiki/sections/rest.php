<?php
/**
 * The REST routes' parameters, from each controller's params() and
 * passThroughParams(); the overlays' routes are left out. See lib/rest.php.
 *
 *   rest                          every route: its heading, then its parameters
 *   rest-<method>-<module>-<version>-<route>
 *                                 one route's parameters, in lower case, e.g.
 *                                 rest-post-base-v2-profiles-users
 */

require_once __DIR__ . '/../lib/rest.php';

return function ( $arg = null ) {

    // An overlay's route (Controller\Rest\Overlay) is not part of the API.
    $routes = array_filter( owa_wiki_rest_routes(),
        static fn ( $r ) => $r['version'] !== \OWA\Core\Controller\Rest\Overlay::VERSION );

    $table = static function ( array $r ) {

        $path = $r['module'] . '/' . $r['version'] . '/' . $r['route'];

        if ( ! $r['params'] ) {

            $out = "Takes no parameters.\n";

        } else {

            $out = "| Parameter | Value | Default | Description |\n|---|---|---|---|\n";

            foreach ( $r['params'] as $d ) {

                $row    = owa_wiki_rest_param( $d, $r['path'], $path );
                $row[0] = '`' . $row[0] . '`';
                $out   .= vsprintf( "| %s | %s | %s | %s |\n", array_map( 'owa_wiki_cell', $row ) );
            }
        }

        if ( $r['pass_through'] ) {

            $by = [];

            foreach ( $r['pass_through'] as $name => $why ) {
                $by[ $why ][] = "`$name`";
            }

            foreach ( $by as $why => $names ) {
                $out .= sprintf( "\nAlso accepted and not read: %s. %s\n", implode( ', ', $names ), $why );
            }
        }

        return $out;
    };

    if ( $arg !== null ) {

        foreach ( $routes as $key => $r ) {

            if ( strtolower( str_replace( [ ' ', '/' ], '-', $key ) ) === $arg ) {
                return $table( $r );
            }
        }

        throw new RuntimeException( "rest-$arg: no route by that name." );
    }

    $out = '';

    foreach ( $routes as $key => $r ) {
        $out .= ( $out === '' ? '' : "\n" ) . "#### `$key`\n\n" . $table( $r );
    }

    return $out;
};
