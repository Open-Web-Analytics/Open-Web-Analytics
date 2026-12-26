<?php

/** The Redshift page, its save, and Check access (queued, and the command it queues). */
return [
    'redshift.optionsRedshift'       => 'OWA\\Module\\Redshift\\Controller\\OptionsRedshift',
    'redshift.optionsRedshiftUpdate' => 'OWA\\Module\\Redshift\\Controller\\OptionsRedshiftUpdate',
    'redshift.checkQueue'            => 'OWA\\Module\\Redshift\\Controller\\RedshiftCheckQueue',
    'redshift.checkCli'              => 'OWA\\Module\\Redshift\\Controller\\RedshiftCheckCli',
];
