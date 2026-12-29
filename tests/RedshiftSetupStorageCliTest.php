<?php

use Aws\CommandInterface;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use GuzzleHttp\Psr7\Response;
use OWA\Core\Aws;
use OWA\Core\AwsWorkingArea;
use OWA\Core\CoreAPI;
use OWA\Module\Redshift\Controller\RedshiftSetupStorageCli;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/CapturesLog.php';

/**
 * cmd=redshift-setup-storage: Redshift sets up its own folder in the S3
 * working area, against a scripted S3.
 */
final class RedshiftSetupStorageCliTest extends TestCase
{
    use CapturesLog;

    /** @var array<string, mixed> */
    private array $was = [];

    /** @var array<string, mixed>|null */
    private $folders_was = null;

    /** @var list<string> */
    private array $sent = [];

    protected function setUp(): void
    {
        foreach (['aws_region', 'aws_s3_bucket', 'aws_s3_setup'] as $name) {
            $this->was[$name] = CoreAPI::getSetting('base', $name);
        }

        CoreAPI::setSetting('base', 'aws_region', 'us-east-1');
        CoreAPI::setSetting('base', 'aws_s3_bucket', '');

        // Redshift's folder, as it registers when it is active.
        $s = CoreAPI::serviceSingleton();
        $this->folders_was = $s->getMap('s3_folders');
        $s->setMapValue('s3_folders', 'redshift', (include __DIR__ . '/../modules/Redshift/config/aws.php')['s3_folder']);
    }

    protected function tearDown(): void
    {
        AwsWorkingArea::$handler = null;
        CoreAPI::serviceSingleton()->setMap('s3_folders', is_array($this->folders_was) ? $this->folders_was : []);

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

    public function testADryRunSaysWhatItWouldDoAndAsksNothingOfS3(): void
    {
        CoreAPI::setSetting('base', 'aws_s3_bucket', 'owa-existing');

        $out = $this->outputDuring(fn () => $this->command(['dry-run' => true])->action());

        $this->assertStringContainsString('Bucket owa-existing (the AWS page\'s), set on the AWS page.', $out);
        $this->assertStringContainsString('Rule owa:owa/redshift/: files left in owa/redshift/ are deleted after a day.', $out);
        $this->assertStringContainsString('s3:PutLifecycleConfiguration', $out);
        $this->assertSame([], $this->sent);
    }

    public function testItSetsUpRedshiftsFolderOnly(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('The bucket and the outcome are saved in the database.');
        }

        $this->script([
            fn (CommandInterface $c) => self::refused($c, 'NotFound', 404),
            new Result([]),
            new Result(['Rules' => [['ID' => 'admin-logs', 'Status' => 'Enabled', 'Filter' => ['Prefix' => 'logs/'], 'Expiration' => ['Days' => 30]]]]),
            function (CommandInterface $c) {
                $this->assertSame(['admin-logs', 'owa:owa/redshift/'], array_column($c['LifecycleConfiguration']['Rules'], 'ID'));

                return new Result([]);
            },
        ]);

        $cli = $this->command(['bucket' => 'owa-0123456789abcdef']);
        $out = $this->outputDuring(fn () => $cli->action());

        $this->assertNotSame('failed', $cli->getCliOutcome()['outcome'] ?? null, $out);
        $this->assertStringContainsString('Created s3://owa-0123456789abcdef/owa/redshift/, set on the AWS page, with lifecycle rule owa:owa/redshift/.', $out);
        $this->assertSame('owa-0123456789abcdef', Aws::s3Bucket());
        $this->assertArrayHasKey('redshift', AwsWorkingArea::setUpFolders());
    }

    public function testABadBucketNameIsRefused(): void
    {
        $cli = $this->command(['bucket' => 'Not_A_Bucket']);

        $this->outputDuring(fn () => $cli->action());

        $this->assertSame('failed', $cli->getCliOutcome()['outcome']);
        $this->assertStringContainsString('bucket=Not_A_Bucket', (string) $cli->getCliOutcome()['message']);
        $this->assertSame([], $this->sent);
    }

    /** The command, built as a CLI request: its constructor refuses any other. */
    private function command(array $params): RedshiftSetupStorageCli
    {
        $type = CoreAPI::getSetting('base', 'request_type');

        CoreAPI::setSetting('base', 'request_type', 'cli');

        try {
            return new RedshiftSetupStorageCli($params);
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
                $this->sent[] = $command->getName();

                return is_callable($answer) ? $answer($command) : $answer;
            });
        }

        AwsWorkingArea::$handler = $mock;
    }

    private static function refused(CommandInterface $command, string $code, int $status): AwsException
    {
        return new AwsException("$code refused", $command, ['code' => $code, 'message' => "$code refused", 'response' => new Response($status)]);
    }
}
