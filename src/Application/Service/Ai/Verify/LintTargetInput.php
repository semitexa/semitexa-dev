<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify;

/**
 * What a planned lint is run with. Most lints read the whole tree and take
 * nothing; the ones here are given the files that scheduled them.
 */
final class LintTargetInput
{
    /**
     * @param list<string> $triggeredBy the changed files that scheduled the lint
     * @return array<string, string|bool|list<string>>
     */
    public static function of(string $commandName, array $triggeredBy, bool $broad): array
    {
        if ($triggeredBy === []) {
            return [];
        }

        return match ($commandName) {
            // Narrowed to the changed files; a broad run reads every application file.
            'lint:mechanisms' => $broad ? [] : ['--file' => $triggeredBy],
            // The lint walks the directories a project keeps scripts in, and a changed script may
            // lie in none of them (a root-level deploy.sh): unnamed, it was a target that read
            // nothing and passed (review, dev#282). A broad run reads the project and these.
            'lint:shell-fallbacks' => ['--file' => $triggeredBy] + ($broad ? ['--all' => true] : []),
            // The changed files of the package; the lint reads every extractor when one of them is a test or a class no extractor runs, and on a broad run.
            'lint:graph-extractors' => ['--file' => $triggeredBy] + ($broad ? ['--all' => true] : []),
            // The packages the changed files belong to; a broad run reads every package.
            // A manifest change reads every package: a new, longer namespace prefix moves an unchanged file's edge to it (review, dev#355).
            'lint:dependencies' => $broad || array_filter($triggeredBy, static fn (string $file): bool => basename($file) === 'composer.json') !== [] ? [] : ['--file' => $triggeredBy],
            // A changed page that is public on a path that sounds private is asked why (tk-guard-sensitive-path-public);
            // one that was there before is only listed, and so is every one on a broad run.
            'lint:access' => $broad ? [] : ['--path' => $triggeredBy],
            // The tokens are read everywhere; what the changed templates look like is remarked on, on a broad run too.
            'lint:css-tokens' => ['--path' => $triggeredBy],
            default => [],
        };
    }
}
