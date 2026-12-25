<?php

namespace OWA\Core\Db;

/**
 * The installation's dialect: what its driver's OWA_SQL_* constants spell.
 *
 * The constants are defined when the driver class loads, which a connection
 * does. Code that renders SQL before any connection exists (EventPredicate,
 * tested alone) loads the driver first.
 */
class DriverDialect implements Dialect {

    public function contains( $needle, $haystack ) {

        return sprintf( OWA_SQL_CONTAINS, $needle, $haystack );
    }

    public function notContains( $needle, $haystack ) {

        return sprintf( OWA_SQL_NOT_CONTAINS, $needle, $haystack );
    }

    public function startsWith( $prefix, $subject ) {

        return sprintf( OWA_SQL_STARTS_WITH, $prefix, $subject );
    }

    public function matches( $subject, $pattern ) {

        return sprintf( '%s %s %s', $subject, OWA_SQL_REGEXP, $pattern );
    }

    public function notMatches( $subject, $pattern ) {

        return sprintf( '%s %s %s', $subject, OWA_SQL_NOTREGEXP, $pattern );
    }

    public function literal( $value ) {

        // Both MySQL and MariaDB read a backslash in a literal as an escape.
        return "'" . str_replace( [ '\\', "'" ], [ '\\\\', "''" ], (string) $value ) . "'";
    }

    public function text( $expression ) {

        return sprintf( 'CAST(%s AS CHAR)', $expression );
    }

    public function concat( array $terms ) {

        // A third-party driver's dialect may predate the constant; CONCAT() is the common spelling.
        return sprintf( defined( 'OWA_SQL_CONCAT' ) ? OWA_SQL_CONCAT : 'CONCAT(%s)', implode( ', ', $terms ) );
    }

    public function groupKey( array $terms ) {

        return sprintf( OWA_SQL_GROUP_KEY, implode( ', ', $terms ) );
    }

    public function calendarPart( $part, $yyyymmdd ) {

        $templates = [
            'dayOfWeek'  => OWA_SQL_DAY_OF_WEEK,
            'dayOfYear'  => OWA_SQL_DAY_OF_YEAR,
            'weekOfYear' => OWA_SQL_WEEK_OF_YEAR,
        ];

        if ( ! isset( $templates[ $part ] ) ) {

            throw new \InvalidArgumentException( sprintf(
                '"%s" is not a calendar part. Known: %s.', $part, implode( ', ', array_keys( $templates ) ) ) );
        }

        return sprintf( $templates[ $part ], sprintf( OWA_SQL_DATE_FROM_YYYYMMDD, $yyyymmdd ) );
    }
}
