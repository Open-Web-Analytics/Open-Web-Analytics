<?php /** @var \OWA\Core\ViewScope $view */ ?>
<h1 class="panel_headline"><?php $view->out( $view->settings_page_title ); ?></h1>

<div id="panel">

<form method="post" name="owa_redshift_settings">
<?php
foreach ( $view->settings_fieldsets as $set ) {

    echo \OWA\Module\Base\Classes\SettingsForm::fieldSet( $set, '', is_array( $view->posted ?? null ) ? $view->posted : null ); // trusted: SettingsForm escapes what it prints
}
?>
    <?php echo $view->createNonceFormField( 'redshift.optionsRedshiftUpdate' );?>
    <input type="hidden" name="module" value="redshift">
    <BUTTON class="owa-button" type="submit" name="action" value="redshift.optionsRedshiftUpdate"><?php $view->out( \OWA\Core\CoreAPI::t( 'Save' ) ); ?></BUTTON>
</form>

<fieldset name="owa-redshift-access" class="options">
<legend><?php $view->out( \OWA\Core\CoreAPI::t( 'Access' ) ); ?></legend>

    <?php if ( $view->problem !== '' ): ?>
    <div class="setting" id="redshift_problem" data-ui="redshift:problem">
        <div class="title"><?php $view->out( \OWA\Core\CoreAPI::t( 'Not ready' ) ); ?></div>
        <div class="description">
            <?php $view->out( sprintf( \OWA\Core\CoreAPI::t( 'Reports stay in MySQL: %s' ), $view->problem ) ); ?>
        </div>
    </div>
    <?php endif; ?>

    <div class="setting" id="redshift_credentials">
        <div class="title"><?php $view->out( \OWA\Core\CoreAPI::t( 'AWS credentials' ) ); ?></div>
        <div class="description">
            <?php $view->out( sprintf( \OWA\Core\CoreAPI::t( 'From %s. They are never stored by OWA. They need this policy for the Data API and the logins; replace what is in angle brackets:' ), $view->credential_source ) ); ?>
            <pre data-ui="redshift:data-api-policy"><?php $view->out( $view->data_api_policy ); ?></pre>
            <?php $view->out( \OWA\Core\CoreAPI::t( 'A login secret holds a username and password, and AWS\'s managed policy for the Data API reads only secrets tagged RedshiftDataFullAccess.' ) ); ?>
        </div>
    </div>

    <div class="setting" id="redshift_loading">
        <div class="title"><?php $view->out( \OWA\Core\CoreAPI::t( 'How days are loaded' ) ); ?></div>
        <div class="description" data-ui="redshift:load">
        <?php if ( $view->load === 'copy' ): ?>
            <?php $view->out( \OWA\Core\CoreAPI::t( 'By COPY, from files in the S3 working area on the AWS page. The COPY role needs to read them:' ) ); ?>
            <pre data-ui="redshift:copy-role-policy"><?php $view->out( $view->copy_role_policy ); ?></pre>
            <?php $view->out( \OWA\Core\CoreAPI::t( 'and to trust Redshift:' ) ); ?>
            <pre data-ui="redshift:copy-role-trust"><?php $view->out( $view->copy_role_trust ); ?></pre>
        <?php elseif ( $view->bucket === '' ): ?>
            <?php $view->out( \OWA\Core\CoreAPI::t( 'By INSERT, because the AWS page names no bucket. Loading by COPY, which a busy site needs, takes a bucket there and a COPY role here.' ) ); ?>
        <?php else: ?>
            <?php $view->out( \OWA\Core\CoreAPI::t( 'By INSERT, because no COPY role is set. Loading by COPY, which a busy site needs, takes a COPY role here.' ) ); ?>
        <?php endif; ?>
        </div>
    </div>

    <div class="setting" id="redshift_check">
        <div class="title"><?php $view->out( \OWA\Core\CoreAPI::t( 'Check access' ) ); ?></div>
        <div class="description" data-ui="redshift:check">
        <?php $c = $view->check; if ( ! $c ): ?>
            <?php $view->out( \OWA\Core\CoreAPI::t( 'Not checked yet.' ) ); ?>
        <?php elseif ( $c['ok'] ): ?>
            <?php $view->out( sprintf( \OWA\Core\CoreAPI::t( 'Reports and builds could reach the database at %s UTC, loading by %s.' ),
                gmdate( 'j M Y H:i', (int) $c['at'] ), $c['load'] === 'copy' ? 'COPY' : 'INSERT' ) ); ?>
        <?php else: ?>
            <strong><?php $view->out( \OWA\Core\CoreAPI::t( 'Failed' ) ); ?></strong> <?php $view->out( sprintf( \OWA\Core\CoreAPI::t( '%s UTC:' ), gmdate( 'j M Y H:i', (int) $c['at'] ) ) ); ?>
            <?php $view->out( (string) $c['error'] ); ?>
        <?php endif; ?>
        <?php if ( $view->problem === '' ): ?>
            <form method="post" name="owa_redshift_check">
                <?php echo $view->createNonceFormField( 'redshift.checkQueue' );?>
                <input type="hidden" name="module" value="redshift">
                <input type="hidden" name="action" value="redshift.checkQueue">
                <button class="owa-button" type="submit" data-ui="redshift:check-access"><?php $view->out( \OWA\Core\CoreAPI::t( 'Check access' ) ); ?></button>
                <?php $view->outMarkup( \OWA\Core\CoreAPI::t( 'The scheduler runs the check within a minute, with the credentials a build uses; reload this page to see the result. It wakes a Serverless workgroup. %s runs it at once.' ), '<code>cmd=redshift-check</code>' ); ?>
            </form>
        <?php endif; ?>
        </div>
    </div>
</fieldset>
</div>
