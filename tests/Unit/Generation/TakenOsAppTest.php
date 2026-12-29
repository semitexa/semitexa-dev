<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Generation;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Tool\AsApp;
use Semitexa\Dev\Application\Service\Generation\Support\TakenOsApp;

final class TakenOsAppTest extends TestCase
{
    private const array APPS = [ShippedNotes::class, ContentOfASite::class, AppNobodyCanRead::class, 'App\Gone\GoneApp', self::class];

    /** The console opens neither of two apps under one name. */
    #[Test]
    public function a_name_another_app_has_is_told_with_the_class_that_has_it(): void
    {
        $problem = TakenOsApp::problem('Notes', '/os/app/notes', 'App\Modules\Shelf\Application\Service\NotesApp', self::APPS);

        self::assertSame('This project has an app named Notes already, ' . ShippedNotes::class . ', and of two apps under one name neither opens. Choose another --name.', $problem);
    }

    #[Test]
    #[TestWith(['Cms', '/os/app/cms'])]
    #[TestWith(['Broken', '/os/app/broken'])]
    #[TestWith(['Reading', '/os/app/reading'])]
    public function only_a_window_s_address_of_another_app_is_taken(string $name, string $entry): void
    {
        $problem = TakenOsApp::problem($name, $entry, 'App\Modules\Shelf\Application\Service\\' . $name . 'App', self::APPS);

        self::assertSame($name !== 'Cms', $problem === null, (string) $problem);
        if ($problem !== null) {
            self::assertSame('The window of an app named Cms would be at /os/app/cms, where the app Content is already, ' . ContentOfASite::class . '. Choose another --name.', $problem);
        }
    }

    /** `--force` writes over the app the same command wrote before. */
    #[Test]
    public function the_app_of_an_earlier_run_is_not_in_the_way_of_itself(): void
    {
        self::assertNull(TakenOsApp::problem('Notes', '/os/app/notes', ShippedNotes::class, self::APPS));
    }
}

#[AsApp(name: 'Notes', title: 'Notes', entry: '/os/app/notes')]
final class ShippedNotes {}

#[AsApp(name: 'Content', title: 'Content', entry: '/os/app/cms/?view=map')]
final class ContentOfASite {}

/** Without a name: the attribute refuses that. */
#[AsApp(name: '', title: 'Broken', entry: '/os/app/broken')]
final class AppNobodyCanRead {}
