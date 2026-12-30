<?php
namespace OWA\Module\Base\Classes;

/**
 * Builds a settings form out of the registry.
 *
 * The declaration says what each setting is. `type` says what control it takes,
 * `options` says what a select offers, `label` and `description` say what to
 * call it, and `note` (a callable given the value in force) adds a line under a
 * Property or Profile field. A screen that reads those cannot disagree with the registry about
 * what a setting is called or whether it can be saved at all, and cannot write
 * a key nothing reads.
 *
 * A setting supplied by a config-file constant is unsettable from a form -- the
 * constant wins on every boot -- so every field it governs is rendered disabled
 * with a note naming it.
 *
 * DESCRIPTIONS ARE HTML, and deliberately: they carry <strong> and <br>, and
 * they come from declaration files in the repository, never from a request.
 * Values, labels, keys and option text are all escaped.
 *
 * @phpstan-import-type Field from \OWA\Module\Base\Classes\Settings
 * @phpstan-import-type FieldSet from \OWA\Module\Base\Classes\Settings
 * @phpstan-type Posted array{config?: array<mixed>, override?: array<mixed>, problems?: array<string, string>}
 */
class SettingsForm {

    /**
     * The fieldsets a registered settings page asks for, in the order it asked.
     *
     * The page names its fieldsets and each fieldset names its settings, so a
     * screen is three declarations deep and none of them repeats the one below.
     * A page that names a fieldset nobody registered is skipped here and
     * reported by fieldSetProblems(); rendering a legend with nothing under it
     * would show the mistake to the wrong person.
     *
     * @param  string $do     the page's action name, e.g. base.optionsGeneral
     * @param  array<mixed>|null $panels where to look, defaulting to every loaded
     *                    module's. A module registers its pages only when it is
     *                    ACTIVE, and is_active lives in the database, so passing
     *                    one module's own panels is how this is exercised
     *                    without an activated install.
     * @return list<FieldSet> ordered fieldset declarations
     */
    public static function pageFieldSets( $do, $panels = null ) {

        if ( $panels === null ) {

            $panels = (array) \OWA\Core\CoreAPI::getAdminPanels();
        }

        $page = null;

        foreach ( (array) $panels as $items ) {

            foreach ( (array) $items as $item ) {

                if ( (string) ( $item['do'] ?? '' ) === (string) $do ) {

                    $page = $item;
                    break 2;
                }
            }
        }

        if ( ! $page ) {

            return [];
        }

        $registered = (array) \OWA\Core\CoreAPI::configSingleton()->registeredFieldSets();

        $sets = [];

        foreach ( (array) ( $page['fieldsets'] ?? [] ) as $id ) {

            if ( isset( $registered[ $id ] ) ) {

                $sets[] = $registered[ $id ];
            }
        }

        // And every fieldset in a group the page names, which is how a module's
        // fieldset reaches a page another module owns.
        foreach ( (array) ( $page['fieldset_groups'] ?? [] ) as $group ) {

            foreach ( self::groupFieldSets( $group ) as $set ) {

                $sets[] = $set;
            }
        }

        return $sets;
    }

    /**
     * Every registered fieldset in a group, by its declared `order` (default
     * 50), then the order they registered -- which follows module load order,
     * so it cannot be what puts the screen's own fieldset first.
     *
     * A group lets a screen show fieldsets it does not know by name: Base owns
     * the tracking tag screens, and an active module adds its own fieldset to
     * them without Base naming it.
     *
     * @param  string $group
     * @return list<FieldSet>
     */
    public static function groupFieldSets( $group ) {

        $out = [];

        foreach ( (array) \OWA\Core\CoreAPI::configSingleton()->registeredFieldSets() as $set ) {

            if ( (string) ( $set['group'] ?? '' ) === (string) $group ) {

                $out[] = $set;
            }
        }

        // usort is stable from PHP 8.0, so equal orders keep registration order.
        usort( $out, function ( $a, $b ) {

            return (int) ( $a['order'] ?? 50 ) <=> (int) ( $b['order'] ?? 50 );
        } );

        return $out;
    }

    /**
     * One registered fieldset by its id, or an empty one when nothing is
     * registered under it, which renders nothing.
     *
     * @param  string $id
     * @return FieldSet
     */
    public static function registeredFieldSet( $id ) {

        $registered = (array) \OWA\Core\CoreAPI::configSingleton()->registeredFieldSets();

        return isset( $registered[ $id ] ) ? (array) $registered[ $id ] : [];
    }

    /**
     * One fieldset, as HTML.
     *
     * @param  FieldSet    $set    from Settings::registeredFieldSets()
     * @param  string      $ns     a prefix for each field's name; OWA's own forms use none
     * @param  Posted|null $posted a refused post to redisplay (redrawRefused())
     * @return string
     */
    public static function fieldSet( array $set, $ns = '', $posted = null ) {

        $module = (string) ( $set['module'] ?? '' );

        $fields = '';

        foreach ( (array) ( $set['settings'] ?? [] ) as $key ) {

            $fields .= self::field( $module, (string) $key, $ns, $posted );
        }

        if ( $fields === '' ) {

            return '';
        }

        $legend = isset( $set['legend'] )
            ? sprintf( "    <legend>%s</legend>\n", self::esc( $set['legend'] ) )
            : '';

        return sprintf(
            "<fieldset name=\"owa-options\" class=\"options\" id=\"%s\">\n%s%s</fieldset>\n",
            self::esc( (string) ( $set['id'] ?? '' ) ), $legend, $fields );
    }

    /**
     * One setting, as a .setting block.
     *
     * An unregistered or unstorable setting renders NOTHING rather than an
     * empty row or a control whose save is refused. fieldSetProblems() reports
     * it, and cmd=instance-info prints that -- the screen's job is not to
     * display the mistake to whoever is trying to use it.
     *
     * @param  string      $module
     * @param  string      $key
     * @param  string      $ns
     * @param  Posted|null $posted a refused post: its value for this field (not a secret's) and its problem
     * @return string
     */
    public static function field( $module, $key, $ns = '', $posted = null ) {

        $c = \OWA\Core\CoreAPI::configSingleton();

        $args = $c->registeredField( $module, $key );

        if ( ! $args ) {

            return '';
        }

        $constant = $c->configFileConstantFor( $module, $key );

        /*
         * A GOVERNED SETTING IS NOT A STATIC ONE, even though isStorable() says
         * no to both.
         *
         * It says no for opposite reasons. A static setting has no stored value
         * and no screen should offer one. A governed setting has a value very
         * much in force -- it is just coming from owa-config.php, and the
         * constant beats anything stored on every boot. Hiding the row would
         * leave an operator looking at a settings page that does not mention a
         * setting they can see taking effect.
         *
         * So it renders: disabled, showing the value in force, and naming the
         * constant so there is somewhere to go and change it.
         */
        if ( ! $constant && ! \OWA\Module\Base\Classes\Settings::isStorable( $args ) ) {

            return '';
        }

        $id      = self::controlId( $module, $key );
        $value   = self::storedValue( $module, $key, $args );

        if ( ! $constant && empty( $args['secret'] ) && is_array( $posted )
             && array_key_exists( $module . '.' . $key, (array) ( $posted['config'] ?? [] ) ) ) {

            $value = $posted['config'][ $module . '.' . $key ];
        }

        $control = self::control( $module, $key, $args, $ns, (bool) $constant,
            $value, sprintf( ' id="%s"', self::esc( $id ) ) );

        if ( $control === '' ) {

            return '';
        }

        $description = isset( $args['description'] ) ? (string) $args['description'] : '';

        if ( $constant ) {

            $description .= self::constantNote( $constant );
        }

        $problem = self::problemNote( $module, $key, $id, $posted );

        return sprintf(
            "    <div class=\"setting\" id=\"%s\" data-ui=\"setting:%s\">\n"
          . "        <label class=\"title\" for=\"%s\">%s</label>\n"
          . "        <div class=\"description\">%s</div>\n"
          . "        <div class=\"field\">%s</div>\n"
          . "%s"
          . "    </div>\n",
            self::esc( $key ),
            self::esc( $module . '.' . $key ),
            self::esc( $id ),
            self::esc( self::label( $key, $args ) ),
            $description,
            $control,
            $problem !== '' ? '        ' . $problem . "\n" : '' );
    }

    /**
     * Why a refused post's value for this field was refused, beside the
     * field; '' when it was not.
     *
     * @param  string      $module
     * @param  string      $key
     * @param  string      $id     the control's id
     * @param  Posted|null $posted
     * @return string
     */
    protected static function problemNote( $module, $key, $id, $posted ) {

        $problem = is_array( $posted ) ? ( $posted['problems'][ $module . '.' . $key ] ?? null ) : null;

        if ( ! is_string( $problem ) || $problem === '' ) {

            return '';
        }

        return sprintf( '<div class="owa-settingProblem" id="%s-problem" role="alert" data-ui="setting-problem">%s</div>',
            self::esc( $id ), self::esc( $problem ) );
    }

    /**
     * A refused settings save, answered with its screen drawn again: the
     * $screen controller run with the post's params and `posted` set to what
     * was posted and each problem by field. Its template hands `posted` to
     * fieldSet() or scopedFieldSet(), which put each problem beside its
     * field; msgs.php lists them above the form (validation_errors).
     *
     * @param  array<string, mixed>  $params   the refused request's
     * @param  array<string, mixed>  $problems field => message, Controller::getValidationErrorMsgs()
     * @param  class-string<\OWA\Core\Controller> $screen
     * @return mixed the screen's answer
     */
    public static function redrawRefused( array $params, array $problems, $screen ) {

        $by_field = [];

        foreach ( $problems as $field => $message ) {

            $by_field[ (string) $field ] = is_array( $message ) ? (string) ( $message['message'] ?? '' ) : (string) $message;
        }

        $c = new $screen( $params );
        $c->set( 'validation_errors', $problems );
        $c->set( 'posted', [
            'config'   => (array) ( $params['config'] ?? [] ),
            'override' => (array) ( $params['override'] ?? [] ),
            'problems' => $by_field,
        ] );

        return \OWA\Core\Controller::forwardTo( $c );
    }

    /**
     * What a level is called where a screen names it ("Set at the %s level."),
     * in the locale in use; a level it does not know, as given.
     *
     * @param  string $level install, organization, property or profile
     * @return string
     */
    public static function levelName( $level ) {

        switch ( $level ) {

            case 'install':
                return \OWA\Core\CoreAPI::t( 'install', 'settings level' );

            case 'organization':
                return \OWA\Core\CoreAPI::t( 'Organization', 'settings level' );

            case 'property':
                return \OWA\Core\CoreAPI::t( 'Property', 'settings level' );

            case 'profile':
                return \OWA\Core\CoreAPI::t( 'Observation Profile', 'settings level' );
        }

        return (string) $level;
    }

    /**
     * One fieldset for a level below the install, as HTML.
     *
     * @param  FieldSet    $set
     * @param  string      $scopeType  property or profile
     * @param  string|null $scopeId    null for one not created yet
     * @param  string      $ns
     * @param  Posted|null $posted     a refused post to redisplay: array( 'config' => ..., 'override' => ... )
     * @param  bool        $collapsible as a closed group, its legend and description the heading a person
     *                                  opens it by. Open when redisplaying a refused post, so a refused value
     *                                  is not hidden from the person who has to fix it.
     * @return string
     */
    public static function scopedFieldSet( array $set, $scopeType, $scopeId, $ns = '', $posted = null, $collapsible = false ) {

        $module = (string) ( $set['module'] ?? '' );

        $fields = '';

        foreach ( (array) ( $set['settings'] ?? [] ) as $key ) {

            $fields .= self::scopedField( $module, (string) $key, $scopeType, $scopeId, $ns, $posted );
        }

        if ( $fields === '' ) {

            return '';
        }

        if ( $collapsible ) {

            return sprintf(
                "<details class=\"owa-settingsGroup\" id=\"%s\"%s>\n"
              . "    <summary><span class=\"owa-settingsGroup__title\">%s</span>%s</summary>\n"
              . "<fieldset name=\"owa-options\" class=\"options\">\n%s</fieldset>\n</details>\n",
                self::esc( (string) ( $set['id'] ?? '' ) ),
                is_array( $posted ) ? ' open' : '',
                self::esc( (string) ( $set['legend'] ?? '' ) ),
                isset( $set['description'] )
                    ? sprintf( '<span class="owa-settingsGroup__description">%s</span>', self::esc( $set['description'] ) )
                    : '',
                $fields );
        }

        $legend = isset( $set['legend'] )
            ? sprintf( "    <legend>%s</legend>\n", self::esc( $set['legend'] ) )
            : '';

        return sprintf(
            "<fieldset name=\"owa-options\" class=\"options\" id=\"%s\">\n%s%s</fieldset>\n",
            self::esc( (string) ( $set['id'] ?? '' ) ), $legend, $fields );
    }

    /**
     * One setting at a level below the install.
     *
     * INHERITING, the value in force is shown as text, as the screen names it
     * (displayValue()), with the level that sets it beside it and an Override
     * switch, off. The control is in the page but hidden and disabled, so it
     * posts nothing. Turning the switch on hides the text and shows the control,
     * enabled and holding the inherited value; turning it off puts that value
     * back and hides the control again (src/reporting/owa.settingsoverride.js).
     * Saving with the switch on stores the value at this level, and saving with
     * it off removes any value stored here. The switch is the whole decision --
     * a value equal to the inherited one is still an override when the switch
     * says so.
     *
     * The title labels the control. The text is labelled by the title and
     * described by the level note, and the switch is named for the setting.
     *
     * With nothing set above -- no stored value and no default -- there is
     * nothing to override, so the field is plain: editable, with no switch and
     * no note.
     *
     * Renders nothing for a setting this level may not hold. A setting a config
     * constant governs renders as it does on the install screen, read-only and
     * naming the constant, with no switch: no level can override it.
     *
     * $shown is merged over the setting's declaration for drawing only, for a
     * screen that knows more than the declaration does, such as the choices
     * one Property has:
     *
     *   echo SettingsForm::scopedField( 'base', 'cube_default_store', 'property', $id, 'stores_', null,
     *       [ 'type' => 'select', 'options' => [ 'mysql' => 'MySQL', 'redshift' => 'Amazon Redshift' ] ] );
     *
     * @param  string      $module
     * @param  string      $key
     * @param  string      $scopeType
     * @param  string|null $scopeId
     * @param  string      $ns
     * @param  Posted|null $posted  see scopedFieldSet()
     * @param  array<string, mixed> $shown
     * @return string
     */
    public static function scopedField( $module, $key, $scopeType, $scopeId, $ns = '', $posted = null, array $shown = [] ) {

        $c = \OWA\Core\CoreAPI::configSingleton();

        $args = $c->registeredField( $module, $key );

        if ( ! $args || ! in_array( $scopeType, (array) $c->scopesFor( $module, $key ), true ) ) {

            return '';
        }

        if ( $c->configFileConstantFor( $module, $key ) ) {

            return self::field( $module, $key, $ns );
        }

        if ( ! \OWA\Module\Base\Classes\Settings::isStorable( $args ) ) {

            return '';
        }

        $parts = self::scopedParts( $module, $key, $scopeType, $scopeId, $ns, $posted, '', $shown );

        return $parts === null ? '' : self::settingBlock( $module, $key, $parts['args'], $parts['field'], $parts['notes'], $parts['class'], $parts['id'] );
    }

    /**
     * scopedField() without its title and description, for a table cell: the
     * inherited value and the Override switch, or the plain control when
     * nothing is inherited, with the notes under it. $ns keeps each row's
     * names and ids apart, so one setting can be edited for several scopes on
     * one screen; $label names the control and the switch for a screen reader.
     *
     *   echo SettingsForm::scopedCell( 'redshift', 'cube_active', 'property', $id, 'p' . $id . '_', null, 'Redshift reporting store: Example' );
     *
     * @param  string      $module
     * @param  string      $key
     * @param  string      $scopeType
     * @param  string|null $scopeId
     * @param  string      $ns     a prefix for the row's names: its config[] and override[] are $ns . 'config' and $ns . 'override'
     * @param  Posted|null $posted see scopedFieldSet()
     * @param  string      $label
     * @return string
     */
    public static function scopedCell( $module, $key, $scopeType, $scopeId, $ns = '', $posted = null, $label = '' ) {

        $c = \OWA\Core\CoreAPI::configSingleton();

        if ( ! $c->registeredField( $module, $key ) || ! in_array( $scopeType, (array) $c->scopesFor( $module, $key ), true )
             || $c->configFileConstantFor( $module, $key ) || ! \OWA\Module\Base\Classes\Settings::isStorable( (array) $c->registeredField( $module, $key ) ) ) {

            return '';
        }

        $parts = self::scopedParts( $module, $key, $scopeType, $scopeId, $ns, $posted, (string) $label );

        return $parts === null ? '' : sprintf( '<div class="field %s" data-ui="setting-cell:%s">%s</div>%s',
            self::esc( $parts['class'] ), self::esc( $module . '.' . $key ), $parts['field'], $parts['notes'] );
    }

    /**
     * What scopedField() and scopedCell() draw for a storable setting that may
     * be set at this scope: the control, and the inherited value and Override
     * switch when there is something to inherit; null when there is no control.
     *
     * @param  string      $module
     * @param  string      $key
     * @param  string      $scopeType
     * @param  string|null $scopeId
     * @param  string      $ns
     * @param  Posted|null $posted
     * @param  string      $label  the setting's own label when ''
     * @param  array<string, mixed> $shown merged over the declaration (scopedField())
     * @return array{args: Field, id: string, field: string, notes: string, class: string}|null
     */
    protected static function scopedParts( $module, $key, $scopeType, $scopeId, $ns, $posted, $label, array $shown = [] ) {

        $args = array_merge( (array) \OWA\Core\CoreAPI::configSingleton()->registeredField( $module, $key ), $shown );
        $cell = $label !== '';

        $state = self::inheritance( $module, $key, $scopeType, $scopeId );
        $name  = $module . '.' . $key;
        // A cell's row is told apart by its prefix; a field's id is its setting's alone.
        $id    = self::controlId( $module, $key ) . ( $cell ? self::idSuffix( $ns ) : '' );

        /*
         * NOTHING ABOVE TO OVERRIDE -- no stored value and no default -- so a
         * plain field: no switch and no note. A value saved in it is this
         * level's, and saving it empty removes it (saveScoped()).
         */
        if ( self::hasNoValue( $state['inherited'], $args ) ) {

            $value = $state['own'] ? $state['value'] : '';

            if ( is_array( $posted ) && array_key_exists( $name, (array) ( $posted['config'] ?? [] ) ) ) {

                $value = $posted['config'][ $name ];
            }

            $control = self::control( $module, $key, $args, $ns, false, $value,
                sprintf( ' id="%s"%s', self::esc( $id ), $label !== '' ? sprintf( ' aria-label="%s"', self::esc( $label ) ) : '' ) );

            return $control === '' ? null : [ 'args' => $args, 'id' => $id, 'field' => $control, 'class' => '',
                'notes' => self::declaredNote( $args, $value ) . self::problemNote( $module, $key, $id, $posted ) ];
        }

        $overriding = $state['own'];
        $value      = $overriding ? $state['value'] : $state['inherited'];

        if ( is_array( $posted ) ) {

            $overriding = ! empty( $posted['override'][ $name ] );

            if ( ! $overriding ) {

                $value = $state['inherited'];

            } elseif ( array_key_exists( $name, (array) ( $posted['config'] ?? [] ) ) ) {

                $value = $posted['config'][ $name ];
            }
        }

        $type = isset( $args['type'] ) ? (string) $args['type'] : 'text';

        if ( $type === 'boolean' ) {

            $inherited = $state['inherited'] ? '1' : '0';

        } elseif ( $type === 'map' ) {

            $inherited = \OWA\Module\Base\Classes\Settings::mapText( $args, $state['inherited'] );

        } else {

            $inherited = is_array( $state['inherited'] ) ? implode( ', ', $state['inherited'] ) : (string) $state['inherited'];
        }

        if ( $type === 'boolean' ) {

            $value = $value ? '1' : '0';

        } elseif ( is_array( $value ) && $type !== 'map' ) {

            // A list is edited as the text it is shown as.
            $value = implode( ', ', $value );
        }

        $control = self::control( $module, $key, $args, $ns, ! $overriding, $value,
            sprintf( ' id="%s" data-owa-inherited="%s"%s%s', self::esc( $id ), self::esc( $inherited ),
                $overriding ? '' : ' hidden', $label !== '' ? sprintf( ' aria-label="%s"', self::esc( $label ) ) : '' ) );

        if ( $control === '' ) {

            return null;
        }

        $level = self::levelName( $state['from'] );
        $shown = self::displayValue( $args, $state['inherited'] );
        $label = $label !== '' ? $label : self::label( $key, $args );

        if ( $shown === '' ) {

            $text  = sprintf( '<span class="owa-inherited__none">%s</span>', self::esc( \OWA\Core\CoreAPI::t( 'Not set' ) ) );
            $class = '';

        } else {

            $text  = self::esc( $shown );
            $class = self::isLongValue( $shown ) ? ' owa-inherited--long' : '';
        }

        // A long value is cut to one line; focused or hovered it shows in full, so it takes the focus.
        $text = sprintf(
            '<output class="owa-inherited%s" id="%s-inherited" %s aria-describedby="%s-note-inherit"'
          . ' aria-live="off" data-ui="setting-inherited"%s%s>%s</output>',
            $class, self::esc( $id ),
            $cell ? sprintf( 'aria-label="%s"', self::esc( $label ) ) : sprintf( 'aria-labelledby="%s-title"', self::esc( $id ) ),
            self::esc( $id ),
            $class !== '' ? ' tabindex="0"' : '',
            $overriding ? ' hidden' : '',
            $text );

        $inheritNote = sprintf(
            '<span class="owa-inherit-note" id="%1$s-note-inherit" data-owa-note-inherit="%1$s"%2$s>%3$s</span>',
            self::esc( $id ),
            $overriding ? ' hidden' : '',
            sprintf( self::esc( \OWA\Core\CoreAPI::t( 'Set at the %s level.' ) ), self::esc( $level ) ) );

        $switch = sprintf(
            '<label class="owa-override"><input type="checkbox" role="switch" name="%s" value="1"'
          . ' data-owa-override="%s" data-ui="setting-override" aria-label="%s" aria-describedby="%s"%s> %s</label>',
            self::esc( sprintf( '%soverride[%s]', $ns, $name ) ), self::esc( $id ),
            self::esc( sprintf( \OWA\Core\CoreAPI::t( 'Override %s' ), $label ) ),
            self::esc( $overriding ? $id . '-note-override' : $id . '-inherited ' . $id . '-note-inherit' ),
            $overriding ? ' checked="checked"' : '',
            self::esc( \OWA\Core\CoreAPI::t( 'Override' ) ) );

        $notes = sprintf(
            '<div class="owa-inherit-note" id="%1$s-note-override" data-owa-note-override="%1$s"%2$s>%3$s</div>',
            self::esc( $id ),
            $overriding ? '' : ' hidden',
            sprintf( self::esc( \OWA\Core\CoreAPI::t( 'Overrides the %1$s level value of %2$s.' ) ),
                self::esc( $level ),
                $shown === '' ? self::esc( \OWA\Core\CoreAPI::t( 'Not set' ) ) : '<code>' . self::esc( $shown ) . '</code>' ) );

        return [ 'args' => $args, 'id' => $id, 'class' => 'owa-overridable',
            'field' => '<div class="owa-overridable__value">' . $control . $text . $inheritNote . '</div>' . $switch,
            'notes' => $notes . self::declaredNote( $args, $overriding ? $value : $state['inherited'] )
                . self::problemNote( $module, $key, $id, $posted ) ];
    }

    /**
     * What keeps one row's ids apart from another's when $ns is given.
     *
     * @param  string $ns
     * @return string
     */
    protected static function idSuffix( $ns ) {

        return $ns === '' ? '' : '-' . trim( (string) preg_replace( '/[^A-Za-z0-9_-]+/', '-', $ns ), '-' );
    }

    /**
     * The line a declaration's `note` callable returns for the value in force,
     * escaped; '' when it declares none or returns nothing.
     *
     * @param  Field $args
     * @param  mixed $value
     * @return string
     */
    protected static function declaredNote( array $args, $value ) {

        if ( empty( $args['note'] ) || ! is_callable( $args['note'] ) ) {

            return '';
        }

        $text = (string) call_user_func( $args['note'], $value );

        return $text === '' ? '' : sprintf( '<div class="description" data-ui="setting-note">%s</div>', self::esc( $text ) );
    }

    /** Longer than this, an inherited value is shown on one line, cut, until it is focused or hovered. */
    const LONG_VALUE = 60;

    /**
     * @param  string $text
     * @return bool
     */
    protected static function isLongValue( $text ) {

        return ( function_exists( 'mb_strlen' ) ? mb_strlen( $text, 'UTF-8' ) : strlen( $text ) ) > self::LONG_VALUE;
    }

    /**
     * Whether a value is no value at all: null, an empty string or an empty
     * list, and false for anything but a boolean -- a setting with no default
     * answers false. 0 is a value, and so is a boolean's false.
     *
     * @param  mixed $value
     * @param  Field $args  the declaration
     * @return bool
     */
    protected static function hasNoValue( $value, array $args = [] ) {

        if ( $value === false ) {

            return ( $args['type'] ?? '' ) !== 'boolean';
        }

        return $value === null || $value === []
            || ( is_string( $value ) && trim( $value ) === '' );
    }

    /**
     * A scoped setting's .setting block.
     *
     * @param  string $module
     * @param  string $key
     * @param  Field  $args
     * @param  string $field  the control, and its switch when it has one
     * @param  string $notes
     * @param  string $class  a further class for the field row
     * @param  string $for    the control's id, which the title labels; the title's own id is this plus -title
     * @return string
     */
    protected static function settingBlock( $module, $key, array $args, $field, $notes, $class = '', $for = '' ) {

        return sprintf(
            "    <div class=\"setting\" id=\"%s\" data-ui=\"setting:%s\">\n"
          . "        <label class=\"title\" id=\"%s-title\" for=\"%s\">%s</label>\n"
          . "        <div class=\"description\">%s</div>\n"
          . "        <div class=\"field%s\">%s</div>\n"
          . "%s"
          . "    </div>\n",
            self::esc( $key ),
            self::esc( $module . '.' . $key ),
            self::esc( $for ),
            self::esc( $for ),
            self::esc( self::label( $key, $args ) ),
            isset( $args['description'] ) ? (string) $args['description'] : '',
            $class !== '' ? ' ' . $class : '',
            $field,
            $notes !== '' ? '        ' . $notes . "\n" : '' );
    }

    /**
     * Where a level's value for a setting comes from.
     *
     * @param  string      $module
     * @param  string      $key
     * @param  string      $scopeType
     * @param  string|null $scopeId   null or '' for a level not created yet,
     *                                which holds nothing and inherits the install
     * @return array{own: bool, value: mixed, inherited: mixed, from: mixed} value is this level's, inherited the
     *               value in force without it, from the level that supplies that
     */
    public static function inheritance( $module, $key, $scopeType, $scopeId ) {

        $out = [ 'own' => false, 'value' => null, 'inherited' => null, 'from' => 'install' ];

        if ( $scopeId !== null && $scopeId !== '' ) {

            $row = \OWA\Core\CoreAPI::getScopedSettingRow( $scopeType, (string) $scopeId, $module, $key );

            if ( $row !== null ) {

                $out['own']   = true;
                $out['value'] = $row;
            }

            foreach ( array_slice( (array) \OWA\Core\CoreAPI::settingScopeChain( $scopeType, (string) $scopeId ), 1 ) as $scope ) {

                $row = \OWA\Core\CoreAPI::getScopedSettingRow( $scope['type'], $scope['id'], $module, $key );

                if ( $row !== null ) {

                    $out['inherited'] = $row;
                    $out['from']      = $scope['type'];

                    return $out;
                }
            }
        }

        $out['inherited'] = \OWA\Core\CoreAPI::getSetting( $module, $key );

        return $out;
    }

    /**
     * Save a scoped fieldset from a post: each field's switch decides, or, for
     * a plain field with nothing above it, its value (empty removes it).
     *
     * On, the posted value is stored at this level -- or, when none arrived
     * (the control stays disabled without script), the value it was showing,
     * so the level keeps what it saw. Off, any value stored here is removed.
     * Only the fieldset's own settings are touched, and only those
     * scopedField() would render, so a post cannot reach a setting the screen
     * does not offer.
     *
     * @param  FieldSet     $set
     * @param  string       $scopeType
     * @param  string       $scopeId
     * @param  array<mixed> $config    posted config[module.key]
     * @param  array<mixed> $override  posted override[module.key]
     * @return bool   every write succeeded
     */
    public static function saveScoped( array $set, $scopeType, $scopeId, $config, $override ) {

        $c      = \OWA\Core\CoreAPI::configSingleton();
        $module = (string) ( $set['module'] ?? '' );
        $config   = (array) $config;
        $override = (array) $override;
        $ok     = true;

        foreach ( (array) ( $set['settings'] ?? [] ) as $key ) {

            $key  = (string) $key;
            $args = $c->registeredField( $module, $key );

            if ( ! $args
                 || ! in_array( $scopeType, (array) $c->scopesFor( $module, $key ), true )
                 || $c->configFileConstantFor( $module, $key )
                 || ! \OWA\Module\Base\Classes\Settings::isStorable( $args ) ) {

                continue;
            }

            $name  = $module . '.' . $key;
            $state = self::inheritance( $module, $key, $scopeType, $scopeId );

            // A plain field, with nothing above to override: its value decides.
            if ( self::hasNoValue( $state['inherited'], $args ) ) {

                if ( ! array_key_exists( $name, $config ) ) {

                    continue;
                }

                if ( ! self::hasNoValue( $config[ $name ], $args ) ) {

                    $ok = \OWA\Core\CoreAPI::setScopedSetting( $scopeType, (string) $scopeId, $module, $key, $config[ $name ] ) && $ok;

                } elseif ( $state['own'] ) {

                    $ok = \OWA\Core\CoreAPI::clearScopedSetting( $scopeType, (string) $scopeId, $module, $key ) && $ok;
                }

                continue;
            }

            if ( ! empty( $override[ $name ] ) ) {

                $value = array_key_exists( $name, $config ) ? $config[ $name ] : $state['inherited'];

                if ( ( $args['type'] ?? '' ) === 'boolean' ) {

                    $value = (bool) $value;
                }

                $ok = \OWA\Core\CoreAPI::setScopedSetting( $scopeType, (string) $scopeId, $module, $key, $value ) && $ok;

            } elseif ( \OWA\Core\CoreAPI::getScopedSettingRow( $scopeType, (string) $scopeId, $module, $key ) !== null ) {

                $ok = \OWA\Core\CoreAPI::clearScopedSetting( $scopeType, (string) $scopeId, $module, $key ) && $ok;
            }
        }

        return $ok;
    }

    /**
     * What a scoped post would store that its declarations refuse, by field.
     *
     * The fields saveScoped() would write: an override switched on, or a plain
     * field given a value. A controller adds these as validation errors so the
     * form says what was wrong; the write chokepoint refuses them regardless.
     *
     * @param  FieldSet     $set
     * @param  string       $scopeType
     * @param  string       $scopeId
     * @param  array<mixed> $config
     * @param  array<mixed> $override
     * @return array<string, string>  module.key => message
     */
    public static function scopedProblems( array $set, $scopeType, $scopeId, $config, $override ) {

        $c        = \OWA\Core\CoreAPI::configSingleton();
        $module   = (string) ( $set['module'] ?? '' );
        $config   = (array) $config;
        $override = (array) $override;
        $out      = [];

        foreach ( (array) ( $set['settings'] ?? [] ) as $key ) {

            $key  = (string) $key;
            $name = $module . '.' . $key;

            if ( ! array_key_exists( $name, $config ) ) {

                continue;
            }

            $args  = (array) $c->registeredField( $module, $key );
            $plain = self::hasNoValue( self::inheritance( $module, $key, $scopeType, $scopeId )['inherited'], $args );

            if ( $plain ? self::hasNoValue( $config[ $name ], $args ) : empty( $override[ $name ] ) ) {

                continue;
            }

            $problem = $c->valueProblem( $module, $key, $config[ $name ] );

            if ( $problem !== null ) {

                $out[ $name ] = $problem;
            }
        }

        return $out;
    }

    /**
     * A value as the screen names it: a boolean as On or Off, a select or a
     * timezone by its option's label, a map as its name=value pairs and a list
     * comma-separated. Empty stays empty; the caller says "Not set".
     *
     * @param  Field $args
     * @param  mixed $value
     * @return string
     */
    protected static function displayValue( array $args, $value ) {

        $type = isset( $args['type'] ) ? (string) $args['type'] : 'text';

        if ( $type === 'boolean' ) {

            return $value ? 'On' : 'Off';
        }

        if ( $type === 'select' ) {

            $options = self::options( $args );

            if ( isset( $options[ (string) $value ] ) ) {

                return (string) $options[ (string) $value ];
            }
        }

        if ( $type === 'timezone' && is_string( $value ) ) {

            return str_replace( '_', ' ', $value );
        }

        if ( $type === 'map' ) {

            return \OWA\Module\Base\Classes\Settings::mapText( $args, $value );
        }

        if ( is_array( $value ) ) {

            $value = implode( ', ', $value );
        }

        return (string) $value;
    }

    /**
     * The id of a setting's control, which its title labels.
     *
     * @param  string $module
     * @param  string $key
     * @return string
     */
    protected static function controlId( $module, $key ) {

        return 'owa-setting-' . preg_replace( '/[^A-Za-z0-9_-]/', '-', $module . '.' . $key );
    }

    /**
     * The value a control shows when none is given: the setting's, except a secret's, which is never printed.
     *
     * @param  string $module
     * @param  string $key
     * @param  Field  $args
     * @return mixed
     */
    protected static function storedValue( $module, $key, array $args ) {

        return empty( $args['secret'] ) ? \OWA\Core\CoreAPI::getSetting( $module, $key ) : '';
    }

    /**
     * The control itself.
     *
     * @param  string $module
     * @param  string $key
     * @param  Field  $args     the declaration
     * @param  string $ns
     * @param  bool   $disabled governed by a constant, or inheriting
     * @param  mixed  $value    what to show; omitted, the install's value
     * @param  string $attrs    further attributes for the control, already escaped
     * @return string
     */
    protected static function control( $module, $key, array $args, $ns, $disabled, $value = null, $attrs = '' ) {

        $name = sprintf( '%sconfig[%s.%s]', $ns, $module, $key );

        /*
         * A SECRET IS NEVER PRINTED, whatever else is true of it.
         *
         * Governed fields render read-only so an operator can see the value in
         * force -- which is right for a timezone and wrong for a database
         * password. The declaration says which is which; the renderer does not
         * guess from the name.
         */
        if ( func_num_args() < 6 ) {

            $value = self::storedValue( $module, $key, $args );
        }

        $type = isset( $args['type'] ) ? (string) $args['type'] : 'text';

        $off = ( $disabled ? ' disabled="disabled"' : '' ) . $attrs;

        switch ( $type ) {

            case 'boolean':

                return self::select( $name, self::boolOptions(), $value ? '1' : '0', $off );

            case 'select':

                return self::select( $name, self::options( $args ), (string) $value, $off );

            case 'timezone':

                return self::select( $name, self::timezones(), (string) $value, $off );

            case 'text':

                return sprintf( '<input type="text" size="50" name="%s" value="%s"%s>',
                    self::esc( $name ), self::esc( (string) $value ), $off );

            // name=value pairs in one text box (Settings::mapPairs()), so the Override switch has one control to hold.
            case 'map':

                return sprintf( '<input type="text" size="50" name="%s" value="%s"%s>',
                    self::esc( $name ), self::esc( \OWA\Module\Base\Classes\Settings::mapText( $args, $value ) ), $off );

            case 'integer':

                // `blank` names what an empty field means, shown in it as a placeholder.
                return sprintf( '<input type="number" step="1"%s%s%s name="%s" value="%s"%s>',
                    isset( $args['min'] ) ? sprintf( ' min="%d"', $args['min'] ) : '',
                    isset( $args['max'] ) ? sprintf( ' max="%d"', $args['max'] ) : '',
                    isset( $args['blank'] ) ? sprintf( ' placeholder="%s"', self::esc( (string) $args['blank'] ) ) : '',
                    self::esc( $name ), self::esc( (string) $value ), $off );
        }

        /*
         * An unknown type renders nothing rather than guessing at a text box: a
         * declaration asking for a control that does not exist is a mistake, and
         * silently downgrading it would hide that a value is being edited by
         * something other than what the author asked for.
         */
        return '';
    }

    /**
     * A <select>, flat or grouped.
     *
     * A nested array becomes optgroups, which is what the timezone picker needs
     * and what any other grouped list would get for free.
     *
     * @param  string $name
     * @param  array<mixed> $options value => label, or group => (value => label)
     * @param  string $current
     * @param  string $off     the disabled attribute, or ''
     * @return string
     */
    protected static function select( $name, array $options, $current, $off = '' ) {

        $html = sprintf( "<select name=\"%s\"%s>", self::esc( $name ), $off );

        // Only the FIRST match is marked, because a zone can appear under more
        // than one country and two selected options is not a thing.
        $taken = false;

        foreach ( $options as $value => $label ) {

            if ( is_array( $label ) ) {

                $html .= sprintf( '<optgroup label="%s">', self::esc( (string) $value ) );

                foreach ( $label as $v => $l ) {

                    $html .= self::option( (string) $v, (string) $l, $current, $taken );
                }

                $html .= '</optgroup>';

                continue;
            }

            $html .= self::option( (string) $value, (string) $label, $current, $taken );
        }

        return $html . '</select>';
    }

    /**
     * @param  string $value
     * @param  string $label
     * @param  string $current
     * @param  bool   $taken  by reference: whether something is already selected
     * @return string
     */
    protected static function option( $value, $label, $current, &$taken ) {

        $selected = '';

        if ( ! $taken && $value === $current ) {

            $taken    = true;
            $selected = ' selected="selected"';
        }

        return sprintf( '<option value="%s"%s>%s</option>',
            self::esc( $value ), $selected, self::esc( $label ) );
    }

    /**
     * What a boolean offers. Off and On, in that order, as the screens have
     * always spelled it.
     *
     * @return array<int, string> 0 and 1, which PHP makes of the keys '0' and '1'
     */
    protected static function boolOptions() {

        return [ '0' => 'Off', '1' => 'On' ];
    }

    /**
     * A select's options, from the declaration.
     *
     * A list means the value is the label; a map means the key is the value.
     * Both because a declaration should be able to say `array( 'a', 'b' )` when
     * that is all it means.
     *
     * @param  Field $args
     * @return array<mixed> value => label
     */
    protected static function options( array $args ) {

        $options = (array) ( $args['options'] ?? [] );

        if ( ! $options ) {

            return [];
        }

        if ( array_keys( $options ) === range( 0, count( $options ) - 1 ) ) {

            return array_combine( $options, $options );
        }

        return $options;
    }

    /**
     * The IANA zones, grouped by country.
     *
     * require, NOT require_once: a second require_once in the same process
     * answers true instead of the array.
     *
     * @return array<string, array<string, string>> country name => (zone => display name)
     */
    protected static function timezones() {

        $timezones        = require( \OWA\Core\Env::confDir() . 'country2Timezones.php' );
        $countryCode2Name = require( \OWA\Core\Env::confDir() . 'countryCodes2Names.php' );

        ksort( $timezones );

        $grouped = [];

        foreach ( $timezones as $country => $zones ) {

            $name = isset( $countryCode2Name[ $country ] )
                ? $countryCode2Name[ $country ]
                : 'unknown - ' . $country;

            foreach ( (array) $zones as $zone ) {

                $grouped[ $name ][ $zone ] = str_replace( '_', ' ', $zone );
            }
        }

        return $grouped;
    }

    /**
     * Why a field is disabled, and where to go instead.
     *
     * The disabling is a courtesy -- a disabled field is not submitted -- and
     * OptionsUpdate refuses the key regardless. The refusal is the guarantee.
     *
     * @param  string $constant
     * @return string
     */
    protected static function constantNote( $constant ) {

        return sprintf(
            '<div class="description" style="opacity:.75">%s</div>',
            sprintf( self::esc( \OWA\Core\CoreAPI::t( 'Set by %1$s in %2$s, which overrides any value stored here. '
                . 'Change it there, or remove the constant to edit it from this page.' ) ),
                '<code>' . self::esc( $constant ) . '</code>', '<code>owa-config.php</code>' ) );
    }

    /**
     * A field's title. The key is a poor label but a better one than nothing,
     * and it names what is missing.
     *
     * @param  string $key
     * @param  Field  $args
     * @return string
     */
    protected static function label( $key, array $args ) {

        return isset( $args['label'] ) && $args['label'] !== ''
            ? (string) $args['label']
            : $key;
    }

    /**
     * @param  mixed $text
     * @return string
     */
    protected static function esc( $text ) {

        return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
    }
}
