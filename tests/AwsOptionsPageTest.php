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
}
