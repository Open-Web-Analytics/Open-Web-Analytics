<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

use OWA\Module\Base\Controller\CubeRebuildCli;

/**
 * cmd=cube-rebuild's last line names why each partition it did not build was
 * skipped: a first build's empty years are "with no data", not "unchanged
 * since their last build".
 */
final class CubeRebuildSummaryTest extends TestCase
{
    private function skipped(array $counts): array
    {
        return $counts + array_fill_keys(array_keys(CubeRebuildCli::SKIPPED), 0);
    }

    public function testNothingSkippedSaysOnlyWhatWasBuilt(): void
    {
        $this->assertSame('84 partitions across 1 cube rebuilt.',
            CubeRebuildCli::summary(84, 1, false, $this->skipped([])));
    }

    public function testEmptyPartitionsAreSaidToHaveNoData(): void
    {
        $line = CubeRebuildCli::summary(84, 1, false, $this->skipped(['skipped_empty' => 5]));

        $this->assertSame('84 partitions across 1 cube rebuilt. Skipped: 5 with no data.', $line);
        $this->assertStringNotContainsString('unchanged', $line);
    }

    public function testEachReasonThatOccurredIsNamed(): void
    {
        $this->assertSame(
            '1 partition across 2 cubes rebuilt. Skipped: 3 with no data, 4 unchanged since their last build, '
          . '1 for today, not due yet, 2 holding days raw no longer has.',
            CubeRebuildCli::summary(1, 2, false, $this->skipped([
                'skipped_empty'     => 3,
                'skipped_unchanged' => 4,
                'skipped_not_due'   => 1,
                'skipped_kept'      => 2,
            ])));
    }

    public function testADryRunSaysSo(): void
    {
        $this->assertSame('2 partitions across 1 cube (dry run).',
            CubeRebuildCli::summary(2, 1, true, $this->skipped([])));
    }
}
