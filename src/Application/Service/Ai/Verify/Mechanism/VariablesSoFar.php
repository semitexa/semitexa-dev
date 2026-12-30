<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify\Mechanism;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt\ClassLike;

/** What the variables of a method are at one place of it, and the properties of its class: by name, `rows` or `this->rows`. */
final class VariablesSoFar
{
    /** @var array<string, non-empty-list<string>> the classes each may be of, '' where nothing says */
    public array $types = [];

    /** @var array<string, Kept|null> */
    public array $held = [];

    /** At the start of a method: the declared properties alone. */
    public static function of(ClassLike $class): self
    {
        $start = new self();
        $start->types['this'] = [$class->namespacedName?->toString() ?? ''];
        foreach ($class->getProperties() as $property) {
            foreach ($property->props as $one) {
                $start->types['this->' . $one->name->toString()] = $start->declared($property->type);
            }
        }
        foreach ($class->getMethod('__construct')->params ?? [] as $parameter) {
            if ($parameter->isPromoted() && $parameter->var instanceof Expr\Variable && is_string($parameter->var->name)) {
                $start->types['this->' . $parameter->var->name] = $start->declared($parameter->type);
            }
        }

        return $start;
    }

    /** After a branch: what each may be by any of the ways that lead on, null when none does. */
    public static function join(?self ...$ways): ?self
    {
        $ways = array_filter($ways);
        if ($ways === []) {
            return null;
        }
        $joined = new self();
        foreach ($ways as $way) {
            foreach ($way->types as $name => $types) {
                $joined->types[$name] = array_values(array_unique([...$joined->types[$name] ?? [], ...$types]));
            }
            foreach ($way->held as $name => $kept) {
                $joined->held[$name] = Kept::join($joined->held[$name] ?? null, $kept);
            }
        }

        return $joined;
    }

    /** The name a variable or a property of this object is kept under here, null for anything else. */
    public static function nameOf(?Node $expression): ?string
    {
        return match (true) {
            $expression instanceof Expr\Variable && is_string($expression->name) => $expression->name,
            ($expression instanceof Expr\PropertyFetch || $expression instanceof Expr\NullsafePropertyFetch) && $expression->name instanceof Node\Identifier
                && self::nameOf($expression->var) === 'this' => 'this->' . $expression->name->toString(),
            default => null,
        };
    }

    /** @return non-empty-list<string> the classes of a type as it is written, '' for `array`, `object` and none at all */
    public function declared(?Node $type): array
    {
        $types = match (true) {
            $type instanceof Node\Name => in_array($type->toLowerString(), ['self', 'static'], true) ? $this->types['this'] ?? [] : [$type->toString()],
            $type instanceof Node\NullableType => $this->declared($type->type),
            $type instanceof Node\UnionType, $type instanceof Node\IntersectionType => array_values(array_unique(array_filter(array_merge(...array_map($this->declared(...), $type->types))))),
            default => [],
        };

        return $types === [] ? [''] : $types;
    }
}
