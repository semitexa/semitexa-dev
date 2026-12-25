<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify;

/** What somebody wrote after an accepting marker in a comment (`verify:accept-…: why`). */
final class MarkerReason
{
    /** Without the separators around it, and with a run of blanks as one: blanks are not what makes a reason long enough. */
    public static function of(string $text): string
    {
        $text = (string) preg_replace('/\s+/u', ' ', $text);

        // From the first character that is no separator to the last one. A trim by `[…]+$` tries every
        // separator between the words for the first of the last ones, all over again without PCRE's JIT.
        return preg_match('/[^ :—-](?:.*[^ :—-])?/u', $text, $said) === 1 ? $said[0] : '';
    }
}
