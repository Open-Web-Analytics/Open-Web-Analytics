<?php

use PHPUnit\Framework\TestCase;
use OWA\Module\Base\Update\Update111;

require_once __DIR__ . '/bootstrap_owa.php';

/**
 * Update111: saved definitions write a query as REST takes it -- filters as
 * dimensionFilters and metricFilters, metrics, dimensions and sort as lists.
 *
 * The conversion is pure and tested without a database. The update itself is
 * run against scratch copies of owa_custom_report and owa_setting, so the
 * install's own rows are neither read nor changed.
 */
final class Update111Test extends TestCase
{
    const REPORTS  = 'owa_custom_report_update111_test';
    const SETTINGS = 'owa_setting_update111_test';

    const REPORT     = '1110000000000111001';
    const ENCODED    = '1110000000000111002';
    const FUNNEL     = '1110000000000111003';
    const UNREADABLE = '1110000000000111004';
    const NEW        = '1110000000000111005';
    const MIXED      = '1110000000000111006';
    const SPACED     = '1110000000000111007';
    const VERSION    = '1110000000000111008';
    const OLDER      = '1110000000000111009';

    private Update111 $update;

    protected function setUp(): void
    {
        $this->update = new Update111();

        if (!owa_test_db_available()) {
            return;
        }

        $db = \OWA\Core\CoreAPI::dbSingleton();

        foreach ([self::REPORTS => 'base.custom_report', self::SETTINGS => 'base.setting'] as $scratch => $entity) {
            $db->query('DROP TABLE IF EXISTS ' . $scratch);
            $db->query(sprintf('CREATE TABLE %s LIKE %s', $scratch, \OWA\Core\CoreAPI::entityFactory($entity)->getTableName()));
        }

        $this->update->tables = ['base.custom_report' => self::REPORTS, 'base.setting' => self::SETTINGS];
    }

    protected function tearDown(): void
    {
        if (!owa_test_db_available()) {
            return;
        }

        foreach ([self::REPORTS, self::SETTINGS] as $scratch) {
            \OWA\Core\CoreAPI::dbSingleton()->query('DROP TABLE IF EXISTS ' . $scratch);
        }
    }

    private function requireDb(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('rewrites scratch copies of owa_custom_report and owa_setting');
        }
    }

    public function testTheModuleAsksForIt(): void
    {
        $this->assertSame(111, $this->update->schema_version);
        $this->assertGreaterThanOrEqual(111,
            \OWA\Core\CoreAPI::serviceSingleton()->getModule('base')->required_schema_version);
    }

    /** Every filter and every query a definition holds, and the report's metrics. */
    public function testEveryQueryBecomesWhatRestTakes(): void
    {
        $this->assertSame($this->newReport(), Update111::toNew($this->oldReport(), self::isMetric()));
        $this->assertSame($this->newFunnel(), Update111::toNew($this->oldFunnel(), self::isMetric()));
    }

    /** toOld() is toNew()'s inverse, and each leaves its own shape alone. */
    public function testTheInverseGivesTheDefinitionBack(): void
    {
        $this->assertSame($this->oldReport(), Update111::toOld($this->newReport()));
        $this->assertSame($this->oldFunnel(), Update111::toOld($this->newFunnel()));
        $this->assertSame($this->newReport(), Update111::toNew($this->newReport(), self::isMetric()));
        $this->assertSame($this->oldReport(), Update111::toOld($this->oldReport()));
    }

    /** dimensionFilters takes the place constraints had; metricFilters follows it. */
    public function testTheFiltersKeepTheirPlace(): void
    {
        $new = Update111::toNew(['title' => 'x', 'widgets' => [['type' => 'grid', 'constraints' => [
            ['dimension' => 'pagePath', 'value' => '/a'],
            ['dimension' => 'pageViews', 'operator' => '>', 'value' => '5'],
        ], 'title' => 'w']]], self::isMetric());

        $this->assertSame(['type', 'dimensionFilters', 'metricFilters', 'title'], array_keys($new['widgets'][0]));
        $this->assertSame([['metric' => 'pageViews', 'operator' => '>', 'value' => '5']], $new['widgets'][0]['metricFilters']);
    }

    /** A filter still text (one Update109 could not read) leaves the definition as it is. */
    public function testAFilterStillTextIsNotConverted(): void
    {
        $this->assertNull(Update111::toNew(['widgets' => [['constraints' => 'sessionMedium']]], self::isMetric()));
        $this->assertNull(Update111::rewriteUp('{"title": "x"', self::isMetric()));
    }

    /**
     * Whether down() can work the stored text out from what up() wrote: a
     * definition the application wrote, yes; metric parts between dimension
     * ones, or names with spaces, no -- that text is kept.
     */
    public function testWhatDownCannotWorkOutIsKept(): void
    {
        $plain = json_encode($this->oldReport());

        [$text, $keep] = Update111::rewriteUp($plain, self::isMetric());

        $this->assertSame(json_encode($this->newReport()), $text);
        $this->assertNull($keep);
        $this->assertSame($plain, Update111::rewriteDown($text));

        foreach ([$this->mixed(), $this->spaced()] as $definition) {

            $stored = json_encode($definition);

            [$text, $keep] = Update111::rewriteUp($stored, self::isMetric());

            $this->assertSame($stored, $keep);
            $this->assertNotSame($stored, Update111::rewriteDown($text));
        }
    }

    /** A definition stored entity-encoded is written back entity-encoded. */
    public function testTheStoredTextKeepsItsEncoding(): void
    {
        $encoded = htmlspecialchars(json_encode($this->oldReport()), ENT_QUOTES);

        [$text] = Update111::rewriteUp($encoded, self::isMetric());

        $this->assertNotSame(html_entity_decode($text, ENT_QUOTES), $text);
        $this->assertSame($encoded, Update111::rewriteDown($text));
    }

    /** Every shipped definition is written this way already, and toOld() is how it was. */
    public function testTheShippedReportsAreWrittenAsRestTakesAQuery(): void
    {
        $changed = 0;

        foreach (glob(\OWA\Core\Env::root() . '/modules/*/reports/*.json') as $file) {

            $shipped = json_decode((string) file_get_contents($file), true);

            $this->assertSame($shipped, Update111::toNew($shipped, self::isMetric()), basename($file));
            $this->assertSame($shipped, Update111::toNew(Update111::toOld($shipped), self::isMetric()), basename($file));

            $changed += (int) (Update111::toOld($shipped) !== $shipped);
        }

        $this->assertGreaterThan(30, $changed, 'no shipped definition had anything to convert, so this proves nothing');
    }

    /**
     * up() twice, then down() twice, then up() again: every row comes back
     * byte for byte, and a version of a shipped report follows the shipped
     * report's hash.
     *
     * @covers-setting base.query_text_before_111
     */
    public function testUpTwiceThenDownTwiceThenUpAgain(): void
    {
        $this->requireDb();

        $plain   = json_encode($this->oldReport());
        $encoded = htmlspecialchars($plain, ENT_QUOTES);
        $funnel  = json_encode($this->oldFunnel());
        $broken  = json_encode(['title' => 'Broken', 'widgets' => [['type' => 'grid', 'constraints' => 'sessionMedium']]]);
        $new     = json_encode($this->newReport());
        $mixed   = json_encode($this->mixed());
        $spaced  = json_encode($this->spaced());
        $hashes  = Update111::shippedHashes('referring-sites');

        $this->report(self::REPORT, $plain);
        $this->report(self::ENCODED, $encoded);
        $this->report(self::FUNNEL, $funnel, 'visualization');
        $this->report(self::UNREADABLE, $broken);
        $this->report(self::NEW, $new);
        $this->report(self::MIXED, $mixed);
        $this->report(self::SPACED, $spaced);
        $this->report(self::VERSION, $plain, 'report', 'referring-sites', $hashes['before']);
        $this->report(self::OLDER, $plain, 'report', 'referring-sites', 'an-older-default');

        $this->assertNotSame($hashes['before'], $hashes['now']);

        $before = $this->table();

        $this->assertTrue($this->update->up());
        $this->assertTrue($this->update->up(), 'twice');

        $this->assertSame($this->newReport(), json_decode($this->stored(self::REPORT), true));
        $this->assertSame($this->newReport(), json_decode(html_entity_decode($this->stored(self::ENCODED), ENT_QUOTES), true));
        $this->assertSame($this->newFunnel(), json_decode($this->stored(self::FUNNEL), true));
        $this->assertSame($broken, $this->stored(self::UNREADABLE), 'a filter still text is left');
        $this->assertSame($new, $this->stored(self::NEW));
        $this->assertSame($hashes['now'], $this->stored(self::VERSION, 'replaces_hash'),
            'a version of the shipped report as it was is of the shipped report as it is');
        $this->assertSame('an-older-default', $this->stored(self::OLDER, 'replaces_hash'));

        $this->assertTrue($this->update->down());
        $this->assertTrue($this->update->down(), 'twice');

        $after = $this->table();
        $after[self::NEW]['definition'] = $new;

        $this->assertSame(json_encode(Update111::toOld($this->newReport())), $this->table()[self::NEW]['definition'],
            'one saved this way is written as the code before writes it');
        $this->assertSame($before, $after, 'down() gives back every row up() was given');

        $this->assertTrue($this->update->up());
        $this->assertSame($this->newReport(), json_decode($this->stored(self::REPORT), true));
        $this->assertSame($hashes['now'], $this->stored(self::VERSION, 'replaces_hash'));
    }

    /** A row edited after up() is written back by toOld(), not with the text kept from before. */
    public function testDownWritesAnEditedRowAsToOldDoes(): void
    {
        $this->requireDb();

        $this->report(self::MIXED, json_encode($this->mixed()));

        $this->assertTrue($this->update->up());

        $edited = $this->newReport();
        \OWA\Core\CoreAPI::dbSingleton()->query(sprintf('UPDATE %s SET definition = ? WHERE id = ?', self::REPORTS),
            [json_encode($edited), self::MIXED]);

        $this->assertTrue($this->update->down());
        $this->assertSame(json_encode(Update111::toOld($edited)), $this->stored(self::MIXED));
    }

    /* ---------------- helpers ---------------- */

    /** @return callable(string): bool */
    private static function isMetric(): callable
    {
        return static fn ($name) => \OWA\Module\Base\Classes\CustomReports::isMetric($name);
    }

    /** A report as the editor wrote one before this update. */
    private function oldReport(): array
    {
        return [
            'title'    => 'Filtered',
            'metrics'  => 'sessions,totalUsers',
            'widgets'  => [
                ['type' => 'trend', 'query' => ['metrics' => 'sessions', 'dimensions' => 'date', 'sort' => 'date'],
                 'chartMetric' => 'sessions'],
                ['type' => 'grid', 'query' => ['metrics' => 'sessions,pageViews', 'dimensions' => 'pageTitle', 'sort' => 'pageViews-'],
                 'constraints' => [['dimension' => 'sessionMedium', 'value' => 'referral'],
                                   ['dimension' => 'pageViews', 'operator' => '>', 'value' => '5']]],
            ],
            'settings' => ['constraints' => [['dimension' => 'attributedAd', 'operator' => 'empty']]],
        ];
    }

    private function newReport(): array
    {
        return [
            'title'    => 'Filtered',
            'metrics'  => ['sessions', 'totalUsers'],
            'widgets'  => [
                ['type' => 'trend', 'query' => ['metrics' => ['sessions'], 'dimensions' => ['date'], 'sort' => [['name' => 'date']]],
                 'chartMetric' => 'sessions'],
                ['type' => 'grid', 'query' => ['metrics' => ['sessions', 'pageViews'], 'dimensions' => ['pageTitle'],
                 'sort' => [['name' => 'pageViews', 'descending' => true]]],
                 'dimensionFilters' => [['dimension' => 'sessionMedium', 'value' => 'referral']],
                 'metricFilters' => [['metric' => 'pageViews', 'operator' => '>', 'value' => '5']]],
            ],
            'settings' => ['dimensionFilters' => [['dimension' => 'attributedAd', 'operator' => 'empty']]],
        ];
    }

    private function oldFunnel(): array
    {
        return ['steps' => [['name' => 'Blog', 'kind' => 'event', 'event' => 'page_view', 'match' => 'all', 'conditions' => []]],
            'constraints' => [['dimension' => 'pagePath', 'operator' => '=@', 'value' => '/blog/']]];
    }

    private function newFunnel(): array
    {
        return ['steps' => [['name' => 'Blog', 'kind' => 'event', 'event' => 'page_view', 'match' => 'all', 'conditions' => []]],
            'dimensionFilters' => [['dimension' => 'pagePath', 'operator' => '=@', 'value' => '/blog/']]];
    }

    /** A metric part before a dimension one: toOld() puts the dimension first. */
    private function mixed(): array
    {
        return ['title' => 'Mixed', 'widgets' => [['type' => 'grid', 'query' => ['metrics' => 'pageViews'],
            'constraints' => [['dimension' => 'pageViews', 'operator' => '>', 'value' => '5'],
                              ['dimension' => 'pagePath', 'value' => '/a']]]]];
    }

    /** Names written with spaces: toOld() writes them without. */
    private function spaced(): array
    {
        return ['title' => 'Spaced', 'widgets' => [['type' => 'grid', 'query' => ['metrics' => 'sessions, pageViews']]]];
    }

    private function report(string $id, string $definition, string $type = 'report', string $replaces = '', string $hash = ''): void
    {
        $this->assertTrue((bool) \OWA\Core\CoreAPI::dbSingleton()->query(
            sprintf('INSERT INTO %s (id, name, report_type, definition, replaces, replaces_hash) VALUES (?, ?, ?, ?, ?, ?)', self::REPORTS),
            [$id, 'Update111 probe', $type, $definition, $replaces, $hash]));
    }

    private function stored(string $id, string $column = 'definition'): string
    {
        return (string) ((array) \OWA\Core\CoreAPI::dbSingleton()->get_row(
            sprintf('SELECT %s FROM %s WHERE id = ?', $column, self::REPORTS), [$id]))[$column];
    }

    /** @return array<string, array<string, mixed>> every row, every column, by id */
    private function table(): array
    {
        $rows = [];

        foreach ((array) \OWA\Core\CoreAPI::dbSingleton()->get_results(sprintf('SELECT * FROM %s ORDER BY id', self::REPORTS)) as $row) {
            $rows[(string) $row['id']] = (array) $row;
        }

        return $rows;
    }
}
