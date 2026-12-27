<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

use OWA\Module\Base\Update\Update113;

/**
 * Update113: no schema, only the storage-reporting-build follow-up, so rows built before
 * previous_page_path reached every event of a page get it.
 */
final class Update113Test extends TestCase
{
    public function testTheModuleRequiresIt(): void
    {
        $update = new Update113();

        $this->assertSame(113, $update->schema_version);
        $this->assertFalse($update->is_cli_mode_required);
        $this->assertGreaterThanOrEqual(113,
            \OWA\Core\CoreAPI::serviceSingleton()->getModule('base')->required_schema_version);
    }

    /** The rebuild is the run's follow-up; up() and down() change nothing. */
    public function testItNamesTheCubeRebuildAndChangesNothingItself(): void
    {
        $update = new Update113();

        $this->assertSame(
            [\OWA\Module\Base\Classes\Cube\RebuildAfterUpdate::FOLLOW_UP
                => 'Previous Page Path is empty on events other than page views'],
            $update->follow_ups);
        $this->assertTrue($update->up());
        $this->assertTrue($update->down());
    }
}
