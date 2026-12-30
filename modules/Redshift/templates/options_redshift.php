<?php /** @var \OWA\Core\ViewScope $view */ ?>
<h1 class="panel_headline"><?php $view->out( $view->settings_page_title ); ?></h1>

<div id="panel">

<form method="post" name="owa_redshift_settings">
<?php
foreach ( $view->settings_fieldsets as $set ) {

    if ( ( $set['id'] ?? '' ) !== 'redshift.properties' ) {

        echo \OWA\Module\Base\Classes\SettingsForm::fieldSet( $set, '', is_array( $view->posted ?? null ) ? $view->posted : null ); // trusted: SettingsForm escapes what it prints
    }
}
?>
<fieldset name="owa-options" class="options" id="redshift.properties" data-ui="redshift:properties">
    <legend><?php $view->out( \OWA\Core\CoreAPI::t( 'Properties' ) ); ?></legend>
    <?php echo \OWA\Module\Base\Classes\SettingsForm::field( 'redshift', 'cube_active', '', is_array( $view->posted ?? null ) ? $view->posted : null ); // trusted: SettingsForm escapes what it prints ?>
    <div class="setting" id="redshift_default" data-ui="redshift:default">
        <label class="title" for="owa_redshift_default"><?php $view->out( \OWA\Core\CoreAPI::t( 'Read every Property\'s reports from Redshift' ) ); ?></label>
        <div class="description"><?php $view->out( \OWA\Core\CoreAPI::t( 'Makes Redshift the store every Property reads its reports from, unless a Property chooses its own. Needs Redshift reporting store for every Property on.' ) ); ?></div>
        <div class="field">
            <select name="redshiftDefault" id="owa_redshift_default" data-owa-enabled-when="owa-setting-redshift-cube_active=1"<?php if ( ! $view->every_property ): ?> disabled<?php endif; ?>>
                <option value="0"<?php if ( ! $view->default_all || ! $view->every_property ): ?> selected<?php endif; ?>><?php $view->out( \OWA\Core\CoreAPI::t( 'Off' ) ); ?></option>
                <option value="1"<?php if ( $view->default_all && $view->every_property ): ?> selected<?php endif; ?>><?php $view->out( \OWA\Core\CoreAPI::t( 'On' ) ); ?></option>
            </select>
        </div>
    </div>
    <?php if ( $view->properties ): ?>
    <table class="management owa-redshiftProperties">
        <thead><tr>
            <th><?php $view->out( \OWA\Core\CoreAPI::t( 'Property' ) ); ?></th>
            <th><?php $view->out( \OWA\Core\CoreAPI::t( 'Redshift reporting store' ) ); ?></th>
        </tr></thead>
        <tbody>
        <?php foreach ( $view->properties as $owa_p ): ?>
        <tr data-ui="redshift:property-<?php $view->out( $owa_p['id'] ); ?>">
            <td><?php $view->out( $owa_p['name'] ); ?><?php if ( $owa_p['domain'] !== '' ): ?> <span class="owa_siteControlDomain"><?php $view->out( $owa_p['domain'] ); ?></span><?php endif; ?>
                <input type="hidden" name="redshiftRows[]" value="<?php $view->out( $owa_p['id'] ); ?>"></td>
            <td data-owa-inherits-from="owa-setting-redshift-cube_active">
                <?php echo \OWA\Module\Base\Classes\SettingsForm::scopedCell( 'redshift', 'cube_active', 'property', $owa_p['id'], // trusted: SettingsForm escapes what it prints
                    \OWA\Module\Redshift\Controller\OptionsRedshiftUpdate::rowPrefix( $owa_p['id'] ), $owa_p['posted'],
                    sprintf( \OWA\Core\CoreAPI::t( 'Redshift reporting store: %s' ), $owa_p['name'] ) ); ?>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>
</fieldset>
    <?php echo $view->createNonceFormField( 'redshift.optionsRedshiftUpdate' );?>
    <input type="hidden" name="module" value="redshift">
    <BUTTON class="owa-button" type="submit" name="action" value="redshift.optionsRedshiftUpdate"><?php $view->out( \OWA\Core\CoreAPI::t( 'Save' ) ); ?></BUTTON>
</form>

<fieldset name="owa-redshift-access" class="options">
<legend><?php $view->out( \OWA\Core\CoreAPI::t( 'Access' ) ); ?></legend>

    <div class="setting" id="redshift_readiness" data-ui="redshift:readiness">
        <div class="title"><?php $view->out( \OWA\Core\CoreAPI::t( 'Readiness' ) ); ?></div>
        <div class="description">
        <?php $c = $view->check; ?>
        <?php if ( $view->problem !== '' ): ?>
            <p data-ui="redshift:problem"><span class="owa-pill owa-pill--problem"><?php $view->out( \OWA\Core\CoreAPI::t( 'Not ready' ) ); ?></span>
            <?php $view->out( sprintf( \OWA\Core\CoreAPI::t( 'Nothing is written to or read from Redshift: %s' ), $view->problem ) ); ?></p>
        <?php elseif ( ! $c ): ?>
            <p><?php $view->out( \OWA\Core\CoreAPI::t( 'Not checked yet.' ) ); ?></p>
        <?php elseif ( $c['ok'] ): ?>
            <p data-ui="redshift:ready"><span class="owa-pill"><?php $view->out( \OWA\Core\CoreAPI::t( 'Ready' ) ); ?></span>
            <?php $view->out( sprintf( \OWA\Core\CoreAPI::t( 'Checked %s UTC: the logins, the database and the S3 working folder are as builds and reports need them.' ),
                gmdate( 'j M Y H:i', (int) $c['at'] ) ) ); ?></p>
        <?php else: ?>
            <p data-ui="redshift:not-ready"><span class="owa-pill owa-pill--problem"><?php $view->out( \OWA\Core\CoreAPI::t( 'Not ready' ) ); ?></span>
            <?php $view->out( sprintf( \OWA\Core\CoreAPI::t( 'Checked %s UTC. What is needed:' ), gmdate( 'j M Y H:i', (int) $c['at'] ) ) ); ?></p>
            <ul class="owa-redshiftReadiness" data-ui="redshift:needs">
            <?php if ( empty( $c['steps'] ) ): ?>
                <li><?php $view->out( (string) $c['error'] ); ?></li>
            <?php else: ?>
                <?php foreach ( $c['steps'] as $owa_step => $owa_state ): ?>
                <?php if ( $owa_state['ok'] === false ): ?>
                <li data-ui="redshift:need-<?php $view->out( $owa_step ); ?>"><strong><?php $view->out( $view->check_labels[ $owa_step ] ?? $owa_step ); ?>:</strong> <?php $view->out( $owa_state['detail'] ); ?></li>
                <?php endif; ?>
                <?php endforeach; ?>
            <?php endif; ?>
            </ul>
            <?php $owa_unrun = array_keys( array_filter( (array) ( $c['steps'] ?? [] ), fn ( $owa_state ) => $owa_state['ok'] === null ) ); ?>
            <?php if ( $owa_unrun ): ?>
            <p data-ui="redshift:not-run"><?php $view->out( sprintf( \OWA\Core\CoreAPI::t( 'Checked once those are fixed: %s.' ),
                implode( '; ', array_map( fn ( $owa_step ) => $view->check_labels[ $owa_step ] ?? $owa_step, $owa_unrun ) ) ) ); ?></p>
            <?php endif; ?>
        <?php endif; ?>
        <?php if ( $view->problem === '' ): ?>
            <form method="post" name="owa_redshift_check">
                <?php echo $view->createNonceFormField( 'redshift.checkQueue' );?>
                <input type="hidden" name="module" value="redshift">
                <input type="hidden" name="action" value="redshift.checkQueue">
                <button class="owa-button" type="submit" data-ui="redshift:check-access"><?php $view->out( \OWA\Core\CoreAPI::t( 'Check readiness' ) ); ?></button>
                <p class="owa-redshiftReadiness__note"><?php $view->outMarkup( \OWA\Core\CoreAPI::t( 'The scheduler runs the check within a minute, with the credentials a build uses; reload this page to see the result. It wakes a Serverless workgroup. %s runs it at once.' ), '<code>cmd=redshift-check</code>' ); ?></p>
            </form>
        <?php endif; ?>
        </div>
    </div>

    <div class="setting" id="redshift_credentials">
        <div class="title"><?php $view->out( \OWA\Core\CoreAPI::t( 'AWS credentials' ) ); ?></div>
        <div class="description">
            <?php $view->out( sprintf( \OWA\Core\CoreAPI::t( 'From %s. They are never stored by OWA. They need this policy for the Data API, the logins and the build\'s files in S3; replace what is in angle brackets:' ), $view->credential_source ) ); ?>
            <pre data-ui="redshift:data-api-policy"><?php $view->out( $view->data_api_policy ); ?></pre>
            <?php $view->out( \OWA\Core\CoreAPI::t( 'A login secret holds a username and password, and AWS\'s managed policy for the Data API reads only secrets tagged RedshiftDataFullAccess.' ) ); ?>
        </div>
    </div>
</fieldset>
</div>
