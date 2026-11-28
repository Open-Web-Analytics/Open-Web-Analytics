<?php

/**
 * What this module stores, and what boot needs of it: nothing. Read from disk
 * before any module object exists (Core\Module::settingsRegistry()).
 *
 * is_active and schema_version are NOT here. Core\Module::settingsRegistry()
 * adds those to every module, from mechanicalSettings().
 */
return [

    'module' => 'currency_conversion',

    'settings' => [],
];
