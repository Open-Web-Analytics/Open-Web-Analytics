<?php
namespace OWA\Module\Base\Classes;

/**
 * Changing one stored setting, for every caller that changes one: the
 * settings screens and cmd=settings-set / settings-unset.
 *
 * refusal() says whether a setting may be written at a level at all,
 * set() and clear() write it, and followUp() does what a change asks for
 * afterwards: a tracking tag setting republishes the bundles it reaches, a
 * Property's longer retention queues the cube months it now covers, and an
 * install-wide save tells each module which of its settings changed
 * (base.install_settings_saved).
 *
 * Scoped settings are stored by CoreAPI::setScopedSetting() and the install's
 * by Settings::persistSetting(); both refuse what refusal() refuses, so this is
 * the place a caller learns why rather than the guarantee itself.
 */
final class SettingChange {

    /** The levels a setting may be stored at below the install. */
    const SCOPES = [ 'profile', 'property' ];

    /**
     * Why this setting cannot be stored at this level, or null when it can.
     *
     * @param  string $module
     * @param  string $key
     * @param  string $scopeType install, property or profile
     * @return string|null
     */
    public static function refusal( $module, $key, $scopeType = 'install' ) {

        $c = \OWA\Core\CoreAPI::configSingleton();

        $constant = $c->configFileConstantFor( $module, $key );

        if ( $constant ) {

            return sprintf( 'it is set by %s in owa-config.php', $constant );
        }

        if ( ! $c->isRegistered( $module, $key ) ) {

            return 'no module declares it';
        }

        $args = (array) $c->registeredField( $module, $key );

        // schema_version, install_complete and the like: written by install,
        // activate and update, never by a person.
        if ( ! empty( $args['internal'] )
             || isset( Settings::databaseStateSettings()[ $module ][ $key ] ) ) {

            return 'OWA keeps it itself';
        }

        if ( ! Settings::isStorable( $args ) ) {

            return 'it is set only in owa-config.php';
        }

        if ( ! $c->mayWriteAtScope( $module, $key, $scopeType ) ) {

            $names = [ 'install' => 'the install', 'organization' => 'an Organization', 'property' => 'a Property', 'profile' => 'a Profile' ];
            $for   = array_map( static fn ( $s ) => $names[ $s ] ?? (string) $s, (array) $c->scopesFor( $module, $key ) );

            return sprintf( 'it can be set only for %s', implode( ' or ', $for ) );
        }

        return null;
    }

    /**
     * Store a value, then run its follow-up.
     *
     * Install-wide, a value equal to the default removes the stored one
     * (Settings::persistSetting()); at a Profile or Property it is stored, so
     * the level keeps it whatever is set above.
     *
     * @param  string $module
     * @param  string $key
     * @param  mixed  $value
     * @param  string $scopeType install, property or profile
     * @param  string $scopeId   the Property's id or the Profile's site id; unused install-wide
     * @return string|null why it was not stored, or null when it was
     */
    public static function set( $module, $key, $value, $scopeType = 'install', $scopeId = '' ) {

        $why = self::refusal( $module, $key, $scopeType )
            ?? \OWA\Core\CoreAPI::configSingleton()->valueProblem( $module, $key, $value );

        if ( $why !== null ) {

            return $why;
        }

        if ( $scopeType === 'install' ) {

            $c = \OWA\Core\CoreAPI::configSingleton();

            if ( ! $c->persistSetting( $module, $key, $value ) ) {

                return 'it was not stored; see the log';
            }

            $c->save();

        } elseif ( ! \OWA\Core\CoreAPI::setScopedSetting( $scopeType, (string) $scopeId, $module, $key, $value ) ) {

            return 'it was not stored; see the log';
        }

        self::followUp( $scopeType, (string) $scopeId, $module, [ $key ] );

        return null;
    }

    /**
     * Remove the value stored at this level, then run its follow-up: the level
     * takes the value from above it again, and the install its default.
     *
     * @param  string $module
     * @param  string $key
     * @param  string $scopeType install, property or profile
     * @param  string $scopeId
     * @return string|null why it was not removed, or null when it was or there was none
     */
    public static function clear( $module, $key, $scopeType = 'install', $scopeId = '' ) {

        $why = self::clearRefusal( $module, $key, $scopeType );

        if ( $why !== null ) {

            return $why;
        }

        if ( $scopeType === 'install' && self::ignoredRow( $module, $key ) ) {

            $c = \OWA\Core\CoreAPI::configSingleton();
            $c->removeSetting( $module, $key );
            $c->save();

            return null;
        }

        if ( $scopeType === 'install' ) {

            $c = \OWA\Core\CoreAPI::configSingleton();
            $c->removeSetting( $module, $key );
            $c->save();

        } elseif ( \OWA\Core\CoreAPI::getScopedSettingRow( $scopeType, (string) $scopeId, $module, $key ) !== null
                   && ! \OWA\Core\CoreAPI::clearScopedSetting( $scopeType, (string) $scopeId, $module, $key ) ) {

            return 'it was not removed; see the log';
        }

        self::followUp( $scopeType, (string) $scopeId, $module, [ $key ] );

        return null;
    }

    /**
     * Why the value stored at this level cannot be removed, or null when it
     * can: what refusal() refuses, except an install-wide row OWA ignores
     * (ignoredRow()).
     *
     * @param  string $module
     * @param  string $key
     * @param  string $scopeType
     * @return string|null
     */
    public static function clearRefusal( $module, $key, $scopeType = 'install' ) {

        return $scopeType === 'install' && self::ignoredRow( $module, $key )
            ? null
            : self::refusal( $module, $key, $scopeType );
    }

    /**
     * Whether an install-wide row is stored whose value is never read: one
     * Settings::ignoredRows() reports, as cmd=instance-info does. Its module
     * declares its settings and does not declare this one, or declares it
     * static or set by a constant. A module that declares none has every row
     * loaded instead, so its rows are never this.
     *
     * @param  string $module
     * @param  string $key
     * @return bool
     */
    public static function ignoredRow( $module, $key ) {

        foreach ( (array) \OWA\Core\CoreAPI::configSingleton()->ignoredRows() as $row ) {

            if ( $row['module'] === (string) $module && $row['name'] === (string) $key ) {

                return true;
            }
        }

        return false;
    }

    /**
     * What a change to these settings at this level asks for once stored.
     *
     * - Install-wide: base.install_settings_saved, with the module and keys.
     *   Base republishes every bundle for a tracking tag setting
     *   (Base\Module::tagSettingsSavedHandler()); the SQS module creates its
     *   queues when its region is saved.
     * - A Profile's tracking tag setting: that Profile's bundle is published.
     * - A Property's: every bundle, since it reaches each of its Profiles.
     * - A Property's cube_retention_months: the months a longer window now
     *   covers are queued for rebuilding (Retention::backfillFor()).
     *
     * @param  string   $scopeType
     * @param  string   $scopeId
     * @param  string   $module
     * @param  string[] $keys
     * @return void
     */
    public static function followUp( $scopeType, $scopeId, $module, array $keys ) {

        if ( ! $keys ) {

            return;
        }

        if ( $scopeType === 'install' ) {

            $d     = \OWA\Core\CoreAPI::getEventDispatch();
            $event = $d->makeEvent( 'base.install_settings_saved' );
            $event->set( 'module', $module );
            $event->set( 'keys', array_values( $keys ) );
            $d->notify( $event );

            return;
        }

        if ( self::touchesTrackingTag( $module, $keys ) ) {

            if ( $scopeType === 'profile' ) {

                TrackerBundle::publishNow( $scopeId );

            } else {

                TrackerBundle::scheduleFullPublish();
            }
        }

        if ( $scopeType === 'property' && $module === 'base' && in_array( 'cube_retention_months', $keys, true ) ) {

            // In whichever store holds it (Cubes::exists()), not only MySQL.
            $table = Cube\Cubes::tableFor( $scopeId );
            $owed  = $table && Cube\Cubes::exists( $scopeId )
                ? Retention::backfillFor( $scopeId, $table, Retention::cubeMonths( $scopeId ) )
                : null;

            if ( $owed ) {

                Retention::enqueueBackfills( [ $owed ] );
            }
        }
    }

    /**
     * Whether any of these keys is in a fieldset of the `tracking_tag` group:
     * a setting baked into the tracker bundle at publish.
     *
     * @param  string   $module
     * @param  string[] $keys
     * @return bool
     */
    public static function touchesTrackingTag( $module, array $keys ) {

        foreach ( SettingsForm::groupFieldSets( 'tracking_tag' ) as $set ) {

            if ( (string) ( $set['module'] ?? '' ) === (string) $module
                 && array_intersect( $keys, (array) ( $set['settings'] ?? [] ) ) ) {

                return true;
            }
        }

        return false;
    }
}
