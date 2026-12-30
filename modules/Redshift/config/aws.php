<?php
/**
 * What Redshift uses AWS for (Core\Module::registerAws()): the services, and
 * its folder in the S3 working area, where each day's rows are written for
 * COPY and deleted once loaded (Classes\RedshiftStore).
 */
return [
    'services'  => [ 'Redshift Serverless', 'Redshift Data API', 'S3' ],
    's3_folder' => [
        'expire_days' => 1,
        'description' => 'Each day\'s rows, written for COPY and deleted once loaded.',
    ],
];
