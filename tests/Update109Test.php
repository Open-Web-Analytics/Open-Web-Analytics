<?php

use PHPUnit\Framework\TestCase;
use OWA\Module\Base\Update\Update109;

require_once __DIR__ . '/bootstrap_owa.php';

/**
 * Update109: saved filters are stored as parts, not as text.
 *
 * The conversion is pure and tested without a database. The update itself is
 * run up, up again, down, down again and up, against fixture rows, so the
 * database the suite runs against ends where it started.
 */
final class Update109Test extends TestCase
{
    const REPORT     = '1090000000000109001';
    const ENCODED    = '1090000000000109002';
    const FUNNEL     = '1090000000000109003';
    const UNREADABLE = '1090000000000109004';
    const PARTS      = '1090000000000109005';
    const VERSION    = '1090000000000109006';
    const OLDER      = '1090000000000109007';

    private Update109 $update;

    protected function setUp(): void
    {
        $this->update = new Update109();
    }

    protected function tearDown(): void
    {
        if (!owa_test_db_available()) {
            return;
        }

        $this->update->up();

        \OWA\Core\CoreAPI::dbSingleton()->query(
            'DELETE FROM owa_custom_report WHERE id IN (?, ?, ?, ?, ?, ?, ?)',
            [self::REPORT, self::ENCODED, self::FUNNEL, self::UNREADABLE, self::PARTS, self::VERSION, self::OLDER]);
    }

    public function testTheModuleAsksForIt(): void
    {
        $this->assertSame(109, $this->update->schema_version);
        $this->assertGreaterThanOrEqual(109,
            \OWA\Core\CoreAPI::serviceSingleton()->getModule('base')->required_schema_version);
    }

    /** Every filter a definition holds: the report's, each widget's, a funnel's. */
    public function testEveryFilterBecomesParts(): void
    {
        $this->assertSame($this->newReport(), Update109::toParts($this->oldReport()));
        $this->assertSame($this->newFunnel(), Update109::toParts($this->oldFunnel()));
    }

    /** down()'s conversion gives back exactly what up()'s was given. */
    public function testTheInverseGivesTheDefinitionBack(): void
    {
        $this->assertSame($this->oldReport(), Update109::toText($this->newReport()));
        $this->assertSame($this->oldFunnel(), Update109::toText($this->newFunnel()));
    }

    /** Parts are left as they are; text that does not parse leaves the whole definition. */
    public function testPartsAreLeftAndUnreadableTextIsNull(): void
    {
        $this->assertSame($this->newReport(), Update109::toParts($this->newReport()));
        $this->assertSame($this->oldReport(), Update109::toText($this->oldReport()));

        $broken = $this->oldReport();
        $broken['widgets'][1]['constraints'] = 'sessionMedium';

        $this->assertNull(Update109::toParts($broken));
    }

    /** A definition stored plain or entity-encoded keeps its encoding, both ways. */
    public function testTheStoredTextKeepsItsEncoding(): void
    {
        $plain   = json_encode($this->oldReport());
        $encoded = htmlspecialchars($plain, ENT_QUOTES);

        foreach ([$plain, $encoded] as $stored) {

            $up = Update109::rewriteStored($stored, true);

            $this->assertSame($this->newReport(), json_decode(html_entity_decode($up, ENT_QUOTES), true));
            $this->assertSame($stored, Update109::rewriteStored($up, false), 'down() gives back the bytes up() was given');
        }

        $this->assertStringContainsString('&quot;notEmpty&quot;', Update109::rewriteStored($encoded, true),
            'an entity-encoded definition stays entity-encoded');

        $none = json_encode(['title' => 'No filter', 'widgets' => [['type' => 'grid']]]);

        $this->assertSame($none, Update109::rewriteStored($none, true));
        $this->assertNull(Update109::rewriteStored('{"title": "x"', true));
    }

    /** The text each SHIPPED_TEXT report gave is what its parts are written back as. */
    public function testTheShippedReportsGaveTheirFilterAsThisText(): void
    {
        foreach (Update109::SHIPPED_TEXT as $id => $text) {

            $shipped = \OWA\Module\Base\Classes\ReportOverrides::shipped($id);

            $this->assertNotNull($shipped, $id);
            $this->assertSame($text, \OWA\Module\Base\Classes\ConstraintParts::toText($shipped['settings']['constraints']), $id);
        }
    }

    public function testUpTwiceThenDownTwiceThenUpAgain(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('rewrites owa_custom_report');
        }

        $plain   = json_encode($this->oldReport());
        $encoded = htmlspecialchars($plain, ENT_QUOTES);
        $funnel  = json_encode($this->oldFunnel());
        $broken  = json_encode(['title' => 'Broken', 'widgets' => [['type' => 'grid', 'constraints' => 'sessionMedium']]]);
        $parts   = json_encode($this->newReport());
        $hashes  = Update109::shippedHashes('referring-sites', Update109::SHIPPED_TEXT['referring-sites']);

        $this->report(self::REPORT, $plain);
        $this->report(self::ENCODED, $encoded);
        $this->report(self::FUNNEL, $funnel, 'visualization');
        $this->report(self::UNREADABLE, $broken);
        $this->report(self::PARTS, $parts);
        $this->report(self::VERSION, $plain, 'report', 'referring-sites', $hashes['text']);
        $this->report(self::OLDER, $plain, 'report', 'referring-sites', 'an-older-default');

        $this->assertNotSame($hashes['text'], $hashes['parts']);

        $this->assertTrue($this->update->up());
        $this->assertTrue($this->update->up(), 'twice');

        $this->assertSame($this->newReport(), json_decode($this->stored(self::REPORT), true));
        $this->assertSame($this->newReport(), json_decode(html_entity_decode($this->stored(self::ENCODED), ENT_QUOTES), true));
        $this->assertSame($this->newFunnel(), json_decode($this->stored(self::FUNNEL), true));
        $this->assertSame($broken, $this->stored(self::UNREADABLE), 'a filter that does not parse is left');
        $this->assertSame($parts, $this->stored(self::PARTS));
        $this->assertSame($hashes['parts'], $this->stored(self::VERSION, 'replaces_hash'),
            'a version of the shipped report as it was is of the shipped report as it is');
        $this->assertSame('an-older-default', $this->stored(self::OLDER, 'replaces_hash'));

        $this->assertTrue($this->update->down());
        $this->assertTrue($this->update->down(), 'twice');

        $this->assertSame($plain, $this->stored(self::REPORT), 'down() gives back the bytes up() was given');
        $this->assertSame($encoded, $this->stored(self::ENCODED));
        $this->assertSame($funnel, $this->stored(self::FUNNEL));
        $this->assertSame($broken, $this->stored(self::UNREADABLE));
        $this->assertSame($plain, $this->stored(self::PARTS), 'a filter saved as parts is text for the code before');
        $this->assertSame($hashes['text'], $this->stored(self::VERSION, 'replaces_hash'));
        $this->assertSame('an-older-default', $this->stored(self::OLDER, 'replaces_hash'));

        $this->assertTrue($this->update->up());
        $this->assertSame($this->newReport(), json_decode($this->stored(self::REPORT), true));
        $this->assertSame($hashes['parts'], $this->stored(self::VERSION, 'replaces_hash'));
    }

    /** A converted report is one the builder's rules accept, and draws. */
    public function testAConvertedReportValidates(): void
    {
        $this->assertNotSame('', \OWA\Module\Base\Classes\CustomReports::validate($this->oldReport()), 'text is refused');
        $this->assertSame('', \OWA\Module\Base\Classes\CustomReports::validate($this->newReport()));
    }

    /* ---------------- helpers ---------------- */

    /** A report with a filter at the report and on two of its widgets, as the editor wrote them. */
    private function oldReport(): array
    {
        return [
            'title'    => 'Filtered',
            'widgets'  => [
                ['type' => 'trend', 'query' => ['metrics' => 'sessions', 'dimensions' => 'date', 'sort' => 'date'],
                 'chartMetric' => 'sessions'],
                ['type' => 'grid', 'query' => ['metrics' => 'sessions', 'dimensions' => 'pageTitle'],
                 'constraints' => 'sessionMedium==referral,pageTitle=@a%2Cb'],
                ['type' => 'grid', 'query' => ['metrics' => 'sessions', 'dimensions' => 'sessionSource'],
                 'constraints' => 'sessionSource!=(not set)'],
            ],
            'settings' => ['constraints' => 'attributedAd==(not set),pageViews>=2'],
        ];
    }

    private function newReport(): array
    {
        $report = $this->oldReport();

        $report['widgets'][1]['constraints'] = [
            ['dimension' => 'sessionMedium', 'value' => 'referral'],
            ['dimension' => 'pageTitle', 'operator' => '=@', 'value' => 'a,b'],
        ];
        $report['widgets'][2]['constraints'] = [['dimension' => 'sessionSource', 'operator' => 'notEmpty']];
        $report['settings']['constraints']   = [
            ['dimension' => 'attributedAd', 'operator' => 'empty'],
            ['dimension' => 'pageViews', 'operator' => '>=', 'value' => '2'],
        ];

        return $report;
    }

    private function oldFunnel(): array
    {
        return [
            'steps'       => [['name' => 'Blog', 'kind' => 'event', 'event' => 'page_view', 'match' => 'all',
                               'conditions' => [['property' => 'page_path', 'operator' => 'begins', 'value' => '/blog/']],
                               'step_number' => 1]],
            'constraints' => 'pagePath=@/blog/',
        ];
    }

    private function newFunnel(): array
    {
        $funnel = $this->oldFunnel();

        $funnel['constraints'] = [['dimension' => 'pagePath', 'operator' => '=@', 'value' => '/blog/']];

        return $funnel;
    }

    private function report(string $id, string $definition, string $type = 'report', string $replaces = '', string $hash = ''): void
    {
        $this->assertTrue((bool) \OWA\Core\CoreAPI::dbSingleton()->query(
            'INSERT INTO owa_custom_report (id, name, report_type, definition, replaces, replaces_hash) VALUES (?, ?, ?, ?, ?, ?)',
            [$id, 'Update109 probe', $type, $definition, $replaces, $hash]));
    }

    private function stored(string $id, string $column = 'definition'): string
    {
        return (string) ((array) \OWA\Core\CoreAPI::dbSingleton()->get_row(
            sprintf('SELECT %s FROM owa_custom_report WHERE id = ?', $column), [$id]))[$column];
    }
}
