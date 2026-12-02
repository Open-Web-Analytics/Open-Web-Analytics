<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

/**
 * Update061: saved 1.14 custom reports into v2's names, pre-1.13 funnels into
 * visualizations, and down() putting both back.
 *
 * On the goal tables under the names they had before Update076, which is what
 * an upgrade meets here: Update076 is rolled back first and applied again last.
 */
final class Update061Test extends TestCase
{
    private const SITE = 'update061-site';

    private const PROPERTY = '1790000000000061001';

    /** Goal slot 1 as Update025 made it on an installation still deriving 32-bit ids. */
    private const NARROW_GOAL = '2400061001';
    private const REPORT = '9200000000000005001';
    private const BROKEN = '9200000000000005002';

    private \OWA\Module\Base\Update\Update061 $update;

    private ?\OWA\Module\Base\Update\Update076 $renames = null;

    protected function setUp(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('writes reports');
        }

        $this->renames = new \OWA\Module\Base\Update\Update076();
        $this->assertTrue($this->renames->down(), 'the goal tables under their names before Update076');

        $this->update = new \OWA\Module\Base\Update\Update061();
        $this->clean();
        $this->update->up();

        $db = \OWA\Core\CoreAPI::dbSingleton();

        $db->query('INSERT INTO owa_site (id, site_id, domain, name, property_id) VALUES (?, ?, ?, ?, ?)',
            [\OWA\Core\Lib::setStringGuid(self::SITE), self::SITE, 'shop.example', 'Shop', self::PROPERTY]);
        $db->query("INSERT INTO owa_goal_event (id, property_id, name, goal_number) VALUES (?, ?, 'Signup', 1)",
            [self::NARROW_GOAL, self::PROPERTY]);

        $this->report(self::REPORT, ['title' => 'Weekly', 'widgets' => [
            ['type' => 'grid', 'query' => ['metrics' => 'visits,actions', 'dimensions' => 'source']],
        ]]);

        // A widget type 2.0 does not build: the rewrite cannot make it render.
        $this->report(self::BROKEN, ['title' => 'Odd', 'widgets' => [
            ['type' => 'sparkline', 'query' => ['metrics' => 'visits']],
        ]]);

        $goals = [1 => [
            'goal_name'   => 'Signup',
            'goal_number' => 1,
            'details'     => ['goal_url' => '/thanks', 'match_type' => 'exact', 'funnel_steps' => [
                2 => ['name' => 'Form', 'path' => '/signup', 'step_number' => 2, 'is_required' => 1],
                1 => ['name' => 'Pricing', 'path' => '/pricing', 'step_number' => 1],
            ]],
        ], 2 => ['goal_name' => 'No funnel', 'details' => ['goal_url' => '/x']]];

        $db->query("INSERT INTO owa_setting (id, module, name, scope_type, scope_id, value) VALUES (?, 'base', 'goals', 'profile', ?, ?)",
            [\OWA\Core\Lib::setStringGuid('profile|' . self::SITE . '|base|goals'), self::SITE, serialize($goals)]);
    }

    protected function tearDown(): void
    {
        if (isset($this->update)) {
            $this->clean();
            $this->update->up();
        }

        if ($this->renames) {
            $this->assertTrue($this->renames->up(), 'the goal tables renamed back');
        }
    }

    private function clean(): void
    {
        $db = \OWA\Core\CoreAPI::dbSingleton();

        foreach ($this->plans() as $plan) {
            $db->query('DELETE FROM owa_custom_report WHERE id = ?', [$plan['id']]);
        }

        $db->query('DELETE FROM owa_custom_report WHERE id IN (?, ?)', [self::REPORT, self::BROKEN]);
        $db->query("DELETE FROM owa_setting WHERE name = 'goals' AND scope_id = ?", [self::SITE]);
        $db->query('DELETE FROM owa_site WHERE site_id = ?', [self::SITE]);
        $db->query('DELETE FROM owa_goal_event WHERE property_id = ?', [self::PROPERTY]);
    }

    private function plans(): array
    {
        return array_values(array_filter($this->update->funnelPlans(), fn ($p) => $p['goal'] === 'Signup'));
    }

    private function report(string $id, array $definition): void
    {
        \OWA\Core\CoreAPI::dbSingleton()->query(
            'INSERT INTO owa_custom_report (id, name, user_id, report_type, definition) VALUES (?, ?, ?, ?, ?)',
            [$id, $definition['title'], 'owner', 'report', json_encode($definition)]);
    }

    private function row(string $id): array
    {
        return (array) \OWA\Core\CoreAPI::dbSingleton()->get_row(
            'SELECT * FROM owa_custom_report WHERE id = ?', [$id]);
    }

    public function testTheModuleRequiresIt(): void
    {
        $this->assertSame(61, $this->update->schema_version);
        $this->assertGreaterThanOrEqual(61,
            \OWA\Core\CoreAPI::serviceSingleton()->getModule('base')->required_schema_version);
    }

    public function testAReportIsRewrittenAndItsOriginalKept(): void
    {
        $original = $this->row(self::REPORT)['definition'];

        $this->assertTrue($this->update->up());

        $row = $this->row(self::REPORT);
        $definition = json_decode($row['definition'], true);

        $this->assertSame('sessions', $definition['widgets'][0]['query']['metrics']);
        $this->assertSame('sessionSource', $definition['widgets'][0]['query']['dimensions']);
        $this->assertSame($original, $row['v1_definition']);
        // As it is drawn once Update109 and Update111 have run.
        $parts = \OWA\Module\Base\Update\Update109::toParts($definition) ?? $definition;
        $this->assertSame('', \OWA\Module\Base\Classes\CustomReports::validate(\OWA\Module\Base\Update\Update111::toNew(
            $parts, static fn ($name) => \OWA\Module\Base\Classes\CustomReports::isMetric($name)) ?? $parts), 'it renders');

        $this->assertTrue($this->update->up());
        $this->assertSame($row['definition'], $this->row(self::REPORT)['definition'], 'idempotent');
    }

    public function testAReportTheRewriteCannotFixIsLeftAsItWas(): void
    {
        $before = $this->row(self::BROKEN);

        $this->assertTrue($this->update->up());

        $after = $this->row(self::BROKEN);

        $this->assertSame($before['definition'], $after['definition']);
        $this->assertNull($after['v1_definition']);
    }

    public function testAPre113FunnelBecomesAVisualization(): void
    {
        $this->assertTrue($this->update->up());

        $plan = $this->plans()[0];
        $row = $this->row($plan['id']);

        $this->assertSame('visualization', $row['report_type']);
        $this->assertSame('funnel', $row['visualization_type']);
        $this->assertSame(1, (int) $row['is_shared']);
        $this->assertSame('Signup funnel (Shop, from 1.x)', $row['name']);

        $steps = json_decode($row['definition'], true)['steps'];

        $this->assertSame(['/pricing', '/signup'], array_column(array_slice($steps, 0, 2), 'path'), 'in step order');
        $this->assertSame([1, 2, 3], array_column($steps, 'step_number'));
        $this->assertSame('Signup', $steps[2]['name']);
        $this->assertSame(self::NARROW_GOAL, (string) $steps[2]['goal_event_id'],
            'found by property and slot, whatever the width of its id');
        $this->assertStringContainsString('marked required', implode(' ', $plan['notes']));

        $this->assertCount(1, $this->plans(), 'a goal without a funnel is not one');
        $this->assertTrue($this->update->up());
        $this->assertSame($row['creation_timestamp'], $this->row($plan['id'])['creation_timestamp'], 'not re-created');
    }

    /**
     * The order of a 1.x upgrade: this runs on a table with no property_id,
     * which Update081 adds later and then gives each converted funnel its
     * Profile's Property.
     */
    public function testItsFunnelsAreMadeBeforePropertyIdAndThenGivenTheirProfilesProperty(): void
    {
        $db    = \OWA\Core\CoreAPI::dbSingleton();
        $u081  = new \OWA\Module\Base\Update\Update081();
        $kept  = [];

        // Update081's down() forgets every row's Property; put them back after.
        foreach ((array) $db->get_results('SELECT id, property_id FROM owa_custom_report WHERE property_id IS NOT NULL') as $row) {
            $kept[(string) ((array) $row)['id']] = (string) ((array) $row)['property_id'];
        }

        try {
            $this->assertTrue($u081->down(), 'the table as 1.x left it, with no property_id');

            $plan = $this->plans()[0];
            $db->query('DELETE FROM owa_custom_report WHERE id = ?', [$plan['id']]);

            $this->assertTrue($this->update->up(), 'made on the columns it knows');
            $this->assertSame('funnel', $this->row($plan['id'])['visualization_type'] ?? null);

            $this->assertTrue($u081->up());
            $this->assertSame(self::PROPERTY, (string) $this->row($plan['id'])['property_id'], "its Profile's Property");
        } finally {
            $u081->up();

            foreach ($kept as $id => $property) {
                $db->query('UPDATE owa_custom_report SET property_id = ? WHERE id = ?', [$property, $id]);
            }
        }
    }

    public function testAFunnelWhoseGoalEventDefinitionIsMissingEndsAtItsLastPage(): void
    {
        \OWA\Core\CoreAPI::dbSingleton()->query('DELETE FROM owa_goal_event WHERE property_id = ?', [self::PROPERTY]);

        $plan = $this->plans()[0];

        $this->assertSame(['/pricing', '/signup'], array_column($plan['steps'], 'path'));
        $this->assertCount(2, $plan['steps']);
        $this->assertStringContainsString('no goal event to end on', implode(' ', $plan['notes']));
    }

    public function testDownRestoresTheReportsRemovesTheFunnelsAndTheColumn(): void
    {
        $original = $this->row(self::REPORT)['definition'];

        $this->assertTrue($this->update->up());
        $this->assertTrue($this->update->down());
        $this->assertTrue($this->update->down(), 'down is idempotent');

        $this->assertSame($original, $this->row(self::REPORT)['definition']);
        $this->assertArrayNotHasKey('v1_definition', $this->row(self::REPORT));
        $this->assertSame([], $this->row($this->plans()[0]['id']));

        $this->assertTrue($this->update->up());
        $this->assertSame('sessions', json_decode($this->row(self::REPORT)['definition'], true)['widgets'][0]['query']['metrics']);
    }
}
