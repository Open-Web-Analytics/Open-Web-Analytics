<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

use OWA\Core\Db\Dialect;
use OWA\Core\Db\DriverDialect;
use OWA\Module\Base\Classes\DimensionExpression;
use OWA\Module\Base\Classes\EventPredicate;
use OWA\Module\Base\Entity\GoalEventDefinition;

/**
 * What a read of the cube writes in the dialect of the connection it runs on
 * (Db\Dialect), and what the installation's dialect writes for MySQL.
 *
 * A fake dialect marks every expression it is asked for, so a read that
 * reached for the installation's spelling instead shows up as unmarked SQL.
 * The reports themselves are asserted against the fake through a store in
 * CubeStoreTest.
 */
final class ReadDialectTest extends TestCase
{
    public function testTheInstallationsDialectIsMysqls(): void
    {
        $d = new DriverDialect();

        $this->assertSame('LOCATE(?, c) > 0', $d->contains('?', 'c'));
        $this->assertSame('LOCATE(?, c) = 0', $d->notContains('?', 'c'));
        $this->assertSame('LOCATE(?, c) = 1', $d->startsWith('?', 'c'));
        $this->assertSame('c REGEXP ?', $d->matches('c', '?'));
        $this->assertSame('c NOT REGEXP ?', $d->notMatches('c', '?'));
        $this->assertSame("CONCAT('v', c)", $d->concat(["'v'", 'c']));
        $this->assertSame('CONCAT_WS(CHAR(31), a, b)', $d->groupKey(['a', 'b']));
        $this->assertSame("DAYOFWEEK(STR_TO_DATE(e.yyyymmdd, '%Y%m%d'))", $d->calendarPart('dayOfWeek', 'e.yyyymmdd'));
        $this->assertSame("DAYOFYEAR(STR_TO_DATE(e.yyyymmdd, '%Y%m%d'))", $d->calendarPart('dayOfYear', 'e.yyyymmdd'));
        $this->assertSame("WEEKOFYEAR(STR_TO_DATE(e.yyyymmdd, '%Y%m%d'))", $d->calendarPart('weekOfYear', 'e.yyyymmdd'));

        $this->expectException(\InvalidArgumentException::class);
        $d->calendarPart('year', 'e.yyyymmdd');
    }

    public function testExpressionDimensionsAreWhatTheyWereForMysql(): void
    {
        $this->assertSame(
            "NULLIF(CONCAT(COALESCE(%1\$s.page_path,''), CASE WHEN %1\$s.page_query IS NULL OR %1\$s.page_query = '' THEN '' ELSE CONCAT('?', %1\$s.page_query) END), '')",
            DimensionExpression::sql(['page_path', 'page_query'], '?'));

        $this->assertSame("DAYOFWEEK(STR_TO_DATE(%1\$s.yyyymmdd, '%%Y%%m%%d'))",
            DimensionExpression::datePart('yyyymmdd', 'dayOfWeek'));
    }

    public function testExpressionDimensionsAreWrittenInTheDialectGiven(): void
    {
        $fake = new ReadDialectTestFake();

        $this->assertSame(
            "NULLIF(concat<COALESCE(%1\$s.page_path,'')|CASE WHEN %1\$s.page_query IS NULL OR %1\$s.page_query = '' THEN '' ELSE concat<'?'|%1\$s.page_query> END>, '')",
            DimensionExpression::sql(['page_path', 'page_query'], '?', $fake));

        $this->assertSame('weekOfYear<%1$s.yyyymmdd>', DimensionExpression::datePart('yyyymmdd', 'weekOfYear', $fake));

        // Integer arithmetic needs no dialect.
        $this->assertSame(DimensionExpression::datePart('yyyymmdd', 'month'),
            DimensionExpression::datePart('yyyymmdd', 'month', $fake));
    }

    public function testARegisteredEntryRendersAgainFromWhatItKeeps(): void
    {
        $fake = new ReadDialectTestFake();
        $all  = \OWA\Core\CoreAPI::getAllDimensions();

        $this->assertSame(DimensionExpression::sql(['page_path', 'page_query'], '?', $fake),
            DimensionExpression::forEntry($all['pagePathPlusQuery'], $fake));
        $this->assertSame('dayOfWeek<%1$s.yyyymmdd>', DimensionExpression::forEntry($all['dayOfWeek'], $fake));
        $this->assertSame($all['dayOfWeek']['column'], DimensionExpression::forEntry($all['dayOfWeek'], new DriverDialect()));
        $this->assertNull(DimensionExpression::forEntry(['column' => 'page_path'], $fake));
    }

    public function testAQueryObjectWritesItsWhereInItsDialect(): void
    {
        $db = \OWA\Core\CoreAPI::dbFactory();
        $db->useDialect(new ReadDialectTestFake());
        $db->select('*');
        $db->from('t', 't');
        $db->where('t.a', 'x', '=@');
        $db->where('t.b', 'y', '!@');
        $db->where('t.c', '^z', '=~');
        $db->where('t.d', '^w', '!~');

        $sql = $db->generateSelectQuerySql();

        $this->assertStringContainsString('contains<?|t.a>', $sql);
        $this->assertStringContainsString('notContains<?|t.b>', $sql);
        $this->assertStringContainsString('matches<t.c|?>', $sql);
        $this->assertStringContainsString('notMatches<t.d|?>', $sql);
        $this->assertStringNotContainsString('LOCATE', $sql);
        $this->assertStringNotContainsString('REGEXP', $sql);
    }

    public function testAnEventPredicateIsCompiledInTheDialectGiven(): void
    {
        $compiled = (new EventPredicate(null, [], new ReadDialectTestFake()))->compile('page_view', 'all', [
            ['property' => 'page_path', 'operator' => GoalEventDefinition::MATCH_CONTAINS, 'value' => 'a'],
            ['property' => 'page_path', 'operator' => GoalEventDefinition::MATCH_BEGINS, 'value' => 'b'],
            ['property' => 'page_path', 'operator' => GoalEventDefinition::MATCH_REGEX, 'value' => 'c'],
            ['property' => 'page_path', 'operator' => GoalEventDefinition::MATCH_GT, 'value' => '5'],
        ], 'e');

        $this->assertNotNull($compiled);
        $this->assertStringContainsString('contains<?|e.page_path>', $compiled['sql']);
        $this->assertStringContainsString('startsWith<?|e.page_path>', $compiled['sql']);
        $this->assertStringContainsString('matches<e.page_path|?>', $compiled['sql']);
        $this->assertStringContainsString("matches<e.page_path|'^[-+]?[0-9]*[.]?[0-9]+$'>", $compiled['sql']);
        $this->assertStringNotContainsString('LOCATE', $compiled['sql']);
        $this->assertStringNotContainsString('REGEXP', $compiled['sql']);
    }

    /** The numeric test's pattern, as MySQL runs it: digits with at most one point. */
    public function testTheNumericPatternAcceptsNumbersOnly(): void
    {
        $pattern = '/^[-+]?[0-9]*[.]?[0-9]+$/';

        foreach (['5', '-5', '+0.5', '.5', '12.25'] as $number) {
            $this->assertMatchesRegularExpression($pattern, $number);
        }

        foreach (['', '5.', '1.2.3', 'a5', '5a', '1e3', '1\\.5'] as $other) {
            $this->assertDoesNotMatchRegularExpression($pattern, $other);
        }
    }
}

/** Marks each expression with the method that wrote it. */
final class ReadDialectTestFake implements Dialect
{
    public function contains($needle, $haystack) { return "contains<$needle|$haystack>"; }
    public function notContains($needle, $haystack) { return "notContains<$needle|$haystack>"; }
    public function startsWith($prefix, $subject) { return "startsWith<$prefix|$subject>"; }
    public function matches($subject, $pattern) { return "matches<$subject|$pattern>"; }
    public function notMatches($subject, $pattern) { return "notMatches<$subject|$pattern>"; }
    public function literal($value) { return "'" . str_replace("'", "''", (string) $value) . "'"; }
    public function text($expression) { return "text<$expression>"; }
    public function concat(array $terms) { return 'concat<' . implode('|', $terms) . '>'; }
    public function groupKey(array $terms) { return 'groupKey<' . implode('|', $terms) . '>'; }
    public function calendarPart($part, $yyyymmdd) { return "$part<$yyyymmdd>"; }
}
