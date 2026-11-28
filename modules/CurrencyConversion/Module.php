<?php
namespace OWA\Module\CurrencyConversion;

/**
 * Currency Conversion: the European Central Bank's daily reference rates.
 *
 * Shipped inactive. While active it has:
 *
 *   - owa_exchange_rate (Entity\ExchangeRate), created when the module is
 *     installed or activated, and kept when it is deactivated;
 *   - the daily fetch-exchange-rates job and its command (config/jobs.php,
 *     config/cli_commands.php);
 *   - a listener for Base's system_health_sections filter (its System Health
 *     section).
 */
class Module extends \OWA\Core\Module {

    const NAME = 'currency_conversion';

    const ENTITIES = [ 'exchange_rate' ];

    /** The fetch job's name. */
    const JOB = 'fetch-exchange-rates';

    /** The command the job runs. */
    const COMMAND = 'fetch-exchange-rates';

    /*
     * Declared, not set in the constructor, so cmd=version-info reads it
     * without constructing the module (Core\VersionInfo).
     */
    public $required_schema_version = 1;

    public function __construct() {

        $this->display_name = 'Currency Conversion';
        $this->group = 'reporting';
        $this->author = 'Peter Adams';
        $this->version = '1.0';
        $this->description = 'Converts revenue in other currencies to each Property\'s currency at the European Central Bank\'s daily reference rates.';
        $this->config_required = false;

        parent::__construct();
    }

    public function registerActions() {

        $this->registerActionsFromConfig();
    }

    public function registerCliCommands() {

        $this->registerCliCommandsFromConfig();
    }

    public function registerJobs() {

        $this->registerJobsFromConfig();
    }

    /**
     * Static callbacks, so a second registration of the same one is ignored
     * (EventDispatch::attachFilter()).
     */
    public function registerFilters() {

        $this->registerFilter( 'system_health_sections', Classes\RatesHealth::class . '::sections' );
    }
}
