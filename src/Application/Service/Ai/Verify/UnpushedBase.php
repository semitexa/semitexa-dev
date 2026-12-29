<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify;

/**
 * Where the change somebody is working on begins: the last commit of a checkout that a remote has too.
 *
 * A commit that is not pushed yet is still the change. Measured against HEAD it holds none: the
 * run that failed before the commit passed after it, on the same bytes, and the push hook took
 * that pass (phpstan_types until 2026-12-21, lint:test-integrity until 2026-12-24).
 *
 * Any branch of any remote counts, not the upstream alone: a branch made here has none until its
 * first push, and one merged on the host loses it when its remote branch is deleted.
 */
final class UnpushedBase
{
    /** @var array<string, list<string>> */
    private array $known = [];

    public function __construct(private readonly ProcessRunner $processRunner = new ShellProcessRunner()) {}

    /**
     * The tip itself when every commit is pushed, and where no remote branch is known at all: there a
     * commit is where a change ends. Null when commits wait for a push and no remote has any before
     * them, as far as git can tell: the whole branch is the change.
     *
     * @param string $tip the branch or the commit that is asked about; the checkout's own by default
     * @throws \RuntimeException when git cannot say
     */
    public function of(string $directory, string $tip = 'HEAD'): ?string
    {
        return $this->allOf($directory, $tip)[0] ?? null;
    }

    /**
     * Every such commit, none where {@see of()} has none. A merge of two branches that are pushed both comes after the
     * last commit of each, and neither has what the other brought: who asks what the change took away needs them all.
     *
     * @return list<string>
     * @throws \RuntimeException when git cannot say
     */
    public function allOf(string $directory, string $tip = 'HEAD'): array
    {
        $repository = $directory;
        while (!file_exists($repository . '/.git') && dirname($repository) !== $repository) {
            $repository = dirname($repository);
        }

        $asked = $repository . "\0" . $tip;

        return $this->known[$asked] ??= $this->find($repository, $tip);
    }

    /**
     * Whether a commit that waits for a push touched the file. After the commit that deletes one,
     * and before the push, that is where git still knows it. A merge that left out what a merged
     * branch has touched it too: git passes over one that is like its first parent (--full-history).
     *
     * @throws \RuntimeException when git cannot say
     */
    public function touched(string $repository, string $path): bool
    {
        $base = $this->of($repository);

        return $base !== 'HEAD' && preg_match('/^[0-9a-f]{40,64}$/m', (string) $this->ask(
            $repository, '--literal-pathspecs', 'rev-list', '--full-history', '-n', '1', ($base === null ? '' : $base . '..') . 'HEAD', '--', $path,
        )) === 1;
    }

    /** @return list<string> */
    private function find(string $repository, string $tip): array
    {
        $head = $this->ask($repository, 'rev-parse', '--verify', '-q', $tip . '^{commit}');
        if ($head === null) {
            return [$tip]; // No commit yet, so none that waits.
        }
        preg_match_all('~^refs/remotes/\S+$~m', (string) $this->ask($repository, 'for-each-ref', '--format=%(refname)', 'refs/remotes'), $remotes);
        if ($remotes[0] === []) {
            $this->refuseWhatGitPassedOver($repository);

            return $this->namesAnUpstream($repository) ? [] : [$tip];
        }
        $bases = $this->ask($repository, 'merge-base', '--all', $tip, ...$remotes[0]);
        if ($bases === null) {
            return []; // They share no commit.
        }
        $bases = self::commitsIn($repository, $bases);

        return $bases === [self::commitsIn($repository, $head)[0]] ? [$tip] : $bases;
    }

    /**
     * Git ends well and lists nothing where it may not read the remote branches. When it lists some,
     * the base is an older commit and more is checked; when none, a file still there is a branch the
     * change was not compared with. A symbolic one is not: origin/HEAD outlives what it points at.
     */
    private function refuseWhatGitPassedOver(string $repository): void
    {
        $common = (string) preg_replace('/^.*\n/s', '', trim((string) $this->ask($repository, 'rev-parse', '--git-common-dir'))); // a warning comes first
        $branches = (str_starts_with($common, '/') ? $common : $repository . '/' . $common) . '/refs/remotes';
        if (!is_dir($branches)) {
            return;
        }
        try {
            $files = iterator_to_array(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($branches, \FilesystemIterator::SKIP_DOTS)));
        } catch (\UnexpectedValueException $closed) {
            throw self::cannotTell($repository, $closed->getMessage());
        }
        foreach (array_keys($files) as $file) {
            if (!is_readable((string) $file) || !str_starts_with((string) file_get_contents((string) $file), 'ref: ')) {
                throw self::cannotTell($repository, "git does not read {$file}");
            }
        }
    }

    /** A clone of an empty repository does before its first push. */
    private function namesAnUpstream(string $repository): bool
    {
        $branch = $this->ask($repository, 'symbolic-ref', '-q', 'HEAD');
        // Not --short: with a tag of the same name it says heads/<branch>.
        $name = preg_replace('~^refs/heads/~', '', trim((string) $branch));

        return $branch !== null && $this->ask($repository, 'config', '--get', "branch.{$name}.merge") !== null;
    }

    /**
     * Each on a line of its own: git may print a warning before them.
     *
     * @return non-empty-list<string>
     */
    private static function commitsIn(string $repository, string $output): array
    {
        preg_match_all('/^[0-9a-f]{40,64}$/m', $output, $commits);

        return $commits[0] !== [] ? $commits[0] : throw self::cannotTell($repository, 'no commit in: ' . trim($output));
    }

    /**
     * What git prints, or null for its "no": it ends with 1 where there is no such commit, branch,
     * setting or common ancestor. Every other end is no answer.
     *
     * @throws \RuntimeException
     */
    private function ask(string $repository, string ...$arguments): ?string
    {
        // safe.directory: ai:verify runs as whichever user the container gives it, and git refuses
        // a repository another user owns.
        $git = $this->processRunner->run(['git', '-c', 'safe.directory=*', '-C', $repository, ...array_values($arguments)], $repository);
        if (isset($git['failure']) || $git['exit'] > 1 || $git['exit'] < 0) {
            throw self::cannotTell($repository, trim($git['output']));
        }

        return $git['exit'] === 0 ? $git['output'] : null;
    }

    private static function cannotTell(string $repository, string $why): \RuntimeException
    {
        return new \RuntimeException("cannot tell which commits of {$repository} wait for a push: {$why}");
    }
}
