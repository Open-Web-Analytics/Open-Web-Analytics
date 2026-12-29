<?php /** @var \OWA\Core\ViewScope $view */
$posted = is_array( $view->posted ?? null ) ? $view->posted : null;
$cred   = $view->credentials;
$region = $view->region;
$tr     = [ \OWA\Core\Strings::class, 'translate' ];
$type   = $tr( \OWA\Core\Aws::CREDENTIAL_TYPES[ $cred['kind'] ] );
$where  = isset( \OWA\Core\Aws::CREDENTIAL_SOURCES[ $cred['kind'] ] ) ? sprintf( $tr( \OWA\Core\Aws::CREDENTIAL_SOURCES[ $cred['kind'] ] ), $cred['arg'] ) : '';
$wrong  = $cred['problem'] !== '' ? sprintf( $tr( \OWA\Core\Aws::CREDENTIAL_PROBLEMS[ $cred['problem'] ] ), $cred['detail'] ) : '';
?>
<h1 class="panel_headline"><?php $view->out( $view->settings_page_title ); ?></h1>

<div id="panel" class="owa-awsScreen">

<section class="owa-awsScreen__section" data-ui="aws:credentials">
    <h2><?php $view->out( \OWA\Core\CoreAPI::t( 'Credentials' ) ); ?></h2>
    <p><span class="owa-pill<?php echo $wrong !== '' ? ' owa-pill--problem' : ''; ?>" data-ui="aws:credential-type"><?php $view->out( $type ); ?></span></p>
<?php if ( $where !== '' ): ?>
    <p><?php $view->out( sprintf( \OWA\Core\CoreAPI::t( 'OWA gets its credentials from %s. It does not store them.' ), $where ) ); ?></p>
<?php endif; ?>
<?php if ( $cred['identity'] !== '' ): ?>
    <p><?php $view->out( \OWA\Core\CoreAPI::t( 'Identity:' ) ); ?> <code data-ui="aws:identity"><?php $view->out( $cred['identity'] ); ?></code></p>
<?php endif; ?>
<?php if ( $wrong !== '' ): ?>
    <p><strong data-ui="aws:credential-problem"><?php $view->out( $wrong ); ?></strong></p>
<?php endif; ?>
</section>

<section class="owa-awsScreen__section owa-awsScreen__section--oneField" data-ui="aws:region">
    <h2><?php $view->out( \OWA\Core\CoreAPI::t( 'Default Region' ) ); ?></h2>
    <p>
    <?php if ( $region['region'] !== '' ): ?>
        <?php $view->outMarkup( \OWA\Core\CoreAPI::t( 'In use: %1$s, from %2$s.' ), '<strong>' . htmlspecialchars( $region['region'], ENT_QUOTES ) . '</strong>',
            htmlspecialchars( $tr( \OWA\Core\Aws::REGION_SOURCES[ $region['from'] ] ), ENT_QUOTES ) ); ?>
    <?php else: ?>
        <?php $view->out( \OWA\Core\CoreAPI::t( 'None set. A module with no region of its own cannot reach AWS.' ) ); ?>
    <?php endif; ?>
    </p>
    <form method="post" name="owa_aws_region">
        <?php echo \OWA\Module\Base\Classes\SettingsForm::field( 'base', 'aws_region', '', $posted ); // trusted: SettingsForm escapes what it prints ?>
        <?php echo $view->createNonceFormField( 'base.optionsAwsUpdate' );?>
        <input type="hidden" name="module" value="base">
        <p class="owa-awsScreen__actions"><button class="owa-button" type="submit" name="action" value="base.optionsAwsUpdate"><?php $view->out( \OWA\Core\CoreAPI::t( 'Save' ) ); ?></button></p>
    </form>
</section>

<section class="owa-awsScreen__section" data-ui="aws:modules">
    <h2><?php $view->out( \OWA\Core\CoreAPI::t( 'Active Modules Relying on AWS' ) ); ?></h2>
<?php if ( ! $view->modules ): ?>
    <p><?php $view->out( \OWA\Core\CoreAPI::t( 'None.' ) ); ?></p>
<?php else: ?>
    <table class="management">
        <tr><th><?php $view->out( \OWA\Core\CoreAPI::t( 'Module' ) ); ?></th><th><?php $view->out( \OWA\Core\CoreAPI::t( 'What it does' ) ); ?></th><th><?php $view->out( \OWA\Core\CoreAPI::t( 'AWS services' ) ); ?></th></tr>
    <?php foreach ( $view->modules as $m ): ?>
        <tr>
            <td><?php $view->out( $m['display_name'] ); ?></td>
            <td><?php $view->out( $m['description'] ); ?></td>
            <td><ul class="owa-pills"><?php foreach ( $m['services'] as $service ): ?><li class="owa-pill"><?php $view->out( $service ); ?></li><?php endforeach; ?></ul></td>
        </tr>
    <?php endforeach; ?>
    </table>
<?php endif; ?>
</section>

<section class="owa-awsScreen__section" data-ui="aws:s3">
    <h2><?php $view->out( \OWA\Core\CoreAPI::t( 'S3' ) ); ?></h2>
    <form method="post" name="owa_aws_bucket">
        <?php echo \OWA\Module\Base\Classes\SettingsForm::field( 'base', 'aws_s3_bucket', '', $posted ); // trusted: SettingsForm escapes what it prints ?>
        <?php echo $view->createNonceFormField( 'base.optionsAwsUpdate' );?>
        <input type="hidden" name="module" value="base">
        <p class="owa-awsScreen__actions"><button class="owa-button" type="submit" name="action" value="base.optionsAwsUpdate"><?php $view->out( \OWA\Core\CoreAPI::t( 'Save' ) ); ?></button></p>
    </form>

<?php if ( $view->bucket !== '' ): ?>
    <h3><?php $view->out( \OWA\Core\CoreAPI::t( 'Working files' ) ); ?></h3>
    <p><code>s3://<?php $view->out( $view->bucket . '/' . $view->folder ); ?></code></p>
    <p><?php $view->outMarkup( \OWA\Core\CoreAPI::t( 'The credentials need %1$s and %2$s in it:' ), '<code>s3:PutObject</code>', '<code>s3:DeleteObject</code>' ); ?></p>
    <pre data-ui="aws:policy"><?php $view->out( $view->policy ); ?></pre>

    <h3><?php $view->out( \OWA\Core\CoreAPI::t( 'Folders' ) ); ?></h3>
<?php if ( ! $view->folders ): ?>
    <p><?php $view->out( \OWA\Core\CoreAPI::t( 'None. A module that keeps files in S3 sets up its folder when it is set up.' ) ); ?></p>
<?php else: ?>
    <table class="management" data-ui="aws:folders">
        <tr><th><?php $view->out( \OWA\Core\CoreAPI::t( 'Folder' ) ); ?></th><th><?php $view->out( \OWA\Core\CoreAPI::t( 'Files' ) ); ?></th><th><?php $view->out( \OWA\Core\CoreAPI::t( 'Deleted after' ) ); ?></th><th><?php $view->out( \OWA\Core\CoreAPI::t( 'Set up' ) ); ?></th></tr>
    <?php foreach ( $view->folders as $f ): ?>
        <tr>
            <td><code><?php $view->out( $f['path'] ); ?></code></td>
            <td><?php $view->out( $f['description'] ); ?></td>
            <td><?php $view->out( sprintf( \OWA\Core\CoreAPI::tn( '%d day', '%d days', $f['days'] ), $f['days'] ) ); ?></td>
            <td><?php $view->out( sprintf( \OWA\Core\CoreAPI::t( '%s UTC' ), gmdate( 'j M Y H:i', $f['at'] ) ) ); ?></td>
        </tr>
    <?php endforeach; ?>
    </table>
<?php endif; ?>

    <h3><?php $view->out( \OWA\Core\CoreAPI::t( 'Check access' ) ); ?></h3>
    <div data-ui="aws:check">
    <?php $c = $view->check; if ( ! $c ): ?>
        <p><?php $view->out( \OWA\Core\CoreAPI::t( 'Not checked yet.' ) ); ?></p>
    <?php elseif ( $c['ok'] ): ?>
        <p><?php $view->out( sprintf( \OWA\Core\CoreAPI::t( 'Passed %1$s UTC: a file was written to %2$s and deleted.' ),
            gmdate( 'j M Y H:i', (int) $c['at'] ), 's3://' . $c['bucket'] . '/' . ( $c['folder'] ?? $view->folder ) ) ); ?></p>
    <?php else: ?>
        <p><strong><?php $view->out( sprintf( \OWA\Core\CoreAPI::t( 'Failed %s UTC:' ), gmdate( 'j M Y H:i', (int) $c['at'] ) ) ); ?></strong>
        <?php $view->out( (string) $c['error'] ); ?></p>
    <?php endif; ?>
    </div>
    <form method="post" name="owa_aws_check">
        <?php echo $view->createNonceFormField( 'base.awsCheckQueue' );?>
        <input type="hidden" name="module" value="base">
        <input type="hidden" name="action" value="base.awsCheckQueue">
        <p><?php $view->outMarkup( \OWA\Core\CoreAPI::t( 'Writes a file to the working files folder and deletes it, with the credentials the scheduler uses. The result shows here within a minute. %s checks at once.' ), '<code>cmd=aws-check</code>' ); ?></p>
        <p class="owa-awsScreen__actions"><button class="owa-button" type="submit" data-ui="aws:check-access"><?php $view->out( \OWA\Core\CoreAPI::t( 'Check access' ) ); ?></button></p>
    </form>
<?php endif; ?>
</section>
</div>
