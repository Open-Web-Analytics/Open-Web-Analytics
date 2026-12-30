<?php

/** The Redshift page, its save, Check readiness (queued, and the command it queues), and cmd=redshift-provision. */
return [
    'redshift.optionsRedshift'       => 'OWA\\Module\\Redshift\\Controller\\OptionsRedshift',
    'redshift.optionsRedshiftUpdate' => 'OWA\\Module\\Redshift\\Controller\\OptionsRedshiftUpdate',
    'redshift.checkQueue'            => 'OWA\\Module\\Redshift\\Controller\\RedshiftCheckQueue',
    'redshift.checkCli'              => 'OWA\\Module\\Redshift\\Controller\\RedshiftCheckCli',
    'redshift.provisionCli'          => 'OWA\\Module\\Redshift\\Controller\\RedshiftProvisionCli',
    'redshift.setupStorageCli'       => 'OWA\\Module\\Redshift\\Controller\\RedshiftSetupStorageCli',
];
