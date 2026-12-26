<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

use OWA\Module\Base\Classes\Cube\Batches;

/**
 * The batches a build works through: a day at a time from the month the
 * rebuild window reaches back into, a month at a time before that, the first
 * and last cut to the dates named. The same for every store.
 */
final class CubeBatchesTest extends TestCase
{
    /** With the default seven-day window, 26 December builds December a day at a time. */
    const TODAY = 20261226;

    public function testDaysFromTheMonthTheWindowReachesBackInto(): void
    {
        $this->assertSame(20261201, Batches::dailyFrom(self::TODAY));
        $this->assertSame(20261201, Batches::dailyFrom(20270103), 'a week back from 3 January is in December');
        $this->assertSame(20270101, Batches::dailyFrom(20270108));
    }

    public function testOlderMonthsAreOneBatchEach(): void
    {
        $layout = Batches::layout(20261015, 20270101, self::TODAY);

        $this->assertSame(['name' => 'p20261001', 'start' => '20261001', 'less_than' => '20261101'], $layout[0]);
        $this->assertSame(['name' => 'p20261101', 'start' => '20261101', 'less_than' => '20261201'], $layout[1]);
        $this->assertSame(['name' => 'p20261201', 'start' => '20261201', 'less_than' => '20261202'], $layout[2]);
        $this->assertCount(2 + 31, $layout, 'two months, then every day of December');
        $this->assertSame('20270101', end($layout)['less_than']);
    }

    public function testANamedRangeIsCutToItsDays(): void
    {
        $this->assertSame([['name' => 'p20260315', 'start' => '20260315', 'less_than' => '20260316']],
            Batches::covering(20260315, 20260315, self::TODAY), 'one old day is one day, not its month');

        $this->assertSame([
            ['name' => 'p20260228', 'start' => '20260228', 'less_than' => '20260301'],
            ['name' => 'p20260301', 'start' => '20260301', 'less_than' => '20260303'],
        ], Batches::covering(20260228, 20260302, self::TODAY), 'split where the months meet');

        $this->assertSame([
            ['name' => 'p20261130', 'start' => '20261130', 'less_than' => '20261201'],
            ['name' => 'p20261201', 'start' => '20261201', 'less_than' => '20261202'],
        ], Batches::covering(20261130, 20261201, self::TODAY), 'and where the days begin');
    }

    public function testARangeThatEndsBeforeItStartsHasNoBatches(): void
    {
        $this->assertSame([], Batches::covering(20260302, 20260301, self::TODAY));
    }

    public function testDaysEitherSideCrossMonthsAndYears(): void
    {
        $this->assertSame(20251231, Batches::dayBefore(20260101));
        $this->assertSame(20260301, Batches::dayAfter(20260228));
        $this->assertSame(20270201, Batches::monthStartAfter(20261226, 2));
    }
}
