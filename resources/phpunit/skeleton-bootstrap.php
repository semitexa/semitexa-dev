<?php

declare(strict_types=1);

/**
 * The phpunit bootstrap ai:verify gives the tests of a project skeleton
 * (packages/<name>, composer type "project"): the usual one, and the modules of
 * the skeleton the test lies in, with their test classes. In a project made from
 * the skeleton they are the project's own src/modules; in the framework workspace
 * nothing else loads them.
 *
 * The test's path is the last argument phpunit was started with. A test that runs
 * in a process of its own starts without that argument, so the skeleton's path is
 * kept in the environment, which such a process inherits.
 */

require getcwd() . '/vendor/semitexa/testing/bootstrap/phpunit.php';

(static function (): void {
    $arguments = $_SERVER['argv'] ?? [];
    $path = is_array($arguments) ? end($arguments) : false;
    $skeleton = is_string($path) && preg_match('#^(packages/[^/]+)/#', $path, $match) === 1
        ? $match[1]
        : getenv('SEMITEXA_SKELETON_UNDER_TEST');
    if (!is_string($skeleton) || $skeleton === '') {
        return;
    }
    putenv('SEMITEXA_SKELETON_UNDER_TEST=' . $skeleton);

    $root = getcwd() . '/' . $skeleton;
    \Semitexa\Core\Boot\LocalModuleAutoloadRegistrar::register($root);

    // Here and not by LocalModuleTestAutoloadRegistrar: it registers once in a
    // process, and the usual bootstrap has just done so for the workspace.
    /** @var \Composer\Autoload\ClassLoader $loader */
    $loader = require getcwd() . '/vendor/autoload.php';
    foreach (glob($root . '/src/modules/*/tests', GLOB_ONLYDIR) ?: [] as $tests) {
        $loader->addPsr4('App\\Tests\\Modules\\' . basename(dirname($tests)) . '\\', $tests);
    }
})();
