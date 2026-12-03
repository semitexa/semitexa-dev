<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify\Structure;

/**
 * One rule, "a class of this role lives under its home": a class the
 * framework discovers by an attribute and calls, which nothing injects
 * (d-20261203-application-ui-layout). Each role is one instance: a scheduled
 * job under Application/Job ({@see self::scheduledJob()}), a form under
 * Application/Ui/Form ({@see self::form()}).
 *
 * Global like `command_wrong_location`, but read from what the class declares
 * ({@see ClassDeclaration}) rather than its basename, and over the whole code
 * root: a directory the allowlist walk rejects or treats as opaque hides
 * nothing.
 *
 * Two severities. A class that already exists elsewhere is a warning for one
 * release, since moving it may need more than the file (a job's class name is
 * stored in schedule rows). A file the verified change ADDS is an error: the
 * move is free then.
 */
final class DeclarationPlacement
{
    public const JOB_PATH  = 'Application/Job';
    public const FORM_PATH = 'Application/Ui/Form';
    /** What an unreadable file is expected to be: each role reports it, the check keeps one. */
    public const READABLE = 'a readable PHP file';

    /**
     * @param string        $code          the violation code
     * @param string        $home          module-relative home of the role
     * @param string        $noun          what one is called in a message ("scheduled job")
     * @param string        $attribute     the attribute that declares it
     * @param string|null   $contract      an interface that declares it too
     * @param string        $suffix        the class-name ending its home expects
     * @param list<string>  $keptSuffixes  other endings a name may keep (a fieldless form stays an ...Action)
     * @param string        $existingFix   how to move one that exists; %s is the target
     */
    private function __construct(
        private readonly string $projectRoot,
        private readonly string $code,
        private readonly string $home,
        private readonly string $noun,
        private readonly string $attribute,
        private readonly ?string $contract,
        private readonly string $suffix,
        private readonly array $keptSuffixes,
        private readonly string $existingFix,
    ) {}

    public static function scheduledJob(string $projectRoot): self
    {
        return new self(
            $projectRoot,
            ModuleStructureViolation::CODE_JOB_WRONG_LOCATION,
            self::JOB_PATH,
            'scheduled job',
            'AsScheduledJob',
            'ScheduledJobInterface',
            'Job',
            [],
            'Move it to %s with its namespace. The scheduler runs a job by the class name stored in its schedule row, so migrate the schedule rows of an existing job (an #[AsDataPatch]) in the same change.',
        );
    }

    public static function form(string $projectRoot): self
    {
        return new self(
            $projectRoot,
            ModuleStructureViolation::CODE_FORM_WRONG_LOCATION,
            self::FORM_PATH,
            'form',
            'AsFormSubmitAction',
            null,
            'Form',
            ['Action'],
            'Move it to %s with its namespace, and update the imports of the class. A form is found by the name in its #[AsFormSubmitAction], never by its class, so no template or stored row changes.',
        );
    }

    /** @return list<self> every role, in the order their violations are listed */
    public static function all(string $projectRoot): array
    {
        return [self::scheduledJob($projectRoot), self::form($projectRoot)];
    }

    /**
     * @param list<string> $addedFiles project-relative paths the change being verified adds
     *
     * @return list<ModuleStructureViolation>
     */
    public function violations(DetectedModule $module, array $addedFiles = []): array
    {
        $codeRootRel = $module->relativePath . '/src';
        $codeRoot    = $this->projectRoot . '/' . $codeRootRel;
        if (!is_dir($codeRoot)) {
            return [];
        }
        $added = [];
        foreach ($addedFiles as $path) {
            $added[ltrim($path, '/')] = true;
        }

        $violations = [];
        foreach ($this->phpFilesOutsideHome($codeRoot) as $inside) {
            // Only a regular file is read: a link to a device (/dev/zero) never ends.
            $source = is_file($codeRoot . '/' . $inside) ? @file_get_contents($codeRoot . '/' . $inside) : false;
            if ($source === false) {
                // A file that cannot be read was not checked: say so, never pass it.
                $violations[] = new ModuleStructureViolation(
                    code: $this->code,
                    module: $module->relativePath,
                    path: $codeRootRel . '/' . $inside,
                    message: sprintf("'%s' cannot be read, so whether it is a %s outside %s/ is unknown.", basename($inside), $this->noun, $this->home),
                    expected: self::READABLE,
                    actual: 'unreadable (permissions, or a link to nothing or to no regular file)',
                    suggestedFix: 'Make the file readable or remove it, then verify again.',
                );
                continue;
            }
            if (!ClassDeclaration::declares($source, $this->attribute, $this->contract)) {
                continue;
            }

            $path   = $codeRootRel . '/' . $inside;
            $isNew  = isset($added[$path]);
            $file   = basename($inside);
            $target = sprintf('%s/%s/<Feature>/%s.php', $codeRootRel, $this->home, $this->targetName(basename($inside, '.php')));

            $violations[] = new ModuleStructureViolation(
                code: $this->code,
                module: $module->relativePath,
                path: $path,
                message: $isNew
                    ? sprintf("New %s '%s' is outside %s/. Create it at %s.", $this->noun, $file, $this->home, $target)
                    : sprintf("%s '%s' is outside %s/; its home is %s. A warning in this release, an error in the next.", ucfirst($this->noun), $file, $this->home, $target),
                expected: $target,
                actual: $path,
                suggestedFix: $isNew
                    ? sprintf('Move the new file to %s and set its namespace to match. Nothing stores its class name yet, so the move is free now.', $target)
                    : sprintf($this->existingFix, $target),
                severity: $isNew ? ModuleStructureViolation::SEVERITY_ERROR : ModuleStructureViolation::SEVERITY_WARNING,
            );
        }

        return $violations;
    }

    private function targetName(string $name): string
    {
        foreach ([$this->suffix, ...$this->keptSuffixes] as $suffix) {
            if (str_ends_with($name, $suffix)) {
                return $name;
            }
        }

        return $name . $this->suffix;
    }

    /**
     * @return list<string> paths inside the code root, sorted
     */
    private function phpFilesOutsideHome(string $codeRoot): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($codeRoot, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            // Not isFile(): a link to nothing is a candidate too, and is reported as unreadable.
            if (!$file instanceof \SplFileInfo || $file->isDir() || $file->getExtension() !== 'php') {
                continue;
            }
            $inside = substr($file->getPathname(), strlen($codeRoot) + 1);
            if (!str_starts_with($inside, $this->home . '/')) {
                $files[] = $inside;
            }
        }
        sort($files);

        return $files;
    }
}
