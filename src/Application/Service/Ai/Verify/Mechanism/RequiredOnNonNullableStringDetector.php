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
 * The shape, both halves in one file:
 *
 *  1. a call `validateRequired($errors, '<field>', $this-><prop>)`;
 *  2. `<prop>` declared in the same file as `string $<prop>`: a property or
 *     a promoted constructor parameter, without `?` and without a union.
 *
 * Quiet on `?string`, on a union (`string|int`), on a property the file does
 * not declare (a parent's: nothing here says its type), and on any argument
 * that is not `$this-><prop>`.
 */
final class RequiredOnNonNullableStringDetector implements MechanismDetectorInterface
{
    private const CAPABILITY = 'validation.not-blank';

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
        $strings = self::nonNullableStringProperties(implode("\n", $lines));
        if ($strings === []) {
            return [];
        }

        $findings = [];
        foreach ($lines as $index => $line) {
            if (preg_match('/->validateRequired\(\s*\$\w+\s*,\s*[\'"]([^\'"]*)[\'"]\s*,\s*\$this->(\w+)\s*\)/', $line, $m) !== 1) {
                continue;
            }
            if (!isset($strings[$m[2]])) {
                continue;
            }
            $findings[] = new MechanismFinding(
                file: $file,
                line: $index + 1,
                capabilityId: self::CAPABILITY,
                evidence: sprintf(
                    "validateRequired() on '%s' can never fail: \$%s is a non-nullable string (line %d), and validateRequired refuses only null. A text field that must be filled is validateNotBlank().",
                    $m[1],
                    $m[2],
                    $strings[$m[2]],
                ),
            );
        }

        return $findings;
    }

    /**
     * Property name => line of its `string $name` declaration.
     *
     * @return array<string, int>
     */
    private static function nonNullableStringProperties(string $source): array
    {
        // A modifier, then the bare type `string` (no ?, no union on either side), then the name.
        $pattern = '/\b(?:public|protected|private|readonly)\s+(?:(?:public|protected|private|readonly)\s+)*(?<![|?])string\s+\$(\w+)(?!\s*\|)/';
        if (preg_match_all($pattern, $source, $matches, PREG_OFFSET_CAPTURE) === false) {
            return [];
        }
        $properties = [];
        foreach ($matches[1] as [$name, $offset]) {
            $properties[$name] ??= substr_count(substr($source, 0, $offset), "\n") + 1;
        }

        return $properties;
    }
}
