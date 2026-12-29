<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Generation\Builder;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Dev\Application\Service\Generation\Builder\OsAppPlanBuilder;
use Semitexa\Dev\Application\Service\Generation\Data\PlannedFile;
use Semitexa\Dev\Application\Service\Generation\Support\NameInflector;
use Semitexa\Dev\Application\Service\Generation\Support\TemplateRenderer;
use Semitexa\Dev\Application\Service\Generation\Support\TemplateResolver;

/**
 * tk-osbase-make-os-app: the safe shape is what is generated. The data is
 * owner-scoped, the app, the tool and the window are for members, the window
 * and its feed are console surfaces members may open, one call sits behind
 * the button and the tool, and the isolation test and page check come along.
 */
final class OsAppPlanBuilderTest extends TestCase
{
    #[Test]
    public function it_plans_an_app_isolated_per_account(): void
    {
        $files = $this->plan(['module' => 'Shelf', 'name' => 'Reading', 'item' => 'Book', 'title' => 'Reading list', 'dryRun' => true]);

        self::assertSame([
            'src/modules/Shelf/src/Application/Db/MySQL/Model/ReadingBookResource.php',
            'src/modules/Shelf/src/Application/Service/ReadingBooks.php',
            'src/modules/Shelf/src/Application/Ui/Form/AddReadingBookForm.php',
            'src/modules/Shelf/src/Application/Service/AddReadingBookTool.php',
            'src/modules/Shelf/src/Application/Service/ReadingApp.php',
            'src/modules/Shelf/src/Application/Payload/Request/ReadingAppPayload.php',
            'src/modules/Shelf/src/Application/Payload/Request/ReadingBooksFeed.php',
            'src/modules/Shelf/src/Application/Handler/PayloadHandler/ReadingAppHandler.php',
            'src/modules/Shelf/src/Application/Resource/Response/ReadingAppResponse.php',
            'src/modules/Shelf/src/Application/View/templates/pages/reading-app.html.twig',
            'src/modules/Shelf/src/Application/View/templates/partials/add-reading-book-form.html.twig',
            'src/modules/Shelf/tests/Unit/ReadingIsolationTest.php',
            'src/modules/Shelf/tests/E2E/reading-app.spec.ts',
        ], array_keys($files));

        self::assertStringContainsString("#[OwnerScoped(column: 'owner_id')]", $files['src/modules/Shelf/src/Application/Db/MySQL/Model/ReadingBookResource.php']);
        self::assertStringContainsString("#[FromTable(name: 'reading_books')]", $files['src/modules/Shelf/src/Application/Db/MySQL/Model/ReadingBookResource.php']);
        foreach (['ReadingApp.php', 'AddReadingBookTool.php'] as $declared) {
            self::assertStringContainsString('audience: ToolAudience::Members', $files['src/modules/Shelf/src/Application/Service/' . $declared], $declared);
        }
        foreach (['ReadingAppPayload.php', 'ReadingBooksFeed.php'] as $surface) {
            self::assertStringContainsString('implements OsContentSurfaceInterface, OsMemberSurfaceInterface', $files['src/modules/Shelf/src/Application/Payload/Request/' . $surface], $surface);
        }
        self::assertStringContainsString("entry: '/os/app/reading'", $files['src/modules/Shelf/src/Application/Service/ReadingApp.php']);
        self::assertStringContainsString("title: 'Reading list'", $files['src/modules/Shelf/src/Application/Service/ReadingApp.php']);
        self::assertStringContainsString("path: '/os/app/reading/books'", $files['src/modules/Shelf/src/Application/Payload/Request/ReadingBooksFeed.php']);
    }

    #[Test]
    public function the_button_and_the_tool_make_one_call(): void
    {
        $files = $this->plan(['module' => 'Shelf', 'name' => 'Reading', 'item' => 'Book', 'dryRun' => true]);

        self::assertStringContainsString('$this->items->add(', $files['src/modules/Shelf/src/Application/Ui/Form/AddReadingBookForm.php']);
        self::assertStringContainsString('$this->items->add(', $files['src/modules/Shelf/src/Application/Service/AddReadingBookTool.php']);
        self::assertStringContainsString("surfaces: ['web'],", $files['src/modules/Shelf/src/Application/Service/AddReadingBookTool.php'], 'not mcp: a machine credential binds no account, so every call would fail closed');
        self::assertStringContainsString("submitAction: 'shelf.reading.add-book'", $files['src/modules/Shelf/src/Application/View/templates/partials/add-reading-book-form.html.twig']);
        self::assertStringContainsString("public const NAME = 'shelf.reading.add-book';", $files['src/modules/Shelf/src/Application/Ui/Form/AddReadingBookForm.php']);
        $service = $files['src/modules/Shelf/src/Application/Service/ReadingBooks.php'];
        self::assertStringContainsString("public const LIMIT_KEY = 'shelf.reading.books.created';", $service);
        self::assertStringContainsString("#[AsLimitKey(self::LIMIT_KEY, summary: 'Books an account adds in Reading.')]", $service);
        self::assertStringContainsString('#[AsUsageMetric(self::LIMIT_KEY', $service);
        $asked = strpos($service, '$this->limits->check(');
        $written = strpos($service, '->write(');
        self::assertIsInt($asked, 'the limits are asked');
        self::assertIsInt($written);
        self::assertLessThan($written, $asked, 'asked before anything is written');
        self::assertStringContainsString('getTransactionManager()->run(', $service, 'the row and its count commit together');
        self::assertStringContainsString('$this->usage->record(self::LIMIT_KEY);', $service);
        self::assertStringContainsString('catch (\\DomainException $e)', $files['src/modules/Shelf/src/Application/Ui/Form/AddReadingBookForm.php']);
        self::assertStringContainsString('\\InvalidArgumentException|\\DomainException $e', $files['src/modules/Shelf/src/Application/Service/AddReadingBookTool.php']);
    }

    /** A form comes by platform-ui's address and a tool by the assistant's: the class itself says whose it is. */
    #[Test]
    public function the_form_and_the_tool_say_which_app_they_are_part_of(): void
    {
        $files = $this->plan(['module' => 'Shelf', 'name' => 'Reading', 'item' => 'Book', 'dryRun' => true]);

        foreach (['Ui/Form/AddReadingBookForm.php', 'Service/AddReadingBookTool.php'] as $file) {
            $code = $files['src/modules/Shelf/src/Application/' . $file];
            self::assertMatchesRegularExpression('/^#\\[PartOfApp\\(ReadingApp::class\\)\\]\\nfinal class /m', $code, $file);
            self::assertStringContainsString("use Semitexa\\Core\\Tool\\PartOfApp;\n", $code, $file);
        }
        $test = $files['src/modules/Shelf/tests/Unit/ReadingIsolationTest.php'];
        self::assertStringContainsString('UiAppAccess::refuses(AddReadingBookForm::class)', $test);
        self::assertStringContainsString("self::assertSame('Reading', \$apps->appOf(AddReadingBookForm::class)", $test);
        self::assertStringContainsString("self::assertSame('Reading', \$apps->appOf(AddReadingBookTool::class)", $test);
    }

    #[Test]
    public function a_limit_key_longer_than_core_takes_is_refused_and_one_at_the_bound_is_planned(): void
    {
        // shelf + '.' + 'reading' + '.' + 'books.created' = 27 bytes besides the module.
        $atBound = str_repeat('a', 100 - strlen('.reading.books.created'));
        $files = $this->plan(['module' => ucfirst($atBound), 'name' => 'Reading', 'item' => 'Book', 'dryRun' => true]);
        self::assertNotSame([], $files);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('limit key');
        $this->plan(['module' => ucfirst($atBound) . 'a', 'name' => 'Reading', 'item' => 'Book', 'dryRun' => true]);
    }

    #[Test]
    public function the_install_hint_quotes_each_package_for_the_shell(): void
    {
        $hint = \Semitexa\Dev\Application\Console\Command\MakeOsAppCommand::installHint(['semitexa/crud', 'semitexa/core:>=2026.12.16.0831']);

        self::assertStringEndsWith("composer require 'semitexa/crud' 'semitexa/core:>=2026.12.16.0831'", $hint);
    }

    #[Test]
    public function the_window_is_built_from_the_ui_kit_with_no_fetch_of_its_own(): void
    {
        $page = $this->plan(['module' => 'Shelf', 'name' => 'Reading', 'dryRun' => true])['src/modules/Shelf/src/Application/View/templates/pages/reading-app.html.twig'];

        self::assertStringContainsString("{% extends '@project-layouts-Os/layouts/window.html.twig' %}", $page);
        self::assertStringContainsString("component('platform.grid', {endpoint: '/os/app/reading/items'", $page);
        self::assertStringContainsString("{% include '@project-layouts-Shelf/partials/add-reading-item-form.html.twig' %}", $page);
        self::assertStringNotContainsString('fetch(', $page);
        self::assertStringNotContainsString('<script', $page);
    }

    #[Test]
    public function free_text_is_written_as_the_string_it_is(): void
    {
        $files = $this->plan(['module' => 'Shelf', 'name' => 'Reading', 'title' => "O'Brien's {{ list }}", 'icon' => "x'); evil('", 'dryRun' => true]);

        $app = $files['src/modules/Shelf/src/Application/Service/ReadingApp.php'];
        self::assertStringContainsString("title: 'O\\'Brien\\'s {{ list }}'", $app);
        self::assertStringContainsString("icon: 'x\\'); evil(\\''", $app);
        self::assertStringContainsString("{% block title %}{{ 'O\\'Brien\\'s {{ list }}' }}{% endblock %}", $files['src/modules/Shelf/src/Application/View/templates/pages/reading-app.html.twig']);
    }

    /** CodeRabbit, dev#387: a title is free text, and three comment syntaxes and a JS string hold it. */
    #[Test]
    public function a_title_that_would_close_a_comment_or_break_a_line_still_parses(): void
    {
        $files = $this->plan(['module' => 'Shelf', 'name' => 'Reading', 'title' => "A */ B #} {# C\nD", 'dryRun' => true]);

        foreach ($files as $path => $content) {
            if (str_ends_with($path, '.php')) {
                self::assertNotEmpty(token_get_all($content, TOKEN_PARSE), $path); // throws \ParseError on a comment closed early
            }
        }
        $page = $files['src/modules/Shelf/src/Application/View/templates/pages/reading-app.html.twig'];
        self::assertSame(1, substr_count(explode('{% extends', $page)[0], '#}'), 'the page comment is closed once, by the template');
        $spec = $files['src/modules/Shelf/tests/E2E/reading-app.spec.ts'];
        self::assertStringContainsString('test("A */ B #} {# C\\nD: an item added with the form appears in the grid", async', $spec, 'the test name is a JSON string literal, newline escaped');
        $specComment = explode('test(', $spec)[0];
        self::assertStringContainsString('A B', $specComment, 'the title is in the spec\'s comment, its closer taken out');
        self::assertStringNotContainsString('*/ B', $specComment);
    }

    #[Test]
    public function without_tests_it_writes_none(): void
    {
        $withTests = array_keys($this->plan(['module' => 'Shelf', 'name' => 'Reading', 'item' => 'Book', 'dryRun' => true]));
        $app = array_values(array_filter($withTests, static fn (string $p): bool => !str_contains($p, '/tests/')));
        self::assertCount(11, $app, 'the app files of the full plan (pinned in it_plans_an_app_isolated_per_account)');

        $paths = array_keys($this->plan(['module' => 'Shelf', 'name' => 'Reading', 'item' => 'Book', 'noTest' => true, 'dryRun' => true]));

        self::assertSame($app, $paths, 'every app file is still planned, and nothing else');
        self::assertCount(2, array_diff($withTests, $paths), 'the isolation test and the E2E spec are the ones left out');
    }

    #[Test]
    public function a_name_that_is_not_an_identifier_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->plan(['module' => 'Shelf', 'name' => 'Reading', 'item' => 'Book; drop', 'dryRun' => true]);
    }

    /** A generated file would import two classes of one short name, or declare the one it imports. */
    #[Test]
    #[TestWith(['PartOf'])]
    #[TestWith(['part of'])]
    #[TestWith(['Partof'])]
    #[TestWith(['As'])]
    public function a_name_that_makes_the_app_s_class_the_attribute_s_is_refused(string $name): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Choose another --name');
        $this->plan(['module' => 'Shelf', 'name' => $name, 'dryRun' => true]);
    }

    #[Test]
    public function a_table_too_long_for_its_index_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('too long');
        $this->plan(['module' => 'Shelf', 'name' => str_repeat('Reading', 8), 'item' => 'Book', 'dryRun' => true]);
    }

    /**
     * @param array{module: string, name: string, item?: ?string, title?: ?string, icon?: ?string, noTest?: bool, dryRun: bool} $params
     * @return array<string, string> path => content
     */
    private function plan(array $params): array
    {
        $plan = (new OsAppPlanBuilder(new NameInflector(), new TemplateResolver(), new TemplateRenderer()))->build($params);
        self::assertTrue($plan->dryRun);

        return array_combine(
            array_map(static fn (PlannedFile $f): string => $f->path, $plan->files),
            array_map(static fn (PlannedFile $f): string => $f->content, $plan->files),
        );
    }
}
