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
                'call' => trim(array_values(array_filter($lines, static fn (string $line): bool => str_contains($line, $piece)))[0] ?? ''),
                'read' => "ai:ask mechanisms --id={$id}",
            ];
        }

        return $tools;
    }
}
