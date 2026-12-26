<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

use OWA\Module\CurrencyConversion\Classes\Conversion;
use OWA\Module\CurrencyConversion\Classes\Rates;
use OWA\Module\CurrencyConversion\Classes\RatesHealth;
use OWA\Module\CurrencyConversion\Module;

/**
 * The module's registrations: its entity, its fetch job and command, and its
 * filter listeners, each there only while the module is active. No database.
 */
final class CurrencyConversionModuleTest extends TestCase
{
    /** @var array<string, mixed> */
    private $listeners;

    protected function setUp(): void
    {
        $this->listeners = \OWA\Core\CoreAPI::getEventDispatch()->listenersByFilterType;
    }

    protected function tearDown(): void
    {
        \OWA\Core\CoreAPI::getEventDispatch()->listenersByFilterType = $this->listeners;
    }

    private static function module(): Module
    {
        return \OWA\Core\CoreAPI::moduleClassFactory('currency_conversion', 'Module');
    }

    public function testTheModule(): void
    {
        $this->assertSame('currency_conversion', Module::NAME);
        $this->assertSame(['exchange_rate'], Module::ENTITIES);
        $this->assertSame(1, (new ReflectionClass(Module::class))->getDefaultProperties()['required_schema_version']);
        $this->assertNotContains('currency_conversion', \OWA\Core\CoreAPI::getActiveModules(), 'shipped inactive');
    }

    public function testTheRatesEntity(): void
    {
        $entity = \OWA\Core\CoreAPI::entityFactory('currency_conversion.exchange_rate');

        $this->assertSame(\OWA\Core\Entity::TABLE_PREFIX . 'exchange_rate', $entity->getTableName());
        $this->assertSame(['day', 'currency', 'rate', 'source', 'fetched_at'], array_values($entity->getColumns()));
        $this->assertSame(['currency', 'day'], $entity->getCompositePrimaryKey(),
            'currency first: the lookup is one currency\'s latest day before another');
        $this->assertSame('DECIMAL(20,10)', $entity->getProperty('rate')->get('data_type'));
        $this->assertSame(\OWA\Core\Entity::BACKUP_APPLICATION, $entity->getBackupGroup());
    }

    /** A daily job of the module's, not Base's, at a time this install derives. */
    public function testTheModuleRegistersADailyFetch(): void
    {
        $jobs = (array) self::module()->scheduled_jobs;

        $this->assertArrayHasKey(Module::JOB, $jobs);

        $job = $jobs[Module::JOB];

        $this->assertSame('fetch-exchange-rates', $job['command']);
        $this->assertSame([], $job['params']);
        $this->assertSame('currency_conversion', $job['module']);
        $this->assertMatchesRegularExpression('/^\d+ \d+ \* \* \*$/', $job['schedule'], 'daily');
        $this->assertNotSame('0 0 * * *', $job['schedule']);
        $this->assertArrayNotHasKey('retry', $job, 'the recurring retry policy');
        $this->assertNotEmpty($job['description']);

        $this->assertArrayNotHasKey(Module::JOB,
            (array) \OWA\Core\CoreAPI::moduleClassFactory('base', 'Module')->scheduled_jobs);
    }

    /** The scheduler's job list is built from the loaded modules: the job is in it only while the module is. */
    public function testTheJobIsScheduledOnlyWhileTheModuleIsActive(): void
    {
        $s = \OWA\Core\CoreAPI::serviceSingleton();

        $this->assertFalse($s->getModule('currency_conversion'), 'not loaded');

        $s->loadJobs();
        $this->assertArrayNotHasKey(Module::JOB, (array) $s->getMap('scheduled_jobs'), 'inactive: no job');

        try {
            $this->assertTrue($s->loadModule(self::module()));
            $s->loadJobs();

            $this->assertSame('fetch-exchange-rates', $s->getMap('scheduled_jobs')[Module::JOB]['command'] ?? null, 'active: the job');
            $this->assertSame('currency_conversion.fetchExchangeRatesCli', $s->getCliCommandClass('fetch-exchange-rates'));

        } finally {
            unset($s->modules['currency_conversion']);
            $s->loadJobs();
        }

        $this->assertArrayNotHasKey(Module::JOB, (array) $s->getMap('scheduled_jobs'), 'deactivated: no job');
        $this->assertEmpty($s->getCliCommandClass('fetch-exchange-rates'));
    }

    public function testTheCommand(): void
    {
        $this->assertSame(['fetch-exchange-rates' => 'currency_conversion.fetchExchangeRatesCli'],
            (array) (new ReflectionProperty(Module::class, 'cli_commands'))->getValue(self::module()));

        $this->assertSame(\OWA\Module\CurrencyConversion\Controller\FetchExchangeRatesCli::class,
            \OWA\Core\CoreAPI::serviceSingleton()->getMapValue('actions', 'currency_conversion.fetchExchangeRatesCli')['class_name'] ?? null);

        $this->assertSame(\OWA\Core\ServerRole::SCHEDULER,
            \OWA\Module\CurrencyConversion\Controller\FetchExchangeRatesCli::serverRoles());

        $this->assertArrayHasKey('--history', \OWA\Module\CurrencyConversion\Controller\FetchExchangeRatesCli::params());
    }

    /** @return list<mixed> the listeners of a filter */
    private static function listenersOf(string $filter): array
    {
        $d   = \OWA\Core\CoreAPI::getEventDispatch();
        $out = [];

        foreach ($d->listenersByFilterType[$filter] ?? [] as $ids) {
            foreach ($ids as $id) {
                $out[] = $d->listeners[$id];
            }
        }

        return $out;
    }

    /** A cube kept outside OWA's database gets a copy of the rates its revenue is converted with. */
    public function testTheRatesAreACubesLookupTable(): void
    {
        $this->assertSame([['entity' => Rates::ENTITY, 'day_column' => 'day', 'lookback_days' => 10]],
            Conversion::lookupTables([]));
        $this->assertCount(2, Conversion::lookupTables([['entity' => 'other.table', 'day_column' => 'day']]), 'another module\'s kept');
        $this->assertCount(1, Conversion::lookupTables('not a list'));
    }

    public function testOnlyAWellFormedLookupTableIsListed(): void
    {
        $listeners = \OWA\Core\CoreAPI::getEventDispatch()->listenersByFilterType;

        try {
            \OWA\Core\CoreAPI::registerFilter('cube_lookup_tables', [self::class, 'lookups']);

            $this->assertSame([
                ['entity' => 'currency_conversion.exchange_rate', 'day_column' => 'day', 'lookback_days' => 10],
                ['entity' => 'other.rows', 'day_column' => 'yyyymmdd', 'lookback_days' => 0],
            ], \OWA\Module\Base\Classes\Cube\Cubes::lookupTables());
        } finally {
            \OWA\Core\CoreAPI::getEventDispatch()->listenersByFilterType = $listeners;
        }
    }

    /** @return list<mixed> */
    public static function lookups($tables): array
    {
        return [
            ['entity' => 'currency_conversion.exchange_rate', 'day_column' => 'day', 'lookback_days' => 10],
            ['entity' => 'other.rows', 'day_column' => 'yyyymmdd', 'lookback_days' => -3],
            ['entity' => 'no_dot', 'day_column' => 'day'],
            ['entity' => 'a.b; DROP', 'day_column' => 'day'],
            ['entity' => 'a.b', 'day_column' => 'day; x'],
            'not an array',
        ];
    }

    /** Building the module registers nothing on Base's filters; only registerFilters() does, which boot calls for an active module. */
    public function testTheListenersAreRegisteredOnlyForALoadedModule(): void
    {
        $listeners = [
            'currency_amount_sql'        => Conversion::class . '::amountSql',
            'currency_conversion_status' => Conversion::class . '::status',
            'system_health_sections'     => RatesHealth::class . '::sections',
            'cube_lookup_tables'         => Conversion::class . '::lookupTables',
        ];

        $module = self::module();

        foreach ($listeners as $filter => $callback) {
            $this->assertNotContains($callback, self::listenersOf($filter), $filter . ', before');
        }

        $module->registerFilters();
        $module->registerFilters();

        foreach ($listeners as $filter => $callback) {
            $this->assertSame(1, count(array_keys(self::listenersOf($filter), $callback, true)), $filter . ', once');
        }
    }

    /** Through Base's Currency::conversionStatus(), the note under the Property's currency. */
    public function testTheStatusOfTheEuro(): void
    {
        $on = 'Conversion is on: revenue in other currencies is converted at the European Central Bank\'s daily reference rate.';

        $this->assertSame('Revenue in other currencies is added as reported, without conversion.',
            \OWA\Module\Base\Classes\Currency::conversionStatus('EUR'), 'inactive: Base\'s');

        self::module()->registerFilters();

        $this->assertSame($on, \OWA\Module\Base\Classes\Currency::conversionStatus('EUR'));
        $this->assertSame($on, \OWA\Module\Base\Classes\Currency::conversionStatus('eur'));
        $this->assertSame('Revenue in other currencies is added as reported, without conversion.',
            \OWA\Module\Base\Classes\Currency::conversionStatus(''), 'no currency chosen: no answer');
    }

    public function testTheHealthSection(): void
    {
        $now = gmmktime(12, 0, 0, 12, 4, 2024);

        $ok = RatesHealth::section(20241203, ['last_status' => 'ok', 'last_message' => ''], $now);

        $this->assertSame('Exchange rates', $ok['title']);
        $this->assertSame('green', $ok['level']);
        $this->assertSame('The latest rates are for 2024-12-03.', $ok['findings'][0]['detail']);

        $this->assertSame('yellow', RatesHealth::section(20241120, null, $now)['level'], 'over a week old');

        $none = RatesHealth::section(null, null, $now);

        $this->assertSame('yellow', $none['level']);
        $this->assertSame('php cli.php cmd=fetch-exchange-rates', $none['findings'][0]['command']);

        $failed = RatesHealth::section(20241203, ['last_status' => 'failed', 'last_message' => 'Fetching x failed: 503'], $now);

        $this->assertSame('red', $failed['level']);
        $this->assertSame('The last fetch of the ECB\'s rates failed: Fetching x failed: 503', $failed['findings'][0]['detail']);
    }
}
