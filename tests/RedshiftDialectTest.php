<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

use OWA\Module\Base\Classes\DimensionExpression;
use OWA\Module\Redshift\Classes\RedshiftDialect;
use OWA\Module\Redshift\Classes\ResultColumns;

/**
 * RedshiftDialect's spellings and column types, and ResultColumns. What the
 * spellings answer on a server is PostgresReadTest's.
 */
final class RedshiftDialectTest extends TestCase
{
    public function testTheSubstringAndPatternTestsAreCaseBlind(): void
    {
        $d = new RedshiftDialect();

        $this->assertSame('STRPOS(LOWER(e.page_path), LOWER(?)) > 0', $d->contains('?', 'e.page_path'));
        $this->assertSame('STRPOS(LOWER(e.page_path), LOWER(?)) = 0', $d->notContains('?', 'e.page_path'));
        $this->assertSame('STRPOS(LOWER(e.page_path), LOWER(?)) = 1', $d->startsWith('?', 'e.page_path'));
        $this->assertSame("REGEXP_INSTR(e.page_path, ?, 1, 1, 0, 'i') > 0", $d->matches('e.page_path', '?'));
        $this->assertSame("REGEXP_INSTR(e.page_path, ?, 1, 1, 0, 'i') = 0", $d->notMatches('e.page_path', '?'));
    }

    public function testTextIsJoinedWithPipesAndEveryTermIsText(): void
    {
        $d = new RedshiftDialect();

        $this->assertSame("(CAST('v' AS VARCHAR(65535)) || CAST(e.id AS VARCHAR(65535)))", $d->concat(["'v'", 'e.id']));
        $this->assertSame('(CAST(a AS VARCHAR(65535)) || CHR(31) || CAST(b AS VARCHAR(65535)))', $d->groupKey(['a', 'b']));
        $this->assertSame('CAST(e.ts AS VARCHAR(65535))', $d->text('e.ts'));
    }

    public function testALiteralNeverHoldsABackslash(): void
    {
        $d = new RedshiftDialect();

        $this->assertSame("' / '", $d->literal(' / '));
        $this->assertSame("'it''s'", $d->literal("it's"));
        $this->assertSame("('a' || CHR(92) || 'b')", $d->literal('a\\b'));
    }

    public function testCalendarPartsReadTheDateFromYyyymmdd(): void
    {
        $d    = new RedshiftDialect();
        $date = "TO_DATE(CAST(e.yyyymmdd AS VARCHAR(8)), 'YYYYMMDD')";

        $this->assertSame("CAST(EXTRACT(DOW FROM $date) AS INTEGER) + 1", $d->calendarPart('dayOfWeek', 'e.yyyymmdd'));
        $this->assertSame("CAST(EXTRACT(DOY FROM $date) AS INTEGER)", $d->calendarPart('dayOfYear', 'e.yyyymmdd'));
        $this->assertSame("CAST(EXTRACT(WEEK FROM $date) AS INTEGER)", $d->calendarPart('weekOfYear', 'e.yyyymmdd'));

        $this->expectException(\InvalidArgumentException::class);
        $d->calendarPart('quarter', 'e.yyyymmdd');
    }

    /** An expression dimension written in this dialect survives the seam's second sprintf. */
    public function testExpressionDimensionsRenderInThisDialect(): void
    {
        $d = new RedshiftDialect();

        $sql = sprintf(DimensionExpression::sql(['host', 'page_path'], '\\', $d), 'e');

        $this->assertStringContainsString("CAST(('' || CHR(92) || '') AS VARCHAR(65535))", $sql);
        $this->assertStringNotContainsString('CONCAT', $sql);

        $this->assertStringContainsString("'YYYYMMDD'", sprintf(DimensionExpression::datePart('yyyymmdd', 'dayOfWeek', $d), 'e'));
    }

    public function testEveryCubeColumnHasARedshiftType(): void
    {
        $entity = \OWA\Core\CoreAPI::entityFactory('base.event');
        $types  = [];

        foreach ($entity->getColumns() as $name) {
            $types[$name] = RedshiftDialect::columnType($entity->getColumn($name)->get('data_type'));
        }

        $this->assertGreaterThan(100, count($types));
        $this->assertSame('BIGINT', $types['id']);
        $this->assertSame('INTEGER', $types['yyyymmdd']);
        $this->assertSame('SMALLINT', $types['is_entrance']);
        $this->assertSame('VARCHAR(4096)', $types['page_path'], 'MySQL counts characters, Redshift bytes');
        $this->assertSame('VARCHAR(12)', $types['currency'], 'CHAR holds single-byte characters only');
        $this->assertSame('VARCHAR(65535)', $types['next_page_path']);
    }

    public function testColumnTypes(): void
    {
        $this->assertSame('VARCHAR(65535)', RedshiftDialect::columnType('VARCHAR(20000)'), 'no longer than Redshift allows');
        $this->assertSame('DECIMAL(6,1)', RedshiftDialect::columnType('DECIMAL(6, 1)'));
        $this->assertSame('SMALLINT', RedshiftDialect::columnType('TINYINT(4)'));
        $this->assertSame('SMALLINT', RedshiftDialect::columnType('tinyint'));
        $this->assertSame('TIMESTAMP', RedshiftDialect::columnType('TIMESTAMP'));

        $this->expectException(\InvalidArgumentException::class);
        RedshiftDialect::columnType('BLOB');
    }

    public function testFoldedAliasesComeBackAsTheQueryWroteThem(): void
    {
        $sql  = 'SELECT COUNT(*) AS pageViews, CAST(x AS INTEGER) AS dayOfWeek, e.page_path AS pagePath, '
              . 'CAST(y AS VARCHAR(8)) AS v FROM (SELECT 1) AS T';
        $rows = [['pageviews' => '3', 'dayofweek' => '2', 'pagepath' => '/', 'v' => 'x', 'other' => null]];

        $this->assertSame([['pageViews' => '3', 'dayOfWeek' => '2', 'pagePath' => '/', 'v' => 'x', 'other' => null]],
            ResultColumns::restoreCase($rows, $sql));
        $this->assertSame(['pageviews' => 'pageViews', 'dayofweek' => 'dayOfWeek', 'pagepath' => 'pagePath', 't' => 'T'],
            ResultColumns::names($sql));
    }
}
