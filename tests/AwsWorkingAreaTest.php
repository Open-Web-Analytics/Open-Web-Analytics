<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

use Aws\CommandInterface;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use GuzzleHttp\Psr7\Response;
use OWA\Core\Aws;
use OWA\Core\AwsWorkingArea;
use OWA\Core\CoreAPI;

/**
 * A module setting up its folder in the S3 working area (Core\AwsWorkingArea)
 * against a scripted S3: the bucket created when none exists, set on the AWS
 * page, and the module's lifecycle rule, with every other rule on the bucket
 * kept; and what each module declares (config/aws.php).
 */
final class AwsWorkingAreaTest extends TestCase
{

    private const SETTINGS = ['aws_region', 'aws_s3_bucket', 'aws_s3_setup'];

    /** A module folder the test declares. */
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

    public function testEachModuleThatUsesAwsSaysWhatItUses(): void
    {
        $redshift = include __DIR__ . '/../modules/Redshift/config/aws.php';
        $sqs      = include __DIR__ . '/../modules/Sqs/config/aws.php';

        $this->assertContains('S3', $redshift['services']);
        $this->assertSame(1, $redshift['s3_folder']['expire_days'], 'Redshift\'s load files are kept a day');
        $this->assertNotSame('', $redshift['s3_folder']['description']);
        $this->assertSame(['SQS'], $sqs['services']);
        $this->assertArrayNotHasKey('s3_folder', $sqs, 'Sqs keeps no files in S3');
        $this->assertArrayNotHasKey('base', Aws::s3Folders(), 'Base keeps none either');
        $this->assertArrayNotHasKey('base', Aws::modules());
    }

    public function testAnActiveModulesDeclarationIsRegistered(): void
    {
        $module = new class extends \OWA\Core\Module {
            public function __construct()
            {
            }

            public function registerFrom(string $path, string $name): void
            {
                $this->path         = $path;
                $this->name         = $name;
                $this->display_name = 'Probe Module';
                $this->description  = 'Probes things.';
                $this->registerAws();
            }
        };

        $dir = sys_get_temp_dir() . '/owa-aws-decl-' . bin2hex(random_bytes(4)) . '/';
        mkdir($dir . 'config', 0775, true);
        file_put_contents($dir . 'config/aws.php', "<?php return ['services' => ['S3'], 's3_folder' => ['expire_days' => 2, 'description' => 'Probe files.']];");

        $s       = CoreAPI::serviceSingleton();
        $modules = $s->getMap('aws_modules');

        try {
            $module->registerFrom($dir, 'zzawsdecl');

            $this->assertSame(['display_name' => 'Probe Module', 'description' => 'Probes things.', 'services' => ['S3']], Aws::modules()['zzawsdecl']);
            $this->assertSame(['expire_days' => 2, 'description' => 'Probe files.'], Aws::s3Folders()['zzawsdecl']);
        } finally {
            $s->setMap('aws_modules', is_array($modules) ? $modules : []);
            $folders = Aws::s3Folders();
            unset($folders['zzawsdecl']);
            $s->setMap('s3_folders', $folders);
            exec('rm -rf ' . escapeshellarg($dir));
        }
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

        $merged = AwsWorkingArea::merge([$admin, $old, $other], [AwsWorkingArea::ruleFor(self::PROBE, Aws::s3Folders()[self::PROBE])]);
        $ids    = array_column($merged, 'ID');

        $this->assertSame([$admin, $other], array_slice($merged, 0, 2), 'kept as they were, in their place, another module\'s too');
        $this->assertSame(1, count(array_keys($ids, AwsWorkingArea::ruleId(self::PROBE), true)), 'replaced, not added twice');

        $probe = array_values(array_filter($merged, fn ($r) => $r['ID'] === AwsWorkingArea::ruleId(self::PROBE)))[0];

        $this->assertSame(['Prefix' => 'owa/' . self::PROBE . '/'], $probe['Filter']);
        $this->assertSame(['Days' => 3], $probe['Expiration']);
        $this->assertSame(['DaysAfterInitiation' => 1], $probe['AbortIncompleteMultipartUpload']);
    }

    /**
     * @covers-setting base.aws_s3_setup
     */
    public function testANewBucketIsCreatedSetOnTheAwsPageAndGivenOnlyTheModulesRule(): void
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

        $result = AwsWorkingArea::setUp(self::PROBE, 'eu-west-1', 'owa-0123456789abcdef');

        $this->assertTrue($result['ok'], $result['error']);
        $this->assertTrue($result['created']);
        $this->assertSame(AwsWorkingArea::ruleId(self::PROBE), $result['rule']);
        $this->assertSame(['HeadBucket', 'CreateBucket', 'GetBucketLifecycleConfiguration', 'PutBucketLifecycleConfiguration'], array_column($this->sent, 0));
        $this->assertSame(['LocationConstraint' => 'eu-west-1'], $this->sent[1][1]['CreateBucketConfiguration']);
        $this->assertSame('owa-0123456789abcdef', Aws::s3Bucket(), 'set on the AWS page');

        $put = array_column($this->sent[3][1]['LifecycleConfiguration']['Rules'], 'ID');

        $this->assertSame([AwsWorkingArea::ruleId(self::PROBE)], $put, 'the module\'s rule only');

        $saved = AwsWorkingArea::setUps()[self::PROBE];

        $this->assertTrue($saved['ok']);
        $this->assertSame('owa-0123456789abcdef', $saved['bucket']);
        $this->assertArrayHasKey(self::PROBE, AwsWorkingArea::setUpFolders(), 'listed on the AWS page');

        CoreAPI::setSetting('base', 'aws_s3_bucket', 'owa-another-bucket');

        $this->assertArrayNotHasKey(self::PROBE, AwsWorkingArea::setUpFolders(), 'not once the bucket changed');
    }

    public function testAModuleThatDeclaresNoFolderIsRefusedAndNothingIsAskedOfS3(): void
    {
        $this->script([]);

        $result = AwsWorkingArea::setUp('zznofolder', 'eu-west-1', 'owa-0123456789abcdef');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('Module zznofolder keeps no files in the S3 working area', $result['error']);
        $this->assertSame([], $this->sent);
    }

    public function testAFailedSetupIsNotListed(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('The outcome is saved in the database.');
        }

        CoreAPI::setSetting('base', 'aws_s3_bucket', 'owa-0123456789abcdef');
        CoreAPI::setSetting('base', 'aws_s3_setup', [self::PROBE => ['ok' => false, 'bucket' => 'owa-0123456789abcdef', 'error' => 'refused', 'created' => false, 'rule' => '', 'at' => 1]]);

        $this->assertArrayNotHasKey(self::PROBE, AwsWorkingArea::setUpFolders());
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

        $this->assertTrue(AwsWorkingArea::setUp(self::PROBE, 'us-east-1', 'owa-0123456789abcdef')['ok']);
        $this->assertArrayNotHasKey('CreateBucketConfiguration', $this->sent[1][1]);
    }

    public function testRulesAlreadyInPlaceAreNotWrittenAgain(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('The outcome is saved in the database.');
        }

        CoreAPI::setSetting('base', 'aws_s3_bucket', 'owa-existing');

        $this->script([new Result([]), new Result(['Rules' => [AwsWorkingArea::ruleFor(self::PROBE, Aws::s3Folders()[self::PROBE])]])]);

        $result = AwsWorkingArea::setUp(self::PROBE, 'eu-west-1');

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

        $result = AwsWorkingArea::setUp(self::PROBE, 'eu-west-1', 'owa-someone-elses');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('Bucket owa-someone-elses may belong to another account', $result['error']);
        $this->assertSame(['HeadBucket'], array_column($this->sent, 0));
        $this->assertSame('', Aws::s3Bucket(), 'not set on the AWS page');
        $this->assertFalse(AwsWorkingArea::setUps()[self::PROBE]['ok']);
    }

    public function testTheSetupPolicyGrantsOnlyWhatSetupDoes(): void
    {
        $policy = json_decode(AwsWorkingArea::setupPolicy('owa-0123456789abcdef'), true);
        $actions = array_merge(...array_column($policy['Statement'], 'Action'));

        $this->assertSame(['s3:CreateBucket', 's3:ListBucket', 's3:GetLifecycleConfiguration', 's3:PutLifecycleConfiguration'], $actions);
        $this->assertSame(['arn:aws:s3:::owa-0123456789abcdef'], array_values(array_unique(array_column($policy['Statement'], 'Resource'))));
        $this->assertStringNotContainsString('iam:', AwsWorkingArea::setupPolicy('x'));
    }

    // ---- helpers ------------------------------------------------------------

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
