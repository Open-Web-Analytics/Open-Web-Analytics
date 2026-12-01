<?php
namespace OWA\Module\Base\Classes;

/**
 * A report query's metrics, dimensions and sort as data, and the one check
 * of each (Core\Params types `names` and `sorts`). Its filters and segment
 * are ConstraintParts.
 *
 * LISTS are a query as REST takes it and as every definition stores it:
 *
 *   "metrics":    [ "sessions", "pageViews" ],
 *   "dimensions": [ "pagePath" ],
 *   "sort":       [ { "name": "sessions", "descending": true } ],
 *   "segment":    [ { "dimension": "deviceType", "value": "mobile" } ]
 *
 * `descending` is false when it is left out.
 *
 * TEXT is how they travel on a URL: names joined by commas, a sort name
 * followed by `-` for descending, a segment as filter text
 * (ConstraintParts::toText()). fromText() and toText() turn one into the
 * other.
 */
final class QueryParts {

    /** The keys a sort item may have. */
    const SORT_KEYS = [ 'name', 'descending' ];

    /** The query fields that are lists of names, and of which kind. */
    const NAMES = [ 'metrics' => 'metric', 'dimensions' => 'dimension' ];

    /**
     * Why $names is not a list of $kind names: one message for each item
     * refused, empty when it is taken. Whether a name is one is
     * ResultSetManager's to say.
     *
     * @param  mixed  $names
     * @param  string $kind  'metric' or 'dimension'
     * @return list<string>
     */
    public static function nameProblems( $names, $kind ) {

        if ( ! is_array( $names ) || ! array_is_list( $names ) ) {

            return [ sprintf( \OWA\Core\CoreAPI::t( 'Not a list of %s names.' ), $kind ) ];
        }

        $problems = [];

        foreach ( $names as $i => $name ) {

            if ( ! is_string( $name ) || trim( $name ) === '' || strpos( $name, ',' ) !== false ) {

                $problems[] = sprintf( \OWA\Core\CoreAPI::t( 'Item %1$d is not a %2$s name.' ), $i + 1, $kind );
            }
        }

        return $problems;
    }

    /**
     * Why $sorts is not a sort: one message for each item refused, empty
     * when it is taken.
     *
     * @param  mixed $sorts
     * @return list<string>
     */
    public static function sortProblems( $sorts ) {

        if ( ! is_array( $sorts ) || ! array_is_list( $sorts ) ) {

            return [ \OWA\Core\CoreAPI::t( 'Not a list of sorts.' ) ];
        }

        $problems = [];

        foreach ( $sorts as $i => $sort ) {

            $n = $i + 1;

            if ( ! is_array( $sort ) || ( $sort && array_is_list( $sort ) ) ) {

                $problems[] = sprintf( \OWA\Core\CoreAPI::t( 'Sort %d is not an object.' ), $n );
                continue;
            }

            $unknown = array_diff( array_map( 'strval', array_keys( $sort ) ), self::SORT_KEYS );

            if ( $unknown ) {

                $problems[] = sprintf( \OWA\Core\CoreAPI::t( 'Sort %1$d has %2$s, which a sort does not take. It takes %3$s.' ),
                    $n, implode( ', ', $unknown ), implode( ', ', self::SORT_KEYS ) );
                continue;
            }

            if ( ! is_string( $sort['name'] ?? null ) || trim( $sort['name'] ) === '' ) {

                $problems[] = sprintf( \OWA\Core\CoreAPI::t( 'Sort %d names nothing to sort by.' ), $n );
                continue;
            }

            // A JSON body's true and false arrive as '1' and '0' (RequestContainer::formValues()).
            if ( array_key_exists( 'descending', $sort ) && ! in_array( $sort['descending'], [ true, false, '1', '0' ], true ) ) {

                $problems[] = sprintf( \OWA\Core\CoreAPI::t( 'Sort %d: descending is true or false.' ), $n );
            }
        }

        return $problems;
    }

    /**
     * A field as it travels on a URL, as its list; null when the text is not
     * one (a segment clause with no operator).
     *
     * @param  string $field metrics, dimensions, sort or segment
     * @param  string $text
     * @return list<mixed>|null
     */
    public static function fromText( $field, $text ) {

        $text = trim( (string) $text );

        if ( $field === 'segment' ) {

            if ( strpos( $text, 'dynamic::' ) === 0 ) {

                $text = substr( $text, 9 );
            }

            return ConstraintParts::fromText( $text );
        }

        $items = array_values( array_filter( array_map( 'trim', explode( ',', $text ) ), static fn ( $i ) => $i !== '' ) );

        if ( $field !== 'sort' ) {

            return $items;
        }

        return array_map( static function ( $item ) {

            return substr( $item, -1 ) === '-' && strlen( $item ) > 1
                ? [ 'name' => substr( $item, 0, -1 ), 'descending' => true ]
                : [ 'name' => $item ];
        }, $items );
    }

    /**
     * A field's list as text for a URL.
     *
     * @param  string       $field metrics, dimensions, sort or segment
     * @param  array<mixed> $list
     * @return string
     */
    public static function toText( $field, array $list ) {

        if ( $field === 'segment' ) {

            return ConstraintParts::toText( $list );
        }

        if ( $field === 'sort' ) {

            return implode( ',', array_map( static function ( $sort ) {

                $sort = (array) $sort;

                return $sort['name'] . ( ! empty( $sort['descending'] ) ? '-' : '' );
            }, $list ) );
        }

        return implode( ',', $list );
    }
}
