<?php
namespace OWA\Module\Base\Classes;

/**
 * A filter's parts, and the one check of them (problems()).
 *
 * PARTS are a filter as REST takes it and as every definition stores it -- a
 * shipped report's JSON, a custom report, a user's version of a shipped
 * report, a funnel. Dimension filters and metric filters are two lists,
 * `dimensionFilters` and `metricFilters` (ResultSetManager::FILTER_PARAMS):
 *
 *   "dimensionFilters": [ { "dimension": "sessionMedium", "value": "referral" },
 *                         { "dimension": "pageTitle", "operator": "=@", "value": "tent" },
 *                         { "dimension": "attributedAd", "operator": "notEmpty" },
 *                         { "dimension": "pagePath", "fromParam": "pagePath" } ],
 *   "metricFilters":    [ { "metric": "pageViews", "operator": ">=", "value": 10 } ]
 *
 * `operator` is one of ResultSetManager::CONSTRAINT_OPERATORS, `==` when it is
 * left out, or, for a dimension, one of EMPTY_TESTS, which take no value.
 * `fromParam` takes the value from a request parameter the definition
 * declares; only a shipped definition declares one.
 */
final class ConstraintParts {

    /**
     * The empty tests a part may name, and the clause tail each is as text.
     * ResultSetManager::emptyTestFor() reads that tail back as the empty
     * test; "(not set)" is the label for NULL and '', never a stored value.
     */
    const EMPTY_TESTS = [
        'empty'    => '==(not set)',
        'notEmpty' => '!=(not set)',
    ];

    /** The keys a part of each kind may have; `fromParam` as well where a caller allows it. */
    const KEYS = [
        'dimension' => [ 'dimension', 'operator', 'value' ],
        'metric'    => [ 'metric', 'operator', 'value' ],
    ];

    /**
     * Why $parts are not filters of $kind: one message for each part refused,
     * empty when they are taken.
     *
     * The shape alone: whether a name is a dimension or a metric, and of the
     * Property, is ResultSetManager's to say (setFilters()), and a definition's.
     *
     * @param  mixed  $parts
     * @param  string $kind      'dimension' or 'metric'
     * @param  bool   $fromParam a part may take its value from a parameter instead
     * @return list<string>
     */
    public static function problems( $parts, $kind, $fromParam = false ) {

        if ( ! isset( self::KEYS[ $kind ] ) ) {

            throw new \InvalidArgumentException( 'A filter is of a dimension or a metric, not ' . $kind . '.' );
        }

        if ( ! is_array( $parts ) || ! array_is_list( $parts ) ) {

            return [ \OWA\Core\CoreAPI::t( 'Not a list of filters.' ) ];
        }

        $keys      = array_merge( self::KEYS[ $kind ], $fromParam ? [ 'fromParam' ] : [] );
        $operators = array_keys( ResultSetManager::CONSTRAINT_OPERATORS );
        $problems  = [];

        foreach ( $parts as $i => $part ) {

            $n = $i + 1;

            if ( ! is_array( $part ) || ( $part && array_is_list( $part ) ) ) {

                $problems[] = sprintf( \OWA\Core\CoreAPI::t( 'Filter %d is not an object.' ), $n );
                continue;
            }

            $unknown = array_diff( array_map( 'strval', array_keys( $part ) ), $keys );

            if ( $unknown ) {

                $problems[] = sprintf( \OWA\Core\CoreAPI::t( 'Filter %1$d has %2$s, which a %3$s filter does not take. It takes %4$s.' ),
                    $n, implode( ', ', $unknown ), $kind, implode( ', ', $keys ) );
                continue;
            }

            $name = $part[ $kind ] ?? null;

            if ( ! is_string( $name ) || trim( $name ) === '' ) {

                $problems[] = sprintf( \OWA\Core\CoreAPI::t( 'Filter %1$d names no %2$s.' ), $n, $kind );
                continue;
            }

            $operator = $part['operator'] ?? '==';

            if ( ! is_string( $operator ) || ! ( in_array( $operator, $operators, true )
                    || ( $kind === 'dimension' && isset( self::EMPTY_TESTS[ $operator ] ) ) ) ) {

                $problems[] = sprintf( \OWA\Core\CoreAPI::t( '%1$s is not an operator a %2$s filter takes.' ),
                    is_scalar( $operator ) ? (string) $operator : gettype( $operator ), $kind );
                continue;
            }

            $hasValue = array_key_exists( 'value', $part );
            $hasParam = array_key_exists( 'fromParam', $part );

            if ( isset( self::EMPTY_TESTS[ $operator ] ) ) {

                if ( $hasValue || $hasParam ) {

                    $problems[] = sprintf( \OWA\Core\CoreAPI::t( 'The filter on %1$s is %2$s, which takes no value.' ), $name, $operator );
                }

                continue;
            }

            if ( $hasValue && $hasParam ) {

                $problems[] = sprintf( \OWA\Core\CoreAPI::t( 'The filter on %s has a value and a parameter; give one.' ), $name );
                continue;
            }

            $given = $hasParam ? $part['fromParam'] : ( $part['value'] ?? null );

            if ( ! ( is_string( $given ) || is_int( $given ) || is_float( $given ) ) || trim( (string) $given ) === '' ) {

                $problems[] = sprintf( \OWA\Core\CoreAPI::t( 'The filter on %s has no value.' ), $name );
            }
        }

        return $problems;
    }

    /**
     * A part's name: its dimension's or its metric's.
     *
     * @param  array<mixed> $part
     * @return string
     */
    public static function nameOf( array $part ) {

        return (string) ( $part['dimension'] ?? $part['metric'] ?? '' );
    }
}
