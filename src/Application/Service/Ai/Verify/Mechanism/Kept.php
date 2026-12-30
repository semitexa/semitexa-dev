<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify\Mechanism;

/** Objects whose toArray() is in a value: one of them, or a list. */
final readonly class Kept
{
    /** @param non-empty-list<string> $classes what the objects may be of, '' for one of which nothing says it */
    public function __construct(public array $classes, public bool $isList = false) {}

    /** What is in a value that is, or is made of, any of these; null when nothing is. */
    public static function join(?self ...$all): ?self
    {
        $joined = null;
        foreach ($all as $one) {
            $joined = $joined === null || $one === null ? $joined ?? $one : new self(array_values(array_unique([...$joined->classes, ...$one->classes])), $joined->isList || $one->isList);
        }

        return $joined;
    }

    public function inAList(): self
    {
        return new self($this->classes, true);
    }

    /** What an element has in it: one object of a list, and of one object a field, which is no record. */
    public function element(): ?self
    {
        return $this->isList ? new self($this->classes) : null;
    }
}
