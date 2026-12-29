<?php

use Aws\Credentials\CredentialSources;
use Aws\Credentials\Credentials;
use OWA\Core\Aws;
use OWA\Core\CoreAPI;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

/**
 * What the AWS page says about the credentials OWA uses now and the default
 * region (Aws::credentialsInUse(), Aws::defaultRegionSource()), with the
 * credential chain and STS scripted.
 */
final class AwsCredentialsTest extends TestCase
{
    private string $region_was = '';

    /** @var array<string, string|false> */
    private array $env_was = [];

    protected function setUp(): void
    {
        if (defined('OWA_AWS_KEY') || defined('OWA_AWS_REGION')) {
            $this->markTestSkipped('owa-config.php sets AWS constants, which win over everything here.');
        }

        $this->region_was = (string) CoreAPI::getSetting('base', 'aws_region');

        foreach (['AWS_REGION', 'AWS_DEFAULT_REGION', 'AWS_PROFILE'] as $name) {
            $this->env_was[$name] = getenv($name);
            putenv($name);
        }
    }

    protected function tearDown(): void
    {
        Aws::$chain  = null;
        Aws::$whoami = null;

        CoreAPI::setSetting('base', 'aws_region', $this->region_was);

        foreach ($this->env_was as $name => $value) {
            putenv($value === false ? $name : "$name=$value");
        }
    }

    public function testTheInstanceRoleIsNamedWithTheIdentityItBelongsTo(): void
    {
        Aws::$chain  = fn () => new Credentials('AKIDEXAMPLE', 'secret', 'token', null, null, CredentialSources::IMDS);
        Aws::$whoami = fn ($c) => 'arn:aws:sts::123456789012:assumed-role/owa-example/i-0123';

        $this->assertSame(['kind' => 'ec2', 'arg' => '', 'identity' => 'arn:aws:sts::123456789012:assumed-role/owa-example/i-0123',
            'problem' => '', 'detail' => ''], Aws::credentialsInUse());
    }

    public function testCredentialsAwsRefusesAreAProblemWithWhatAwsSaid(): void
    {
        Aws::$chain  = fn () => new Credentials('AKIDEXAMPLE', 'secret', null, null, null, CredentialSources::ENVIRONMENT);
        Aws::$whoami = function ($c) {
            throw new \RuntimeException("The security token included in the request is invalid.\nmore detail");
        };

        $in = Aws::credentialsInUse();

        $this->assertSame('env', $in['kind']);
        $this->assertSame('refused', $in['problem']);
        $this->assertSame('The security token included in the request is invalid.', $in['detail'], 'its first line');
        $this->assertSame('', $in['identity']);
    }

    public function testNoCredentialsAnywhereSaysSo(): void
    {
        Aws::$chain = function () {
            throw new \RuntimeException('Error retrieving credentials from the instance profile metadata service.');
        };
        Aws::$whoami = fn ($c) => $this->fail('STS is not asked without credentials');

        $in = Aws::credentialsInUse();

        $this->assertSame(['none', 'none'], [$in['kind'], $in['problem']]);
    }

    public function testEachSourceTheSdkNamesHasAKindAndWording(): void
    {
        putenv('AWS_PROFILE=analytics');

        $this->assertSame(['env', ''], Aws::sourceKind(CredentialSources::ENVIRONMENT));
        $this->assertSame(['ecs', ''], Aws::sourceKind(CredentialSources::ECS));
        $this->assertSame(['web_identity', ''], Aws::sourceKind(CredentialSources::ENVIRONMENT_STS_WEB_ID_TOKEN));
        $this->assertSame(['profile', 'analytics'], Aws::sourceKind(CredentialSources::PROFILE_SSO));
        $this->assertSame(['assumed_role', 'analytics'], Aws::sourceKind(CredentialSources::STS_ASSUME_ROLE));
        $this->assertSame(['sdk', 'something_new'], Aws::sourceKind('something_new'));

        foreach (array_keys(Aws::CREDENTIAL_TYPES) as $kind) {
            if ($kind !== 'none') {
                $this->assertArrayHasKey($kind, Aws::CREDENTIAL_SOURCES, "$kind says where they come from");
            }
        }
    }

    public function testTheDefaultRegionSaysWhereItComesFrom(): void
    {
        CoreAPI::setSetting('base', 'aws_region', '');

        $this->assertSame(['region' => '', 'from' => ''], Aws::defaultRegionSource(), 'none set');

        putenv('AWS_DEFAULT_REGION=eu-west-2');

        $this->assertSame(['region' => 'eu-west-2', 'from' => 'AWS_DEFAULT_REGION'], Aws::defaultRegionSource());

        putenv('AWS_REGION=eu-west-1');

        $this->assertSame(['region' => 'eu-west-1', 'from' => 'AWS_REGION'], Aws::defaultRegionSource());

        CoreAPI::setSetting('base', 'aws_region', 'us-west-2');

        $this->assertSame(['region' => 'us-west-2', 'from' => 'saved'], Aws::defaultRegionSource(), 'the page wins over the environment');
        $this->assertSame('us-west-2', Aws::defaultRegion(), 'the region modules use');

        foreach (['config', 'saved', 'AWS_REGION', 'AWS_DEFAULT_REGION'] as $from) {
            $this->assertArrayHasKey($from, Aws::REGION_SOURCES);
        }
    }
}
