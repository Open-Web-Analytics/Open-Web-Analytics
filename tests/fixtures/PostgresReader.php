<?php

use OWA\Module\Redshift\Classes\RedshiftDialect;
use OWA\Module\Redshift\Classes\ResultColumns;

/**
 * A connection to a Postgres server that writes and reads in RedshiftDialect,
 * for tests/PostgresReadTest.php.
 *
 * OWA_TEST_PGSQL_DSN names the server (pgsql:host=127.0.0.1;port=5432;dbname=owa),
 * OWA_TEST_PGSQL_USER and OWA_TEST_PGSQL_PASSWORD its login.
 */
final class PostgresReader extends \OWA\Core\Db\Pdo
{
    private string $pg_dsn;

    public function __construct(string $dsn, string $user, string $password)
    {
        parent::__construct('', '', '', $user, $password);

        $this->pg_dsn = $dsn;
        $this->useDialect(new RedshiftDialect());
    }

    /** A reader for the server the environment names; null when it names none. */
    public static function fromEnvironment(): ?self
    {
        $dsn = (string) getenv('OWA_TEST_PGSQL_DSN');

        if ($dsn === '' || !extension_loaded('pdo_pgsql')) {
            return null;
        }

        return new self($dsn, (string) getenv('OWA_TEST_PGSQL_USER'), (string) getenv('OWA_TEST_PGSQL_PASSWORD'));
    }

    protected function dsn()
    {
        return $this->pg_dsn;
    }

    protected function sessionSqlMode()
    {
        return null;
    }

    public function get_results($sql, array $params = [])
    {
        $rows = parent::get_results($sql, $params);

        return is_array($rows) ? ResultColumns::restoreCase($rows, (string) $sql) : $rows;
    }

    public function get_row($sql, array $params = [])
    {
        $row = parent::get_row($sql, $params);

        return is_array($row) ? ResultColumns::restoreRow($row, ResultColumns::names($sql)) : $row;
    }

    public function get_result_iterator($sql, array $params = [])
    {
        $names = ResultColumns::names($sql);

        foreach (parent::get_result_iterator($sql, $params) as $row) {
            yield ResultColumns::restoreRow($row, $names);
        }
    }
}
