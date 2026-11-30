<?php
namespace OWA\Module\Base\Classes;

/**
 * A filter's two forms, and the one place each is turned into the other.
 *
 * PARTS are how a definition stores a filter -- a shipped report's JSON, a
 * custom report, a user's version of a shipped report, a funnel:
 *
 *   [ { "dimension": "sessionMedium", "value": "referral" },
 *     { "dimension": "pageTitle", "operator": "=@", "value": "tent" },
 *     { "dimension": "attributedAd", "operator": "notEmpty" },
 *     { "dimension": "pagePath", "fromParam": "pagePath" } ]
 *
 * `operator` is one of ResultSetManager::CONSTRAINT_OPERATORS, `==` when it is
 * left out, or one of EMPTY_TESTS, which take no value. `fromParam` takes the
 * value from a request parameter the definition declares; only a shipped
 * definition declares one.
 *
 * TEXT is how a filter travels on a URL -- a report link, the report table's
 * filter pills, the `constraints` of the heatmap overlay's v1/reports link -- and what
 * ResultSetManager reads: `name<op>value` clauses joined by commas, each value
 * escaped by ResultSetManager::constraintValue().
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

                $out[] = $part['dimension'] . self::EMPTY_TESTS[ $operator ];
                continue;
            }

            if ( array_key_exists( 'fromParam', $part ) ) {

                $name  = (string) $part['fromParam'];
                $value = isset( $values[ $name ] ) ? $values[ $name ] : '';

            } else {

                $value = isset( $part['value'] ) ? $part['value'] : '';
            }

            $out[] = $part['dimension'] . $operator . ResultSetManager::constraintValue( (string) $value );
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
