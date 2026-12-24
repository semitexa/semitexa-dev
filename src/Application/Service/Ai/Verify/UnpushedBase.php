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
    /** @var array<string, ?string> */
    private array $known = [];

    public function __construct(private readonly ProcessRunner $processRunner = new ShellProcessRunner()) {}

    /**
     * HEAD when every commit is pushed, and where no remote branch is known at all: there a commit
     * is where a change ends. Null when commits wait for a push and no remote has any before them,
     * as far as git can tell: the whole branch is the change.
     *
     * @throws \RuntimeException when git cannot say
     */
    public function of(string $directory): ?string
    {
        $repository = $directory;
        while (!file_exists($repository . '/.git') && dirname($repository) !== $repository) {
            $repository = dirname($repository);
        }

        return array_key_exists($repository, $this->known) ? $this->known[$repository] : $this->known[$repository] = $this->find($repository);
    }

    private function find(string $repository): ?string
    {
        $head = $this->git($repository, 'rev-parse', '--verify', '-q', 'HEAD^{commit}');
        if ($head['exit'] !== 0) {
            return 'HEAD'; // No commit yet, so none that waits.
        }
        preg_match_all('~^refs/remotes/\S+$~m', $this->git($repository, 'for-each-ref', '--format=%(refname)', 'refs/remotes')['output'], $remotes);
        if ($remotes[0] === []) {
            return $this->namesAnUpstream($repository) ? null : 'HEAD';
        }
        $base = $this->git($repository, 'merge-base', 'HEAD', ...$remotes[0]);
        if ($base['exit'] > 1) { // 1: they share no commit.
            throw new \RuntimeException("cannot tell which commits of {$repository} wait for a push: " . trim($base['output']));
        }

        return self::commitIn($base['output']) === self::commitIn($head['output']) ? 'HEAD' : self::commitIn($base['output']);
    }

    /** A clone of an empty repository does before its first push. */
    private function namesAnUpstream(string $repository): bool
    {
        $branch = $this->git($repository, 'symbolic-ref', '-q', 'HEAD');
        // Not --short: with a tag of the same name it says heads/<branch>.
        $name = preg_replace('~^refs/heads/~', '', trim($branch['output']));

        return $branch['exit'] === 0 && $this->git($repository, 'config', '--get', "branch.{$name}.merge")['exit'] === 0;
    }

    /** On a line of its own: git may print a warning before it. */
    private static function commitIn(string $output): ?string
    {
        return preg_match('/^[0-9a-f]{40,64}$/m', $output, $commit) === 1 ? $commit[0] : null;
    }

    /** @return array{exit: int, output: string, failure?: string} */
    private function git(string $repository, string ...$arguments): array
    {
        // safe.directory: ai:verify runs as whichever user the container gives it, and git refuses
        // a repository another user owns.
        return $this->processRunner->run(['git', '-c', 'safe.directory=*', '-C', $repository, ...array_values($arguments)], $repository);
    }
}
