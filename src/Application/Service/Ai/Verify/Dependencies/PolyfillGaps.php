<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify\Dependencies;

/**
 * A call of a function that the polyfill of its extension does not have, such as mb_strcut(). The polyfill lets a package
 * run without the extension, so nothing requires it, and that one call dies on a PHP that has none
 * (tk-functions-no-polyfill-has). What the polyfills define is read from those installed here.
 */
final class PolyfillGaps
{
    /** `->mb_strcut(`, `::mb_strcut(`, `function mb_strcut(` and `new mb_strcut(` call no function of PHP. */
    private const array NO_FUNCTION_AFTER = [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW];

    /**
     * The functions, in lower case, that an extension has and its installed polyfills have not.
     *
     * @return array<string, string> function => extension
     * @throws \RuntimeException a manifest that cannot be read, or an extension that this PHP does not have: what its
     *   polyfill lacks is not known then, and the lint would pass whatever is called
     */
    public static function known(string $root): array
    {
        $defined = [];
        foreach (glob(rtrim($root, '/') . '/vendor/*/polyfill-*/composer.json') ?: [] as $file) {
            $manifest = DependencyScan::manifest($file);
            $autoload = is_array($manifest['autoload'] ?? null) ? $manifest['autoload'] : [];
            $sources = glob(dirname($file) . '/bootstrap*.php') ?: [];
            foreach (is_array($autoload['files'] ?? null) ? $autoload['files'] : [] as $declared) {
                $sources[] = dirname($file) . '/' . (is_string($declared) ? $declared : '');
            }
            $functions = array_merge(...array_map(static fn (string $source): array => self::definedIn(DependencyScan::read($source)), array_values(array_unique($sources))));
            foreach (self::extensionsOf($manifest, basename(dirname($file))) as $extension) {
                $defined[$extension] = [...($defined[$extension] ?? []), ...$functions];
            }
        }
        $gaps = [];
        foreach ($defined as $extension => $functions) {
            if (!extension_loaded($extension)) {
                throw new \RuntimeException(sprintf('This PHP has no %s, so the dependency lint cannot tell which of its functions the installed polyfill lacks. Run it on a PHP that has the extension.', $extension));
            }
            $gaps += array_fill_keys(array_diff(array_keys((new \ReflectionExtension($extension))->getFunctions()), $functions), $extension);
        }

        return $gaps;
    }

    /**
     * Those it says it stands for. Symfony's of intl are of a part of it each, and say nothing.
     *
     * @param array<array-key, mixed> $manifest
     * @return list<string>
     */
    private static function extensionsOf(array $manifest, string $package): array
    {
        $extensions = str_starts_with($package, 'polyfill-intl-') ? ['intl'] : [];
        foreach (array_keys(is_array($manifest['provide'] ?? null) ? $manifest['provide'] : []) as $provided) {
            if (str_starts_with((string) $provided, 'ext-')) {
                $extensions[] = substr((string) $provided, strlen('ext-'));
            }
        }

        return array_values(array_unique($extensions));
    }

    /** @return list<string> the functions, not the methods, that a source declares, in lower case */
    private static function definedIn(string $source): array
    {
        $tokens = self::code($source);
        $functions = [];
        foreach ($tokens as $i => $token) {
            $at = ($tokens[$i + 1] ?? null)?->text === '&' ? $i + 2 : $i + 1;
            $name = $tokens[$at] ?? null;
            // An import, `use function name;`, has no parenthesis after the name.
            if ($token->is(T_FUNCTION) && $name?->is(T_STRING) === true && ($tokens[$at + 1] ?? null)?->text === '('
                && ($tokens[$i - 1] ?? null)?->is([T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_ABSTRACT, T_FINAL]) !== true) {
                $functions[] = strtolower($name->text);
            }
        }

        return $functions;
    }

    /**
     * The calls of such functions in a source, but for those the file asks function_exists() about. An import under
     * another name is one: what it is called by then is not followed.
     *
     * @param array<string, string> $gaps {@see known()}
     * @return list<array{function: string, line: int}>
     */
    public static function calledIn(string $source, array $gaps): array
    {
        $tokens = self::code($source);
        $calls = [];
        $asked = [];
        foreach ($tokens as $i => $token) {
            $name = strtolower(ltrim($token->text, '\\'));
            if ($token->is(T_CONSTANT_ENCAPSED_STRING) && self::isAskedAbout($tokens, $i)) {
                $asked[trim($name, '\'"\\')] = true;
            } elseif (isset($gaps[$name]) && $token->is([T_STRING, T_NAME_FULLY_QUALIFIED]) && (self::isCalled($tokens, $i) || self::isRenamed($tokens, $i))) {
                $calls[] = ['function' => $name, 'line' => $token->line];
            }
        }

        return array_values(array_filter($calls, static fn (array $call): bool => !isset($asked[$call['function']])));
    }

    /** @param list<\PhpToken> $tokens */
    private static function isCalled(array $tokens, int $i): bool
    {
        // `function &name(`: the reference stands between.
        $before = $tokens[($tokens[$i - 1] ?? null)?->text === '&' && ($tokens[$i - 2] ?? null)?->is(T_FUNCTION) === true ? $i - 2 : $i - 1] ?? null;

        return ($tokens[$i + 1] ?? null)?->text === '(' && $before?->is(self::NO_FUNCTION_AFTER) !== true;
    }

    /**
     * function_exists('name'), or with its argument named; not a method that is called so, nor a name that is put
     * together of parts.
     *
     * @param list<\PhpToken> $tokens
     */
    private static function isAskedAbout(array $tokens, int $i): bool
    {
        $open = ($tokens[$i - 1] ?? null)?->text === ':' && ($tokens[$i - 2] ?? null)?->is(T_FUNCTION) === true ? $i - 3 : $i - 1;

        return in_array(($tokens[$i + 1] ?? null)?->text, [')', ','], true)
            && strtolower(ltrim(($tokens[$open - 1] ?? null)->text ?? '', '\\')) === 'function_exists' && self::isCalled($tokens, $open - 1);
    }

    /**
     * `use function name as other;`
     *
     * @param list<\PhpToken> $tokens
     */
    private static function isRenamed(array $tokens, int $i): bool
    {
        if (($tokens[$i + 1] ?? null)?->is(T_AS) !== true) {
            return false;
        }
        do {
            $i--;
        } while (($tokens[$i] ?? null)?->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_AS, ',']) === true);

        return ($tokens[$i] ?? null)?->is(T_FUNCTION) === true && ($tokens[$i - 1] ?? null)?->is(T_USE) === true;
    }

    /** @return list<\PhpToken> without what PHP does not run */
    private static function code(string $source): array
    {
        return array_values(array_filter(
            \PhpToken::tokenize($source),
            static fn (\PhpToken $t): bool => !$t->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT]),
        ));
    }
}
