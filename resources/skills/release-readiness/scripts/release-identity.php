<?php

declare(strict_types=1);

/**
 * Every commit and tag this process makes from here on is signed by the GitHub
 * account that cuts the release, at the private address GitHub gives it.
 *
 * Without this git takes the machine's own settings, and the address there need
 * not be one for the public, which reads every commit and tag of a release.
 *
 * It asks `gh`, so no name or address stands in this file, and it ends the run
 * when there is no answer: the only other answer is those settings.
 * Call it before the first change. The variables win over every git config and
 * reach git through exec().
 */
function signAsGitHubAccount(): void
{
    exec('gh api user 2>/dev/null', $output, $exit);
    $account = $exit === 0 ? json_decode(implode("\n", $output), true) : null;
    $account = is_array($account) ? $account : [];
    $id = $account['id'] ?? null;
    $login = $account['login'] ?? null;
    if (!is_int($id) || !is_string($login) || preg_match('/^[A-Za-z0-9_-]+$/D', $login) !== 1) {
        fwrite(
            STDERR,
            "Cannot tell which GitHub account signs this release, and git's own settings may hold an address\n"
            . "that must not be public. Nothing was changed. Check `gh auth status` and run this again.\n"
        );
        exit(1);
    }

    $name = is_string($account['name'] ?? null) && trim($account['name']) !== '' ? trim($account['name']) : $login;
    foreach (['AUTHOR', 'COMMITTER'] as $role) {
        putenv("GIT_{$role}_NAME={$name}");
        putenv("GIT_{$role}_EMAIL={$id}+{$login}@users.noreply.github.com");
    }
}
