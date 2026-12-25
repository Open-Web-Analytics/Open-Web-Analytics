<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

use OWA\Core\Aws;

/**
 * Core\Aws: the credentials, default region and SDK clients every AWS module
 * shares. The constants are read in a fresh process (tests/fixtures/aws_config_probe.php),
 * because a constant once defined cannot be undefined.
 */
final class CoreAwsTest extends TestCase
{
    private const PROBE = __DIR__ . '/fixtures/aws_config_probe.php';

    /** @return array<string, mixed> */
    private function probe(string $mode): array
    {
        $out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(self::PROBE)
            . ' ' . escapeshellarg($mode) . ' 2>/dev/null');

        foreach (explode("\n", $out) as $line) {
            if (strpos($line, 'PROBE ') === 0) {
                return json_decode(substr($line, 6), true);
            }
        }

        $this->fail("the probe printed nothing:\n" . $out);
    }

    public function testWithNoConstantTheDefaultChainIsUsed(): void
    {
        $r = $this->probe('none');

        $this->assertNull($r['shared']);
        $this->assertNull($r['module']);
        $this->assertStringContainsString('default chain', $r['shared_source']);
        $this->assertNull($r['region']);
        $this->assertSame(['region' => 'us-east-1'], $r['args'], 'no credentials: the SDK looks them up');
    }

    public function testTheEnvironmentsRegionIsTheDefault(): void
    {
        $this->assertSame('ap-south-1', $this->probe('env')['region']);
    }

    /**
     * A long-term key: no session token is shared.
     *
     * @covers-setting OWA_AWS_KEY
     * @covers-setting OWA_AWS_SECRET
     * @covers-setting base.aws_region
     */
    public function testTheSharedConstantsServeEveryModule(): void
    {
        $r = $this->probe('shared');

        $shared = ['key' => 'AKIASHAREDEXAMPLE', 'secret' => 'shared-secret'];

        $this->assertSame($shared, $r['shared']);
        $this->assertSame($shared, $r['module'], 'a module without its own constants');
        $this->assertSame($shared, $r['args']['credentials']);
        $this->assertSame('OWA_AWS_KEY and OWA_AWS_SECRET in owa-config.php', $r['module_source']);
        $this->assertSame('eu-west-3', $r['region']);
    }

    public function testAModulesOwnConstantsComeFirst(): void
    {
        $r = $this->probe('module');

        $this->assertSame(['key' => 'ASIAMODULEEXAMPLE', 'secret' => 'module-secret', 'token' => 'module-session-token'],
            $r['module'], 'its own key, secret and session token');
        $this->assertSame('OWA_PROBE_KEY, OWA_PROBE_SECRET and OWA_PROBE_TOKEN in owa-config.php', $r['module_source']);
        $this->assertSame(['key' => 'AKIASHAREDEXAMPLE', 'secret' => 'shared-secret'], $r['shared'],
            'the shared ones are unchanged');
    }

    public function testAClientIsMadeOncePerClassAndKey(): void
    {
        $args = ['region' => 'us-east-1', 'version' => '2012-11-05',
            'credentials' => ['key' => 'test', 'secret' => 'test']];

        $a = Aws::client(\Aws\Sqs\SqsClient::class, $args, 'core-aws-test');

        $this->assertSame($a, Aws::client(\Aws\Sqs\SqsClient::class, $args, 'core-aws-test'));
        $this->assertNotSame($a, Aws::client(\Aws\Sqs\SqsClient::class, $args, 'core-aws-test-other'));
    }

    public function testATestHandlerGetsAFreshClientWithDummyCredentials(): void
    {
        $args = ['region' => 'us-east-1', 'version' => '2012-11-05', 'handler' => new \Aws\MockHandler()];

        $a = Aws::client(\Aws\Sqs\SqsClient::class, $args, 'core-aws-test');
        $b = Aws::client(\Aws\Sqs\SqsClient::class, $args, 'core-aws-test');

        $this->assertNotSame($a, $b);
        $this->assertSame('test', $a->getCredentials()->wait()->getAccessKeyId());
    }

    public function testTheAccountIsReadFromTheCredentials(): void
    {
        $with = Aws::client(\Aws\Sqs\SqsClient::class, ['region' => 'us-east-1', 'version' => '2012-11-05',
            'credentials' => new \Aws\Credentials\Credentials('k', 's', null, null, '123456789012')], 'core-aws-account');

        $this->assertSame('123456789012', Aws::accountId($with));

        $without = Aws::client(\Aws\Sqs\SqsClient::class, ['region' => 'us-east-1', 'version' => '2012-11-05',
            'credentials' => ['key' => 'k', 'secret' => 's']], 'core-aws-no-account');

        $this->assertNull(Aws::accountId($without));
    }
}
