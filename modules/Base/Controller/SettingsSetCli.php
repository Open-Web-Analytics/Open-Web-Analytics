<?php
namespace OWA\Module\Base\Controller;

/** cli.php cmd=settings-set: see SettingsCli. */
class SettingsSetCli extends SettingsCli {

    /** See \OWA\Core\Controller\Cli::usage(). */
    public static function usage() {

        return [
            'description' => 'Sets a setting for the install, a Property or a Profile, as its settings screen does, and prints its value before and after.'
                . ' Refused for a setting set in owa-config.php, one OWA keeps itself, a level the setting cannot be set for, or a value it does not take.',
            'arguments'   => [
                'setting' => self::settingArgument( 'The setting, as cmd=settings lists it.' ),
                'value'   => [
                    'type'        => 'string',
                    'required'    => true,
                    'blank'       => true,
                    'description' => 'The value: true or false for an on/off setting; for a list, its items separated by commas; for a map, name=value pairs separated by commas.',
                ],
            ] + self::levelArguments( 'Set it for this Profile.', 'Set it for this Property.' ),
        ];
    }

    const MODE = 'set';
}
