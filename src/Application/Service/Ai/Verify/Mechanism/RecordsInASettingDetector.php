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
        $names = ClassNames::of($code);

        $findings = [];
        preg_match_all('/(\$this\s*\??->\s*|\$)(\w+)\s*\??->\s*(set|setForUser)\s*(?=\()/', $code, $writes, PREG_OFFSET_CAPTURE);
        foreach ($writes[0] as $i => [$call, $at]) {
            $before = self::before($code, $at);
            if (!($writes[1][$i][0] === '$' ? self::isAStoreHere($writes[2][$i][0], $before, $code) : self::isAStoreOfTheClass($writes[2][$i][0], $code))) {
                continue;
            }
            [$written, $isList] = self::whatIsWritten(self::value($code, $at + strlen($call)), $before);
            $models = $written === null ? [] : array_values(array_filter(self::models($written, $before, $names), fn (string $class): bool => !($this->isKeptInATable)($class)));
            if ($models === []) {
                continue;
            }
            $line = substr_count($code, "\n", 0, $at) + 1;
            $kept = implode(' or ', array_map(ClassNames::short(...), $models));
            $findings[] = new MechanismFinding($file, $line, self::CAPABILITY, $isList
                ? "{$writes[3][$i][0]}() at line {$line} keeps a list of {$kept} in one setting, and no #[AsMapper] keeps that model in a table; the list is read and written whole, so two requests at once lose a record"
                : "{$writes[3][$i][0]}() at line {$line} keeps {$kept} in a setting: right for a value somebody sets, but a record that is listed, looked up or changed by several belongs in a table", isRemark: !$isList);
        }

        return $findings;
    }

    /** Whether a property of this class is a settings store: declared as one, or promoted in the constructor. */
    private static function isAStoreOfTheClass(string $property, string $code): bool
    {
        return preg_match('/\b(?:public|protected|private|readonly)(?:\(set\))?\s+[\w\\\\?|\s]*\bSettingsStoreInterface\b[\w\\\\|\s]*\$' . $property . '\b/', $code) === 1;
    }

    /** Whether a variable is one where the write is: what its function last declared it as, or made of it, counts. */
    private static function isAStoreHere(string $variable, string $before, string $code): bool
    {
        preg_match_all('/([\w\\\\|?]+)\s+\$' . $variable . '\b(?=\s*[,)=])|\$' . $variable . '\s*=(?![=>])\s*([^;]*)/', $before, $made, PREG_SET_ORDER);
        $last = end($made);
        if ($last === false) {
            return false;
        }

        return isset($last[2])
            ? preg_match('/^\$this\s*->\s*(\w+)\s*$/', $last[2], $property) === 1 && self::isAStoreOfTheClass($property[1], $code)
            : preg_match('/\bSettingsStoreInterface\b/', $last[1]) === 1;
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
            return [$value, self::makesAList($value)];
        }
        preg_match_all('/\$(?!this\b)\w+/', $value, $variables);
        foreach (array_unique($variables[0]) as $variable) {
            $since = self::sinceItWasReplaced($variable, $before);
            $name = preg_quote($variable, '/');
            // Under a key that is written out it is one part of a value, not one more of a list.
            if (preg_match_all("/(?:{$name}\\s*\\[(?!\\s*['\"][^'\"\$]*['\"]\\s*\\])[^\\]]*\\]\\s*=(?!=)|array_(?:unshift|push)\\s*\\(\\s*{$name}\\s*,)[^;]*toArray\\([^;]*;/s", $since, $adds) > 0) {
                return [implode("\n", $adds[0]), true];
            }
            if (preg_match("/{$name}\\s*(?:\\[[^\\]]*\\]\\s*)?=(?![=>])\\s*[^;]*toArray\\([^;]*;/s", $since, $set) === 1) {
                return [$set[0], self::makesAList($set[0])];
            }
        }

        return [null, false];
    }

    /** The code from where the variable last got another value for certain: neither one made of itself, nor one in a branch that may not have run. */
    private static function sinceItWasReplaced(string $variable, string $before): string
    {
        $name = preg_quote($variable, '/');
        preg_match_all("/(?<=[;{}])\\s*{$name}\\s*=(?![=>])([^;]*);/", $before, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach (array_reverse($all) as [[$statement, $at], [$value]]) {
            if (preg_match("/{$name}\\b/", $value) !== 1 && !self::leavesABlock(substr($before, $at + strlen($statement)))) {
                return substr($before, $at);
            }
        }

        return $before;
    }

    /** Whether the code goes out of the block it begins in. */
    private static function leavesABlock(string $code): bool
    {
        $depth = 0;
        foreach (\PhpToken::tokenize('<?php ' . $code) as $token) {
            $depth += $token->text === '{' || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES]) ? 1 : ($token->text === '}' ? -1 : 0);
            if ($depth < 0) {
                return true;
            }
        }

        return false;
    }

    /** Whether the expression makes a list of what it turns into arrays: array_map(), or an array written out of nothing but such elements and spreads. */
    private static function makesAList(string $expression): bool
    {
        if (str_contains($expression, 'array_map')) {
            return true;
        }
        /** @var list<array{isArray: bool, elements: non-empty-array<int, string>}> $open the brackets not closed yet, with the elements of each so far */
        $open = [];
        $last = '';
        foreach (\PhpToken::tokenize('<?php ' . $expression) as $i => $token) {
            if ($i === 0 || $token->is(T_WHITESPACE)) {
                continue;
            }
            $text = $token->text;
            if (in_array($text, [')', ']', '}'], true)) {
                $closed = array_pop($open);
                if ($closed !== null && $closed['isArray'] && self::areRecords($closed['elements'])) {
                    return true;
                }
            }
            foreach ($open as $at => $bracket) {
                if ($text === ',' && $at === count($open) - 1) {
                    $open[$at]['elements'][] = '';
                } else {
                    $bracket['elements'][count($bracket['elements']) - 1] .= $text . ' ';
                    $open[$at]['elements'] = $bracket['elements'];
                }
            }
            if (in_array($text, ['(', '[', '{'], true)) {
                $isIndex = preg_match('/^[\w$\])}]/', $last) === 1 && !in_array($last, ['return', 'yield'], true);
                $open[] = ['isArray' => ($text === '[' && !$isIndex) || ($text === '(' && strtolower($last) === 'array'), 'elements' => ['']];
            }
            $last = $text;
        }

        return false;
    }

    /**
     * Whether the elements of an array are records and what is spread from another list. Under a key that is written out
     * an element is a part: ['profile' => …, 'seen' => …] is one value.
     *
     * @param array<int, string> $elements each with a space after every token
     */
    private static function areRecords(array $elements): bool
    {
        $records = 0;
        foreach (array_filter($elements) as $element) {
            if (str_contains($element, 'toArray ( ') && preg_match('/^[\'"][^$]*?[\'"] =>/', $element) !== 1) {
                $records++;
            } elseif (!str_starts_with($element, '... ')) {
                return false;
            }
        }

        return $records > 0;
    }

    /**
     * The Domain/Model classes whose toArray() it is: what each variable is made of or declared as; of one that nothing
     * says, each model the file imports that has a toArray().
     *
     * @return list<string>
     */
    private static function models(string $written, string $before, ClassNames $names): array
    {
        $isAModel = static fn (string $class): bool => str_contains('\\' . $class, '\\Domain\\Model\\');
        preg_match_all('/(?:(?<!->)\$(\w+)|[\w)\]])\s*\??->\s*toArray\s*\(/', $written, $converted, PREG_SET_ORDER);
        $models = [];
        foreach ($converted as $one) {
            $types = ($one[1] ?? '') === '' ? [] : self::typesOf($one[1], $written . "\n" . $before, $names);
            array_push($models, ...array_values($types !== []
                ? array_filter($types, $isAModel)
                : array_filter($names->imports, static fn (string $class): bool => $isAModel($class) && (!class_exists($class) || method_exists($class, 'toArray')))));
        }

        return array_values(array_unique($models));
    }

    /** @return list<string> the classes a variable is said to be of, none when nothing says: `object`, `as $one` */
    private static function typesOf(string $variable, string $code, ClassNames $names): array
    {
        if (preg_match("/\\\${$variable}\\s*=\\s*new\\s+([\\w\\\\]+)|([\\w\\\\|&?]+)\\s+(?:&\\s*)?(?:\\.\\.\\.)?\\\${$variable}\\b(?=\\s*[,)=])/", $code, $said) !== 1) {
            return [];
        }
        $written = array_filter(explode('|', strtr(($said[1] ?? '') !== '' ? $said[1] : ($said[2] ?? ''), ['&' => '|', '?' => ''])), static fn (string $type): bool => preg_match('/^(?:.*\\\\)?[A-Z]\w*$/', $type) === 1);

        return array_values(array_map($names->resolve(...), $written));
    }

    /**
     * Whether a mapper of the model's own module names it. A model that does not load has none to be found.
     *
     * @throws \RuntimeException a file of the module that cannot be read may be that mapper
     */
    private static function hasMapper(string $class): bool
    {
        $file = class_exists($class) ? (new \ReflectionClass($class))->getFileName() : false;
        $source = $file === false ? false : strstr(str_replace('\\', '/', $file), '/Domain/Model/', true);
        if ($source === false || !is_dir($source)) {
            return false;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS)) as $candidate) {
            if (!$candidate instanceof \SplFileInfo || $candidate->getExtension() !== 'php') {
                continue;
            }
            $read = @file_get_contents($candidate->getPathname());
            if ($read === false) {
                throw new \RuntimeException("cannot read {$candidate->getPathname()}, which may be the mapper of {$class}");
            }
            if (str_contains($read, 'AsMapper') && in_array($class, self::mapped(self::withoutComments($read)), true)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> the models the mappers of a file keep: `domainModel`, by its name or as the second argument */
    private static function mapped(string $code): array
    {
        $names = ClassNames::of($code);
        $models = [];
        preg_match_all('/#\[[^\]]*?\bAsMapper\s*\((.*?)\)\s*[\],]/s', $code, $mappers);
        foreach ($mappers[1] as $arguments) {
            if (preg_match('/\bdomainModel\s*:\s*([\w\\\\]+)::class/', $arguments, $model) === 1 || preg_match('/^\s*[\w\\\\]+::class\s*,\s*([\w\\\\]+)::class/', $arguments, $model) === 1) {
                $models[] = $names->resolve($model[1]);
            }
        }

        return $models;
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
