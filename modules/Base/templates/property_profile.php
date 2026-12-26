<?php /** @var \OWA\Core\ViewScope $view */ ?>
<h1 class="panel_headline"><?php $view->out( $view->headline );?></h1>
<div id="panel">
<div class="owa_panelIntro"><?php $view->out( \OWA\Core\CoreAPI::t( 'A Property is what reports are about. Its Observation Profiles collect its data, each under its own tracking id.' ) );?></div>

    <form method="POST" action="<?php echo $view->makeLink( [ 'do' => 'base.propertyEdit' ] );?>">
        <?php echo $view->createNonceFormField( 'base.propertyEdit' );?>
        <input type="hidden" name="propertyId" value="<?php $view->out( $view->property['id'] ?? '' );?>">

        <label class="inline_h3" for="owa_propertyName"><?php $view->out( \OWA\Core\CoreAPI::t( 'Name' ) );?></label>
        <input class="owa_largeFormField" type="text" size="52" maxlength="70" id="owa_propertyName"
               name="name" value="<?php $view->out( $view->property['name'] ?? '' );?>">
        <span class="form-instructions"><?php $view->out( \OWA\Core\CoreAPI::t( 'What this Property is called. Profiles are grouped under this name.' ) );?></span>
        <BR><BR>

        <?php
        /*
         * WHAT KIND, and it is asked once.
         *
         * Only on the add path. The kind decides which identifier the Property
         * is known by -- a domain for a website, a bundle id for an app -- and
         * every Profile beneath it is set up against that identifier. Changing
         * it later would invalidate the lot, so on the edit path it is STATED
         * rather than offered.
         *
         * Frozen to web for now. App Properties arrive with app stream support;
         * offering the choice before then would let someone create a Property
         * that nothing can report into.
         */
        $owa_isNew = empty( $view->property['id'] );
        $owa_type  = $view->property['property_type'] ?? \OWA\Module\Base\Entity\Property::TYPE_WEB;
        $owa_type  = $owa_type ?: \OWA\Module\Base\Entity\Property::TYPE_WEB;
        $owa_types = \OWA\Module\Base\Entity\Property::types();
        $owa_isWeb = $owa_type === \OWA\Module\Base\Entity\Property::TYPE_WEB;
        ?>

        <?php if ( $owa_isNew ):?>
        <label class="inline_h3" for="owa_propertyType"><?php $view->out( \OWA\Core\CoreAPI::t( 'This Property is' ) );?></label>
        <select class="owa_largeFormField" id="owa_propertyType" name="propertyType">
            <option value="<?php $view->out( \OWA\Module\Base\Entity\Property::TYPE_WEB );?>" selected>
                <?php $view->out( $owa_types[ \OWA\Module\Base\Entity\Property::TYPE_WEB ] );?>
            </option>
        </select>
        <span class="form-instructions"><?php $view->out( \OWA\Core\CoreAPI::t( 'Chosen once: it sets the identifier this Property is known by, and its Observation Profiles are set up against that identifier. Apps arrive with app stream support.' ) );?></span>
        <?php else:?>
        <div class="inline_h3"><?php $view->out( \OWA\Core\CoreAPI::t( 'This Property is' ) );?></div>
        <span class="owa_statedValue"><?php $view->out( $owa_types[ $owa_type ] ?? $owa_type );?></span>
        <?php
            /*
             * Posted back as a hidden field, not left out.
             *
             * The save reads propertyType; a form that shows the kind but does
             * not send it would have the save fall back to the default, so
             * editing an app Property's name would quietly turn it into a web
             * one. The save ignores it on an existing row anyway -- this is the
             * belt to that braces.
             */
        ?>
        <input type="hidden" name="propertyType" value="<?php $view->out( $owa_type );?>">
        <span class="form-instructions"><?php $view->out( \OWA\Core\CoreAPI::t( 'Chosen when this Property was created. It cannot be changed, because the Property\'s Observation Profiles are set up against the identifier it sets.' ) );?></span>
        <?php endif;?>
        <BR><BR>

        <label class="inline_h3" for="owa_propertyDomain"><?php $view->out( \OWA\Core\CoreAPI::t( 'Domain' ) );?><?php if ( ! $owa_isWeb ):?> <span class="owa_optional"><?php $view->out( \OWA\Core\CoreAPI::t( 'optional' ) );?></span><?php endif;?></label>
        <input class="owa_largeFormField" type="text" size="52" maxlength="70" id="owa_propertyDomain"
               name="domain" value="<?php $view->out( $view->property['domain'] ?? '' );?>">
        <span class="form-instructions"><?php $view->out( \OWA\Core\CoreAPI::t( 'The domain of the website or application being observed.' ) );?><?php
            if ( $owa_isWeb ):?> <?php $view->out( \OWA\Core\CoreAPI::t( 'Required: it is the origin a tracking request is accepted or refused on.' ) );?><?php endif;?></span>
        <?php
            /*
             * No per-field error span here. A refused save on this screen comes
             * back as the page-level error_msg the chrome shows -- see
             * PropertyEdit::errorAction() -- the same way the name field's does.
             * A span reading a validation_errors the view does not forward
             * would print nothing and look like the check was missing.
             */
        ?>
        <BR><BR>

        <label class="inline_h3" for="owa_propertyDescription"><?php $view->out( \OWA\Core\CoreAPI::t( 'Description' ) );?> <span class="owa_optional"><?php $view->out( \OWA\Core\CoreAPI::t( 'optional' ) );?></span></label>
        <input class="owa_largeFormField" type="text" size="52" id="owa_propertyDescription"
               name="description" value="<?php $view->out( $view->property['description'] ?? '' );?>">
        <BR><BR>

        <?php
            // Where its reports are kept (Cube\StoreChoice).
            $owa_storeId = (string) ( $view->property['id'] ?? '' );

            if ( \OWA\Module\Base\Classes\Cube\StoreChoice::shown( $owa_storeId ) ):
                $owa_mayChange = \OWA\Module\Base\Classes\Cube\StoreChoice::mayChange();
                // How each store's cube stands, for a Property that exists.
                $owa_states    = $owa_storeId !== ''
                    ? array_column( \OWA\Module\Base\Classes\Cube\Status::stores( $owa_storeId ), null, 'name' ) : [];
        ?>
        <fieldset class="options" id="base.propertyStores" data-ui="property:stores">
            <legend><?php $view->out( \OWA\Core\CoreAPI::t( 'Report storage' ) );?></legend>
            <div class="description"><?php $view->out( \OWA\Core\CoreAPI::t( 'Each build writes this Property\'s reporting data to every store it is kept in. Its reports are read from the default store.' ) );?></div>
            <table class="management">
                <thead><tr>
                    <th><?php $view->out( \OWA\Core\CoreAPI::t( 'Store' ) );?></th>
                    <th><?php $view->out( \OWA\Core\CoreAPI::t( 'Kept here' ) );?></th>
                    <th><?php $view->out( \OWA\Core\CoreAPI::t( 'Default' ) );?></th>
                    <?php if ( $owa_storeId !== '' ):?><th><?php $view->out( \OWA\Core\CoreAPI::t( 'Status' ) );?></th><?php endif;?>
                </tr></thead>
                <tbody>
                <?php foreach ( \OWA\Module\Base\Classes\Cube\StoreChoice::rows( $owa_storeId ) as $owa_store ):?>
                <tr data-ui="property:store-<?php $view->out( $owa_store['name'] );?>">
                    <td id="owa_store_<?php $view->out( $owa_store['name'] );?>"><?php $view->out( $owa_store['label'] );?></td>
                    <td>
                    <?php if ( $owa_store['name'] === \OWA\Module\Base\Classes\Cube\Cubes::MYSQL ):?>
                        <select name="cubeMysqlActive" aria-labelledby="owa_store_mysql"<?php if ( ! $owa_mayChange ):?> disabled<?php endif;?>>
                            <option value="1"<?php echo $owa_store['active'] ? ' selected' : '';?>><?php $view->out( \OWA\Core\CoreAPI::t( 'On' ) );?></option>
                            <option value="0"<?php echo $owa_store['active'] ? '' : ' selected';?>><?php $view->out( \OWA\Core\CoreAPI::t( 'Off' ) );?></option>
                        </select>
                    <?php else:?>
                        <?php $view->out( $owa_store['active'] ? \OWA\Core\CoreAPI::t( 'On' ) : \OWA\Core\CoreAPI::t( 'Off' ) );?>
                        <?php if ( $owa_store['page'] !== '' && $owa_mayChange ):?>
                        <a href="<?php echo $view->makeLink( [ 'do' => $owa_store['page'] ] );?>"><?php $view->out( sprintf( \OWA\Core\CoreAPI::t( 'Change on the %s page' ), $owa_store['label'] ) );?></a>
                        <?php endif;?>
                    <?php endif;?>
                    </td>
                    <td><input type="radio" name="cubeDefaultStore" value="<?php $view->out( $owa_store['name'] );?>"
                               aria-labelledby="owa_store_<?php $view->out( $owa_store['name'] );?>"<?php echo $owa_store['default'] ? ' checked' : '';?><?php if ( ! $owa_mayChange ):?> disabled<?php endif;?>></td>
                    <?php if ( $owa_storeId !== '' ):?>
                    <td data-ui="property:state"><?php $view->out( isset( $owa_states[ $owa_store['name'] ] ) ? $owa_states[ $owa_store['name'] ]['detail'] : \OWA\Core\CoreAPI::t( 'Not kept here.' ) );?></td>
                    <?php endif;?>
                </tr>
                <?php endforeach;?>
                </tbody>
            </table>
        </fieldset>
        <?php endif;?>

        <?php
            /*
             * Settings this Property may set for itself, each showing what it
             * inherits until its Override switch is on. See
             * SettingsForm::scopedField().
             */
            foreach ( [ 'base.propertyAttribution', 'base.propertyReporting' ] as $owa_set ) {

                echo \OWA\Module\Base\Classes\SettingsForm::scopedFieldSet( // trusted: SettingsForm escapes what it prints
                    \OWA\Module\Base\Classes\SettingsForm::registeredFieldSet( $owa_set ),
                    'property', (string) ( $view->property['id'] ?? '' ), '',
                    is_array( $view->posted ?? null ) ? $view->posted : null );
            }

            // What an active module adds for the Property.
            foreach ( \OWA\Module\Base\Classes\SettingsForm::groupFieldSets( 'property' ) as $set ) {

                echo \OWA\Module\Base\Classes\SettingsForm::scopedFieldSet( // trusted: SettingsForm escapes what it prints
                    $set, 'property', (string) ( $view->property['id'] ?? '' ), '',
                    is_array( $view->posted ?? null ) ? $view->posted : null );
            }

            // The tracking tag defaults for this Property's Profiles.
            foreach ( \OWA\Module\Base\Classes\SettingsForm::groupFieldSets( 'tracking_tag' ) as $set ) {

                echo \OWA\Module\Base\Classes\SettingsForm::scopedFieldSet( // trusted: SettingsForm escapes what it prints
                    $set, 'property', (string) ( $view->property['id'] ?? '' ), '',
                    is_array( $view->posted ?? null ) ? $view->posted : null );
            }
        ?>

        <input class="owa-button" type="submit" value="<?php $view->out( \OWA\Core\CoreAPI::t( 'Save Property' ) );?>">
    </form>

<?php if ( ! empty( $view->property['id'] ) && $view->getCurrentUser()->isCapable( 'create_properties' ) ):?>
<?php
/*
 * Deleting a Property.
 *
 * The cascade runs DOWNWARD only. Removing a Property is how someone says
 * "stop observing this website", so it takes its Observation Profiles with it
 * -- explicitly, because that is what they clicked. It does not run the other
 * way: archiving a Property's last Profile leaves the Property empty and
 * reachable, so its Profiles can be started over.
 *
 * Only on the edit path -- there is nothing to delete while adding.
 */
?>
<div class="owa_dangerZone">
    <div class="owa_dangerZoneTitle"><?php $view->out( \OWA\Core\CoreAPI::t( 'Delete this Property' ) );?></div>
    <div class="owa_dangerZoneBody">
        <?php $view->out( \OWA\Core\CoreAPI::t( 'This removes the Property and every Observation Profile under it. Those Profiles stop recording and disappear from reporting.' ) );?>
    </div>
    <form method="post">
        <?php echo $view->createNonceFormField('base.propertyDelete');?>
        <input type="hidden" name="propertyId" value="<?php $view->out( $view->property['id'] );?>">
        <input type="hidden" name="action" value="base.propertyDelete">
        <input class="owa-button owa-button-danger" type="submit"
               name="submit_btn" value="<?php $view->out( \OWA\Core\CoreAPI::t( 'Delete Property' ) );?>"
               data-owa-confirm
               data-owa-confirm-title="<?php $view->out( \OWA\Core\CoreAPI::t( 'Delete this Property?' ) );?>"
               data-owa-confirm-body="<?php $owa_profiles = (int) ( $view->profileCount ?? 0 ); $view->out( sprintf( \OWA\Core\CoreAPI::tn(
                   '“%1$s” and its %2$d Observation Profile stop recording and leave reporting. Everything collected is kept.',
                   '“%1$s” and its %2$d Observation Profiles stop recording and leave reporting. Everything collected is kept.',
                   $owa_profiles ), $view->property['name'] ?? '', $owa_profiles ) );?>"
               data-owa-confirm-proceed="<?php $view->out( \OWA\Core\CoreAPI::t( 'Delete Property' ) );?>">
    </form>
</div>
<?php endif;?>
</div>
