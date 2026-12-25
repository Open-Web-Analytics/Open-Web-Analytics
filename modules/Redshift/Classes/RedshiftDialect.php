<?php

namespace OWA\Module\Redshift\Classes;

/**
 * How Amazon Redshift spells what reading the cube needs.
 *
 * Every spelling here is also PostgreSQL's, so CI runs this dialect's SQL on a
 * Postgres server (tests/PostgresReadTest.php). Where the two engines differ,
 * the spelling is one both read the same way.
 *
 * CASE. MySQL compares the cube's text case-blind (its collation is
 * utf8_general_ci), so a filter on "/Pricing" matches "/pricing" and a report
 * groups them as one row. Redshift does the same for `=`, grouping and sorting
 * only in a database created with COLLATE CASE_INSENSITIVE, which the store's
 * database must be. The substring and pattern tests here are case-blind by
 * themselves, whatever the database.
 */
class RedshiftDialect implements \OWA\Core\Db\Dialect {

    /**
     * Redshift's longest VARCHAR, in bytes. A VARCHAR written without a length
     * is 256 bytes there, so text() names this one.
     */
    const MAX_VARCHAR = 65535;

    public function contains( $needle, $haystack ) {

        return sprintf( 'STRPOS(LOWER(%s), LOWER(%s)) > 0', $haystack, $needle );
    }

    public function notContains( $needle, $haystack ) {

        return sprintf( 'STRPOS(LOWER(%s), LOWER(%s)) = 0', $haystack, $needle );
    }

    public function startsWith( $prefix, $subject ) {

        return sprintf( 'STRPOS(LOWER(%s), LOWER(%s)) = 1', $subject, $prefix );
    }

    /**
     * REGEXP_INSTR with the 'i' parameter rather than the ~ operator, which
     * tells case apart. Its arguments are the same in both engines: start at
     * 1, the first occurrence, the position where it begins.
     */
    public function matches( $subject, $pattern ) {

        return sprintf( "REGEXP_INSTR(%s, %s, 1, 1, 0, 'i') > 0", $subject, $pattern );
    }

    public function notMatches( $subject, $pattern ) {

        return sprintf( "REGEXP_INSTR(%s, %s, 1, 1, 0, 'i') = 0", $subject, $pattern );
    }

    /**
     * A backslash is written as CHR(92) and joined on: how a literal reads a
     * backslash depends on a setting in Postgres and is an escape in Redshift.
     */
    public function literal( $value ) {

        $pieces = array_map( static function ( $piece ) {

            return "'" . str_replace( "'", "''", $piece ) . "'";

        }, explode( '\\', (string) $value ) );

        return count( $pieces ) === 1 ? $pieces[0] : '(' . implode( ' || CHR(92) || ', $pieces ) . ')';
    }

    public function text( $expression ) {

        return sprintf( 'CAST(%s AS VARCHAR(%d))', $expression, self::MAX_VARCHAR );
    }

    /**
     * || rather than CONCAT(), which takes exactly two arguments in Redshift.
     * Each term as text, because || joins text.
     */
    public function concat( array $terms ) {

        return '(' . implode( ' || ', array_map( [ $this, 'text' ], $terms ) ) . ')';
    }

    public function groupKey( array $terms ) {

        return '(' . implode( ' || CHR(31) || ', array_map( [ $this, 'text' ], $terms ) ) . ')';
    }

    /**
     * EXTRACT's DOW counts from 0 for Sunday; MySQL's DAYOFWEEK from 1. Its
     * WEEK is the ISO 8601 week in both engines, as WEEKOFYEAR is.
     */
    public function calendarPart( $part, $yyyymmdd ) {

        $fields = [
            'dayOfWeek'  => 'CAST(EXTRACT(DOW FROM %s) AS INTEGER) + 1',
            'dayOfYear'  => 'CAST(EXTRACT(DOY FROM %s) AS INTEGER)',
            'weekOfYear' => 'CAST(EXTRACT(WEEK FROM %s) AS INTEGER)',
        ];

        if ( ! isset( $fields[ $part ] ) ) {

            throw new \InvalidArgumentException( sprintf(
                '"%s" is not a calendar part. Known: %s.', $part, implode( ', ', array_keys( $fields ) ) ) );
        }

        return sprintf( $fields[ $part ], sprintf( "TO_DATE(CAST(%s AS VARCHAR(8)), 'YYYYMMDD')", $yyyymmdd ) );
    }

    /**
     * The Redshift type of a column declared with MySQL's.
     *
     * A Redshift VARCHAR's length is in bytes and MySQL's in characters, so a
     * length is multiplied by four, the most bytes a UTF-8 character takes.
     * CHAR becomes VARCHAR too: Redshift's CHAR holds single-byte characters
     * only. A flag (TINYINT) becomes SMALLINT, Redshift's smallest integer.
     * A custom dimension's DOUBLE is DOUBLE PRECISION.
     *
     * @param string $mysql_type as an OWA_DTD_* constant spells it, e.g. VARCHAR(255)
     * @return string
     * @throws \InvalidArgumentException for a type with no Redshift column
     */
    public static function columnType( $mysql_type ) {

        $type = strtoupper( trim( (string) $mysql_type ) );

        if ( preg_match( '/^(?:VAR)?CHAR\((\d+)\)$/', $type, $m ) ) {

            return sprintf( 'VARCHAR(%d)', min( 4 * (int) $m[1], self::MAX_VARCHAR ) );
        }

        if ( preg_match( '/^DECIMAL\(\d+,\s*\d+\)$/', $type ) ) {

            return str_replace( ' ', '', $type );
        }

        $types = [
            'BIGINT'     => 'BIGINT',
            'DOUBLE'     => 'DOUBLE PRECISION',
            'INT'        => 'INTEGER',
            'INTEGER'    => 'INTEGER',
            'SMALLINT'   => 'SMALLINT',
            'TEXT'       => 'VARCHAR(' . self::MAX_VARCHAR . ')',
            'JSON'       => 'VARCHAR(' . self::MAX_VARCHAR . ')',
            'MEDIUMTEXT' => 'VARCHAR(' . self::MAX_VARCHAR . ')',
            'TIMESTAMP'  => 'TIMESTAMP',
        ];

        if ( isset( $types[ $type ] ) ) {

            return $types[ $type ];
        }

        if ( preg_match( '/^TINYINT(?:\(\d+\))?$/', $type ) ) {

            return 'SMALLINT';
        }

        throw new \InvalidArgumentException( sprintf( 'A %s column has no Redshift type.', $mysql_type ) );
    }
}
