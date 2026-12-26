<?php
namespace OWA\Module\Base\Classes\Cube;

/**
 * The day ranges a build works through: one day at a time from the month the
 * rebuild window reaches back into, a calendar month at a time before that.
 *
 * The build's own unit, chosen for the build -- a day where the routine run
 * works, a month where a long rebuild needs fewer, larger statements -- and
 * the same for every store. A store fits the batches it is given to how it
 * lays out its rows (Store::replace()); the build never asks.
 *
 * A batch is a Span: {name, start, less_than}, yyyymmdd bounds, named for its
 * first day.
 *
 * @phpstan-import-type Span from \OWA\Core\Db
 */
final class Batches {

    /** cube_rebuild_window_days when it is unset. */
    const DEFAULT_WINDOW_DAYS = 7;

    /**
     * The first day built one day at a time: the start of the month the
     * rebuild window reaches back into.
     *
     * @param int|null $today yyyymmdd; null for today
     * @return int yyyymmdd
     */
    public static function dailyFrom( $today = null ) {

        $window = (int) \OWA\Core\CoreAPI::getSetting( 'base', 'cube_rebuild_window_days' );
        $window = $window > 0 ? $window : self::DEFAULT_WINDOW_DAYS;

        return (int) self::monthStart( self::date( self::today( $today ) )->modify( sprintf( '-%d day', $window ) ) )->format( 'Ymd' );
    }

    /**
     * Whole batches from the month holding $first up to $end, oldest first.
     *
     * @param int      $first yyyymmdd
     * @param int      $end   yyyymmdd, exclusive
     * @param int|null $today yyyymmdd; null for today
     * @return list<Span>
     */
    public static function layout( $first, $end, $today = null ) {

        $daily  = self::date( self::dailyFrom( $today ) );
        $month  = self::monthStart( self::date( (int) $first ) );
        $end    = self::date( (int) $end );
        $out    = [];

        while ( $month < $end ) {

            $next = $month->modify( '+1 month' );

            if ( $month < $daily ) {

                $out[] = self::span( $month, $next );

            } else {

                for ( $day = $month; $day < $next; $day = $day->modify( '+1 day' ) ) {

                    $out[] = self::span( $day, $day->modify( '+1 day' ) );
                }
            }

            $month = $next;
        }

        return $out;
    }

    /**
     * The batches holding $from through $to, the first and last cut to the
     * range: a named range is built as named, not widened to whole months.
     *
     * @param int      $from  yyyymmdd
     * @param int      $to    yyyymmdd, inclusive
     * @param int|null $today yyyymmdd; null for today
     * @return list<Span>
     */
    public static function covering( $from, $to, $today = null ) {

        $from = (int) $from;
        $end  = (int) self::date( (int) $to )->modify( '+1 day' )->format( 'Ymd' );

        if ( $from >= $end ) {

            return [];
        }

        $out = [];

        foreach ( self::layout( $from, $end, $today ) as $batch ) {

            $start     = max( $from, (int) $batch['start'] );
            $less_than = min( $end, (int) $batch['less_than'] );

            if ( $start < $less_than ) {

                $out[] = [ 'name' => 'p' . $start, 'start' => (string) $start, 'less_than' => (string) $less_than ];
            }
        }

        return $out;
    }

    /**
     * The day before $day.
     *
     * @param int $day yyyymmdd
     * @return int yyyymmdd
     */
    public static function dayBefore( $day ) {

        return (int) self::date( (int) $day )->modify( '-1 day' )->format( 'Ymd' );
    }

    /**
     * The day after $day.
     *
     * @param int $day yyyymmdd
     * @return int yyyymmdd
     */
    public static function dayAfter( $day ) {

        return (int) self::date( (int) $day )->modify( '+1 day' )->format( 'Ymd' );
    }

    /**
     * The first day of the month $months after the one holding $day.
     *
     * @param int $day    yyyymmdd
     * @param int $months
     * @return int yyyymmdd
     */
    public static function monthStartAfter( $day, $months ) {

        return (int) self::monthStart( self::date( (int) $day ) )->modify( sprintf( '+%d month', (int) $months ) )->format( 'Ymd' );
    }

    /**
     * @param int|null $today
     * @return int yyyymmdd
     */
    private static function today( $today ) {

        return $today !== null ? (int) $today : (int) date( 'Ymd' );
    }

    /** @return Span */
    private static function span( \DateTimeImmutable $from, \DateTimeImmutable $to ) {

        return [ 'name' => 'p' . $from->format( 'Ymd' ), 'start' => $from->format( 'Ymd' ), 'less_than' => $to->format( 'Ymd' ) ];
    }

    /**
     * @param int $yyyymmdd
     * @return \DateTimeImmutable
     */
    private static function date( $yyyymmdd ) {

        $date = \DateTimeImmutable::createFromFormat( '!Ymd', sprintf( '%08d', (int) $yyyymmdd ), new \DateTimeZone( 'UTC' ) );

        if ( ! $date ) {

            throw new \InvalidArgumentException( sprintf( 'Not a yyyymmdd day: %s', $yyyymmdd ) );
        }

        return $date;
    }

    /** @return \DateTimeImmutable */
    private static function monthStart( \DateTimeImmutable $day ) {

        return $day->setDate( (int) $day->format( 'Y' ), (int) $day->format( 'n' ), 1 );
    }
}
