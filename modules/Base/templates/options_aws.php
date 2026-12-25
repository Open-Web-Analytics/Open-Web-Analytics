<?php /** @var \OWA\Core\ViewScope $view */ ?>
<h1 class="panel_headline"><?php $view->out( $view->settings_page_title ); ?></h1>

<div id="panel">

<form method="post" name="owa_aws_settings">
<?php
foreach ( $view->settings_fieldsets as $set ) {

    echo \OWA\Module\Base\Classes\SettingsForm::fieldSet( $set, '', is_array( $view->posted ?? null ) ? $view->posted : null ); // trusted: SettingsForm escapes what it prints
}
?>
    <?php echo $view->createNonceFormField( 'base.optionsAwsUpdate' );?>
    <input type="hidden" name="module" value="base">
    <BUTTON class="owa-button" type="submit" name="action" value="base.optionsAwsUpdate"><?php $view->out( \OWA\Core\CoreAPI::t( 'Save' ) ); ?></BUTTON>
</form>

<fieldset name="owa-aws-access" class="options">
<legend><?php $view->out( \OWA\Core\CoreAPI::t( 'Access' ) ); ?></legend>

    <div class="setting" id="aws_credentials">
        <div class="title"><?php $view->out( \OWA\Core\CoreAPI::t( 'Credentials' ) ); ?></div>
        <div class="description">
            <?php $view->out( sprintf( \OWA\Core\CoreAPI::t( 'From %s. They are never stored by OWA.' ), $view->credential_source ) ); ?>
        </div>
    </div>

    <div class="setting" id="aws_s3_working_area">
        <div class="title"><?php $view->out( \OWA\Core\CoreAPI::t( 'S3 working area' ) ); ?></div>
        <div class="description">
        <?php if ( $view->bucket === '' ): ?>
            <?php $view->out( \OWA\Core\CoreAPI::t( 'None: no bucket is set.' ) ); ?>
        <?php else: ?>
            <code>s3://<?php $view->out( $view->bucket . '/' . $view->prefix ); ?></code><br>
            <?php $view->outMarkup( \OWA\Core\CoreAPI::t( 'The credentials need %1$s and %2$s on it:' ), '<code>s3:PutObject</code>', '<code>s3:DeleteObject</code>' ); ?>
            <pre data-ui="aws:policy"><?php $view->out( $view->policy ); ?></pre>
            <?php $view->out( \OWA\Core\CoreAPI::t( 'A file is deleted once it has been used. A lifecycle rule on the bucket that expires objects under the prefix after a day removes any left by an interrupted run.' ) ); ?>
        <?php endif; ?>
        </div>
    </div>

    <div class="setting" id="aws_s3_check">
        <div class="title"><?php $view->out( \OWA\Core\CoreAPI::t( 'Check access' ) ); ?></div>
        <div class="description" data-ui="aws:check">
        <?php $c = $view->check; if ( ! $c ): ?>
            <?php $view->out( \OWA\Core\CoreAPI::t( 'Not checked yet.' ) ); ?>
        <?php elseif ( $c['ok'] ): ?>
            <?php $view->out( sprintf( \OWA\Core\CoreAPI::t( 'Files could be written and deleted in %1$s at %2$s UTC.' ),
                's3://' . $c['bucket'] . '/' . $c['prefix'], gmdate( 'j M Y H:i', (int) $c['at'] ) ) ); ?>
        <?php else: ?>
            <strong><?php $view->out( \OWA\Core\CoreAPI::t( 'Failed' ) ); ?></strong> <?php $view->out( sprintf( \OWA\Core\CoreAPI::t( '%s UTC:' ), gmdate( 'j M Y H:i', (int) $c['at'] ) ) ); ?>
            <?php $view->out( (string) $c['error'] ); ?>
        <?php endif; ?>
        <?php if ( $view->bucket !== '' ): ?>
            <form method="post" name="owa_aws_check">
                <?php echo $view->createNonceFormField( 'base.awsCheckQueue' );?>
                <input type="hidden" name="module" value="base">
                <input type="hidden" name="action" value="base.awsCheckQueue">
                <button class="owa-button" type="submit" data-ui="aws:check-access"><?php $view->out( \OWA\Core\CoreAPI::t( 'Check access' ) ); ?></button>
                <?php $view->outMarkup( \OWA\Core\CoreAPI::t( 'The scheduler runs the check within a minute, with the credentials it writes files with; reload this page to see the result. %s runs it at once.' ), '<code>cmd=aws-check</code>' ); ?>
            </form>
        <?php endif; ?>
        </div>
    </div>
</fieldset>
</div>
