<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/fixtures/DataApiScript.php';

use OWA\Core\CoreAPI;
use OWA\Module\Redshift\Classes\Redshift;
use OWA\Module\Redshift\Classes\RedshiftCheck;

/**
 * Check access (Classes\RedshiftCheck) against a scripted Data API and an S3
 * bucket in memory: what it runs, in which login, and what it says when a
 * step fails.
 */
final class RedshiftCheckTest extends TestCase
{
    const ROLE = 'arn:aws:iam::123456789012:role/owa-redshift-copy';

    /** @var array<string, string> statement start => the error it fails with */
    private array $failing = [];

    private string $collation = 'case_insensitive';

    private DataApiScript $api;

    private S3Memory $s3;

    /** @var array<string, mixed> */
    private array $was = [];

    protected function setUp(): void
    {
        foreach (['workgroup', 'cluster', 'database', 'region', 'read_secret_arn', 'load_secret_arn', 'copy_role_arn', 'check'] as $name) {
            $this->was["redshift.$name"] = CoreAPI::getSetting('redshift', $name);
        }

        foreach (['aws_region', 'aws_s3_bucket', 'aws_s3_prefix'] as $name) {
            $this->was["base.$name"] = CoreAPI::getSetting('base', $name);
        }

        foreach (['cluster', 'read_secret_arn', 'load_secret_arn', 'copy_role_arn'] as $name) {
            CoreAPI::setSetting('redshift', $name, '');
        }

        CoreAPI::setSetting('redshift', 'workgroup', 'owa-reports');
        CoreAPI::setSetting('redshift', 'database', 'owa');
        CoreAPI::setSetting('redshift', 'region', 'us-east-1');
        CoreAPI::setSetting('base', 'aws_region', 'us-east-1');
        CoreAPI::setSetting('base', 'aws_s3_bucket', '');
        CoreAPI::setSetting('base', 'aws_s3_prefix', 'owa/');

        $this->api = new DataApiScript(fn (string $sql) => $this->answer($sql));
        $this->s3  = new S3Memory();

        Redshift::$handler    = $this->api;
        Redshift::$s3_handler = $this->s3;
        Redshift::forget();
    }

    protected function tearDown(): void
    {
        foreach ($this->was as $key => $value) {
            [$module, $name] = explode('.', $key, 2);
            CoreAPI::setSetting($module, $name, $value);
        }

        Redshift::$handler    = null;
        Redshift::$s3_handler = null;
        Redshift::forget();
    }

    public function testWithoutABucketItCreatesInsertsReadsBackAndDrops(): void
    {
        $result = RedshiftCheck::check();

        $this->assertTrue($result['ok'], (string) $result['error']);
        $this->assertSame('insert', $result['load']);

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

    public function testWithABucketAndARoleItLoadsByCopyAndDeletesTheFile(): void
    {
        CoreAPI::setSetting('base', 'aws_s3_bucket', 'owa-example-bucket');
        CoreAPI::setSetting('redshift', 'copy_role_arn', self::ROLE);

        $result = RedshiftCheck::check();

        $this->assertTrue($result['ok'], (string) $result['error']);
        $this->assertSame('copy', $result['load']);

        $copy = array_values(array_filter($this->api->sql, fn ($sql) => str_starts_with($sql, 'COPY ')));
        $this->assertCount(1, $copy);
        $this->assertMatchesRegularExpression(
            "~^COPY owa_redshift_check_[0-9a-f]{12} \(n\) FROM 's3://owa-example-bucket/owa/redshift/check/owa_redshift_check_[0-9a-f]{12}\.json\.gz' "
          . "IAM_ROLE '" . preg_quote(self::ROLE, '~') . "' FORMAT AS JSON 'auto' GZIP$~", $copy[0]);
        $this->assertSame([], $this->s3->objects, 'deleted');
        $this->assertCount(2, $this->s3->log);
    }

    public function testACaseSensitiveDatabaseIsNamed(): void
    {
        $this->collation = 'case_sensitive';

        $result = RedshiftCheck::check();

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('The database owa tells text apart by case. Create it with COLLATE CASE_INSENSITIVE', $result['error']);
        $this->assertCount(1, $this->api->sql, 'nothing created');
    }

    public function testAReportsLoginThatCannotReadWhatTheBuildCreatesIsToldHowToGrantIt(): void
    {
        $this->failing['SELECT COUNT(*)'] = 'ERROR: permission denied for relation owa_redshift_check_x';

        $result = RedshiftCheck::check();

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('cannot read the tables the build login creates (ERROR: permission denied', $result['error']);
        $this->assertStringContainsString('ALTER DEFAULT PRIVILEGES', $result['error']);
        $this->assertStringStartsWith('DROP TABLE IF EXISTS owa_redshift_check_', (string) end($this->api->sql), 'dropped all the same');
    }

    public function testAFailedCopySaysSoAndTheTableAndFileGo(): void
    {
        CoreAPI::setSetting('base', 'aws_s3_bucket', 'owa-example-bucket');
        CoreAPI::setSetting('redshift', 'copy_role_arn', self::ROLE);
        $this->failing['COPY '] = 'ERROR: User arn:aws:redshift:us-east-1:123456789012:dbuser:x is not authorized to assume IAM Role';

        $result = RedshiftCheck::check();

        $this->assertStringContainsString('with the COPY role failed: ERROR: User', (string) $result['error']);
        $this->assertSame([], $this->s3->objects);
        $this->assertStringStartsWith('DROP TABLE IF EXISTS', (string) end($this->api->sql));
    }

    public function testALoginThatCannotRunAStatementStopsTheCheck(): void
    {
        $this->failing['SELECT DB_COLLATION()'] = 'ERROR: password authentication failed for user "owa_reader"';

        $result = RedshiftCheck::check();

        $this->assertSame('The reports login could not run a statement: ERROR: password authentication failed for user "owa_reader"', $result['error']);
    }

    public function testAnIncompleteConnectionIsNotChecked(): void
    {
        CoreAPI::setSetting('redshift', 'workgroup', '');

        $result = RedshiftCheck::check();

        $this->assertSame('Not checked: no workgroup or cluster is set on the Redshift page.', $result['error']);
        $this->assertSame([], $this->api->sql);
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
