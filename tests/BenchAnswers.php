<?php

/**
 * The store comparison's answers (tests/tools/redshift_bench.php): how they
 * pass between its phases, and where two of them differ.
 */
final class BenchAnswers
{

    /**
     * How the results are written between phases. A whole float keeps its
     * fraction, so 5.0 reads back as 5.0, not as the integer 5.
     */
    const JSON = JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION;

    /**
     * Where two answers first differ, or null when they are the same.
     *
     * @param array<mixed> $mysql
     * @param array<mixed> $redshift
     * @param string       $at the path to here, as rows.3.visits
     */
    public static function difference(array $mysql, array $redshift, string $at = ''): ?string
    {
        $where = $at === '' ? 'the answer' : $at;

        if (self::isList($mysql) && self::isList($redshift) && count($mysql) !== count($redshift)) {
            return sprintf('%s: mysql %d, redshift %d', $where, count($mysql), count($redshift));
        }

        foreach (array_keys($mysql + $redshift) as $key) {
            $path = $at === '' ? (string) $key : "$at.$key";

            if (!array_key_exists($key, $redshift)) {
                return "$path: only in mysql";
            }

            if (!array_key_exists($key, $mysql)) {
                return "$path: only in redshift";
            }

            $a = $mysql[$key];
            $b = $redshift[$key];

            if (is_array($a) && is_array($b)) {
                $inner = self::difference($a, $b, $path);

                if ($inner !== null) {
                    return $inner;
                }

                continue;
            }

            if ($a === $b) {
                continue;
            }

            if (is_numeric($a) && is_numeric($b) && $a == $b) {
                return sprintf('%s: %s in mysql, %s in redshift', $path, gettype($a), gettype($b));
            }

            return sprintf('%s: mysql %s, redshift %s', $path, self::shown($a), self::shown($b));
        }

        return $mysql === $redshift ? null : "$where: the same values in another order";
    }

    /** @param array<mixed> $value */
    private static function isList(array $value): bool
    {
        return $value === [] || array_keys($value) === range(0, count($value) - 1);
    }

    /** @param mixed $value */
    private static function shown($value): string
    {
        $text = (string) json_encode($value, JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return strlen($text) > 80 ? substr($text, 0, 77) . '...' : $text;
    }
}
