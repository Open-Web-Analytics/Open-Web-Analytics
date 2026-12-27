<?php
namespace OWA\Module\Base\Controller;

/**
 * Base Options Update Controller
 */

class OptionsUpdate extends \OWA\Core\AdminController {

    public function __construct($params) {

        $this->setRequiredCapability('edit_settings');
        $this->setNonceRequired();
        parent::__construct($params);

    }

    /**
     * A value its declaration refuses -- a lookback past its maximum -- is
     * reported on the form. persistSetting() refuses it regardless.
     */
    public function validate() {

        $c = \OWA\Core\CoreAPI::configSingleton();

        foreach ( (array) $this->getParam( 'config' ) as $k => $v ) {

            if ( strpos( (string) $k, '.' ) === false ) {

                continue;
            }

            list( $module, $name ) = explode( '.', (string) $k, 2 );

            $problem = $c->valueProblem( $module, $name, $v );

            if ( $problem !== null ) {

                $this->addValidationError( (string) $k, $problem );
            }
        }
    }

    /**
     * The screen the form is on (returnAction()), drawn again with what was
     * posted and each refusal beside its field (SettingsForm::redrawRefused()).
     *
     * @return mixed the screen's answer
     */
    public function errorAction() {

        $map   = \OWA\Core\CoreAPI::serviceSingleton()->getMapValue( 'actions', $this->returnAction() );
        $class = is_array( $map ) ? (string) ( $map['class_name'] ?? '' ) : '';

        if ( $class === '' || ! class_exists( $class ) ) {

            $this->setRedirectAction( $this->returnAction() );

            return null;
        }

        return \OWA\Module\Base\Classes\SettingsForm::redrawRefused( $this->params, (array) $this->getValidationErrorMsgs(), $class );
    }

    public function action() {

        $c = \OWA\Core\CoreAPI::configSingleton();

        $config_values = $this->get('config');
        $saved = [];

        if (!empty($config_values)) {

            foreach ($config_values as $k => $v) {

                list($module, $name) = explode('.', $k);

                if ( $module && $name ) {

                    if ( ! $this->mayWriteModule( $module ) ) {

                        \OWA\Core\CoreAPI::notice( sprintf(
                            'Refusing to persist %s.%s: this form may only write %s settings.',
                            $module, $name, $this->allowedModule() ) );
                        continue;
                    }

                    /*
                     * A setting supplied by a config-file constant is not
                     * editable here, so it is REFUSED rather than stored.
                     *
                     * The constant beats the stored value on every boot, so
                     * persisting this would succeed and then be ignored -- a
                     * settings page that silently does nothing, which is worse
                     * than a config file that silently does nothing, because more
                     * people use the settings page. The form renders such fields
                     * disabled, so a browser will not submit them; this is the
                     * guarantee behind that courtesy, for a crafted POST or a
                     * stale page.
                     *
                     * Named in the notice, because "set in owa-config.php" leaves
                     * the operator hunting for which line.
                     */
                    $governing_constant = $c->configFileConstantFor( $module, $name );

                    if ( $governing_constant ) {

                        \OWA\Core\CoreAPI::notice( sprintf(
                            'Refusing to change %s.%s: it is set by %s in owa-config.php. '
                            . 'Change it there, or remove the constant to edit it from this page.',
                            $module, $name, $governing_constant ) );
                        continue;
                    }

                    /*
                     * THE REGISTRY DECIDES (SettingChange::refusal()), as it
                     * does for cmd=settings-set: only a setting its module
                     * declared storable at the install, and never one OWA keeps
                     * itself, such as schema_version. A posted field names its
                     * own key, so without this the form's reach is whatever a
                     * browser chooses to send.
                     */
                    $why = \OWA\Module\Base\Classes\SettingChange::refusal( $module, $name );

                    if ( $why !== null ) {

                        \OWA\Core\CoreAPI::notice( sprintf( 'Refusing to persist %s.%s: %s.', $module, $name, $why ) );
                        continue;
                    }

                    if ( $c->persistSetting($module, $name, $v) !== false ) {

                        $saved[ $module ][] = $name;
                    }
                }
            }

            $c->save();
            \OWA\Core\CoreAPI::notice("Configuration changes saved to database.");
            $this->setStatusCode(2500);

            // After save(), so each module's follow-up reads what was stored.
            foreach ( $saved as $module => $keys ) {

                \OWA\Module\Base\Classes\SettingChange::followUp( 'install', '', $module, $keys );
            }
        }

        $this->setRedirectAction( $this->returnAction() );
    }

    /**
     * The module whose settings this form is allowed to write, or null for any.
     *
     * The module name comes from the FIELD NAME -- config[module.setting] --
     * which means it is chosen by the browser, exactly like the redirect
     * destination was. A settings page that knows which module it edits can say
     * so, and then a posted field naming some other module is refused instead of
     * saved.
     *
     * Null by default, which is the behaviour every existing form has: the
     * shared controller cannot know what a third-party module's settings page
     * intends to write, and silently dropping those writes on upgrade would be
     * worse than the looseness. A page that subclasses this opts in by naming
     * its module.
     *
     * This is a narrowing, not the protection itself -- SettingChange::refusal()
     * still guards the settings that must never be written from a form at all,
     * whichever page is asking.
     *
     * @return string|null
     */
    protected function allowedModule() {

        return null;
    }

    /**
     * @param string $module
     * @return bool
     */
    protected function mayWriteModule( $module ) {

        $allowed = $this->allowedModule();

        return $allowed === null || $allowed === $module;
    }

    /**
     * The settings page to go back to after saving.
     *
     * This controller is the action every settings form in OWA posts to, so on
     * its own it can only send everyone to the same place -- which is right for
     * the general settings page, and wrong for every other one.
     *
     * A page that wants to be returned to subclasses this and says so. That
     * keeps the destination a fact about the code rather than a value posted by
     * the browser: nothing to validate, nothing to tamper with, and the same
     * shape as every other controller, which passes a literal to
     * setRedirectAction().
     *
     * @return string
     */
    protected function returnAction() {

        return 'base.optionsGeneral';
    }
}
