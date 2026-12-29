<?php
/**
 * Base's folder in the S3 working area: the file the AWS page's Check access
 * writes and deletes (Classes\AwsStorageCheck). See Module::registerS3Folder().
 */
return [
    'expire_days' => 1,
    'description' => 'The file Check access on the AWS page writes, and deletes at once.',
];
