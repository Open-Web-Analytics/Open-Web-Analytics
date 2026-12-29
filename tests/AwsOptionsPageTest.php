<?php

use PHPUnit\Framework\TestCase;

/**
 * The AWS page renders its fields, where credentials come from, the policy
 * the working area needs, and the last Check access.
 *
 * Asserted on the render, as MaxmindOptionsPageTest explains: a template that
 * fails renders as nothing.
 */
final class AwsOptionsPageTest extends TestCase {

    public static function setUpBeforeClass(): void {

        require_once __DIR__ . '/bootstrap_owa.php';
    }

    private function render( array $overrides = [] ): string {

        $template = new \OWA\Core\Template( 'base' );
        $template->setTemplateFile( 'base', 'options_aws.php' );

        $data = array_merge( [
            'settings_fieldsets'  => owa_test_page_fieldsets( 'base.optionsAws', \OWA\Module\Base\Module::class ),
            'credential_source'   => \OWA\Core\Aws::credentialSource(),
            'bucket'              => 'owa-example-bucket',
            'prefix'              => 'owa/',
            'policy'              => '{"Resource": "arn:aws:s3:::owa-example-bucket/owa/*"}',
            'check'               => null,
            'folders'             => [],
            'setup'               => null,
            'settings_page_title' => 'AWS',
        ], $overrides );

        foreach ( $data as $key => $value ) {
            $template->set( $key, $value );
        }

        return (string) $template->fetch();
    }

    public function testThePageHasTheRegionBucketAndPrefixFields(): void {

        $html = $this->render();

        $this->assertStringContainsString( 'class="panel_headline">AWS<', $html );

        foreach ( [ 'aws_region', 'aws_s3_bucket', 'aws_s3_prefix' ] as $name ) {
            $this->assertStringContainsString( "config[base.$name]", $html );
        }

        $this->assertStringContainsString( 'value="base.optionsAwsUpdate"', $html );
    }

    public function testItSaysWhereCredentialsComeFromAndWhatTheyNeed(): void {

        $html = $this->render();

        $this->assertStringContainsString( 'never stored', $html );
        $this->assertStringContainsString( 's3://owa-example-bucket/owa/', $html );
        $this->assertStringContainsString( 'arn:aws:s3:::owa-example-bucket/owa/*', $html );
        $this->assertStringContainsString( 'value="base.awsCheckQueue"', $html );
    }

    public function testWithoutABucketThereIsNothingToCheck(): void {

        $html = $this->render( [ 'bucket' => '' ] );

        $this->assertStringContainsString( 'no bucket is set', $html );
        $this->assertStringNotContainsString( 'base.awsCheckQueue', $html );
    }

    public function testItShowsTheLastCheck(): void {

        $this->assertStringContainsString( 'Not checked yet.', $this->render() );

        $this->assertStringContainsString( 'Files could be written and deleted in s3://owa-example-bucket/owa/',
            $this->render( [ 'check' => [ 'ok' => true, 'at' => 1700000000, 'error' => null,
                'bucket' => 'owa-example-bucket', 'prefix' => 'owa/', 'region' => 'us-east-1' ] ] ) );

        $failed = $this->render( [ 'check' => [ 'ok' => false, 'at' => 1700000000, 'bucket' => 'owa-example-bucket',
            'prefix' => 'owa/', 'region' => 'us-east-1', 'error' => 'Access denied: the credentials need s3:PutObject <b>' ] ] );

        $this->assertStringContainsString( 'the credentials need s3:PutObject', $failed );
        $this->assertStringNotContainsString( '<b>', $failed, 'an AWS error is escaped' );
    }

    public function testItListsEachModulesFolderAndWhetherItsRuleIsSetUp(): void {

        $html = $this->render( [ 'folders' => [
            [ 'module' => 'redshift', 'path' => 's3://owa-example-bucket/owa/redshift/', 'days' => 1,
              'description' => 'Each day\'s rows, written for COPY.', 'rule' => true ],
            [ 'module' => 'probe', 'path' => 's3://owa-example-bucket/owa/probe/', 'days' => 30,
              'description' => 'Probe files.', 'rule' => false ],
        ] ] );

        $this->assertStringContainsString( 's3://owa-example-bucket/owa/redshift/', $html );
        $this->assertStringContainsString( '1 day', $html );
        $this->assertStringContainsString( '30 days', $html );
        $this->assertStringContainsString( 'Not set up', $html );
        $this->assertStringContainsString( 'No active module keeps files', $this->render( [ 'folders' => [] ] ) );
    }

    public function testSetUpIsQueuedFromThePageAndItsOutcomeShown(): void {

        $html = $this->render( [ 'bucket' => '' ] );

        $this->assertStringContainsString( 'Set up creates one.', $html );
        $this->assertStringContainsString( 'value="base.awsSetupStorageQueue"', $html, 'offered with no bucket too' );
        $this->assertStringContainsString( 'Not set up yet.', $html );

        $this->assertStringContainsString( 'bucket owa-0123456789abcdef (created)', $this->render( [ 'setup' => [
            'ok' => true, 'at' => 1700000000, 'bucket' => 'owa-0123456789abcdef', 'created' => true, 'rules' => [], 'error' => '' ] ] ) );

        $failed = $this->render( [ 'setup' => [ 'ok' => false, 'at' => 1700000000, 'bucket' => 'x', 'created' => false,
            'rules' => [], 'error' => 'S3 refused it <i>' ] ] );

        $this->assertStringContainsString( 'S3 refused it', $failed );
        $this->assertStringNotContainsString( '<i>', $failed, 'an AWS error is escaped' );
    }

    public function testAFolderIsSetUpOnlyWhenTheLastSetupWroteItsRuleInItsBucket(): void {

        $was = [ \OWA\Core\CoreAPI::getSetting( 'base', 'aws_s3_setup' ), \OWA\Core\CoreAPI::getSetting( 'base', 'aws_s3_bucket' ) ];

        try {
            \OWA\Core\CoreAPI::setSetting( 'base', 'aws_s3_bucket', 'owa-example-bucket' );
            \OWA\Core\CoreAPI::setSetting( 'base', 'aws_s3_setup', [ 'ok' => true, 'bucket' => 'owa-example-bucket',
                'rules' => [ \OWA\Core\AwsWorkingArea::ruleId( 'base' ) ] ] );

            $base = array_values( array_filter( \OWA\Module\Base\Controller\OptionsAws::folders(), fn ( $f ) => $f['module'] === 'base' ) )[0];

            $this->assertTrue( $base['rule'] );
            $this->assertSame( 's3://owa-example-bucket/owa/base/', $base['path'] );

            \OWA\Core\CoreAPI::setSetting( 'base', 'aws_s3_bucket', 'owa-another-bucket' );

            $base = array_values( array_filter( \OWA\Module\Base\Controller\OptionsAws::folders(), fn ( $f ) => $f['module'] === 'base' ) )[0];

            $this->assertFalse( $base['rule'], 'the bucket changed since' );
        } finally {
            \OWA\Core\CoreAPI::setSetting( 'base', 'aws_s3_setup', $was[0] );
            \OWA\Core\CoreAPI::setSetting( 'base', 'aws_s3_bucket', $was[1] );
        }
    }
}
