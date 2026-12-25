<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

use Aws\CommandInterface;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use GuzzleHttp\Psr7\Response;
use OWA\Core\Aws;
use OWA\Core\CoreAPI;
use OWA\Module\Base\Classes\AwsStorageCheck;

/**
 * The S3 working area every AWS module shares (Core\Aws), and Check access
 * (Classes\AwsStorageCheck) against a scripted S3.
 */
final class AwsStorageCheckTest extends TestCase
{
    private const SETTINGS = ['aws_region', 'aws_s3_bucket', 'aws_s3_prefix'];

    /** @var array<string, mixed> */
    private array $was = [];

    /** @var list<array{0: string, 1: string, 2: string}> each request: operation, bucket, key */
    private array $sent = [];

    protected function setUp(): void
    {
        foreach (self::SETTINGS as $name) {
            $this->was[$name] = CoreAPI::getSetting('base', $name);
        }

        CoreAPI::setSetting('base', 'aws_region', 'us-east-1');
        CoreAPI::setSetting('base', 'aws_s3_bucket', 'owa-example-bucket');
        CoreAPI::setSetting('base', 'aws_s3_prefix', 'analytics/owa');
    }

    protected function tearDown(): void
    {
        foreach ($this->was as $name => $value) {
            CoreAPI::setSetting('base', $name, $value);
        }

        AwsStorageCheck::$handler = null;
    }

    /**
     * @covers-setting base.aws_s3_prefix
     */
    public function testThePrefixHasNoLeadingSlashAndOneTrailingOne(): void
    {
        foreach (['analytics/owa' => 'analytics/owa/', '/analytics/owa/' => 'analytics/owa/', 'owa/' => 'owa/', '' => ''] as $set => $prefix) {
            CoreAPI::setSetting('base', 'aws_s3_prefix', $set);

            $this->assertSame($prefix, Aws::s3Prefix(), "set as '$set'");
        }
    }

    public function testAModulesFilesAreInItsFolderUnderThePrefix(): void
    {
        $this->assertSame('analytics/owa/redshift/7/20261225.csv.gz', Aws::s3Key('redshift', '7/20261225.csv.gz'));

        CoreAPI::setSetting('base', 'aws_s3_prefix', '');

        $this->assertSame('redshift/7/20261225.csv.gz', Aws::s3Key('redshift', '/7/20261225.csv.gz'), 'at the top of the bucket');
    }

    public function testThePolicyCoversEverythingUnderThePrefix(): void
    {
        $policy = json_decode(Aws::s3Policy(AwsStorageCheck::ACTIONS), true);

        $this->assertSame(['s3:PutObject', 's3:DeleteObject'], $policy['Statement'][0]['Action']);
        $this->assertSame('arn:aws:s3:::owa-example-bucket/analytics/owa/*', $policy['Statement'][0]['Resource']);
    }

    /**
     * @covers-setting base.aws_region
     */
    public function testTheSavedRegionIsTheDefault(): void
    {
        if (defined('OWA_AWS_REGION')) {
            $this->markTestSkipped('OWA_AWS_REGION is defined here, and wins.');
        }

        CoreAPI::setSetting('base', 'aws_region', 'eu-central-1');

        $this->assertSame('eu-central-1', Aws::defaultRegion());
    }

    /**
     * @covers-setting base.aws_s3_bucket
     */
    public function testACheckWritesAFileUnderThePrefixAndDeletesIt(): void
    {
        $this->script([new Result([]), new Result([])]);

        $result = AwsStorageCheck::check();

        $this->assertTrue($result['ok'], (string) $result['error']);
        $this->assertSame(['PutObject', 'DeleteObject'], array_column($this->sent, 0));
        $this->assertSame(['owa-example-bucket', 'owa-example-bucket'], array_column($this->sent, 1));
        $this->assertSame($this->sent[0][2], $this->sent[1][2], 'the file written is the one deleted');
        $this->assertMatchesRegularExpression('#^analytics/owa/base/access-check/[0-9a-f]{16}\.txt$#', $this->sent[0][2]);
    }

    public function testARefusalNamesTheActionTheCredentialsNeed(): void
    {
        $this->script([fn (CommandInterface $c) => self::refused($c, 'AccessDenied', 403)]);

        $this->assertStringContainsString('need s3:PutObject on arn:aws:s3:::owa-example-bucket/analytics/owa/base/access-check/',
            (string) AwsStorageCheck::check()['error']);

        $this->sent = [];
        $this->script([new Result([]), fn (CommandInterface $c) => self::refused($c, 'AccessDenied', 403)]);

        $this->assertStringContainsString('need s3:DeleteObject', (string) AwsStorageCheck::check()['error']);
    }

    public function testAMissingBucketAndABucketElsewhereAreSaidSo(): void
    {
        $this->script([fn (CommandInterface $c) => self::refused($c, 'NoSuchBucket', 404)]);

        $this->assertSame('There is no bucket owa-example-bucket.', AwsStorageCheck::check()['error']);

        $this->script([fn (CommandInterface $c) => self::refused($c, 'PermanentRedirect', 301, ['x-amz-bucket-region' => 'eu-west-1'])]);

        $this->assertSame('The bucket owa-example-bucket is in eu-west-1, not us-east-1. Set the region to eu-west-1, or use a bucket in us-east-1.',
            AwsStorageCheck::check()['error']);
    }

    public function testWithoutABucketNothingIsSent(): void
    {
        CoreAPI::setSetting('base', 'aws_s3_bucket', '');
        $this->script([]);

        $result = AwsStorageCheck::check();

        $this->assertFalse($result['ok']);
        $this->assertSame('No S3 bucket is set.', $result['error']);
        $this->assertSame([], $this->sent);
    }

    /**
     * @covers-setting base.aws_s3_check
     */
    public function testTheOutcomeIsSavedForTheAwsPage(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('The outcome is saved in the database.');
        }

        $was = CoreAPI::getSetting('base', 'aws_s3_check');
        $this->script([fn (CommandInterface $c) => self::refused($c, 'NoSuchBucket', 404)]);

        try {
            AwsStorageCheck::run();

            $saved = CoreAPI::getSetting('base', 'aws_s3_check');

            $this->assertFalse($saved['ok']);
            $this->assertSame('There is no bucket owa-example-bucket.', $saved['error']);
            $this->assertSame('analytics/owa/', $saved['prefix']);
        } finally {
            CoreAPI::persistSetting('base', 'aws_s3_check', $was);
            CoreAPI::configSingleton()->save();
        }
    }

    public function testCheckAccessIsQueuedForTheScheduler(): void
    {
        $this->assertTrue(\OWA\Module\Base\Classes\JobQueue::isQueueable('aws-check'));
    }

    // ---- the scripted S3 ----------------------------------------------------

    /** @param list<Result|callable> $answers */
    private function script(array $answers): void
    {
        $mock = new MockHandler();

        foreach ($answers as $answer) {
            $mock->append(function (CommandInterface $command) use ($answer) {
                $this->sent[] = [$command->getName(), (string) $command['Bucket'], (string) $command['Key']];

                return is_callable($answer) ? $answer($command) : $answer;
            });
        }

        AwsStorageCheck::$handler = $mock;
    }

    /** @param array<string, string> $headers */
    private static function refused(CommandInterface $command, string $code, int $status, array $headers = []): AwsException
    {
        return new AwsException("$code refused", $command, [
            'code'     => $code,
            'message'  => "$code refused",
            'response' => new Response($status, $headers),
        ]);
    }
}
