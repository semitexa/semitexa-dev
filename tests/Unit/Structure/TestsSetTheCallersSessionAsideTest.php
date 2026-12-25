<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Structure;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Tests\Unit\Presence\OutsideTheCallersSession;

/**
 * An agent runs these tests with its session in the environment. A test that changes into a project
 * of its own takes that session, and the registry it is in, along: {@see OutsideTheCallersSession}.
 */
final class TestsSetTheCallersSessionAsideTest extends TestCase
{
    /** Why this guard exists; ai:verify prints it when the guard fails (PhpunitFailureHeadline). */
    public const RATIONALE = 'Why: a test that writes tasks in a project of its own took the session of the agent that ran it. Under one that had ended its commands were refused; under a live one they left marks in the registry all agents share. Learned 2026-12-25: 47 of 97 cases of the ai:work tests failed that way.';

    #[Test]
    public function a_test_that_reads_the_registry_from_a_project_of_its_own_uses_the_helper(): void
    {
        $readers = array_keys(self::filesWith('~\bAgentRegistry\b~', dirname(__DIR__, 3) . '/src'));
        self::assertContains('AiWorkCommand', $readers);

        $inAProjectOfItsOwn = array_filter(
            // One of them made by hand, or the framework's console, which has every command.
            self::filesWith('~\bnew (?:' . implode('|', $readers) . ')\b|^use Semitexa\\\\Core\\\\Console\\\\Application;~m', dirname(__DIR__, 2)),
            static fn (string $code): bool => str_contains($code, 'chdir('),
        );
        self::assertArrayHasKey('AiWorkCommandTest', $inAProjectOfItsOwn);
        self::assertArrayHasKey('AiCommandsDeclareOutputsTest', $inAProjectOfItsOwn);

        self::assertSame([], array_keys(array_filter(
            $inAProjectOfItsOwn,
            static fn (string $code): bool => !str_contains($code, '    use OutsideTheCallersSession;'),
        )));
    }

    /** @return array<string, string> the code of each class whose file has the pattern, by its short name */
    private static function filesWith(string $pattern, string $directory): array
    {
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $code = file_get_contents($file->getPathname());
            self::assertIsString($code, 'this guard cannot clear a file it cannot read: ' . $file->getPathname());
            if (preg_match($pattern, $code) === 1) {
                $found[$file->getBasename('.php')] = $code;
            }
        }
        ksort($found);

        return $found;
    }
}
