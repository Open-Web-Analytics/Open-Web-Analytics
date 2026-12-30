<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/fixtures/DataApiScript.php';

use OWA\Core\CoreAPI;
use OWA\Module\Redshift\Classes\CopyAccess;
use OWA\Module\Redshift\Classes\Redshift;
use OWA\Module\Redshift\Classes\RedshiftCheck;

/**
 * The readiness check (Classes\RedshiftCheck) against a scripted Data API and an S3
 * bucket in memory: what it runs, in which login, and what it says when a
 * step fails.
 */
final class RedshiftCheckTest extends TestCase
{

    /** @var array<string, string> statement start => the error it fails with */
    private array $failing = [];

    private string $collation = 'case_insensitive';

    private DataApiScript $api;

    private S3Memory $s3;

    /** @var array<string, mixed> */
    private array $was = [];

    /** @var mixed the s3_folders service map before the test */
    private $folders_was = null;

    protected function setUp(): void
    {
        foreach (['workgroup', 'cluster', 'database', 'region', 'read_secret_arn', 'load_secret_arn', 'check'] as $name) {
            $this->was["redshift.$name"] = CoreAPI::getSetting('redshift', $name);
        }

        foreach (['aws_region', 'aws_s3_bucket', 'aws_s3_setup'] as $name) {
            $this->was["base.$name"] = CoreAPI::getSetting('base', $name);
        }

        // As boot does for the active module: its folder is declared.
        $services = CoreAPI::serviceSingleton();
        $this->folders_was = $services->getMap('s3_folders');
        $services->setMapValue('s3_folders', 'redshift', (include __DIR__ . '/../modules/Redshift/config/aws.php')['s3_folder']);

        foreach (['cluster', 'read_secret_arn', 'load_secret_arn'] as $name) {
            CoreAPI::setSetting('redshift', $name, '');
        }

        CoreAPI::setSetting('redshift', 'workgroup', 'owa-reports');
        CoreAPI::setSetting('redshift', 'database', 'owa');
        CoreAPI::setSetting('redshift', 'region', 'us-east-1');
        CoreAPI::setSetting('base', 'aws_region', 'us-east-1');
        CoreAPI::setSetting('base', 'aws_s3_bucket', '');
        CoreAPI::setSetting('base', 'aws_s3_setup', []);

        $this->api = new DataApiScript(fn (string $sql) => $this->answer($sql));
        $this->s3  = new S3Memory();

        Redshift::$handler    = $this->api;
        Redshift::$s3_handler = $this->s3;
        Redshift::forget();

        CopyAccess::$sts_handler = new StsMemory();
        CopyAccess::forget();
    }

    protected function tearDown(): void
    {
        foreach ($this->was as $key => $value) {
            [$module, $name] = explode('.', $key, 2);
            CoreAPI::setSetting($module, $name, $value);
        }

        CoreAPI::serviceSingleton()->setMap('s3_folders', is_array($this->folders_was) ? $this->folders_was : []);

        Redshift::$handler    = null;
        Redshift::$s3_handler = null;
        Redshift::forget();

        CopyAccess::$sts_handler = null;
        CopyAccess::forget();
    }

    /**
     * Without a bucket the build login still creates, inserts, reads back and
     * drops, but it is not ready: the S3 working folder is needed.
     */
    public function testWithoutABucketItIsNotReadyAndSaysToSetUpTheFolder(): void
    {
        $result = RedshiftCheck::check();

        $this->assertFalse($result['ok']);
        $this->assertSame('insert', $result['load']);
        $this->assertSame(['settings' => true, 'reports' => true, 'collation' => true, 's3_folder' => false, 's3_files' => null,
            'build' => true, 'load' => true, 'read_back' => true], $this->oks($result));
        $this->assertStringContainsString('No S3 bucket is set for Redshift\'s working files. Run cli.php cmd=redshift-setup-storage', $result['error']);

        $sql = $this->api->sql;
        $this->assertSame('SELECT DB_COLLATION() AS collation', $sql[0]);
        $this->assertMatchesRegularExpression('/^CREATE TABLE owa_redshift_check_[0-9a-f]{12} \(n INTEGER\)$/', $sql[1]);
        $table = substr($sql[1], strlen('CREATE TABLE '), 31);
        $this->assertSame([
            "INSERT INTO $table (n) VALUES (1)",
            "SELECT COUNT(*) AS n FROM $table",
            "DROP TABLE IF EXISTS $table",
        ], array_slice($sql, 2));
        $this->assertSame([], $this->s3->log);
    }

    /** With the folder set up, every step passes: ready, loading by COPY with OWA's own credentials, the file deleted. */
    public function testWithTheFolderSetUpItIsReadyAndLoadsByCopy(): void
    {
        $this->setUpFolder();

        $result = RedshiftCheck::check();

        $this->assertTrue($result['ok'], (string) $result['error']);
        $this->assertNull($result['error']);
        $this->assertSame('copy', $result['load']);
        $this->assertSame(array_fill_keys(RedshiftCheck::STEPS, true), $this->oks($result));

        $copy = array_values(array_filter($this->api->sql, fn ($sql) => str_starts_with($sql, 'COPY ')));
        $this->assertCount(1, $copy);
        $this->assertMatchesRegularExpression(
            "~^COPY owa_redshift_check_[0-9a-f]{12} \(n\) FROM 's3://owa-example-bucket/owa/redshift/check/owa_redshift_check_[0-9a-f]{12}\.json\.gz' "
          . "ACCESS_KEY_ID 'ASIASESSION1' SECRET_ACCESS_KEY 'session/secret\\+1' SESSION_TOKEN 'session-token-1' FORMAT AS JSON 'auto' GZIP$~", $copy[0]);
        $this->assertSame([], $this->s3->objects, 'deleted');
        $this->assertCount(2, $this->s3->log);
    }

    /** A bucket whose folder was never set up: everything else is checked, and the folder is what is needed. */
    public function testABucketWithoutItsFolderSetUpIsNotReady(): void
    {
        CoreAPI::setSetting('base', 'aws_s3_bucket', 'owa-example-bucket');

        $result = RedshiftCheck::check();

        $this->assertFalse($result['ok']);
        $this->assertSame('The folder owa/redshift/ in the bucket owa-example-bucket is not set up, so nothing deletes the files a build leaves there. '
            . 'Run cli.php cmd=redshift-setup-storage.', $result['error']);
        $this->assertTrue($result['steps']['load']['ok'], 'COPY still checked');
    }

    public function testACaseSensitiveDatabaseIsNamedAndTheRestIsStillChecked(): void
    {
        $this->setUpFolder();
        $this->collation = 'case_sensitive';

        $result = RedshiftCheck::check();

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('The database owa tells text apart by case. Create it with COLLATE CASE_INSENSITIVE', $result['error']);
        $this->assertTrue($result['steps']['read_back']['ok']);
    }

    public function testAReportsLoginThatCannotReadWhatTheBuildCreatesIsToldHowToGrantIt(): void
    {
        $this->setUpFolder();
        $this->failing['SELECT COUNT(*)'] = 'ERROR: permission denied for relation owa_redshift_check_x';

        $result = RedshiftCheck::check();

        $this->assertFalse($result['ok']);
        $this->assertSame(false, $result['steps']['read_back']['ok']);
        $this->assertStringContainsString('cannot read the tables the build login creates (ERROR: permission denied', $result['error']);
        $this->assertStringContainsString('ALTER DEFAULT PRIVILEGES', $result['error']);
        $this->assertStringStartsWith('DROP TABLE IF EXISTS owa_redshift_check_', (string) end($this->api->sql), 'dropped all the same');
    }

    public function testAFailedCopyNamesThePermissionAndTheTableAndFileGo(): void
    {
        $this->setUpFolder();
        $this->failing['COPY '] = 'ERROR: S3ServiceException:Access Denied,Status 403';

        $result = RedshiftCheck::check();

        $this->assertMatchesRegularExpression('~^Redshift could not load s3://owa-example-bucket/owa/redshift/check/\S+ by COPY: ERROR: S3ServiceException:Access Denied,Status 403\. '
            . 'The AWS credentials need s3:GetObject there, as the policy on this page grants\.$~', (string) $result['error']);
        $this->assertNull($result['steps']['read_back']['ok'], 'not run');
        $this->assertSame([], $this->s3->objects);
        $this->assertStringStartsWith('DROP TABLE IF EXISTS', (string) end($this->api->sql));
    }

    /** OWA cannot write the file: the S3 permissions are named, and COPY is not run. */
    public function testAFileThatCannotBeWrittenNamesTheS3Permissions(): void
    {
        $this->setUpFolder();
        $this->s3->fail = 'PutObject';

        $result = RedshiftCheck::check();

        $this->assertFalse($result['steps']['s3_files']['ok']);
        $this->assertStringContainsString(': AccessDenied: Access Denied. The AWS credentials need s3:PutObject and s3:DeleteObject there', $result['error']);
        $this->assertNull($result['steps']['load']['ok']);
        $this->assertSame([], array_values(array_filter($this->api->sql, fn ($sql) => str_starts_with($sql, 'COPY '))));
    }

    /** A file that cannot be deleted fails the step though COPY loaded it. */
    public function testAFileThatCannotBeDeletedNamesS3DeleteObject(): void
    {
        $this->setUpFolder();
        $this->s3->fail = 'DeleteObject';

        $result = RedshiftCheck::check();

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('but could not delete it: AccessDenied: Access Denied. The AWS credentials need s3:DeleteObject there', $result['error']);
        $this->assertTrue($result['steps']['load']['ok']);
    }

    public function testALoginThatCannotRunAStatementStopsTheCheck(): void
    {
        $this->failing['SELECT DB_COLLATION()'] = 'ERROR: password authentication failed for user "owa_reader"';

        $result = RedshiftCheck::check();

        $this->assertSame('The reports login could not run a statement: ERROR: password authentication failed for user "owa_reader". '
            . 'The AWS credentials need the policy on this page.', $result['error']);
        $this->assertNull($result['steps']['build']['ok'], 'not run');
    }

    public function testAnIncompleteConnectionIsNotChecked(): void
    {
        CoreAPI::setSetting('redshift', 'workgroup', '');

        $result = RedshiftCheck::check();

        $this->assertSame('No workgroup or cluster is set on the Redshift page.', $result['error']);
        $this->assertSame(['settings' => false] + array_fill_keys(array_slice(RedshiftCheck::STEPS, 1), null), $this->oks($result));
        $this->assertSame([], $this->api->sql);
    }

    /** Every step has a label for the page. */
    public function testEveryStepHasALabel(): void
    {
        $this->assertSame(RedshiftCheck::STEPS, array_keys(RedshiftCheck::labels()));
    }

    /**
     * @covers-setting redshift.check
     */
    public function testTheOutcomeIsKeptForThePage(): void
    {
        $was = CoreAPI::getSetting('redshift', 'check');

        try {
            $result = RedshiftCheck::run();

            $this->assertSame($result, CoreAPI::getSetting('redshift', 'check'));
        } finally {
            CoreAPI::persistSetting('redshift', 'check', $was);
            CoreAPI::configSingleton()->save();
        }
    }

    /** A bucket with Redshift's folder set up in it (AwsWorkingArea::setUp()). */
    private function setUpFolder(): void
    {
        CoreAPI::setSetting('base', 'aws_s3_bucket', 'owa-example-bucket');
        CoreAPI::setSetting('base', 'aws_s3_setup', ['redshift' => ['ok' => true, 'error' => null, 'bucket' => 'owa-example-bucket',
            'created' => false, 'rule' => 'owa:owa/redshift/', 'at' => 1700000000]]);
    }

    /**
     * @param array<string, mixed> $result
     * @return array<string, bool|null> each step's outcome
     */
    private function oks(array $result): array
    {
        return array_map(fn ($step) => $step['ok'], $result['steps']);
    }

    /** @return list<array<string, mixed>>|true|string */
    private function answer(string $sql)
    {
        foreach ($this->failing as $start => $error) {
            if (str_starts_with($sql, $start)) {
                return $error;
            }
        }

        if (str_starts_with($sql, 'SELECT DB_COLLATION()')) {
            return [['collation' => $this->collation]];
        }

        if (str_starts_with($sql, 'SELECT COUNT(*)')) {
            return [['n' => '1']];
        }

        return true;
    }
}
