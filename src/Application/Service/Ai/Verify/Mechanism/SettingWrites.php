<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify\Mechanism;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * What a class writes with SettingsStoreInterface::set() and setForUser(): the objects whose toArray() is in the value.
 *
 * Each method is gone through in the order PHP runs it, by every way of a branch, with what its variables hold by then.
 * Only what is seen is said: what went through a function that is not known here holds nothing, and neither does a
 * variable by a way that is not followed (what a `finally` finds after a `return`, a branch inside an expression).
 */
final class SettingWrites
{
    /** What they give back has in it what they were given. */
    private const array PASS_ON = [
        'array_values', 'array_slice', 'array_filter', 'array_reverse', 'array_unique', 'array_merge', 'array_merge_recursive',
        'array_replace', 'array_pad', 'array_combine', 'array_diff_key', 'array_intersect_key', 'iterator_to_array', 'json_encode', 'serialize',
    ];

    /** @var array<int, array{line: int, method: string, kept: Kept}> by the call: one in a loop is gone through more than once */
    private array $writes = [];

    /** What the function that is gone through has given back so far. */
    private ?Kept $returned = null;

    private bool $isInACall = false;

    private function __construct(private readonly Stmt\ClassLike $class) {}

    /**
     * @param array<Node> $file its names resolved
     * @return list<array{line: int, method: string, kept: Kept}>
     */
    public static function in(array $file): array
    {
        $writes = [];
        foreach ((new NodeFinder())->findInstanceOf($file, Stmt\ClassLike::class) as $class) {
            $self = new self($class);
            foreach ($class->getMethods() as $method) {
                $self->returnedBy($method, [], VariablesSoFar::of($class));
            }
            array_push($writes, ...array_values($self->writes));
        }

        return $writes;
    }

    /**
     * What a function gives back, called with these.
     *
     * @param array<int, Kept|null> $given
     */
    private function returnedBy(Node\FunctionLike $function, array $given, VariablesSoFar $around): ?Kept
    {
        [$before, $this->returned] = [$this->returned, null];
        $inside = clone $around;
        foreach ($function->getParams() as $i => $parameter) {
            $this->assign($parameter->var, $given[$i] ?? null, $inside->declared($parameter->type), $inside);
        }
        // An arrow function has a `return` for its body here.
        $end = $this->run($function->getStmts() ?? [], $inside);
        foreach ($function instanceof Expr\Closure ? $function->uses : [] as $use) {
            $name = VariablesSoFar::nameOf($use->var);
            if ($use->byRef && $name !== null) {
                $around->held[$name] = Kept::join($around->held[$name] ?? null, $end->held[$name] ?? null);
            }
        }
        [$returned, $this->returned] = [$this->returned, $before];

        return $returned;
    }

    /**
     * @param array<Node> $code
     * @return VariablesSoFar|null what the variables are after it, null when it is left before its end
     * @phpstan-impure
     */
    private function run(array $code, ?VariablesSoFar $now): ?VariablesSoFar
    {
        foreach ($code as $step) {
            if ($now === null) {
                break;
            }
            $now = $this->step($step, $now);
        }

        return $now;
    }

    private function step(Node $step, VariablesSoFar $now): ?VariablesSoFar
    {
        switch (true) {
            case $step instanceof Stmt\Return_:
                $this->returned = Kept::join($this->returned, $this->value($step->expr, $now));

                return null;
            case $step instanceof Stmt\Expression:
                $this->value($step->expr, $now);

                return $step->expr instanceof Expr\Throw_ || $step->expr instanceof Expr\Exit_ ? null : $now;
            case $step instanceof Stmt\If_:
                $ways = [];
                foreach ([$step, ...$step->elseifs] as $branch) {
                    $this->value($branch->cond, $now);
                    $ways[] = $this->run($branch->stmts, clone $now);
                }

                return VariablesSoFar::join($this->run($step->else->stmts ?? [], clone $now), ...$ways);
            case $step instanceof Stmt\Switch_:
                $this->value($step->cond, $now);
                $ways = [$now];
                foreach ($step->cases as $case) {
                    $ways[] = $this->run($case->stmts, VariablesSoFar::join($now, end($ways) ?: null));
                }

                return VariablesSoFar::join(...$ways);
            case $step instanceof Stmt\TryCatch:
                $ways = [$this->run($step->stmts, clone $now)];
                foreach ($step->catches as $catch) {
                    $ways[] = $this->run($catch->stmts, VariablesSoFar::join($now, $ways[0]));
                }
                $end = VariablesSoFar::join(...$ways);
                $last = $this->run($step->finally->stmts ?? [], VariablesSoFar::join($now, $end));

                return $end === null || $step->finally === null ? $end : $last;
            case $step instanceof Stmt\Foreach_ || $step instanceof Stmt\For_ || $step instanceof Stmt\While_ || $step instanceof Stmt\Do_:
                return $this->loop($step, $now);
            case $step instanceof Stmt\Block:
                return $this->run($step->stmts, $now);
            case $step instanceof Stmt\Unset_:
                foreach ($step->vars as $gone) {
                    if (!$gone instanceof Expr\ArrayDimFetch) {
                        $this->assign($gone, null, [''], $now);
                    }
                }

                return $now;
            default:
                $this->parts($step, $now);

                return $now;
        }
    }

    private function loop(Stmt\Foreach_|Stmt\For_|Stmt\While_|Stmt\Do_ $loop, VariablesSoFar $now): ?VariablesSoFar
    {
        // Its body runs once for certain.
        $now = $loop instanceof Stmt\Do_ ? $this->run($loop->stmts, $now) : $now;
        if ($now === null) {
            return null;
        }
        $each = null;
        foreach ($loop instanceof Stmt\For_ ? [...$loop->init, ...$loop->cond, ...$loop->loop] : [$loop instanceof Stmt\Foreach_ ? $loop->expr : $loop->cond] as $head) {
            $each = $this->value($head, $now)?->element();
        }
        // Until a round leaves nothing new to the next.
        do {
            $before = $now;
            $inside = clone $now;
            if ($loop instanceof Stmt\Foreach_) {
                $this->assign($loop->valueVar, $each, [''], $inside);
            }
            $now = VariablesSoFar::join($now, $this->run($loop->stmts, $inside)) ?? $now;
        } while ($now != $before);

        return $now;
    }

    /** What is in the value of an expression, whose assignments and writes are made on the way. */
    private function value(?Node $of, VariablesSoFar $now): ?Kept
    {
        return match (true) {
            $of === null => null,
            $of instanceof Expr\Assign, $of instanceof Expr\AssignRef => $this->assign($of->var, $this->value($of->expr, $now), $this->types($of->expr, $now), $now),
            $of instanceof Expr\AssignOp => $this->assign($of->var, Kept::join($this->value($of->var, $now), $this->value($of->expr, $now)), ['', ...$this->types($of->var, $now)], $now),
            $of instanceof Expr\Variable, $of instanceof Expr\PropertyFetch, $of instanceof Expr\NullsafePropertyFetch => $now->held[VariablesSoFar::nameOf($of) ?? ''] ?? $this->parts($of, $now),
            $of instanceof Expr\Array_ => $this->writtenOut($of, $now),
            $of instanceof Expr\ArrayDimFetch => [$this->value($of->dim, $now), $this->value($of->var, $now)?->element()][1],
            // Not called yet: it has changed nothing it takes by reference.
            $of instanceof Expr\Closure, $of instanceof Expr\ArrowFunction => $this->returnedBy($of, [], clone $now),
            $of instanceof Expr\FuncCall => $this->called($of, $now),
            $of instanceof Expr\MethodCall, $of instanceof Expr\NullsafeMethodCall, $of instanceof Expr\StaticCall => $this->asked($of, $now),
            $of instanceof Expr\Ternary => Kept::join($this->value($of->if ?? $of->cond, $now), $this->value($of->else, $now), $of->if === null ? null : $this->parts($of->cond, $now)),
            $of instanceof Expr\Match_ => Kept::join($this->parts($of->cond, $now), ...array_map(fn (Node\MatchArm $arm): ?Kept => $this->value($arm->body, $now), $of->arms)),
            $of instanceof Expr\BinaryOp\Coalesce, $of instanceof Expr\BinaryOp\Plus => Kept::join($this->value($of->left, $now), $this->value($of->right, $now)),
            default => $this->parts($of, $now),
        };
    }

    /** Goes through what an expression is made of and holds nothing of it: a comparison, a class that is made, a text. */
    private function parts(Node $of, VariablesSoFar $now): null
    {
        foreach ($of->getSubNodeNames() as $name) {
            foreach (is_array($of->$name) ? $of->$name : [$of->$name] as $part) {
                if ($part instanceof Expr) {
                    $this->value($part, $now);
                } elseif ($part instanceof Node && !$part instanceof Stmt\ClassLike && !$part instanceof Stmt\Function_) {
                    $this->parts($part, $now);
                }
            }
        }

        return null;
    }

    /** @return non-empty-list<string> the classes the value may be of, '' where nothing says */
    private function types(Node $of, VariablesSoFar $now): array
    {
        return match (true) {
            $of instanceof Expr\New_ => $now->declared($of->class instanceof Node\Name ? $of->class : null),
            default => $now->types[VariablesSoFar::nameOf($of) ?? ''] ?? [''],
        };
    }

    /** @param non-empty-list<string> $types */
    private function assign(?Node $to, ?Kept $kept, array $types, VariablesSoFar $now): ?Kept
    {
        $isPart = $to instanceof Expr\ArrayDimFetch;
        $isListed = false;
        while ($to instanceof Expr\ArrayDimFetch) {
            $this->value($to->dim, $now);
            $isListed = $isListed || !self::isWrittenOut($to->dim);
            $to = $to->var;
        }
        $name = VariablesSoFar::nameOf($to);
        if ($name === null) {
            foreach ($to instanceof Expr\List_ || $to instanceof Expr\Array_ ? array_filter($to->items) : [] as $item) {
                $this->assign($item->value, null, [''], $now);
            }
        } elseif ($isPart) {
            $now->held[$name] = Kept::join($now->held[$name] ?? null, $isListed ? $kept?->inAList() : $kept);
        } else {
            [$now->held[$name], $now->types[$name]] = [$kept, $types];
        }

        return $kept;
    }

    /** Under a key that is written out an element is one part of a value, not one more of a list: ['profile' => …, 'seen' => …]. */
    private static function isWrittenOut(?Node $key): bool
    {
        return $key instanceof Node\Scalar\String_ || $key instanceof Expr\ClassConstFetch || $key instanceof Expr\ConstFetch;
    }

    /** An array of nothing but objects, and of others spread into it, is a list of them; the fields of one spread into it are none. */
    private function writtenOut(Expr\Array_ $array, VariablesSoFar $now): ?Kept
    {
        $kept = null;
        $objects = 0;
        $others = 0;
        foreach ($array->items as $item) {
            $this->value($item->key, $now);
            $one = $this->value($item->value, $now);
            if (!$item->unpack) {
                $one === null || self::isWrittenOut($item->key) ? $others++ : $objects++;
            }
            $kept = Kept::join($kept, $one);
        }

        return $objects > 0 && $others === 0 ? $kept?->inAList() : $kept;
    }

    private function called(Expr\FuncCall $call, VariablesSoFar $now): ?Kept
    {
        $name = $call->name instanceof Node\Name ? strtolower($call->name->getLast()) : '';
        $first = $call->args[self::place($call, 0, 'callback') ?? -1] ?? null;
        if ($name === 'array_map' && $first instanceof Node\Arg) {
            $first = $first->value;
            $given = $this->given(array_slice($call->args, 1), $now);
            $isHere = $first instanceof Expr\Closure || $first instanceof Expr\ArrowFunction;
            $made = $isHere ? $this->returnedBy($first, array_map(static fn (?Kept $list): ?Kept => $list?->element(), $given), $now) : $this->value($first, $now);

            // 'strval' makes no list of records of the fields of one.
            return $made?->inAList() ?? ($isHere ? null : Kept::join(...$given));
        }
        $given = $this->given($call->args, $now);
        if ($name === 'array_push' || $name === 'array_unshift') {
            $this->assign(new Expr\ArrayDimFetch(($call->args[0] ?? null) instanceof Node\Arg ? $call->args[0]->value : new Expr\Array_()), Kept::join(...array_slice($given, 1)), [''], $now);
        }

        return in_array($name, self::PASS_ON, true) ? Kept::join(...$given) : null;
    }

    private function asked(Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall $call, VariablesSoFar $now): ?Kept
    {
        $of = $call instanceof Expr\StaticCall ? $call->class : $call->var;
        $this->value($of, $now);
        $given = $this->given($call->args, $now);
        $method = $call->name instanceof Node\Identifier ? $call->name->toString() : '';
        $types = $call instanceof Expr\StaticCall ? [] : $this->types($of, $now);
        if (strtolower($method) === 'toarray' && $types !== []) {
            return Kept::one($types);
        }
        if (in_array(strtolower($method), ['set', 'setforuser'], true) && array_filter($types, static fn (string $type): bool => str_ends_with('\\' . $type, '\\SettingsStoreInterface')) !== []) {
            $written = $given[self::place($call, 2, 'value') ?? -1] ?? null;
            if ($written !== null) {
                $this->writes[spl_object_id($call)] = ['line' => $call->getStartLine(), 'method' => $method, 'kept' => Kept::join($this->writes[spl_object_id($call)]['kept'] ?? null, $written) ?? $written];
            }

            return null;
        }
        $isOurs = $of instanceof Node\Name ? in_array($of->toLowerString(), ['self', 'static'], true) : VariablesSoFar::nameOf($of) === 'this';
        $ours = $isOurs ? $this->class->getMethod($method) : null;
        if ($ours === null || $this->isInACall) {
            return null;
        }
        // A method of the class is gone through with what it is given here, one call deep.
        $this->isInACall = true;
        try {
            return $this->returnedBy($ours, $given, VariablesSoFar::of($this->class));
        } finally {
            $this->isInACall = false;
        }
    }

    /**
     * What is in the arguments of a call. A function among them is called there.
     *
     * @param array<Node\Arg|Node\VariadicPlaceholder> $arguments
     * @return list<Kept|null>
     */
    private function given(array $arguments, VariablesSoFar $now): array
    {
        return array_map(fn (Node $one): ?Kept => match (true) {
            !$one instanceof Node\Arg => null,
            $one->value instanceof Expr\Closure => $this->returnedBy($one->value, [], $now),
            default => $this->value($one->value, $now),
        }, array_values($arguments));
    }

    /** Where among the arguments the one is that has this place, or this name. */
    private static function place(Expr\CallLike $call, int $place, string $name): ?int
    {
        foreach (array_values($call->getRawArgs()) as $i => $argument) {
            if ($argument instanceof Node\Arg && !$argument->unpack && ($argument->name === null ? $i === $place : $argument->name->toString() === $name)) {
                return $i;
            }
        }

        return null;
    }
}
