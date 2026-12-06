<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

use OWA\Module\Base\Update\Update112;

/**
 * Update112: hhmm on owa_event_raw and every cube, and a value for every raw
 * row stored before it.
 *
 * down() is not exercised here: it drops the column from EVERY cube on the
 * database the suite runs against (Update105Test says why). The schema
 * upgrade cycle rolls it back and forward.
 */
final class Update112Test extends TestCase
{
    const SITE             = 'owa-update-112-site';
    const FIXTURE_PROPERTY = 7775000000000112;

    protected function tearDown(): void
    {
        if (!owa_test_db_available()) {
            return;
        }

        $db  = \OWA\Core\CoreAPI::dbSingleton();
        $raw = \OWA\Core\CoreAPI::entityFactory('base.event_raw')->getTableName();

        $db->query(sprintf("DELETE FROM %s WHERE site_id = '%s'", $raw, $db->prepare(self::SITE)));
        $db->query(sprintf("DELETE FROM %s WHERE site_id = '%s'",
            \OWA\Core\CoreAPI::entityFactory('base.site')->getTableName(), $db->prepare(self::SITE)));
        $db->query(sprintf("DELETE FROM %s WHERE dedupe_key LIKE '%s%%'",
            \OWA\Module\Base\Classes\JobQueue::table(), Update112::JOB_KEY));

        foreach (['', '_rebuild', '_computed', '_lists'] as $suffix) {
            $db->query(sprintf('DROP TABLE IF EXISTS %s%s',
                \OWA\Module\Base\Classes\Cube\Cubes::tableFor(self::FIXTURE_PROPERTY), $suffix));
        }

        \OWA\Module\Base\Classes\Cube\Cubes::forgetExistence();
    }

    /**
     * Instants either side of both 2026 daylight-saving changes in the zone
     * the install is in, and at a local midnight, so a fixed offset or a
     * reading in UTC gets some of them wrong.
     *
     * @return int[]
     */
    private static function instants(): array
    {
        $zone = new DateTimeZone(date_default_timezone_get());
        $out  = [];

        foreach ($zone->getTransitions(gmmktime(0, 0, 0, 1, 1, 2026), gmmktime(0, 0, 0, 1, 1, 2027)) as $i => $t) {
            if ($i > 0) {
                $out[] = $t['ts'] - 60;
                $out[] = $t['ts'] + 60;
            }
        }

        $out[] = (new DateTimeImmutable('2026-06-15 00:00:00', $zone))->getTimestamp();
        $out[] = (new DateTimeImmutable('2026-06-14 23:59:00', $zone))->getTimestamp();
        $out[] = gmmktime(19, 0, 0, 1, 4, 2026);

        return $out;
    }

    public function testTheModuleRequiresIt(): void
    {
        $update = new Update112();

        $this->assertSame(112, $update->schema_version);
        $this->assertFalse($update->is_cli_mode_required);
        $this->assertSame(112, \OWA\Core\CoreAPI::serviceSingleton()->getModule('base')->required_schema_version);
    }

    /** HHMM as a number: 00:05 is 5, and the zone is the install's. */
    public function testTheTimeOfDayIsAnInteger(): void
    {
        $was = date_default_timezone_get();

        try {
            date_default_timezone_set('Asia/Kolkata');

            $this->assertSame(5, \OWA\Module\Base\Classes\TrackingEventHelpers::hhmm(gmmktime(18, 35, 0, 6, 1, 2026)));
            $this->assertSame(2359, \OWA\Module\Base\Classes\TrackingEventHelpers::hhmm(gmmktime(18, 29, 0, 6, 1, 2026)));
        } finally {
            date_default_timezone_set($was);
        }
    }

    /** Raw declares it last, as ADD COLUMN appends it, and the cube inherits it. */
    public function testTheColumnIsRawsLastAndTheCubeCarriesIt(): void
    {
        $raw  = \OWA\Core\CoreAPI::entityFactory('base.event_raw')->getColumns();
        $cube = \OWA\Core\CoreAPI::entityFactory('base.event')->getColumns();

        $this->assertSame('hhmm', end($raw));
        $this->assertContains('hhmm', $cube);
    }

    /**
     * The SQL the backfill writes with is integer arithmetic on offsets PHP
     * worked out: no zone name, nothing that needs the server's time zone
     * tables.
     */
    public function testTheSqlConvertsNothingOnTheServer(): void
    {
        $sql = Update112::hhmmSql('ts', new DateTimeZone('Europe/Berlin'),
            gmmktime(0, 0, 0, 3, 28, 2026), gmmktime(0, 0, 0, 3, 31, 2026));

        foreach (['CONVERT_TZ', 'Europe', 'Berlin', 'FROM_UNIXTIME', 'DATE_FORMAT'] as $needle) {
            $this->assertStringNotContainsString($needle, $sql);
        }

        // One change in the span, so one CASE, read once for the hour and once for the minute.
        $this->assertSame(2, substr_count($sql, 'CASE WHEN'));
        $this->assertSame(2, substr_count($sql, '>= 1774746000000000'), 'at the change, 2026-03-29 01:00 UTC');
    }

    /**
     * Against PHP, on the server: zones with daylight saving, a half-hour
     * offset, a half-hour daylight change, and none at all, each either side
     * of every 2026 change.
     */
    public function testTheSqlAgreesWithPhpInEveryKindOfZone(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('evaluates the SQL on the server');
        }

        $db = \OWA\Core\CoreAPI::dbSingleton();

        foreach (['America/Los_Angeles', 'Europe/Berlin', 'Asia/Kolkata', 'Australia/Lord_Howe',
                  'America/St_Johns', 'UTC'] as $name) {

            $zone  = new DateTimeZone($name);
            $from  = gmmktime(0, 0, 0, 1, 1, 2026);
            $to    = gmmktime(0, 0, 0, 1, 1, 2027);
            $cases = [gmmktime(12, 0, 0, 1, 15, 2026), gmmktime(23, 59, 0, 7, 15, 2026)];

            foreach ($zone->getTransitions($from, $to) as $i => $t) {
                if ($i > 0) {
                    array_push($cases, $t['ts'] - 1, $t['ts'], $t['ts'] + 59 * 60);
                }
            }

            $select = [];

            foreach ($cases as $n => $seconds) {
                // A sub-second part, as ts has: the floor must not round it up.
                $select[] = sprintf('%s AS c%d',
                    Update112::hhmmSql((string) ($seconds * 1000000 + 999999), $zone, $from, $to), $n);
            }

            $row = (array) $db->get_row('SELECT ' . implode(', ', $select));

            foreach ($cases as $n => $seconds) {
                $want = (int) (new DateTimeImmutable('@' . $seconds))->setTimezone($zone)->format('Hi');

                $this->assertSame($want, (int) $row['c' . $n],
                    sprintf('%s at %s UTC', $name, gmdate('Y-m-d H:i:s', $seconds)));
            }
        }
    }

    /**
     * Every raw row without a value gets the one ingest would have written
     * (TrackingEventHelpers::hhmm()); a row that has one keeps it; the cubes
     * get the column; and each cube's rebuild is queued, once, from its
     * Property's first day.
     */
    public function testUpFillsRawAddsTheColumnToEveryCubeAndQueuesTheRebuild(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('writes owa_event_raw, alters the cubes and queues jobs');
        }

        $site = \OWA\Core\CoreAPI::entityFactory('base.site');
        $site->setProperties([
            'id' => self::FIXTURE_PROPERTY * 10, 'site_id' => self::SITE, 'property_id' => self::FIXTURE_PROPERTY,
            'name' => 'Update112 fixture profile', 'domain' => 'example.test',
        ]);
        $this->assertTrue((bool) $site->create(), 'creating the fixture Profile');

        $this->assertTrue((bool) \OWA\Module\Base\Classes\Cube\Cubes::create(self::FIXTURE_PROPERTY),
            'creating the fixture cube');

        $db  = \OWA\Core\CoreAPI::dbSingleton();
        $raw = \OWA\Core\CoreAPI::entityFactory('base.event_raw')->getTableName();

        $instants = self::instants();

        foreach ($instants as $i => $seconds) {
            $this->insertRaw(9120000 + $i, $seconds, null);
        }

        // Already written: left alone, so a run that stopped part way is not redone.
        $this->insertRaw(9129999, $instants[0], 1234);

        $update = new Update112();

        $this->assertTrue($update->up());
        $this->assertTrue($update->up(), 'up is idempotent');

        $rows = (array) $db->get_results(sprintf("SELECT id, ts, hhmm FROM %s WHERE site_id = '%s'",
            $raw, $db->prepare(self::SITE)));

        $this->assertCount(count($instants) + 1, $rows);

        foreach ($rows as $row) {
            $want = (int) $row['id'] === 9129999 ? 1234
                : \OWA\Module\Base\Classes\TrackingEventHelpers::hhmm(intdiv((int) $row['ts'], 1000000));

            $this->assertSame($want, (int) $row['hhmm'], 'row ' . $row['id']);
        }

        foreach (\OWA\Module\Base\Classes\Cube\Cubes::allTables() as $table) {
            $this->assertContains('hhmm', $db->listColumns($table), $table);
            $this->assertNotTrue($db->hasInstantColumns($table),
                "$table: a cube with instant columns refuses the build's partition swap");
        }

        $jobs = $this->queued();

        $this->assertCount(1, $jobs, 'one rebuild for the fixture cube, after two runs of up()');
        $this->assertSame('cube-rebuild', $jobs[0]['command']);
        $this->assertSame(
            ['property' => (string) self::FIXTURE_PROPERTY, 'from' => (string) min(array_map(
                fn($seconds) => (int) date('Ymd', $seconds), $instants))],
            json_decode($jobs[0]['params'], true));
    }

    /** A cube whose Property has no raw rows has nothing to gain from a rebuild. */
    public function testACubeWithNoRawRowsIsNotQueued(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('alters the cubes and queues jobs');
        }

        $this->assertTrue((bool) \OWA\Module\Base\Classes\Cube\Cubes::create(self::FIXTURE_PROPERTY));
        $this->insertRaw(9130000, gmmktime(12, 0, 0, 6, 1, 2026), null);

        $this->assertTrue((new Update112())->up());

        $this->assertSame([], $this->queued());
    }

    /** @return list<array<string, mixed>> the fixture cube's queued rebuilds */
    private function queued(): array
    {
        return array_values((array) \OWA\Core\CoreAPI::dbSingleton()->get_results(sprintf(
            "SELECT command, params FROM %s WHERE dedupe_key = '%s' AND status = 'pending'",
            \OWA\Module\Base\Classes\JobQueue::table(), Update112::JOB_KEY . self::FIXTURE_PROPERTY)));
    }

    private function insertRaw(int $id, int $seconds, ?int $hhmm): void
    {
        $event = \OWA\Core\CoreAPI::entityFactory('base.event_raw');

        $event->setProperties([
            'id'         => $id,
            'event_type' => 'page_view',
            'site_id'    => self::SITE,
            'visitor_id' => 7775100000000112,
            'session_id' => 8885100000000112,
            'ts'         => $seconds * 1000000 + 123456,
            'yyyymmdd'   => (int) date('Ymd', $seconds),
            'hhmm'       => $hhmm,
        ]);

        $this->assertTrue((bool) $event->create(), \OWA\Core\CoreAPI::dbSingleton()->lastQueryError());
    }
}
