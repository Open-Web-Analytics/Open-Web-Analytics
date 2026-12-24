<?php
namespace OWA\Module\Base\Classes;

/**
 * A dimension whose value is several columns joined, rendered as SQL.
 *
 * WHY THIS IS AN EXPRESSION AND NOT A COLUMN
 * ------------------------------------------
 * The alternative is a cube pass that writes the joined value into a real
 * column. Grouping by the expression costs about a tenth more than grouping by
 * the columns, and NEITHER form can use an index for the grouping, because the
 * query ranges on yyyymmdd before it groups. A functional index on the CONCAT
 * is accepted by MySQL 8.4 and then ignored by the optimiser.
 *
 * So the column buys no speed, and it costs: six more columns against the
 * 65,535-byte row limit, two of them duplicating a 1024-byte page_path and its
 * query string, plus a rebuild every time one is added.
 *
 * TWO KINDS
 * ---------
 * `sql()` joins several columns into one value; `datePart()` reads a component
 * out of one. They have nothing in common except the thing below, which is why
 * they live together: both produce SQL rather than a column name, and the
 * reporting seam has to be told that once rather than once per kind.
 *
 * WHAT THE ALIAS PLACEHOLDER IS FOR
 * ---------------------------------
 * ResultSetManager::lookupDimension() writes the table alias in front of a
 * column name, which would turn `CONCAT_WS(' / ', source, medium)` into
 * `event.CONCAT_WS(...)` -- a call to a function in a schema named event. The
 * emitted SQL therefore carries `%1$s` wherever the alias belongs and the seam
 * substitutes rather than prefixes.
 *
 * IN WHICH DIALECT
 * ----------------
 * Written in the Db\Dialect given, or the installation's. A dimension is
 * registered once, at boot, in the installation's; the seam renders it again
 * from its entry (forEntry()) in the dialect of the connection the query runs
 * on, which for a cube in another store is that store's.
 */
class DimensionExpression {

    /** Column names are identifiers; anything else is a mistake, not a value. */
    const COLUMN = '/^[a-zA-Z_][a-zA-Z0-9_]*$/';

    /**
     * SQL for a dimension declared as `parts` plus a `separator`.
     *
     * NULL IS NOT CONTAGIOUS HERE, which is the whole reason this is not one
     * CONCAT call. Four of the six declared dimensions join a nullable column,
     * and plain CONCAT answers NULL when any argument is NULL -- so a page with
     * no query string would leave `/pricing` and arrive as `(not set)`,
     * silently merging every unparameterised page in the report into one row.
     * Each part after the first contributes its separator AND its value, or
     * neither.
     *
     * CONCAT_WS skips NULLs correctly but has only one separator for the whole
     * call, and fullPageUrl needs two different ones -- nothing between host
     * and path, a '?' before the query.
     *
     * An all-absent row answers NULL rather than '', so it groups with the
     * other absences under `(not set)` instead of forming a second empty row
     * beside them.
     *
     * @param string[]        $parts      column names, at least two
     * @param string|string[] $separator  one for every gap, or one per gap
     * @param \OWA\Core\Db\Dialect|null $dialect  null for the installation's
     * @return string  SQL with %1$s where the table alias belongs
     */
    public static function sql( array $parts, $separator, $dialect = null ) {

        $dialect = $dialect ?: new \OWA\Core\Db\DriverDialect();

        $parts = array_values( $parts );

        if ( count( $parts ) < 2 ) {

            throw new \InvalidArgumentException(
                'A concatenated dimension needs at least two parts.' );
        }

        foreach ( $parts as $column ) {

            if ( ! preg_match( self::COLUMN, (string) $column ) ) {

                throw new \InvalidArgumentException( sprintf(
                    '"%s" is not a column name.', $column ) );
            }
        }

        // One separator fills every gap; a list gives each gap its own, and
        // must have exactly one fewer entry than there are parts.
        $gaps = count( $parts ) - 1;

        if ( ! is_array( $separator ) ) {

            $separator = array_fill( 0, $gaps, (string) $separator );
        }

        $separator = array_values( $separator );

        if ( count( $separator ) !== $gaps ) {

            throw new \InvalidArgumentException( sprintf(
                '%d parts need %d separators, not %d.',
                count( $parts ), $gaps, count( $separator ) ) );
        }

        foreach ( $separator as $gap ) {

            /*
             * NO PERCENT SIGN, because the emitted SQL is sprintf'd more than
             * once and only the first substitution is ours. The '=@' operator
             * builds its clause with sprintf( 'LOCATE(%s, %s) > 0', value,
             * operand ) -- by which point the alias is already in and any
             * escaping we did has been collapsed -- so a separator carrying a
             * percent would be read there as a third specifier against two
             * arguments, and PHP 8 raises ArgumentCountError. Escaping it here
             * cannot survive that second pass, and a separator is punctuation
             * between two column values, so refusing costs nothing.
             */
            if ( strpos( (string) $gap, '%' ) !== false ) {

                throw new \InvalidArgumentException(
                    'A separator may not contain a percent sign.' );
            }
        }

        $terms = [ sprintf( "COALESCE(%%1\$s.%s,'')", $parts[0] ) ];

        for ( $i = 1; $i < count( $parts ); $i++ ) {

            $terms[] = sprintf(
                "CASE WHEN %%1\$s.%1\$s IS NULL OR %%1\$s.%1\$s = '' THEN '' ELSE %2\$s END",
                $parts[ $i ], $dialect->concat( [ self::literal( $separator[ $i - 1 ] ), '%1$s.' . $parts[ $i ] ] ) );
        }

        return sprintf( "NULLIF(%s, '')", $dialect->concat( $terms ) );
    }

    /**
     * A registered expression dimension's SQL in $dialect, from the parts,
     * separator, date part and source column its entry keeps
     * (Module::registerDimensionsFromConfig()).
     *
     * @param array<string, mixed>    $entry   a DimensionRegistry entry
     * @param \OWA\Core\Db\Dialect $dialect
     * @return string|null  SQL with %1$s where the table alias belongs; null
     *                      when the entry does not say how to write it
     */
    public static function forEntry( array $entry, $dialect ) {

        if ( isset( $entry['parts'], $entry['separator'] ) ) {

            return self::sql( (array) $entry['parts'], $entry['separator'], $dialect );
        }

        if ( isset( $entry['datePart'], $entry['sourceColumn'] ) ) {

            return self::datePart( (string) $entry['sourceColumn'], (string) $entry['datePart'], $dialect );
        }

        return null;
    }

    /**
     * A separator as a SQL string literal.
     *
     * Separators come from a config file rather than from a request, so this is
     * not the injection boundary -- it is here so that a declaration cannot
     * produce SQL that fails to parse. Percent signs are refused in sql()
     * rather than escaped here, for the reason given there.
     *
     * @param string $value
     * @return string
     */
    private static function literal( $value ) {

        return "'" . str_replace(
            [ '\\', "'" ], [ '\\\\', "''" ], (string) $value ) . "'";
    }

    /**
     * The date parts, and how each is read out of a yyyymmdd INT.
     *
     * READ FROM yyyymmdd, NOT FROM ts, and that is a correctness decision
     * rather than a convenience -- see the note on OWA_SQL_DATE_FROM_YYYYMMDD.
     * The short version: `ts` is epoch microseconds and a SQL date function
     * applied to it answers in the DATABASE's timezone, while `yyyymmdd` was
     * written by PHP in the installation's configured one. On this
     * installation those are seven hours apart. yyyymmdd already has the
     * decision baked in, so a part read from it cannot disagree with the
     * `date` dimension or with the partition the row lives in.
     *
     * Four of the seven are integer arithmetic on the INT itself, so no date
     * value is built and nothing dialect-specific is used. Only the three that
     * need a calendar -- which day of the week a date fell on, and the two
     * counts within a year -- go through the dialect.
     *
     * The time of day is not in yyyymmdd: CLOCK_PARTS read `hhmm`.
     */
    const PARTS = [
        'year'       => 'FLOOR(%1$s.%2$s / 10000)',
        'month'      => 'FLOOR(MOD(%1$s.%2$s, 10000) / 100)',
        'day'        => 'MOD(%1$s.%2$s, 100)',
        'yearMonth'  => 'FLOOR(%1$s.%2$s / 100)',
        'dayOfWeek'  => null,
        'dayOfYear'  => null,
        'weekOfYear' => null,
    ];

    /**
     * The parts of the time of day, read out of the `hhmm` SMALLINT (2330).
     *
     * hhmm is written beside yyyymmdd, from the same ts in the same zone
     * (TrackingEventHelpers::deriveHhmm()), so dateHour joins two columns
     * that cannot disagree. Integer arithmetic, like the day parts. A row
     * without hhmm reads NULL, which is (not set).
     */
    const CLOCK_PARTS = [
        'hour'     => 'FLOOR(%1$s.%2$s / 100)',
        'minute'   => 'MOD(%1$s.%2$s, 100)',
        // The day and the hour together: 2026092518.
        'dateHour' => '(%1$s.yyyymmdd * 100 + FLOOR(%1$s.%2$s / 100))',
    ];

    /**
     * SQL for one component of a date.
     *
     * @param string $column  the yyyymmdd column; hhmm for CLOCK_PARTS
     * @param string $part    a key of PARTS or CLOCK_PARTS
     * @param \OWA\Core\Db\Dialect|null $dialect  null for the installation's
     * @return string  SQL with %1$s where the table alias belongs
     */
    public static function datePart( $column, $part, $dialect = null ) {

        if ( ! preg_match( self::COLUMN, (string) $column ) ) {

            throw new \InvalidArgumentException( sprintf(
                '"%s" is not a column name.', $column ) );
        }

        if ( array_key_exists( (string) $part, self::CLOCK_PARTS ) ) {

            return sprintf( self::CLOCK_PARTS[ $part ], '%1$s', $column );
        }

        if ( ! array_key_exists( (string) $part, self::PARTS ) ) {

            throw new \InvalidArgumentException( sprintf(
                '"%s" is not a date part. Known: %s.',
                $part, implode( ', ', array_merge(
                    array_keys( self::PARTS ), array_keys( self::CLOCK_PARTS ) ) ) ) );
        }

        $template = self::PARTS[ $part ];

        if ( $template !== null ) {

            return sprintf( $template, '%1$s', $column );
        }

        /*
         * THE EMITTED SQL IS sprintf'd AGAIN, by the seam, to put the alias in.
         * STR_TO_DATE's format is '%Y%m%d', so handing that straight back would
         * have the second pass read %Y as a specifier and raise ValueError --
         * the same trap that makes a percent illegal in a join separator, which
         * is why that one is refused outright rather than escaped.
         *
         * Here the percents are not the caller's to give up, so they are
         * escaped instead: build with a placeholder the format cannot contain,
         * double every literal percent, then put the real placeholder in.
         */
        $marker = "\x00alias\x00";

        $dialect = $dialect ?: new \OWA\Core\Db\DriverDialect();
        $sql     = $dialect->calendarPart( (string) $part, $marker . '.' . $column );

        return str_replace( $marker, '%1$s', str_replace( '%', '%%', $sql ) );
    }

}
