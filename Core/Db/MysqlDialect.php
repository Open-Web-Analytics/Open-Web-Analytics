<?php
namespace OWA\Core\Db;

/**
 * The MySQL dialect: its DDL vocabulary and its schema introspection.
 *
 * Split out because a driver is two separable things, and only one of them is
 * about MySQL-the-database:
 *
 *   TRANSPORT   how bytes reach the server -- mysqli, PDO, something else.
 *   DIALECT     what the SQL looks like, and how the schema is interrogated.
 *
 * Everything here is dialect. It is identical whether the statements travel over
 * mysqli or PDO, so both drivers share it rather than carrying two copies that
 * drift -- the introspection queries in particular encode real behaviour
 * (partition budgets, index shapes) that was measured once and should not be
 * re-derived per transport.
 *
 * THE CONSTANTS ARE GUARDED. Two drivers can be autoloaded in one process -- a
 * test suite covering both will do it -- and a redefinition is a PHP warning
 * that CI fails on. Same values either way, so first-definer-wins is correct.
 *
 * Loading this trait is what defines the OWA_DTD_* / OWA_SQL_* vocabulary the
 * rest of OWA compiles its SQL from, so a driver must `use` it, not merely
 * extend Db.
 */

if ( ! defined( 'OWA_DTD_BIGINT' ) ) { define('OWA_DTD_BIGINT', 'BIGINT'); }
if ( ! defined( 'OWA_DTD_INT' ) ) { define('OWA_DTD_INT', 'INT'); }
if ( ! defined( 'OWA_DTD_SMALLINT' ) ) { define('OWA_DTD_SMALLINT', 'SMALLINT'); }
if ( ! defined( 'OWA_DTD_TINYINT' ) ) { define('OWA_DTD_TINYINT', 'TINYINT(1)'); }
if ( ! defined( 'OWA_DTD_TINYINT2' ) ) { define('OWA_DTD_TINYINT2', 'TINYINT(2)'); }
if ( ! defined( 'OWA_DTD_TINYINT4' ) ) { define('OWA_DTD_TINYINT4', 'TINYINT(4)'); }
if ( ! defined( 'OWA_DTD_SERIAL' ) ) { define('OWA_DTD_SERIAL', 'SERIAL'); }
if ( ! defined( 'OWA_DTD_PRIMARY_KEY' ) ) { define('OWA_DTD_PRIMARY_KEY', 'PRIMARY KEY'); }
if ( ! defined( 'OWA_DTD_VARCHAR10' ) ) { define('OWA_DTD_VARCHAR10', 'VARCHAR(10)'); }
if ( ! defined( 'OWA_DTD_VARCHAR255' ) ) { define('OWA_DTD_VARCHAR255', 'VARCHAR(255)'); }
if ( ! defined( 'OWA_DTD_VARCHAR' ) ) { define('OWA_DTD_VARCHAR', 'VARCHAR(%s)'); }

/*
 * Widths v2's event tables declare. Concrete constants rather than
 * OWA_DTD_VARCHAR, which is a sprintf template and never a type a column
 * carries -- see Entity::textColumnTypes(). Each one has to be named in three
 * places to be fully wired: here, Entity::textColumnTypes() so an unset value
 * is written the way a text column is, and DbColumn::maxLength() so an
 * over-long value is trimmed to fit rather than silently losing its tail.
 */
if ( ! defined( 'OWA_DTD_VARCHAR16' ) ) { define('OWA_DTD_VARCHAR16', 'VARCHAR(16)'); }
if ( ! defined( 'OWA_DTD_VARCHAR24' ) ) { define('OWA_DTD_VARCHAR24', 'VARCHAR(24)'); }
if ( ! defined( 'OWA_DTD_VARCHAR32' ) ) { define('OWA_DTD_VARCHAR32', 'VARCHAR(32)'); }
if ( ! defined( 'OWA_DTD_VARCHAR45' ) ) { define('OWA_DTD_VARCHAR45', 'VARCHAR(45)'); }
if ( ! defined( 'OWA_DTD_VARCHAR64' ) ) { define('OWA_DTD_VARCHAR64', 'VARCHAR(64)'); }
if ( ! defined( 'OWA_DTD_VARCHAR128' ) ) { define('OWA_DTD_VARCHAR128', 'VARCHAR(128)'); }
if ( ! defined( 'OWA_DTD_VARCHAR512' ) ) { define('OWA_DTD_VARCHAR512', 'VARCHAR(512)'); }
if ( ! defined( 'OWA_DTD_VARCHAR1024' ) ) { define('OWA_DTD_VARCHAR1024', 'VARCHAR(1024)'); }
if ( ! defined( 'OWA_DTD_CHAR2' ) ) { define('OWA_DTD_CHAR2', 'CHAR(2)'); }
if ( ! defined( 'OWA_DTD_CHAR3' ) ) { define('OWA_DTD_CHAR3', 'CHAR(3)'); }

/*
 * A spam score (owa_event_raw.spam_score): one decimal place, up to 99999.9.
 * Numeric, so Entity::numericColumnTypes() names it and a score of 0.0 is
 * stored rather than dropped as falsy.
 */
if ( ! defined( 'OWA_DTD_DECIMAL6_1' ) ) { define('OWA_DTD_DECIMAL6_1', 'DECIMAL(6,1)'); }

/*
 * MySQL 5.7+ and MariaDB 10.2+ both have it; on either it is a text type with
 * validation, so a dialect without JSON can define this as its own text type
 * and nothing above here changes.
 */
if ( ! defined( 'OWA_DTD_JSON' ) ) { define('OWA_DTD_JSON', 'JSON'); }
if ( ! defined( 'OWA_DTD_TEXT' ) ) { define('OWA_DTD_TEXT', 'MEDIUMTEXT'); }
if ( ! defined( 'OWA_DTD_BOOLEAN' ) ) { define('OWA_DTD_BOOLEAN', 'TINYINT(1)'); }
if ( ! defined( 'OWA_DTD_TIMESTAMP' ) ) { define('OWA_DTD_TIMESTAMP', 'TIMESTAMP'); }
if ( ! defined( 'OWA_DTD_BLOB' ) ) { define('OWA_DTD_BLOB', 'BLOB'); }
if ( ! defined( 'OWA_DTD_INDEX' ) ) { define('OWA_DTD_INDEX', 'KEY'); }
if ( ! defined( 'OWA_DTD_AUTO_INCREMENT' ) ) { define('OWA_DTD_AUTO_INCREMENT', 'AUTO_INCREMENT'); }
if ( ! defined( 'OWA_DTD_NOT_NULL' ) ) { define('OWA_DTD_NOT_NULL', 'NOT NULL'); }
if ( ! defined( 'OWA_DTD_DEFAULT' ) ) { define('OWA_DTD_DEFAULT', 'DEFAULT %s'); }
if ( ! defined( 'OWA_DTD_UNIQUE' ) ) { define('OWA_DTD_UNIQUE', 'UNIQUE'); }
if ( ! defined( 'OWA_SQL_ADD_COLUMN' ) ) { define('OWA_SQL_ADD_COLUMN', 'ALTER TABLE %s ADD %s %s'); }
if ( ! defined( 'OWA_SQL_DROP_COLUMN' ) ) { define('OWA_SQL_DROP_COLUMN', 'ALTER TABLE %s DROP %s'); }
if ( ! defined( 'OWA_SQL_RENAME_COLUMN' ) ) { define('OWA_SQL_RENAME_COLUMN', 'ALTER TABLE %s CHANGE %s %s %s'); }
if ( ! defined( 'OWA_SQL_MODIFY_COLUMN' ) ) { define('OWA_SQL_MODIFY_COLUMN', 'ALTER TABLE %s MODIFY %s %s'); }
if ( ! defined( 'OWA_SQL_RENAME_TABLE' ) ) { define('OWA_SQL_RENAME_TABLE', 'ALTER TABLE %s RENAME %s'); }
if ( ! defined( 'OWA_SQL_CREATE_TABLE' ) ) { define('OWA_SQL_CREATE_TABLE', 'CREATE TABLE IF NOT EXISTS %s (%s) %s'); }
if ( ! defined( 'OWA_SQL_DROP_TABLE' ) ) { define('OWA_SQL_DROP_TABLE', 'DROP TABLE IF EXISTS %s'); }
if ( ! defined( 'OWA_SQL_SHOW_TABLE' ) ) { define('OWA_SQL_SHOW_TABLE', "show tables like '%s'"); }
if ( ! defined( 'OWA_SQL_INSERT_ROW' ) ) { define('OWA_SQL_INSERT_ROW', 'INSERT into %s (%s) VALUES (%s)'); }
if ( ! defined( 'OWA_SQL_UPDATE_ROW' ) ) { define('OWA_SQL_UPDATE_ROW', 'UPDATE %s SET %s %s'); }
/*
 * A comparison that tells case apart under a case-blind collation: column,
 * value. BINARY on the value side, so an index on the column is still used.
 * The transaction-id lookups (Classes\PurchaseDeduplication, refunds).
 */
if ( ! defined( 'OWA_SQL_EQUALS_CASE_SENSITIVE' ) ) { define('OWA_SQL_EQUALS_CASE_SENSITIVE', '%s = BINARY %s'); }

/*
 * Insert a counter row, or add to the one already there: table, columns,
 * placeholders, the key columns, the counter column. The last placeholder is
 * the amount to add, the same for every row. The placeholders may be several
 * rows', joined by "), (". MySQL finds the row by any unique key and does not
 * need the key columns; a dialect whose upsert names its conflict target
 * (ON CONFLICT (...) DO UPDATE) reads them from %4$s. Spam\Blocks uses it.
 */
if ( ! defined( 'OWA_SQL_INSERT_OR_ADD' ) ) { define('OWA_SQL_INSERT_OR_ADD',
    'INSERT INTO %1$s (%2$s) VALUES (%3$s) ON DUPLICATE KEY UPDATE %5$s = %5$s + ?'); }
if ( ! defined( 'OWA_SQL_DELETE_ROW' ) ) { define('OWA_SQL_DELETE_ROW', "DELETE from %s %s"); }
// A batch of a delete: table, WHERE condition, row count. PostgreSQL has no
// DELETE ... LIMIT and deletes by ctid from a limited SELECT. JobQueue::prune().
if ( ! defined( 'OWA_SQL_DELETE_LIMIT' ) ) { define('OWA_SQL_DELETE_LIMIT', 'DELETE FROM %s WHERE %s LIMIT %d'); }
if ( ! defined( 'OWA_SQL_DROP_INDEX' ) ) { define('OWA_SQL_DROP_INDEX', 'DROP INDEX %s ON %s'); }
if ( ! defined( 'OWA_SQL_BEGIN_TRANSACTION' ) ) { define('OWA_SQL_BEGIN_TRANSACTION', 'BEGIN'); }
if ( ! defined( 'OWA_SQL_END_TRANSACTION' ) ) { define('OWA_SQL_END_TRANSACTION', 'COMMIT'); }
if ( ! defined( 'OWA_SQL_ROLLBACK_TRANSACTION' ) ) { define('OWA_SQL_ROLLBACK_TRANSACTION', 'ROLLBACK'); }
if ( ! defined( 'OWA_DTD_TABLE_TYPE' ) ) { define('OWA_DTD_TABLE_TYPE', 'ENGINE = %s'); }
if ( ! defined( 'OWA_DTD_TABLE_TYPE_DEFAULT' ) ) { define('OWA_DTD_TABLE_TYPE_DEFAULT', 'INNODB'); }
if ( ! defined( 'OWA_DTD_TABLE_TYPE_DISK' ) ) { define('OWA_DTD_TABLE_TYPE_DISK', 'INNODB'); }
if ( ! defined( 'OWA_DTD_TABLE_TYPE_MEMORY' ) ) { define('OWA_DTD_TABLE_TYPE_MEMORY', 'MEMORY'); }
// Partitioning. A driver that cannot partition simply leaves these undefined,
// and the table is created and managed unpartitioned -- the feature is absent
// rather than broken. The syntax differs enough between platforms (Postgres
// declares the parent then creates each partition as its own table) that only
// the fragments belong here; the sequencing is in Db\Partitions.
if ( ! defined( 'OWA_DTD_PARTITION_BY_RANGE' ) ) { define('OWA_DTD_PARTITION_BY_RANGE', ' PARTITION BY RANGE (%s) (%s)'); }
if ( ! defined( 'OWA_DTD_PARTITION_LESS_THAN' ) ) { define('OWA_DTD_PARTITION_LESS_THAN', 'PARTITION %s VALUES LESS THAN (%s)'); }
if ( ! defined( 'OWA_DTD_PARTITION_MAXVALUE' ) ) { define('OWA_DTD_PARTITION_MAXVALUE', 'MAXVALUE'); }
if ( ! defined( 'OWA_SQL_DROP_PARTITION' ) ) { define('OWA_SQL_DROP_PARTITION', 'ALTER TABLE %s DROP PARTITION %s'); }
if ( ! defined( 'OWA_SQL_REORGANIZE_PARTITION' ) ) { define('OWA_SQL_REORGANIZE_PARTITION', 'ALTER TABLE %s REORGANIZE PARTITION %s INTO (%s)'); }
/*
 * The partition swap. A metadata operation: the two tablespaces change places,
 * so the cost does not grow with the row count.
 *
 * WITH VALIDATION is the default and is left on: it refuses rows that do not
 * belong in the partition's range, which is the one way a build can be wrong
 * without anything downstream noticing.
 *
 * MySQL requires the incoming table to be unpartitioned and otherwise identical
 * -- same columns in the same order, same indexes, same engine.
 * Db::createUnpartitionedCopy() builds it from the target's own DDL.
 *
 * ClickHouse spells the same operation REPLACE PARTITION.
 */
if ( ! defined( 'OWA_SQL_EXCHANGE_PARTITION' ) ) { define('OWA_SQL_EXCHANGE_PARTITION', 'ALTER TABLE %s EXCHANGE PARTITION %s WITH TABLE %s'); }
/*
 * How long a statement waits for a table's metadata lock: the wait a partition
 * change is bounded by (Db::changePartitions()). The unit is seconds, and the
 * server's default is a year.
 */
if ( ! defined( 'OWA_SQL_GET_LOCK_WAIT' ) ) { define('OWA_SQL_GET_LOCK_WAIT', 'SELECT @@SESSION.lock_wait_timeout AS seconds'); }
if ( ! defined( 'OWA_SQL_SET_LOCK_WAIT' ) ) { define('OWA_SQL_SET_LOCK_WAIT', 'SET SESSION lock_wait_timeout = %d'); }
if ( ! defined( 'OWA_SQL_SHOW_CREATE_TABLE' ) ) { define('OWA_SQL_SHOW_CREATE_TABLE', 'SHOW CREATE TABLE %s'); }
/*
 * Rebuild a table in place, keeping every row.
 *
 * The remedy for instant-added columns. MySQL 8 adds a column without touching
 * the rows, leaving row-format metadata that EXCHANGE PARTITION then refuses
 * against a freshly created staging table. FORCE rewrites the table and clears
 * it. REBUILD PARTITION does not.
 */
if ( ! defined( 'OWA_SQL_REBUILD_TABLE' ) ) { define('OWA_SQL_REBUILD_TABLE', 'ALTER TABLE %s FORCE'); }
/*
 * Add a column WITHOUT the instant algorithm, so the table stays exchangeable.
 *
 * INPLACE means "rebuild in place", which is what makes the column real in
 * every existing row instead of recording it as metadata. Online: concurrent
 * reads and writes are allowed throughout, verified with LOCK=NONE on 8.4.
 *
 * The cost is a full table rebuild, and it is unavoidable for a table that
 * EXCHANGE PARTITION compares byte for byte. Spending it here beats letting the
 * add be instant and paying for FORCE afterwards, which is the same rebuild
 * plus a window in which the pass cannot publish.
 *
 * FORCE for MariaDB, where INPLACE alone still allows INSTANT; see
 * OWA_SQL_ALTER_COLUMNS_REBUILD below.
 */
if ( ! defined( 'OWA_SQL_ADD_COLUMN_REBUILD' ) ) { define('OWA_SQL_ADD_COLUMN_REBUILD', 'ALTER TABLE %s ADD %s %s, FORCE, ALGORITHM=INPLACE'); }

/*
 * SEVERAL COLUMN CHANGES IN ONE STATEMENT, still rebuilding rather than instant.
 *
 * Registering ten custom dimensions costs ONE rebuild this way, where ten
 * separate statements would be ten rebuilds. INPLACE is not an optimisation
 * here -- the default is INSTANT, and an instant column leaves row-format
 * metadata that makes EXCHANGE PARTITION refuse the swap with error 1731, so
 * every later cube build would fail having published nothing.
 *
 * FORCE because INPLACE alone does not rule INSTANT out on MariaDB, where it
 * means "in place or better". An instant ADD there skips the row-size check a
 * CREATE TABLE applies, so a column the ALTER accepted would make the staging
 * table every build creates fail with 1118; and an instant DROP leaves the column's
 * bytes in the row, so dropping one freed no room. A forced rebuild is checked
 * like a CREATE and reclaims what it drops. On MySQL, where INPLACE already
 * rebuilds, it costs nothing extra.
 */
if ( ! defined( 'OWA_SQL_ALTER_COLUMNS_REBUILD' ) ) { define('OWA_SQL_ALTER_COLUMNS_REBUILD', 'ALTER TABLE %s %s, FORCE, ALGORITHM=INPLACE'); }

/*
 * Reading one value out of a JSON document.
 *
 * JSON_VALUE is SQL:2016 and not MySQL's alone, but the RETURNING clause and
 * what happens on a conversion error are not uniform, so it is spelled here
 * like everything else. A missing key, a JSON null and a NULL document all give
 * NULL, and so does a value that will not convert -- which is what keeps one
 * site's bad value from failing a whole partition's build.
 *
 * THE TYPED FORMS DO NOT USE RETURNING, which MariaDB's JSON_VALUE does not
 * have. Each reads the value as text, trimmed, and converts it only when it is
 * a number of that type; true and false are 1 and 0. The digit counts keep a
 * conversion inside its type's range, because an out-of-range CAST inside the
 * build's INSERT ... SELECT is an ERROR under STRICT_ALL_TABLES, not a NULL.
 * The answers match RETURNING on MySQL 8.4 except that a decimal or an
 * exponent in an INTEGER dimension is NULL rather than rounded, and an empty
 * string in a DOUBLE one is NULL rather than 0.
 *
 * Each takes the document and then the path, and uses both more than once.
 *
 * JSON_UNQUOTE(JSON_EXTRACT(...)) is NOT equivalent and must not be substituted:
 * it turns a stored JSON null into the four-character string "null".
 */
if ( ! defined( 'OWA_SQL_JSON_VALUE' ) ) { define('OWA_SQL_JSON_VALUE', "JSON_VALUE(%s, '%s')"); }
if ( ! defined( 'OWA_SQL_JSON_VALUE_SIGNED' ) ) { define('OWA_SQL_JSON_VALUE_SIGNED',
    "(CASE WHEN TRIM(JSON_VALUE(%1\$s, '%2\$s')) REGEXP '^-?[0-9]{1,18}\$' THEN CAST(TRIM(JSON_VALUE(%1\$s, '%2\$s')) AS SIGNED)"
  . " WHEN JSON_VALUE(%1\$s, '%2\$s') = 'true' THEN 1 WHEN JSON_VALUE(%1\$s, '%2\$s') = 'false' THEN 0 END)"); }
if ( ! defined( 'OWA_SQL_JSON_VALUE_UNSIGNED' ) ) { define('OWA_SQL_JSON_VALUE_UNSIGNED',
    "(CASE WHEN TRIM(JSON_VALUE(%1\$s, '%2\$s')) REGEXP '^[0-9]{1,19}\$' THEN CAST(TRIM(JSON_VALUE(%1\$s, '%2\$s')) AS UNSIGNED)"
  . " WHEN JSON_VALUE(%1\$s, '%2\$s') = 'true' THEN 1 WHEN JSON_VALUE(%1\$s, '%2\$s') = 'false' THEN 0 END)"); }
if ( ! defined( 'OWA_SQL_JSON_VALUE_DOUBLE' ) ) { define('OWA_SQL_JSON_VALUE_DOUBLE',
    "(CASE WHEN TRIM(JSON_VALUE(%1\$s, '%2\$s')) REGEXP '^-?[0-9]{1,30}(\\\\.[0-9]{1,30})?([eE][-+]?[0-9]{1,2})?\$'"
  . " THEN CAST(TRIM(JSON_VALUE(%1\$s, '%2\$s')) AS DOUBLE)"
  . " WHEN JSON_VALUE(%1\$s, '%2\$s') = 'true' THEN 1 WHEN JSON_VALUE(%1\$s, '%2\$s') = 'false' THEN 0 END)"); }
/*
 * Date parts, read from a yyyymmdd INT rather than from a timestamp.
 *
 * WHICH COLUMN THESE READ IS A CORRECTNESS DECISION, not a convenience. The
 * cube carries both `ts` (epoch microseconds, timezone-free) and `yyyymmdd`
 * (the day, written by PHP in the installation's CONFIGURED timezone). Date
 * functions applied to `ts` use the DATABASE session's timezone, which is a
 * different thing: with MySQL on UTC and OWA on America/Los_Angeles,
 * HOUR(FROM_UNIXTIME(ts/1000000)) answers 18 where the configured zone says
 * 11, and near midnight the day disagrees with the partition the row is stored
 * in.
 *
 * yyyymmdd has the zone baked in already, so a part read from it is correct by
 * construction and agrees with the `date` dimension and with the partitioning.
 *
 * Year, month, day and yearMonth are INTEGER ARITHMETIC on purpose: no date
 * type is constructed, and FLOOR/MOD are standard SQL, so those four need no
 * dialect entry at all. Only the three that genuinely need a calendar are here.
 *
 * The %% are literal percent signs for STR_TO_DATE's format, doubled because
 * these templates are consumed by sprintf.
 */
if ( ! defined( 'OWA_SQL_DATE_FROM_YYYYMMDD' ) ) { define('OWA_SQL_DATE_FROM_YYYYMMDD', "STR_TO_DATE(%s, '%%Y%%m%%d')"); }
// 1 = Sunday through 7 = Saturday, which is MySQL's numbering and therefore
// what a formatter or a report label has to assume.
if ( ! defined( 'OWA_SQL_DAY_OF_WEEK' ) ) { define('OWA_SQL_DAY_OF_WEEK', 'DAYOFWEEK(%s)'); }
if ( ! defined( 'OWA_SQL_DAY_OF_YEAR' ) ) { define('OWA_SQL_DAY_OF_YEAR', 'DAYOFYEAR(%s)'); }
// ISO-8601 week: weeks start Monday and week 1 holds the first Thursday.
if ( ! defined( 'OWA_SQL_WEEK_OF_YEAR' ) ) { define('OWA_SQL_WEEK_OF_YEAR', 'WEEKOFYEAR(%s)'); }
/*
 * Epoch MICROseconds as a local datetime, in a named timezone.
 *
 * The whole expression is the dialect's to give, like OWA_SQL_CONTAINS above:
 * PostgreSQL spells this `to_timestamp(x / 1000000) AT TIME ZONE 'zone'` and
 * SQLite has neither function, so nothing about it survives translation --
 * not the conversion, not the division, not the argument order.
 *
 * Arguments, in order: the microsecond column, then an IANA zone NAME. The
 * name rather than an offset is load-bearing, because the server resolves it
 * per row and so daylight saving is applied at the instant it changed rather
 * than at the instant the query was built.
 *
 * The UTC datetime is the epoch plus the microseconds (TIMESTAMPADD), not
 * FROM_UNIXTIME, which answers in the connection's time_zone: on a session
 * that is not UTC every hour came out shifted by its offset.
 *
 * MySQL resolves the name out of its timezone tables, which are populated by a
 * separate step at server setup. Where they are missing this returns NULL for
 * every row rather than raising anything; namedTimeZonesConvert() says which,
 * and System Health warns.
 */
if ( ! defined( 'OWA_SQL_LOCAL_DATETIME' ) ) { define('OWA_SQL_LOCAL_DATETIME', "CONVERT_TZ(TIMESTAMPADD(MICROSECOND, %s, '1970-01-01 00:00:00'), '+00:00', '%s')"); }
if ( ! defined( 'OWA_SQL_HOUR' ) ) { define('OWA_SQL_HOUR', 'HOUR(%s)'); }
if ( ! defined( 'OWA_SQL_MINUTE' ) ) { define('OWA_SQL_MINUTE', 'MINUTE(%s)'); }
// Day and hour as one sortable number, e.g. 2026092518.
if ( ! defined( 'OWA_SQL_DATE_HOUR' ) ) { define('OWA_SQL_DATE_HOUR', "DATE_FORMAT(%s, '%%Y%%m%%d%%H')"); }
if ( ! defined( 'OWA_SQL_JOIN_LEFT_OUTER' ) ) { define('OWA_SQL_JOIN_LEFT_OUTER', 'LEFT OUTER JOIN'); }
if ( ! defined( 'OWA_SQL_JOIN_RIGHT_OUTER' ) ) { define('OWA_SQL_JOIN_RIGHT_OUTER', 'RIGHT OUTER JOIN'); }
if ( ! defined( 'OWA_SQL_JOIN' ) ) { define('OWA_SQL_JOIN', 'JOIN'); }
if ( ! defined( 'OWA_SQL_DESCENDING' ) ) { define('OWA_SQL_DESCENDING', 'DESC'); }
if ( ! defined( 'OWA_SQL_ASCENDING' ) ) { define('OWA_SQL_ASCENDING', 'ASC'); }
if ( ! defined( 'OWA_SQL_REGEXP' ) ) { define('OWA_SQL_REGEXP', 'REGEXP'); }
if ( ! defined( 'OWA_SQL_NOTREGEXP' ) ) { define('OWA_SQL_NOTREGEXP', 'NOT REGEXP'); }
// A result row's group key: the parts, none NULL, joined by the unit
// separator, which no stored value holds. ResultSetManager::groupKeySql().
if ( ! defined( 'OWA_SQL_GROUP_KEY' ) ) { define('OWA_SQL_GROUP_KEY', 'CONCAT_WS(CHAR(31), %s)'); }
if ( ! defined( 'OWA_SQL_LIKE' ) ) { define('OWA_SQL_LIKE', 'LIKE'); }
// Substring containment. MySQL spells it LOCATE(needle, haystack); PostgreSQL
// has POSITION(needle IN haystack) and SQL Server CHARINDEX, so the whole
// expression is the dialect's to give -- not just the function name. The
// argument order is part of the contract: needle first, then the column.
if ( ! defined( 'OWA_SQL_CONTAINS' ) ) { define('OWA_SQL_CONTAINS', 'LOCATE(%s, %s) > 0'); }
if ( ! defined( 'OWA_SQL_NOT_CONTAINS' ) ) { define('OWA_SQL_NOT_CONTAINS', 'LOCATE(%s, %s) = 0'); }
// Prefix match, spelled as containment AT POSITION ONE rather than as LIKE
// 'x%'. LIKE would read % and _ in the value as wildcards, so a definition on
// "50% off" would quietly match far more than it says -- and escaping them is a
// thing to get wrong once per call site. Same argument order: needle, column.
if ( ! defined( 'OWA_SQL_STARTS_WITH' ) ) { define('OWA_SQL_STARTS_WITH', 'LOCATE(%s, %s) = 1'); }
// Named form. The unnamed one above lets MySQL pick the name, so repeating it
// yields site_id, site_id_2, site_id_3 rather than failing as a duplicate.
if ( ! defined( 'OWA_SQL_ADD_NAMED_INDEX' ) ) { define('OWA_SQL_ADD_NAMED_INDEX', 'ALTER TABLE %s ADD INDEX %s (%s) %s'); }
if ( ! defined( 'OWA_SQL_COUNT' ) ) { define('OWA_SQL_COUNT', 'COUNT(%s)'); }
// The first non-null of its arguments. Used by GoalEventDefinitionPredicate so a
// NULL column compares as the empty string, the way
// GoalEventDefinition::compare() sees it.
if ( ! defined( 'OWA_SQL_COALESCE' ) ) { define('OWA_SQL_COALESCE', 'COALESCE(%s, %s)'); }
if ( ! defined( 'OWA_SQL_SUM' ) ) { define('OWA_SQL_SUM', 'SUM(%s)'); }
if ( ! defined( 'OWA_SQL_DISTINCT' ) ) { define('OWA_SQL_DISTINCT', 'DISTINCT %s'); }
// The encoding NEW tables are declared with when the entity does not name one.
//
// 'utf8' is MySQL's three-byte encoding and cannot hold anything above U+FFFF.
// It is the default because it is what every existing table is, and changing it
// here would only affect tables created afterwards -- leaving one installation
// holding a mix with nothing to reconcile them.
//
// A table that wants better says so per-entity rather than per-installation.
// See Entity::setCharacterEncoding(): that is how v2 tables can be created
// as utf8mb4 alongside v1 tables that stay as they are, in the same database.
if ( ! defined( 'OWA_DTD_CHARACTER_ENCODING_UTF8' ) ) { define('OWA_DTD_CHARACTER_ENCODING_UTF8', 'utf8'); }

// The encoding the CONNECTION negotiates, which is a different question and has
// a different answer.
//
// It is not "whatever the tables are" -- tables may legitimately differ from
// each other. It is the widest thing the server understands, because the
// connection encoding is a CEILING on both directions: a four-byte character is
// mangled in transit by a three-byte connection however the destination column
// is declared.
//
// It costs the utf8 tables nothing: over a utf8mb4 connection a utf8 table still
// refuses a four-byte character, three-byte text is unaffected, and a utf8mb4
// table stores the character. Each table decides for itself.
if ( ! defined( 'OWA_DTD_CONNECTION_ENCODING' ) ) { define('OWA_DTD_CONNECTION_ENCODING', 'utf8mb4'); }
if ( ! defined( 'OWA_DTD_TABLE_CHARACTER_ENCODING' ) ) { define('OWA_DTD_TABLE_CHARACTER_ENCODING', 'CHARACTER SET = %s'); }

// The collation a utf8 table is declared with: utf8_general_ci, the one every
// existing OWA table has, because MySQL and MariaDB before 11.5 default utf8 to
// it. MariaDB 11.5 defaults utf8 to utf8mb3_uca1400_ai_ci, and a table created
// there without naming a collation -- the cube's computed table is recreated on
// every build -- would compare its text differently from the older tables and
// could not be joined to them without an "Illegal mix of collations" error.
// A table in another character set keeps the server's default collation.
if ( ! defined( 'OWA_DTD_TABLE_COLLATION' ) ) { define('OWA_DTD_TABLE_COLLATION', 'COLLATE = %s'); }
if ( ! defined( 'OWA_DTD_CHARACTER_ENCODING_UTF8_COLLATION' ) ) { define('OWA_DTD_CHARACTER_ENCODING_UTF8_COLLATION', 'utf8_general_ci'); }

/*
 * THE ROW FORMAT IS DECLARED, NOT INHERITED.
 *
 * InnoDB caps the part of a row that lives on the page at about 8,126 bytes --
 * half a 16KB page -- and the formats differ in how much of a long column they
 * can move off it. DYNAMIC leaves a 20-byte pointer; COMPACT and REDUNDANT
 * leave a 768-byte prefix of every such column inline.
 *
 * The reporting cube, with ten VARCHAR(1024) columns, is created under DYNAMIC
 * and takes 25 custom dimensions on top; under COMPACT or REDUNDANT the server
 * refuses it with error 1118. So on a server whose innodb_default_row_format is
 * not dynamic, v2's cube could not exist without this.
 *
 * The default has been dynamic since MySQL 5.7, so declaring it changes nothing
 * on an ordinary server.
 */
if ( ! defined( 'OWA_DTD_TABLE_ROW_FORMAT' ) ) { define('OWA_DTD_TABLE_ROW_FORMAT', 'ROW_FORMAT = %s'); }
if ( ! defined( 'OWA_DTD_TABLE_ROW_FORMAT_DEFAULT' ) ) { define('OWA_DTD_TABLE_ROW_FORMAT_DEFAULT', 'DYNAMIC'); }


/**
 * MySQL Data Access Class
 */

trait MysqlDialect
{
    /**
     * The variable that caps a statement's time on this server, once asked:
     * '' when it has none.
     *
     * @var string|null
     */
    private $select_time_variable = null;

    /**
     * The server's version string: "8.4.3" or "10.11.6-MariaDB"; '' when it
     * does not answer.
     *
     * @return string
     */
    public function serverVersion() {

        $row = $this->get_row( 'SELECT VERSION() AS v' );

        return is_array( $row ) ? (string) ( $row['v'] ?? '' ) : '';
    }

    /**
     * Whether the server converts a named time zone: CONVERT_TZ to
     * Europe/Berlin is not NULL. It is NULL where the server's time zone
     * tables are not loaded, and then the clock dimensions (hour, minute,
     * dateHour) are NULL on every row.
     *
     * @return bool  false also when the server does not answer
     */
    public function namedTimeZonesConvert() {

        $row = $this->get_row( "SELECT CONVERT_TZ('2026-01-01 00:00:00', '+00:00', 'Europe/Berlin') AS v" );

        return is_array( $row ) && $row['v'] !== null && $row['v'] !== '';
    }

    /**
     * Run $fn with every SELECT in it limited to $seconds, then restore the
     * session's own limit.
     *
     * For queries any report viewer shapes, whose cost the database cannot
     * bound by itself: a filter or a wide period can make one run for minutes
     * on a server that also serves other sites. MySQL calls the limit
     * max_execution_time (milliseconds, SELECT only); MariaDB calls it
     * max_statement_time (seconds). A server with neither runs $fn unlimited.
     *
     * @param int      $seconds
     * @param callable $fn
     * @return mixed   $fn's result
     */
    public function withSelectTimeLimit( $seconds, callable $fn ) {

        if ( $this->select_time_variable === null ) {

            $version = $this->serverVersion();
            $this->select_time_variable = $version === '' ? ''
                : ( stripos( $version, 'mariadb' ) !== false ? 'max_statement_time' : 'max_execution_time' );
        }

        $var = $this->select_time_variable;

        if ( $var === '' ) {

            return $fn();
        }

        $row      = $this->get_row( sprintf( 'SELECT @@SESSION.%s AS v', $var ) );
        $previous = is_array( $row ) && is_numeric( $row['v'] ) ? $row['v'] : null;
        $limit    = $var === 'max_execution_time' ? (int) $seconds * 1000 : (int) $seconds;

        if ( $previous === null
             || $this->query( sprintf( 'SET SESSION %s = %d', $var, $limit ) ) === false ) {

            return $fn();
        }

        try {

            return $fn();

        } finally {

            $this->query( sprintf( 'SET SESSION %s = %s', $var, $previous + 0 ) );
        }
    }

    /**
     * The encoding to negotiate on the connection.
     *
     * Deliberately NOT "whatever the tables are declared with" -- tables may
     * differ from one another, and the connection has to serve all of them.
     * It is a ceiling in both directions, so it is set to the widest encoding
     * and each table decides for itself underneath it.
     *
     * @return string
     */
    protected function connectionCharacterEncoding() {

        return defined( 'OWA_DTD_CONNECTION_ENCODING' )
            ? (string) OWA_DTD_CONNECTION_ENCODING
            : 'utf8mb4';
    }

    /**
     * The session sql_mode to apply on connect, or null to leave the server's.
     *
     * The default is STRICT_ALL_TABLES: without strict mode MySQL coerces instead
     * of refusing, so a value too long for its column is truncated and a
     * non-numeric value written to an integer column silently becomes 0 -- a
     * yyyymmdd of 0 makes a row invisible to reporting. A bad write fails loudly
     * instead of storing something that looks like data and is not.
     *
     * A third-party module writing through the entity layer may depend on the
     * coercion. OWA_DB_SQL_MODE in owa-config.php sets the mode:
     *
     *   define( 'OWA_DB_SQL_MODE', '' );                    // no strict mode
     *   define( 'OWA_DB_SQL_MODE', null );                  // whatever the server sets
     *   define( 'OWA_DB_SQL_MODE', 'STRICT_ALL_TABLES' );   // the default
     *
     * Chosen over null (leave the server alone) because OWA ships to hosts whose
     * configuration it does not control: an explicit mode means every install
     * behaves the way the test suite is verified to behave.
     *
     * @return string|null
     */
    protected function sessionSqlMode() {

        if ( defined( 'OWA_DB_SQL_MODE' ) ) {

            return OWA_DB_SQL_MODE;
        }

        // Env override, so a test run or a one-off CLI check can raise the mode
        // without editing a config file. Deliberately NOT a general config
        // channel -- an install sets the constant.
        $env = getenv( 'OWA_DB_SQL_MODE' );

        if ( $env !== false ) {

            return $env;
        }

        // Strict by default. See the note above; OWA_DB_SQL_MODE reverts it.
        return 'STRICT_ALL_TABLES';
    }

    /**
     * Can this driver partition tables?
     *
     * @return bool
     */
    public function supportsPartitioning() {

        return defined( 'OWA_DTD_PARTITION_BY_RANGE' );
    }

    /**
     * The partitions on a table, in range order.
     *
     * @param string $table_name
     * @return list<array{name: string, less_than: string, rows: int}>
     */
    public function listPartitions( $table_name ) {

        if ( ! preg_match( '/^[A-Za-z0-9_]+$/', (string) $table_name ) ) {

            return [];
        }

        $sql = "SELECT PARTITION_NAME AS name, PARTITION_DESCRIPTION AS less_than, TABLE_ROWS AS rows_ "
             . "FROM information_schema.PARTITIONS "
             . "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '%s' AND PARTITION_NAME IS NOT NULL "
             . "ORDER BY PARTITION_ORDINAL_POSITION";

        $rows = $this->get_results( sprintf( $sql, $table_name ) );

        $out = [];

        foreach ( (array) $rows as $row ) {

            $out[] = [
                'name'      => $row['name'],
                'less_than' => $row['less_than'],
                'rows'      => (int) $row['rows_'],
            ];
        }

        return $out;
    }

    /**
     * Whether a database exists on this server. Needs no database selected,
     * so the installer can ask before one does.
     *
     * @param string $name
     * @return bool|null null when the name cannot be one
     */
    public function databaseExists( $name ) {

        if ( ! preg_match( '/^[A-Za-z0-9_]{1,64}$/', (string) $name ) ) {

            return null;
        }

        return (bool) $this->get_row( sprintf(
            "SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = '%s'", $name ) );
    }

    /**
     * Create a database for an install, defaulting to the character set OWA
     * declares its tables with (OWA_DTD_CHARACTER_ENCODING_UTF8). Not
     * utf8mb4: a table created without naming one -- the cube's computed
     * table is -- takes the database's, and utf8mb4 quadruples what each
     * VARCHAR counts against the 65,535-byte row limit.
     *
     * @param string $name
     * @return bool
     */
    public function createDatabase( $name ) {

        if ( ! preg_match( '/^[A-Za-z0-9_]{1,64}$/', (string) $name ) ) {

            return false;
        }

        $collation = $this->tableCollation( OWA_DTD_CHARACTER_ENCODING_UTF8 );

        return $this->query( sprintf( 'CREATE DATABASE `%s` CHARACTER SET %s%s', $name, OWA_DTD_CHARACTER_ENCODING_UTF8,
            $collation !== null ? ' COLLATE ' . $collation : '' ) ) !== false;
    }

    /**
     * Drop a database -- only for one an install created this run and could
     * not use (InstallConfig).
     *
     * @param string $name
     * @return bool
     */
    public function dropDatabase( $name ) {

        if ( ! preg_match( '/^[A-Za-z0-9_]{1,64}$/', (string) $name ) ) {

            return false;
        }

        return $this->query( sprintf( 'DROP DATABASE IF EXISTS `%s`', $name ) ) !== false;
    }

    /**
     * A table's size as the server estimates it, without reading the table:
     * InnoDB's row estimate and its data plus index bytes, from
     * information_schema. MySQL 8 caches these statistics, for up to a day by
     * default (information_schema_stats_expiry), so they are "about".
     *
     * @param string $table_name
     * @return array{rows: int, bytes: int}|null  null when unknown
     */
    public function tableSize( $table_name ) {

        if ( ! preg_match( '/^[A-Za-z0-9_]+$/', (string) $table_name ) ) {

            return null;
        }

        $row = $this->get_row( sprintf( "SELECT TABLE_ROWS AS n, DATA_LENGTH + INDEX_LENGTH AS bytes "
            . "FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '%s'", $table_name ) );

        return $row ? [ 'rows' => (int) $row['n'], 'bytes' => (int) $row['bytes'] ] : null;
    }

    /**
     * The base tables whose names start with $prefix, sorted. Views are left out.
     *
     * @param string $prefix
     * @return list<string>
     */
    public function listTables( $prefix ) {

        $like = str_replace( [ '\\', '_', '%' ], [ '\\\\', '\\_', '\\%' ], (string) $prefix ) . '%';

        return array_values( array_map( static fn ( $row ) => (string) array_change_key_case( (array) $row )['t'],
            (array) $this->get_results( "SELECT TABLE_NAME AS t FROM information_schema.TABLES"
                . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND TABLE_NAME LIKE ?"
                . ' ORDER BY TABLE_NAME', [ $like ] ) ) );
    }

    /**
     * The columns an INSERT can write, in order, each with how its values are
     * written: 'binary' (bytes, as a hex literal), 'integer' (an integer
     * literal: a quoted one is compared as a double, which cannot hold a
     * BIGINT key exactly) or 'text'. A generated column cannot be written and
     * is left out; DEFAULT_GENERATED (a CURRENT_TIMESTAMP default) is an
     * ordinary column.
     *
     * @param string $table_name
     * @return array<string, string> column => binary, integer or text
     */
    public function copyableColumns( $table_name ) {

        $columns = [];
        $binary  = [ 'binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob', 'bit' ];
        $integer = [ 'tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint' ];

        foreach ( (array) $this->get_results( 'SELECT COLUMN_NAME AS c, DATA_TYPE AS d, EXTRA AS e FROM information_schema.COLUMNS'
                . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION', [ (string) $table_name ] ) as $row ) {

            $row = array_change_key_case( (array) $row );

            if ( preg_match( '/\b(VIRTUAL|STORED|PERSISTENT) GENERATED\b/i', (string) $row['e'] ) ) {

                continue;
            }

            $type = strtolower( (string) $row['d'] );

            $columns[ (string) $row['c'] ] = in_array( $type, $binary, true ) ? 'binary'
                : ( in_array( $type, $integer, true ) ? 'integer' : 'text' );
        }

        return $columns;
    }

    /**
     * @param string $table_name
     * @return list<string> the primary key's columns in order, [] when it has none
     */
    public function primaryKeyColumns( $table_name ) {

        return array_values( array_map( static fn ( $row ) => (string) array_change_key_case( (array) $row )['c'],
            (array) $this->get_results( "SELECT COLUMN_NAME AS c FROM information_schema.KEY_COLUMN_USAGE"
                . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = 'PRIMARY'"
                . ' ORDER BY ORDINAL_POSITION', [ (string) $table_name ] ) ) );
    }

    /**
     * The statement that creates a table as it is now.
     *
     * @param string $table_name
     * @return string|null
     */
    public function createTableStatement( $table_name ) {

        if ( ! preg_match( '/^[A-Za-z0-9_]+$/', (string) $table_name ) ) {

            return null;
        }

        $create = array_values( (array) $this->get_row( sprintf( 'SHOW CREATE TABLE `%s`', $table_name ) ) )[1] ?? null;

        return is_string( $create ) && $create !== '' ? $create : null;
    }

    /**
     * Run $fn with the session in UTC, so TIMESTAMP columns read as UTC, and
     * put the session's own time zone back after.
     *
     * @param callable $fn
     * @return mixed $fn's result
     */
    public function withDumpSession( callable $fn ) {

        $zone = (string) ( (array) $this->get_row( 'SELECT @@session.time_zone AS z' ) )['z'];

        $this->query( "SET time_zone = '+00:00'" );

        try {

            return $fn();

        } finally {

            if ( preg_match( '#^[A-Za-z0-9_+:/-]+$#', $zone ) ) {

                $this->query( sprintf( "SET time_zone = '%s'", $zone ) );
            }
        }
    }

    /**
     * Run $fn inside one read-only, repeatable-read snapshot, so every table
     * it reads agrees with the others.
     *
     * @param callable $fn
     * @return mixed $fn's result
     */
    public function withConsistentSnapshot( callable $fn ) {

        $this->query( 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ' );
        $this->query( 'START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY' );

        try {

            return $fn();

        } finally {

            $this->query( 'COMMIT' );
        }
    }

    /**
     * What a dump written under withDumpSession() sets before its statements,
     * and after them, for whoever loads it.
     *
     * @return array{before: string, after: string}
     */
    public function dumpPreamble() {

        $cs = (string) ( (array) $this->get_row( 'SELECT @@character_set_connection AS cs' ) )['cs'];

        return [
            'before' => sprintf( "SET NAMES %s;\n", preg_match( '/^[a-z0-9_]+$/', $cs ) ? $cs : $this->connectionCharacterEncoding() )
                . "SET FOREIGN_KEY_CHECKS = 0;\nSET UNIQUE_CHECKS = 0;\n"
                . "SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\nSET time_zone = '+00:00';\n",
            'after'  => "SET FOREIGN_KEY_CHECKS = 1;\nSET UNIQUE_CHECKS = 1;\n",
        ];
    }

    /**
     * Row count and date range within one partition.
     *
     * Reads the partition itself rather than information_schema, because
     * TABLE_ROWS is an InnoDB estimate that can be out by a wide margin -- and
     * the whole point of asking about the catch-all is to know whether real data
     * has collected there. The extension restricts the scan to that one
     * partition, and the fact tables carry an index on the partitioning column,
     * which on a partitioned table is local to each partition: the bounds are a
     * seek, not a scan.
     *
     * @param string $table_name
     * @param string $partition
     * @param string $column
     * @return array{rows: int, min: string|null, max: string|null}|null  null where it cannot be read
     */
    public function getPartitionContents( $table_name, $partition, $column = 'yyyymmdd' ) {

        foreach ( [ $table_name, $partition, $column ] as $identifier ) {

            if ( ! preg_match( '/^[A-Za-z0-9_]+$/', (string) $identifier ) ) {

                return null;
            }
        }

        $row = $this->get_row( sprintf(
            'SELECT COUNT(*) AS n, MIN(%1$s) AS lo, MAX(%1$s) AS hi FROM %2$s PARTITION (%3$s)',
            $column, $table_name, $partition
        ) );

        if ( ! $row ) {

            return null;
        }

        return [
            'rows' => (int) $row['n'],
            'min'  => $row['lo'] === null ? null : (string) $row['lo'],
            'max'  => $row['hi'] === null ? null : (string) $row['hi'],
        ];
    }

    /**
     * A table's column names, optionally only those with a prefix.
     *
     * Introspection, so it lives in the dialect. What the custom-dimension
     * reconcile needs is the AUTHORITY on which cd_ columns exist: a registry
     * row is a statement of intent and this is what a build can actually read.
     *
     * @param string $table_name
     * @param string $prefix
     * @return string[]
     */
    public function listColumns( $table_name, $prefix = '' ) {

        if ( ! preg_match( '/^[A-Za-z0-9_]+$/', (string) $table_name )
          || ( $prefix !== '' && ! preg_match( '/^[A-Za-z0-9_]+$/', (string) $prefix ) ) ) {

            return [];
        }

        // The table name is substituted FIRST and the LIKE appended after, so
        // the pattern's own % never reaches a format string.
        $sql = sprintf(
            "SELECT COLUMN_NAME AS c FROM information_schema.COLUMNS "
          . "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '%s'", $table_name );

        if ( $prefix !== '' ) {

            // The underscore is a LIKE wildcard, so an unescaped cd_ would also
            // match cdx_something.
            $sql .= " AND COLUMN_NAME LIKE '"
                  . str_replace( '_', '\\_', $prefix ) . "%'";
        }

        $sql .= ' ORDER BY ORDINAL_POSITION';

        $columns = [];

        foreach ( (array) $this->get_results( $sql ) as $row ) {

            $columns[] = (string) $row['c'];
        }

        return $columns;
    }

    /**
     * Whether a table carries instant-column history.
     *
     * Asked of InnoDB, per partition: InnoDB names each one db/table#p#name,
     * and one partition with history is enough for EXCHANGE PARTITION to
     * refuse (1731). Two counters, because the server's own answer changed:
     * INSTANT_COLS counts columns added instantly before 8.0.29 and
     * TOTAL_ROW_VERSIONS counts every instant ADD or DROP since. Which of them
     * this server has is looked up rather than inferred from its version.
     *
     * null when the server cannot say: MariaDB has no INNODB_TABLES, and a
     * table InnoDB does not list has no answer either.
     *
     * The database part of the name is matched exactly only when it is plain
     * letters, digits and underscores. InnoDB encodes anything else (a hyphen
     * becomes @002d), so such a name is matched on the table part alone; the
     * worst that can do is answer true for a same-named table in another
     * database, which costs one unneeded rebuild.
     *
     * @param string $table_name
     * @return bool|null
     */
    public function hasInstantColumns( $table_name ) {

        if ( ! preg_match( '/^[A-Za-z0-9_]+$/', (string) $table_name ) ) {

            return null;
        }

        $counters = $this->instantColumnCounters();

        if ( ! $counters ) {

            return null;
        }

        $row      = (array) $this->get_row( 'SELECT DATABASE() AS d' );
        $database = isset( $row['d'] ) ? (string) $row['d'] : '';
        $prefix   = preg_match( '/^[A-Za-z0-9_]+$/', $database )
            ? str_replace( '_', '\\_', $database ) . '/'
            : '%/';
        $like     = $prefix . str_replace( '_', '\\_', $table_name );

        $row = (array) $this->get_row( sprintf(
            "SELECT COUNT(*) AS n, SUM(%s) AS instant FROM information_schema.INNODB_TABLES "
          . "WHERE NAME LIKE '%s' OR NAME LIKE '%s#p#%%'",
            implode( ' + ', $counters ), $like, $like ) );

        if ( empty( $row['n'] ) ) {

            return null;
        }

        return (int) $row['instant'] > 0;
    }

    /**
     * The INNODB_TABLES counters this server has, asked once per process.
     *
     * @return string[]
     */
    private function instantColumnCounters() {

        static $counters = null;

        if ( $counters !== null ) {

            return $counters;
        }

        $counters = [];

        foreach ( (array) $this->get_results(
                "SELECT COLUMN_NAME AS c FROM information_schema.COLUMNS "
              . "WHERE TABLE_SCHEMA = 'information_schema' AND TABLE_NAME = 'INNODB_TABLES' "
              . "AND COLUMN_NAME IN ('INSTANT_COLS', 'TOTAL_ROW_VERSIONS')" ) as $row ) {

            $counters[] = (string) $row['c'];
        }

        sort( $counters );

        return $counters;
    }

    /**
     * Whether a table is already there.
     *
     * Schema introspection, so it lives in the dialect: the spelling is
     * MySQL's, and a query written at the call site would work here and answer
     * wrongly on any other backend.
     *
     * Used by Module::install() to tell a FRESH install from a re-run over
     * tables that already exist -- CREATE TABLE IF NOT EXISTS cannot report
     * which of the two happened, and the difference decides whether recording
     * the current schema version is a repair or a way to skip every pending
     * update.
     *
     * @param string $table_name
     * @return bool
     */
    public function tableExists( $table_name ) {

        if ( ! preg_match( '/^[A-Za-z0-9_]+$/', (string) $table_name ) ) {

            return false;
        }

        $row = $this->get_row( sprintf(
            "SELECT COUNT(*) AS n FROM information_schema.TABLES "
          . "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '%s'",
            $table_name ) );

        return ( is_array( $row ) && isset( $row['n'] ) && (int) $row['n'] > 0 );
    }

    /**
     * Is there already an index covering exactly these columns?
     *
     * Matched on the column list rather than the index name, so an index MySQL
     * named itself -- site_id, site_id_2 -- is recognised as covering site_id.
     *
     * @param  string $table_name
     * @param  string $column_name  one column, or several comma-separated
     * @return bool
     */
    public function indexExists( $table_name, $column_name ) {

        $cols = $this->normalizeIndexColumns( $column_name );

        if ( ! $cols || ! preg_match( '/^[A-Za-z0-9_]+$/', (string) $table_name ) ) {

            return false;
        }

        // Matched on the column list, which is what GROUP_CONCAT returns in
        // SEQ_IN_INDEX order, so the name MySQL happened to assign is irrelevant.
        $sql = "SELECT COUNT(*) AS n FROM ( "
             . "SELECT INDEX_NAME FROM information_schema.STATISTICS "
             . "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '%s' "
             . "GROUP BY INDEX_NAME "
             . "HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) = '%s' ) x";

        $row = $this->get_row(
            sprintf( $sql, $table_name, implode( ',', $cols ) )
        );

        return ( is_array( $row ) && isset( $row['n'] ) && (int) $row['n'] > 0 );
    }

}
