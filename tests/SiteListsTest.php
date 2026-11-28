<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

use OWA\Module\Base\Classes\Cube\SiteLists;

/**
 * A host or tagged source is on one site list at most: the list of the longest
 * entry it matches as whole labels, whatever order the lists and their entries
 * are in. The SQL classifier (classify()) and the PHP one (listOf()) are the
 * same ranking; ChannelRulesTest runs the SQL against the database.
 */
final class SiteListsTest extends TestCase
{
    /** When true, a registered filter reverses every list, to show order does not matter. */
    private static bool $reversed = false;

    public static function setUpBeforeClass(): void
    {
        foreach (SiteLists::FILES as [, $filter]) {
            \OWA\Core\CoreAPI::registerFilter($filter, static function ($list) {
                return self::$reversed ? array_reverse((array) $list) : $list;
            });
        }
    }

    protected function tearDown(): void
    {
        self::$reversed = false;
    }

    /** A domain on two shipped lists would be classified by list order rather than by what it is. */
    public function testNoDomainIsOnTwoLists(): void
    {
        $claims = [];

        foreach (array_keys(SiteLists::FILES) as $list) {
            foreach (SiteLists::entries($list) as $entry) {
                $claims[(string) $entry][] = $list;
            }
        }

        $twice = array_filter($claims, fn ($lists) => count($lists) > 1);

        $this->assertSame([], $twice, 'each domain belongs to one list');
    }

    public function testTheLongestMatchingEntryDecides(): void
    {
        foreach ([
            'www.google.com'        => 'search',
            'google'                => 'search',
            'mail.google.com'       => 'webmail',
            'gemini.google.com'     => 'ai',
            'shopping.google.com'   => 'shopping',
            'outlook.live.com'      => 'webmail',
            'www.bing.com'          => 'search',
            'www.live.com'          => 'search',
            'uk.mail.yahoo.com'     => 'webmail',
            'search.yahoo.com'      => 'search',
            'mail.aol.com'          => 'webmail',
            'm.facebook.com'        => 'social',
            'x.t.co'                => 'social',
            'www.youtube.com'       => 'video',
        ] as $value => $list) {
            $this->assertSame($list, SiteLists::listOf($value), $value);
        }
    }

    /** Whole labels: a name containing an entry's letters is not on its list. */
    public function testOnlyWholeLabelsMatch(): void
    {
        foreach (['olive.example', 'microsoft.com', 'googleusercontent.com', 'dropbox.com', 'ask-the-expert.example', ''] as $value) {
            $this->assertNull(SiteLists::listOf($value), $value === '' ? 'empty' : $value);
        }
    }

    /** An exact host match is the longest match there can be. */
    public function testAnExactHostAlwaysWins(): void
    {
        foreach (SiteLists::ranked() as $entry => $list) {
            $this->assertSame($list, SiteLists::listOf((string) $entry), (string) $entry);
        }
    }

    /** Reversing every list changes neither the ranking nor any answer. */
    public function testTheAnswerDoesNotDependOnOrder(): void
    {
        $ranked = SiteLists::ranked();

        self::$reversed = true;

        $this->assertSame($ranked, SiteLists::ranked());
        $this->assertSame('webmail', SiteLists::listOf('mail.google.com'));
        $this->assertSame('ai', SiteLists::listOf('gemini.google.com'));
    }

    /** Longest first, so the CASE's first matching WHEN is the longest entry. */
    public function testTheRankingIsLongestFirst(): void
    {
        $lengths = array_map('strlen', array_map('strval', array_keys(SiteLists::ranked())));

        $sorted = $lengths;
        rsort($sorted);

        $this->assertSame($sorted, $lengths);
    }

    /** The SQL tests each entry once, in the ranking's order. */
    public function testTheSqlFollowsTheRanking(): void
    {
        // Quoting without a connection, so the shape is checked here rather than in CI only.
        $context = new class(['name' => 'p20260901', 'start' => '20260901', 'less_than' => '20261001'], 1, 1)
            extends \OWA\Module\Base\Classes\Cube\Context {
            public function literal($value)
            {
                return "'" . addslashes((string) $value) . "'";
            }
        };

        $sql = SiteLists::classify('h', $context);

        $this->assertStringStartsWith('CASE WHEN ', $sql);
        $this->assertStringEndsWith("ELSE '' END", $sql);

        $at = [];
        foreach (array_keys(SiteLists::ranked()) as $entry) {
            $at[] = strpos($sql, $context->literal('%.' . addcslashes((string) $entry, '\\%_') . '.%'));
        }

        $this->assertNotContains(false, $at, 'every entry is tested');
        $sorted = $at;
        sort($sorted);
        $this->assertSame($sorted, $at, 'in the ranking\'s order');

        $this->assertSame(sprintf("(%s = 'webmail')", $sql), SiteLists::matches('h', 'webmail', $context));
    }
}
