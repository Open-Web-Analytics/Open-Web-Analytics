<?php /** @var \OWA\Core\ViewScope $view */ ?>
<h1 class="panel_headline"><?php $view->out( $view->headline );?></h1>
<div id="panel" class="owa-reportingStorage">

    <section class="owa-reportingStorage__section" id="base.propertyStores" data-ui="property:stores">
        <h2><?php $view->out( \OWA\Core\CoreAPI::t( 'Reporting stores' ) );?></h2>
        <p><?php $view->out( \OWA\Core\CoreAPI::t( 'Each scheduled reporting update writes this Property\'s reporting data to each of its reporting stores. Its reports are read from one of them.' ) );?></p>
        <form method="POST" action="<?php echo $view->makeLink( [ 'do' => 'base.propertyReportingStoresUpdate' ] );?>">
            <?php echo $view->createNonceFormField( 'base.propertyReportingStoresUpdate' );?>
            <input type="hidden" name="propertyId" value="<?php $view->out( $view->propertyId );?>">
            <table class="management owa-reportingStorage__stores">
                <thead><tr>
                    <th><?php $view->out( \OWA\Core\CoreAPI::t( 'Store' ) );?></th>
                    <th><?php $view->out( \OWA\Core\CoreAPI::t( 'Reporting store' ) );?></th>
                    <th><?php $view->out( \OWA\Core\CoreAPI::t( 'Status' ) );?></th>
                </tr></thead>
                <tbody>
                <?php foreach ( $view->stores as $owa_store ):?>
                <tr data-ui="property:store-<?php $view->out( $owa_store['name'] );?>">
                    <td><?php $view->out( $owa_store['label'] );?>
                        <?php if ( $owa_store['switchable'] ):?><input type="hidden" name="stores[]" value="<?php $view->out( $owa_store['name'] );?>"><?php endif;?></td>
                    <td>
                    <?php if ( $owa_store['switchable'] ):?>
                        <?php echo \OWA\Module\Base\Classes\SettingsForm::scopedCell( $owa_store['module'], $owa_store['key'], 'property', $view->propertyId, // trusted: SettingsForm escapes what it prints
                            \OWA\Module\Base\Classes\Cube\StoreChoice::NS, $view->posted_stores,
                            sprintf( \OWA\Core\CoreAPI::t( '%s reporting store' ), $owa_store['label'] ) ); ?>
                    <?php else:?>
                        <?php $view->out( $owa_store['active'] ? \OWA\Core\CoreAPI::t( 'On' ) : \OWA\Core\CoreAPI::t( 'Off' ) );?>
                    <?php endif;?>
                    </td>
                    <td data-ui="property:state"><?php $view->out( isset( $view->store_status[ $owa_store['name'] ] ) ? $view->store_status[ $owa_store['name'] ]['detail'] : \OWA\Core\CoreAPI::t( 'Off: nothing is written to it.' ) );?></td>
                </tr>
                <?php endforeach;?>
                </tbody>
            </table>
            <?php if ( ! empty( $view->posted_stores['problems']['stores'] ) ):?>
            <div class="owa-settingProblem" role="alert" data-ui="setting-problem"><?php $view->out( $view->posted_stores['problems']['stores'] );?></div>
            <?php endif;?>
            <?php foreach ( $view->other_stores as $owa_other ):?>
            <p data-ui="property:other-store"><?php $view->outMarkup( \OWA\Core\CoreAPI::t( 'This Property has no %1$s reporting store. To create one, use the %2$s page.' ),
                $view->escape( $owa_other['label'] ),
                sprintf( '<a href="%s">%s</a>', $view->makeLink( [ 'do' => $owa_other['page'] ] ), $view->escape( $owa_other['label'] ) ) );?></p>
            <?php endforeach;?>
            <?php if ( $view->choose_default ):?>
            <?php echo \OWA\Module\Base\Classes\SettingsForm::scopedField( 'base', 'cube_default_store', 'property', $view->propertyId, // trusted: SettingsForm escapes what it prints
                \OWA\Module\Base\Classes\Cube\StoreChoice::NS, $view->posted_stores,
                [ 'type' => 'select', 'options' => $view->default_choices,
                  'description' => \OWA\Core\CoreAPI::t( 'The reporting store this Property\'s reports are read from.' ) ] ); ?>
            <?php endif;?>
            <?php if ( $view->choose_default || in_array( true, array_column( $view->stores, 'switchable' ), true ) ):?>
            <div class="owa-reportingStorage__actions"><input class="owa-button" type="submit" value="<?php $view->out( \OWA\Core\CoreAPI::t( 'Save' ) ); ?>"></div>
            <?php endif;?>
        </form>
    </section>

    <section class="owa-reportingStorage__section" id="base.propertyRetention" data-ui="property:retention">
        <h2><?php $view->out( \OWA\Core\CoreAPI::t( 'Data retention' ) );?></h2>
        <p><?php $view->out( sprintf( \OWA\Core\CoreAPI::t( 'How many months of reporting data “%s” keeps. Event data is kept for the whole installation, on the instance’s Data Retention page; reports can never reach further back than it.' ),
            $view->property['name'] ?? '' ) );?></p>
        <form method="POST" action="<?php echo $view->makeLink( [ 'do' => 'base.propertyRetentionUpdate' ] );?>"
              data-owa-retention-form="property"
              data-owa-retention-property="<?php $view->out( $view->propertyId );?>"
              data-owa-retention-preview="<?php $view->out( $view->makeAjaxLink( 'base.retentionPreviewAjax' ) ); ?>"
              data-owa-retention-preview-nonce="<?php $view->out( $view->ajaxNonce( 'base.retentionPreviewAjax' ) ); ?>">
            <?php echo $view->createNonceFormField( 'base.propertyRetentionUpdate' );?>
            <input type="hidden" name="propertyId" value="<?php $view->out( $view->propertyId );?>">
            <?php echo \OWA\Module\Base\Classes\SettingsForm::scopedField( 'base', 'cube_retention_months', 'property', $view->propertyId, '', $view->posted_retention ); // trusted: SettingsForm escapes what it prints ?>
            <div class="owa-reportingStorage__actions"><input class="owa-button" type="submit" value="<?php $view->out( \OWA\Core\CoreAPI::t( 'Save' ) ); ?>"></div>
        </form>
    </section>
</div>
