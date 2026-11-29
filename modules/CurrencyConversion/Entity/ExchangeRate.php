<?php
namespace OWA\Module\CurrencyConversion\Entity;

/**
 * owa_exchange_rate: the European Central Bank's daily reference rates, one row
 * per day and currency.
 *
 * `rate` is the currency's units to one euro on that day, as the ECB publishes
 * it: 1.0817 for USD means €1 = $1.0817. The euro itself has no row; its rate is 1.
 *
 * The key is (currency, day), in that order: the conversion's lookup is one
 * currency's latest day before a given day, which is a backward range read of
 * one key prefix (Classes\Conversion::amountSql()).
 *
 * Written by Classes\Rates::store() and never pruned: about 30 rows a working day.
 */
class ExchangeRate extends \OWA\Core\Entity {

    /** Up to ten digits either side of the point. The ECB publishes at most six significant digits. */
    const RATE_TYPE = 'DECIMAL(20,10)';

    public function __construct() {

        $this->setTableName( 'exchange_rate' );

        // yyyymmdd, the day the ECB published the rate for.
        $day = new \OWA\Module\Base\Classes\DbColumn( 'day', OWA_DTD_INT );
        $day->setNotNull();
        $this->setProperty( $day );

        // ISO 4217.
        $currency = new \OWA\Module\Base\Classes\DbColumn( 'currency', OWA_DTD_CHAR3 );
        $currency->setNotNull();
        $this->setProperty( $currency );

        $rate = new \OWA\Module\Base\Classes\DbColumn( 'rate', self::RATE_TYPE );
        $rate->setNotNull();
        $this->setProperty( $rate );

        // Who published it: ecb.
        $source = new \OWA\Module\Base\Classes\DbColumn( 'source', OWA_DTD_VARCHAR16 );
        $source->setNotNull();
        $this->setProperty( $source );

        // When this row's rate was written, in Unix seconds.
        $fetched_at = new \OWA\Module\Base\Classes\DbColumn( 'fetched_at', OWA_DTD_BIGINT );
        $fetched_at->setNotNull();
        $this->setProperty( $fetched_at );

        $this->setCompositePrimaryKey( [ 'currency', 'day' ] );
    }
}
