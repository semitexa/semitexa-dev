<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Recipe;

/**
 * What the framework ships for a recipe's task, one line each, for `ai:task` and `ai:context`.
 *
 * An agent wrote a method for its test alone while createWithDependencies() was there, and kept records as JSON in a
 * setting while the ORM's store was there: neither was named where it had looked. The words and the call come from the
 * capability catalog ({@see CapabilitySearch::catalog()}); a recipe says only which entry and which line of its example.
 */
final class ShippedTools
{
    /**
     * @param list<array<string, mixed>> $catalog the capabilities, as the index lists them
     * @return list<array{id: string, summary: string, call: string, read: string}> `read` is the command that prints the whole example
     */
    public static function of(Recipe $recipe, array $catalog): array
    {
        $byId = array_column($catalog, null, 'id');
        $tools = [];
        foreach ($recipe->shipped as $id => $piece) {
            if (!isset($byId[$id])) {
                continue; // a project whose index is older than the recipe
            }
            $lines = explode("\n", is_string($byId[$id]['usage'] ?? null) ? $byId[$id]['usage'] : '');
            $tools[] = [
                'id' => $id,
                'summary' => is_string($byId[$id]['summary'] ?? null) ? $byId[$id]['summary'] : '',
                'call' => self::statement($lines, $piece),
                'read' => "ai:ask mechanisms --id={$id}",
            ];
        }

        return $tools;
    }

    /**
     * The first line with the piece in it, and those after it on which its brackets or its chain of calls go on, as one
     * line without comments: what is copied has to be whole.
     *
     * @param list<string> $lines
     */
    private static function statement(array $lines, string $piece): string
    {
        $from = array_find_key($lines, static fn (string $line): bool => str_contains($line, $piece));
        if ($from === null) {
            return '';
        }
        $whole = '';
        $depth = 0;
        $tokens = array_values(array_filter(\PhpToken::tokenize('<?php ' . ltrim(implode("\n", array_slice($lines, $from)))), static fn (\PhpToken $token): bool => !$token->is(T_COMMENT)));
        foreach (array_slice($tokens, 1) as $i => $token) {
            $next = $tokens[$i + 2] ?? null;
            if (!$token->is(T_WHITESPACE) || !str_contains($token->text, "\n")) {
                $depth += in_array($token->text, ['(', '[', '{', '#['], true) ? 1 : (in_array($token->text, [')', ']', '}'], true) ? -1 : 0);
                $whole .= $token->text;
            } elseif ($depth <= 0 && $next?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]) !== true) {
                break;
            } else {
                $whole = rtrim($whole) . ($depth <= 0 || preg_match('/[(\[{]\s*$/', $whole) === 1 || in_array($next?->text, [')', ']', '}'], true) ? '' : ' ');
            }
        }

        return trim($whole);
    }
}
