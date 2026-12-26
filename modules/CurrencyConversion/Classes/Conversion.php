<?php
namespace OWA\Module\CurrencyConversion\Classes;

use OWA\Module\Base\Classes\Currency;

/**
 * Money metrics converted to the Property's currency, and the line the
 * Property's settings show about it. The module's listeners for Base's
 * `currency_amount_sql` and `currency_conversion_status` filters.
 *
 * A row's amount is converted at the rates of the last day before the row's
 * own day that has rates: the previous day's, or the working day before a
 * weekend or holiday. With r(X) the units of X to one euro on that day:
 *
 *     converted = as reported × r(Property's currency) ÷ r(row's currency)
 *
 * Base gives the amount as reported: the row's amount in its own currency's
 * major units, written in minor units of the Property's currency. ¥1000 on a
 * USD Property is 100000, $1000.00. The ratio is dimensionless, so applied to
 * that it gives the converted amount in minor units of the Property's
 * currency: 100000 × 1.0817 ÷ 160.12 = 676, $6.76. It is applied before
 * Base's rounding, so the amount is rounded once, to a whole minor unit.
 *
 * Where either rate is missing -- a currency the ECB does not publish, a day
 * before its first rate -- the ratio is 1, and the row is added as reported.
 */
class Conversion {

    /** The euro's rate to itself, at the rate column's scale (Entity\ExchangeRate::RATE_TYPE). */
    const EURO = '1.0000000000';

    /** The alias the rate lookups give the rates table. */
    const ALIAS = 'owa_fx';

    /**
     * currency_amount_sql: the amount converted to the Property's currency.
     *
     * Returns the value given when the table has no currency or day column, or
     * the Property's currency is not a code.
     *
     * @param  string               $sql     the amount as reported, Base's: round(<amount> * <decimals>)
     * @param  array<string, mixed> $context Core\Metric::inputContext()
     * @return string
     */
    public static function amountSql( $sql, $context = [] ) {

        $context  = (array) $context;
        $property = Currency::normalize( $context['property_currency'] ?? '' );
        $currency = $context['currency_column'] ?? null;
        $day      = $context['date_column'] ?? null;

        if ( $property === '' || ! self::isColumn( $currency ) || ! self::isColumn( $day ) ) {

            return $sql;
        }

        $amount = self::unrounded( (string) $sql ) ?? (string) $sql;

        return sprintf( 'round((%s) * %s)', $amount, self::factorSql( (string) $currency, (string) $day, $property ) );
    }

    /**
     * The ratio one row's amount is multiplied by: 1 for a row in the
     * Property's currency or none, and 1 when either rate is missing.
     *
     * Each rate is a scalar subquery on the rates table's key (currency, day):
     * the currency's latest day before the row's day.
     *
     * @param  string $currency_column the row's currency, qualified
     * @param  string $day_column      the row's day, yyyymmdd, qualified
     * @param  string $property        the Property's currency, normalized
     * @return string
     */
    public static function factorSql( $currency_column, $day_column, $property ) {

        $to   = $property === 'EUR' ? self::EURO : self::rateSql( "'" . $property . "'", $day_column );
        $from = sprintf( "CASE WHEN %s = 'EUR' THEN %s ELSE %s END",
            $currency_column, self::EURO, self::rateSql( $currency_column, $day_column ) );

        return sprintf( "CASE WHEN %1\$s IS NULL OR %1\$s = '' OR %1\$s = '%2\$s' THEN 1 ELSE COALESCE(%3\$s / %4\$s, 1) END",
            $currency_column, $property, $to, $from );
    }

    /**
     * One currency's rate on the last day before a row's day that has one.
     *
     * @param  string $code_sql   the currency: a quoted code or a column
     * @param  string $day_column the row's day, qualified
     * @return string
     */
    public static function rateSql( $code_sql, $day_column ) {

        return sprintf( '(SELECT %1$s.rate FROM %2$s %1$s WHERE %1$s.currency = %3$s AND %1$s.day < %4$s ORDER BY %1$s.day DESC LIMIT 1)',
            self::ALIAS, Rates::table(), $code_sql, $day_column );
    }

    /**
     * The expression inside an outer round(x), or null when the SQL is not one
     * call of round() with one argument.
     *
     * @param  string $sql
     * @return string|null
     */
    public static function unrounded( $sql ) {

        $sql = trim( $sql );
        $len = strlen( $sql );

        if ( strncasecmp( $sql, 'round(', 6 ) !== 0 || substr( $sql, -1 ) !== ')' ) {

            return null;
        }

        $depth = 0;

        for ( $i = 5; $i < $len; $i++ ) {

            $c = $sql[ $i ];

            // A quoted string: skip to its closing quote ('' is an escaped quote).
            if ( $c === "'" ) {

                $i++;

                while ( $i < $len && ( $sql[ $i ] !== "'" || ( $sql[ $i + 1 ] ?? '' ) === "'" ) ) {

                    $i += $sql[ $i ] === "'" ? 2 : 1;
                }

                continue;
            }

            if ( $c === '(' ) {

                $depth++;

            } elseif ( $c === ')' ) {

                $depth--;

                // round()'s own closing parenthesis must be the last character.
                if ( $depth === 0 ) {

                    return $i === $len - 1 ? substr( $sql, 6, $len - 7 ) : null;
                }

            } elseif ( $c === ',' && $depth === 1 ) {

                return null;
            }
        }

        return null;
    }

    /** How far back a row's rate lookup may reach: past a weekend and the longest run of ECB holidays. */
    const LOOKBACK_DAYS = 10;

    /**
     * cube_lookup_tables: the rates, which rateSql() reads beside the cube.
     *
     * @param  mixed $tables another listener's list
     * @return list<array<string, mixed>>
     */
    public static function lookupTables( $tables ) {

        $tables   = is_array( $tables ) ? array_values( $tables ) : [];
        $tables[] = [ 'entity' => Rates::ENTITY, 'day_column' => 'day', 'lookback_days' => self::LOOKBACK_DAYS ];

        return $tables;
    }

    /**
     * currency_conversion_status: the line under a Property's currency.
     *
     * @param  mixed $status   another listener's line, or null
     * @param  mixed $currency the currency chosen
     * @return mixed the line, or $status when no currency is chosen
     */
    public static function status( $status, $currency = '' ) {

        $code = Currency::normalize( $currency );

        if ( $code === '' ) {

            return $status;
        }

        if ( Rates::publishes( $code ) ) {

            return \OWA\Core\CoreAPI::t( 'Conversion is on: revenue in other currencies is converted at the European Central Bank\'s daily reference rate.' );
        }

        return sprintf( \OWA\Core\CoreAPI::t( '%s isn\'t a currency the European Central Bank publishes, so revenue in other currencies is added as reported.' ), $code );
    }

    /**
     * Whether a context value is a column name, plain or qualified.
     *
     * @param  mixed $name
     * @return bool
     */
    private static function isColumn( $name ) {

        return is_string( $name ) && preg_match( '/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?$/', $name ) === 1;
    }
}
