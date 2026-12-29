<?php
/**
 * Redshift's folder in the S3 working area: each day's rows, written for COPY
 * and deleted once loaded (Classes\RedshiftStore), and Check access's file.
 * See Core\Module::registerS3Folder().
 */
return [
    'expire_days' => 1,
    'description' => 'Each day\'s rows, written for COPY and deleted once loaded.',
];
