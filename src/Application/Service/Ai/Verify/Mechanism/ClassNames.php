<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify\Mechanism;

/** The class names a file writes, as PHP reads them: a leading \ is the whole name, else its first part is looked up in the imports, else it is in the file's own namespace. */
final readonly class ClassNames
{
    /** @param array<string, string> $imports alias => fully qualified name */
    private function __construct(private string $namespace, public array $imports) {}

    /** @param string $code of one file, its comments blanked */
    public static function of(string $code): self
    {
        return new self(preg_match('/^\s*(?:<\?php\s+)?namespace\s+([\w\\\\]+)/m', $code, $namespace) === 1 ? $namespace[1] : '', self::imports($code));
    }

    public function resolve(string $name): string
    {
        if (str_starts_with($name, '\\')) {
            return substr($name, 1);
        }
        [$first, $rest] = [...explode('\\', $name, 2), ''];
        $class = $this->imports[$first] ?? ($this->namespace === '' ? $first : $this->namespace . '\\' . $first);

        return $rest === '' ? $class : $class . '\\' . $rest;
    }

    /**
     * Class imports of the file, plain and grouped (`use A\{B, C as D};`);
     * `use function` and `use const` are not classes and are left out.
     *
     * @return array<string, string> alias => fully qualified name
     */
    private static function imports(string $source): array
    {
        $imports = [];
        preg_match_all('/^\s*use\s+(?!function\b|const\b)([^;{]+?)(?:\{([^}]*)\})?\s*;/m', $source, $all, PREG_SET_ORDER);
        foreach ($all as $use) {
            $prefix = trim($use[1]);
            $members = isset($use[2]) && $use[2] !== ''
                ? array_map(static fn (string $member): string => rtrim($prefix, '\\') . '\\' . trim($member), explode(',', $use[2]))
                : explode(',', $prefix);
            foreach ($members as $member) {
                if (preg_match('/^\\\\?([\w\\\\]+?)(?:\s+as\s+(\w+))?$/', trim($member), $parts) !== 1) {
                    continue;
                }
                $imports[($parts[2] ?? '') !== '' ? $parts[2] : self::short($parts[1])] = $parts[1];
            }
        }

        return $imports;
    }

    public static function short(string $class): string
    {
        return substr((string) strrchr('\\' . $class, '\\'), 1);
    }
}
