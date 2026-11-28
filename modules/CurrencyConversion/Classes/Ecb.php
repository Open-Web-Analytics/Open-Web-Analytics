<?php
namespace OWA\Module\CurrencyConversion\Classes;

/**
 * The European Central Bank's euro foreign exchange reference rates, fetched
 * from ecb.europa.eu and read.
 *
 * Both files are an envelope holding one <Cube time="yyyy-mm-dd"> per working
 * day, each holding one <Cube currency="USD" rate="1.0817"/> per currency: that
 * currency's units to one euro. Weekends and TARGET holidays have no day.
 *
 *   RECENT   the last 90 days, fetched daily
 *   HISTORY  every day since 4 January 1999, fetched when the table is empty
 *
 * @phpstan-type Rate array{day: int, currency: string, rate: string}
 */
class Ecb {

    const RECENT  = 'https://www.ecb.europa.eu/stats/eurofxref/eurofxref-hist-90d.xml';
    const HISTORY = 'https://www.ecb.europa.eu/stats/eurofxref/eurofxref-hist.xml';

    /** What Classes\Rates stores as the rows' source. */
    const SOURCE = 'ecb';

    /** Seconds a fetch may take: the history is about 8 MB. */
    const TIMEOUT = 120;

    /** Seconds to wait for the connection. */
    const CONNECT_TIMEOUT = 15;

    /** The largest body read: about four times the history's size. */
    const MAX_BODY = 33554432;

    /**
     * The Guzzle handler requests go through, for tests (a MockHandler); null
     * for the network.
     *
     * @var callable|null
     */
    public static $handler = null;

    /**
     * A file's body.
     *
     * @param  string $url
     * @return string
     * @throws \RuntimeException when there is no body, saying why
     */
    public static function fetch( $url ) {

        $client = new \GuzzleHttp\Client( array_filter( [
            'timeout'         => self::TIMEOUT,
            'connect_timeout' => self::CONNECT_TIMEOUT,
            'handler'         => self::$handler === null ? null : \GuzzleHttp\HandlerStack::create( self::$handler ),
        ], static fn ( $v ) => $v !== null ) );

        try {

            $response = $client->request( 'GET', $url, array_filter( [
                'headers'         => [
                    'User-Agent' => \OWA\Module\Base\Classes\AutoUpdate\Releases::userAgent(),
                    'Accept'     => 'application/xml, text/xml;q=0.9, */*;q=0.1',
                ],
                'allow_redirects' => [ 'max' => 3, 'protocols' => [ 'https' ] ],
                // Without the curl extension Guzzle uses PHP's streams, and nothing caps the size.
                'curl'            => defined( 'CURLOPT_MAXFILESIZE_LARGE' ) ? [ CURLOPT_MAXFILESIZE_LARGE => self::MAX_BODY ] : null,
                'http_errors'     => true,
            ], static fn ( $v ) => $v !== null ) );

        } catch ( \GuzzleHttp\Exception\GuzzleException $e ) {

            throw new \RuntimeException( sprintf(
                \OWA\Core\CoreAPI::t( 'Fetching %1$s failed: %2$s' ), $url, $e->getMessage() ), 0, $e );
        }

        return (string) $response->getBody();
    }

    /**
     * The rates in a file, in the order it lists them.
     *
     * Read with XMLReader, which loads no DTD and substitutes no entities unless
     * asked to; a document with a DOCTYPE or an entity declaration is refused
     * before it is read. A rate whose day, currency or value is not well formed
     * is refused, not skipped: the file is not the ECB's.
     *
     * @param  string $xml
     * @return \Generator<int, Rate>
     * @throws \RuntimeException when the document cannot be read
     */
    public static function parse( $xml ) {

        $reader   = new \XMLReader();
        $previous = libxml_use_internal_errors( true );
        $opened   = false;

        libxml_clear_errors();

        try {

            $opened = (string) $xml !== '' && $reader->XML( (string) $xml, null, LIBXML_NONET );

            if ( ! $opened ) {

                throw new \RuntimeException( \OWA\Core\CoreAPI::t( 'The exchange rates file is empty or not XML.' ) );
            }

            // Before reading: libxml reads ahead of the node it reports.
            if ( stripos( (string) $xml, '<!DOCTYPE' ) !== false || stripos( (string) $xml, '<!ENTITY' ) !== false ) {

                throw new \RuntimeException( self::doctypeRefused() );
            }

            $day  = null;
            $read = 0;

            while ( true ) {

                $more = $reader->read();

                if ( ! $more ) {

                    if ( libxml_get_last_error() ) {

                        throw new \RuntimeException( sprintf( \OWA\Core\CoreAPI::t( 'The exchange rates file is not well-formed XML: %s' ),
                            trim( (string) libxml_get_last_error()->message ) ) );
                    }

                    break;
                }

                if ( $reader->nodeType === \XMLReader::DOC_TYPE ) {

                    throw new \RuntimeException( self::doctypeRefused() );
                }

                if ( $reader->nodeType !== \XMLReader::ELEMENT || $reader->localName !== 'Cube' ) {

                    continue;
                }

                $time = $reader->getAttribute( 'time' );

                if ( $time !== null ) {

                    $day = self::day( $time );

                    continue;
                }

                $currency = $reader->getAttribute( 'currency' );
                $rate     = $reader->getAttribute( 'rate' );

                if ( $currency === null && $rate === null ) {

                    continue;
                }

                if ( $day === null ) {

                    throw new \RuntimeException( sprintf(
                        \OWA\Core\CoreAPI::t( 'The exchange rates file gives a rate for %s outside a day.' ), (string) $currency ) );
                }

                yield [ 'day' => $day, 'currency' => self::currency( $currency ), 'rate' => self::rate( $rate, (string) $currency ) ];

                $read++;
            }

            if ( $read === 0 ) {

                throw new \RuntimeException( \OWA\Core\CoreAPI::t( 'The exchange rates file holds no rates.' ) );
            }

        } finally {

            libxml_clear_errors();
            libxml_use_internal_errors( $previous );

            if ( $opened ) {

                $reader->close();
            }
        }
    }

    /** @return string */
    private static function doctypeRefused() {

        return \OWA\Core\CoreAPI::t( 'The exchange rates file declares a DOCTYPE, which the ECB\'s does not.' );
    }

    /**
     * yyyy-mm-dd as yyyymmdd.
     *
     * @param  string $time
     * @return int
     */
    private static function day( $time ) {

        if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $time, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {

            throw new \RuntimeException( sprintf( \OWA\Core\CoreAPI::t( 'The exchange rates file has a day that is not a date: %s' ), $time ) );
        }

        return (int) ( $m[1] . $m[2] . $m[3] );
    }

    /**
     * @param  string|null $currency
     * @return string
     */
    private static function currency( $currency ) {

        if ( ! is_string( $currency ) || ! preg_match( '/^[A-Z]{3}$/', $currency ) ) {

            throw new \RuntimeException( sprintf( \OWA\Core\CoreAPI::t( 'The exchange rates file has a currency that is not an ISO 4217 code: %s' ),
                (string) $currency ) );
        }

        return $currency;
    }

    /**
     * A rate as the decimal string it is stored as: positive, and within the
     * column's ten digits either side of the point.
     *
     * @param  string|null $rate
     * @param  string      $currency
     * @return string
     */
    private static function rate( $rate, $currency ) {

        if ( ! is_string( $rate ) || ! preg_match( '/^\d{1,10}(\.\d{1,10})?$/', $rate ) || ! preg_match( '/[1-9]/', $rate ) ) {

            throw new \RuntimeException( sprintf( \OWA\Core\CoreAPI::t( 'The exchange rates file has a rate for %1$s that is not a positive number: %2$s' ),
                $currency, (string) $rate ) );
        }

        return $rate;
    }
}
