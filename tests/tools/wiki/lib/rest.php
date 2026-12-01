<?php
/**
 * The REST reference: every route a shipped module registers, with each
 * controller's declared parameters (Controller::params()) and the ones it
 * passes through (Controller::passThroughParams()).
 */

require_once __DIR__ . '/modules.php';
require_once __DIR__ . '/cli.php';

/**
 * @return array<string,array{module:string,version:string,route:string,method:string,class:string,capability:?string,path:list<string>,params:array<string,array<string,mixed>>,pass_through:array<string,string>}>
 *         keyed by "<METHOD> <module>/<version>/<route>", in registration order
 */
function owa_wiki_rest_routes() {

    // Constructing every module registers its routes.
    owa_wiki_all_modules();

    $out = [];

    foreach ( (array) \OWA\Core\CoreAPI::serviceSingleton()->restApiRoutes as $module => $versions ) {

        foreach ( (array) $versions as $version => $routes ) {

            foreach ( (array) $routes as $route => $methods ) {

                foreach ( (array) $methods as $method => $r ) {

                    $class = (string) ( $r['class_name'] ?? '' );

                    if ( ! class_exists( $class ) ) {
                        throw new RuntimeException( "$method $module/$version/$route names $class, which is no class." );
                    }

                    $out[ "$method $module/$version/$route" ] = [
                        'module'       => (string) $module,
                        'version'      => (string) $version,
                        'route'        => (string) $route,
                        'method'       => (string) $method,
                        'class'        => $class,
                        'capability'   => owa_wiki_cli_capability( $class ),
                        'path'         => array_values( (array) ( $r['conf']['params_order'] ?? [] ) ),
                        'params'       => array_filter( \OWA\Core\Params::declarations( $class::params() ),
                            static fn ( $d ) => ! isset( $d['retired'] ) ),
                        'pass_through' => (array) $class::passThroughParams(),
                    ];
                }
            }
        }
    }

    return $out;
}

/**
 * One parameter's row of a route's table: its name, the value it takes, its
 * default (or Required), and its description, with where else it may be
 * written.
 *
 * @param  array<string,mixed> $d    a declaration from Core\Params::declarations()
 * @param  list<string>        $path the route's path parameters, in order
 * @param  string              $route
 * @return array{string,string,string,string}
 */
function owa_wiki_rest_param( array $d, array $path, $route ) {

    [ , $value, $default, $description ] = owa_wiki_cli_argument( $d );

    $name = \OWA\Core\Params::name( $d['key'] );

    if ( $d['type'] === 'flag' ) {
        $value = '`1`, `true` or `yes` for on; `0`, `false` or `no` for off.';
    }

    // Text in a form: what a value that is not says, else the form.
    if ( $d['type'] === 'string' && isset( $d['pattern_problem'] ) ) {
        $value = (string) $d['pattern_problem'];
    } elseif ( $d['type'] === 'string' && isset( $d['value'] ) && $d['value'] !== '<text>' ) {
        $value = '`' . $d['value'] . '`';
    } elseif ( in_array( $d['type'], [ 'objects', 'filters', 'names', 'sorts' ], true ) && isset( $d['value'] ) ) {
        $value = 'A JSON list: `' . $d['value'] . '`';
    } elseif ( $d['type'] === 'object' && isset( $d['value'] ) ) {
        $value = 'A JSON object: `' . $d['value'] . '`';
    }

    if ( ! empty( $d['blank'] ) ) {
        $value .= sprintf( ' Empty: %s.', is_string( $d['blank'] ) ? lcfirst( $d['blank'] ) : 'none' );
    }

    $at = array_search( $name, $path, true );

    if ( $at !== false ) {

        // A route <route>/<child> is reached at <route>/<its first path segment>/<child>.
        $segments = explode( '/', (string) $route );
        $child    = count( $segments ) === 4;
        $shown    = $child ? implode( '/', array_slice( $segments, 0, 3 ) ) . '/<' . $path[0] . '>/' . $segments[3] : (string) $route;
        $more     = $child ? array_slice( $path, 1, $at ) : array_slice( $path, 0, $at + 1 );

        $description .= sprintf( ' Also the path segment: `%s`.', $shown . implode( '', array_map( static fn ( $p ) => "/<$p>", $more ) ) );
    }

    return [ $name, $value, $default, trim( $description ) ];
}
