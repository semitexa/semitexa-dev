<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify\Mechanism;

use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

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
        $code = self::parsed($file, $source);
        $imported = self::importedModels($code);

        $findings = [];
        foreach (SettingWrites::in($code) as ['line' => $line, 'method' => $method, 'kept' => $kept]) {
            // Of one that nothing says what it is: each model the file imports.
            $said = [];
            foreach ($kept->isList as $class => $isList) {
                foreach ($class === '' ? $imported : [$class] as $one) {
                    $said[$one] = ($said[$one] ?? false) || $isList;
                }
            }
            $models = array_filter($said, fn (string $class): bool => self::isAModel($class) && !($this->isKeptInATable)($class), ARRAY_FILTER_USE_KEY);
            if ($models === []) {
                continue;
            }
            // Of a list and one object beside it the list is what is wrong.
            $isList = in_array(true, $models, true);
            $models = array_keys($models, $isList, true);
            $what = implode(' or ', array_map(static fn (string $class): string => substr((string) strrchr('\\' . $class, '\\'), 1), $models));
            $findings[] = new MechanismFinding($file, $line, self::CAPABILITY, $isList
                ? "{$method}() at line {$line} keeps a list of {$what} in one setting, and no #[AsMapper] keeps that model in a table; the list is read and written whole, so two requests at once lose a record"
                : "{$method}() at line {$line} keeps {$what} in a setting: right for a value somebody sets, but a record that is listed, looked up or changed by several belongs in a table", isRemark: !$isList);
        }

        return $findings;
    }

    /**
     * @return array<Node> its names resolved
     *
     * @throws \RuntimeException what cannot be parsed is not cleared
     */
    private static function parsed(string $file, string $code): array
    {
        try {
            return (new NodeTraverser(new NameResolver()))->traverse((new ParserFactory())->createForHostVersion()->parse($code) ?? []);
        } catch (Error $e) {
            throw new \RuntimeException("cannot read {$file}: {$e->getMessage()}", 0, $e);
        }
    }

    private static function isAModel(string $class): bool
    {
        return str_contains('\\' . $class, '\\Domain\\Model\\');
    }

    /**
     * @param array<Node> $code
     * @return list<string> the Domain/Model classes the file imports that have a toArray(), as far as they load
     */
    private static function importedModels(array $code): array
    {
        $models = [];
        foreach ((new NodeFinder())->find($code, static fn (Node $node): bool => $node instanceof Stmt\Use_ || $node instanceof Stmt\GroupUse) as $use) {
            foreach ($use instanceof Stmt\Use_ || $use instanceof Stmt\GroupUse ? $use->uses : [] as $one) {
                $class = ($use instanceof Stmt\GroupUse ? $use->prefix->toString() . '\\' : '') . $one->name->toString();
                if (self::isAModel($class) && (!class_exists($class) || method_exists($class, 'toArray'))) {
                    $models[] = $class;
                }
            }
        }

        return $models;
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
            if (str_contains($read, 'AsMapper') && in_array($class, self::mapped(self::parsed($candidate->getPathname(), $read)), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<Node> $code
     * @return list<string> the models its mappers keep: `domainModel`, by its name or as the second argument
     */
    private static function mapped(array $code): array
    {
        $models = [];
        foreach ((new NodeFinder())->findInstanceOf($code, Node\Attribute::class) as $attribute) {
            foreach ($attribute->name->getLast() === 'AsMapper' ? $attribute->args : [] as $i => $argument) {
                $model = $argument->value;
                if (($argument->name === null ? $i === 1 : $argument->name->toString() === 'domainModel') && $model instanceof Node\Expr\ClassConstFetch && $model->class instanceof Node\Name) {
                    $models[] = $model->class->toString();
                }
            }
        }

        return $models;
    }
}
