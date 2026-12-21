<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

/**
 * A setting set back to its default, or removed, loses its stored row, so the
 * next process reads the default.
 *
 * A setting read on demand (no `autoload`) is applied from its row without
 * passing through db_settings, and save() prunes only the rows boot reads:
 * its row outlived every reset, and the next process read the old value back.
 *
 * Each "process" is a fresh Settings that loads from the database.
 */
final class SettingResetRowsTest extends TestCase
{
    private const LAZY  = 'zz_reset_probe_lazy';
    private const EAGER = 'zz_reset_probe_eager';

    private const STORED = ['stage' => 'download', 'version' => '9.9.9'];

    protected function setUp(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('reads rows back from the database');
        }
    }

    protected function tearDown(): void
    {
        if (!owa_test_db_available()) {
            return;
        }

        foreach ([self::LAZY, self::EAGER, \OWA\Module\Base\Classes\AutoUpdate\Problem::SETTING] as $key) {
            $this->deleteRow($key);
        }
    }

    private function process(bool $load = true): \OWA\Module\Base\Classes\Settings
    {
        $s = new \OWA\Module\Base\Classes\Settings();
        $s->registerField('base', self::LAZY, ['storable' => true, 'default' => []]);
        $s->registerField('base', self::EAGER, ['autoload' => true, 'default' => []]);

        if ($load) {
            $s->load(1);
        }

        return $s;
    }

    private function id(string $key): string
    {
        return \OWA\Core\CoreAPI::entityFactory('base.setting')->makeId('install', '1', 'base', $key);
    }

    private function rows(string $key): int
    {
        $e = \OWA\Core\CoreAPI::entityFactory('base.setting');

        return count((array) \OWA\Core\CoreAPI::dbSingleton()->get_results(
            sprintf('SELECT id FROM %s WHERE id = ?', $e->getTableName()), [$this->id($key)]));
    }

    private function deleteRow(string $key): void
    {
        \OWA\Core\CoreAPI::entityFactory('base.setting')->delete($this->id($key));
    }

    private function stored(string $key): void
    {
        $s = $this->process();
        $this->assertTrue($s->persistSetting('base', $key, self::STORED));
        $this->assertTrue($s->save());
        $this->assertSame(1, $this->rows($key), 'the row to reset');
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function resets(): array
    {
        return [
            'on demand, default after reading it'    => [self::LAZY, 'read'],
            'on demand, default without reading it'  => [self::LAZY, 'unread'],
            'on demand, removed'                     => [self::LAZY, 'remove'],
            'at boot, default'                       => [self::EAGER, 'unread'],
            'at boot, removed'                       => [self::EAGER, 'remove'],
        ];
    }

    /**
     * @dataProvider resets
     */
    public function testAResetInALaterProcessDeletesTheRow(string $key, string $how): void
    {
        $this->stored($key);

        $s = $this->process();

        if ($how === 'read') {
            $this->assertSame(self::STORED, $s->get('base', $key));
        }

        if ($how === 'remove') {
            $s->removeSetting('base', $key);
        } else {
            $this->assertTrue($s->persistSetting('base', $key, []));
        }

        $this->assertSame([], $s->get('base', $key), 'this process');
        $this->assertTrue($s->save());

        $this->assertSame(0, $this->rows($key));
        $this->assertSame([], $this->process()->get('base', $key), 'the next process');
    }

    /** @dataProvider resets */
    public function testAResetInTheSameProcessDeletesTheRow(string $key, string $how): void
    {
        $s = $this->process();
        $this->assertTrue($s->persistSetting('base', $key, self::STORED));
        $this->assertTrue($s->save());

        if ($how === 'remove') {
            $s->removeSetting('base', $key);
        } else {
            $this->assertTrue($s->persistSetting('base', $key, []));
        }

        $this->assertTrue($s->save());

        $this->assertSame(0, $this->rows($key));
        $this->assertSame([], $this->process()->get('base', $key));
    }

    /** A process that never loaded the settings merges what is stored, and still deletes a reset key. */
    public function testAResetInAProcessThatNeverLoadedDeletesTheRow(): void
    {
        $this->stored(self::LAZY);

        $s = $this->process(false);
        $s->removeSetting('base', self::LAZY);
        $this->assertTrue($s->save());

        $this->assertSame(0, $this->rows(self::LAZY));
    }

    /** Stored again after a reset in the same process, the value is kept. */
    public function testAValueStoredAfterAResetIsKept(): void
    {
        $this->stored(self::LAZY);

        $s = $this->process();
        $this->assertTrue($s->persistSetting('base', self::LAZY, []));
        $this->assertTrue($s->persistSetting('base', self::LAZY, self::STORED));
        $this->assertTrue($s->save());

        $this->assertSame(1, $this->rows(self::LAZY));
        $this->assertSame(self::STORED, $this->process()->get('base', self::LAZY));
    }

    /**
     * Held again without persistSetting() after a removal, as an update's
     * SettingRows::hold() does, the value is written, not deleted.
     */
    public function testAValueHeldAgainDirectlyIsKept(): void
    {
        $this->stored(self::LAZY);

        $s = $this->process();
        $s->removeSetting('base', self::LAZY);
        $s->db_settings['base'][self::LAZY] = self::STORED;
        $this->assertTrue($s->save());

        $this->assertSame(1, $this->rows(self::LAZY));
        $this->assertSame(self::STORED, $this->process()->get('base', self::LAZY));
    }

    /** Resetting a key with no row is not a failure. */
    public function testResettingAKeyWithNoRowSaves(): void
    {
        $s = $this->process();
        $this->assertTrue($s->persistSetting('base', self::LAZY, []));

        $this->assertTrue($s->save());
        $this->assertSame(0, $this->rows(self::LAZY));
    }

    /**
     * The report this came from: a release check that gets past a problem
     * clears it, and the next process no longer shows it.
     */
    public function testAClearedUpdateProblemStaysCleared(): void
    {
        $problem = \OWA\Module\Base\Classes\AutoUpdate\Problem::class;
        $key     = $problem::SETTING;

        $first = new \OWA\Module\Base\Classes\Settings();
        $first->load(1);
        $this->assertTrue($first->persistSetting('base', $key, self::STORED + ['from' => '9.9.8']));
        $this->assertTrue($first->save());

        // A later process: its own Settings, standing in for the singleton
        // Problem reads and writes through, so the shared one is not saved.
        $later  = new \OWA\Module\Base\Classes\Settings();
        $later->load(1);
        $single = new ReflectionProperty(\OWA\Core\CoreAPI::class, 'config');
        $shared = $single->getValue();
        $single->setValue(null, $later);

        try {
            $this->assertNotNull($problem::stored(), 'read on demand');

            $problem::store(null);
            $this->assertTrue($later->save());
        } finally {
            $single->setValue(null, $shared);
        }

        $next = new \OWA\Module\Base\Classes\Settings();
        $next->load(1);

        $this->assertSame([], $next->get('base', $key));
        $this->assertSame(0, $this->rows($key));
    }
}
