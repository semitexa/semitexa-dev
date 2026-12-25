<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify;

/**
 * The first failure in a PHPUnit run, in one line, for a verification signal.
 *
 * The signal used to be PHPUnit's summary alone — "Tests: 20, Assertions: 67,
 * Failures: 1." — which says that something broke and nothing about what. An
 * agent then re-ran the suite by hand to read the message the report had
 * already thrown away. The whole-tree ratchets made that the common case: their
 * failure message IS the finding ("HtmlResponse.php: 766 lines, budget 765").
 */
final class PhpunitFailureHeadline
{
    private const MAX = 320;

    /**
     * "Class::method — first message line · " or '' when nothing failed.
     */
    public static function of(string $output): string
    {
        $lines = preg_split('/\r\n|\n|\r/', $output) ?: [];
        foreach ($lines as $i => $line) {
            // `1) Class::method` or `1) Class::method with data set #3 (1, 1, 3)`.
            if (preg_match('/^1\) (\S+)(.*)$/', $line, $m) !== 1) {
                continue;
            }
            $test = (preg_replace('/^.*\\\\/', '', $m[1]) ?? $m[1]) . rtrim($m[2]);
            // The message runs until PHPUnit's own framing starts: a blank
            // line, the assertion boilerplate, or the diff.
            $parts = [];
            foreach (array_slice($lines, $i + 1, 12) as $next) {
                $next = trim($next);
                if ($next === '' || str_starts_with($next, 'Failed asserting') || str_starts_with($next, '--- Expected')) {
                    break;
                }
                $parts[] = $next;
            }
            $message = implode(' ', $parts);
            $headline = $test . ($message !== '' ? ' — ' . $message : '');
            $headline = mb_strlen($headline) > self::MAX ? mb_substr($headline, 0, self::MAX - 1) . '…' : $headline;
            // The guard's own RATIONALE, outside the cap: the reason a ratchet
            // exists is what the agent needs before it reaches for its budget.
            $why = self::rationaleIn(self::testFile($m[1], array_slice($lines, $i + 1)));

            return $headline . ($why !== '' ? ' — ' . $why : '') . ' · ';
        }

        return '';
    }

    /**
     * A test class's `RATIONALE` constant, read from its source with the
     * tokenizer: the class is never loaded, so a test file that would fatal on
     * load cannot take ai:verify down with it. Only a single string literal is
     * read; anything else reads as no rationale.
     */
    public static function rationaleIn(?string $file): string
    {
        if ($file === null || !is_file($file)) {
            return '';
        }
        $tokens = array_values(array_filter(
            \PhpToken::tokenize((string) file_get_contents($file)),
            static fn (\PhpToken $t): bool => !$t->isIgnorable(),
        ));
        foreach ($tokens as $k => $token) {
            if ($token->id === T_CONST
                && ($tokens[$k + 1]->text ?? '') === 'RATIONALE'
                && ($tokens[$k + 2]->text ?? '') === '='
                && ($tokens[$k + 3]->id ?? 0) === T_CONSTANT_ENCAPSED_STRING
                && ($tokens[$k + 4]->text ?? '') === ';'
                && $tokens[$k + 3]->text[0] === "'") {
                return strtr(substr($tokens[$k + 3]->text, 1, -1), ['\\\\' => '\\', "\\'" => "'"]);
            }
        }

        return '';
    }

    /**
     * The failing test's own file, from the frames PHPUnit prints under the
     * failure: the one named after the test class.
     *
     * @param list<string> $after
     */
    private static function testFile(string $testId, array $after): ?string
    {
        $class = explode('::', $testId)[0];
        $short = preg_replace('/^.*\\\\/', '', $class) ?? $class;
        foreach (array_slice($after, 0, 80) as $line) {
            if (preg_match('/^(\S+\.php):\d+$/', trim($line), $frame) === 1 && basename($frame[1]) === $short . '.php') {
                return $frame[1];
            }
            if (preg_match('/^2\) /', $line) === 1) {
                break;
            }
        }

        return null;
    }
}
