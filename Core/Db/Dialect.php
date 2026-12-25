<?php

namespace OWA\Core\Db;

/**
 * How a database spells what reading the cube needs and SQL does not
 * standardise.
 *
 * A read of a Property's cube asks the connection it runs on for its dialect
 * (Db::dialect()), so a cube in another store is read in that store's SQL. The
 * installation's own connection answers with DriverDialect: the spellings its
 * driver's OWA_SQL_* constants give.
 *
 * Each method but literal() takes SQL expressions and returns one. Nothing
 * else is escaped or bound here: the caller passes a placeholder, a column or
 * a literal it has already made safe. At most one argument of a call is a
 * placeholder, so a dialect may write its arguments in any order without
 * moving a binding.
 *
 * What SQL does standardise -- COUNT, SUM, COALESCE, CASE, comparisons,
 * arithmetic -- is written where it is used and is not here.
 */
interface Dialect {

    /**
     * True where $haystack holds $needle anywhere. Not LIKE: % and _ in the
     * needle are characters, not wildcards.
     *
     * @param string $needle   SQL
     * @param string $haystack SQL
     * @return string
     */
    public function contains( $needle, $haystack );

    /**
     * True where $haystack does not hold $needle.
     *
     * @param string $needle   SQL
     * @param string $haystack SQL
     * @return string
     */
    public function notContains( $needle, $haystack );

    /**
     * True where $subject begins with $prefix. Not LIKE, as contains().
     *
     * @param string $prefix  SQL
     * @param string $subject SQL
     * @return string
     */
    public function startsWith( $prefix, $subject );

    /**
     * True where $subject matches the regular expression $pattern.
     *
     * @param string $subject SQL
     * @param string $pattern SQL
     * @return string
     */
    public function matches( $subject, $pattern );

    /**
     * True where $subject does not match $pattern.
     *
     * @param string $subject SQL
     * @param string $pattern SQL
     * @return string
     */
    public function notMatches( $subject, $pattern );

    /**
     * $value as a string literal.
     *
     * For text OWA writes itself, such as a separator in a declared dimension.
     * A value from a request is bound, never written as a literal.
     *
     * @param string $value
     * @return string SQL
     */
    public function literal( $value );

    /**
     * $expression as text, whatever its type, at any length.
     *
     * @param string $expression SQL
     * @return string
     */
    public function text( $expression );

    /**
     * The terms joined end to end, NULL when any of them is NULL.
     *
     * NULL-propagating is the contract, not a detail: a group key marks an
     * unset dimension by testing CONCAT('v', column) for NULL.
     *
     * @param list<string> $terms SQL, at least one
     * @return string
     */
    public function concat( array $terms );

    /**
     * A result row's group key: the terms, none of them NULL, joined by
     * CHAR(31). ResultSetManager::groupKeyOf() computes the same string in PHP
     * from a fetched row, so it must match byte for byte.
     *
     * @param list<string> $terms SQL, at least one
     * @return string
     */
    public function groupKey( array $terms );

    /**
     * A calendar part of a date held as a yyyymmdd integer:
     *
     *   dayOfWeek   1 for Sunday through 7 for Saturday
     *   dayOfYear   1 through 366
     *   weekOfYear  the ISO 8601 week, 1 through 53
     *
     * @param string $part     dayOfWeek, dayOfYear or weekOfYear
     * @param string $yyyymmdd SQL
     * @return string
     * @throws \InvalidArgumentException for any other part
     */
    public function calendarPart( $part, $yyyymmdd );
}
