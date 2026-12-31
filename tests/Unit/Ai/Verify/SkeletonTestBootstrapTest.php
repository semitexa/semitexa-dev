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
    public function the_shipped_bootstrap_is_there(): void
    {
        self::assertFileExists(dirname(__DIR__, 4) . '/' . substr(SkeletonTestBootstrap::BOOTSTRAP_REL_PATH, strlen('packages/semitexa-dev/')));
    }
}
