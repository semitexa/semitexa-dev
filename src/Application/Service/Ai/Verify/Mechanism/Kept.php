<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify\Mechanism;

/** Objects whose toArray() is in a value, by their class: one of them, or a list. */
final readonly class Kept
{
    /** @param non-empty-array<string, bool> $isList by the class the objects may be of, '' for one of which nothing says it */
    public function __construct(public array $isList) {}

    /** @param non-empty-list<string> $classes */
    public static function one(array $classes): self
    {
        return new self(array_fill_keys($classes, false));
    }

    /** What is in a value that is, or is made of, any of these; null when nothing is. */
    public static function join(?self ...$all): ?self
    {
        $joined = [];
        foreach (array_filter($all) as $kept) {
            foreach ($kept->isList as $class => $isList) {
                $joined[$class] = ($joined[$class] ?? false) || $isList;
            }
        }

        return $joined === [] ? null : new self($joined);
    }

    public function inAList(): self
    {
        return new self(array_fill_keys(array_keys($this->isList), true));
    }

    /** What an element has in it: one object of a list, and of one object a field, which is no record. */
    public function element(): ?self
    {
        $listed = array_keys(array_filter($this->isList));

        return $listed === [] ? null : self::one($listed);
    }
}
