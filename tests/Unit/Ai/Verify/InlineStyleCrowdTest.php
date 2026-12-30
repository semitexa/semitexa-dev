<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Unit\Ai\Verify;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Support\ProjectRoot;
use Semitexa\Dev\Application\Console\Command\LintCssTokensCommand;
use Semitexa\Dev\Application\Service\Ai\Verify\InlineStyleCrowd;
use Symfony\Component\Console\Tester\CommandTester;

/** tk-guard-lint-inline-style: a dashboard of 81 style="" attributes and no class passed every check. */
final class InlineStyleCrowdTest extends TestCase
{
    private const string VIEW = 'src/modules/Guard/src/Application/View/templates/';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/semitexa-inline-styles-' . uniqid('', true);
        mkdir($this->root . '/' . self::VIEW . 'pages', 0755, true);
        mkdir($this->root . '/' . self::VIEW . 'mail', 0755, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    #[Test]
    public function a_template_full_of_styles_is_named_with_their_number(): void
    {
        $dashboard = $this->write('pages/dashboard.html.twig', str_repeat('<p style="padding:4px">x</p>', 81));
        $report = $this->write('pages/report.html.twig', str_repeat("<p style='padding:4px'>x</p>", 13));

        self::assertSame([$dashboard => 81, $report => 13], InlineStyleCrowd::in($this->root, [$report, $dashboard, 'src/modules/Guard/gone.html.twig']));
    }

    #[Test]
    public function one_with_classes_and_a_few_styles_is_not(): void
    {
        $many = str_repeat('<p style="padding:4px">x</p>', 13);
        $files = [
            $this->write('pages/few.html.twig', str_repeat('<p class="card" style="padding:4px">x</p>', 12)),
            $this->write('pages/values.html.twig', str_repeat('<i style="width:{{ row["share"] }}%"></i><i style="{% if a %}color:red{% endif %}"></i>', 20)),
            $this->write('pages/comments.html.twig', "{# {$many} #}<!-- {$many} --><p data-style=\"a\"></p>" . str_repeat('<p style="">x</p>', 20)),
            $this->write('mail/receipt.html.twig', $many),
            $this->write('pages/feed.json.twig', $many),
        ];

        self::assertSame([], InlineStyleCrowd::in($this->root, $files));
    }

    /** A template nobody could read says nothing of its styles. */
    #[Test]
    public function one_that_cannot_be_read_fails_the_lint(): void
    {
        $wrapper = new class {
            /** @var resource|null */
            public $context;

            public function stream_open(): bool
            {
                return false;
            }

            /** @return array{mode: int} */
            public function url_stat(): array
            {
                return ['mode' => 0o100644];
            }
        };
        stream_wrapper_register('locked', $wrapper::class);
        try {
            InlineStyleCrowd::in('locked:/', ['pages/a.html.twig']);
            self::fail('nothing is known of a template that cannot be read');
        } catch (\RuntimeException $e) {
            self::assertSame('cannot read pages/a.html.twig', $e->getMessage());
        } finally {
            stream_wrapper_unregister('locked');
        }

        // Where the tokens are not looked for: that scan fails by itself on what it cannot read.
        $file = 'templates/locked.html.twig';
        mkdir($this->root . '/templates');
        file_put_contents($this->root . '/' . $file, '<p>x</p>');
        chmod($this->root . '/' . $file, 0o000);
        if (is_readable($this->root . '/' . $file)) {
            return; // root reads it, and what the command makes of the error is not seen here
        }

        self::assertStringContainsString("lint:css-tokens → cannot read {$file}: nothing was checked", $this->lint(['--path' => [$file]], 1));
        self::assertStringContainsString("{\"ok\":false,\"error\":\"cannot read {$file}\"}", $this->lint(['--path' => [$file], '--json' => true], 1));
    }

    #[Test]
    public function the_lint_passes_and_its_last_line_says_so(): void
    {
        $file = $this->write('pages/dashboard.html.twig', str_repeat('<p style="padding:4px">x</p>', 81));
        $this->write('pages/other.html.twig', str_repeat('<p style="padding:4px">x</p>', 81));
        $said = 'every --ui-* token in use is declared';

        self::assertStringEndsWith("{$said}; 81 style=\"\" attributes in {$file}: move them to classes in the module's Application/Static/css, where a skin and dark mode reach them\n", $this->lint(['--path' => [$file]]));
        self::assertStringEndsWith("{$said}\n", $this->lint([]), 'of the changed files alone');
        self::assertStringContainsString("\"{$file}\": 81", $this->lint(['--path' => [$file], '--json' => true]));
        self::assertStringContainsString('"inline_styles": {}', $this->lint(['--json' => true]));
    }

    /** @param array<string, mixed> $input */
    private function lint(array $input, int $exit = 0): string
    {
        $was = getcwd();
        self::assertIsString($was);
        $cached = new \ReflectionProperty(ProjectRoot::class, 'root');
        $rootBefore = $cached->getValue();
        file_put_contents($this->root . '/composer.json', '{}');
        try {
            chdir($this->root);
            ProjectRoot::reset();
            $run = new CommandTester(new LintCssTokensCommand());
            self::assertSame($exit, $run->execute($input));

            return $run->getDisplay();
        } finally {
            chdir($was);
            $cached->setValue(null, $rootBefore);
        }
    }

    private function write(string $file, string $content): string
    {
        file_put_contents($this->root . '/' . self::VIEW . $file, $content);

        return self::VIEW . $file;
    }
}
