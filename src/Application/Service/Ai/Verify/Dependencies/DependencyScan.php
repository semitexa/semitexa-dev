<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify\Dependencies;

/**
 * Which Semitexa package names which other one, and how, read from the
 * workspace's packages/* with PHP's tokenizer (tk-lint-dependencies-gate,
 * plan item 1 of the dependency audit, 04.12).
 *
 * Every name of another package's class in src/, config/, bin/ and resources/
 * is one of:
 * - hard: the class is loaded where the name stands (`new`, a static call or
 *   constant, `::class`, `extends`, `implements`, a trait), so the package
 *   cannot run without the other one;
 * - guarded: the same file asks class_exists() (or interface_, trait_,
 *   enum_exists), or a container's has(), about that class, so the load
 *   sits behind a check;
 * - soft: named and never loaded by the name itself (a type, instanceof,
 *   catch, anything inside an attribute);
 * - string: inside a string literal, or a Twig template.
 * Comments and docblocks are not read.
 */
final class DependencyScan
{
    public const DIRECTORIES = ['src', 'config', 'bin', 'resources'];

    public const KINDS = ['hard', 'guarded', 'soft', 'string'];

    private const GUARDS = ['class_exists', 'interface_exists', 'trait_exists', 'enum_exists'];

    /**
     * Files only one other package ever loads, by their path in a package:
     * the names in them of THAT package are its extension points, not an
     * edge. semitexa/dev's ai:verify reads every package's module-structure
     * extension; nothing else does.
     */
    private const LOADED_BY = ['config/module-structure.php' => 'semitexa/dev'];

    /**
     * The workspace's Semitexa packages: name => directory, and namespace prefix => package.
     *
     * @return array{packages: array<string, string>, namespaces: array<string, string>, require: array<string, list<string>>}
     */
    public static function workspace(string $root): array
    {
        $packages = [];
        $namespaces = [];
        $require = [];
        foreach (glob(rtrim($root, '/') . '/packages/*/composer.json') ?: [] as $file) {
            $manifest = self::manifest($file);
            if (!is_string($manifest['name'] ?? null) || !str_starts_with($manifest['name'], 'semitexa/')) {
                continue;
            }
            $name = $manifest['name'];
            // A project skeleton (ultimate) owns App\, the application's namespace, not a package's.
            if (($manifest['type'] ?? '') === 'project') {
                continue;
            }
            $packages[$name] = dirname($file);
            $autoload = is_array($manifest['autoload'] ?? null) ? $manifest['autoload'] : [];
            $psr4 = $autoload['psr-4'] ?? [];
            foreach (is_array($psr4) ? $psr4 : [] as $namespace => $_) {
                if (is_string($namespace) && $namespace !== '') {
                    $namespaces[rtrim($namespace, '\\')] = $name;
                }
            }
            $required = $manifest['require'] ?? [];
            $require[$name] = array_values(array_filter(array_keys(is_array($required) ? $required : []), is_string(...)));
        }
        // Longest prefix first: Semitexa\Platform\Ui before Semitexa\Platform.
        uksort($namespaces, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        ksort($packages);

        return ['packages' => $packages, 'namespaces' => $namespaces, 'require' => $require];
    }

    /**
     * A composer.json. Anything but a JSON object fails, a list too: skipped, the package's classes
     * would have no owner and its source no scan (review, dev#355).
     *
     * @return array<array-key, mixed>
     */
    public static function manifest(string $file): array
    {
        $text = self::read($file);
        $manifest = json_decode($text) instanceof \stdClass ? json_decode($text, true) : null;

        return is_array($manifest) ? $manifest : throw new \RuntimeException("{$file} is not a JSON object: the dependency lint cannot tell which package it is.");
    }

    /**
     * The package a fully qualified class name belongs to, or null.
     *
     * @param array<string, string> $namespaces
     */
    public static function owner(string $class, array $namespaces): ?string
    {
        $class = ltrim($class, '\\');
        foreach ($namespaces as $namespace => $package) {
            if ($class === $namespace || str_starts_with($class, $namespace . '\\')) {
                return $package;
            }
        }

        return null;
    }

    /**
     * Edges out of one package: other package => kind => files (relative to the
     * package). A file is listed once, under the strongest kind it names that
     * package in.
     *
     * @param array<string, string> $namespaces
     * @return array<string, array<string, list<string>>>
     */
    public static function edgesOf(string $package, string $dir, array $namespaces): array
    {
        $edges = [];
        foreach (self::filesOf($dir) as $relative => $source) {
            $found = str_ends_with($relative, '.php') ? self::referencesInPhp($source) : array_fill_keys(self::namesInText($source), 'string');
            foreach ($found as $class => $kind) {
                $owner = self::owner($class, $namespaces);
                if ($owner === null || $owner === $package || (self::LOADED_BY[$relative] ?? null) === $owner) {
                    continue;
                }
                $current = $edges[$owner][$relative] ?? null;
                if ($current === null || array_search($kind, self::KINDS, true) < array_search($current, self::KINDS, true)) {
                    $edges[$owner][$relative] = $kind;
                }
            }
        }
        $out = [];
        ksort($edges);
        foreach ($edges as $owner => $files) {
            ksort($files);
            foreach (self::KINDS as $kind) {
                $named = array_keys(array_filter($files, static fn (string $k): bool => $k === $kind));
                if ($named !== []) {
                    $out[$owner][$kind] = $named;
                }
            }
        }

        return $out;
    }

    /**
     * The PHP files and Twig templates of a package: path in the package => contents.
     *
     * @return iterable<string, string>
     */
    public static function filesOf(string $dir): iterable
    {
        foreach (self::DIRECTORIES as $sub) {
            if (!is_dir($dir . '/' . $sub)) {
                continue;
            }
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir . '/' . $sub, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                // Not isFile(): a link to nothing is a file the package names and nobody can read, which fails here.
                if ($file instanceof \SplFileInfo && !$file->isDir() && in_array($file->getExtension(), ['php', 'twig'], true)) {
                    yield substr($file->getPathname(), strlen($dir) + 1) => self::read($file->getPathname());
                }
            }
        }
    }

    /**
     * Every class a PHP file names, with the strongest kind it is named in.
     * hard > guarded > soft > string; a guard turns the file's hard and soft
     * names of that class into guarded.
     *
     * @return array<string, string> class => kind
     */
    public static function referencesInPhp(string $source): array
    {
        $tokens = array_values(array_filter(
            \PhpToken::tokenize($source),
            static fn (\PhpToken $t): bool => !$t->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT]),
        ));
        $namespace = '';
        $imports = [];
        $found = [];
        $guarded = [];
        $braces = 0;
        // The depth imports are read at: 1 inside a bracketed `namespace X { }`.
        $importDepth = 0;
        $classBraces = null;
        $heritage = false;
        $attribute = 0;
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $t = $tokens[$i];
            if ($t->is(T_NAMESPACE) && $braces === 0) {
                $named = isset($tokens[$i + 1]) && $tokens[$i + 1]->is([T_NAME_QUALIFIED, T_STRING]);
                $namespace = $named ? $tokens[$i + 1]->text : '';
                $imports = [];
                $i += $named ? 1 : 0;
                // `namespace X { ... }` or `namespace { ... }`: its brace is counted below.
                $importDepth = ($tokens[$i + 1] ?? null)?->text === '{' ? 1 : 0;
                continue;
            }
            // A namespace-level `use`; `function () use ($x)` captures variables (review, dev#355).
            if ($t->is(T_USE) && $braces === $importDepth && $classBraces === null && ($tokens[$i + 1] ?? null)?->text !== '(') {
                $i = self::readImports($tokens, $i, $imports);
                continue;
            }
            if ($t->is(T_ATTRIBUTE)) {
                $attribute = 1;
                continue;
            }
            if ($attribute > 0) {
                if ($t->text === '[') {
                    $attribute++;
                } elseif ($t->text === ']') {
                    $attribute--;
                }
            }
            if ($t->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM]) && !($i > 0 && $tokens[$i - 1]->is(T_DOUBLE_COLON))) {
                $heritage = true;
                $classBraces = $braces;
            }
            if ($t->is([T_EXTENDS, T_IMPLEMENTS])) {
                $heritage = true;
            }
            if ($t->text === '{' || $t->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $braces++;
                $heritage = false;
                continue;
            }
            if ($t->text === '}') {
                $braces--;
                if ($classBraces !== null && $braces === $classBraces) {
                    $classBraces = null;
                }
                continue;
            }
            // A trait used in a class body.
            if ($t->is(T_USE) && $classBraces !== null && $braces === $classBraces + 1) {
                for ($j = $i + 1; $j < $count && $tokens[$j]->text !== ';' && $tokens[$j]->text !== '{'; $j++) {
                    $class = self::resolve($tokens[$j], $namespace, $imports);
                    if ($class !== null) {
                        self::note($found, $class, 'hard');
                    }
                }
                // An adaptation block's `{` is counted like any other, or its `}`
                // closed the class (review, dev#355).
                $i = ($tokens[$j] ?? null)?->text === '{' ? $j - 1 : $j;
                continue;
            }
            if ($t->is(T_CONSTANT_ENCAPSED_STRING)) {
                foreach (self::namesInText($t->text) as $class) {
                    self::note($found, $class, 'string');
                }
                if (self::guardCallBefore($tokens, $i)) {
                    foreach (self::namesInText($t->text) as $class) {
                        $guarded[$class] = true;
                    }
                }
                continue;
            }
            $class = self::resolve($t, $namespace, $imports);
            if ($class === null) {
                continue;
            }
            $next = $tokens[$i + 1] ?? null;
            $previous = $tokens[$i - 1] ?? null;
            $attributeName = $attribute > 0 && $previous !== null && ($previous->is(T_ATTRIBUTE) || ($attribute === 1 && $previous->text === ','));
            // A bare word that is not a class: a member after -> or ::, a function's
            // name or call, a named argument. A class word is new'd, typed, or
            // followed by :: (review of the scan, 04.12).
            $notNew = !($previous !== null && $previous->is(T_NEW));
            if (!$attributeName && (
                ($t->is(T_STRING) && $previous !== null && ($previous->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_CONST]) || $previous->text === '&'))
                || ($t->is(T_STRING) && $next !== null && $next->text === ':' && $notNew)
                || ($next !== null && $next->text === '(' && $notNew)
            )) {
                continue;
            }
            if ($next !== null && $next->is(T_DOUBLE_COLON) && ($tokens[$i + 2] ?? null)?->is(T_CLASS) && self::guardCallBefore($tokens, $i)) {
                $guarded[$class] = true;
                self::note($found, $class, 'guarded');
                continue;
            }
            $kind = match (true) {
                // Inside #[...] nothing is loaded until the attribute is read and instantiated.
                $attribute > 0 => 'soft',
                $previous !== null && $previous->is(T_NEW) => 'hard',
                $next !== null && $next->is(T_DOUBLE_COLON) => 'hard',
                $heritage => 'hard',
                default => 'soft',
            };
            self::note($found, $class, $kind);
        }
        foreach (array_keys($guarded) as $class) {
            if (isset($found[$class]) && $found[$class] !== 'string') {
                $found[$class] = 'guarded';
            }
        }
        ksort($found);

        return $found;
    }

    /**
     * Class names spelled out in a string or a template: Semitexa\A\B, with
     * single or doubled backslashes.
     *
     * @return list<string>
     */
    public static function namesInText(string $text): array
    {
        preg_match_all('/Semitexa(?:\\\\{1,2}[A-Za-z_][A-Za-z0-9_]*)+/', $text, $m);

        return array_values(array_unique(array_map(static fn (string $n): string => str_replace('\\\\', '\\', $n), $m[0])));
    }

    /** A file's contents; one that cannot be read fails the lint rather than adding nothing to it (review, dev#355). */
    public static function read(string $file): string
    {
        $contents = @file_get_contents($file);
        if ($contents === false) {
            throw new \RuntimeException("{$file} cannot be read: lint:dependencies needs every workspace manifest and source file.");
        }

        return $contents;
    }

    /** @param array<string, string> $found */
    private static function note(array &$found, string $class, string $kind): void
    {
        $rank = array_flip(array_reverse(self::KINDS));
        if (!isset($found[$class]) || $rank[$kind] > $rank[$found[$class]]) {
            $found[$class] = $kind;
        }
    }

    /**
     * Whether the name at $i is the first argument of a class_exists-style call.
     *
     * @param list<\PhpToken> $tokens
     */
    private static function guardCallBefore(array $tokens, int $i): bool
    {
        $open = $tokens[$i - 1] ?? null;
        $call = $tokens[$i - 2] ?? null;

        if ($open === null || $open->text !== '(' || !$call instanceof \PhpToken) {
            return false;
        }
        // A container asked whether it holds the class: one that is not installed is never registered.
        if ($call->text === 'has' && ($tokens[$i - 3] ?? null)?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])) {
            return true;
        }

        return in_array(strtolower(ltrim($call->text, '\\')), self::GUARDS, true);
    }

    /**
     * The import statement starting at $i (a namespace-level `use`), its aliases recorded.
     * `use function` and `use const` import no class and are skipped.
     *
     * @param list<\PhpToken> $tokens
     * @param array<string, string> $imports lowercased alias => fully qualified name (PHP reads an alias without case)
     */
    private static function readImports(array $tokens, int $i, array &$imports): int
    {
        $count = count($tokens);
        $j = $i + 1;
        if (isset($tokens[$j]) && ($tokens[$j]->is(T_FUNCTION) || $tokens[$j]->is(T_CONST))) {
            for (; $j < $count && $tokens[$j]->text !== ';'; $j++) {
            }

            return $j;
        }
        $prefix = '';
        $name = null;
        $alias = null;
        $expectAlias = false;
        for (; $j < $count; $j++) {
            $t = $tokens[$j];
            if ($t->text === ';' || $t->text === ',' || $t->text === '}') {
                if ($name !== null) {
                    $full = ltrim($prefix . $name, '\\');
                    $short = $alias ?? substr($full, (int) strrpos('\\' . $full, '\\'));
                    $imports[strtolower($short)] = $full;
                }
                $name = null;
                $alias = null;
                $expectAlias = false;
                if ($t->text === ';') {
                    return $j;
                }
                if ($t->text === '}') {
                    $prefix = '';
                }
                continue;
            }
            if ($t->text === '{') {
                $prefix = ltrim((string) $name, '\\') . '\\';
                $name = null;
                continue;
            }
            if ($t->is(T_AS)) {
                $expectAlias = true;
                continue;
            }
            if ($t->is(T_NS_SEPARATOR)) {
                continue;
            }
            if ($t->is([T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_STRING])) {
                if ($expectAlias) {
                    $alias = $t->text;
                } else {
                    $name = $t->text;
                }
            }
        }

        return $j;
    }

    /**
     * The fully qualified class a name token stands for, when it is a name.
     *
     * @param array<string, string> $imports
     */
    private static function resolve(\PhpToken $t, string $namespace, array $imports): ?string
    {
        if ($t->is(T_NAME_FULLY_QUALIFIED)) {
            return ltrim($t->text, '\\');
        }
        if ($t->is(T_NAME_QUALIFIED)) {
            $first = strstr($t->text, '\\', true) ?: $t->text;
            if (isset($imports[strtolower($first)])) {
                return $imports[strtolower($first)] . substr($t->text, strlen($first));
            }

            return ltrim($namespace . '\\' . $t->text, '\\');
        }
        // `namespace\B\Thing`: relative to the file's own namespace (review, dev#355).
        if ($t->is(T_NAME_RELATIVE)) {
            return ltrim($namespace . '\\' . substr($t->text, strlen('namespace\\')), '\\');
        }
        if ($t->is(T_STRING)) {
            return $imports[strtolower($t->text)] ?? null;
        }

        return null;
    }
}
