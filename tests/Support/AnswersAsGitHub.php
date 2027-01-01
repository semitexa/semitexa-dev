<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Support;

/** A `gh` of the test's own, first on the PATH of the script it runs: these tests never ask GitHub. */
trait AnswersAsGitHub
{
    /** @return string the PATH to run with; $account null is a gh nobody is signed in to */
    private function pathWithGitHub(string $root, ?string $account = '{"id":4242,"login":"cut-er","name":"Cut Er"}'): string
    {
        $bin = $root . '/gh-' . ($account === null ? 'signed-out' : 'signed-in');
        if (!is_dir($bin)) {
            mkdir($bin);
            file_put_contents($bin . '/gh', "#!/bin/sh\n" . ($account === null ? 'echo "not signed in" >&2; exit 4' : '[ "$*" = "api user" ] && echo ' . escapeshellarg($account)) . "\n");
            chmod($bin . '/gh', 0755);
        }

        return $bin . ':' . getenv('PATH');
    }
}
