<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/BenchAnswers.php';

/**
 * The store comparison's answers: MySQL's pass through a JSON file to the
 * Redshift phase, and must compare the same as Redshift's own when the
 * numbers are.
 */
final class BenchAnswersTest extends TestCase
{

    private const ANSWER = [
        'rows'       => [['page_path' => '/a', 'visits' => 5.0, 'bounceRate' => 0.25], ['page_path' => '/b', 'visits' => 3.0, 'bounceRate' => 1.0]],
        'aggregates' => ['visits' => 8.0, 'bounceRate' => 0.5],
    ];

    public function testAnAnswerReadBackFromTheFileIsTheSameAsBefore(): void
    {
        $read = json_decode((string) json_encode(self::ANSWER, BenchAnswers::JSON), true);

        $this->assertSame(self::ANSWER, $read);
        $this->assertNull(BenchAnswers::difference($read, self::ANSWER));
    }

    public function testAWholeNumberReadBackWithoutItsFractionIsNamedAsATypeDifference(): void
    {
        $read = json_decode((string) json_encode(self::ANSWER), true);

        $this->assertSame('rows.0.visits: integer in mysql, double in redshift', BenchAnswers::difference($read, self::ANSWER));
    }

    public function testTheFirstValueThatDiffersIsNamedWithBoth(): void
    {
        $other                          = self::ANSWER;
        $other['rows'][1]['bounceRate'] = 0.5;
        $other['aggregates']['visits']  = 9.0;

        $this->assertSame('rows.1.bounceRate: mysql 1.0, redshift 0.5', BenchAnswers::difference(self::ANSWER, $other));
    }

    public function testRowsMissingFromOneStoreAreCounted(): void
    {
        $other = self::ANSWER;
        array_pop($other['rows']);

        $this->assertSame('rows: mysql 2, redshift 1', BenchAnswers::difference(self::ANSWER, $other));
    }

    public function testAMetricOnlyOneStoreAnsweredIsNamed(): void
    {
        $other = self::ANSWER;
        unset($other['aggregates']['bounceRate']);

        $this->assertSame('aggregates.bounceRate: only in mysql', BenchAnswers::difference(self::ANSWER, $other));
        $this->assertSame('aggregates.bounceRate: only in redshift', BenchAnswers::difference($other, self::ANSWER));
    }

    public function testTheSameValuesInAnotherOrderAreSaidToBe(): void
    {
        $other               = self::ANSWER;
        $other['aggregates'] = array_reverse($other['aggregates'], true);

        $this->assertSame('aggregates: the same values in another order', BenchAnswers::difference(self::ANSWER, $other));
    }
}
