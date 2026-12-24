<?php
namespace OWA\Module\Base\Controller;

/** cli.php cmd=settings-unset: see SettingsCli. */
class SettingsUnsetCli extends SettingsCli {

    /** See \OWA\Core\Controller\Cli::usage(). */
    public static function usage() {

        return [
            'description' => 'Removes the value stored for the install, a Property or a Profile. The setting then takes its value from the level above, or its default.'
                . ' Prints its value before and after.',
            'arguments'   => [
                'setting' => self::settingArgument( 'The setting, as cmd=settings lists it.' ),
            ] + self::levelArguments( 'Remove this Profile\'s value.', 'Remove this Property\'s value.' ),
        ];
    }

    const MODE = 'unset';
}
