<?php

use PHPUnit\Framework\TestCase;

/**
 * Only Core\Response sends a status, a header or a cookie: no call to
 * header(), http_response_code(), setcookie(), setrawcookie() or
 * header_remove() anywhere else in Core/, modules/, api/ or the entry points.
 * Everything else sets them on Response::current().
 *
 * updater.php and log.php are not checked: they answer while a release's
 * files may be part old and part new, before any OWA file is loaded
 * (log.php's pixel is Core\\Response's pixel set; LogEndpointTest keeps them equal).
 */
final class ResponseOwnsHeadersTest extends TestCase
{
    private const FUNCTIONS = ['header', 'http_response_code', 'setcookie', 'setrawcookie', 'header_remove'];

    private const OWNER = 'Core/Response.php';

    private const NOT_CHECKED = ['updater.php', 'log.php'];

    /** @return array<string, string> relative path => source */
    private static function sources(): array
    {
        $root = dirname(__DIR__);
        $out  = [];

        foreach (glob("$root/*.php") as $file) {
            $out[basename($file)] = (string) file_get_contents($file);
        }

        foreach (['Core', 'modules', 'api'] as $dir) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                $rel = substr($file->getPathname(), strlen($root) + 1);
                if ($file->getExtension() !== 'php' || preg_match('#(^|/)(vendor|node_modules)/#', $rel)) {
                    continue;
                }
                $out[$rel] = (string) file_get_contents($file->getPathname());
            }
        }

        return array_diff_key($out, array_flip(self::NOT_CHECKED));
    }

    /**
     * "file:line name" for every call to one of FUNCTIONS: the name, bare or
     * fully qualified, then "(", and not a method, a static call or a declaration.
     *
     * @return list<string>
     */
    private static function calls(string $rel, string $source): array
    {
        $tokens = array_values(array_filter(token_get_all($source), static fn ($t) => ! is_array($t)
            || ! in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
        $found  = [];

        foreach ($tokens as $i => $t) {
            if (! is_array($t) || ! in_array($t[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)) {
                continue;
            }

            $name = strtolower(ltrim($t[1], '\\'));
            $next = $tokens[$i + 1] ?? null;
            $prev = $tokens[$i - 1] ?? null;

            if (! in_array($name, self::FUNCTIONS, true) || $next !== '(') {
                continue;
            }

            if (is_array($prev) && in_array($prev[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_CONST], true)) {
                continue;
            }

            $found[] = "$rel:{$t[2]} $name";
        }

        return $found;
    }

    public function testOnlyTheResponseSendsHeaders(): void
    {
        $found = [];

        foreach (self::sources() as $rel => $source) {
            if ($rel !== self::OWNER) {
                $found = array_merge($found, self::calls($rel, $source));
            }
        }

        $this->assertSame([], $found, 'Set these on \OWA\Core\Response::current() instead.');
    }

    /** The scan finds the calls the Response makes, and passes over methods of the same names. */
    public function testTheScanSeesACall(): void
    {
        $sources = self::sources();

        $this->assertSame(['http_response_code', 'header', 'setcookie'], array_map(
            static fn ($c) => substr($c, strrpos($c, ' ') + 1),
            self::calls(self::OWNER, $sources[self::OWNER])
        ));

        $this->assertSame(['x.php:1 header', 'x.php:1 setcookie'], self::calls('x.php',
            '<?php \header("a"); setcookie("b"); $r->header("c"); R::header("d"); function header_x() {} // header("e")'));
    }
}
