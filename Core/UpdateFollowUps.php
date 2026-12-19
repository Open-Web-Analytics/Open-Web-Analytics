<?php
namespace OWA\Core;

/**
 * The follow-ups the updates of a run named (Update::$follow_ups), carried
 * out once each at the end of the run, however many of its updates named
 * them.
 *
 * Update::apply() adds an update's follow-ups when it records the update as
 * applied. The runners (cmd=core-update-schema, the update screen) call run()
 * when they finish, whether every update applied or one stopped the run: an
 * applied update is not applied again, so what it named is owed either way.
 * A follow-up that cannot be done is the module's to report; run() goes on to
 * the next.
 */
class UpdateFollowUps {

    /** @var array<string, list<string>> name => the reasons given, in the order the updates applied */
    private static $pending = [];

    /**
     * @param  Update $update an update just applied
     * @return void
     */
    public static function add( Update $update ) {

        foreach ( (array) $update->follow_ups as $name => $reason ) {

            $name = (string) $name;

            if ( ! in_array( (string) $reason, self::$pending[ $name ] ?? [], true ) ) {

                self::$pending[ $name ][] = (string) $reason;
            }
        }
    }

    /**
     * What run() would carry out now.
     *
     * @return array<string, list<string>>
     */
    public static function pending() {

        return self::$pending;
    }

    /**
     * Carry out every follow-up named since the last run(), each once, with the
     * module that registered it (Module::registerUpdateFollowUp()).
     *
     * @return array<string, bool> name => whether a module carried it out
     */
    public static function run() {

        $pending       = self::$pending;
        self::$pending = [];
        $out           = [];

        foreach ( $pending as $name => $reasons ) {

            $handler = self::handler( $name );

            if ( $handler === null ) {

                CoreAPI::warning( sprintf( 'No module carries out the update follow-up %s: %s.',
                    $name, implode( '; ', $reasons ) ) );

                $out[ $name ] = false;

                continue;
            }

            try {

                call_user_func( $handler, $reasons );

                $out[ $name ] = true;

            } catch ( \Throwable $e ) {

                CoreAPI::warning( sprintf( 'The update follow-up %s failed: %s. Still to do: %s.',
                    $name, $e->getMessage(), implode( '; ', $reasons ) ) );

                $out[ $name ] = false;
            }
        }

        return $out;
    }

    /**
     * @param  string $name
     * @return callable|null
     */
    private static function handler( $name ) {

        foreach ( CoreAPI::serviceSingleton()->modules as $module ) {

            if ( $module instanceof Module && isset( $module->update_follow_ups[ $name ] ) ) {

                return $module->update_follow_ups[ $name ];
            }
        }

        return null;
    }
}
