<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service;

/**
 * The repository a hook was started for, which git leaves in the environment. It goes before `git -C <repository>`: with
 * it there, every package was compared with that one repository, or with its index
 * (tk-verify-git-follows-an-inherited-git-dir).
 *
 * bin/semitexa runs a command in the container, where that environment does not come. A project that runs PHP on the
 * host has it.
 */
final class InheritedGit
{
    /** Where git looks. The same that resources/skills-install.sh and the release's gate forget. */
    private const array NAMES = ['GIT_DIR', 'GIT_WORK_TREE', 'GIT_INDEX_FILE', 'GIT_COMMON_DIR', 'GIT_OBJECT_DIRECTORY', 'GIT_ALTERNATE_OBJECT_DIRECTORIES', 'GIT_PREFIX'];

    /** Called by whoever starts git, before it does: this process and all it starts ask the repository they name. */
    public static function forget(): void
    {
        foreach (self::NAMES as $name) {
            putenv($name);
        }
    }
}
