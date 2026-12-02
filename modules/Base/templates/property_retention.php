<?php /** @var \OWA\Core\ViewScope $view */ ?>
<h1 class="panel_headline"><?php $view->out( $view->headline );?></h1>
<div id="panel">
<div class="owa_panelIntro"><?php $view->out( sprintf( \OWA\Core\CoreAPI::t( 'How many months of reporting data “%s” keeps. Event data is kept for the whole installation, on the instance’s Data Retention page; reports can never reach further back than it.' ),
    $view->property['name'] ?? '' ) );?></div>

    <form method="POST" action="<?php echo $view->makeLink( [ 'do' => 'base.propertyRetentionUpdate' ] );?>"
          data-owa-retention-form="property"
          data-owa-retention-property="<?php $view->out( $view->property['id'] ?? '' );?>"
          data-owa-retention-preview="<?php $view->out( $view->makeAjaxLink( 'base.retentionPreviewAjax' ) ); ?>"
          data-owa-retention-preview-nonce="<?php $view->out( $view->ajaxNonce( 'base.retentionPreviewAjax' ) ); ?>">
        <?php echo $view->createNonceFormField( 'base.propertyRetentionUpdate' );?>
        <input type="hidden" name="propertyId" value="<?php $view->out( $view->property['id'] ?? '' );?>">
        <?php
            echo \OWA\Module\Base\Classes\SettingsForm::scopedFieldSet( // trusted: SettingsForm escapes what it prints
                \OWA\Module\Base\Classes\SettingsForm::registeredFieldSet( 'base.propertyRetention' ),
                'property', (string) ( $view->property['id'] ?? '' ), '',
                is_array( $view->posted ?? null ) ? $view->posted : null );
        ?>
        <input class="owa-button" type="submit" value="<?php $view->out( \OWA\Core\CoreAPI::t( 'Save' ) ); ?>">
    </form>
</div>
