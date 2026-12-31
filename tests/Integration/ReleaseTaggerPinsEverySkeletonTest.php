<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A cut rewrites the exact pins of both project skeletons, the light one too.
 *
 * A skeleton requires its packages at exact versions. One the tagger does not
 * know would keep the versions of the day it was made: its tag would go out and
 * a new project would install packages of an older release.
 */
final class ReleaseTaggerPinsEverySkeletonTest extends TestCase
{
    private const VERSION = '2027.01.05.1000';
    private const BEFORE = '2026.12.31.0130';

    #[Test]
    public function the_light_skeleton_gets_the_versions_of_this_cut(): void
    {
        $candidate = $this->candidate('semitexa/essential', ['semitexa/core' => self::BEFORE, 'semitexa/orm' => self::BEFORE], ['phpunit/phpunit' => '^10.5', 'semitexa/testing' => self::BEFORE]);

        self::assertSame(['semitexa/core' => self::VERSION, 'semitexa/orm' => self::BEFORE], $candidate['updated_require'], 'orm is not in this cut, so its last release stays');
        self::assertSame(['phpunit/phpunit' => '^10.5', 'semitexa/testing' => self::VERSION], $candidate['updated_require_dev'], 'a package that is not ours is left alone');
        self::assertTrue($candidate['pins_changed']);
    }

    #[Test]
    public function the_report_names_only_what_the_skeleton_pins(): void
    {
        $candidate = $this->candidate('semitexa/essential', ['semitexa/core' => self::BEFORE], []);

        self::assertSame(['Pin semitexa/core to ' . self::VERSION], array_column($candidate['changes'], 'subject'), 'cms was released too, and the light skeleton has no cms');
    }

    #[Test]
    public function a_cut_that_moves_none_of_its_packages_does_not_tag_it_again(): void
    {
        self::assertNull($this->candidate('semitexa/essential', ['semitexa/orm' => self::BEFORE], [], tagged: true));
        self::assertNotNull($this->candidate('semitexa/essential', ['semitexa/orm' => self::BEFORE], [], tagged: false), 'its own change waits for a tag');
    }

    #[Test]
    public function a_pinned_package_outside_the_release_set_is_refused_by_name(): void
    {
        $output = $this->evaluate('buildSkeletonReleaseCandidate($in["plan"], $in["states"], $in["released"])', $this->input('semitexa/essential', ['semitexa/absent' => self::BEFORE], [], true));

        self::assertStringContainsString('required by semitexa/essential: semitexa/absent', $output);
    }

    #[Test]
    public function ultimate_is_tagged_last(): void
    {
        $order = json_decode($this->evaluate('SKELETON_PACKAGES', []), true);

        self::assertSame(['semitexa/essential', 'semitexa/ultimate'], $order, "ultimate's tag starts the Published install run, which looks for everything else on Packagist");
    }

    /** Asked for a skeleton the clone does not hold, the run said "All packages are up to date" and ended with success (review, dev#441). */
    #[Test]
    public function a_skeleton_asked_for_and_not_in_the_clone_is_not_up_to_date(): void
    {
        $nothing = fn (?string $filter, array $candidates, array $plans): string => $this->evaluate('filterFoundNothing($in["filter"], $in["candidates"], $in["plans"])', ['filter' => $filter, 'candidates' => $candidates, 'plans' => $plans]);
        $ultimate = ['semitexa/ultimate' => ['name' => 'semitexa/ultimate']];

        self::assertSame('true', $nothing('semitexa/essential', [], []));
        self::assertSame('false', $nothing('semitexa/ultimate', [], $ultimate), 'here, and maybe already aligned');
        self::assertSame('true', $nothing('semitexa/core', [], $ultimate), 'a package already tagged, as before');
        self::assertSame('false', $nothing('semitexa/core', [['name' => 'semitexa/core']], []));
        self::assertSame('false', $nothing(null, [], []), 'an unfiltered run needs no essential');
    }

    /**
     * @param array<string, string> $require
     * @param array<string, string> $requireDev
     * @return array<string, mixed>|null
     */
    private function candidate(string $skeleton, array $require, array $requireDev, bool $tagged = true): ?array
    {
        $output = $this->evaluate('buildSkeletonReleaseCandidate($in["plan"], $in["states"], $in["released"])', $this->input($skeleton, $require, $requireDev, $tagged));
        $candidate = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($candidate === null || is_array($candidate));

        return $candidate;
    }

    /**
     * @param array<string, string> $require
     * @param array<string, string> $requireDev
     * @return array<string, mixed>
     */
    private function input(string $skeleton, array $require, array $requireDev, bool $tagged): array
    {
        $states = [];
        foreach (['core', 'orm', 'testing', 'cms'] as $package) {
            $states['semitexa/' . $package] = ['name' => 'semitexa/' . $package, 'current_release_version' => self::BEFORE];
        }

        return [
            'plan' => [
                'name' => $skeleton,
                'composer_path' => '/nowhere/composer.json',
                'package_dir' => '/nowhere',
                'composer' => ['require' => $require, 'require-dev' => $requireDev],
                'info' => ['latest_tag' => self::BEFORE, 'current_release_version' => self::BEFORE, 'head_sha' => 'abc', 'head_sha_short' => 'abc', 'head_subject' => 'a change', 'head_has_release_tag' => $tagged],
            ],
            'states' => $states,
            'released' => array_map(
                static fn (string $name): array => ['name' => $name, 'version' => self::VERSION, 'info' => ['head_sha' => 'def']],
                in_array('semitexa/core', array_keys($require), true) ? ['semitexa/core', 'semitexa/testing', 'semitexa/cms'] : ['semitexa/cms'],
            ),
        ];
    }

    /** @param array<string, mixed> $input */
    private function evaluate(string $expression, array $input): string
    {
        $driver = tempnam(sys_get_temp_dir(), 'skeleton-pins-');
        self::assertIsString($driver);
        file_put_contents($driver, '<?php define("BUMP_PACKAGES_LIBRARY_MODE", true); require $argv[1]; $in = json_decode($argv[2], true); echo json_encode(' . $expression . ');');
        $script = dirname(__DIR__, 2) . '/resources/skills/release-readiness/scripts/bump-packages.php';
        exec(sprintf('RELEASE_VERSION=%s php %s %s %s 2>&1', self::VERSION, escapeshellarg($driver), escapeshellarg($script), escapeshellarg((string) json_encode($input))), $output);
        unlink($driver);

        return implode("\n", $output);
    }
}
