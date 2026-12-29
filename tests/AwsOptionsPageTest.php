<?php

use PHPUnit\Framework\TestCase;

/**
 * The AWS page: the credentials in use and whose they are, the default region
 * and where it comes from, the active modules that use AWS, and S3 (the
 * bucket, the folders modules have set up, and the last Check access).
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
            'credentials'         => [ 'kind' => 'ec2', 'arg' => '', 'identity' => 'arn:aws:sts::123456789012:assumed-role/owa-example/i-0123', 'problem' => '', 'detail' => '' ],
            'region'              => [ 'region' => 'us-east-1', 'from' => 'saved' ],
            'modules'             => [],
            'bucket'              => 'owa-example-bucket',
            'folder'              => 'owa/',
            'policy'              => '{"Resource": "arn:aws:s3:::owa-example-bucket/owa/*"}',
            'check'               => null,
            'folders'             => [],
            'settings_page_title' => 'AWS',
        ], $overrides );

        foreach ( $data as $key => $value ) {
            $template->set( $key, $value );
        }

        return (string) $template->fetch();
    }

    public function testThePageHasFourSectionsAndAwsOnceAsItsHeading(): void {

        $html = $this->render();

        preg_match_all( '#<h2>([^<]+)</h2>#', $html, $m );

        $this->assertSame( [ 'Credentials', 'Default Region', 'Active Modules Relying on AWS', 'S3' ], $m[1] );
        $this->assertSame( 1, substr_count( $html, '>AWS<' ), 'the page heading only' );
        $this->assertStringNotContainsString( '<legend>', $html );
    }

    public function testEachSettingIsSavedFromItsOwnSection(): void {

        $html = $this->render();

        foreach ( [ 'aws:region' => 'aws_region', 'aws:s3' => 'aws_s3_bucket' ] as $section => $name ) {
            $this->assertMatchesRegularExpression( '#data-ui="' . $section . '".*?config\[base\.' . $name . '\].*?value="base\.optionsAwsUpdate"#s', $html );
        }

        $this->assertStringNotContainsString( 'aws_s3_prefix', $html );
        $this->assertStringNotContainsString( 'awsSetupStorageQueue', $html, 'no Set up on this page' );
    }

    public function testCredentialsSayTheirKindWhereTheyComeFromAndWhoseTheyAre(): void {

        $html = $this->render();

        $this->assertMatchesRegularExpression( '#data-ui="aws:credential-type">EC2 instance role<#', $html );
        $this->assertStringContainsString( 'from the IAM role of the EC2 instance OWA runs on. It does not store them.', $html );
        $this->assertStringContainsString( 'arn:aws:sts::123456789012:assumed-role/owa-example/i-0123', $html );

        $profile = $this->render( [ 'credentials' => [ 'kind' => 'profile', 'arg' => 'analytics', 'identity' => 'arn:aws:iam::1:user/x', 'problem' => '', 'detail' => '' ] ] );

        $this->assertStringContainsString( '>AWS profile<', $profile );
        $this->assertStringContainsString( 'the analytics profile in ~/.aws', $profile );
    }

    public function testCredentialsAwsRefusesOrNoneFoundAreShownAsAProblem(): void {

        $refused = $this->render( [ 'credentials' => [ 'kind' => 'env', 'arg' => '', 'identity' => '', 'problem' => 'refused', 'detail' => 'The security token included in the request is invalid <b>' ] ] );

        $this->assertStringContainsString( 'owa-pill owa-pill--problem', $refused );
        $this->assertStringContainsString( 'AWS did not accept them: The security token included in the request is invalid', $refused );
        $this->assertStringNotContainsString( '<b>', $refused, 'what AWS said is escaped' );

        $none = $this->render( [ 'credentials' => [ 'kind' => 'none', 'arg' => '', 'identity' => '', 'problem' => 'none', 'detail' => '' ] ] );

        $this->assertStringContainsString( '>None<', $none );
        $this->assertStringContainsString( 'No credentials found.', $none );
        $this->assertStringNotContainsString( 'OWA gets its credentials from', $none );
    }

    public function testTheRegionSaysWhereItComesFromOrThatNoneIsSet(): void {

        $this->assertStringContainsString( 'In use: <strong>us-east-1</strong>, from this page.', $this->render() );
        $this->assertStringContainsString( 'from AWS_REGION in the environment.', $this->render( [ 'region' => [ 'region' => 'eu-west-1', 'from' => 'AWS_REGION' ] ] ) );
        $this->assertStringContainsString( 'None set.', $this->render( [ 'region' => [ 'region' => '', 'from' => '' ] ] ) );
    }

    public function testItListsTheActiveModulesThatUseAwsAndTheirServices(): void {

        $html = $this->render( [ 'modules' => [ 'redshift' => [ 'display_name' => 'Amazon Redshift Reporting Store',
            'description' => 'Keeps a Property\'s reports in Amazon Redshift.', 'services' => [ 'Redshift Serverless', 'S3' ] ] ] ] );

        $this->assertStringContainsString( 'Amazon Redshift Reporting Store', $html );
        $this->assertStringContainsString( '<li class="owa-pill">Redshift Serverless</li>', $html );
        $this->assertStringContainsString( '<li class="owa-pill">S3</li>', $html );
        $this->assertMatchesRegularExpression( '#data-ui="aws:modules">\s*<h2>[^<]+</h2>\s*<p>None\.</p>#', $this->render() );
    }

    public function testWithABucketItShowsTheWorkingFilesTheirPolicyAndCheckAccess(): void {

        $html = $this->render();

        $this->assertStringContainsString( 's3://owa-example-bucket/owa/', $html );
        $this->assertStringContainsString( 'arn:aws:s3:::owa-example-bucket/owa/*', $html );
        $this->assertStringContainsString( 'value="base.awsCheckQueue"', $html );
    }

    public function testWithoutABucketThereIsNoWorkingAreaFoldersOrCheck(): void {

        $html = $this->render( [ 'bucket' => '' ] );

        $this->assertStringContainsString( 'config[base.aws_s3_bucket]', $html );

        foreach ( [ 'Working files', 'aws:folders', 'base.awsCheckQueue', 'aws:policy' ] as $absent ) {
            $this->assertStringNotContainsString( $absent, $html );
        }
    }

    public function testItShowsTheLastCheck(): void {

        $this->assertStringContainsString( 'Not checked yet.', $this->render() );

        $this->assertStringContainsString( 'a file was written to s3://owa-example-bucket/owa/ and deleted.',
            $this->render( [ 'check' => [ 'ok' => true, 'at' => 1700000000, 'error' => null,
                'bucket' => 'owa-example-bucket', 'folder' => 'owa/', 'region' => 'us-east-1' ] ] ) );

        $failed = $this->render( [ 'check' => [ 'ok' => false, 'at' => 1700000000, 'bucket' => 'owa-example-bucket',
            'folder' => 'owa/', 'region' => 'us-east-1', 'error' => 'Access denied: the credentials need s3:PutObject <b>' ] ] );

        $this->assertStringContainsString( 'the credentials need s3:PutObject', $failed );
        $this->assertStringNotContainsString( '<b>', $failed, 'an AWS error is escaped' );
    }

    public function testItListsOnlyTheFoldersModulesHaveSetUp(): void {

        $html = $this->render( [ 'folders' => [ [ 'module' => 'redshift', 'path' => 's3://owa-example-bucket/owa/redshift/', 'days' => 1,
            'description' => 'Each day\'s rows, written for COPY.', 'at' => 1700000000 ] ] ] );

        $this->assertStringContainsString( 's3://owa-example-bucket/owa/redshift/', $html );
        $this->assertStringContainsString( '1 day', $html );
        $this->assertStringContainsString( '14 Nov 2023 22:13 UTC', $html );
        $this->assertStringContainsString( 'None. A module that keeps files in S3 sets up its folder when it is set up.', $this->render() );
    }

    public function testAFolderIsListedOnlyWhenItsModuleSetItUpInTheBucketItUsesNow(): void {

        $was     = [ \OWA\Core\CoreAPI::getSetting( 'base', 'aws_s3_setup' ), \OWA\Core\CoreAPI::getSetting( 'base', 'aws_s3_bucket' ) ];
        $s       = \OWA\Core\CoreAPI::serviceSingleton();
        $folders = $s->getMap( 's3_folders' );

        try {
            $s->setMapValue( 's3_folders', 'zzpageprobe', [ 'expire_days' => 2, 'description' => 'Probe files.' ] );
            $s->setMapValue( 's3_folders', 'zzpagenotsetup', [ 'expire_days' => 2, 'description' => 'Never set up.' ] );
            \OWA\Core\CoreAPI::setSetting( 'base', 'aws_s3_bucket', 'owa-example-bucket' );
            \OWA\Core\CoreAPI::setSetting( 'base', 'aws_s3_setup', [ 'zzpageprobe' => [ 'ok' => true, 'bucket' => 'owa-example-bucket',
                'rule' => \OWA\Core\AwsWorkingArea::ruleId( 'zzpageprobe' ), 'created' => false, 'error' => '', 'at' => 1700000000 ] ] );

            $listed = array_column( \OWA\Module\Base\Controller\OptionsAws::folders(), 'path', 'module' );

            $this->assertSame( [ 'zzpageprobe' => 's3://owa-example-bucket/owa/zzpageprobe/' ], $listed, 'declared but not set up: not listed' );

            \OWA\Core\CoreAPI::setSetting( 'base', 'aws_s3_bucket', 'owa-another-bucket' );

            $this->assertSame( [], \OWA\Module\Base\Controller\OptionsAws::folders(), 'the bucket changed since' );
        } finally {
            $s->setMap( 's3_folders', is_array( $folders ) ? $folders : [] );
            \OWA\Core\CoreAPI::setSetting( 'base', 'aws_s3_setup', $was[0] );
            \OWA\Core\CoreAPI::setSetting( 'base', 'aws_s3_bucket', $was[1] );
        }
    }
}
