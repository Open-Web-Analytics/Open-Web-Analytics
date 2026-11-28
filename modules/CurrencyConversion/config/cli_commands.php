<?php

/**
 * The module's CLI commands, the name typed after cmd= => the action it runs.
 * Module::registerCliCommands() registers each entry, so a command exists only
 * while the module is active.
 */
return [
    'fetch-exchange-rates' => 'currency_conversion.fetchExchangeRatesCli',
];
