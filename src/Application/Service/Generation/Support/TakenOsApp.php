<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Generation\Support;

use Semitexa\Core\Tool\AsApp;

/**
 * Whether an app the project has already takes the name or the window's address of one about to be written. The console
 * opens neither of two apps under one name, and one address answers for one of them only.
 */
final class TakenOsApp
{
    /**
     * What to tell the person, or null when both are free.
     *
     * @param list<string> $apps the classes with #[AsApp]
     * @param string $own the class that will be written: a second run meets the app of the first one, and `--force` is for that
     */
    public static function problem(string $name, string $entry, string $own, array $apps): ?string
    {
        foreach ($apps as $class) {
            $class = ltrim($class, '\\');
            if ($class === $own || !class_exists($class)) {
                continue;
            }
            foreach ((new \ReflectionClass($class))->getAttributes(AsApp::class) as $declared) {
                try {
                    $app = $declared->newInstance();
                } catch (\Throwable) {
                    continue; // app:list says what is wrong with it
                }
                if ($app->name === $name) {
                    return sprintf('This project has an app named %s already, %s, and of two apps under one name neither opens. Choose another --name.', $name, $class);
                }
                if (rtrim((string) parse_url($app->entry, PHP_URL_PATH), '/') === $entry) {
                    return sprintf('The window of an app named %s would be at %s, where the app %s is already, %s. Choose another --name.', $name, $entry, $app->name, $class);
                }
            }
        }

        return null;
    }
}
