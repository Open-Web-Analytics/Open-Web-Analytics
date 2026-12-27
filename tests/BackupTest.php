<?php

require_once __DIR__ . '/CliControllerTestCase.php';

use OWA\Module\Base\Classes\Backup;
use OWA\Module\Base\Classes\TableInventory;

/**
 * cmd=backup (Classes\Backup): which tables each scope dumps -- every table
 * under the prefix but the cubes and the 1.x tracking tables -- that the file
 * loads back to the same rows, and where it may be written.
 *
 * Against fixture tables under a prefix of their own, so the installation's
 * tables are never dumped or dropped. Its property table holds Property 7;
 * event_8 is the cube of a Property with no row. goal_event is Update076's
 * goal table under its old name, as it is while that update is pending.
 */
final class BackupTest extends CliControllerTestCase
{
    /** Rows per streamed page here, so the fixtures cross pages without being large. */
    private const PAGE = 100;

    /** Rows in the paged fixtures: more than one page, not a whole number of them. */
    private const ROWS = self::PAGE * 2 + 37;

    private string $prefix = '';

    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->prefix = 'owa_zzbk' . getmypid() . '_';
        $this->dir    = sys_get_temp_dir() . '/owa-backup-' . bin2hex(random_bytes(4));

        mkdir($this->dir, 0700);
        $this->createFixtures();
    }

    protected function tearDown(): void
    {
        $this->dropFixtures();
        exec('rm -rf ' . escapeshellarg($this->dir));

        parent::tearDown();
    }

    /** Each entity declares its group; every module's are asked, active or not. */
    public function testEachEntityDeclaresItsGroup(): void
    {
        $owned = TableInventory::owned();

        $this->assertSame(['domstream_chunk', 'domstream_payload', 'event_raw', 'visitor_acquisition'],
            array_keys(array_filter($owned, static fn ($g) => $g === Backup::DATA)),
            'the tables tracking writes; a change here is a change to what scope=data holds');

        $this->assertSame(Backup::APPLICATION, $owned['site']);
        $this->assertSame(Backup::APPLICATION, $owned['user']);

        foreach ($owned as $table => $group) {
            $this->assertContains($group, [Backup::APPLICATION, Backup::DATA], $table);
        }
    }

    public function testAnEntityDeclaresDataByItsProperty(): void
    {
        $this->assertSame(\OWA\Core\Entity::BACKUP_DATA, (new \OWA\Module\Base\Entity\EventRaw())->getBackupGroup());
        $this->assertSame(\OWA\Core\Entity::BACKUP_APPLICATION, (new \OWA\Module\Base\Entity\Site())->getBackupGroup(), 'the default');
    }

    /** Every table but the cubes and the 1.x tables; what no entity owns is other. */
    public function testEveryTableButTheCubesAndThe1xTablesIsDumped(): void
    {
        $p = $this->prefix;

        $this->assertSame([
            'application' => [$p . 'nokey', $p . 'property', $p . 'site'],
            'data'        => [$p . 'event_raw'],
            'other'       => [$p . 'goal_event', $p . 'gone'],
        ], $this->backup()->tables(), 'goal_event and gone are owned by no entity');

        $this->assertSame([
            'cube' => [$p . 'event_7', $p . 'event_7_rebuild', $p . 'event_8'],
            'v1'   => [$p . 'request'],
        ], $this->backup()->skipped(), 'a cube with no Property is still a cube, not other');
    }

    /** A table a pending update is about to rename has no entity yet, and scope=all holds it. */
    public function testATableUnderItsOldNameIsInTheBackupWhilePending(): void
    {
        $old = array_key_first(\OWA\Module\Base\Update\Update076::TABLES);
        $this->assertSame('goal_event', $old);
        $this->assertArrayNotHasKey($old, TableInventory::owned(), 'no entity owns the old name');

        $sql = gzdecode((string) file_get_contents($this->backup()->write('all', $this->dir)['file']));

        $this->assertStringContainsString('CREATE TABLE `' . $this->prefix . 'goal_event`', $sql);
        $this->assertStringContainsString('INSERT INTO `' . $this->prefix . 'goal_event`', $sql);
    }

    /** Dumped, dropped and loaded back: the same rows, to the checksum. */
    public function testAllLoadsBackToTheSameRows(): void
    {
        $tables = array_merge(...array_values($this->backup()->tables()));
        $before = $this->checksums($tables);

        $done = $this->backup()->write('all', $this->dir);

        $this->assertSame(self::ROWS, $done['tables'][$this->prefix . 'event_raw']);
        $this->assertSame(self::ROWS, $done['tables'][$this->prefix . 'nokey'], 'paged by offset without a key');
        $this->assertMatchesRegularExpression('/\/owa-[0-9A-Za-z.-]+-\d{8}-\d{6}-all\.sql\.gz$/', $done['file']);
        $this->assertSame('0600', sprintf('%04o', fileperms($done['file']) & 0777));
        $this->assertSame([], glob($this->dir . '/*.part'), 'no partial file left');
        $this->assertTrue(Backup::isComplete($done['file']));

        $this->dropFixtures();
        $this->load($done['file']);

        $this->assertSame($before, $this->checksums($tables));
        $this->assertSame('9223372036854775807', (string) \OWA\Core\CoreAPI::dbSingleton()->get_row(
            'SELECT MAX(id) AS m FROM ' . $this->prefix . 'event_raw')['m'], 'BIGINT keys exact');
    }

    public function testEachScopeDumpsItsGroup(): void
    {
        $app  = gzdecode((string) file_get_contents($this->backup()->write('application', $this->dir)['file']));
        sleep(1);
        $data = gzdecode((string) file_get_contents($this->backup()->write('data', $this->dir)['file']));

        $this->assertStringContainsString('CREATE TABLE `' . $this->prefix . 'site`', $app);
        $this->assertStringNotContainsString('`' . $this->prefix . 'event_raw`', $app);
        $this->assertStringContainsString('CREATE TABLE `' . $this->prefix . 'event_raw`', $data);
        $this->assertStringNotContainsString('`' . $this->prefix . 'site`', $data);
        $this->assertStringNotContainsString($this->prefix . 'gone', $app . $data, 'other is in scope=all only');
        $this->assertDoesNotMatchRegularExpression('/^DROP TABLE/m', $app . $data);
    }

    public function testAllHoldsOtherAndNeverACubeOr1xTable(): void
    {
        $all = gzdecode((string) file_get_contents($this->backup()->write('all', $this->dir)['file']));

        $this->assertStringContainsString('CREATE TABLE `' . $this->prefix . 'gone`', $all);
        $this->assertStringNotContainsString('event_7', $all, 'never a cube');
        $this->assertStringNotContainsString('event_8', $all, 'never a cube, with a Property or without');
        $this->assertStringNotContainsString($this->prefix . 'request', $all, 'never 1.x');
    }

    public function testATruncatedFileIsNotComplete(): void
    {
        $file = $this->backup()->write('application', $this->dir)['file'];
        $text = gzdecode((string) file_get_contents($file));

        file_put_contents($file, gzencode(substr($text, 0, -20)));
        $this->assertFalse(Backup::isComplete($file));

        file_put_contents($file, substr((string) gzencode($text), 0, -40));
        $this->assertFalse(Backup::isComplete($file), 'a cut gzip stream');
    }

    public function testTheDirectoryMustBeOutsideOwasDirectory(): void
    {
        $root = \OWA\Core\Env::root();

        $this->assertStringContainsString('No backup directory', (string) Backup::dirProblem('', []));
        $this->assertStringContainsString('does not exist', (string) Backup::dirProblem($this->dir . '/nope', []));
        $this->assertStringContainsString('inside OWA\'s directory', (string) Backup::dirProblem($root . '/modules', Backup::owaDirs()));
        $this->assertStringContainsString('inside OWA\'s directory', (string) Backup::dirProblem($root, Backup::owaDirs()));
        $this->assertStringContainsString('inside OWA\'s directory', (string) Backup::dirProblem($this->dir, [dirname($this->dir)]),
            'inside any directory given');
        $this->assertNull(Backup::dirProblem($this->dir, Backup::owaDirs()));

        $document_root = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $_SERVER['DOCUMENT_ROOT'] = dirname($this->dir);
        try {
            $this->assertNull(Backup::dirProblem($this->dir, Backup::owaDirs()), 'the web root is not looked for');
        } finally {
            if ($document_root === null) {
                unset($_SERVER['DOCUMENT_ROOT']);
            } else {
                $_SERVER['DOCUMENT_ROOT'] = $document_root;
            }
        }

        chmod($this->dir, 0500);
        $this->assertStringContainsString('not writable', (string) Backup::dirProblem($this->dir, []));
        $this->assertNull(Backup::dirProblem($this->dir, [], false), 'System Health does not ask');
        chmod($this->dir, 0700);
    }

    public function testTheCommandWritesTheFile(): void
    {
        $cli = $this->command(['scope' => 'application', 'dir' => $this->dir]);

        $this->assertSame('ok', $cli->getCliOutcome()['outcome'], $cli->getCliOutcome()['message']);
        $files = glob($this->dir . '/owa-*-application.sql.gz');
        $this->assertCount(1, $files);

        $sql = gzdecode((string) file_get_contents($files[0]));
        $this->assertStringContainsString('CREATE TABLE `' . $this->prefix . 'site`', $sql);
        $this->assertStringNotContainsString('`' . $this->prefix . 'nokey`', $sql, 'owned by no entity of the code');
    }

    /**
     * With no dir=, the file goes to backup_dir.
     *
     * @covers-setting base.backup_dir
     */
    public function testWithoutADirTheBackupGoesToTheBackupDir(): void
    {
        $was = \OWA\Core\CoreAPI::getSetting('base', 'backup_dir');
        \OWA\Core\CoreAPI::setSetting('base', 'backup_dir', $this->dir);

        try {
            $cli = $this->command(['scope' => 'application']);
        } finally {
            \OWA\Core\CoreAPI::setSetting('base', 'backup_dir', $was);
        }

        $this->assertSame('ok', $cli->getCliOutcome()['outcome'], $cli->getCliOutcome()['message']);
        $this->assertCount(1, glob($this->dir . '/owa-*-application.sql.gz'));
    }

    /** The summary names what the file leaves out, and what no entity owns. */
    public function testTheSummaryListsTheSkippedAndUnclassifiedTables(): void
    {
        $p = $this->prefix;

        [$cli, $out] = $this->commandOutput(['scope' => 'all', 'dir' => $this->dir]);

        $this->assertSame('ok', $cli->getCliOutcome()['outcome'], $cli->getCliOutcome()['message']);
        $this->assertStringContainsString("Not included, the cubes, which cmd=storage-reporting-build rebuilds from events: {$p}event_7, {$p}event_7_rebuild, {$p}event_8", $out);
        $this->assertStringContainsString("Not included, the 1.x tracking tables, which cmd=v1-drop removes: {$p}request", $out);
        $this->assertStringContainsString("Included, owned by no entity: {$p}goal_event, {$p}gone, {$p}nokey", $out);

        [, $out] = $this->commandOutput(['scope' => 'application', 'dir' => $this->dir]);

        $this->assertStringContainsString("Not included, owned by no entity (scope=all includes them): {$p}goal_event, {$p}gone, {$p}nokey", $out);
    }

    /** v2 only: before the 1.x migration the tables are 1.x's. */
    public function testItIsRefusedBeforeTheMigration(): void
    {
        $schema = \OWA\Core\CoreAPI::getSetting('base', 'schema_version');

        try {
            \OWA\Core\CoreAPI::setSetting('base', 'schema_version', \OWA\Module\Base\Controller\V1DropCli::MIGRATED_SCHEMA - 1);
            $cli = $this->command(['scope' => 'all', 'dir' => $this->dir]);
        } finally {
            \OWA\Core\CoreAPI::setSetting('base', 'schema_version', $schema);
        }

        $this->assertSame('refused', $cli->getCliOutcome()['outcome']);
        $this->assertStringContainsString('mysqldump', $cli->getCliOutcome()['message']);
        $this->assertSame([], glob($this->dir . '/*'));
    }

    public function testTheCommandRefusesABadScopeOrDirectory(): void
    {
        $cli = $this->command(['scope' => 'everything', 'dir' => $this->dir]);
        $this->assertSame('failed', $cli->getCliOutcome()['outcome']);
        $this->assertSame(\OWA\Core\Controller\Cli::EXIT_USAGE, \OWA\Core\Controller\Cli::$exit_code);

        \OWA\Core\Controller\Cli::$exit_code = 0;
        $cli = $this->command(['scope' => 'all', 'dir' => \OWA\Core\Env::root() . '/modules']);
        $this->assertSame('failed', $cli->getCliOutcome()['outcome']);
        $this->assertStringContainsString('inside OWA\'s directory', $cli->getCliOutcome()['message']);
        $this->assertSame([], glob(\OWA\Core\Env::root() . '/modules/owa-*.sql.gz*'));
    }

    /** It is how a backup is taken before cmd=core-update-schema. */
    public function testItRunsWhileUpdatesArePending(): void
    {
        $this->assertFalse((new \OWA\Module\Base\Controller\BackupCli(['scope' => 'all']))->needsCurrentSchema());
    }

    /** nokey stands in for an owned table with no primary key, which no entity has today. */
    private function backup(): Backup
    {
        $b = new Backup(\OWA\Core\CoreAPI::dbSingleton(), $this->prefix,
            TableInventory::owned() + ['nokey' => Backup::APPLICATION]);
        $b->page = self::PAGE;

        return $b;
    }

    /** @return array{0: \OWA\Module\Base\Controller\BackupCli, 1: string} what it wrote */
    private function commandOutput(array $params): array
    {
        $cli = new class($params) extends \OWA\Module\Base\Controller\BackupCli {
            public array $lines = [];
            protected function write($lines, $log = null) { foreach ((array) $lines as $l) { $this->lines[] = (string) $l; } }
        };
        $cli->prefix = $this->prefix;
        $cli->action();

        return [$cli, implode("\n", $cli->lines)];
    }

    private function command(array $params): \OWA\Module\Base\Controller\BackupCli
    {
        $cli = new \OWA\Module\Base\Controller\BackupCli($params);
        $cli->prefix = $this->prefix;

        ob_start();
        try {
            $cli->action();
        } finally {
            ob_end_clean();
        }

        return $cli;
    }

    private function createFixtures(): void
    {
        $db = \OWA\Core\CoreAPI::dbSingleton();
        $p  = $this->prefix;
        $mode = (string) $db->get_row('SELECT @@session.sql_mode AS m')['m'];

        $db->query("SET SESSION sql_mode = CONCAT(@@session.sql_mode, ',NO_AUTO_VALUE_ON_ZERO')");

        try {
            $this->exec("CREATE TABLE {$p}site (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, name VARCHAR(255) NULL,"
                . " settings BLOB NULL, n INT NOT NULL DEFAULT 0, twice INT AS (n * 2) VIRTUAL,"
                . " created TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) DEFAULT CHARSET=utf8mb4");
            $this->exec("INSERT INTO {$p}site (id, name, settings, n, created) VALUES"
                . " (0, 'zero id', NULL, 1, '2026-01-02 03:04:05'),"
                . " (1, 'quote '' backslash \\\\ newline \\n tab \\t nul \\0 end', 0x00FF0A27225C, 2, '2026-06-01 00:00:00'),"
                . " (2, NULL, '', 3, '2026-06-01 00:00:00'),"
                . " (3, 'café 東京 🎉', 0x1F8B0800, 4, '2026-06-01 00:00:00')");

            $this->exec("CREATE TABLE {$p}event_raw (yyyymmdd INT NOT NULL, id BIGINT NOT NULL, v VARCHAR(20) NULL,"
                . " PRIMARY KEY (yyyymmdd, id)) PARTITION BY RANGE (yyyymmdd)"
                . " (PARTITION p1 VALUES LESS THAN (20260601), PARTITION pmax VALUES LESS THAN MAXVALUE)");
            $this->exec("CREATE TABLE {$p}nokey (a INT NULL, b VARCHAR(10) NULL)");

            $raw = [];
            $nokey = [];
            for ($i = 0; $i < self::ROWS; $i++) {
                // Two days, so paging crosses from one key prefix to the next; ids
                // at the top of BIGINT, where a key compared as a double would
                // skip or repeat rows.
                $raw[]   = sprintf("(%d, %s, %s)", $i % 2 ? 20260515 : 20260701, '92233720368547' . (75807 - $i),
                    $i % 5 ? "'v$i'" : 'NULL');
                $nokey[] = sprintf("(%d, 'b%d')", $i % 7, $i);
            }
            $this->exec("INSERT INTO {$p}event_raw VALUES " . implode(',', $raw));
            $this->exec("INSERT INTO {$p}nokey VALUES " . implode(',', $nokey));

            $this->exec("CREATE TABLE {$p}request (id BIGINT PRIMARY KEY)");
            $this->exec("INSERT INTO {$p}request VALUES (1), (2)");
            $this->exec("CREATE TABLE {$p}event_7 (id BIGINT PRIMARY KEY)");
            $this->exec("CREATE TABLE {$p}event_7_rebuild (id BIGINT PRIMARY KEY)");
            $this->exec("CREATE TABLE {$p}gone (id BIGINT PRIMARY KEY)");
            $this->exec("CREATE TABLE {$p}event_8 (id BIGINT PRIMARY KEY)");
            $this->exec("CREATE TABLE {$p}property (id BIGINT PRIMARY KEY, archived_date BIGINT NULL)");
            $this->exec("INSERT INTO {$p}property VALUES (7, NULL)");
            $this->exec("CREATE TABLE {$p}goal_event (id BIGINT PRIMARY KEY, name VARCHAR(255) NULL)");
            $this->exec("INSERT INTO {$p}goal_event VALUES (1, 'signed up')");
        } finally {
            $db->query(sprintf("SET SESSION sql_mode = '%s'", $db->prepare($mode)));
        }
    }

    private function dropFixtures(): void
    {
        $db = \OWA\Core\CoreAPI::dbSingleton();

        foreach (['site', 'event_raw', 'nokey', 'request', 'event_7', 'event_7_rebuild', 'gone', 'event_8', 'property', 'goal_event'] as $t) {
            $db->query(sprintf('DROP TABLE IF EXISTS %s%s', $this->prefix, $t));
        }
    }

    private function exec(string $sql): void
    {
        $this->assertNotFalse(\OWA\Core\CoreAPI::dbSingleton()->query($sql), $sql);
    }

    /** Applies a backup statement by statement, as `mysql` would, then puts the session back. */
    private function load(string $file): void
    {
        $db   = \OWA\Core\CoreAPI::dbSingleton();
        $keep = (array) $db->get_row('SELECT @@session.sql_mode AS m, @@session.time_zone AS z, @@session.character_set_connection AS c');
        $sql  = (string) gzdecode((string) file_get_contents($file));

        try {
            foreach (preg_split('/;\n/', $sql) as $statement) {
                $statement = trim((string) preg_replace('/^--.*$/m', '', $statement));

                if ($statement !== '') {
                    $this->exec($statement);
                }
            }
        } finally {
            $db->query(sprintf("SET SESSION sql_mode = '%s'", $db->prepare((string) $keep['m'])));
            $db->query(sprintf("SET time_zone = '%s'", $db->prepare((string) $keep['z'])));
            $db->query('SET NAMES ' . $keep['c']);
            $db->query('SET FOREIGN_KEY_CHECKS = 1');
            $db->query('SET UNIQUE_CHECKS = 1');
        }
    }

    /** @return array<string, string> table => CHECKSUM TABLE */
    private function checksums(array $tables): array
    {
        $out = [];

        foreach ($tables as $t) {
            $row = array_change_key_case((array) \OWA\Core\CoreAPI::dbSingleton()->get_row('CHECKSUM TABLE ' . $t));
            $out[$t] = (string) $row['checksum'];
        }

        return $out;
    }
}
