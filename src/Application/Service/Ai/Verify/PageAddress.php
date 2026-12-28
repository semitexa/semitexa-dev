<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify;

/** An address as the application reads it, however the browser wrote it. */
final class PageAddress
{
    /**
     * Whether the browser is where it was sent: the same parts of the path, and the same query by PHP's own reading,
     * in which "a.b" and "a_b" are one name, the last of two values of a name counts, and the order of names says nothing.
     */
    public static function same(string $asked, string $landed): bool
    {
        return self::asRead($asked) === self::asRead($landed);
    }

    /** @return array{list<string>, array<array-key, mixed>} */
    private static function asRead(string $address): array
    {
        [$path, $query] = explode('?', $address, 2) + [1 => ''];
        parse_str($query, $given);

        // Taken apart first and decoded after: an encoded slash parts nothing.
        return [array_map(rawurldecode(...), explode('/', rtrim($path, '/'))), self::sorted($given)];
    }

    /**
     * @param array<array-key, mixed> $given
     * @return array<array-key, mixed>
     */
    private static function sorted(array $given): array
    {
        ksort($given);

        return array_map(static fn (mixed $value): mixed => is_array($value) ? self::sorted($value) : $value, $given);
    }
}
