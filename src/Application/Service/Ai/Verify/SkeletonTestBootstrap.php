<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify;

/**
 * The phpunit arguments that let a project skeleton's own tests load its modules.
 *
 * A skeleton (semitexa/essential, semitexa/ultimate: composer type "project")
 * is not installed in the workspace that develops it, so its src/modules is not
 * the project's and its tests die on "Class App\Modules\... does not exist".
 */
final class SkeletonTestBootstrap
{
    public const BOOTSTRAP_REL_PATH = 'packages/semitexa-dev/resources/phpunit/skeleton-bootstrap.php';

    /**
     * @return list<string> none for a test that lies in no skeleton
     * @throws \RuntimeException the manifest is there and cannot be read: whether the test needs the bootstrap is not known
     */
    public static function arguments(string $projectRoot, string $testPath): array
    {
        if (preg_match('#^(packages/[^/]+)/#', $testPath, $match) !== 1) {
            return [];
        }

        $root = rtrim($projectRoot, '/') . '/';
        $path = $root . $match[1] . '/composer.json';
        if (!is_file($path)) {
            return [];
        }
        $json = @file_get_contents($path);
        $manifest = $json === false ? null : json_decode($json, true);
        if (!is_array($manifest)) {
            throw new \RuntimeException($match[1] . '/composer.json cannot be read');
        }
        if (($manifest['type'] ?? null) !== 'project' || !is_file($root . self::BOOTSTRAP_REL_PATH)) {
            return [];
        }

        return ['--bootstrap', self::BOOTSTRAP_REL_PATH];
    }
}
