<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/CapturesLog.php';

use Aws\CommandInterface;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use GuzzleHttp\Psr7\Response;
use OWA\Core\Aws;
use OWA\Core\AwsWorkingArea;
use OWA\Core\CoreAPI;

/**
 * Setting up the S3 working area (Core\AwsWorkingArea) against a scripted S3:
 * the bucket created when none exists, set on the AWS page, and a lifecycle
 * rule per declared folder, with every other rule on the bucket kept.
 */
final class AwsWorkingAreaTest extends TestCase
{
    use CapturesLog;

    private const SETTINGS = ['aws_region', 'aws_s3_bucket', 'aws_s3_prefix', 'aws_s3_setup'];

    /** A folder the test declares, beside Base's. */
    private const PROBE = 'zzworkingarea';

    /** @var array<string, mixed> */
    private array $was = [];

    /** @var array<string, mixed>|null */
    private $folders_was = null;

    /** @var list<array{0: string, 1: array<string, mixed>}> each request: operation, its arguments */
    private array $sent = [];

    protected function setUp(): void
    {
        foreach (self::SETTINGS as $name) {
            $this->was[$name] = CoreAPI::getSetting('base', $name);
        }

        CoreAPI::setSetting('base', 'aws_region', 'eu-west-1');
        CoreAPI::setSetting('base', 'aws_s3_bucket', '');
        CoreAPI::setSetting('base', 'aws_s3_prefix', 'owa/');

        $s = CoreAPI::serviceSingleton();
        $this->folders_was = $s->getMap('s3_folders');
        $s->setMapValue('s3_folders', self::PROBE, ['expire_days' => 3, 'description' => 'Probe files.']);
    }

    protected function tearDown(): void
    {
        AwsWorkingArea::$handler = null;

        $s = CoreAPI::serviceSingleton();
        $s->setMap('s3_folders', is_array($this->folders_was) ? $this->folders_was : []);

        if (owa_test_db_available()) {
            foreach ($this->was as $name => $value) {
                CoreAPI::persistSetting('base', $name, $value);
            }

            CoreAPI::configSingleton()->save();
        }

        foreach ($this->was as $name => $value) {
            CoreAPI::setSetting('base', $name, $value);
        }
    }

    public function testEachModuleDeclaresItsFolderAndHowLongItsFilesAreKept(): void
    {
        $folders = Aws::s3Folders();

        $this->assertSame(1, $folders['base']['expire_days'] ?? null, 'Base\'s, from modules/Base/config/s3_folder.php');

        $redshift = include __DIR__ . '/../modules/Redshift/config/s3_folder.php';

        $this->assertSame(1, $redshift['expire_days'], 'Redshift\'s load files are kept a day');
        $this->assertNotSame('', $redshift['description']);
    }

    public function testAModuleUsesTheSharedBucketUnlessItNamesItsOwn(): void
    {
        CoreAPI::setSetting('base', 'aws_s3_bucket', 'owa-shared-bucket');

        $this->assertSame('owa-shared-bucket', Aws::s3Bucket());
        $this->assertSame('owa-shared-bucket', Aws::s3Bucket('redshift'));

        CoreAPI::configSingleton()->registerField(self::PROBE, 's3_bucket', ['storable' => true, 'default' => '']);

        try {
            CoreAPI::setSetting(self::PROBE, 's3_bucket', 'owa-probe-own');

            $this->assertSame('owa-probe-own', Aws::s3Bucket(self::PROBE));

            CoreAPI::setSetting(self::PROBE, 's3_bucket', '');

            $this->assertSame('owa-shared-bucket', Aws::s3Bucket(self::PROBE), 'naming none, the shared one');
        } finally {
            $this->forgetProbeSetting();
        }
    }

    public function testABucketNameFollowsS3sRules(): void
    {
        $this->assertSame('', AwsWorkingArea::nameProblem('owa-0123456789abcdef'));
        $this->assertMatchesRegularExpression('/^owa-[0-9a-f]{16}$/', AwsWorkingArea::newBucketName());

        foreach (['ab', 'Owa-Bucket', '-owa', 'owa..x', '192.168.1.1', str_repeat('a', 64)] as $bad) {
            $this->assertNotSame('', AwsWorkingArea::nameProblem($bad), $bad);
        }
    }

    public function testOnlyOwasRulesAreReplacedAndEveryOtherIsKept(): void
    {
        $admin = ['ID' => 'admin-logs', 'Status' => 'Enabled', 'Filter' => ['Prefix' => 'logs/'], 'Expiration' => ['Days' => 30]];
        $old   = ['ID' => AwsWorkingArea::ruleId(self::PROBE), 'Status' => 'Enabled', 'Filter' => ['Prefix' => 'owa/' . self::PROBE . '/'], 'Expiration' => ['Days' => 9]];
        $other = ['ID' => 'owa:owa/gone/', 'Status' => 'Enabled', 'Filter' => ['Prefix' => 'owa/gone/'], 'Expiration' => ['Days' => 1]];

        CoreAPI::setSetting('base', 'aws_s3_bucket', 'owa-bucket');

        $merged = AwsWorkingArea::merge([$admin, $old, $other], AwsWorkingArea::rulesFor('owa-bucket'));
        $ids    = array_column($merged, 'ID');

        $this->assertSame([$admin, $other], array_slice($merged, 0, 2), 'kept as they were, in their place');
        $this->assertContains(AwsWorkingArea::ruleId(self::PROBE), $ids);
        $this->assertContains(AwsWorkingArea::ruleId('base'), $ids);
        $this->assertSame(1, count(array_keys($ids, AwsWorkingArea::ruleId(self::PROBE), true)), 'replaced, not added twice');

        $probe = array_values(array_filter($merged, fn ($r) => $r['ID'] === AwsWorkingArea::ruleId(self::PROBE)))[0];

        $this->assertSame(['Prefix' => 'owa/' . self::PROBE . '/'], $probe['Filter']);
        $this->assertSame(['Days' => 3], $probe['Expiration']);
        $this->assertSame(['DaysAfterInitiation' => 1], $probe['AbortIncompleteMultipartUpload']);
    }

    /**
     * @covers-setting base.aws_s3_setup
     */
    public function testANewBucketIsCreatedSetOnTheAwsPageAndGivenTheRules(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('The bucket and the outcome are saved in the database.');
        }

        $this->script([
            fn (CommandInterface $c) => self::refused($c, 'NotFound', 404),
            new Result([]),
            fn (CommandInterface $c) => self::refused($c, 'NoSuchLifecycleConfiguration', 404),
            new Result([]),
        ]);

        $result = AwsWorkingArea::setUp('eu-west-1', 'owa-0123456789abcdef');

        $this->assertTrue($result['ok'], $result['error']);
        $this->assertTrue($result['created']);
        $this->assertSame(['HeadBucket', 'CreateBucket', 'GetBucketLifecycleConfiguration', 'PutBucketLifecycleConfiguration'], array_column($this->sent, 0));
        $this->assertSame(['LocationConstraint' => 'eu-west-1'], $this->sent[1][1]['CreateBucketConfiguration']);
        $this->assertSame('owa-0123456789abcdef', Aws::s3Bucket(), 'set on the AWS page');

        $put = array_column($this->sent[3][1]['LifecycleConfiguration']['Rules'], 'ID');

        $this->assertContains(AwsWorkingArea::ruleId(self::PROBE), $put);
        $this->assertContains(AwsWorkingArea::ruleId('base'), $put);

        $saved = CoreAPI::getSetting('base', 'aws_s3_setup');

        $this->assertTrue($saved['ok']);
        $this->assertSame('owa-0123456789abcdef', $saved['bucket']);
    }

    public function testInUsEast1ABucketIsCreatedWithNoLocation(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('The bucket and the outcome are saved in the database.');
        }

        $this->script([
            fn (CommandInterface $c) => self::refused($c, 'NotFound', 404),
            new Result([]),
            new Result(['Rules' => []]),
            new Result([]),
        ]);

        $this->assertTrue(AwsWorkingArea::setUp('us-east-1', 'owa-0123456789abcdef')['ok']);
        $this->assertArrayNotHasKey('CreateBucketConfiguration', $this->sent[1][1]);
    }

    public function testRulesAlreadyInPlaceAreNotWrittenAgain(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('The outcome is saved in the database.');
        }

        CoreAPI::setSetting('base', 'aws_s3_bucket', 'owa-existing');

        $this->script([new Result([]), new Result(['Rules' => AwsWorkingArea::rulesFor('owa-existing')])]);

        $result = AwsWorkingArea::setUp('eu-west-1');

        $this->assertTrue($result['ok'], $result['error']);
        $this->assertFalse($result['created']);
        $this->assertSame(['HeadBucket', 'GetBucketLifecycleConfiguration'], array_column($this->sent, 0), 'nothing to change');
    }

    public function testABucketOfAnotherAccountIsRefusedAndNothingIsCreated(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('The outcome is saved in the database.');
        }

        $this->script([fn (CommandInterface $c) => self::refused($c, 'Forbidden', 403)]);

        $result = AwsWorkingArea::setUp('eu-west-1', 'owa-someone-elses');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('Bucket owa-someone-elses may belong to another account', $result['error']);
        $this->assertSame(['HeadBucket'], array_column($this->sent, 0));
        $this->assertSame('', Aws::s3Bucket(), 'not set on the AWS page');
        $this->assertFalse(CoreAPI::getSetting('base', 'aws_s3_setup')['ok']);
    }

    public function testTheSetupPolicyGrantsOnlyWhatSetupDoes(): void
    {
        $policy = json_decode(AwsWorkingArea::setupPolicy('owa-0123456789abcdef'), true);
        $actions = array_merge(...array_column($policy['Statement'], 'Action'));

        $this->assertSame(['s3:CreateBucket', 's3:ListBucket', 's3:GetLifecycleConfiguration', 's3:PutLifecycleConfiguration'], $actions);
        $this->assertSame(['arn:aws:s3:::owa-0123456789abcdef'], array_values(array_unique(array_column($policy['Statement'], 'Resource'))));
        $this->assertStringNotContainsString('iam:', AwsWorkingArea::setupPolicy('x'));
    }

    public function testTheCommandsDryRunSaysWhatItWouldDoAndTheSetupPolicy(): void
    {
        CoreAPI::setSetting('base', 'aws_s3_bucket', 'owa-existing');

        $cli = $this->command(['dry-run' => true]);

        $out = $this->outputDuring(fn () => $cli->action());

        $this->assertStringContainsString('Bucket owa-existing (the AWS page\'s), set on the AWS page.', $out);
        $this->assertStringContainsString('Rule owa:owa/' . self::PROBE . '/: files under owa/' . self::PROBE . '/ are deleted after 3 days.', $out);
        $this->assertStringContainsString('Lifecycle rules not named owa: are kept as they are.', $out);
        $this->assertStringContainsString('s3:PutLifecycleConfiguration', $out);
        $this->assertSame([], $this->sent, 'nothing asked of S3');
    }

    public function testTheCommandRefusesABadBucketName(): void
    {
        $cli = $this->command(['bucket' => 'Not_A_Bucket']);

        $this->outputDuring(fn () => $cli->action());

        $this->assertSame('failed', $cli->getCliOutcome()['outcome']);
        $this->assertStringContainsString('bucket=Not_A_Bucket', (string) $cli->getCliOutcome()['message']);
        $this->assertSame([], $this->sent);
    }

    // ---- helpers ------------------------------------------------------------

    /** The command, built as a CLI request: its constructor refuses any other. */
    private function command(array $params): \OWA\Module\Base\Controller\AwsSetupStorageCli
    {
        $type = CoreAPI::getSetting('base', 'request_type');

        CoreAPI::setSetting('base', 'request_type', 'cli');

        try {
            return new \OWA\Module\Base\Controller\AwsSetupStorageCli($params);
        } finally {
            CoreAPI::setSetting('base', 'request_type', $type);
        }
    }

    /** @param list<Result|callable> $answers */
    private function script(array $answers): void
    {
        $mock = new MockHandler();

        foreach ($answers as $answer) {
            $mock->append(function (CommandInterface $command) use ($answer) {
                $this->sent[] = [$command->getName(), $command->toArray()];

                return is_callable($answer) ? $answer($command) : $answer;
            });
        }

        AwsWorkingArea::$handler = $mock;
    }

    private static function refused(CommandInterface $command, string $code, int $status): AwsException
    {
        return new AwsException("$code refused", $command, [
            'code'     => $code,
            'message'  => "$code refused",
            'response' => new Response($status),
        ]);
    }

    private function forgetProbeSetting(): void
    {
        $settings = CoreAPI::configSingleton();
        $registry = new ReflectionProperty($settings, 'registry');
        $declared = $registry->getValue($settings);

        unset($declared[self::PROBE . '|s3_bucket']);

        $registry->setValue($settings, $declared);
    }
}
