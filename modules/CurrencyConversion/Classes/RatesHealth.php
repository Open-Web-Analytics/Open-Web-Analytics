<?php
namespace OWA\Module\CurrencyConversion\Classes;

/**
 * The module's System Health section, Exchange rates: the latest day with
 * rates, and the fetch job's last failure. The listener for Base's
 * `system_health_sections` filter.
 *
 * The job's failures are also in Base's Recurring jobs section, as every
 * registered job's are.
 *
 * @phpstan-import-type Finding from \OWA\Module\Base\Classes\SystemHealth
 * @phpstan-import-type Section from \OWA\Module\Base\Classes\SystemHealth
 */
class RatesHealth {

    /** The section's key. */
    const KEY = 'exchange_rates';

    /** Days without a newer rate before the rates count as behind: a long weekend and Easter fit inside. */
    const STALE_DAYS = 6;

    /**
     * system_health_sections: the modules' sections, with this one added.
     *
     * @param  array<string, Section> $sections
     * @return array<string, Section>
     */
    public static function sections( $sections ) {

        $sections = (array) $sections;

        $sections[ self::KEY ] = self::section( Rates::latestDay(), \OWA\Module\Base\Classes\JobStatus::forJob( \OWA\Module\CurrencyConversion\Module::JOB )['row'] );

        return $sections;
    }

    /**
     * The section, from the latest day with rates and the job's state row.
     *
     * @param  int|null                  $latest yyyymmdd
     * @param  array<string, mixed>|null $job    the job's state row: last_status, last_message
     * @param  int|null                  $now
     * @return Section
     */
    public static function section( $latest, $job, $now = null ) {

        $now      = $now === null ? time() : (int) $now;
        $findings = [];
        $command  = 'php cli.php cmd=' . \OWA\Module\CurrencyConversion\Module::COMMAND;

        if ( ( $job['last_status'] ?? '' ) === 'failed' ) {

            $findings[] = self::finding( 'red', \OWA\Core\CoreAPI::t( 'Fetch failed' ),
                sprintf( \OWA\Core\CoreAPI::t( 'The last fetch of the ECB\'s rates failed: %s' ), (string) ( $job['last_message'] ?? '' ) ), $command );
        }

        if ( $latest === null ) {

            $findings[] = self::finding( 'yellow', \OWA\Core\CoreAPI::t( 'No rates' ),
                \OWA\Core\CoreAPI::t( 'No exchange rates are stored yet, so revenue in other currencies is added as reported. The first fetch loads every day since 1999.' ),
                $command );

        } else {

            $day   = \DateTimeImmutable::createFromFormat( '!Ymd', (string) $latest, new \DateTimeZone( 'UTC' ) );
            $shown = $day ? $day->format( 'Y-m-d' ) : (string) $latest;
            $age   = $day ? (int) floor( ( $now - $day->getTimestamp() ) / 86400 ) : 0;

            $findings[] = $age > self::STALE_DAYS
                ? self::finding( 'yellow', \OWA\Core\CoreAPI::t( 'Behind' ),
                    sprintf( \OWA\Core\CoreAPI::t( 'The latest rates are for %s. Revenue after that day is converted at them.' ), $shown ), $command )
                : self::finding( 'green', \OWA\Core\CoreAPI::t( 'Up to date' ),
                    sprintf( \OWA\Core\CoreAPI::t( 'The latest rates are for %s.' ), $shown ) );
        }

        return [
            'title'    => \OWA\Core\CoreAPI::t( 'Exchange rates' ),
            'level'    => \OWA\Module\Base\Classes\SystemHealth::worst( array_column( $findings, 'level' ) ),
            'findings' => $findings,
        ];
    }

    /**
     * @param  string      $level
     * @param  string      $label
     * @param  string      $detail
     * @param  string|null $command
     * @return Finding
     */
    private static function finding( $level, $label, $detail, $command = null ) {

        return [ 'level' => $level, 'label' => $label, 'detail' => $detail, 'command' => $command ];
    }
}
