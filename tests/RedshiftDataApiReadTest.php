<?php

require_once __DIR__ . '/PostgresReadTest.php';
require_once __DIR__ . '/fixtures/DataApiOnPostgres.php';

use OWA\Module\Redshift\Classes\DataApiDb;

/**
 * PostgresReadTest's reads, made through DataApiDb: each statement's
 * placeholders named, NULL and '' written in, sent as Data API requests, and
 * the typed cells and folded column names of the answers made back into
 * OWA's rows. The Data API here is fixtures/DataApiOnPostgres.php, on the
 * same Postgres server.
 */
final class RedshiftDataApiReadTest extends PostgresReadTest
{
    protected static function readerOn(PostgresReader $postgres): \OWA\Core\Db
    {
        $api = DataApiOnPostgres::fromEnvironment();

        if ($api === null) {
            throw new \RuntimeException('No Postgres server for the Data API: set OWA_TEST_PGSQL_DSN, with pdo_pgsql loaded.');
        }

        return new DataApiDb(['workgroup' => 'owa-ci', 'database' => 'owa', 'region' => 'us-east-1'], $api);
    }
}
