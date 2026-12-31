<?php

declare(strict_types=1);

/**
 * The phpunit bootstrap ai:verify gives the tests of a project skeleton
 * (packages/<name>, composer type "project"): the usual one, and the modules of
 * the skeleton the test lies in. In a project made from the skeleton they are the
 * project's own src/modules; in the framework workspace nothing else loads them.
 *
 * The test's path is the last argument phpunit was started with.
 */

require getcwd() . '/vendor/semitexa/testing/bootstrap/phpunit.php';

(static function (): void {
    $arguments = $_SERVER['argv'] ?? [];
    $path = is_array($arguments) ? end($arguments) : false;
    if (is_string($path) && preg_match('#^(packages/[^/]+)/#', $path, $match) === 1) {
        \Semitexa\Core\Boot\LocalModuleAutoloadRegistrar::register(getcwd() . '/' . $match[1]);
    }
})();
