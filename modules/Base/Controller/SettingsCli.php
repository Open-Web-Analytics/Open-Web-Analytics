<?php
namespace OWA\Module\Base\Controller;

/**
 * Stored settings, from the shell: the ones a person may change.
 *
 *   cli.php cmd=settings [module=<name>] [profile=<site id>|property=<id>]
 *   cli.php cmd=settings-set setting=<module.name> value=<value> [profile=|property=]
 *   cli.php cmd=settings-unset setting=<module.name> [profile=|property=]
 *
 * A change goes through Classes\SettingChange, as a save from a screen does:
 * the same refusals and checks, and the same follow-up, such as republishing
 * the tracker bundles a tag setting reaches.
 */
class SettingsCli extends \OWA\Core\Controller\Cli {

    /** See \OWA\Core\Controller\Cli::usage(). */
    public static function usage() {

        return [
            'description' => 'Lists the settings that cmd=settings-set and the settings screens change, with each one\'s value and where it comes from:'
                . ' the default, owa-config.php, the install, a Property or a Profile. A licence key is shown only as set or empty.',
            'arguments'   => [
                'module'   => [
                    'type'        => 'module',
                    'description' => 'List only this module\'s settings.',
                ],
            ] + self::levelArguments( 'List the settings this Profile can hold, with the value in force there.',
                'List the settings this Property can hold, with the value in force there.' ),
        ];
    }

    /**
     * The profile= and property= arguments, with what each does in this command.
     *
     * @param  string $profile
     * @param  string $property
     * @return array<string, array<string, mixed>>
     */
    protected static function levelArguments( $profile, $property ) {

        return [
            'profile'  => [ 'type' => 'profile', 'value' => '<site id>', 'description' => $profile ],
            'property' => [ 'type' => 'property', 'description' => $property ],
        ];
    }

    /**
     * The setting= argument.
     *
     * @param  string $description
     * @return array<string, mixed>
     */
    protected static function settingArgument( $description ) {

        return [
            'type'            => 'string',
            'value'           => '<module.name>',
            'pattern'         => '/^[A-Za-z0-9_]+\.[A-Za-z0-9_-]+$/',
            'pattern_problem' => 'Needs a module and a setting name, such as base.anonymize_ips.',
            'required'        => true,
            'description'     => $description,
        ];
    }

    /** Which of the three this command is; the thin subclasses set it. */
    const MODE = 'list';

    public function __construct( $params ) {

        $this->setRequiredCapability( 'edit_settings' );

        parent::__construct( $params );
    }

    public function action() {

        $profile  = (string) $this->param( 'profile' );
        $property = (string) $this->param( 'property' );

        if ( $profile !== '' && $property !== '' ) {

            return $this->usageError( 'Give profile= or property=, not both.' );
        }

        $level = $profile !== ''
            ? [ 'type' => 'profile', 'id' => $profile ]
            : ( $property !== '' ? [ 'type' => 'property', 'id' => $property ] : [ 'type' => 'install', 'id' => '' ] );

        if ( static::MODE === 'list' ) {

            $this->listSettings( $level, (string) $this->param( 'module' ) );

            return;
        }

        $name = (string) $this->param( 'setting' );

        list( $module, $key ) = explode( '.', $name, 2 );

        $c    = \OWA\Core\CoreAPI::configSingleton();
        $args = (array) $c->registeredField( $module, $key );
        $was  = $this->inForce( $module, $key, $level );

        if ( static::MODE === 'set' ) {

            $value = $this->typedValue( $args, (string) $this->param( 'value' ) );

            if ( $value instanceof \Throwable ) {

                return $this->usageError( sprintf( '%s was not set: %s.', $name, $value->getMessage() ) );
            }

            $why = \OWA\Module\Base\Classes\SettingChange::set( $module, $key, $value, $level['type'], $level['id'] );

        } else {

            $C   = \OWA\Module\Base\Classes\SettingChange::class;
            $why = $C::clearRefusal( $module, $key, $level['type'] );

            // A row nothing reads, which cmd=instance-info reports.
            if ( $why === null && $level['type'] === 'install' && $C::ignoredRow( $module, $key ) ) {

                $because = (string) $C::refusal( $module, $key );
                $why     = $C::clear( $module, $key );

                if ( $why === null ) {

                    $this->write( sprintf( '%s: removed the value stored for the install, which OWA ignored (%s).',
                        $name, $because ), 'notice' );

                    return;
                }
            }

            if ( $why === null && $was['from'] !== $this->ownSource( $level ) ) {

                $this->write( sprintf( '%s for %s: nothing was stored there. It is %s (%s).',
                    $name, $this->levelName( $level ), $this->shown( $args, $was['value'] ), $was['from'] ) );

                return;
            }

            $why ??= \OWA\Module\Base\Classes\SettingChange::clear( $module, $key, $level['type'], $level['id'] );
        }

        if ( $why !== null ) {

            return $this->usageError( sprintf( '%s was not %s: %s.', $name, static::MODE === 'set' ? 'set' : 'removed', rtrim( $why, '.' ) ) );
        }

        \OWA\Core\CoreAPI::settingCacheFlush();

        $now = $this->inForce( $module, $key, $level );

        $this->write( sprintf( '%s for %s: %s (%s), was %s (%s).',
            $name, $this->levelName( $level ),
            $this->shown( $args, $now['value'] ), $now['from'],
            $this->shown( $args, $was['value'] ), $was['from'] ), 'notice' );
    }

    /**
     * One line per setting the level can hold: its name, its value in force
     * there and where that comes from.
     *
     * @param  array{type: string, id: string} $level
     * @param  string                          $only a module, or '' for every one
     * @return void
     */
    protected function listSettings( array $level, $only ) {

        $c    = \OWA\Core\CoreAPI::configSingleton();
        $rows = [];

        foreach ( $c->registeredFields() as $id => $args ) {

            list( $module, $key ) = explode( '|', (string) $id, 2 );

            if ( ( $only !== '' && $module !== $only )
                 || ! \OWA\Module\Base\Classes\Settings::isScreenSetting( $module, $key )
                 || ( $level['type'] !== 'install' && ! $c->mayWriteAtScope( $module, $key, $level['type'] ) ) ) {

                continue;
            }

            $now    = $this->inForce( $module, $key, $level );
            $rows[] = [ $module . '.' . $key, $this->shown( (array) $args, $now['value'] ), $now['from'] ];
        }

        $lines = [ sprintf( 'Settings for %s: %d.', $this->levelName( $level ), count( $rows ) ) ];

        if ( $rows ) {

            $w1 = max( array_map( static fn ( $r ) => strlen( $r[0] ), $rows ) );
            $w2 = min( 40, max( array_map( static fn ( $r ) => strlen( $r[1] ), $rows ) ) );

            foreach ( $rows as $r ) {

                $lines[] = sprintf( '  %-' . $w1 . 's  %-' . $w2 . 's  %s', $r[0], $r[1], $r[2] );
            }
        }

        $this->write( $lines );
    }

    /**
     * The value in force at a level, and where it comes from: this Profile or
     * Property, the Property above a Profile, the install, owa-config.php, or
     * the default.
     *
     * @param  string                          $module
     * @param  string                          $key
     * @param  array{type: string, id: string} $level
     * @return array{value: mixed, from: string}
     */
    protected function inForce( $module, $key, array $level ) {

        if ( $level['type'] !== 'install' ) {

            $state = \OWA\Module\Base\Classes\SettingsForm::inheritance( $module, $key, $level['type'], $level['id'] );

            if ( $state['own'] ) {

                return [ 'value' => $state['value'], 'from' => $this->ownSource( $level ) ];
            }

            if ( $state['from'] !== 'install' ) {

                return [ 'value' => $state['inherited'], 'from' => 'its ' . ucfirst( (string) $state['from'] ) ];
            }
        }

        $c        = \OWA\Core\CoreAPI::configSingleton();
        $value    = $c->get( $module, $key );
        $constant = $c->configFileConstantFor( $module, $key );

        if ( $constant ) {

            return [ 'value' => $value, 'from' => $constant . ' in owa-config.php' ];
        }

        $stored = \OWA\Core\CoreAPI::getScopedSettingRow( 'install', \OWA\Module\Base\Classes\Settings::INSTALL_SCOPE_ID, $module, $key ) !== null;

        return [ 'value' => $value, 'from' => $stored ? 'the install' : 'the default' ];
    }

    /**
     * A value as typed on the command line, as the setting stores it: true or
     * false for a boolean, a list for a setting whose default is one, text
     * otherwise. A Throwable says why it cannot be one.
     *
     * @param  array<string, mixed> $args the declaration
     * @param  string               $text
     * @return mixed
     */
    protected function typedValue( array $args, $text ) {

        $type    = (string) ( $args['type'] ?? '' );
        $default = $args['default'] ?? null;

        if ( $type === 'boolean' || ( $type === '' && is_bool( $default ) ) ) {

            $word = strtolower( trim( $text ) );

            if ( in_array( $word, \OWA\Core\Params::FLAG_ON, true ) ) {

                return true;
            }

            if ( in_array( $word, \OWA\Core\Params::FLAG_OFF, true ) ) {

                return false;
            }

            return new \InvalidArgumentException( sprintf( 'it takes %s, or %s',
                implode( ', ', \OWA\Core\Params::FLAG_ON ), implode( ', ', \OWA\Core\Params::FLAG_OFF ) ) );
        }

        if ( $type === '' && is_array( $default ) && array_is_list( $default ) ) {

            return array_values( array_filter( array_map( 'trim', explode( ',', $text ) ), static fn ( $item ) => $item !== '' ) );
        }

        return $text;
    }

    /**
     * A value as this command prints it.
     *
     * @param  array<string, mixed> $args
     * @param  mixed                $value
     * @return string
     */
    protected function shown( array $args, $value ) {

        if ( ( $args['type'] ?? '' ) === 'boolean' || ( ! isset( $args['type'] ) && is_bool( $args['default'] ?? null ) ) ) {

            return $value ? 'true' : 'false';
        }

        // Nothing stored and no default: false or null from the store.
        if ( $value === null || $value === false ) {

            return '(empty)';
        }

        // A secret or a credential (a licence key) is never printed, only whether there is one.
        if ( ! empty( $args['secret'] ) || ! empty( $args['credential'] ) ) {

            return $value === '' || $value === [] ? '(empty)' : '(set, not shown)';
        }

        if ( $value === true ) {

            return 'true';
        }

        if ( ( $args['type'] ?? '' ) === 'map' ) {

            $value = \OWA\Module\Base\Classes\Settings::mapText( $args, $value );

        } elseif ( is_array( $value ) ) {

            $value = array_is_list( $value ) ? implode( ', ', array_map( 'strval', $value ) ) : (string) json_encode( $value );
        }

        $value = (string) $value;

        return $value === '' ? '(empty)' : $value;
    }

    /**
     * How inForce() names a value stored at the level itself.
     *
     * @param  array{type: string, id: string} $level
     * @return string
     */
    protected function ownSource( array $level ) {

        return $level['type'] === 'install' ? 'the install' : 'this ' . ucfirst( $level['type'] );
    }

    /**
     * @param  array{type: string, id: string} $level
     * @return string
     */
    protected function levelName( array $level ) {

        return $level['type'] === 'install' ? 'the install' : ucfirst( $level['type'] ) . ' ' . $level['id'];
    }
}
