<?php

namespace OWA\Module\Redshift\Classes;

/**
 * A result's column names as the query spelled them.
 *
 * Redshift and Postgres fold an unquoted name to lower case, so `COUNT(*) AS
 * pageViews` comes back as `pageviews`, and Redshift folds a quoted one too
 * unless the session turns that off. ResultSetManager reads a row by the alias
 * it wrote, so each name a query gives after AS is put back as it was written.
 */
class ResultColumns {

    /**
     * @param list<array<string, mixed>> $rows
     * @param string $sql the statement that returned them
     * @return list<array<string, mixed>>
     */
    public static function restoreCase( array $rows, $sql ) {

        $names = self::names( $sql );

        if ( ! $names || ! $rows ) {

            return $rows;
        }

        return array_map( static function ( array $row ) use ( $names ) {

            return self::restoreRow( $row, $names );

        }, $rows );
    }

    /**
     * One row; see restoreCase().
     *
     * @param array<string, mixed> $row
     * @param array<string, string> $names folded name => as written
     * @return array<string, mixed>
     */
    public static function restoreRow( array $row, array $names ) {

        $restored = [];

        foreach ( $row as $column => $value ) {

            $restored[ $names[ (string) $column ] ?? (string) $column ] = $value;
        }

        return $restored;
    }

    /**
     * Each alias in $sql whose folded form differs from it.
     *
     * @param string $sql
     * @return array<string, string> folded name => as written
     */
    public static function names( $sql ) {

        // Not a type: CAST(x AS INTEGER) has a bracket after the name.
        preg_match_all( '/\bAS\s+([A-Za-z_][A-Za-z0-9_]*)\b(?!\s*[()])/i', (string) $sql, $m );

        $names = [];

        foreach ( $m[1] as $alias ) {

            $folded = strtolower( $alias );

            if ( $folded !== $alias ) {

                $names[ $folded ] = $alias;
            }
        }

        return $names;
    }
}
