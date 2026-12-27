<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

require_once __DIR__ . '/CapturesLog.php';

use OWA\Module\Base\Classes\Cube\RebuildAfterUpdate;

/**
 * Cube\RebuildAfterUpdate: the storage-reporting-build update follow-up, one queued
 * rebuild per cube from its Property's first day.
 */
final class CubeRebuildAfterUpdateTest extends TestCase
{
    use CapturesLog;

    const SITE             = 'owa-rebuild-after-update-site';
    const FIXTURE_PROPERTY = 7775000000000114;

    protected function tearDown(): void
    {
        self::forgetFollowUps();

        if (!owa_test_db_available()) {
            return;
        }

        $db  = \OWA\Core\CoreAPI::dbSingleton();
        $raw = \OWA\Core\CoreAPI::entityFactory('base.event_raw')->getTableName();

        $db->query(sprintf("DELETE FROM %s WHERE site_id = '%s'", $raw, $db->prepare(self::SITE)));
        $db->query(sprintf("DELETE FROM %s WHERE site_id = '%s'",
            \OWA\Core\CoreAPI::entityFactory('base.site')->getTableName(), $db->prepare(self::SITE)));
        $db->query(sprintf("DELETE FROM %s WHERE dedupe_key LIKE '%s%%'",
            \OWA\Module\Base\Classes\JobQueue::table(), RebuildAfterUpdate::JOB_KEY));

        foreach (['', '_rebuild', '_computed', '_lists'] as $suffix) {
            $db->query(sprintf('DROP TABLE IF EXISTS %s%s',
                \OWA\Module\Base\Classes\Cube\Cubes::tableFor(self::FIXTURE_PROPERTY), $suffix));
        }

        \OWA\Module\Base\Classes\Cube\Cubes::forgetExistence();
    }

    protected function setUp(): void
    {
        self::forgetFollowUps();
    }

    /** Drop pending follow-ups without carrying them out. */
    private static function forgetFollowUps(): void
    {
        (new ReflectionProperty(\OWA\Core\UpdateFollowUps::class, 'pending'))->setValue(null, []);
    }

    public function testOneRebuildPerCubeFromItsFirstDay(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('writes owa_event_raw, creates a cube and queues jobs');
        }

        $this->fixtureProfileAndCube();

        $first = gmmktime(12, 0, 0, 3, 2, 2026);

        $this->insertRaw(9140001, $first);
        $this->insertRaw(9140002, $first + 86400 * 40);

        $log = $this->logDuring(static function () {
            RebuildAfterUpdate::queue(['Probe rows are stale']);
            RebuildAfterUpdate::queue(['Probe rows are stale']);
        });

        $jobs = $this->queued();

        $this->assertCount(1, $jobs, 'one rebuild for the fixture cube, after two calls: the dedupe key holds until it is claimed');
        $this->assertSame('storage-reporting-build', $jobs[0]['command']);
        $this->assertSame(['property' => (string) self::FIXTURE_PROPERTY, 'from' => date('Ymd', $first), 'queue-loads' => true],
            json_decode($jobs[0]['params'], true), 'its loads queued after it, as the scheduled build\'s are');
        $this->assertMatchesRegularExpression(
            '/Cube rebuilds queued: \d+\. Until they finish, on earlier days: Probe rows are stale\./', $log);
    }

    /**
     * An upgrade from before Update112 applies Update112 and Update113, and
     * the run queues each cube's rebuild once, saying both reasons.
     */
    public function testAnUpgradeThroughUpdate112And113QueuesTheRebuildOnce(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('writes owa_event_raw, creates a cube and queues jobs');
        }

        $this->fixtureProfileAndCube();
        $this->insertRaw(9140003, gmmktime(12, 0, 0, 3, 2, 2026));

        \OWA\Core\UpdateFollowUps::add(new \OWA\Module\Base\Update\Update112());
        \OWA\Core\UpdateFollowUps::add(new \OWA\Module\Base\Update\Update113());

        $out = null;
        $log = $this->logDuring(static function () use (&$out) {
            $out = \OWA\Core\UpdateFollowUps::run();
        });

        $this->assertSame([RebuildAfterUpdate::FOLLOW_UP => true], $out);
        $this->assertCount(1, $this->queued());
        $this->assertStringContainsString('on earlier days: Hour, minute and date-hour report (not set);'
            . ' Previous Page Path is empty on events other than page views.', $log);
    }

    /** A cube whose Property has no raw rows has nothing to gain from a rebuild. */
    public function testACubeWithNoRawRowsIsNotQueued(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('creates a cube and queues jobs');
        }

        $this->assertTrue((bool) \OWA\Module\Base\Classes\Cube\Cubes::create(self::FIXTURE_PROPERTY));
        $this->insertRaw(9140004, gmmktime(12, 0, 0, 6, 1, 2026));

        $this->logDuring(static function () {
            RebuildAfterUpdate::queue(['Probe rows are stale']);
        });

        $this->assertSame([], $this->queued());
    }

    private function fixtureProfileAndCube(): void
    {
        $site = \OWA\Core\CoreAPI::entityFactory('base.site');
        $site->setProperties([
            'id' => self::FIXTURE_PROPERTY * 10, 'site_id' => self::SITE, 'property_id' => self::FIXTURE_PROPERTY,
            'name' => 'RebuildAfterUpdate fixture profile', 'domain' => 'example.test',
        ]);
        $this->assertTrue((bool) $site->create(), 'creating the fixture Profile');

        $this->assertTrue((bool) \OWA\Module\Base\Classes\Cube\Cubes::create(self::FIXTURE_PROPERTY),
            'creating the fixture cube');
    }

    /** @return list<array<string, mixed>> the fixture cube's queued rebuilds */
    private function queued(): array
    {
        return array_values((array) \OWA\Core\CoreAPI::dbSingleton()->get_results(sprintf(
            "SELECT command, params FROM %s WHERE dedupe_key = '%s' AND status = 'pending'",
            \OWA\Module\Base\Classes\JobQueue::table(), RebuildAfterUpdate::JOB_KEY . self::FIXTURE_PROPERTY)));
    }

    private function insertRaw(int $id, int $seconds): void
    {
        $event = \OWA\Core\CoreAPI::entityFactory('base.event_raw');

        $event->setProperties([
            'id'         => $id,
            'event_type' => 'page_view',
            'site_id'    => self::SITE,
            'visitor_id' => 7775100000000114,
            'session_id' => 8885100000000114,
            'ts'         => $seconds * 1000000 + 123456,
            'yyyymmdd'   => (int) date('Ymd', $seconds),
        ]);

        $this->assertTrue((bool) $event->create(), \OWA\Core\CoreAPI::dbSingleton()->lastQueryError());
    }
}
