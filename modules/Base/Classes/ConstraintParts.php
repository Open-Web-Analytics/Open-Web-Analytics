<?php
namespace OWA\Module\Base\Classes;

/**
 * A filter's two forms, the one place each is turned into the other, and the
 * one check of a filter's parts (problems()).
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
 *
 * TEXT is how a filter travels on a URL -- a report link, the report table's
 * filter pills, a segment, the `constraints` of the heatmap overlay's link --
 * and what ResultSetManager::constraintsStringToArray() reads: `name<op>value`
 * clauses joined by commas, each value escaped by
 * ResultSetManager::constraintValue(). It names no kind; a name is a metric's
 * or a dimension's.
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

    /**
     * Parts as text.
     *
     * Every value is escaped (ResultSetManager::constraintValue()), so a comma
     * or % in it stays its own. A part's fromParam value is read from
     * $values. The text is not URL-encoded here: the link that carries it is
     * (Template::makeLink()).
     *
     * @param  array<mixed>          $parts
     * @param  array<string, string> $values parameter name => value, for a part's fromParam
     * @return string
     */
    public static function toText( array $parts, array $values = [] ) {

        $out = [];

        foreach ( $parts as $part ) {

            $part     = (array) $part;
            $operator = isset( $part['operator'] ) ? (string) $part['operator'] : '==';

            if ( isset( self::EMPTY_TESTS[ $operator ] ) ) {

                $out[] = self::nameOf( $part ) . self::EMPTY_TESTS[ $operator ];
                continue;
            }

            if ( array_key_exists( 'fromParam', $part ) ) {

                $name  = (string) $part['fromParam'];
                $value = isset( $values[ $name ] ) ? $values[ $name ] : '';

            } else {

                $value = isset( $part['value'] ) ? $part['value'] : '';
            }

            $out[] = self::nameOf( $part ) . $operator . ResultSetManager::constraintValue( (string) $value );
        }

        return implode( ',', $out );
    }

    /**
     * Text as parts, or null when a clause has no operator after a name.
     *
     * Split as ResultSetManager reads it (clause()). `name==(not set)` is the
     * part `empty`, `name!=(not set)` the part `notEmpty`. `==` is left out,
     * as an author leaves it out. An empty clause -- between two commas, or
     * after the last -- is no part.
     *
     * @param  string $text
     * @return list<array{dimension: string, operator?: string, value?: string}>|null
     */
    public static function fromText( $text ) {

        $parts = [];

        foreach ( explode( ',', (string) $text ) as $clause ) {

            if ( trim( $clause ) === '' ) {

                continue;
            }

            $c = self::clause( $clause );

            if ( $c === null ) {

                return null;
            }

            $part = [ 'dimension' => trim( $c['name'] ) ];
            $test = array_search( $c['operator'] . trim( $c['value'] ), self::EMPTY_TESTS, true );

            if ( $test !== false ) {

                $part['operator'] = $test;

            } else {

                if ( $c['operator'] !== '==' ) {

                    $part['operator'] = $c['operator'];
                }

                $part['value'] = $c['value'];
            }

            $parts[] = $part;
        }

        return $parts;
    }

    /**
     * One clause of the text as name, operator and value, or null when no
     * operator follows a name.
     *
     * At the first operator, in the order of ResultSetManager::
     * CONSTRAINT_OPERATORS, found after the clause's first character; the
     * value may hold one too. The value has constraintValue()'s escapes read
     * back. The name and the value are as written.
     *
     * @param  string $clause
     * @return array{name: string, operator: string, value: string}|null
     */
    public static function clause( $clause ) {

        $clause = (string) $clause;

        foreach ( array_keys( ResultSetManager::CONSTRAINT_OPERATORS ) as $operator ) {

            if ( strpos( $clause, $operator ) ) {

                list( $name, $value ) = explode( $operator, $clause, 2 );

                return [
                    'name'     => $name,
                    'operator' => $operator,
                    'value'    => ResultSetManager::readConstraintValue( $value ),
                ];
            }
        }

        return null;
    }
}
