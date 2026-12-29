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
    /**
     * The functions, in lower case, that an extension has and its installed polyfill has not.
     *
     * @return array<string, string> function => extension
     */
    public static function known(string $root): array
    {
        $gaps = [];
        foreach (glob(rtrim($root, '/') . '/vendor/*/polyfill-*/composer.json') ?: [] as $file) {
            $manifest = json_decode(DependencyScan::read($file), true);
            $provided = is_array($manifest) && is_array($manifest['provide'] ?? null) ? array_keys($manifest['provide']) : [];
            $defines = '';
            foreach (glob(dirname($file) . '/bootstrap*.php') ?: [] as $bootstrap) {
                $defines .= DependencyScan::read($bootstrap);
            }
            preg_match_all('/\bfunction\s+(\w+)\s*\(/', $defines, $defined);
            foreach ($provided as $extension) {
                $extension = substr((string) $extension, strlen('ext-'));
                if (extension_loaded($extension)) {
                    $functions = array_keys((new \ReflectionExtension($extension))->getFunctions());
                    $gaps += array_fill_keys(array_diff($functions, array_map(strtolower(...), $defined[1])), $extension);
                }
            }
        }

        return $gaps;
    }

    /**
     * The calls of such functions in a source, but for those the file asks function_exists() about.
     *
     * @param array<string, string> $gaps {@see known()}
     * @return list<array{function: string, line: int}>
     */
    public static function calledIn(string $source, array $gaps): array
    {
        $tokens = array_values(array_filter(
            \PhpToken::tokenize($source),
            static fn (\PhpToken $t): bool => !$t->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT]),
        ));
        $calls = [];
        $asked = [];
        foreach ($tokens as $i => $token) {
            $before = $tokens[$i - 1] ?? null;
            $name = strtolower(ltrim($token->text, '\\'));
            if ($token->is(T_CONSTANT_ENCAPSED_STRING) && $before?->text === '(' && strtolower(ltrim(($tokens[$i - 2] ?? null)->text ?? '', '\\')) === 'function_exists') {
                $asked[trim($name, '\'"\\')] = true;
            } elseif (isset($gaps[$name]) && $token->is([T_STRING, T_NAME_FULLY_QUALIFIED]) && ($tokens[$i + 1] ?? null)?->text === '('
                && $before?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW]) !== true) {
                $calls[] = ['function' => $name, 'line' => $token->line];
            }
        }

        return array_values(array_filter($calls, static fn (array $call): bool => !isset($asked[$call['function']])));
    }
}
