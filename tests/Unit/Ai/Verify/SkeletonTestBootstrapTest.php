<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Verify;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Service\Ai\Verify\SkeletonTestBootstrap;

/** The tests of a project skeleton load the skeleton's modules; every other test runs as it did. */
final class SkeletonTestBootstrapTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/skeleton-bootstrap-' . bin2hex(random_bytes(6));
        foreach (['light' => 'project', 'orm' => 'library'] as $package => $type) {
            mkdir($this->root . '/packages/semitexa-' . $package, 0o755, true);
            file_put_contents($this->root . '/packages/semitexa-' . $package . '/composer.json', json_encode(['type' => $type]));
        }
        mkdir(dirname($this->root . '/' . SkeletonTestBootstrap::BOOTSTRAP_REL_PATH), 0o755, true);
        file_put_contents($this->root . '/' . SkeletonTestBootstrap::BOOTSTRAP_REL_PATH, '<?php');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    #[Test]
    public function a_test_of_a_skeleton_gets_its_own_bootstrap(): void
    {
        self::assertSame(
            ['--bootstrap', SkeletonTestBootstrap::BOOTSTRAP_REL_PATH],
            SkeletonTestBootstrap::arguments($this->root, 'packages/semitexa-light/tests/Unit/PageTest.php'),
        );
    }

    #[Test]
    public function every_other_test_runs_as_before(): void
    {
        self::assertSame([], SkeletonTestBootstrap::arguments($this->root, 'packages/semitexa-orm/tests/Unit/OrmTest.php'), 'a library is installed');
        self::assertSame([], SkeletonTestBootstrap::arguments($this->root, 'src/modules/Blog/tests/BlogTest.php'), "the project's own module");
        self::assertSame([], SkeletonTestBootstrap::arguments($this->root, 'packages/semitexa-gone/tests/GoneTest.php'), 'no manifest');
    }

    #[Test]
    public function a_manifest_that_cannot_be_read_stops_the_check(): void
    {
        file_put_contents($this->root . '/packages/semitexa-light/composer.json', '{"type": "proj');

        $this->expectExceptionMessage('packages/semitexa-light/composer.json cannot be read');
        SkeletonTestBootstrap::arguments($this->root, 'packages/semitexa-light/tests/Unit/PageTest.php');
    }

    /**
     * The shipped bootstrap, started as phpunit starts it: with the test's path as
     * the last argument, and in a process of its own without it (a test marked
     * #[RunInSeparateProcess] and #[PreserveGlobalState(false)]), where only the
     * environment says which skeleton is under test (review, dev#441).
     */
    #[Test]
    public function the_shipped_bootstrap_loads_the_modules_and_their_test_helpers(): void
    {
        $module = $this->root . '/packages/semitexa-light/src/modules/Probe';
        mkdir($module . '/src', 0o755, true);
        mkdir($module . '/tests', 0o755, true);
        file_put_contents($module . '/src/Value.php', '<?php namespace App\\Modules\\Probe; final class Value {}');
        file_put_contents($module . '/tests/Helper.php', '<?php namespace App\\Tests\\Modules\\Probe; final class Helper {}');
        $workspace = dirname(__DIR__, 6);
        self::assertFileExists($workspace . '/vendor/semitexa/testing/bootstrap/phpunit.php', 'these tests run by it themselves');
        symlink($workspace . '/vendor', $this->root . '/vendor');
        $child = $this->root . '/child.php';
        $shipped = dirname(__DIR__, 4) . '/' . substr(SkeletonTestBootstrap::BOOTSTRAP_REL_PATH, strlen('packages/semitexa-dev/'));
        file_put_contents($child, '<?php require ' . var_export($shipped, true) . ';
            echo json_encode([class_exists("App\\\\Modules\\\\Probe\\\\Value"), class_exists("App\\\\Tests\\\\Modules\\\\Probe\\\\Helper")]);
            if (isset($argv[1])) { passthru(escapeshellarg(PHP_BINARY) . " " . escapeshellarg(__FILE__)); }');

        exec(sprintf('cd %s && env -u SEMITEXA_SKELETON_UNDER_TEST %s %s packages/semitexa-light/tests/Unit/PageTest.php 2>&1', escapeshellarg($this->root), escapeshellarg(PHP_BINARY), escapeshellarg($child)), $output);

        self::assertSame('[true,true][true,true]', implode('', $output), 'the process phpunit was started in, then one of its own');
    }
}
