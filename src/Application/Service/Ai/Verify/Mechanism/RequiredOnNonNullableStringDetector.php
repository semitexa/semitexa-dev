<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify\Mechanism;

/**
 * Finds validateRequired() on a property typed as a non-nullable string.
 *
 * validateRequired() refuses only null, and a `string` property is never
 * null, so the check can never fire: an empty or blank text field passes it.
 * What a text field that must be filled wants is validateNotBlank(), which
 * refuses '', whitespace and Unicode spaces.
 *
 * The shape, both halves in one class body:
 *
 *  1. a call `$this->validateRequired($errors, '<field>', $this-><prop>)`, on one
 *     line or spread over several;
 *  2. `<prop>` declared in that same class as `string $<prop>`: a property or
 *     a promoted constructor parameter, after a modifier, without `?` and
 *     without a union.
 *
 * The source is read as PHP tokens, so a call or a declaration inside a
 * comment or a string is no match. Quiet on `?string`, on a union, on a
 * property its class does not declare (a parent's, or another class's in the
 * same file), and on any argument that is not `$this-><prop>`.
 *
 * Known gap, kept on purpose: in `public string $a = '', $b = '';` only `$a`
 * is seen. A missed finding costs nothing here; telling a property list from
 * the commas inside default values would cost a parser.
 */
final class RequiredOnNonNullableStringDetector implements MechanismDetectorInterface
{
    private const CAPABILITY = 'validation.not-blank';

    /** A modifier right before the type; `private(set)` and its kin are one token since PHP 8.4. */
    private const MODIFIERS = [T_PUBLIC, T_PROTECTED, T_PRIVATE, T_READONLY, T_PUBLIC_SET, T_PROTECTED_SET, T_PRIVATE_SET];

    /** @return non-empty-list<string> */
    public function extensions(): array
    {
        return ['php'];
    }

    /**
     * @param list<string> $lines
     * @return list<MechanismFinding>
     */
    public function detect(string $file, array $lines): array
    {
        $tokens = self::codeTokens(implode("\n", $lines));

        /** @var array<int, array<string, int>> $strings class body => property => declaration line */
        $strings = [];
        /** @var list<array{class: int, line: int, field: string, prop: string}> $calls */
        $calls = [];

        $depth = 0;
        $classCount = 0;
        $pendingClass = false;
        // `new class(fn () {...}) {`: braces inside the constructor arguments are not the body.
        $pendingParens = 0;
        /** @var list<array{id: int, depth: int}> $classes */
        $classes = [];

        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            $id = $token[0];

            if (in_array($id, [T_CLASS, T_TRAIT, T_ENUM], true) && ($tokens[$i - 1][0] ?? null) !== T_DOUBLE_COLON) {
                $pendingClass = true;
                $pendingParens = 0;
                continue;
            }
            if ($pendingClass && ($id === '(' || $id === ')')) {
                $pendingParens += $id === '(' ? 1 : -1;
            }
            if ($id === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
                $depth++;
                if ($pendingClass && $pendingParens === 0) {
                    $classes[] = ['id' => ++$classCount, 'depth' => $depth];
                    $pendingClass = false;
                }
                continue;
            }
            if ($id === '}') {
                if ($classes !== [] && $classes[count($classes) - 1]['depth'] === $depth) {
                    array_pop($classes);
                }
                $depth--;
                continue;
            }
            if ($classes === []) {
                continue;
            }
            $class = $classes[count($classes) - 1]['id'];

            // modifier, `string`, $name; `string $name = null` is an implicit ?string
            if ($id === T_STRING && strtolower($token[1]) === 'string'
                && in_array($tokens[$i - 1][0] ?? null, self::MODIFIERS, true)
                && ($tokens[$i + 1][0] ?? null) === T_VARIABLE
                && !(($tokens[$i + 2][0] ?? null) === '=' && strtolower($tokens[$i + 3][1] ?? '') === 'null')
            ) {
                $strings[$class][substr($tokens[$i + 1][1], 1)] ??= $token[2];
                continue;
            }

            $call = self::requiredCall($tokens, $i);
            if ($call !== null) {
                $calls[] = ['class' => $class] + $call;
            }
        }

        $findings = [];
        foreach ($calls as $call) {
            $declared = $strings[$call['class']][$call['prop']] ?? null;
            if ($declared === null) {
                continue;
            }
            $findings[] = new MechanismFinding(
                file: $file,
                line: $call['line'],
                capabilityId: self::CAPABILITY,
                evidence: sprintf(
                    "validateRequired() on '%s' can never fail: \$%s is a non-nullable string (line %d), and validateRequired refuses only null. A text field that must be filled is validateNotBlank().",
                    $call['field'],
                    $call['prop'],
                    $declared,
                ),
            );
        }

        return $findings;
    }

    /**
     * `$this->validateRequired( $var , '<field>' , $this -> <prop> [,] )` with `->` at $i.
     *
     * @param list<array{0: int|string, 1: string, 2: int}> $tokens
     * @return array{line: int, field: string, prop: string}|null
     */
    private static function requiredCall(array $tokens, int $i): ?array
    {
        $at = static fn (int $k): int|string|null => $tokens[$i + $k][0] ?? null;
        if (($tokens[$i - 1][1] ?? null) !== '$this'
            || !in_array($at(0), [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)
            || $at(1) !== T_STRING || $tokens[$i + 1][1] !== 'validateRequired'
            || $at(2) !== '(' || $at(3) !== T_VARIABLE || $at(4) !== ','
            || $at(5) !== T_CONSTANT_ENCAPSED_STRING || $at(6) !== ','
            || $at(7) !== T_VARIABLE || $tokens[$i + 7][1] !== '$this'
            || $at(8) !== T_OBJECT_OPERATOR || $at(9) !== T_STRING
            || !($at(10) === ')' || ($at(10) === ',' && $at(11) === ')'))
        ) {
            return null;
        }

        return [
            // the receiver's line: where the call starts, even when `->` opens the next line
            'line' => $tokens[$i - 1][2],
            'field' => substr($tokens[$i + 5][1], 1, -1),
            'prop' => $tokens[$i + 9][1],
        ];
    }

    /**
     * The source as tokens, without whitespace and comments; a one-character
     * token becomes [char, char, line] so every entry has the same shape.
     *
     * @return list<array{0: int|string, 1: string, 2: int}>
     */
    private static function codeTokens(string $source): array
    {
        try {
            $raw = token_get_all($source);
        } catch (\Throwable) {
            return [];
        }
        $tokens = [];
        $line = 1;
        foreach ($raw as $token) {
            if (is_array($token)) {
                $line = $token[2];
                if (in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                $tokens[] = [$token[0], $token[1], $token[2]];
                continue;
            }
            $tokens[] = [$token, $token, $line];
        }

        return $tokens;
    }
}
