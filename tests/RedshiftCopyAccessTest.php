<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/fixtures/DataApiScript.php';

use OWA\Module\Redshift\Classes\CopyAccess;
use OWA\Module\Redshift\Classes\DataApiDb;

/**
 * COPY reads S3 with OWA's own credentials, always temporary, and OWA's log
 * of a statement never shows them.
 */
final class RedshiftCopyAccessTest extends TestCase
{
    private StsMemory $sts;

    protected function setUp(): void
    {
        $this->sts = new StsMemory();
        CopyAccess::$sts_handler = $this->sts;
        CopyAccess::forget();
    }

    protected function tearDown(): void
    {
        CopyAccess::$sts_handler = null;
        CopyAccess::forget();
    }

    public function testARolesTemporaryCredentialsAreUsedAsTheyAre(): void
    {
        $clause = CopyAccess::clause($this->s3(['key' => 'ASIAROLE', 'secret' => 'role/secret', 'token' => 'role-token']), self::literal());

        $this->assertSame("ACCESS_KEY_ID 'ASIAROLE' SECRET_ACCESS_KEY 'role/secret' SESSION_TOKEN 'role-token'", $clause);
        $this->assertSame(0, $this->sts->calls, 'no exchange');
    }

    public function testALongTermKeyIsExchangedForASessionTokenOnce(): void
    {
        $client = $this->s3(['key' => 'AKIAUSER', 'secret' => 'user-secret']);

        $first = CopyAccess::clause($client, self::literal());

        $this->assertSame("ACCESS_KEY_ID 'ASIASESSION1' SECRET_ACCESS_KEY 'session/secret+1' SESSION_TOKEN 'session-token-1'", $first);
        $this->assertStringNotContainsString('AKIAUSER', $first);
        $this->assertStringNotContainsString('user-secret', $first);

        $this->assertSame($first, CopyAccess::clause($client, self::literal()), 'kept while it lasts');
        $this->assertSame(1, $this->sts->calls);
    }

    public function testASessionTokenWithLittleLeftIsRenewed(): void
    {
        $client = $this->s3(['key' => 'AKIAUSER', 'secret' => 'user-secret']);
        $this->sts->seconds = CopyAccess::RENEW_SECONDS - 60;

        CopyAccess::clause($client, self::literal());
        $second = CopyAccess::clause($client, self::literal());

        $this->assertSame(2, $this->sts->calls);
        $this->assertStringContainsString("SESSION_TOKEN 'session-token-2'", $second);
    }

    public function testRedactHidesEachCredentialAndNothingElse(): void
    {
        $sql = "COPY t (n) FROM 's3://b/k.json.gz' ACCESS_KEY_ID 'ASIAX' SECRET_ACCESS_KEY 'a/b+''c' SESSION_TOKEN 'tok' FORMAT AS JSON 'auto' GZIP";

        $this->assertSame("COPY t (n) FROM 's3://b/k.json.gz' ACCESS_KEY_ID '***' SECRET_ACCESS_KEY '***' SESSION_TOKEN '***' FORMAT AS JSON 'auto' GZIP",
            CopyAccess::redact($sql));
        $this->assertSame("credentials '***'", CopyAccess::redact("credentials 'aws_access_key_id=x;aws_secret_access_key=y'"));
        $this->assertSame("SELECT 'ACCESS_KEY_ID'", CopyAccess::redact("SELECT 'ACCESS_KEY_ID'"));
    }

    public function testAStatementTheDataApiRefusesIsLoggedWithoutTheCredentials(): void
    {
        $db  = new DataApiDb(['workgroup' => 'owa-reports', 'database' => 'owa', 'region' => 'us-east-1'], new DataApiScript(static fn () => []));
        $log = new class {
            /** @var list<string> */
            public array $lines = [];

            public function __call(string $level, array $args): void
            {
                $this->lines[] = (string) $args[0];
            }
        };

        (new ReflectionProperty(\OWA\Core\Db::class, 'e'))->setValue($db, $log);
        (new ReflectionMethod(DataApiDb::class, 'logQueryError'))->invoke($db,
            "COPY failed: ACCESS_KEY_ID 'ASIAX' was refused",
            "COPY t FROM 's3://b/k' ACCESS_KEY_ID 'ASIAX' SECRET_ACCESS_KEY 'shh' SESSION_TOKEN 'tok' FORMAT AS JSON 'auto'");

        $this->assertNotSame([], $log->lines);

        foreach ($log->lines as $line) {
            $this->assertStringNotContainsString('ASIAX', $line);
            $this->assertStringNotContainsString('shh', $line);
            $this->assertStringNotContainsString("'tok'", $line);
        }

        $this->assertStringNotContainsString('ASIAX', $db->lastQueryError());
    }

    /** @param array<string, string> $credentials */
    private function s3(array $credentials): \Aws\S3\S3Client
    {
        return new \Aws\S3\S3Client(['region' => 'us-east-1', 'version' => '2006-03-01', 'credentials' => $credentials,
            'handler' => new S3Memory()]);
    }

    private static function literal(): callable
    {
        return static fn (string $value): string => "'" . str_replace("'", "''", $value) . "'";
    }
}
