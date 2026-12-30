<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify\Mechanism;

/**
 * Finds records of the application kept in a setting instead of a table.
 *
 * The Guard run (2026-11-08) had four classes in Domain/Model with a toArray() and no mapper. Nothing kept them but
 * settings: the connection history and the incidents were one JSON list each, read whole, changed and written back, so
 * two requests at once lost a record, and none could be looked up.
 *
 * A toArray() alone says nothing (measured: the models of two applications that have one, and no mapper, are a draft and
 * the terms of a contract inside a mapped row, both right). The write does. Reported: the value of
 * SettingsStoreInterface::set() or setForUser() is a list of `->toArray()` of a Domain/Model class no #[AsMapper] names.
 * One such object, not a list, is a remark that fails nothing: a value a person sets is what a setting is for.
 */
final class RecordsInASettingDetector implements MechanismDetectorInterface
{
    private const string CAPABILITY = 'orm.persistence';

    /** @var \Closure(string): bool */
    private \Closure $isKeptInATable;

    /** @param (\Closure(string): bool)|null $isKeptInATable whether a mapper names the model; its module's files by default */
    public function __construct(?\Closure $isKeptInATable = null)
    {
        $this->isKeptInATable = $isKeptInATable ?? self::hasMapper(...);
    }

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
        $source = implode("\n", $lines);
        if (!str_contains($source, 'SettingsStoreInterface') || !str_contains($source, 'toArray(')) {
            return [];
        }
        $code = self::withoutComments($source);
        if (preg_match_all('/\bSettingsStoreInterface(?:\s*\|\s*null)?\s+\$(\w+)/', $code, $stores) < 1) {
            return [];
        }

        $findings = [];
        $write = '/(?:\$this\s*\??->\s*|\$)(?:' . implode('|', array_unique($stores[1])) . ')\s*\??->\s*(set|setForUser)\s*(?=\()/';
        preg_match_all($write, $code, $writes, PREG_OFFSET_CAPTURE);
        foreach ($writes[0] as $i => [$call, $at]) {
            $value = self::value($code, $at + strlen($call));
            [$written, $isList] = self::whatIsWritten($value, self::before($code, $at));
            $models = $written === null ? [] : array_values(array_filter(self::models($written, $code), fn (string $class): bool => !($this->isKeptInATable)($class)));
            if ($models === []) {
                continue;
            }
            $line = substr_count($code, "\n", 0, $at) + 1;
            $names = implode(' or ', array_map(static fn (string $class): string => substr((string) strrchr('\\' . $class, '\\'), 1), $models));
            $findings[] = new MechanismFinding($file, $line, self::CAPABILITY, $isList
                ? "{$writes[1][$i][0]}() at line {$line} keeps a list of {$names} in one setting, and no #[AsMapper] keeps that model in a table; the list is read and written whole, so two requests at once lose a record"
                : "{$writes[1][$i][0]}() at line {$line} keeps {$names} in a setting: right for a value somebody sets, but a record that is listed, looked up or changed by several belongs in a table", isRemark: !$isList);
        }

        return $findings;
    }

    /** The third argument of the call whose "(" is at $open, or the one named `value`. */
    private static function value(string $code, int $open): string
    {
        $arguments = [''];
        $depth = 0;
        foreach (\PhpToken::tokenize('<?php ' . substr($code, $open)) as $i => $token) {
            if ($i === 0) {
                continue; // the open tag
            }
            $depth += in_array($token->text, ['(', '[', '{'], true) ? 1 : (in_array($token->text, [')', ']', '}'], true) ? -1 : 0);
            if ($depth === 0) {
                break;
            }
            if ($depth === 1 && $token->text === ',') {
                $arguments[] = '';
            } elseif ($depth > 1 || $token->text !== '(') {
                $arguments[count($arguments) - 1] .= $token->text;
            }
        }
        foreach ($arguments as $argument) {
            if (preg_match('/^\s*value\s*:(?!:)(.*)$/s', $argument, $named) === 1) {
                return trim($named[1]);
            }
        }

        return trim($arguments[2] ?? '');
    }

    /** The code of the function the write is in, up to it. */
    private static function before(string $code, int $at): string
    {
        $before = substr($code, 0, $at);
        // Closures and arrow functions have no name here, so a write inside one still sees what its method did.
        preg_match_all('/\bfunction\s+&?\s*\w+\s*\(/', $before, $starts, PREG_OFFSET_CAPTURE);
        $last = end($starts[0]);

        return $last === false ? $before : substr($before, $last[1]);
    }

    /** @return array{?string, bool} the expression with ->toArray() the value comes from, null when it does not; whether it is a list of them */
    private static function whatIsWritten(string $value, string $before): array
    {
        if (str_contains($value, 'toArray(')) {
            return [$value . "\n" . $before, str_contains($value, 'array_map')];
        }
        preg_match_all('/\$(?!this\b)\w+/', $value, $variables);
        foreach (array_unique($variables[0]) as $variable) {
            $name = preg_quote($variable, '/');
            $added = "/(?:{$name}\\s*\\[[^\\]]*\\]\\s*=(?!=)|array_(?:unshift|push)\\s*\\(\\s*{$name}\\s*,|{$name}\\s*=\\s*array_map)[^;]*toArray\\([^;]*;/s";
            if (preg_match_all($added, $before, $adds) > 0) {
                return [implode("\n", $adds[0]) . "\n" . $before, true];
            }
            if (preg_match("/{$name}\\s*=(?!=)\\s*[^;]*toArray\\([^;]*;/s", $before, $set) === 1) {
                return [$set[0] . "\n" . $before, false];
            }
        }

        return [null, false];
    }

    /**
     * The Domain/Model classes whose toArray() it may be: the one the variable is made of or declared as, else each the
     * file imports that has one.
     *
     * @return list<string>
     */
    private static function models(string $written, string $code): array
    {
        preg_match_all('/^\s*use\s+(\\\\?[\w\\\\]*\\\\Domain\\\\Model\\\\[\w\\\\]*?(\w+))(?:\s+as\s+(\w+))?\s*;/m', $code, $uses, PREG_SET_ORDER);
        $imported = [];
        foreach ($uses as $use) {
            $imported[$use[3] ?? $use[2]] = ltrim($use[1], '\\');
        }
        if (preg_match('/\$(\w+)\s*\??->\s*toArray\(/', $written, $variable) === 1
            && preg_match("/\\\$(?:{$variable[1]})\\s*=\\s*new\\s+(\\w+)|\\??(\\w+)\\s+\\\${$variable[1]}\\b(?=\\s*[,)=])/", $written, $made) === 1) {
            $name = ($made[1] ?? '') !== '' ? $made[1] : ($made[2] ?? '');
            if (isset($imported[$name])) {
                return [$imported[$name]];
            }
        }

        return array_values(array_filter($imported, static fn (string $class): bool => !class_exists($class) || method_exists($class, 'toArray')));
    }

    /** Whether a mapper of the model's own module names it. A model that does not load has none to be found. */
    private static function hasMapper(string $class): bool
    {
        $file = class_exists($class) ? (new \ReflectionClass($class))->getFileName() : false;
        $source = $file === false ? false : strstr(str_replace('\\', '/', $file), '/Domain/Model/', true);
        if ($source === false || !is_dir($source)) {
            return false;
        }
        $short = substr((string) strrchr('\\' . $class, '\\'), 1);
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS)) as $candidate) {
            if (!$candidate instanceof \SplFileInfo || $candidate->getExtension() !== 'php') {
                continue;
            }
            $code = (string) file_get_contents($candidate->getPathname());
            if (preg_match('/#\[\s*[\w\\\\]*AsMapper\s*\((.*?)\)\s*\]/s', $code, $mapper) === 1 && preg_match("/\\b{$short}::class/", $mapper[1]) === 1) {
                return true;
            }
        }

        return false;
    }

    /** The code with its comments blanked, each on as many lines as before. */
    private static function withoutComments(string $source): string
    {
        $code = '';
        foreach (\PhpToken::tokenize($source) as $token) {
            $code .= $token->is([T_COMMENT, T_DOC_COMMENT]) ? str_repeat("\n", substr_count($token->text, "\n")) : $token->text;
        }

        return $code;
    }
}
