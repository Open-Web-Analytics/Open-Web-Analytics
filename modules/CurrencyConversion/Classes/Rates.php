<?php
namespace OWA\Module\CurrencyConversion\Classes;

/**
 * The stored rates: owa_exchange_rate (Entity\ExchangeRate).
 *
 * store() writes what a file gives, a run of days at a time: it reads what the
 * table holds for those days, inserts the rows it lacks and updates the rows
 * whose rate differs. A row whose rate is unchanged is not written, so storing
 * the same file twice writes nothing the second time.
 *
 * @phpstan-import-type Rate from Ecb
 * @phpstan-type Stored array{inserted: int, updated: int, unchanged: int}
 * @phpstan-type Plan array{insert: list<Rate>, update: list<Rate>, unchanged: int}
 */
class Rates {

    /** The entity, as entityFactory() takes it. */
    const ENTITY = 'currency_conversion.exchange_rate';

    /** Days read and written together: about 1,800 rows. */
    const DAYS_PER_WRITE = 60;

    /** Rows in one INSERT. */
    const ROWS_PER_INSERT = 500;

    /** @return string the table's name, prefixed */
    public static function table() {

        return \OWA\Core\CoreAPI::entityFactory( self::ENTITY )->getTableName();
    }

    /**
     * Store rates, a run of DAYS_PER_WRITE days at a time.
     *
     * A run that fails part way keeps the days before it: storing the file
     * again completes it.
     *
     * @param  iterable<Rate> $rates grouped by day, as Ecb::parse() gives them
     * @param  int|null       $now   fetched_at for the rows written; null for now
     * @return Stored|false false when a statement was refused
     */
    public static function store( iterable $rates, $now = null ) {

        $now   = $now === null ? time() : (int) $now;
        $out   = [ 'inserted' => 0, 'updated' => 0, 'unchanged' => 0 ];
        $chunk = [];

        foreach ( $rates as $rate ) {

            if ( ! isset( $chunk[ $rate['day'] ] ) && count( $chunk ) >= self::DAYS_PER_WRITE ) {

                if ( ! self::write( $chunk, $now, $out ) ) {

                    return false;
                }

                $chunk = [];
            }

            $chunk[ $rate['day'] ][ $rate['currency'] ] = $rate['rate'];
        }

        if ( $chunk && ! self::write( $chunk, $now, $out ) ) {

            return false;
        }

        return $out;
    }

    /**
     * What storing a run of days changes, against what the table holds for them.
     *
     * @param  array<int, array<string, string>> $given    day => currency => rate
     * @param  array<int, array<string, string>> $existing day => currency => rate, as stored
     * @return Plan
     */
    public static function plan( array $given, array $existing ) {

        $plan = [ 'insert' => [], 'update' => [], 'unchanged' => 0 ];

        foreach ( $given as $day => $rates ) {

            foreach ( $rates as $currency => $rate ) {

                $row = [ 'day' => (int) $day, 'currency' => (string) $currency, 'rate' => (string) $rate ];

                if ( ! isset( $existing[ $day ][ $currency ] ) ) {

                    $plan['insert'][] = $row;

                } elseif ( self::canonical( $existing[ $day ][ $currency ] ) !== self::canonical( $rate ) ) {

                    $plan['update'][] = $row;

                } else {

                    $plan['unchanged']++;
                }
            }
        }

        return $plan;
    }

    /**
     * A decimal string without leading zeros, trailing zeros or a bare point,
     * so 1.0817000000 as stored equals 1.0817 as published.
     *
     * @param  string $decimal
     * @return string
     */
    public static function canonical( $decimal ) {

        $decimal = (string) $decimal;

        if ( strpos( $decimal, '.' ) !== false ) {

            $decimal = rtrim( rtrim( $decimal, '0' ), '.' );
        }

        $decimal = ltrim( $decimal, '0' );

        return $decimal === '' || $decimal[0] === '.' ? '0' . $decimal : $decimal;
    }

    /**
     * Read what the table holds for a run of days, then write the difference.
     *
     * @param  array<int, array<string, string>> $chunk day => currency => rate
     * @param  int                               $now
     * @param  Stored                            $out   added to
     * @return bool false when a statement was refused
     */
    private static function write( array $chunk, $now, array &$out ) {

        $db    = \OWA\Core\CoreAPI::dbSingleton();
        $table = self::table();

        $currencies = array_keys( array_merge( ...array_values( $chunk ) ) );
        $days       = array_keys( $chunk );

        $errors = $db->queryErrorCount();

        // currency first, as the key is: one range read per currency.
        $rows = $db->get_results( sprintf(
            'SELECT day, currency, rate FROM %s WHERE currency IN (%s) AND day >= ? AND day <= ?',
            $table, implode( ', ', array_fill( 0, count( $currencies ), '?' ) ) ),
            array_merge( $currencies, [ min( $days ), max( $days ) ] ) );

        if ( $db->queryErrorCount() > $errors ) {

            return false;
        }

        $existing = [];

        foreach ( (array) $rows as $row ) {

            $existing[ (int) $row['day'] ][ (string) $row['currency'] ] = (string) $row['rate'];
        }

        $plan = self::plan( $chunk, $existing );

        foreach ( array_chunk( $plan['insert'], self::ROWS_PER_INSERT ) as $batch ) {

            $params = [];

            foreach ( $batch as $row ) {

                array_push( $params, $row['day'], $row['currency'], $row['rate'], Ecb::SOURCE, $now );
            }

            $ok = $db->query( sprintf( 'INSERT INTO %s (day, currency, rate, source, fetched_at) VALUES %s',
                $table, implode( ', ', array_fill( 0, count( $batch ), '(?, ?, ?, ?, ?)' ) ) ), $params );

            if ( $ok === false ) {

                return false;
            }
        }

        foreach ( $plan['update'] as $row ) {

            $ok = $db->query( sprintf( 'UPDATE %s SET rate = ?, source = ?, fetched_at = ? WHERE currency = ? AND day = ?', $table ),
                [ $row['rate'], Ecb::SOURCE, $now, $row['currency'], $row['day'] ] );

            if ( $ok === false ) {

                return false;
            }
        }

        $out['inserted']  += count( $plan['insert'] );
        $out['updated']   += count( $plan['update'] );
        $out['unchanged'] += $plan['unchanged'];

        return true;
    }

    /**
     * Whether the table holds no rate. Also true when it cannot be read.
     *
     * @return bool
     */
    public static function isEmpty() {

        return ! \OWA\Core\CoreAPI::dbSingleton()->get_row( sprintf( 'SELECT day FROM %s LIMIT 1', self::table() ) );
    }

    /**
     * The latest day with a rate, or null for none.
     *
     * @return int|null yyyymmdd
     */
    public static function latestDay() {

        $row = \OWA\Core\CoreAPI::dbSingleton()->get_row( sprintf( 'SELECT MAX(day) AS day FROM %s', self::table() ) );

        return isset( $row['day'] ) ? (int) $row['day'] : null;
    }

    /**
     * Whether a currency can be converted: the euro, or a currency with a rate.
     *
     * @param  mixed $currency
     * @return bool
     */
    public static function publishes( $currency ) {

        $code = \OWA\Module\Base\Classes\Currency::normalize( $currency );

        if ( $code === '' ) {

            return false;
        }

        if ( $code === 'EUR' ) {

            return true;
        }

        return (bool) \OWA\Core\CoreAPI::dbSingleton()->get_row(
            sprintf( 'SELECT day FROM %s WHERE currency = ? LIMIT 1', self::table() ), [ $code ] );
    }
}
