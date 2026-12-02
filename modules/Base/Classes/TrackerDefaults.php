<?php

namespace OWA\Module\Base\Classes;

/**
 * The tracker's defaults: what it starts and the option values it uses when
 * nothing sets them.
 *
 * ONE LIST, modules/Base/config/tracker_defaults.json. The tracker imports it and
 * webpack builds it in; the Profile's tracker_* settings take their defaults
 * from it here. A page overrides any of them with setOption.
 */
class TrackerDefaults {

    const FILE = 'modules/Base/config/tracker_defaults.json';

    /** @var array<string, mixed>|null the file, read once per process */
    private static $defaults;

    /**
     * Forget the file, so the next all() reads it again.
     * CoreAPI::forgetSingletons() calls this.
     *
     * @return void
     */
    public static function forget() {

        self::$defaults = null;
    }

    /**
     * @return array<string, mixed> features, scrollThresholds, downloadExtensions, siteSearchParams
     */
    public static function all() {

        if ( self::$defaults === null ) {

            $decoded = json_decode( (string) @file_get_contents( \OWA\Core\Env::root() . '/' . self::FILE ), true );

            self::$defaults = is_array( $decoded ) ? $decoded : [];
        }

        return self::$defaults;
    }

    /**
     * @param  string $key
     * @return list<mixed>
     */
    public static function get( $key ) {

        return array_values( (array) ( self::all()[ $key ] ?? [] ) );
    }

    /**
     * A list as a text setting's default: comma-separated.
     *
     * @param  string $key
     * @return string
     */
    public static function text( $key ) {

        return implode( ', ', self::get( $key ) );
    }

    /**
     * Whether the tracker starts this feature by default.
     *
     * @param  string $command e.g. trackScroll
     * @return bool
     */
    public static function starts( $command ) {

        return in_array( $command, self::get( 'features' ), true );
    }
}
