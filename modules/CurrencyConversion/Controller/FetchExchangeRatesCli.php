<?php
namespace OWA\Module\CurrencyConversion\Controller;

use OWA\Module\CurrencyConversion\Classes\Ecb;
use OWA\Module\CurrencyConversion\Classes\Rates;

/**
 * Fetch the European Central Bank's reference rates into owa_exchange_rate.
 *
 *     php cli.php cmd=fetch-exchange-rates [--history]
 *
 * The last 90 days (Ecb::RECENT), or every day since 1999 (Ecb::HISTORY) when
 * the table is empty or --history is given. Every day and currency in the file
 * is stored; a rate already stored unchanged is not written again.
 *
 * Scheduled daily by the module's fetch-exchange-rates job, so it runs only
 * while the module is active, on the servers that run the scheduler. A failed
 * fetch is logged at notice and retried as the job's retry policy says.
 */
class FetchExchangeRatesCli extends \OWA\Core\Controller\Cli {

    /** See \OWA\Core\Controller\Cli::usage(). */
    public static function usage() {

        return [
            'description' => 'Fetches the European Central Bank\'s daily reference rates that revenue in other currencies is converted at.',
            'arguments'   => [
                '--history' => [
                    'type'        => 'flag',
                    'description' => 'Fetch every day since 1999 rather than the last 90. Done without it when no rate is stored.',
                ],
            ],
        ];
    }

    /** On the servers that run the scheduler. */
    public static function serverRoles() {

        return \OWA\Core\ServerRole::SCHEDULER;
    }

    public function __construct( $params ) {

        $this->setRequiredCapability( 'edit_modules' );

        parent::__construct( $params );
    }

    public function action() {

        if ( ! class_exists( 'XMLReader' ) ) {

            return $this->fail( \OWA\Core\CoreAPI::t( 'PHP\'s xmlreader extension is required to read the ECB\'s rates, and is not available.' ), true );
        }

        $url = $this->param( 'history' ) || Rates::isEmpty() ? Ecb::HISTORY : Ecb::RECENT;

        $this->write( sprintf( \OWA\Core\CoreAPI::t( 'Fetching %s' ), $url ) );

        try {

            $stored = Rates::store( Ecb::parse( Ecb::fetch( $url ) ) );

        } catch ( \RuntimeException $e ) {

            return $this->fail( $e->getMessage() );
        }

        if ( $stored === false ) {

            return $this->fail( sprintf( \OWA\Core\CoreAPI::t( 'The rates from %s could not be stored. The error log says why.' ), $url ) );
        }

        $done = sprintf( \OWA\Core\CoreAPI::t( 'Exchange rates: %1$d added, %2$d changed, %3$d unchanged.' ),
            $stored['inserted'], $stored['updated'], $stored['unchanged'] );

        $this->cli_message = $done;

        \OWA\Core\CoreAPI::notice( $done );

        return null;
    }
}
